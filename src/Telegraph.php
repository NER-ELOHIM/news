<?php

declare(strict_types=1);

namespace Iode\News;

/**
 * Publishes the full edition on telegra.ph, which Telegram opens in Instant
 * View: every picture, summary and link inside the app, behind ONE message.
 *
 * Content is a list of Telegraph nodes (see Render::telegraph); text is always
 * a text node, never markup, so nothing from a feed can inject tags.
 */
final class Telegraph
{
    public function __construct(
        private readonly string $token,
        private readonly int $timeoutSeconds = 30,
        private readonly string $base = 'https://api.telegra.ph',
    ) {
        if (trim($this->token) === '') {
            throw new DeliveryError('Telegraph: set IODE_TELEGRAPH_TOKEN');
        }
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @throws DeliveryError
     */
    public function publish(string $title, array $nodes): string
    {
        $handle = curl_init(rtrim($this->base, '/') . '/createPage');
        if ($handle === false) {
            throw new DeliveryError('Telegraph: curl_init failed');
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            // The token travels in the body, never in the URL, so no error
            // message or log line can carry it.
            CURLOPT_POSTFIELDS => http_build_query([
                'access_token' => $this->token,
                'title' => mb_substr($title, 0, 256),
                'author_name' => Render::NOME,
                'content' => json_encode($nodes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'return_content' => 'false',
            ]),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        curl_close($handle);

        if ($errno !== 0) {
            throw new DeliveryError('Telegraph: network error, code ' . $errno);
        }
        $data = json_decode((string) $body, true);
        if (!is_array($data) || ($data['ok'] ?? false) !== true || !is_string($data['result']['url'] ?? null)) {
            throw new DeliveryError('Telegraph refused: ' . (is_array($data) ? (string) ($data['error'] ?? 'no error') : 'unreadable response'));
        }

        return $data['result']['url'];
    }
}

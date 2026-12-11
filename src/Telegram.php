<?php

declare(strict_types=1);

namespace Iode\News;

/**
 * Delivery through the Telegram Bot API.
 *
 * Credentials come from the environment, never from a file. The engine
 * forwards anything prefixed IODE_ to the subprocess and never reads a
 * credential file on its own.
 */
final class Telegram
{
    /** Single-message limit of the Bot API. */
    public const MAX_CHARS = 4096;
    /** Photo caption limit, counted on the visible text. */
    public const MAX_CAPTION = 1024;

    public function __construct(
        private readonly string $token,
        private readonly string $chatId,
        private readonly int $timeoutSeconds = 30,
        private readonly string $base = 'https://api.telegram.org',
    ) {
        if (trim($this->token) === '' || trim($this->chatId) === '') {
            throw new DeliveryError('Telegram: set IODE_TELEGRAM_TOKEN and IODE_TELEGRAM_CHAT_ID');
        }
    }

    /**
     * Sends in order. A photo the API refuses (dead link, wrong type, too
     * big) is sent again as text: one bad image never costs the article.
     *
     * @param list<TelegramMessage> $messages
     * @throws DeliveryError
     */
    public function send(array $messages): void
    {
        $sent = 0;
        foreach ($messages as $message) {
            if (trim($message->text) === '' && $message->photo === null) {
                continue;
            }
            $common = [
                'chat_id' => $this->chatId,
                'parse_mode' => 'HTML',
                'disable_notification' => $sent > 0, // only the first one pings
            ];
            if ($message->photo !== null) {
                try {
                    $this->call('sendPhoto', $common + ['photo' => $message->photo, 'caption' => $message->text]);
                    $sent++;
                    continue;
                } catch (DeliveryError) {
                    // falls through to text
                }
            }
            $this->call('sendMessage', $common + [
                'text' => $message->text,
                // Link previews would turn a thirty-link edition into a reel
                // of cards. The text already says what each one is.
                'link_preview_options' => json_encode(['is_disabled' => true]),
            ]);
            $sent++;
        }
    }

    /** @param array<string,mixed> $params */
    private function call(string $method, array $params): void
    {
        $url = sprintf('%s/bot%s/%s', rtrim($this->base, '/'), $this->token, $method);

        $handle = curl_init($url);
        if ($handle === false) {
            throw new DeliveryError('Telegram: curl_init failed');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        curl_close($handle);

        if ($errno !== 0) {
            throw new DeliveryError('Telegram: network error: ' . ($error ?: 'code ' . $errno));
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data) || ($data['ok'] ?? false) !== true) {
            // The Bot API puts the reason in `description`, and it is
            // specific: "chat not found", "can't parse entities". Worth
            // forwarding verbatim.
            $reason = is_array($data) ? (string) ($data['description'] ?? 'no description') : 'unreadable response';
            throw new DeliveryError('Telegram refused: ' . $reason);
        }
    }
}

/** One Bot API message: text, or a photo whose caption is the text. */
final class TelegramMessage
{
    private function __construct(public readonly string $text, public readonly ?string $photo)
    {
    }

    public static function text(string $html): self
    {
        return new self($html, null);
    }

    public static function photo(string $url, string $caption): self
    {
        return new self($caption, $url);
    }
}

final class DeliveryError extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace Iode\News;

/**
 * Gives each article a picture: the feed's own image when it has one,
 * otherwise the og:image the article page declares for link previews.
 *
 * Half the catalog publishes no image in the feed, and a magazine of text
 * blocks reads like a log. The pages are fetched concurrently and only for
 * the articles already selected — thirty requests, not a hundred and fifty.
 * A page that fails or declares nothing leaves the article as it was.
 */
final class Images
{
    /** Only the head matters; the rest of the page is never read. */
    private const HEAD_BYTES = 256 * 1024;

    /** @var callable(list<string>): array<string, string|FetchError> */
    private $getMany;

    /** @param callable(list<string>): array<string, string|FetchError> $getMany */
    public function __construct(callable $getMany)
    {
        $this->getMany = $getMany;
    }

    public static function default(): self
    {
        return new self([new Fetcher(8, 8, 20), 'getMany']);
    }

    /**
     * @param array{intro:string, articles:list<array<string,mixed>>} $edition
     * @return array{intro:string, articles:list<array<string,mixed>>}
     */
    public function fill(array $edition): array
    {
        $missing = [];
        foreach ($edition['articles'] as $article) {
            $link = (string) ($article['link'] ?? '');
            if (trim((string) ($article['image'] ?? '')) === '' && $link !== '') {
                $missing[] = $link;
            }
        }
        if ($missing === []) {
            return $edition;
        }

        $pages = ($this->getMany)($missing);
        foreach ($edition['articles'] as $i => $article) {
            $page = $pages[(string) ($article['link'] ?? '')] ?? null;
            if (trim((string) ($article['image'] ?? '')) === '' && is_string($page)) {
                $edition['articles'][$i]['image'] = self::fromHtml(substr($page, 0, self::HEAD_BYTES));
            }
        }

        return $edition;
    }

    /** The page's preview image: og:image, then twitter:image. */
    public static function fromHtml(string $html): string
    {
        foreach (['og:image', 'twitter:image'] as $name) {
            foreach (self::metaTags($html) as $attributes) {
                if (strtolower($attributes['property'] ?? $attributes['name'] ?? '') === $name) {
                    $url = self::https(html_entity_decode($attributes['content'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($url !== '') {
                        return $url;
                    }
                }
            }
        }

        return '';
    }

    /**
     * HTTPS only. An HTTP image inside an email triggers a mixed-content
     * warning in some clients, and an illustration is not worth that.
     */
    public static function https(string $url): string
    {
        $url = trim($url);

        return str_starts_with(strtolower($url), 'https://') ? $url : '';
    }

    /** @return list<array<string,string>> attributes of every <meta>, in any order */
    private static function metaTags(string $html): array
    {
        preg_match_all('/<meta\b([^>]*)>/i', $html, $tags);
        $result = [];
        foreach ($tags[1] as $raw) {
            preg_match_all('/([a-z:-]+)\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $raw, $pairs, PREG_SET_ORDER);
            $attributes = [];
            foreach ($pairs as $pair) {
                $attributes[strtolower($pair[1])] = $pair[3] !== '' ? $pair[3] : ($pair[4] ?? '');
            }
            $result[] = $attributes;
        }

        return $result;
    }
}

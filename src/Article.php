<?php

declare(strict_types=1);

namespace Iode\News;

/**
 * The one place an edition's article is shaped. Both curators build through
 * here, so the renderer and the archive never see two dialects.
 */
final class Article
{
    /**
     * @param array<string,mixed> $item the original collected item
     * @return array<string,mixed>
     */
    public static function from(array $item, string $title, string $blurb, string $summary): array
    {
        return [
            'topic' => (string) ($item['meta']['topic'] ?? Catalog::GENERAL),
            // With no blurb the index falls back to the title: a long line
            // beats a hole in the first thing the reader sees.
            'blurb' => $blurb !== '' ? $blurb : $title,
            'image' => (string) ($item['meta']['image'] ?? ''),
            'title' => $title !== '' ? $title : (string) ($item['title'] ?? ''),
            // Kept alongside a rewritten title, because it is what matches the link.
            'original_title' => (string) ($item['title'] ?? ''),
            'summary' => $summary,
            'link' => (string) ($item['meta']['link'] ?? ''),
            'feed' => (string) ($item['meta']['feed'] ?? ''),
            'ts' => (string) ($item['ts'] ?? ''),
        ];
    }
}

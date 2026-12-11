<?php

declare(strict_types=1);

namespace Iode\News;

/**
 * The free curator: no model, no network, same input, same edition.
 *
 * Selection is by rules the reader can predict: topics in catalog order,
 * newest first within each, the same caps the model editor obeys. The summary
 * quotes the source's own opening sentences instead of rewriting them, so it
 * is never wrong — but an English article stays in English. That is the price
 * of a zero-cost edition, and it is stated here rather than discovered later.
 */
final class PlainEditor implements Curator
{
    /** Below this, a body is a placeholder ("Comments"), not something to quote. */
    private const MIN_SUMMARY_CHARS = 40;
    /** WordPress appends this to every feed body. */
    private const BOILERPLATE = '/\s*The post .* appeared first on .*$/su';

    public function __construct(
        private readonly int $editionCap = 12,
        private readonly int $perTopicCap = 2,
        private readonly int $summaryChars = 600,
    ) {
    }

    public function edit(array $items, \DateTimeImmutable $date): array
    {
        $byTopic = [];
        foreach ($items as $item) {
            $summary = $this->summary((string) ($item['body'] ?? ''));
            if (mb_strlen($summary) < self::MIN_SUMMARY_CHARS || $summary === trim((string) $item['title'])) {
                continue; // nothing to quote beyond the headline, nothing honest to say
            }
            $byTopic[(string) ($item['meta']['topic'] ?? Catalog::GENERAL)][] = [$item, $summary];
        }

        $articles = [];
        foreach ([...Catalog::topics(), Catalog::GENERAL] as $topic) {
            $candidates = $byTopic[$topic] ?? [];
            usort($candidates, fn (array $a, array $b) => strcmp((string) $b[0]['ts'], (string) $a[0]['ts']));
            foreach (array_slice($candidates, 0, $this->perTopicCap) as [$item, $summary]) {
                if (count($articles) >= $this->editionCap) {
                    break 2;
                }
                $articles[] = Article::from($item, (string) $item['title'], '', $summary);
            }
        }

        return ['intro' => '', 'articles' => $articles];
    }

    /** Whole sentences up to the limit; one overlong sentence ends on a whole word. */
    private function summary(string $body): string
    {
        $text = trim((string) preg_replace(['/\s+/u', self::BOILERPLATE], [' ', ''], $body));
        if ($text === '') {
            return '';
        }

        $summary = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
            $candidate = $summary === '' ? $sentence : $summary . ' ' . $sentence;
            if (mb_strlen($candidate) > $this->summaryChars) {
                break;
            }
            $summary = $candidate;
        }
        if ($summary !== '') {
            return $summary;
        }

        $cut = mb_substr($text, 0, $this->summaryChars - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false ? mb_substr($cut, 0, $space) : $cut, ' ,;:') . '…';
    }
}

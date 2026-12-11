<?php

declare(strict_types=1);

namespace Iode\News;

/** Text that must fit a limit without being cut mid-sentence or mid-word. */
final class Text
{
    /**
     * Whole sentences up to $max characters; a single overlong sentence ends
     * on a whole word with an ellipsis. Whitespace is collapsed.
     */
    public static function fit(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || mb_strlen($text) <= $max) {
            return $text;
        }

        $fitted = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
            $candidate = $fitted === '' ? $sentence : $fitted . ' ' . $sentence;
            if (mb_strlen($candidate) > $max) {
                break;
            }
            $fitted = $candidate;
        }
        if ($fitted !== '') {
            return $fitted;
        }

        $cut = mb_substr($text, 0, max(1, $max - 1));
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false ? mb_substr($cut, 0, $space) : $cut, ' ,;:') . '…';
    }
}

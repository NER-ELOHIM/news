<?php

declare(strict_types=1);

namespace Iode\News;

/**
 * Turns the prefiltered candidates into an edition.
 *
 * Two implementations: Editor asks a model to pick and rewrite (paid),
 * PlainEditor picks by rules and quotes the source (free). Everything
 * downstream — archive, render, delivery — reads the same shape.
 */
interface Curator
{
    /**
     * @param list<array<string,mixed>> $items items in the contract's format
     * @return array{intro:string, articles:list<array<string,mixed>>}
     */
    public function edit(array $items, \DateTimeImmutable $date): array;
}

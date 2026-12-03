<?php
/**
 * A strategy adjusts the tags before a schedule is generated, using the
 * history of the previous period.
 */
interface HistoryStrategy
{
    public function name(): string;

    /**
     * @param array<string, TagSpec> $tags
     * @return array{tags: array<string, TagSpec>, notes: array<int, string>}
     */
    public function apply(array $tags, HistoryContext $context): array;
}

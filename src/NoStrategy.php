<?php
/**
 * Does not change anything: the history is only used to seed the last usage
 * of the tags.
 */
class NoStrategy implements HistoryStrategy
{
    public function name(): string
    {
        return 'none';
    }

    public function apply(array $tags, HistoryContext $context): array
    {
        return ['tags' => $tags, 'notes' => []];
    }
}

<?php
/**
 * Alternative to the period scaling: instead of changing the periods, the
 * priority of the tags is shifted towards those that got too few slots.
 */
class BoostPriorityStrategy implements HistoryStrategy
{
    public function name(): string
    {
        return 'boostPriority';
    }

    public function apply(array $tags, HistoryContext $context): array
    {
        $notes = [];

        // Nothing to compare with — the history is empty.
        if ($context->plannedDays === 0) {
            return ['tags' => $tags, 'notes' => $notes];
        }

        foreach ($tags as $code => $tag) {
            $expected = $context->expectedOf($code);
            if ($expected <= 0) {
                continue;
            }

            $actual = $context->countOf($code);
            $ratio = $actual / $expected;

            $newPriority = $tag->priority;
            if ($ratio < 0.7 && $newPriority < 5) {
                $newPriority++;
            } elseif ($ratio > 1.5 && $newPriority > 1) {
                $newPriority--;
            }

            if ($newPriority !== $tag->priority) {
                $notes[] = sprintf(
                    '%s: %d раз за %d дн. (ожидалось %s) → priority %d → %d',
                    $code,
                    $actual,
                    $context->lookbackDays,
                    rtrim(rtrim(number_format($expected, 1), '0'), '.'),
                    $tag->priority,
                    $newPriority
                );

                $tag = clone $tag;
                $tag->priority = $newPriority;
            }

            $tags[$code] = $tag;
        }

        return ['tags' => $tags, 'notes' => $notes];
    }
}

<?php
/**
 * Scales the tag periods by the real usage of the previous period.
 *
 * A tag that appeared more often than its period allows (usually because it
 * won the priority contest) gets a longer effective period, so it stops
 * squeezing the other tags out. A tag that did not get enough slots gets a
 * shorter one.
 */
class BalancePeriodsStrategy implements HistoryStrategy
{
    public function name(): string
    {
        return 'balancePeriods';
    }

    public function apply(array $tags, HistoryContext $context): array
    {
        $notes = [];

        // Nothing to compare with — the history is empty.
        if ($context->plannedDays === 0) {
            return ['tags' => $tags, 'notes' => $notes];
        }

        foreach ($tags as $code => $tag) {
            if ($tag->hasRecurrence()) {
                continue;
            }

            $expected = $context->expectedOf($code);
            if ($expected <= 0) {
                continue;
            }

            $actual = $context->countOf($code);
            $factor = max(0.5, min(2.0, $actual / $expected));

            // An oversubscribed action cannot give the underused tags more
            // slots — only the overused ones are slowed down.
            if ($factor < 1 && $context->isOversubscribed($tag->action)) {
                continue;
            }

            // A tag with 'times' must not become more frequent than its range
            // allows — its period is the strict limit.
            $minimum = $tag->fromTimes ? (int)$tag->period : 1;
            $newPeriod = max($minimum, (int)round($tag->effectivePeriod * $factor));

            if ($newPeriod !== $tag->effectivePeriod) {
                $notes[] = sprintf(
                    '%s: %d раз за %d дн. (ожидалось %s) → period %d → %d',
                    $code,
                    $actual,
                    $context->lookbackDays,
                    rtrim(rtrim(number_format($expected, 1), '0'), '.'),
                    $tag->effectivePeriod,
                    $newPeriod
                );

                $tag = clone $tag;
                $tag->effectivePeriod = $newPeriod;
            }

            $tags[$code] = $tag;
        }

        return ['tags' => $tags, 'notes' => $notes];
    }
}

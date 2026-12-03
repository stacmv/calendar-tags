<?php
/**
 * Period arithmetic for tags.
 *
 * This is the single place where the "length of a period" is calculated, so
 * that the algorithm can be replaced later without touching the scheduler.
 */
class PeriodMath
{
    /**
     * Length of the tag's period in days.
     *
     * For a tag with 'period' it is the period itself. For a tag with
     * 'recurrence' it is the exact number of days between two consecutive
     * occurrences (when the anchor is known) or a nominal estimate.
     */
    public static function effectivePeriodDays(TagSpec $tag, ?string $anchor = null): int
    {
        if (!$tag->hasRecurrence()) {
            return max(1, (int)$tag->period);
        }

        if ($anchor !== null && $anchor !== '') {
            $next = $tag->recurrence->shift($anchor);
            $days = (int)floor((strtotime($next) - strtotime($anchor)) / 86400);
            if ($days > 0) {
                return $days;
            }
        }

        return max(1, $tag->recurrence->nominalDays());
    }

    /**
     * Half of the period — the width of the shift window.
     */
    public static function halfPeriodDays(TagSpec $tag, ?string $anchor = null): int
    {
        return (int)floor(self::effectivePeriodDays($tag, $anchor) / 2);
    }
}

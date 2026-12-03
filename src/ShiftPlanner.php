<?php
/**
 * The shift window: where a tag may be moved to when it lost its slot.
 *
 * Rules:
 *   - a tag is never moved into the past (the range starts at $today);
 *   - the range is symmetric around the due date (± half of the period);
 *   - a tag with a recurrence is only moved forward;
 *   - the range is clipped to the generated window (nothing is scheduled
 *     outside of it).
 */
class ShiftPlanner
{
    /**
     * @return array{from: string, to: string}
     */
    public static function range(
        TagSpec $tag,
        string $dueDate,
        string $windowStart,
        string $windowEnd,
        string $today,
        ?string $anchor = null
    ): array {
        $half = PeriodMath::halfPeriodDays($tag, $anchor);
        $due = new DateTimeImmutable($dueDate);

        if ($tag->hasRecurrence()) {
            $from = $due;
        } else {
            $from = $due->modify("-{$half} days");
        }

        $to = $due->modify("+{$half} days");

        $fromStr = $from->format('Y-m-d');
        $toStr = $to->format('Y-m-d');

        if ($fromStr < $today) {
            $fromStr = $today;
        }
        if ($toStr > $windowEnd) {
            $toStr = $windowEnd;
        }
        if ($fromStr < $windowStart) {
            $fromStr = $windowStart;
        }
        if ($toStr < $fromStr) {
            $toStr = $fromStr;
        }

        return ['from' => $fromStr, 'to' => $toStr];
    }
}

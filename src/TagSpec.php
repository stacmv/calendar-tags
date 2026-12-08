<?php
/**
 * A tag of the schedule.
 *
 * A tag is defined by exactly one way of setting its frequency:
 *   'period'     — the minimum number of days between two appearances
 *   'times'      — the frequency per unit ('2-3/week')
 *   'recurrence' — a calendar recurrence ('3 months', '6 weeks', '2 years')
 *
 * Optional properties:
 *   'days'                   — the days the tag is allowed on (the same rule
 *                              language as the slots); null = every day
 *   'required'               — the tag is expected on every day its 'days'
 *                              allow; when it does not fit into a slot, the
 *                              'onMiss' policy decides
 *   'last'                   — the anchor of a recurrence; used ONLY when the
 *                              state has no last occurrence for this tag
 *   'priority'               — tiebreaker (1..5, default 3)
 *   'allowSameDayRepetition' — false (default): the tag cannot take two slots
 *                              on the same day
 *   'onMiss'                 — what to do when the tag lost its slot to a
 *                              higher priority tag: 'skip' (default) or 'shift'
 */
class TagSpec
{
    public string $code;
    public string $action;
    public ?int $period;
    public ?Recurrence $recurrence;
    public ?string $last;
    public int $priority;
    public bool $allowSameDayRepetition;
    public string $onMiss;

    /** The days the tag is allowed on (null — every day). */
    public ?DayRules $days;

    /** The tag is expected on every day its rules allow. */
    public bool $required;

    /**
     * The frequency came from 'times' — the balance strategy may only make the
     * tag rarer, never more frequent than the range allows.
     */
    public bool $fromTimes;

    /**
     * The period used by the scheduler. It starts as 'period' and is changed
     * by the balance strategy.
     */
    public int $effectivePeriod;

    /**
     * The period the tag should actually reach (the balance strategy pulls
     * the real frequency towards it). For 'times' it is the middle of the
     * range, for 'period' it is the period itself.
     */
    public float $targetPeriod;

    public const ON_MISS_SKIP = 'skip';
    public const ON_MISS_SHIFT = 'shift';

    public function __construct(
        string $code,
        string $action,
        ?int $period,
        ?Recurrence $recurrence,
        ?string $last,
        int $priority,
        bool $allowSameDayRepetition,
        string $onMiss,
        ?DayRules $days = null,
        bool $required = false,
        bool $fromTimes = false,
        float $targetPeriod = 0.0
    ) {
        $this->code = $code;
        $this->action = $action;
        $this->period = $period;
        $this->recurrence = $recurrence;
        $this->last = $last;
        $this->priority = $priority;
        $this->allowSameDayRepetition = $allowSameDayRepetition;
        $this->onMiss = $onMiss;
        $this->days = $days;
        $this->required = $required;
        $this->fromTimes = $fromTimes;
        $this->effectivePeriod = (int)($period ?? 1);
        $this->targetPeriod = $targetPeriod > 0 ? $targetPeriod : (float)($period ?? 1);
    }

    public function hasRecurrence(): bool
    {
        return $this->recurrence !== null;
    }

    /**
     * The period used when checking whether the tag may appear again.
     */
    public function interval(): int
    {
        return $this->effectivePeriod;
    }

    /**
     * Is the tag allowed on that day (its own 'days' filter)?
     */
    public function isAllowedOn(DateTimeInterface $date): bool
    {
        if ($this->days === null) {
            return true;
        }
        return $this->days->allows($date);
    }
}

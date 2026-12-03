<?php
/**
 * Tag specification.
 *
 * A tag is defined either by a minimum interval ('period') or by a calendar
 * recurrence ('recurrence'). Optional properties:
 *   priority                 — tiebreaker (1..5, default 3)
 *   allowSameDayRepetition   — false (default): the tag cannot take two slots
 *                              on the same day
 *   onMiss                   — what to do when the tag lost its slot to a
 *                              higher priority tag: 'skip' (default) or 'shift'
 *   last                     — anchor fallback, used ONLY when the state has no
 *                              last occurrence for this tag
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
        string $onMiss
    ) {
        $this->code = $code;
        $this->action = $action;
        $this->period = $period;
        $this->recurrence = $recurrence;
        $this->last = $last;
        $this->priority = $priority;
        $this->allowSameDayRepetition = $allowSameDayRepetition;
        $this->onMiss = $onMiss;
    }

    public function hasRecurrence(): bool
    {
        return $this->recurrence !== null;
    }
}

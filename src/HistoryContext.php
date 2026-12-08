<?php
/**
 * Context passed to the history strategies.
 */
class HistoryContext
{
    public int $lookbackDays;

    /** First day of the window (inclusive). */
    public string $from;

    /** Last day of the window (inclusive). */
    public string $to;

    /** @var array<string, int> tag code => times it was scheduled inside the window */
    public array $counts = [];

    /** @var array<string, float> tag code => expected number of appearances */
    public array $expected = [];

    /** @var array<string, int> tag code => the days of the window the tag is allowed on */
    public array $matchingDays = [];

    /** Number of planned days inside the window (0 — the history is empty). */
    public int $plannedDays = 0;

    /** @var array<string, float> action => the number of slot-days available */
    public array $actionSupply = [];

    /** @var array<string, float> action => the number of appearances the tags want */
    public array $actionDemand = [];

    /**
     * Is the action oversubscribed (more tags want slots than there are)?
     */
    public function isOversubscribed(string $action): bool
    {
        $supply = $this->actionSupply[$action] ?? 0;
        $demand = $this->actionDemand[$action] ?? 0;

        return $demand > $supply;
    }

    public function __construct(int $lookbackDays, string $from, string $to)
    {
        $this->lookbackDays = $lookbackDays;
        $this->from = $from;
        $this->to = $to;
    }

    public function countOf(string $code): int
    {
        return $this->counts[$code] ?? 0;
    }

    public function expectedOf(string $code): float
    {
        return $this->expected[$code] ?? 0.0;
    }
}

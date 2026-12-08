<?php
/**
 * Slot specification: name, allowed actions, days it exists and its time
 * windows.
 */
class SlotSpec
{
    public string $name;
    /** @var array<int, string> */
    public array $actions;
    public DayRules $days;
    public SlotTime $time;

    /**
     * @param array<int, string> $actions
     */
    public function __construct(string $name, array $actions, DayRules $days, SlotTime $time)
    {
        $this->name = $name;
        $this->actions = $actions;
        $this->days = $days;
        $this->time = $time;
    }
}

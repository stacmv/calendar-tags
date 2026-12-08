<?php
/**
 * Applies the configured history strategies to the tags.
 */
class StrategyPipeline
{
    /** @var array<string, HistoryStrategy> */
    private array $strategies = [];

    public function __construct(array $names = [])
    {
        foreach ($names as $name) {
            $this->strategies[$name] = self::create($name);
        }
    }

    /**
     * @throws RuntimeException
     */
    public static function create(string $name): HistoryStrategy
    {
        switch ($name) {
            case 'balancePeriods':
                return new BalancePeriodsStrategy();
            case 'boostPriority':
                return new BoostPriorityStrategy();
            case 'none':
                return new NoStrategy();
        }

        throw new RuntimeException(
            "Неизвестная стратегия истории: '{$name}' "
            . "(доступны: balancePeriods, boostPriority, none)"
        );
    }

    /**
     * @param array<string, TagSpec> $tags
     * @return array{tags: array<string, TagSpec>, notes: array<int, string>}
     */
    public function apply(array $tags, HistoryContext $context): array
    {
        $notes = [];

        foreach ($this->strategies as $name => $strategy) {
            $result = $strategy->apply($tags, $context);
            $tags = $result['tags'];
            foreach ($result['notes'] as $note) {
                $notes[] = "[{$name}] {$note}";
            }
        }

        return ['tags' => $tags, 'notes' => $notes];
    }

    /**
     * How many times the tag could appear in the window with its current
     * interval: the earliest allowed day, then the next one that is far
     * enough from the previous one.
     *
     * @param array<int, string> $dates
     */
    public static function simulate(TagSpec $tag, array $dates): int
    {
        $count = 0;
        $last = null;

        foreach ($dates as $date) {
            if (!$tag->isAllowedOn(new DateTimeImmutable($date))) {
                continue;
            }
            if ($last !== null) {
                $gap = (int)floor((strtotime($date) - strtotime($last)) / 86400);
                if ($gap < $tag->interval()) {
                    continue;
                }
            }
            $count++;
            $last = $date;
        }

        return $count;
    }

    /**
     * Build the context from the history: how often each tag was scheduled
     * inside the lookback window.
     */
    public static function context(Config $config, History $history, string $today, ?int $lookback = null): HistoryContext
    {
        $lookback = $lookback ?? $config->lookbackDays;
        $from = (new DateTimeImmutable($today))->modify("-{$lookback} days")->format('Y-m-d');

        $context = new HistoryContext($lookback, $from, $today);

        // The days of the window — the tags with their own 'days' rules may
        // only appear on some of them.
        $windowDates = [];
        $cursor = new DateTimeImmutable($from);
        while ($cursor->format('Y-m-d') <= $today) {
            $windowDates[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }

        foreach ($history->planned as $date => $slots) {
            if ($date < $from || $date > $today) {
                continue;
            }
            $context->plannedDays++;
            foreach ($slots as $code) {
                if ($code === null) {
                    continue;
                }
                $context->counts[$code] = ($context->counts[$code] ?? 0) + 1;
            }
        }

        foreach ($config->tags as $code => $tag) {
            if ($tag->hasRecurrence() || $tag->targetPeriod <= 0) {
                continue;
            }

            $matching = 0;
            foreach ($windowDates as $date) {
                if ($tag->isAllowedOn(new DateTimeImmutable($date))) {
                    $matching++;
                }
            }

            $context->matchingDays[$code] = $matching;

            // How many times the tag could appear with its current interval
            // (the days it is allowed on limit the frequency).
            $achievable = self::simulate($tag, $windowDates);

            // The desired number: the target frequency, but not more than the
            // days of the tag allow.
            $desired = min(count($windowDates) / $tag->targetPeriod, $achievable);

            $context->expected[$code] = $desired;
            $context->actionDemand[$tag->action] = ($context->actionDemand[$tag->action] ?? 0) + $desired;
        }

        // How many slot-days the actions had inside the window.
        foreach ($history->planned as $date => $slots) {
            if ($date < $from || $date > $today) {
                continue;
            }
            foreach ($slots as $slotName => $code) {
                $spec = $config->slots[$slotName] ?? null;
                if ($spec === null) {
                    continue;
                }
                foreach ($spec->actions as $action) {
                    $context->actionSupply[$action] = ($context->actionSupply[$action] ?? 0) + 1;
                }
            }
        }

        return $context;
    }
}

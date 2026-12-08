<?php
/**
 * The scheduler: distributes tags over the slots of every day.
 *
 * Day algorithm:
 *   1. the slots that exist on that day (see DayRules);
 *   2. the candidates: tags whose period has passed and tags with a
 *      recurrence whose date has come;
 *   3. the slots are processed from the most restrictive to the least
 *      restrictive one; inside a slot the actions are shuffled and the best
 *      candidate wins (priority, then days since the last use, then random);
 *   4. a tag with a recurrence that lost its slot is handled by its 'onMiss'
 *      policy: skip or shift.
 */
class Scheduler
{
    private Config $config;

    private ?History $history;

    /** @var array<string, TagSpec> */
    private array $tags = [];

    /** @var array<string, array<string, TagSpec|null>> date => slot => tag */
    private array $schedule = [];

    /** @var array<string, ?string> code => date of the last placement */
    private array $lastUsed = [];

    /** @var array<string, string> code => first date in the schedule */
    private array $firstDates = [];

    /** @var array<string, string> code => first slot in the schedule */
    private array $firstSlots = [];

    /** @var array<string, array<int, string>> code => occurrence dates */
    private array $dueDates = [];

    /** @var array<string, string> code => anchor of the recurrence */
    private array $anchors = [];

    /** @var array<string, string> code => anchor to store in the state */
    private array $stateAnchors = [];

    /** @var array<int, string> */
    private array $notes = [];

    private int $seed = 0;

    private ?string $windowStart = null;

    public function __construct(Config $config, ?History $history = null, array $tags = [], array $notes = [])
    {
        $this->config = $config;
        $this->history = $history;
        $this->tags = $tags ?: $config->tags;
        $this->notes = $notes;
    }

    public function addNotes(array $notes): void
    {
        foreach ($notes as $note) {
            $this->notes[] = $note;
        }
    }

    /**
     * @return array<string, array<string, TagSpec|null>>
     */
    public function generate(string $startDate, int $days): array
    {
        $this->schedule = [];
        $this->lastUsed = [];
        $this->firstDates = [];
        $this->firstSlots = [];
        $this->dueDates = [];
        $this->anchors = [];

        $start = new DateTimeImmutable($startDate);
        $end = $start->modify('+' . ($days - 1) . ' days');
        $windowStart = $start->format('Y-m-d');
        $windowEnd = $end->format('Y-m-d');
        $today = date('Y-m-d');
        $this->windowStart = $windowStart;

        $this->seedLastUsed($windowStart);
        $this->computeRecurrences($windowStart, $windowEnd);

        $cursor = $start;
        for ($i = 0; $i < $days; $i++) {
            $dateStr = $cursor->format('Y-m-d');
            $assignment = $this->assignDay($cursor);
            $assignment = $this->applyCompatibility($cursor, $assignment);
            $assignment = $this->handleRequired($cursor, $assignment);
            $this->schedule[$dateStr] = $assignment;
            $this->applyAssignment($dateStr, $assignment);
            $cursor = $cursor->modify('+1 day');
        }

        $this->handleMissedTags($windowStart, $windowEnd, $today);

        return $this->schedule;
    }

    /**
     * The tags that are expected on this day but did not get a slot.
     *
     * The repair happens right away, so that the next days see the correct
     * last usage of the tags.
     *
     * @param array<string, TagSpec|null> $assignment
     * @return array<string, TagSpec|null>
     * @throws RuntimeException
     */
    private function handleRequired(DateTimeImmutable $date, array $assignment): array
    {
        $dateStr = $date->format('Y-m-d');

        foreach ($this->tags as $code => $tag) {
            if (!$tag->required || $tag->hasRecurrence()) {
                continue;
            }
            if (!$tag->isAllowedOn($date)) {
                continue;
            }
            if ($this->isPlacedIn($assignment, $code)) {
                continue;
            }

            if ($tag->onMiss === TagSpec::ON_MISS_SKIP) {
                $this->notes[] = "{$code}: пропущен {$dateStr} (required, onMiss=skip)";
                continue;
            }

            // Raise the priority and rebuild the day.
            $boosted = clone $tag;
            $boosted->priority = 999;

            $reassigned = $this->assignDay($date, $boosted);
            $reassigned = $this->applyCompatibility($date, $reassigned);
            $this->applyAssignment($dateStr, $reassigned, $assignment);
            $assignment = $reassigned;

            if (!$this->isPlacedIn($assignment, $code)) {
                throw new RuntimeException(
                    "Не удалось разместить обязательный тег '{$code}' ({$dateStr}): "
                    . "в этот день нет свободного слота для действия '{$tag->action}'. "
                    . "Исправьте конфигурацию (слот, дни, действия)."
                );
            }

            $this->notes[] = "{$code}: {$dateStr} — приоритет повышен, слот занят";
        }

        return $assignment;
    }

    private function isPlacedIn(array $assignment, string $code): bool
    {
        foreach ($assignment as $tag) {
            if ($tag !== null && $tag->code === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * Apply the compatibility rules to a day: a mutex conflict is resolved by
     * the priority (the loser drops out of the day), a 'together' pair where
     * only one of them made it in is reported.
     *
     * @param array<string, TagSpec|null> $assignment
     * @return array<string, TagSpec|null>
     */
    private function applyCompatibility(DateTimeImmutable $date, array $assignment): array
    {
        $rules = $this->config->rules;
        if ($rules->isEmpty()) {
            return $assignment;
        }

        $banned = [];

        for ($round = 0; $round < 5; $round++) {
            $placements = $this->placements($assignment);
            $conflict = null;

            foreach ($rules->mutexGroups as $group) {
                $inGroup = array_values(array_intersect($group, array_keys($placements)));
                if (count($inGroup) > 1) {
                    $conflict = $inGroup;
                    break;
                }
            }

            if ($conflict === null) {
                break;
            }

            $winner = $this->pickMutexWinner($conflict, $placements);
            foreach ($conflict as $code) {
                if ($code === $winner) {
                    continue;
                }
                $banned[] = $code;
                $this->notes[] = "{$code}: вытеснен из дня по правилу совместимости (mutex) — '{$winner}'";
            }

            $reassigned = $this->assignDay($date, null, $banned);
            $this->applyAssignment($date->format('Y-m-d'), $reassigned, $assignment);
            $assignment = $reassigned;
        }

        $placed = array_keys($this->placements($assignment));
        foreach ($rules->togetherPairs as $pair) {
            $hasA = in_array($pair[0], $placed, true);
            $hasB = in_array($pair[1], $placed, true);
            if ($hasA !== $hasB) {
                $this->notes[] = "правило together: '{$pair[0]}' и '{$pair[1]}' должны попасть в один день";
            }
        }

        return $assignment;
    }

    /**
     * The codes placed in a day and the position of their slot (the order of
     * the slots is the order of the processing: the most restrictive first).
     *
     * @param array<string, TagSpec|null> $assignment
     * @return array<string, int>
     */
    private function placements(array $assignment): array
    {
        $result = [];
        $position = 0;
        foreach ($assignment as $tag) {
            if ($tag !== null) {
                $result[$tag->code] = $position;
            }
            $position++;
        }

        return $result;
    }

    /**
     * The winner of a mutex conflict: a required tag first, then the priority,
     * then the more restrictive slot.
     *
     * @param array<int, string> $codes
     * @param array<string, int> $placements
     */
    private function pickMutexWinner(array $codes, array $placements): string
    {
        $best = null;
        $bestRequired = false;
        $bestPriority = -1;
        $bestPosition = PHP_INT_MAX;

        foreach ($codes as $code) {
            $tag = $this->tags[$code] ?? null;
            $required = $tag !== null && $tag->required;
            $priority = $tag !== null ? $tag->priority : 0;
            $position = $placements[$code] ?? PHP_INT_MAX;

            if (
                $best === null
                || ($required && !$bestRequired)
                || ($required === $bestRequired && $priority > $bestPriority)
                || ($required === $bestRequired && $priority === $bestPriority && $position < $bestPosition)
            ) {
                $best = $code;
                $bestRequired = $required;
                $bestPriority = $priority;
                $bestPosition = $position;
            }
        }

        return (string)$best;
    }

    /**
     * Seed the last usage of the tags from the history: only the days before
     * the start of the period are taken into account, the rest is recomputed.
     */
    private function seedLastUsed(string $windowStart): void
    {
        foreach ($this->tags as $code => $tag) {
            $last = null;
            if ($this->history !== null) {
                $last = $this->history->lastUsedBefore($code, $windowStart);
            }
            $this->lastUsed[$code] = $last;
        }
    }

    /**
     * Occurrence dates of the tags with a recurrence.
     */
    private function computeRecurrences(string $windowStart, string $windowEnd): void
    {
        foreach ($this->tags as $code => $tag) {
            if (!$tag->hasRecurrence()) {
                continue;
            }

            $anchor = null;
            if ($this->history !== null) {
                $anchor = $this->history->anchor($code);
            }
            if ($anchor === null) {
                $anchor = $tag->last;
            }

            $this->anchors[$code] = $anchor;
            $this->dueDates[$code] = $this->occurrenceDates($tag, $anchor, $windowStart, $windowEnd);
            $this->stateAnchors[$code] = $this->nextAnchor($tag, $anchor, $windowStart, $windowEnd);
        }
    }

    /**
     * The anchor to remember in the state: the last occurrence that is not
     * later than the end of the window.
     */
    private function nextAnchor(TagSpec $tag, ?string $anchor, string $windowStart, string $windowEnd): string
    {
        $recurrence = $tag->recurrence;

        if ($anchor === null || $anchor === '') {
            $dates = $this->occurrenceDates($tag, null, $windowStart, $windowEnd);
            return empty($dates) ? $windowStart : (string)end($dates);
        }

        $occurrences = $recurrence->occurrences($anchor, $anchor, $windowEnd);

        return empty($occurrences) ? $anchor : (string)end($occurrences);
    }

    /**
     * @return array<int, string>
     */
    private function occurrenceDates(TagSpec $tag, ?string $anchor, string $windowStart, string $windowEnd): array
    {
        $recurrence = $tag->recurrence;

        if ($anchor === null || $anchor === '') {
            // The event has never happened: it is due at the beginning of the window.
            $dates = [$windowStart];
            $cursor = $windowStart;
            for ($i = 0; $i < 500; $i++) {
                $next = $recurrence->shift($cursor);
                if ($next > $windowEnd) {
                    break;
                }
                $dates[] = $next;
                $cursor = $next;
            }
            return $dates;
        }

        $dates = $recurrence->occurrences($anchor, $anchor, $windowEnd);

        return array_values(array_filter($dates, function ($date) use ($windowStart) {
            return $date >= $windowStart;
        }));
    }

    /**
     * Distribute the tags over the slots of one day.
     *
     * @param array<int, string> $banned codes that must not be used (mutex)
     * @return array<string, TagSpec|null>
     */
    private function assignDay(DateTimeImmutable $date, ?TagSpec $boosted = null, array $banned = []): array
    {
        $dateStr = $date->format('Y-m-d');

        $slots = [];
        foreach ($this->config->slots as $name => $spec) {
            $decision = $spec->days->evaluate($date);
            if ($decision === false) {
                continue;
            }
            $slots[$name] = [
                'spec'    => $spec,
                'actions' => ($decision === true) ? $spec->actions : $decision,
            ];
        }

        uasort($slots, function ($a, $b) {
            return count($a['actions']) - count($b['actions']);
        });

        $assignment = [];
        $usedToday = [];

        foreach ($slots as $name => $slot) {
            $actions = $slot['actions'];
            shuffle($actions);

            $chosen = null;
            foreach ($actions as $action) {
                $candidates = $this->eligibleTags($action, $date, $usedToday, $boosted, $banned);
                if (empty($candidates)) {
                    continue;
                }
                $chosen = $this->selectBest($candidates, $date);
                if ($chosen !== null) {
                    break;
                }
            }

            $assignment[$name] = $chosen;
            if ($chosen !== null) {
                $usedToday[$chosen->code] = true;
            }
        }

        return $assignment;
    }

    /**
     * Tags that may take a slot of the given action.
     *
     * @param array<int, string> $banned codes that must not be used (mutex)
     * @return array<int, TagSpec>
     */
    private function eligibleTags(
        string $action,
        DateTimeImmutable $date,
        array $usedToday,
        ?TagSpec $boosted = null,
        array $banned = []
    ): array {
        $dateStr = $date->format('Y-m-d');
        $result = [];

        foreach ($this->config->actions[$action] ?? [] as $code) {
            if (in_array($code, $banned, true)) {
                continue;
            }

            $tag = $this->tags[$code] ?? null;
            if ($tag === null) {
                continue;
            }
            if ($boosted !== null && $boosted->code === $code) {
                $tag = $boosted;
            }

            if (!$tag->allowSameDayRepetition && isset($usedToday[$code])) {
                continue;
            }

            // The own days of the tag: it may only appear on them.
            if (!$tag->isAllowedOn($date)) {
                continue;
            }

            if ($tag->hasRecurrence()) {
                if (!in_array($dateStr, $this->dueDates[$code] ?? [], true)) {
                    continue;
                }
                $result[] = $tag;
                continue;
            }

            $last = $this->lastUsed[$code] ?? null;
            if ($last === null) {
                $result[] = $tag;
                continue;
            }

            $days = (int)floor(($date->format('U') - strtotime($last)) / 86400);
            if ($days >= $tag->interval()) {
                $result[] = $tag;
            }
        }

        return $result;
    }

    /**
     * The best candidate: priority, then days since the last use, then random.
     *
     * @param array<int, TagSpec> $candidates
     */
    private function selectBest(array $candidates, DateTimeImmutable $date): ?TagSpec
    {
        if (empty($candidates)) {
            return null;
        }

        $dateStr = $date->format('Y-m-d');

        usort($candidates, function (TagSpec $a, TagSpec $b) use ($dateStr) {
            if ($a->priority !== $b->priority) {
                return $b->priority - $a->priority;
            }

            $daysA = $this->daysSinceLastUse($a, $dateStr);
            $daysB = $this->daysSinceLastUse($b, $dateStr);

            if ($daysA !== $daysB) {
                return $daysB - $daysA;
            }

            return rand(-1, 1);
        });

        return $candidates[0];
    }

    private function daysSinceLastUse(TagSpec $tag, string $dateStr): int
    {
        if ($tag->hasRecurrence()) {
            $anchor = $this->anchors[$tag->code] ?? null;
            if ($anchor === null) {
                return 9999;
            }
            return (int)floor((strtotime($dateStr) - strtotime($anchor)) / 86400);
        }

        $last = $this->lastUsed[$tag->code] ?? null;
        if ($last === null) {
            return 9999;
        }

        return (int)floor((strtotime($dateStr) - strtotime($last)) / 86400);
    }

    /**
     * Remember the placement of a day.
     *
     * @param array<string, TagSpec|null> $assignment
     * @param array<string, TagSpec|null> $previous the assignment that is replaced
     */
    private function applyAssignment(string $dateStr, array $assignment, array $previous = []): void
    {
        $placed = [];
        foreach ($assignment as $tag) {
            if ($tag !== null) {
                $placed[] = $tag->code;
            }
        }

        // A tag that was replaced does not count as used any more.
        foreach ($previous as $tag) {
            if ($tag === null) {
                continue;
            }
            if (!in_array($tag->code, $placed, true)) {
                $this->restoreLastUsed($tag->code);
            }
        }

        foreach ($assignment as $slot => $tag) {
            if ($tag === null) {
                continue;
            }
            $this->lastUsed[$tag->code] = $dateStr;
            if (!isset($this->firstDates[$tag->code])) {
                $this->firstDates[$tag->code] = $dateStr;
                $this->firstSlots[$tag->code] = $slot;
            }
        }
    }

    /**
     * The last usage of a tag before the current period (the state).
     */
    private function restoreLastUsed(string $code): void
    {
        $last = null;
        if ($this->history !== null && $this->windowStart !== null) {
            $last = $this->history->lastUsedBefore($code, $this->windowStart);
        }
        $this->lastUsed[$code] = $last;
    }

    /**
     * Tags with a recurrence or marked as required that did not get a slot.
     *
     * @throws RuntimeException
     */
    private function handleMissedTags(string $windowStart, string $windowEnd, string $today): void
    {
        foreach ($this->tags as $code => $tag) {
            if ($tag->hasRecurrence()) {
                $due = $this->dueDates[$code] ?? [];
                if (empty($due)) {
                    continue;
                }

                $placed = false;
                foreach ($due as $date) {
                    if (isset($this->schedule[$date]) && $this->isPlaced($date, $code)) {
                        $placed = true;
                        break;
                    }
                }

                if ($placed) {
                    continue;
                }

                $dueDate = end($due);

                if ($tag->onMiss === TagSpec::ON_MISS_SKIP) {
                    $this->notes[] = "{$code}: срок {$dueDate} пропущен (onMiss=skip)";
                    continue;
                }

                $this->shiftTag($tag, $dueDate, $windowStart, $windowEnd, $today);
                continue;
            }

            if (!$tag->required) {
                continue;
            }
        }
    }

    private function isPlaced(string $date, string $code): bool
    {
        foreach ($this->schedule[$date] ?? [] as $tag) {
            if ($tag !== null && $tag->code === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * Move the tag to the nearest suitable slot.
     *
     * @throws RuntimeException
     */
    private function shiftTag(TagSpec $tag, string $dueDate, string $windowStart, string $windowEnd, string $today): void
    {
        $range = ShiftPlanner::range($tag, $dueDate, $windowStart, $windowEnd, $today, $this->anchors[$tag->code] ?? null);

        if ($this->placeInEmptySlot($tag, $range['from'], $range['to'])) {
            $this->notes[] = "{$tag->code}: срок {$dueDate} сдвинут в диапазон {$range['from']}..{$range['to']}";
            return;
        }

        // Nothing free nearby — raise the priority and rebuild the due day.
        $boosted = clone $tag;
        $boosted->priority = 999;

        $due = new DateTimeImmutable($dueDate);
        if ($dueDate >= $windowStart && $dueDate <= $windowEnd) {
            $previous = $this->schedule[$dueDate] ?? [];
            $assignment = $this->assignDay($due, $boosted);
            $assignment = $this->applyCompatibility($due, $assignment);
            $this->schedule[$dueDate] = $assignment;
            $this->applyAssignment($dueDate, $assignment, $previous);

            if ($this->isPlaced($dueDate, $tag->code)) {
                $this->notes[] = "{$tag->code}: срок {$dueDate} — приоритет повышен, слот занят";
                return;
            }
        }

        throw new RuntimeException(
            "Не удалось разместить тег '{$tag->code}' (срок {$dueDate}, onMiss=shift): "
            . "в диапазоне {$range['from']}..{$range['to']} нет свободного слота для действия '{$tag->action}'. "
            . "Исправьте конфигурацию (слот, дни, действия) или стратегию размещения."
        );
    }

    /**
     * Put the tag into a free slot of a nearby day.
     */
    private function placeInEmptySlot(TagSpec $tag, string $from, string $to): bool
    {
        $cursor = new DateTimeImmutable($from);

        while ($cursor->format('Y-m-d') <= $to) {
            $dateStr = $cursor->format('Y-m-d');
            $assignment = $this->schedule[$dateStr] ?? null;

            if ($assignment !== null) {
                foreach ($this->config->slots as $name => $spec) {
                    if (!isset($assignment[$name]) || $assignment[$name] !== null) {
                        continue;
                    }
                    $decision = $spec->days->evaluate($cursor);
                    if ($decision === false) {
                        continue;
                    }
                    $actions = ($decision === true) ? $spec->actions : $decision;
                    if (!in_array($tag->action, $actions, true)) {
                        continue;
                    }
                    if (!$tag->isAllowedOn($cursor)) {
                        continue;
                    }
                    $assignment[$name] = $tag;
                    $this->schedule[$dateStr] = $assignment;
                    $this->applyAssignment($dateStr, $assignment);
                    return true;
                }
            }

            $cursor = $cursor->modify('+1 day');
        }

        return false;
    }

    /**
     * @return array<string, array<string, TagSpec|null>>
     */
    public function schedule(): array
    {
        return $this->schedule;
    }

    /**
     * @return array<string, ?string>
     */
    public function lastUsed(): array
    {
        return $this->lastUsed;
    }

    /**
     * @return array<string, string>
     */
    public function firstDates(): array
    {
        return $this->firstDates;
    }

    /**
     * @return array<string, string>
     */
    public function firstSlots(): array
    {
        return $this->firstSlots;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function dueDates(): array
    {
        return $this->dueDates;
    }

    /**
     * Anchors to store in the state (the last occurrence of every recurring
     * tag).
     *
     * @return array<string, string>
     */
    public function stateAnchors(): array
    {
        return $this->stateAnchors;
    }

    /**
     * @return array<int, string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    public function setSeed(int $seed): void
    {
        $this->seed = $seed;
        mt_srand($seed);
        srand($seed);
    }
}

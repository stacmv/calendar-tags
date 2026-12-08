<?php
/**
 * Days a slot exists on — the rule engine.
 *
 * A slot's 'days' value is either a shortcut string or a list of rules; every
 * rule is an array with exactly one key:
 *
 *   ['daily'   => true]                  — every day
 *   ['weekday' => ['Mon','Wed','Fri']]   — days of week (ISO numbers, ru/en names, 'Mon-Fri' ranges)
 *   ['monthday' => [5, 20]]              — days of month (-1 = last day)
 *   ['nth'     => ['nth' => 1, 'weekday' => ['Sat','Sun'], 'in' => 'month']] — nth weekday of a month/year
 *   ['every'   => ['every' => 2, 'unit' => 'weeks', 'from' => <rule>]]      — base rule + interval
 *   ['dates'   => ['2026-12-01']]        — explicit dates (or ['from' => .., 'to' => ..])
 *   ['except'  => <rule>]                — subtraction
 *   ['dynamic' => callable|['cmd' => ..]] — decided at runtime
 *
 * Semantics: every rule is matched against the date. Positive rules ALLOW,
 * 'except' and a negative dynamic outcome DISALLOW, an abstaining dynamic
 * outcome says nothing. Disallow wins over allow; if no rule allows, the slot
 * does not exist that day.
 *
 * Anchors: a rule defines a sequence of days. 'every' needs an anchor — the
 * first day of the base rule's sequence that is not before the reference date
 * (config 'anchor', today when not set). The resolved anchor is stored in the
 * state (AnchorStore) so it does not drift between runs.
 */
class DayRules
{
    /** Rule matched and allows the slot. */
    const ALLOW = true;
    /** Rule has no opinion. */
    const ABSTAIN = null;
    /** Rule matched and forbids the slot. */
    const DISALLOW = false;

    /** @var array<int, array{kind: string, value: mixed, src: mixed}> */
    private array $rules;

    private string $reference;

    private ?AnchorStore $anchors;

    /** @var array<string, array{allow: bool, disallow: bool, actions: ?array}> */
    private array $cache = [];

    private string $slotName = '';

    /**
     * @param array<int, array{kind: string, value: mixed, src: mixed}> $rules
     */
    public function __construct(array $rules, string $reference, ?AnchorStore $anchors = null)
    {
        $this->rules = $rules;
        $this->reference = $reference;
        $this->anchors = $anchors;
    }

    /**
     * Build a rule set from a config value.
     *
     * @param mixed $spec
     * @throws InvalidArgumentException
     */
    public static function fromSpec($spec, string $reference, ?AnchorStore $anchors = null): self
    {
        if ($spec === null) {
            return new self([['kind' => 'daily', 'value' => true, 'src' => 'daily']], $reference, $anchors);
        }

        if (is_string($spec)) {
            return new self(self::parseShortcut($spec, $reference, $anchors), $reference, $anchors);
        }

        if (!is_array($spec)) {
            throw new InvalidArgumentException('Некорректное значение days: ' . var_export($spec, true));
        }

        if (array_is_list($spec)) {
            if (empty($spec)) {
                return new self([['kind' => 'daily', 'value' => true, 'src' => 'daily']], $reference, $anchors);
            }
            if (is_string($spec[0])) {
                return new self(
                    [['kind' => 'weekday', 'value' => ['weekdays' => self::parseWeekdays($spec)], 'src' => $spec]],
                    $reference,
                    $anchors
                );
            }
            $rules = [];
            foreach ($spec as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException('Некорректное правило days: ' . var_export($item, true));
                }
                $rules = array_merge($rules, self::parseRule($item, $reference, $anchors));
            }
            return new self($rules, $reference, $anchors);
        }

        return new self(self::parseRule($spec, $reference, $anchors), $reference, $anchors);
    }

    /**
     * @return array<int, array{kind: string, value: mixed, src: mixed}>
     * @throws InvalidArgumentException
     */
    private static function parseShortcut(string $spec, string $reference, ?AnchorStore $anchors): array
    {
        $spec = trim($spec);
        $lower = mb_strtolower($spec);

        if ($lower === '' || $lower === 'daily' || $lower === 'everyday' || $lower === 'all' || $lower === '*') {
            return [['kind' => 'daily', 'value' => true, 'src' => 'daily']];
        }
        if ($lower === 'weekdays') {
            return [['kind' => 'weekday', 'value' => ['weekdays' => [1, 2, 3, 4, 5]], 'src' => 'weekdays']];
        }
        if ($lower === 'weekends') {
            return [['kind' => 'weekday', 'value' => ['weekdays' => [6, 7]], 'src' => 'weekends']];
        }

        return [['kind' => 'weekday', 'value' => ['weekdays' => self::parseWeekdays($spec)], 'src' => $spec]];
    }

    /**
     * @return array<int, array{kind: string, value: mixed, src: mixed}>
     * @throws InvalidArgumentException
     */
    private static function parseRule(array $rule, string $reference, ?AnchorStore $anchors): array
    {
        $src = $rule;

        if (array_key_exists('daily', $rule)) {
            return [['kind' => 'daily', 'value' => true, 'src' => $src]];
        }

        if (array_key_exists('weekday', $rule)) {
            return [[
                'kind'  => 'weekday',
                'value' => ['weekdays' => self::parseWeekdays($rule['weekday'])],
                'src'   => $src,
            ]];
        }

        if (array_key_exists('monthday', $rule)) {
            $days = [];
            foreach (self::toList($rule['monthday']) as $item) {
                if (!is_numeric($item)) {
                    throw new InvalidArgumentException('Некорректное число месяца: ' . var_export($item, true));
                }
                $days[] = (int)$item;
            }
            return [['kind' => 'monthday', 'value' => ['days' => $days], 'src' => $src]];
        }

        if (array_key_exists('nth', $rule)) {
            $value = $rule['nth'];
            if (!is_array($value)) {
                throw new InvalidArgumentException('Некорректное правило nth: ожидается массив');
            }
            $in = (string)($value['in'] ?? 'month');
            if (!in_array($in, ['month', 'year'], true)) {
                throw new InvalidArgumentException("Некорректное 'in' в правиле nth: '{$in}' (month|year)");
            }
            return [[
                'kind'  => 'nth',
                'value' => [
                    'nth'     => (int)($value['nth'] ?? 1),
                    'weekday' => self::parseWeekdays($value['weekday'] ?? [1]),
                    'in'      => $in,
                ],
                'src'   => $src,
            ]];
        }

        if (array_key_exists('every', $rule)) {
            $value = $rule['every'];
            if (!is_array($value)) {
                throw new InvalidArgumentException('Некорректное правило every: ожидается массив');
            }
            $unit = (string)($value['unit'] ?? 'days');
            if (!in_array($unit, ['days', 'weeks', 'months', 'years'], true)) {
                throw new InvalidArgumentException("Некорректная единица интервала: '{$unit}' (days|weeks|months|years)");
            }
            if (!isset($value['from'])) {
                throw new InvalidArgumentException('Правилу every обязательно нужен базовый набор правил (from)');
            }
            return [[
                'kind'  => 'every',
                'value' => [
                    'every'  => max(1, (int)($value['every'] ?? 1)),
                    'unit'   => $unit,
                    'from'   => self::fromSpec($value['from'], $reference, $anchors),
                    'anchor' => isset($value['anchor']) ? (string)$value['anchor'] : null,
                ],
                'src'   => $src,
            ]];
        }

        if (array_key_exists('dates', $rule)) {
            return [['kind' => 'dates', 'value' => self::parseDates($rule['dates']), 'src' => $src]];
        }

        if (array_key_exists('except', $rule)) {
            return [[
                'kind'  => 'except',
                'value' => self::fromSpec($rule['except'], $reference, $anchors),
                'src'   => $src,
            ]];
        }

        if (array_key_exists('dynamic', $rule)) {
            $value = $rule['dynamic'];
            if (is_callable($value)) {
                return [['kind' => 'dynamic', 'value' => $value, 'src' => $src]];
            }
            if (is_array($value) && isset($value['cmd'])) {
                return [['kind' => 'dynamic', 'value' => ['cmd' => (string)$value['cmd']], 'src' => $src]];
            }
            throw new InvalidArgumentException(
                "Некорректное правило dynamic: ожидается callable или ['cmd' => '...']"
            );
        }

        throw new InvalidArgumentException('Неизвестное правило days: ' . implode(', ', array_keys($rule)));
    }

    /**
     * @param mixed $value
     * @return array<int, mixed>
     */
    private static function toList($value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }
        return array_map('trim', explode(',', (string)$value));
    }

    /**
     * @param mixed $value
     * @return array{dates: array<int, string>, from: ?string, to: ?string}
     * @throws InvalidArgumentException
     */
    private static function parseDates($value): array
    {
        $dates = [];
        $from = null;
        $to = null;

        foreach (self::toList($value) as $item) {
            if (!is_scalar($item)) {
                throw new InvalidArgumentException('Некорректная дата: ' . var_export($item, true));
            }
            $item = trim((string)$item);
            if ($item === '') {
                continue;
            }
            if (strpos($item, '..') !== false) {
                [$f, $t] = explode('..', $item, 2);
                $from = trim($f);
                $to = trim($t);
                continue;
            }
            if (preg_match('/^\d{4}-\d{2}$/', $item)) {
                $dates[] = $item . '-01';
                continue;
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $item)) {
                throw new InvalidArgumentException("Некорректная дата: '{$item}' (ожидается YYYY-MM-DD)");
            }
            $dates[] = $item;
        }

        return ['dates' => array_values(array_unique($dates)), 'from' => $from, 'to' => $to];
    }

    /**
     * Parse day-of-week names into ISO numbers (1 = Monday .. 7 = Sunday).
     * Accepts English (Mon, Monday), Russian (пн, понедельник) and numbers.
     *
     * @param mixed $value
     * @return array<int, int>
     * @throws InvalidArgumentException
     */
    public static function parseWeekdays($value): array
    {
        $result = [];

        foreach (self::toList($value) as $item) {
            if (!is_scalar($item)) {
                throw new InvalidArgumentException('Некорректный день недели: ' . var_export($item, true));
            }

            $item = trim((string)$item);
            if ($item === '') {
                continue;
            }

            if (strpos($item, '-') !== false && !preg_match('/^\d$/', $item)) {
                [$from, $to] = explode('-', $item, 2);
                $fromList = self::parseWeekdays($from);
                $toList = self::parseWeekdays($to);
                if (empty($fromList) || empty($toList)) {
                    throw new InvalidArgumentException("Некорректный диапазон дней недели: '{$item}'");
                }
                $start = $fromList[0];
                $end = $toList[0];
                if ($start <= $end) {
                    for ($d = $start; $d <= $end; $d++) {
                        $result[] = $d;
                    }
                } else {
                    for ($d = $start; $d <= 7; $d++) {
                        $result[] = $d;
                    }
                    for ($d = 1; $d <= $end; $d++) {
                        $result[] = $d;
                    }
                }
                continue;
            }

            $key = mb_strtolower($item);
            if (isset(self::WEEKDAYS[$key])) {
                $result[] = self::WEEKDAYS[$key];
                continue;
            }
            if (preg_match('/^\d$/u', $item)) {
                $n = (int)$item;
                if ($n >= 1 && $n <= 7) {
                    $result[] = $n;
                    continue;
                }
            }
            throw new InvalidArgumentException("Неизвестный день недели: '{$item}'");
        }

        $result = array_values(array_unique($result));
        sort($result);
        return $result;
    }

    private const WEEKDAYS = [
        'mo' => 1, 'mon' => 1, 'monday' => 1, 'пн' => 1, 'понедельник' => 1,
        'tu' => 2, 'tue' => 2, 'tues' => 2, 'tuesday' => 2, 'вт' => 2, 'вторник' => 2,
        'we' => 3, 'wed' => 3, 'wednesday' => 3, 'ср' => 3, 'среда' => 3,
        'th' => 4, 'thu' => 4, 'thur' => 4, 'thurs' => 4, 'thursday' => 4, 'чт' => 4, 'четверг' => 4,
        'fr' => 5, 'fri' => 5, 'friday' => 5, 'пт' => 5, 'пятница' => 5,
        'sa' => 6, 'sat' => 6, 'saturday' => 6, 'сб' => 6, 'суббота' => 6,
        'su' => 7, 'sun' => 7, 'sunday' => 7, 'вс' => 7, 'воскресенье' => 7,
    ];

    public function setAnchorStore(AnchorStore $store): void
    {
        $this->anchors = $store;
        foreach ($this->rules as $rule) {
            $this->propagateStore($rule['value']);
        }
    }

    public function setSlotName(string $name): void
    {
        $this->slotName = $name;
        foreach ($this->rules as $rule) {
            $this->propagateSlotName($rule['value']);
        }
    }

    private function propagateStore($value): void
    {
        if ($value instanceof self) {
            $value->setAnchorStore($this->anchors);
            return;
        }
        if (is_array($value) && isset($value['from']) && $value['from'] instanceof self) {
            $value['from']->setAnchorStore($this->anchors);
        }
    }

    private function propagateSlotName($value): void
    {
        if ($value instanceof self) {
            $value->setSlotName($this->slotName);
            return;
        }
        if (is_array($value) && isset($value['from']) && $value['from'] instanceof self) {
            $value['from']->setSlotName($this->slotName);
        }
    }

    /**
     * Evaluate the slot for a date.
     *
     * @return array|bool|null false — the slot is forbidden that day,
     *                       true  — the slot exists with its default actions,
     *                       array — the slot exists with the given actions.
     */
    public function evaluate(DateTimeInterface $date)
    {
        $key = $date->format('Y-m-d');
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->evaluateRules($date);
        }
        $result = $this->cache[$key];

        if ($result['disallow'] || !$result['allow']) {
            return false;
        }
        return $result['actions'] ?? true;
    }

    /**
     * Evaluate the slot ignoring the dynamic rules (used by the command line
     * probe, so that a dynamic command does not call itself).
     */
    public function evaluateStatic(DateTimeInterface $date)
    {
        $key = $date->format('Y-m-d') . '|static';
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->evaluateRules($date, true);
        }
        $result = $this->cache[$key];

        if ($result['disallow'] || !$result['allow']) {
            return false;
        }
        return $result['actions'] ?? true;
    }

    /**
     * Does any rule allow this date?
     */
    public function matches(DateTimeInterface $date): bool
    {
        $key = $date->format('Y-m-d');
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->evaluateRules($date);
        }
        $result = $this->cache[$key];
        return $result['allow'] && !$result['disallow'];
    }

    /**
     * Is the date allowed by the rules? (the same as matches(), but phrased
     * for the filters of the tags)
     */
    public function allows(DateTimeInterface $date): bool
    {
        return $this->matches($date);
    }

    /**
     * @return array{allow: bool, disallow: bool, actions: ?array}
     */
    private function evaluateRules(DateTimeInterface $date, bool $skipDynamic = false): array
    {
        // A rule set without positive rules (only exclusions) means "every
        // day except those"; a rule set with only dynamic rules leaves the
        // decision to them.
        $hasPositive = false;
        $hasDynamic = false;
        foreach ($this->rules as $rule) {
            if ($rule['kind'] === 'except') {
                continue;
            }
            if ($rule['kind'] === 'dynamic') {
                $hasDynamic = true;
                continue;
            }
            $hasPositive = true;
        }

        $allow = !$hasPositive && !$hasDynamic;
        $disallow = false;
        $actions = null;

        foreach ($this->rules as $rule) {
            if ($skipDynamic && $rule['kind'] === 'dynamic') {
                continue;
            }

            $result = $this->evalRule($rule, $date);

            if ($result === self::DISALLOW) {
                $disallow = true;
                continue;
            }
            if ($result === self::ABSTAIN) {
                continue;
            }
            if (is_array($result) && $actions === null) {
                $actions = $result;
            }
            $allow = true;
        }

        return ['allow' => $allow, 'disallow' => $disallow, 'actions' => $actions];
    }

    /**
     * @param array{kind: string, value: mixed, src: mixed} $rule
     * @return array|bool|null
     */
    private function evalRule(array $rule, DateTimeInterface $date)
    {
        switch ($rule['kind']) {
            case 'daily':
                return self::ALLOW;

            case 'weekday':
                return in_array((int)$date->format('N'), $rule['value']['weekdays'], true)
                    ? self::ALLOW
                    : self::ABSTAIN;

            case 'monthday':
                return $this->matchMonthday($rule['value']['days'], $date) ? self::ALLOW : self::ABSTAIN;

            case 'nth':
                return $this->matchNth($rule['value'], $date) ? self::ALLOW : self::ABSTAIN;

            case 'every':
                return $this->matchEvery($rule['value'], $rule['src'], $date);

            case 'dates':
                return $this->matchDates($rule['value'], $date) ? self::ALLOW : self::ABSTAIN;

            case 'except':
                /** @var self $sub */
                $sub = $rule['value'];
                return $sub->matches($date) ? self::DISALLOW : self::ABSTAIN;

            case 'dynamic':
                return $this->evalDynamic($rule['value'], $date);
        }

        return self::ABSTAIN;
    }

    /**
     * @param array<int, int> $days
     */
    private function matchMonthday(array $days, DateTimeInterface $date): bool
    {
        $day = (int)$date->format('j');
        $daysInMonth = (int)$date->format('t');

        foreach ($days as $d) {
            if ($d > 0) {
                if ($d === $day) {
                    return true;
                }
                continue;
            }
            $fromEnd = $daysInMonth + $d + 1;
            if ($fromEnd === $day) {
                return true;
            }
        }

        return false;
    }

    private function matchNth(array $value, DateTimeInterface $date): bool
    {
        $weekdays = $value['weekday'];
        $nth = (int)$value['nth'];
        $scope = $value['in'];

        if ($scope === 'year') {
            $start = new DateTimeImmutable($date->format('Y') . '-01-01');
            $end = new DateTimeImmutable($date->format('Y') . '-12-31');
        } else {
            $start = new DateTimeImmutable($date->format('Y-m') . '-01');
            $end = new DateTimeImmutable($date->format('Y-m-t'));
        }

        $matches = [];
        $cursor = $start;
        while ($cursor <= $end) {
            if (in_array((int)$cursor->format('N'), $weekdays, true)) {
                $matches[] = $cursor->format('Y-m-d');
            }
            $cursor = $cursor->modify('+1 day');
        }

        if (empty($matches)) {
            return false;
        }

        $index = $nth > 0 ? $nth - 1 : count($matches) + $nth;
        if (!isset($matches[$index])) {
            return false;
        }

        return $matches[$index] === $date->format('Y-m-d');
    }

    /**
     * @param array{dates: array<int, string>, from: ?string, to: ?string} $value
     */
    private function matchDates(array $value, DateTimeInterface $date): bool
    {
        $day = $date->format('Y-m-d');
        if (!empty($value['dates']) && in_array($day, $value['dates'], true)) {
            return true;
        }
        if (!empty($value['from']) && !empty($value['to'])) {
            $from = new DateTimeImmutable($value['from']);
            $to = new DateTimeImmutable($value['to']);
            $cur = new DateTimeImmutable($day);
            return $cur >= $from && $cur <= $to;
        }
        return false;
    }

    /**
     * Base rule + interval counted from the anchor.
     *
     * @return array|bool|null
     */
    private function matchEvery(array $value, $src, DateTimeInterface $date)
    {
        /** @var self $base */
        $base = $value['from'];

        if (!$base->matches($date)) {
            return self::ABSTAIN;
        }

        $anchor = $this->resolveAnchor($value, $base, $src);
        $anchorDate = new DateTimeImmutable($anchor);
        $diff = $this->unitDiff($value['unit'], $anchorDate, $date);

        if ($diff === null || $diff < 0) {
            return self::ABSTAIN;
        }

        return ($diff % $value['every'] === 0) ? self::ALLOW : self::ABSTAIN;
    }

    /**
     * Resolve (and remember) the anchor of an 'every' rule.
     *
     * @throws RuntimeException
     */
    private function resolveAnchor(array $value, self $base, $src): string
    {
        $key = 'every:' . sha1(self::canonical($src));

        if ($this->anchors !== null) {
            $stored = $this->anchors->get($key);
            if ($stored !== null && $stored !== '') {
                return $stored;
            }
        }

        $reference = $value['anchor'] ?? $this->reference;
        $candidate = $this->findFirstMatch($base, $reference);

        if ($candidate === null) {
            throw new RuntimeException(
                "Не удалось найти якорь для правила every (база не срабатывает ни разу с {$reference})"
            );
        }

        if ($this->anchors !== null) {
            $this->anchors->set($key, $candidate);
        }

        return $candidate;
    }

    /**
     * First date on or after $reference that matches the base rule.
     */
    private function findFirstMatch(self $base, string $reference): ?string
    {
        $cursor = new DateTimeImmutable($reference);
        for ($i = 0; $i < 3660; $i++) {
            if ($base->matches($cursor)) {
                return $cursor->format('Y-m-d');
            }
            $cursor = $cursor->modify('+1 day');
        }
        return null;
    }

    private function unitDiff(string $unit, DateTimeImmutable $anchor, DateTimeInterface $date): ?int
    {
        $days = (int)floor(($date->format('U') - $anchor->format('U')) / 86400);

        switch ($unit) {
            case 'days':
                return $days;
            case 'weeks':
                return (int)floor($days / 7);
            case 'months':
                $a = (int)$anchor->format('Y') * 12 + (int)$anchor->format('m');
                $b = (int)$date->format('Y') * 12 + (int)$date->format('m');
                return $b - $a;
            case 'years':
                return (int)$date->format('Y') - (int)$anchor->format('Y');
        }

        return null;
    }

    /**
     * @return array|bool|null
     */
    private function evalDynamic($value, DateTimeInterface $date)
    {
        if (is_array($value) && isset($value['cmd'])) {
            return $this->runCommand((string)$value['cmd'], $date);
        }

        if (!is_callable($value)) {
            return self::ABSTAIN;
        }

        $result = call_user_func($value, $date);

        if ($result === null) {
            return self::ABSTAIN;
        }
        if ($result === false) {
            return self::DISALLOW;
        }
        if ($result === true) {
            return self::ALLOW;
        }
        if (is_array($result)) {
            return array_values($result);
        }

        return self::ABSTAIN;
    }

    /**
     * Run an external command.
     *
     * Exit code 0 — the slot is allowed; 1 — forbidden; 2 — no opinion.
     * stdout may list the allowed actions ('A,V').
     *
     * The slot name is passed in the environment (CALENDAR_TAGS_SLOT) because
     * command line arguments mangle non-ASCII text on Windows.
     *
     * @return array|bool|null
     */
    private function runCommand(string $cmd, DateTimeInterface $date)
    {
        $dateStr = $date->format('Y-m-d');
        $command = str_replace('{date}', $dateStr, $cmd);

        $env = getenv();
        $env['CALENDAR_TAGS_DATE'] = $dateStr;
        $env['CALENDAR_TAGS_SLOT'] = $this->slotName;
        $env['CALENDAR_TAGS_DEPTH'] = (string)((int)(getenv('CALENDAR_TAGS_DEPTH') ?: 0) + 1);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            return self::ABSTAIN;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode === 1) {
            return self::DISALLOW;
        }
        if ($exitCode === 2) {
            return self::ABSTAIN;
        }
        if ($exitCode !== 0) {
            return self::ABSTAIN;
        }

        $out = trim((string)$stdout);
        if ($out === '') {
            return self::ALLOW;
        }

        $lower = mb_strtolower($out);
        if (in_array($lower, ['no', 'false', 'off', '0'], true)) {
            return self::DISALLOW;
        }
        if (in_array($lower, ['yes', 'true', 'on', '1', 'ok'], true)) {
            return self::ALLOW;
        }

        $tokens = preg_split('/[\s,;]+/', $out);
        $actions = [];
        foreach ($tokens as $token) {
            $token = trim((string)$token);
            if ($token !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $token)) {
                $actions[] = $token;
            }
        }

        return empty($actions) ? self::ALLOW : $actions;
    }

    /**
     * Stable serialization of a rule (for anchor keys).
     */
    public static function canonical($value): string
    {
        if ($value instanceof self) {
            return self::canonicalRules($value->rules);
        }
        if (is_array($value)) {
            $copy = [];
            foreach ($value as $key => $item) {
                $copy[$key] = self::canonical($item);
            }
            if (array_is_list($copy)) {
                return '[' . implode(',', $copy) . ']';
            }
            ksort($copy);
            $parts = [];
            foreach ($copy as $key => $item) {
                $parts[] = $key . ':' . $item;
            }
            return '{' . implode(',', $parts) . '}';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        return '?';
    }

    private static function canonicalRules(array $rules): string
    {
        $parts = [];
        foreach ($rules as $rule) {
            $parts[] = $rule['kind'] . ':' . self::canonical($rule['src']);
        }
        return implode(';', $parts);
    }

    /**
     * Short human-readable description of the rules.
     */
    public function describe(): string
    {
        $parts = [];
        foreach ($this->rules as $rule) {
            switch ($rule['kind']) {
                case 'daily':
                    $parts[] = 'ежедневно';
                    break;
                case 'weekday':
                    $names = [];
                    foreach ($rule['value']['weekdays'] as $n) {
                        $names[] = self::weekdayName((int)$n);
                    }
                    $parts[] = 'дни недели: ' . implode(',', $names);
                    break;
                case 'monthday':
                    $parts[] = 'числа месяца: ' . implode(',', $rule['value']['days']);
                    break;
                case 'nth':
                    $names = [];
                    foreach ($rule['value']['weekday'] as $n) {
                        $names[] = self::weekdayName((int)$n);
                    }
                    $parts[] = ($rule['value']['nth'] > 0 ? $rule['value']['nth'] : 'последняя')
                        . ' ' . implode(',', $names) . ' ' . $rule['value']['in'];
                    break;
                case 'every':
                    $parts[] = 'каждые ' . $rule['value']['every'] . ' ' . $rule['value']['unit'];
                    break;
                case 'dates':
                    $value = $rule['value'];
                    $parts[] = !empty($value['from']) && !empty($value['to'])
                        ? 'даты: ' . $value['from'] . '..' . $value['to']
                        : 'даты: ' . implode(',', $value['dates']);
                    break;
                case 'except':
                    $parts[] = 'кроме: ' . ($rule['value'] instanceof self ? $rule['value']->describe() : '?');
                    break;
                case 'dynamic':
                    $parts[] = 'динамически';
                    break;
            }
        }
        return empty($parts) ? 'ежедневно' : implode('; ', $parts);
    }

    private static function weekdayName(int $n): string
    {
        $names = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
        return $names[$n] ?? (string)$n;
    }
}

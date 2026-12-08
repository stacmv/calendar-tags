<?php
/**
 * Configuration: loading, normalization and validation.
 *
 * Config shape:
 *
 *   'slots' => [
 *       'Утро' => [
 *           'actions' => ['EDU', 'R'],          // required
 *           'days'    => 'daily',               // optional, default daily
 *           'time'    => '08:00-09:30',         // optional, default whole day
 *       ],
 *   ],
 *   'actions' => [
 *       ['EDU' => ['tags' => [
 *           ['code' => 'EDU-BOOK-AI', 'period' => 6, 'priority' => 5],
 *       ]]],
 *   ],
 *   'paths'     => ['calendar' => '/path/to/calendar.md'],
 *   'state'     => ['schedule' => 'state/schedule.json', 'history' => 'state/history.json'],
 *   'history'   => ['lookbackDays' => 30, 'keepDays' => 180, 'strategies' => ['balancePeriods']],
 *   'timezone'  => 'Europe/Moscow',
 *   'anchor'    => null,                       // null → today
 */
class Config
{
    /** @var array<string, SlotSpec> */
    public array $slots = [];

    /** @var array<string, TagSpec> */
    public array $tags = [];

    /** @var array<string, array<int, string>> action => tag codes */
    public array $actions = [];

    public string $timezone = 'Europe/Moscow';

    public ?string $anchor = null;

    /** @var array<string, string> */
    public array $paths = [];

    public string $scheduleFile = 'state/schedule.json';

    public string $historyFile = 'state/history.json';

    public int $lookbackDays = 30;

    public int $keepDays = 180;

    /** @var array<int, string> */
    public array $strategies = ['balancePeriods'];

    /** Compatibility rules between the tags. */
    public CompatibilityRules $rules;

    /** @var array<int, string> the problems of the config that are not fatal */
    public array $warnings = [];

    public string $root;

    private function __construct(string $root)
    {
        $this->root = $root;
        $this->rules = new CompatibilityRules();
    }

    /**
     * @throws RuntimeException
     */
    public static function load(string $file): self
    {
        if (!file_exists($file)) {
            throw new RuntimeException(
                "Файл конфигурации не найден: {$file}\n"
                . "Скопируйте config/config.example.php в config/config.php и настройте его."
            );
        }

        $data = require $file;
        if (!is_array($data)) {
            throw new RuntimeException("Файл конфигурации {$file} должен возвращать массив");
        }

        $config = new self(dirname($file, 2));
        // The paths first: the tags of an action may be computed by a callable
        // that reads them.
        $config->parseMisc($data);
        $config->parseSlots($data);
        $config->parseActions($data);

        if (isset($data['rules'])) {
            if (!is_array($data['rules'])) {
                throw new RuntimeException("Раздел 'rules' должен быть списком правил");
            }
            $config->rules = CompatibilityRules::parse($data['rules'], $config->tags);
        }

        return $config;
    }

    /**
     * @throws RuntimeException
     */
    private function parseSlots(array $data): void
    {
        if (!isset($data['slots']) || !is_array($data['slots'])) {
            throw new RuntimeException("В конфигурации нет раздела 'slots'");
        }

        $reference = $data['anchor'] ?? null;

        foreach ($data['slots'] as $name => $spec) {
            if (!is_string($name) || trim($name) === '') {
                throw new RuntimeException('Имя слота должно быть непустой строкой');
            }

            if (is_array($spec) && array_is_list($spec)) {
                throw new RuntimeException(
                    "Слот '{$name}': старый формат (список действий) больше не поддерживается — "
                    . "используйте ['actions' => [...], 'days' => ..., 'time' => ...]"
                );
            }

            if (!is_array($spec) || !isset($spec['actions']) || !is_array($spec['actions'])) {
                throw new RuntimeException("Слот '{$name}': отсутствует обязательный ключ 'actions'");
            }

            $actions = [];
            foreach ($spec['actions'] as $action) {
                if (!is_string($action) || trim($action) === '') {
                    throw new RuntimeException("Слот '{$name}': некорректное действие " . var_export($action, true));
                }
                $actions[] = strtoupper(trim($action));
            }
            if (empty($actions)) {
                throw new RuntimeException("Слот '{$name}': список 'actions' пуст");
            }

            $days = DayRules::fromSpec($spec['days'] ?? null, $reference ?: date('Y-m-d'));
            $days->setSlotName($name);

            $this->slots[$name] = new SlotSpec($name, $actions, $days, SlotTime::parse($spec['time'] ?? null));
        }

        if (empty($this->slots)) {
            throw new RuntimeException("В конфигурации нет ни одного слота");
        }
    }

    /**
     * @throws RuntimeException
     */
    private function parseActions(array $data): void
    {
        if (!isset($data['actions']) || !is_array($data['actions'])) {
            throw new RuntimeException("В конфигурации нет раздела 'actions'");
        }

        foreach ($data['actions'] as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Раздел actions: ожидается список вида [\'EDU\' => [\'tags\' => [...]]]');
            }
            foreach ($entry as $action => $actionSpec) {
                if (!is_string($action) || trim($action) === '') {
                    throw new RuntimeException('Раздел actions: некорректный код действия');
                }
                $action = strtoupper(trim($action));

                if (!is_array($actionSpec) || !isset($actionSpec['tags'])) {
                    throw new RuntimeException("Действие '{$action}': ожидается ключ 'tags' со списком тегов");
                }

                $tagList = $actionSpec['tags'];

                // The tags of an action may be computed at runtime: a callable
                // returns the list of the tag definitions.
                if (is_callable($tagList)) {
                    $tagList = call_user_func($tagList, $this);
                    if (!is_array($tagList)) {
                        throw new RuntimeException(
                            "Действие '{$action}': callable должен вернуть массив тегов"
                        );
                    }
                }

                $codes = [];
                foreach ($tagList as $tagDef) {
                    $tag = $this->parseTag($action, $tagDef);
                    if (isset($this->tags[$tag->code])) {
                        throw new RuntimeException("Тег '{$tag->code}' объявлен дважды");
                    }
                    $this->tags[$tag->code] = $tag;
                    $codes[] = $tag->code;
                }

                $this->actions[$action] = array_merge($this->actions[$action] ?? [], $codes);
            }
        }

        if (empty($this->tags)) {
            throw new RuntimeException("В конфигурации нет ни одного тега");
        }
    }

    /**
     * @throws RuntimeException
     */
    private function parseTag(string $action, $tagDef): TagSpec
    {
        if (!is_array($tagDef)) {
            throw new RuntimeException("Действие '{$action}': некорректное описание тега");
        }
        if (isset($tagDef['name'])) {
            $code = isset($tagDef['code']) && is_string($tagDef['code']) ? $tagDef['code'] : '?';
            throw new RuntimeException(
                "Тег '{$code}': поле 'name' больше не поддерживается — удалите его "
                . "(идентификация только по коду)"
            );
        }
        if (!isset($tagDef['code']) || !is_string($tagDef['code']) || trim($tagDef['code']) === '') {
            throw new RuntimeException("Действие '{$action}': тег без поля 'code'");
        }

        $code = trim($tagDef['code']);
        $prefix = strtoupper(explode('-', $code)[0]);
        if ($prefix !== $action) {
            // Legacy: the code of a tag does not have to start with its action.
            $this->warnings[] = "Тег '{$code}': первый сегмент кода ('{$prefix}') не совпадает с действием '{$action}'";
        }

        $hasPeriod = isset($tagDef['period']);
        $hasTimes = isset($tagDef['times']);
        $hasRecurrence = isset($tagDef['recurrence']);

        $given = array_filter([
            'period'     => $hasPeriod,
            'times'      => $hasTimes,
            'recurrence' => $hasRecurrence,
        ]);

        if (count($given) > 1) {
            throw new RuntimeException(
                "Тег '{$code}': заданы " . implode(' и ', array_keys($given))
                . ' — нужен ровно один способ задать частоту'
            );
        }
        if (empty($given)) {
            throw new RuntimeException(
                "Тег '{$code}': не задан ни 'period', ни 'times', ни 'recurrence'"
            );
        }

        $period = null;
        $recurrence = null;
        $fromTimes = false;
        $targetPeriod = 0.0;

        if ($hasPeriod) {
            if (!is_numeric($tagDef['period']) || (int)$tagDef['period'] < 1) {
                throw new RuntimeException("Тег '{$code}': 'period' должен быть положительным числом");
            }
            $period = (int)$tagDef['period'];
            $targetPeriod = (float)$period;
        } elseif ($hasTimes) {
            [$period, $targetPeriod] = self::parseTimes($tagDef['times'], $code);
            $fromTimes = true;
        } else {
            try {
                $recurrence = Recurrence::parse($tagDef['recurrence']);
            } catch (InvalidArgumentException $e) {
                throw new RuntimeException("Тег '{$code}': {$e->getMessage()}");
            }
        }

        $last = null;
        if (isset($tagDef['last'])) {
            if (!is_string($tagDef['last']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tagDef['last'])) {
                throw new RuntimeException("Тег '{$code}': 'last' должен быть датой в формате YYYY-MM-DD");
            }
            $last = $tagDef['last'];
        }

        $priority = isset($tagDef['priority']) ? (int)$tagDef['priority'] : 3;
        if ($priority < 1 || $priority > 5) {
            throw new RuntimeException("Тег '{$code}': 'priority' должен быть в диапазоне 1..5");
        }

        $sameDay = isset($tagDef['allowSameDayRepetition'])
            ? (bool)$tagDef['allowSameDayRepetition']
            : false;

        $required = isset($tagDef['required']) ? (bool)$tagDef['required'] : false;

        $days = null;
        if (isset($tagDef['days'])) {
            $days = DayRules::fromSpec($tagDef['days'], $this->referenceDate());
        }

        $onMiss = isset($tagDef['onMiss']) ? (string)$tagDef['onMiss'] : null;
        if ($onMiss === null) {
            // A required tag is expected on its days: it is shifted to the
            // nearest suitable slot instead of being dropped silently.
            $onMiss = $required ? TagSpec::ON_MISS_SHIFT : TagSpec::ON_MISS_SKIP;
        }
        if (!in_array($onMiss, [TagSpec::ON_MISS_SKIP, TagSpec::ON_MISS_SHIFT], true)) {
            throw new RuntimeException("Тег '{$code}': 'onMiss' должен быть 'skip' или 'shift'");
        }

        return new TagSpec(
            $code,
            $action,
            $period,
            $recurrence,
            $last,
            $priority,
            $sameDay,
            $onMiss,
            $days,
            $required,
            $fromTimes,
            $targetPeriod
        );
    }

    /**
     * Parse a frequency: '2-3/week', '3/week', '1 per month'.
     *
     * @param mixed $spec
     * @return array{0: int, 1: float} the period (the strict limit) and the
     *                               target period (the middle of the range)
     * @throws RuntimeException
     */
    private static function parseTimes($spec, string $code): array
    {
        $text = trim((string)$spec);

        if (!preg_match('/^(\d+)(?:\s*-\s*(\d+))?\s*(?:\/|per\s+)(day|week|month|year)s?$/iu', $text, $m)) {
            throw new RuntimeException(
                "Тег '{$code}': некорректная частота '{$text}' (ожидается '2-3/week', '3/week', '1 per month')"
            );
        }

        $low = (int)$m[1];
        $high = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : $low;
        $unit = strtolower($m[3]);

        if ($low < 1 || $high < 1) {
            throw new RuntimeException("Тег '{$code}': частота '{$text}' должна быть положительной");
        }
        if ($high < $low) {
            [$low, $high] = [$high, $low];
        }

        $unitDays = ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 365][$unit];

        // The minimum interval between two appearances. The rounding is down:
        // a tag with its own days (Mon, Wed, Fri) must be able to appear on
        // every one of them, and the gaps between such days are shorter than
        // the average one.
        $period = max(1, (int)floor($unitDays / $high));
        // The target: the middle of the range (what the balance aims at).
        $target = $unitDays / (($low + $high) / 2);

        return [$period, $target];
    }

    /**
     * @throws RuntimeException
     */
    private function parseMisc(array $data): void
    {
        if (isset($data['timezone'])) {
            $this->timezone = (string)$data['timezone'];
        }

        if (isset($data['anchor'])) {
            $anchor = $data['anchor'];
            if ($anchor !== null && (!is_string($anchor) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchor))) {
                throw new RuntimeException("'anchor' должен быть датой в формате YYYY-MM-DD или null");
            }
            $this->anchor = $anchor;
        }

        if (isset($data['paths']) && is_array($data['paths'])) {
            foreach ($data['paths'] as $key => $path) {
                $this->paths[(string)$key] = $this->absolutize((string)$path);
            }
        }

        if (isset($data['state']) && is_array($data['state'])) {
            if (isset($data['state']['schedule'])) {
                $this->scheduleFile = $this->absolutize((string)$data['state']['schedule']);
            }
            if (isset($data['state']['history'])) {
                $this->historyFile = $this->absolutize((string)$data['state']['history']);
            }
        }

        if (isset($data['history']) && is_array($data['history'])) {
            if (isset($data['history']['lookbackDays'])) {
                $this->lookbackDays = max(1, (int)$data['history']['lookbackDays']);
            }
            if (isset($data['history']['keepDays'])) {
                $this->keepDays = max(1, (int)$data['history']['keepDays']);
            }
            if (isset($data['history']['strategies'])) {
                if (!is_array($data['history']['strategies'])) {
                    throw new RuntimeException("'history.strategies' должен быть списком названий стратегий");
                }
                $this->strategies = array_values(array_map('strval', $data['history']['strategies']));
            }
        }
    }

    private function absolutize(string $path): string
    {
        if ($path === '') {
            return $path;
        }
        if (preg_match('#^[a-zA-Z]:[\\\\/]#', $path) || str_starts_with($path, '/')) {
            return $path;
        }
        return $this->root . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }

    /**
     * Reference date used to resolve rule anchors.
     */
    public function referenceDate(): string
    {
        return $this->anchor ?? date('Y-m-d');
    }

    public function bindAnchorStore(AnchorStore $store): void
    {
        foreach ($this->slots as $slot) {
            $slot->days->setAnchorStore($store);
        }
    }
}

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

    public string $root;

    private function __construct(string $root)
    {
        $this->root = $root;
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
        $config->parseSlots($data);
        $config->parseActions($data);
        $config->parseMisc($data);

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

            $days = SlotDays::fromSpec($spec['days'] ?? null, $reference ?: date('Y-m-d'));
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

                if (!is_array($actionSpec) || !isset($actionSpec['tags']) || !is_array($actionSpec['tags'])) {
                    throw new RuntimeException("Действие '{$action}': ожидается ключ 'tags' со списком тегов");
                }

                $codes = [];
                foreach ($actionSpec['tags'] as $tagDef) {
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
            throw new RuntimeException(
                "Тег '{$code}': первый сегмент кода ('{$prefix}') не совпадает с действием '{$action}'"
            );
        }

        $hasPeriod = isset($tagDef['period']);
        $hasRecurrence = isset($tagDef['recurrence']);

        if ($hasPeriod && $hasRecurrence) {
            throw new RuntimeException("Тег '{$code}': заданы и 'period', и 'recurrence' — нужно что-то одно");
        }
        if (!$hasPeriod && !$hasRecurrence) {
            throw new RuntimeException("Тег '{$code}': не задан ни 'period', ни 'recurrence'");
        }

        $period = null;
        $recurrence = null;

        if ($hasPeriod) {
            if (!is_numeric($tagDef['period']) || (int)$tagDef['period'] < 1) {
                throw new RuntimeException("Тег '{$code}': 'period' должен быть положительным числом");
            }
            $period = (int)$tagDef['period'];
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

        $onMiss = isset($tagDef['onMiss']) ? (string)$tagDef['onMiss'] : TagSpec::ON_MISS_SKIP;
        if (!in_array($onMiss, [TagSpec::ON_MISS_SKIP, TagSpec::ON_MISS_SHIFT], true)) {
            throw new RuntimeException("Тег '{$code}': 'onMiss' должен быть 'skip' или 'shift'");
        }

        return new TagSpec($code, $action, $period, $recurrence, $last, $priority, $sameDay, $onMiss);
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

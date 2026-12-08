<?php
/**
 * Calendar Tag Scheduler — command line entry point.
 *
 * Commands:
 *   up       [--start=YYYY-MM-DD] [--days=30] [--lookback=30] [--strategies=a,b] [--seed=N]
 *           generate a schedule, ask for confirmation and repeat until it is
 *           accepted; the accepted schedule is written to the state file.
 *   generate [--start=YYYY-MM-DD] [--days=30] [--seed=N] [--yes]
 *           generate a schedule and write it to the state file right away.
 *   show     [--from=YYYY-MM-DD] [--to=YYYY-MM-DD]
 *           print the stored schedule.
 *   ics      [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--out=FILE]
 *           export the stored schedule as an all-day ICS file.
 *   history
 *           print the state summary.
 *   slots    [--from=YYYY-MM-DD] [--days=30]
 *           print which slots exist on which day (rule debugging).
 */

// ==================== POLYFILLS ====================

if (!function_exists('mb_strlen')) {
    function mb_strlen($str, $encoding = 'UTF-8')
    {
        return strlen(utf8_decode($str));
    }
}

if (!function_exists('mb_strwidth')) {
    function mb_strwidth($str, $encoding = 'UTF-8')
    {
        $str = preg_replace('/[\x00-\x1F\x7F]/u', '', $str);
        if (preg_match_all('/./su', $str, $matches)) {
            return count($matches[0]);
        }
        return 0;
    }
}

// ==================== BOOTSTRAP ====================

require_once __DIR__ . '/src/AnchorStore.php';
require_once __DIR__ . '/src/Recurrence.php';
require_once __DIR__ . '/src/SlotTime.php';
require_once __DIR__ . '/src/DayRules.php';
require_once __DIR__ . '/src/TagSpec.php';
require_once __DIR__ . '/src/SlotSpec.php';
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/CompatibilityRules.php';
require_once __DIR__ . '/src/WeeklyProjects.php';
require_once __DIR__ . '/src/History.php';
require_once __DIR__ . '/src/HistoryContext.php';
require_once __DIR__ . '/src/HistoryStrategy.php';
require_once __DIR__ . '/src/BalancePeriodsStrategy.php';
require_once __DIR__ . '/src/BoostPriorityStrategy.php';
require_once __DIR__ . '/src/NoStrategy.php';
require_once __DIR__ . '/src/StrategyPipeline.php';
require_once __DIR__ . '/src/PeriodMath.php';
require_once __DIR__ . '/src/ShiftPlanner.php';
require_once __DIR__ . '/src/Scheduler.php';
require_once __DIR__ . '/src/ScheduleFile.php';
require_once __DIR__ . '/src/IcsWriter.php';
require_once __DIR__ . '/src/ObsidianCalendar.php';
require_once __DIR__ . '/src/Output.php';

const EXIT_OK = 0;
const EXIT_ERROR = 1;

/**
 * Parse --key=value options and positional arguments.
 *
 * @param array<int, string> $argv
 * @return array{command: string, options: array<string, string|bool>, positional: array<int, string>}
 */
function parseArguments(array $argv): array
{
    $args = array_slice($argv, 1);
    $command = 'help';
    $options = [];
    $positional = [];

    foreach ($args as $arg) {
        if (str_starts_with($arg, '--')) {
            $body = substr($arg, 2);
            if (str_contains($body, '=')) {
                [$key, $value] = explode('=', $body, 2);
                $options[$key] = $value;
            } else {
                $options[$body] = true;
            }
            continue;
        }
        if ($command === 'help') {
            $command = $arg;
            continue;
        }
        $positional[] = $arg;
    }

    return ['command' => $command, 'options' => $options, 'positional' => $positional];
}

$parsed = parseArguments($argv);
$command = $parsed['command'];
$options = $parsed['options'];
$positional = $parsed['positional'];

$configFile = optionString($options, 'config', __DIR__ . '/config/config.php');

if ($command === 'help') {
    echo "Calendar Tag Scheduler — Usage:\n\n";
    echo "  php scheduler.php up       [--start=YYYY-MM-DD] [--days=30] [--lookback=30] [--strategies=a,b] [--seed=N]\n";
    echo "  php scheduler.php generate [--start=YYYY-MM-DD] [--days=30] [--seed=N] [--yes]\n";
    echo "  php scheduler.php show     [--from=YYYY-MM-DD] [--to=YYYY-MM-DD]\n";
    echo "  php scheduler.php ics      [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--out=FILE]\n";
    echo "  php scheduler.php history\n";
    echo "  php scheduler.php slots    [--from=YYYY-MM-DD] [--days=30]\n\n";
    echo "  Общий ключ: --config=ПУТЬ (по умолчанию config/config.php)\n\n";
    exit(EXIT_OK);
}

try {
    switch ($command) {
        case 'up':
            exit(commandUp($configFile, $options, $positional));
        case 'generate':
            exit(commandGenerate($configFile, $options, $positional));
        case 'show':
            exit(commandShow($configFile, $options));
        case 'ics':
            exit(commandIcs($configFile, $options));
        case 'history':
            exit(commandHistory($configFile));
        case 'slots':
            exit(commandSlots($configFile, $options));
        default:
            echo "Неизвестная команда: '{$command}'\n\n";
            echo "Команды: up, generate, show, ics, history, slots\n";
            exit(EXIT_ERROR);
    }
} catch (RuntimeException $e) {
    fwrite(STDERR, "\nОШИБКА: " . $e->getMessage() . "\n");
    exit(EXIT_ERROR);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, "\nОШИБКА В КОНФИГУРАЦИИ: " . $e->getMessage() . "\n");
    exit(EXIT_ERROR);
}

// ==================== COMMANDS ====================

/**
 * Generate a schedule and ask the user whether it is good.
 */
function commandUp(string $configFile, array $options, array $positional): int
{
    $config = Config::load($configFile);
    printWarnings($config);
    $history = History::load($config->historyFile);
    $config->bindAnchorStore($history);

    $start = optionString($options, 'start', $positional[0] ?? date('Y-m-d'));
    $days = (int)optionString($options, 'days', (string)($positional[1] ?? 30));
    $lookback = (int)optionString($options, 'lookback', (string)$config->lookbackDays);
    $strategies = optionList($options, 'strategies', $config->strategies);
    $seed = isset($options['seed']) ? (int)$options['seed'] : null;

    $end = (new DateTimeImmutable($start))->modify('+' . ($days - 1) . ' days')->format('Y-m-d');

    echo "=== РАСПИСАНИЕ КАЛЕНДАРЯ ===\n";
    echo "Период: {$start} — {$end} ({$days} дней)\n";
    echo "История: последние {$lookback} дней, стратегии: " . implode(', ', $strategies) . "\n\n";

    $attempt = 0;
    while (true) {
        $attempt++;
        $currentSeed = $seed ?? random_int(1, PHP_INT_MAX);

        $context = StrategyPipeline::context($config, $history, date('Y-m-d'), $lookback);
        $pipeline = new StrategyPipeline($strategies);
        $result = $pipeline->apply($config->tags, $context);

        $scheduler = new Scheduler($config, $history, $result['tags'], $result['notes']);
        $scheduler->setSeed($currentSeed);
        $schedule = $scheduler->generate($start, $days);

        echo Output::slotLegend($config) . "\n";
        echo Output::scheduleTable($config, $schedule) . "\n";
        echo Output::tagSummary($config, $scheduler->firstDates(), $scheduler->firstSlots()) . "\n";
        echo Output::statistics($config, $schedule, $scheduler->firstDates());
        echo Output::capacity($config, $schedule);

        foreach ($scheduler->notes() as $note) {
            echo "  • {$note}\n";
        }
        echo "\nПопытка {$attempt}, seed: {$currentSeed}\n";

        if (isset($options['yes'])) {
            break;
        }

        $answer = askConfirmation();
        if ($answer === true) {
            break;
        }
        echo "Не принято — генерируем заново.\n\n";
    }

    $data = ScheduleFile::build($config, $schedule, $start, $days, date('c'));
    ScheduleFile::write($config->scheduleFile, $data);

    $planned = [];
    foreach ($schedule as $date => $slots) {
        $row = [];
        foreach ($slots as $slot => $tag) {
            $row[$slot] = $tag === null ? null : $tag->code;
        }
        $planned[$date] = $row;
    }
    $history->recordPlan($planned);
    foreach ($scheduler->stateAnchors() as $code => $anchor) {
        $history->setAnchor($code, $anchor);
    }
    $history->prune((new DateTimeImmutable(date('Y-m-d')))->modify('-' . $config->keepDays . ' days')->format('Y-m-d'));
    $history->save($config->historyFile);

    echo "\n=== СОХРАНЕНО ===\n";
    echo "Расписание: {$config->scheduleFile}\n";
    echo "История:    {$config->historyFile}\n";

    return EXIT_OK;
}

/**
 * Generate a schedule without asking.
 */
function commandGenerate(string $configFile, array $options, array $positional): int
{
    $config = Config::load($configFile);
    printWarnings($config);
    $history = History::load($config->historyFile);
    $config->bindAnchorStore($history);

    $start = optionString($options, 'start', $positional[0] ?? date('Y-m-d'));
    $days = (int)optionString($options, 'days', (string)($positional[1] ?? 30));
    $lookback = (int)optionString($options, 'lookback', (string)$config->lookbackDays);
    $strategies = optionList($options, 'strategies', $config->strategies);
    $seed = isset($options['seed']) ? (int)$options['seed'] : random_int(1, PHP_INT_MAX);

    $context = StrategyPipeline::context($config, $history, date('Y-m-d'), $lookback);
    $pipeline = new StrategyPipeline($strategies);
    $result = $pipeline->apply($config->tags, $context);

    $scheduler = new Scheduler($config, $history, $result['tags'], $result['notes']);
    $scheduler->setSeed($seed);
    $schedule = $scheduler->generate($start, $days);

    $data = ScheduleFile::build($config, $schedule, $start, $days, date('c'));
    ScheduleFile::write($config->scheduleFile, $data);

    $planned = [];
    foreach ($schedule as $date => $slots) {
        $row = [];
        foreach ($slots as $slot => $tag) {
            $row[$slot] = $tag === null ? null : $tag->code;
        }
        $planned[$date] = $row;
    }
    $history->recordPlan($planned);
    foreach ($scheduler->stateAnchors() as $code => $anchor) {
        $history->setAnchor($code, $anchor);
    }
    $history->prune((new DateTimeImmutable(date('Y-m-d')))->modify('-' . $config->keepDays . ' days')->format('Y-m-d'));
    $history->save($config->historyFile);

    echo "=== РАСПИСАНИЕ КАЛЕНДАРЯ ===\n";
    echo "Период: {$start} — " . (new DateTimeImmutable($start))->modify('+' . ($days - 1) . ' days')->format('Y-m-d')
        . " ({$days} дней)\n";
    echo "Seed: {$seed}\n\n";
    echo Output::scheduleTable($config, $schedule) . "\n";
    echo Output::statistics($config, $schedule, $scheduler->firstDates());

    foreach ($scheduler->notes() as $note) {
        echo "  • {$note}\n";
    }
    echo "\nРасписание: {$config->scheduleFile}\n";
    echo "История:    {$config->historyFile}\n";

    return EXIT_OK;
}

/**
 * Print the stored schedule.
 */
function commandShow(string $configFile, array $options): int
{
    $config = Config::load($configFile);
    printWarnings($config);
    $data = ScheduleFile::read($config->scheduleFile);

    $from = optionString($options, 'from', null);
    $to = optionString($options, 'to', null);

    $headers = ['Дата'];
    $slotOrder = [];
    foreach ($data['days'] ?? [] as $date => $tuples) {
        if ($from !== null && $date < $from) {
            continue;
        }
        if ($to !== null && $date > $to) {
            continue;
        }
        foreach ($tuples as $tuple) {
            $slotOrder[$tuple[0]] = true;
        }
    }
    foreach (array_keys($slotOrder) as $slot) {
        $headers[] = (string)$slot;
    }

    $rows = [];
    foreach ($data['days'] ?? [] as $date => $tuples) {
        if ($from !== null && $date < $from) {
            continue;
        }
        if ($to !== null && $date > $to) {
            continue;
        }
        $cells = [];
        foreach (array_keys($slotOrder) as $slot) {
            $cells[$slot] = null;
        }
        foreach ($tuples as $tuple) {
            $cells[(string)$tuple[0]] = $tuple[2];
        }
        $row = [$date];
        foreach (array_keys($slotOrder) as $slot) {
            $row[] = $cells[$slot] === null ? '-' : (string)$cells[$slot];
        }
        $rows[] = $row;
    }

    $period = $data['period'] ?? [];
    echo "=== РАСПИСАНИЕ (из файла) ===\n";
    echo "Период: " . ($period['start'] ?? '?') . ' — ' . ($period['end'] ?? '?')
        . ", сгенерировано: " . ($data['generatedAt'] ?? '?') . "\n";
    echo "Часовой пояс: " . ($data['timezone'] ?? '?') . "\n\n";

    echo Output::table($headers, $rows);

    return EXIT_OK;
}

/**
 * Export the stored schedule as ICS.
 */
function commandIcs(string $configFile, array $options): int
{
    $config = Config::load($configFile);
    printWarnings($config);
    $data = ScheduleFile::read($config->scheduleFile);

    $from = optionString($options, 'from', null);
    $to = optionString($options, 'to', null);
    $out = optionString($options, 'out', null);

    if ($out === null) {
        $period = $data['period'] ?? [];
        $suffix = ($from ?? ($period['start'] ?? date('Y-m-d')));
        $out = 'calendar_tags_' . $suffix . '.ics';
    }

    $ics = IcsWriter::fromSchedule($data, $from, $to);
    file_put_contents($out, $ics);

    $events = substr_count($ics, 'BEGIN:VEVENT');

    echo "=== ICS СОЗДАН ===\n";
    echo "Файл: {$out}\n";
    echo "Событий: {$events}\n";
    if ($from !== null || $to !== null) {
        echo "Диапазон: " . ($from ?? 'начало') . ' — ' . ($to ?? 'конец') . "\n";
    }
    echo "Формат: события на весь день (весь день = один диапазон времени слота не попадает в ICS)\n";

    return EXIT_OK;
}

/**
 * Print the state summary.
 */
function commandHistory(string $configFile): int
{
    $config = Config::load($configFile);
    printWarnings($config);
    $history = History::load($config->historyFile);

    echo "=== ИСТОРИЯ ===\n\n";
    echo "Файл: {$config->historyFile}\n";
    echo "Обновлён: " . ($history->updatedAt ?: '—') . "\n";
    echo 'Запланировано дней: ' . count($history->planned) . "\n";
    echo 'Отмечено выполненных: ' . count($history->done) . "\n\n";

    $headers = ['Тег', 'Последний план', 'Выполнено', 'Использований', 'Якорь'];
    $rows = [];
    foreach ($config->tags as $code => $tag) {
        $rows[] = [
            $code,
            $history->lastPlanned($code) ?? '—',
            $history->lastDone($code) ?? '—',
            (string)(($history->tags[$code]['uses'] ?? 0)),
            $history->anchor($code) ?? '—',
        ];
    }
    echo Output::table($headers, $rows);

    if (!empty($history->ruleAnchors)) {
        echo "\nЯкоря правил:\n";
        foreach ($history->ruleAnchors as $key => $date) {
            echo "  " . substr((string)$key, 0, 12) . "… → {$date}\n";
        }
    }

    return EXIT_OK;
}

/**
 * Print the slots of every day (rule debugging).
 */
function commandSlots(string $configFile, array $options): int
{
    $config = Config::load($configFile);
    printWarnings($config);
    $history = History::load($config->historyFile);
    $config->bindAnchorStore($history);

    $from = optionString($options, 'from', date('Y-m-d'));
    $days = (int)optionString($options, 'days', '30');

    $headers = ['Дата', 'День', 'Слоты'];
    $rows = [];

    $cursor = new DateTimeImmutable($from);
    $names = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];

    for ($i = 0; $i < $days; $i++) {
        $present = [];
        foreach ($config->slots as $name => $spec) {
            $decision = $spec->days->evaluate($cursor);
            if ($decision === false) {
                continue;
            }
            $actions = ($decision === true) ? $spec->actions : $decision;
            $present[] = $name . '(' . implode(',', $actions) . ')';
        }
        $rows[] = [
            $cursor->format('Y-m-d'),
            $names[(int)$cursor->format('N')],
            empty($present) ? '—' : implode(' ', $present),
        ];
        $cursor = $cursor->modify('+1 day');
    }

    echo "=== СЛОТЫ ПО ДНЯМ ===\n\n";
    echo Output::table($headers, $rows);

    return EXIT_OK;
}

// ==================== HELPERS ====================

/**
 * Print the problems of the config that are not fatal.
 */
function printWarnings(Config $config): void
{
    foreach ($config->warnings as $warning) {
        echo "  ⚠ {$warning}\n";
    }
}

function optionString(array $options, string $key, ?string $default): ?string
{
    if (!isset($options[$key])) {
        return $default;
    }
    $value = $options[$key];
    if ($value === true) {
        return $default;
    }
    return (string)$value;
}

/**
 * @return array<int, string>
 */
function optionList(array $options, string $key, array $default): array
{
    $value = optionString($options, $key, null);
    if ($value === null) {
        return $default;
    }
    $items = array_values(array_filter(array_map('trim', explode(',', $value)), function ($item) {
        return $item !== '';
    }));

    return empty($items) ? $default : $items;
}

/**
 * Ask the user whether the schedule is good.
 */
function askConfirmation(): bool
{
    echo "\nРасписание подходит? (ok — принять, иначе — сгенерировать заново): ";
    $answer = fgets(STDIN);

    if ($answer === false) {
        echo "\n";
        return true;
    }

    $answer = mb_strtolower(trim($answer));

    return in_array($answer, ['ok', 'оk', 'ок', 'да', 'y', 'yes', '1'], true);
}

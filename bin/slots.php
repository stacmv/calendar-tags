<?php
/**
 * Slot presence helper — a command line probe for the 'dynamic' rules.
 *
 *   php bin/slots.php --slot=Дорога --date=2026-12-04
 *       exit 0 — the slot exists that day
 *       exit 1 — the slot is forbidden that day
 *       exit 2 — no opinion (the rule abstains)
 *
 *   php bin/slots.php --from=2026-12-01 --days=30
 *       a table with the slots of every day
 *
 * The slot name is read from the CALENDAR_TAGS_SLOT environment variable when
 * it is not given on the command line (command line arguments mangle
 * non-ASCII text on Windows).
 */

require_once __DIR__ . '/../src/AnchorStore.php';
require_once __DIR__ . '/../src/Recurrence.php';
require_once __DIR__ . '/../src/SlotTime.php';
require_once __DIR__ . '/../src/DayRules.php';
require_once __DIR__ . '/../src/TagSpec.php';
require_once __DIR__ . '/../src/SlotSpec.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/CompatibilityRules.php';
require_once __DIR__ . '/../src/History.php';
require_once __DIR__ . '/../src/Output.php';

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!str_starts_with($arg, '--')) {
        continue;
    }
    $body = substr($arg, 2);
    if (str_contains($body, '=')) {
        [$key, $value] = explode('=', $body, 2);
        $options[$key] = $value;
    } else {
        $options[$body] = true;
    }
}

$depth = (int)(getenv('CALENDAR_TAGS_DEPTH') ?: 0);

try {
    $config = Config::load(__DIR__ . '/../config/config.php');
} catch (RuntimeException $e) {
    fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . "\n");
    exit(2);
}

$history = History::load($config->historyFile);
$config->bindAnchorStore($history);

$slotName = $options['slot'] ?? (getenv('CALENDAR_TAGS_SLOT') ?: '');
$dateStr = $options['date'] ?? (getenv('CALENDAR_TAGS_DATE') ?: '');

if (isset($options['from'])) {
    $from = (string)$options['from'];
    $days = (int)($options['days'] ?? 30);
    $names = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];

    echo "=== СЛОТЫ ПО ДНЯМ ===\n\n";
    $rows = [];
    $cursor = new DateTimeImmutable($from);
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
    echo Output::table(['Дата', 'День', 'Слоты'], $rows);
    exit(0);
}

if ($slotName === '' || $dateStr === '') {
    fwrite(STDERR, "Использование: php bin/slots.php --slot=Дорога --date=2026-12-04\n");
    fwrite(STDERR, "          php bin/slots.php --from=2026-12-01 --days=30\n");
    exit(2);
}

if (!isset($config->slots[$slotName])) {
    fwrite(STDERR, "Неизвестный слот: '{$slotName}'\n");
    exit(2);
}

$spec = $config->slots[$slotName];

// Inside a dynamic command the dynamic rules are not evaluated again.
$staticOnly = $depth > 0 || isset($options['static']);
if ($depth > 0 && !isset($options['static'])) {
    exit(2);
}

$date = new DateTimeImmutable($dateStr);
$decision = $staticOnly ? $spec->days->evaluateStatic($date) : $spec->days->evaluate($date);

if ($decision === false) {
    exit(1);
}
if ($decision === true) {
    echo implode(',', $spec->actions) . "\n";
    exit(0);
}

echo implode(',', $decision) . "\n";
exit(0);

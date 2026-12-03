<?php
/**
 * The native schedule format — the artifact the dashboard widget reads.
 *
 * {
 *   "format": "calendar-tags/schedule",
 *   "version": 1,
 *   "generatedAt": "2026-12-03T16:20:33+03:00",
 *   "timezone": "Europe/Moscow",
 *   "period": {"start": "...", "end": "...", "days": 30},
 *   "days": {
 *     "2026-12-03": [
 *       ["Утро", "EDU", "EDU-BOOK-AI", ["08:00-09:30"]],
 *       ["Дорога", null, null, ["10:00-12:00"]]
 *     ]
 *   }
 * }
 *
 * Every day holds a list of tuples: [slot, action, tag, time].
 */
class ScheduleFile
{
    public const FORMAT = 'calendar-tags/schedule';

    public const VERSION = 1;

    /**
     * @param array<string, array<string, TagSpec|null>> $schedule
     */
    public static function build(
        Config $config,
        array $schedule,
        string $startDate,
        int $days,
        string $generatedAt
    ): array {
        $end = (new DateTimeImmutable($startDate))->modify('+' . ($days - 1) . ' days')->format('Y-m-d');

        $daysData = [];
        foreach ($schedule as $date => $slots) {
            $tuples = [];

            // The slots of the day, in the order of the configuration.
            $present = array_keys($slots);
            $ordered = array_values(array_filter(
                array_keys($config->slots),
                function ($name) use ($present) {
                    return in_array($name, $present, true);
                }
            ));

            foreach ($ordered as $slotName) {
                $tag = $slots[$slotName] ?? null;
                $spec = $config->slots[$slotName] ?? null;
                $time = $spec !== null ? self::timeTuples($spec->time) : [];

                if ($tag === null) {
                    $tuples[] = [$slotName, null, null, $time];
                    continue;
                }

                $tuples[] = [$slotName, $tag->action, $tag->code, $time];
            }
            $daysData[$date] = $tuples;
        }

        return [
            'format'      => self::FORMAT,
            'version'     => self::VERSION,
            'generatedAt' => $generatedAt,
            'timezone'    => $config->timezone,
            'period'      => [
                'start' => $startDate,
                'end'   => $end,
                'days'  => $days,
            ],
            'days' => $daysData,
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function timeTuples(SlotTime $time): array
    {
        if ($time->isAllDay()) {
            return [];
        }
        $result = [];
        foreach ($time->ranges() as $range) {
            $result[] = $range[0] . '-' . $range[1];
        }
        return $result;
    }

    public static function write(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents(
            $file,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    /**
     * @throws RuntimeException
     */
    public static function read(string $file): array
    {
        if (!file_exists($file)) {
            throw new RuntimeException(
                "Файл расписания не найден: {$file}\n"
                . "Сначала сгенерируйте расписание: php scheduler.php generate"
            );
        }

        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) {
            throw new RuntimeException("Файл расписания {$file} повреждён (нечитаемый JSON)");
        }

        return $data;
    }
}

<?php
/**
 * Console output: tables, statistics and the slot capacity analysis.
 */
class Output
{
    /**
     * @param array<string, array<string, TagSpec|null>> $schedule
     */
    public static function scheduleTable(Config $config, array $schedule, ?int $limit = null): string
    {
        $headers = ['Дата'];
        foreach ($config->slots as $name => $_) {
            $headers[] = $name;
        }

        $rows = [];
        $count = 0;
        foreach ($schedule as $date => $slots) {
            if ($limit !== null && $count >= $limit) {
                break;
            }
            $row = [$date];
            foreach ($config->slots as $name => $_) {
                $tag = $slots[$name] ?? null;
                $row[] = ($tag === null) ? '-' : $tag->code;
            }
            $rows[] = $row;
            $count++;
        }

        return self::table($headers, $rows);
    }

    /**
     * @param array<string, string> $firstDates
     * @param array<string, string> $firstSlots
     */
    public static function tagSummary(Config $config, array $firstDates, array $firstSlots): string
    {
        $headers = ['Тег (Код)', 'Приоритет', 'Период', 'Первый слот', 'Первая дата'];
        $rows = [];

        $sorted = $firstDates;
        asort($sorted);

        foreach ($sorted as $code => $firstDate) {
            $tag = $config->tags[$code] ?? null;
            if ($tag === null) {
                continue;
            }
            $period = $tag->hasRecurrence() ? $tag->recurrence->toString() : (string)$tag->period;
            $rows[] = [
                $tag->code,
                (string)$tag->priority,
                $period,
                $firstSlots[$code] ?? '-',
                $firstDate,
            ];
        }

        return self::table($headers, $rows);
    }

    /**
     * Description of the slots: actions, days and time.
     */
    public static function slotLegend(Config $config): string
    {
        $headers = ['Слот', 'Действия', 'Дни', 'Время'];
        $rows = [];

        foreach ($config->slots as $name => $spec) {
            $rows[] = [
                $name,
                implode(',', $spec->actions),
                $spec->days->describe(),
                $spec->time->toString(),
            ];
        }

        return self::table($headers, $rows);
    }

    /**
     * @param array<string, array<string, TagSpec|null>> $schedule
     * @param array<string, string> $firstDates
     */
    public static function statistics(Config $config, array $schedule, array $firstDates): string
    {
        $stats = [
            'total_days'      => count($schedule),
            'empty_days'      => 0,
            'days_with_content' => 0,
            'total_tags'      => count($config->tags),
            'used_tags'       => count($firstDates),
        ];

        foreach ($schedule as $slots) {
            $hasContent = false;
            foreach ($slots as $tag) {
                if ($tag !== null) {
                    $hasContent = true;
                    break;
                }
            }
            if ($hasContent) {
                $stats['days_with_content']++;
            } else {
                $stats['empty_days']++;
            }
        }

        $percent = $stats['total_days'] > 0
            ? round(($stats['days_with_content'] / $stats['total_days']) * 100, 1)
            : 0;

        $output = "\n=== СТАТИСТИКА ===\n\n";
        $output .= "Всего дней в расписании: {$stats['total_days']}\n";
        $output .= "Дней с контентом: {$stats['days_with_content']}\n";
        $output .= "Полностью пустых дней: {$stats['empty_days']}\n";
        $output .= "Процент заполнения: {$percent}%\n";
        $output .= "\nВсего тегов определено: {$stats['total_tags']}\n";
        $output .= "Использовано в расписании: {$stats['used_tags']}\n";
        $output .= 'Не использовано: ' . ($stats['total_tags'] - $stats['used_tags']) . "\n";

        $unused = [];
        foreach ($config->tags as $code => $tag) {
            if (!isset($firstDates[$code])) {
                $unused[] = '  - ' . $tag->code . ' (приоритет: ' . $tag->priority . ')';
            }
        }
        if (!empty($unused)) {
            $output .= "\nНеиспользованные теги:\n" . implode("\n", $unused) . "\n";
        }

        return $output;
    }

    /**
     * Capacity analysis: how much the tags want versus what the slots offer.
     * Slots that exist only on some days are counted by their real number of
     * days.
     *
     * @param array<string, array<string, TagSpec|null>> $schedule
     */
    public static function capacity(Config $config, array $schedule): string
    {
        $presence = [];
        foreach ($config->slots as $name => $spec) {
            $presence[$name] = 0;
        }

        foreach ($schedule as $date => $slots) {
            $day = new DateTimeImmutable($date);
            foreach ($config->slots as $name => $spec) {
                $decision = $spec->days->evaluate($day);
                if ($decision === false) {
                    continue;
                }
                $presence[$name]++;
            }
        }

        $actionSupply = [];
        foreach ($config->slots as $name => $spec) {
            foreach ($spec->actions as $action) {
                $actionSupply[$action] = ($actionSupply[$action] ?? 0) + $presence[$name];
            }
        }

        $actionDemand = [];
        $dates = array_keys($schedule);
        foreach ($config->tags as $code => $tag) {
            if ($tag->hasRecurrence() || $tag->targetPeriod <= 0) {
                continue;
            }
            // Only the days the tag is allowed on count.
            $matching = 0;
            foreach ($dates as $date) {
                if ($tag->isAllowedOn(new DateTimeImmutable($date))) {
                    $matching++;
                }
            }
            $actionDemand[$tag->action] = ($actionDemand[$tag->action] ?? 0) + $matching / $tag->targetPeriod;
        }

        $headers = ['Слот', 'Действия', 'Дней', 'Спрос', 'Загрузка', 'Статус'];
        $rows = [];
        $details = [];

        foreach ($config->slots as $name => $spec) {
            $demand = 0.0;
            foreach ($spec->actions as $action) {
                $supply = $actionSupply[$action] ?? 0;
                if ($supply <= 0) {
                    continue;
                }
                $demand += ($actionDemand[$action] ?? 0) * ($presence[$name] / $supply);
            }

            $supply = $presence[$name];
            $ratio = $supply > 0 ? $demand / $supply : 0;

            if ($ratio > 1.3) {
                $status = '✗ ПЕРЕГРУЗКА';
            } elseif ($ratio > 0.85) {
                $status = '⚠ ВЫСОКАЯ';
            } else {
                $status = '✓';
            }

            $rows[] = [
                $name,
                implode('+', $spec->actions),
                (string)$supply,
                number_format($demand, 1),
                round($ratio * 100) . '%',
                $status,
            ];

            if ($ratio > 1.3) {
                $details[] = [$name, $spec, $ratio];
            }
        }

        $output = "\n=== АНАЛИЗ ЁМКОСТИ СЛОТОВ ===\n\n";
        $output .= self::table($headers, $rows);

        if (!empty($details)) {
            $output .= "\nПодробности перегруженных слотов:\n";
            foreach ($details as [$name, $spec, $ratio]) {
                $output .= "\n  {$name} (" . implode(',', $spec->actions) . '): '
                    . number_format($ratio * 100) . "% загрузки\n";
                foreach ($spec->actions as $action) {
                    foreach ($config->actions[$action] ?? [] as $code) {
                        $tag = $config->tags[$code];
                        $period = $tag->hasRecurrence() ? $tag->recurrence->toString() : (string)$tag->period;
                        $output .= "    {$tag->code}  period={$period}  priority={$tag->priority}\n";
                    }
                }
            }
            $output .= "\n  Совет: увеличьте 'period' у тегов с высоким вкладом.\n";
        }

        return $output;
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, string>> $rows
     */
    public static function table(array $headers, array $rows): string
    {
        $widths = [];
        foreach ($headers as $i => $header) {
            $widths[$i] = self::width($header);
        }
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i], self::width((string)$cell));
            }
        }

        $separator = function (string $left, string $middle, string $right) use ($widths): string {
            $line = $left;
            foreach ($widths as $i => $width) {
                $line .= str_repeat('─', $width + 2) . ($i < count($widths) - 1 ? $middle : $right);
            }
            return $line . "\n";
        };

        $output = $separator('┌', '┬', '┐');

        $output .= '│';
        foreach ($headers as $i => $header) {
            $output .= ' ' . $header . str_repeat(' ', $widths[$i] - self::width($header)) . ' │';
        }
        $output .= "\n" . $separator('├', '┼', '┤');

        foreach ($rows as $row) {
            $output .= '│';
            foreach ($row as $i => $cell) {
                $cell = (string)$cell;
                $output .= ' ' . $cell . str_repeat(' ', $widths[$i] - self::width($cell)) . ' │';
            }
            $output .= "\n";
        }

        $output .= $separator('└', '┴', '┘');

        return $output;
    }

    private static function width(string $text): int
    {
        if (function_exists('mb_strwidth')) {
            return mb_strwidth($text, 'UTF-8');
        }
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        return strlen($text);
    }
}

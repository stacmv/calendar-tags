<?php
/**
 * ICS export from the native schedule format.
 *
 * All events are all-day (the time windows are a display detail of the
 * dashboard widget, not a calendar event).
 */
class IcsWriter
{
    private const ACTION_NAMES = [
        'EDU' => 'Изучать',
        'R'   => 'Читать',
        'A'   => 'Слушать',
        'V'   => 'Смотреть',
    ];

    /**
     * @throws RuntimeException
     */
    public static function fromSchedule(array $data, ?string $from = null, ?string $to = null): string
    {
        $ics = "BEGIN:VCALENDAR\r\n";
        $ics .= "VERSION:2.0\r\n";
        $ics .= "PRODID:-//Calendar Tag Scheduler//RU\r\n";
        $ics .= "CALSCALE:GREGORIAN\r\n";
        $ics .= "METHOD:PUBLISH\r\n";
        $ics .= "X-WR-CALNAME:Теги информационного потребления\r\n";
        $ics .= "X-WR-TIMEZONE:" . ($data['timezone'] ?? 'Europe/Moscow') . "\r\n";

        foreach ($data['days'] ?? [] as $date => $tuples) {
            if ($from !== null && $date < $from) {
                continue;
            }
            if ($to !== null && $date > $to) {
                continue;
            }
            foreach ($tuples as $tuple) {
                $slot = $tuple[0] ?? null;
                $action = $tuple[1] ?? null;
                $tag = $tuple[2] ?? null;
                if ($slot === null || $tag === null) {
                    continue;
                }
                $ics .= self::createEvent((string)$date, (string)$slot, (string)$action, (string)$tag);
            }
        }

        $ics .= "END:VCALENDAR\r\n";

        return $ics;
    }

    private static function createEvent(string $date, string $slot, string $action, string $tag): string
    {
        $dateFormatted = (new DateTimeImmutable($date))->format('Ymd');
        $nextDay = (new DateTimeImmutable($date))->modify('+1 day')->format('Ymd');
        $uid = md5($date . '|' . $slot . '|' . $tag) . '@scheduler';
        $actionName = self::ACTION_NAMES[$action] ?? $action;

        $event = "BEGIN:VEVENT\r\n";
        $event .= "UID:{$uid}\r\n";
        $event .= "DTSTAMP:" . date('Ymd\THis\Z') . "\r\n";
        $event .= "DTSTART;VALUE=DATE:{$dateFormatted}\r\n";
        $event .= "DTEND;VALUE=DATE:{$nextDay}\r\n";
        $event .= "SUMMARY:" . self::escape($slot . ': ' . $tag) . "\r\n";
        $event .= "DESCRIPTION:" . self::escape($actionName . ' ' . $tag) . "\r\n";
        $event .= "CATEGORIES:" . self::escape($action) . "\r\n";
        $event .= "STATUS:CONFIRMED\r\n";
        $event .= "TRANSP:TRANSPARENT\r\n";
        $event .= "END:VEVENT\r\n";

        return $event;
    }

    private static function escape(string $text): string
    {
        return str_replace(
            ["\\", "\r\n", "\n", "\r", ';', ','],
            ["\\\\", "\\n", "\\n", "\\n", "\\;", "\\,"],
            $text
        );
    }
}

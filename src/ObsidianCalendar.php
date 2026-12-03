<?php
/**
 * Scanner of an Obsidian calendar file.
 *
 * Looks at the day sections of a markdown calendar (### Пн 30.11 — офис) and
 * reports whether a day contains any of the given strings. The year is taken
 * from the anchors (### 2026-12); when the file has no anchors, the current
 * year is used.
 */
class ObsidianCalendar
{
    private string $file;

    /** @var array<string, array{heading: string, lines: array<int, string>}>|null */
    private ?array $sections = null;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    /**
     * A callable for the 'dynamic' rule of a slot.
     *
     * @param array<int, string> $needles
     */
    public static function matcher(string $file, array $needles, bool $caseInsensitive = true): callable
    {
        $calendar = new self($file);

        return function (DateTimeInterface $date) use ($calendar, $needles, $caseInsensitive) {
            return $calendar->has($date, $needles, $caseInsensitive);
        };
    }

    /**
     * @param array<int, string> $needles
     */
    public function has(DateTimeInterface $date, array $needles, bool $caseInsensitive = true): bool
    {
        $section = $this->section($date);
        if ($section === null) {
            return false;
        }

        foreach ($section['lines'] as $line) {
            foreach ($needles as $needle) {
                if ($needle === '') {
                    continue;
                }
                $found = $caseInsensitive
                    ? mb_stripos($line, $needle) !== false
                    : strpos($line, $needle) !== false;
                if ($found) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{heading: string, lines: array<int, string>}|null
     */
    public function section(DateTimeInterface $date): ?array
    {
        $this->parse();

        return $this->sections[$date->format('Y-m-d')] ?? null;
    }

    private function parse(): void
    {
        if ($this->sections !== null) {
            return;
        }

        $this->sections = [];

        if (!is_file($this->file)) {
            return;
        }

        $lines = @file($this->file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }

        $year = (int)date('Y');
        $month = (int)date('n');
        $currentKey = null;

        foreach ($lines as $line) {
            if (preg_match('/^#{1,6}\s+(\d{4})-(\d{1,2})\s*$/u', trim($line), $m)) {
                $year = (int)$m[1];
                $month = (int)$m[2];
                $currentKey = null;
                continue;
            }

            if (preg_match('/^###\s+([^0-9]*?)(\d{1,2})\.(\d{1,2})(?![0-9])/u', $line, $m)) {
                $day = (int)$m[2];
                $mon = (int)$m[3];

                $diff = $mon - $month;
                $dayYear = $year;
                if ($diff > 6) {
                    $dayYear--;
                } elseif ($diff < -6) {
                    $dayYear++;
                }

                $key = sprintf('%04d-%02d-%02d', $dayYear, $mon, $day);
                $this->sections[$key] = [
                    'heading' => trim($line),
                    'lines'   => [],
                ];
                $currentKey = $key;
                continue;
            }

            if (preg_match('/^#{1,6}\s/u', $line)) {
                $currentKey = null;
                continue;
            }

            if ($currentKey !== null && trim($line) !== '') {
                $this->sections[$currentKey]['lines'][] = $line;
            }
        }
    }
}

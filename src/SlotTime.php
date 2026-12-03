<?php
/**
 * Slot time windows.
 *
 * A slot is either active for the whole day (all-day event in ICS) or has a
 * list of hour ranges ('10:00-12:00, 20:00-21:00'). Ranges describe when the
 * action of the slot happens during the day; they do not influence which tag
 * is picked (one tag per slot per day).
 */
class SlotTime
{
    /** @var array<int, array{0: string, 1: string}> */
    private array $ranges;

    private bool $allDay;

    /**
     * @param array<int, array{0: string, 1: string}> $ranges
     */
    public function __construct(array $ranges = [], bool $allDay = true)
    {
        $this->ranges = $ranges;
        $this->allDay = $allDay;
    }

    /**
     * Parse a time specification.
     *
     * Accepted forms:
     *   null | '' | 'all' | 'day' | '*'          — whole day
     *   '10:00-12:00'                            — one range
     *   '10:00-12:00, 20:00-21:00'              — several ranges
     *   ['10:00-12:00', '20:00-21:00']           — several ranges (array form)
     *
     * @param mixed $spec
     * @throws InvalidArgumentException
     */
    public static function parse($spec): self
    {
        if ($spec === null || $spec === false) {
            return new self([], true);
        }

        if (is_array($spec)) {
            $items = $spec;
        } else {
            $spec = trim((string)$spec);
            if ($spec === '' || in_array(strtolower($spec), ['all', 'day', 'whole', '*'], true)) {
                return new self([], true);
            }
            $items = explode(',', $spec);
        }

        $ranges = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                throw new InvalidArgumentException('Некорректное время слота: ' . var_export($item, true));
            }
            $item = trim((string)$item);
            if ($item === '') {
                continue;
            }
            $ranges[] = self::parseRange($item);
        }

        if (empty($ranges)) {
            return new self([], true);
        }

        return new self($ranges, false);
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function parseRange(string $item): array
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', $item, $m)) {
            throw new InvalidArgumentException(
                "Некорректный диапазон времени: '{$item}' (ожидается HH:MM-HH:MM)"
            );
        }

        $start = sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
        $end   = sprintf('%02d:%02d', (int)$m[3], (int)$m[4]);

        if (!self::isValidTime($start) || !self::isValidTime($end)) {
            throw new InvalidArgumentException("Некорректный диапазон времени: '{$item}'");
        }
        if ($end <= $start) {
            throw new InvalidArgumentException("Диапазон времени '{$item}' заканчивается раньше, чем начинается");
        }

        return [$start, $end];
    }

    private static function isValidTime(string $time): bool
    {
        [$h, $m] = explode(':', $time);
        return (int)$h >= 0 && (int)$h <= 23 && (int)$m >= 0 && (int)$m <= 59;
    }

    public function isAllDay(): bool
    {
        return $this->allDay;
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    public function ranges(): array
    {
        return $this->ranges;
    }

    /**
     * Human-readable representation ('all' or '10:00-12:00, 20:00-21:00').
     */
    public function toString(): string
    {
        if ($this->allDay) {
            return 'all';
        }
        $parts = [];
        foreach ($this->ranges as $r) {
            $parts[] = $r[0] . '-' . $r[1];
        }
        return implode(', ', $parts);
    }
}

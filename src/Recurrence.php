<?php
/**
 * Calendar-aware recurrence used by rare events.
 *
 * Supported specifications:
 *   '3 days' | '6 weeks' | '3 months' | '2 years'
 *   'daily' | 'weekly' | 'monthly' | 'yearly'
 *
 * Unlike the 'period' of a tag (a minimum number of days between two
 * appearances), a recurrence pins the event to exact dates: the next occurrence
 * is the last one shifted by the interval, so "every 3 months" always lands on
 * the same day of the month.
 */
class Recurrence
{
    private int $count;
    private string $unit;

    private const UNITS = [
        'day' => 'days', 'days' => 'days', 'd' => 'days',
        'week' => 'weeks', 'weeks' => 'weeks', 'w' => 'weeks',
        'month' => 'months', 'months' => 'months', 'm' => 'months',
        'year' => 'years', 'years' => 'years', 'y' => 'years',
    ];

    private const SINGULAR = [
        'daily' => [1, 'days'],
        'weekly' => [1, 'weeks'],
        'monthly' => [1, 'months'],
        'yearly' => [1, 'years'],
    ];

    private function __construct(int $count, string $unit)
    {
        $this->count = $count;
        $this->unit = $unit;
    }

    /**
     * @param mixed $spec
     * @throws InvalidArgumentException
     */
    public static function parse($spec): self
    {
        if ($spec instanceof self) {
            return $spec;
        }
        if (!is_scalar($spec)) {
            throw new InvalidArgumentException('Некорректная периодичность: ' . var_export($spec, true));
        }

        $spec = trim((string)$spec);
        $lower = mb_strtolower($spec);

        if (isset(self::SINGULAR[$lower])) {
            [$count, $unit] = self::SINGULAR[$lower];
            return new self($count, $unit);
        }

        if (!preg_match('/^(\d+)\s*([a-zа-я]+)$/u', $lower, $m)) {
            throw new InvalidArgumentException(
                "Некорректная периодичность: '{$spec}' (ожидается '3 months', '6 weeks', '2 years')"
            );
        }

        $count = max(1, (int)$m[1]);
        $unit = self::UNITS[$m[2]] ?? null;
        if ($unit === null) {
            throw new InvalidArgumentException(
                "Некорректная единица периодичности: '{$m[2]}' (дни, недели, месяцы, годы)"
            );
        }

        return new self($count, $unit);
    }

    public function count(): int
    {
        return $this->count;
    }

    public function unit(): string
    {
        return $this->unit;
    }

    /**
     * Shift a date by one interval (calendar aware for months and years).
     */
    public function shift(string $date): string
    {
        $base = new DateTimeImmutable($date);
        $shifted = $base->modify('+' . $this->count . ' ' . $this->unit);
        return $shifted->format('Y-m-d');
    }

    /**
     * All occurrence dates inside [periodStart, periodEnd] that follow $last.
     *
     * @return array<int, string>
     */
    public function occurrences(string $last, string $periodStart, string $periodEnd): array
    {
        $result = [];
        $cursor = $last;

        for ($i = 0; $i < 2000; $i++) {
            $next = $this->shift($cursor);
            if ($next === $cursor) {
                break;
            }
            $cursor = $next;
            if ($cursor > $periodEnd) {
                break;
            }
            if ($cursor >= $periodStart) {
                $result[] = $cursor;
            }
        }

        return $result;
    }

    /**
     * Nominal length in days (used when the exact gap is unknown).
     */
    public function nominalDays(): int
    {
        switch ($this->unit) {
            case 'days':
                return $this->count;
            case 'weeks':
                return 7 * $this->count;
            case 'months':
                return 30 * $this->count;
            case 'years':
                return 365 * $this->count;
        }

        return $this->count;
    }

    public function toString(): string
    {
        return $this->count . ' ' . $this->unit;
    }
}

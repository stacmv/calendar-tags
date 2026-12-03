<?php
/**
 * Scheduling history — the state file.
 *
 * Keeps:
 *   planned     — date => [slot => tag code]: the tag was put into the schedule
 *   done        — date => [slot => tag code]: the tag was actually consumed
 *                 (the marking mechanism is planned for a later version)
 *   tags        — code => ['lastPlanned' => date, 'lastDone' => date|null, 'uses' => int]
 *   anchors     — code => date of the last event of a tag with a recurrence
 *   ruleAnchors — resolved anchors of 'every' rules (see SlotDays)
 */
class History implements AnchorStore
{
    /** @var array<string, array<string, ?string>> date => slot => tag code */
    public array $planned = [];

    /** @var array<string, array<string, ?string>> */
    public array $done = [];

    /** @var array<string, array{lastPlanned: ?string, lastDone: ?string, uses: int}> */
    public array $tags = [];

    /** @var array<string, string> */
    public array $anchors = [];

    /** @var array<string, string> */
    public array $ruleAnchors = [];

    public string $updatedAt = '';

    public static function load(string $file): self
    {
        $history = new self();

        if (!file_exists($file)) {
            return $history;
        }

        $raw = @file_get_contents($file);
        if ($raw === false || trim($raw) === '') {
            return $history;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $history;
        }

        $history->planned = is_array($data['planned'] ?? null) ? $data['planned'] : [];
        $history->done = is_array($data['done'] ?? null) ? $data['done'] : [];
        $history->tags = is_array($data['tags'] ?? null) ? $data['tags'] : [];
        $history->anchors = is_array($data['anchors'] ?? null) ? $data['anchors'] : [];
        $history->ruleAnchors = is_array($data['ruleAnchors'] ?? null) ? $data['ruleAnchors'] : [];
        $history->updatedAt = (string)($data['updatedAt'] ?? '');

        return $history;
    }

    public function save(string $file): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $data = [
            'version'     => 1,
            'updatedAt'   => date('c'),
            'planned'     => $this->planned,
            'done'        => $this->done,
            'tags'        => $this->tags,
            'anchors'     => $this->anchors,
            'ruleAnchors' => $this->ruleAnchors,
        ];

        file_put_contents(
            $file,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    /**
     * AnchorStore: resolved anchors of 'every' rules.
     */
    public function get(string $key): ?string
    {
        return $this->ruleAnchors[$key] ?? null;
    }

    public function set(string $key, string $date): void
    {
        $this->ruleAnchors[$key] = $date;
    }

    public function lastPlanned(string $code): ?string
    {
        return $this->tags[$code]['lastPlanned'] ?? null;
    }

    public function lastDone(string $code): ?string
    {
        return $this->tags[$code]['lastDone'] ?? null;
    }

    /**
     * Last date the tag was scheduled or consumed (whichever is later).
     */
    public function lastUsed(string $code): ?string
    {
        $planned = $this->lastPlanned($code);
        $done = $this->lastDone($code);

        if ($planned === null) {
            return $done;
        }
        if ($done === null) {
            return $planned;
        }

        return strcmp($planned, $done) >= 0 ? $planned : $done;
    }

    /**
     * Last date the tag was used BEFORE $before — the seed of a new period
     * that starts at $before (the days of the period itself are recomputed).
     */
    public function lastUsedBefore(string $code, string $before): ?string
    {
        $best = null;

        foreach ($this->planned as $date => $slots) {
            if ($date >= $before) {
                continue;
            }
            foreach ($slots as $planned) {
                if ($planned === $code && ($best === null || $date > $best)) {
                    $best = $date;
                }
            }
        }

        $done = $this->lastDone($code);
        if ($done !== null && $done < $before && ($best === null || $done > $best)) {
            $best = $done;
        }

        return $best;
    }

    public function anchor(string $code): ?string
    {
        return $this->anchors[$code] ?? null;
    }

    public function setAnchor(string $code, string $date): void
    {
        $this->anchors[$code] = $date;
    }

    /**
     * Add a generated period to the history.
     *
     * @param array<string, array<string, ?string>> $schedule date => slot => tag code
     */
    public function recordPlan(array $schedule): void
    {
        foreach ($schedule as $date => $slots) {
            $existing = $this->planned[$date] ?? [];
            foreach ($slots as $slot => $code) {
                $existing[$slot] = $code;
            }
            $this->planned[$date] = $existing;

            foreach ($slots as $code) {
                if ($code === null) {
                    continue;
                }
                $tag = $this->tags[$code] ?? ['lastPlanned' => null, 'lastDone' => null, 'uses' => 0];
                $tag['lastPlanned'] = $date;
                $tag['uses'] = (int)($tag['uses'] ?? 0) + 1;
                $this->tags[$code] = $tag;
            }
        }
    }

    /**
     * Drop planned days older than $keepFrom (done days are kept forever).
     */
    public function prune(string $keepFrom): void
    {
        foreach (array_keys($this->planned) as $date) {
            if ($date < $keepFrom) {
                unset($this->planned[$date]);
            }
        }
    }
}

<?php
/**
 * The projects of the week plan — the source of the dynamic tags.
 *
 * Reads the plan of the current week (@Weekly/<ISO week>.md), counts the
 * tasks of the given sections and turns the busiest projects into tags:
 *
 *   WeeklyProjects::tagsForWeek('O:/obsidian/notes/@Weekly', ['Работа', 'Дело и Развитие'], 5)
 *
 * The project of a task is the prefix before the colon; the markers in front
 * of it (the day markers '**пн**', '!') are ignored. Only the open tasks are
 * counted by default — the current load of the project.
 */
class WeeklyProjects
{
    /**
     * The profile of the generated tags: the period and the priority by the
     * rank (the busiest project first).
     */
    public const DEFAULT_PROFILE = [
        ['period' => 3, 'priority' => 5],
        ['period' => 4, 'priority' => 5],
        ['period' => 5, 'priority' => 4],
        ['period' => 7, 'priority' => 4],
        ['period' => 9, 'priority' => 3],
    ];

    /** The day markers that may stand in front of the project. */
    private const DAY_MARKERS = ['пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'];

    /**
     * The plan file of the week.
     *
     * The file is named after the week: '<week>.md'. The plugin of the vault
     * adds the counters to the name ('49 (63 из 81 = 78%).md') — both are
     * found, and nothing else (a file like '50орр.md' is not a plan).
     */
    public static function planFile(string $planDir, ?int $week = null): string
    {
        $week = $week ?? (int)date('W');
        $dir = rtrim($planDir, '/\\');

        $plain = $dir . DIRECTORY_SEPARATOR . $week . '.md';
        if (is_file($plain)) {
            return $plain;
        }

        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . $week . '*.md') as $match) {
            if (preg_match('/^' . $week . '(\s*\(.*\))?\.md$/u', basename($match))) {
                return $match;
            }
        }

        return $plain;
    }

    /**
     * The tasks of the projects inside the given sections.
     *
     * @param array<int, string> $sections the names of the sections ('Работа', 'Дело и Развитие')
     * @param bool $onlyOpen count only the open tasks
     * @return array<string, int> project => the number of the tasks
     */
    public static function countTasks(string $planFile, array $sections, bool $onlyOpen = true): array
    {
        $counts = [];

        if (!is_file($planFile)) {
            return $counts;
        }

        $lines = @file($planFile, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return $counts;
        }

        $inSection = false;

        foreach ($lines as $line) {
            if (preg_match('/^###\s+(.+?)\s*(?:\(.*)?$/u', $line, $m)) {
                $inSection = in_array(trim($m[1]), $sections, true);
                continue;
            }

            if (!$inSection) {
                continue;
            }

            if (!preg_match('/^\s*-\s*\[( |x|X)\]\s*(.*)$/u', $line, $m)) {
                continue;
            }

            $done = strtolower($m[1]) === 'x';
            if ($onlyOpen && $done) {
                continue;
            }

            $project = self::projectOf($m[2]);
            if ($project === null) {
                continue;
            }

            $counts[$project] = ($counts[$project] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * The project of a task line (the prefix before the colon).
     */
    public static function projectOf(string $text): ?string
    {
        $text = trim($text);

        $pos = strpos($text, ':');
        if ($pos === false) {
            return null;
        }

        $prefix = trim(substr($text, 0, $pos));
        $prefix = str_replace('**', '', $prefix);
        $prefix = trim($prefix);
        $prefix = ltrim($prefix, '!');
        $prefix = trim($prefix);

        foreach (self::DAY_MARKERS as $marker) {
            if (stripos($prefix, $marker . ' ') === 0) {
                $prefix = trim(substr($prefix, strlen($marker)));
                break;
            }
        }

        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._-]*$/u', $prefix)) {
            return null;
        }

        return $prefix;
    }

    /**
     * The tags of the busiest projects.
     *
     * The projects with the same number of tasks as the last one of the top
     * are included as well — the cut is not arbitrary.
     *
     * @param array<string, int> $counts project => the number of the tasks
     * @param array<int, array{period: int, priority: int}> $profile the profile by the rank
     * @return array<int, array> the tag definitions
     */
    public static function tags(
        array $counts,
        int $top = 5,
        string $action = 'PR',
        array $profile = []
    ): array {
        $profile = $profile ?: self::DEFAULT_PROFILE;

        arsort($counts);

        // The top N and everything tied with the last one of it.
        $selected = [];
        $limit = null;
        foreach ($counts as $project => $count) {
            if ($limit === null) {
                $selected[$project] = $count;
                if (count($selected) >= max(1, $top)) {
                    $limit = (int)$count;
                }
                continue;
            }
            if ((int)$count === $limit) {
                $selected[$project] = $count;
                continue;
            }
            break;
        }

        $tags = [];
        $rank = 0;

        foreach ($selected as $project => $count) {
            $rank++;
            $spec = $profile[min($rank, count($profile)) - 1] ?? ['period' => 7, 'priority' => 3];
            $tags[] = [
                'code'     => $action . '-' . $project,
                'period'   => (int)$spec['period'],
                'priority' => (int)$spec['priority'],
            ];
        }

        return $tags;
    }

    /**
     * The tags of the busiest projects of the current week.
     *
     * @param array<int, string> $sections
     * @param array<int, array{period: int, priority: int}> $profile
     * @return array<int, array>
     */
    public static function tagsForWeek(
        string $planDir,
        array $sections,
        int $top = 5,
        string $action = 'PR',
        array $profile = [],
        ?int $week = null
    ): array {
        $counts = self::countTasks(self::planFile($planDir, $week), $sections);

        return self::tags($counts, $top, $action, $profile);
    }
}

<?php
/**
 * Compatibility rules between the tags.
 *
 *   'rules' => [
 *       ['mutex'    => ['SPORT-тренер', 'SPORT-бег']],   // at most one of the group per day
 *       ['together' => ['VIP-поздравление', 'MENU-торт']], // they belong to the same day
 *   ],
 *
 * A mutex conflict is resolved by the priority: the tag with the higher
 * priority stays, the others drop out of that day (and do not count as used).
 * A 'together' pair where only one of them made it into the day is reported
 * as a warning.
 */
class CompatibilityRules
{
    /** @var array<int, array<int, string>> groups of mutually exclusive tags */
    public array $mutexGroups = [];

    /** @var array<int, array{0: string, 1: string}> pairs that belong together */
    public array $togetherPairs = [];

    /**
     * @param array<int, mixed> $spec
     * @param array<string, TagSpec> $tags
     * @throws RuntimeException
     */
    public static function parse(array $spec, array $tags): self
    {
        $rules = new self();

        foreach ($spec as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException("Раздел 'rules': ожидается список вида ['mutex' => [...]]");
            }

            if (isset($entry['mutex'])) {
                $group = $rules->parseCodes($entry['mutex'], $tags, 'mutex');
                if (count($group) > 1) {
                    $rules->mutexGroups[] = $group;
                }
                continue;
            }

            if (isset($entry['together'])) {
                $pair = $rules->parseCodes($entry['together'], $tags, 'together');
                if (count($pair) === 2) {
                    $rules->togetherPairs[] = [$pair[0], $pair[1]];
                }
                continue;
            }

            throw new RuntimeException(
                'Раздел rules: неизвестное правило ' . implode(', ', array_keys($entry))
                . ' (доступны: mutex, together)'
            );
        }

        return $rules;
    }

    /**
     * @param mixed $value
     * @param array<string, TagSpec> $tags
     * @return array<int, string>
     * @throws RuntimeException
     */
    private function parseCodes($value, array $tags, string $kind): array
    {
        $codes = [];
        foreach (is_array($value) ? $value : [$value] as $code) {
            if (!is_string($code) || !isset($tags[$code])) {
                throw new RuntimeException(
                    "Правило '{$kind}': неизвестный тег '{$code}'"
                );
            }
            $codes[] = $code;
        }

        return array_values(array_unique($codes));
    }

    public function isEmpty(): bool
    {
        return empty($this->mutexGroups) && empty($this->togetherPairs);
    }
}

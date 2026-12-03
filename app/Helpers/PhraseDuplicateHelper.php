<?php

namespace App\Helpers;

class PhraseDuplicateHelper
{
    public static function normalize(string $phrase): string
    {
        return mb_strtolower(trim($phrase));
    }

    /**
     * @param  array<int, array{code?: mixed, phrases?: string[]}>  $regions
     * @return array<int, string>
     */
    public static function duplicateKeys(array $regions): array
    {
        $seen = [];
        $duplicates = [];

        foreach ($regions as $region) {
            foreach ($region['phrases'] ?? [] as $phrase) {
                $normalized = self::normalize($phrase);

                if ($normalized === '') {
                    continue;
                }

                if (isset($seen[$normalized])) {
                    $duplicates[$normalized] = $normalized;
                } else {
                    $seen[$normalized] = true;
                }
            }
        }

        return array_values($duplicates);
    }

    /**
     * @param  array<int, array{code?: mixed, phrases?: string[]}>  $regions
     */
    public static function countNonEmptyPhrases(array $regions): int
    {
        $count = 0;

        foreach ($regions as $region) {
            foreach ($region['phrases'] ?? [] as $phrase) {
                if (trim((string) $phrase) !== '') {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * @param  array<int, array{code?: mixed, phrases?: string[]}>  $regions
     */
    public static function exceedsPhraseLimit(array $regions, ?int $max = null): bool
    {
        $limit = $max ?? (int) config('services.yandex_search_api.max_phrases_per_run', 200);

        if ($limit <= 0) {
            return false;
        }

        return self::countNonEmptyPhrases($regions) > $limit;
    }

    /**
     * Сравнение списков фраз для «старый список не меняли».
     *
     * @param  array<int, array{code?: mixed, phrases?: mixed}>  $left
     * @param  array<int, array{code?: mixed, phrases?: mixed}>  $right
     */
    public static function regionsMatch(array $left, array $right): bool
    {
        return self::regionsFingerprint($left) === self::regionsFingerprint($right);
    }

    /**
     * @param  array<int, array{code?: mixed, phrases?: mixed}>  $regions
     */
    public static function regionsFingerprint(array $regions): string
    {
        $normalized = [];

        foreach ($regions as $region) {
            if (! is_array($region)) {
                continue;
            }

            $phrases = $region['phrases'] ?? [];
            if (! is_array($phrases)) {
                $phrases = [];
            }

            $normalizedPhrases = [];
            foreach ($phrases as $phrase) {
                $trimmed = trim((string) $phrase);
                if ($trimmed !== '') {
                    $normalizedPhrases[] = $trimmed;
                }
            }

            $normalized[] = [
                'code' => (string) ($region['code'] ?? ''),
                'phrases' => $normalizedPhrases,
            ];
        }

        usort(
            $normalized,
            static fn (array $a, array $b): int => [$a['code'], $a['phrases']] <=> [$b['code'], $b['phrases']],
        );

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<int, array{code?: mixed, phrases?: string[]}>  $regions
     */
    public static function isValidForSave(array $regions): bool
    {
        if ($regions === []) {
            return false;
        }

        if (self::duplicateKeys($regions) !== []) {
            return false;
        }

        foreach ($regions as $region) {
            $code = $region['code'] ?? null;

            if ($code === null || $code === '') {
                return false;
            }

            $phrases = $region['phrases'] ?? [];

            if ($phrases === []) {
                return false;
            }

            foreach ($phrases as $phrase) {
                if (trim($phrase) === '') {
                    return false;
                }
            }
        }

        return true;
    }
}

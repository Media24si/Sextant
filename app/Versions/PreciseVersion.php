<?php

namespace App\Versions;

/**
 * Compares versions exactly, pre-releases included (SPEC §11.10), for the
 * ranges of an advisory: `4.0.0-beta.1` < `4.0.0-beta.2` < `4.0.0`. Unlike
 * minimums, where `4.0.0-beta.1` counts as `4.0.0`. Missing parts are zeros
 * (`13.39` = `13.39.0`), build metadata after `+` is ignored, and Composer's
 * and npm's spellings (`-beta.1`, `-beta1`, `beta1`) mean the same.
 */
final class PreciseVersion
{
    private const ALIASES = ['a' => 'alpha', 'b' => 'beta', 'pl' => 'patch', 'p' => 'patch'];

    public static function isValid(string $version): bool
    {
        return self::parse($version) !== null;
    }

    /** -1, 0 or 1; null when either isn't a version, such as `dev-main` or `2.x-dev`. */
    public static function compare(string $a, string $b): ?int
    {
        $a = self::parse($a);
        $b = self::parse($b);

        if ($a === null || $b === null) {
            return null;
        }

        for ($i = 0, $length = max(count($a['numbers']), count($b['numbers'])); $i < $length; $i++) {
            $order = ($a['numbers'][$i] ?? 0) <=> ($b['numbers'][$i] ?? 0);

            if ($order !== 0) {
                return $order;
            }
        }

        return self::compareSuffixes($a['suffix'], $b['suffix']);
    }

    /**
     * @return array{numbers: list<int>, suffix: list<int|string>}|null
     */
    private static function parse(string $version): ?array
    {
        if (preg_match('/^v?(\d+(?:\.\d+)*)(?:[-_]?([0-9a-z][0-9a-z.-]*))?(?:\+[0-9a-z.-]*)?$/i', trim($version), $match) !== 1) {
            return null;
        }

        $numbers = array_map(intval(...), explode('.', $match[1]));
        $suffix = [];

        // `beta1`, `beta.1` and `beta-1` are all [beta, 1].
        preg_match_all('/\d+|[a-z]+/', strtolower($match[2] ?? ''), $parts);

        foreach ($parts[0] as $part) {
            $suffix[] = ctype_digit($part) ? (int) $part : (self::ALIASES[$part] ?? $part);
        }

        return ['numbers' => $numbers, 'suffix' => $suffix];
    }

    /**
     * @param  list<int|string>  $a
     * @param  list<int|string>  $b
     */
    private static function compareSuffixes(array $a, array $b): int
    {
        $order = self::stability($a) <=> self::stability($b);

        if ($order !== 0) {
            return $order;
        }

        foreach ($a as $i => $part) {
            if (! array_key_exists($i, $b)) {
                return 1;
            }

            $other = $b[$i];
            $order = match (true) {
                is_int($part) && is_int($other) => $part <=> $other,
                is_int($part) => -1,   // Semantic versioning: numbers before words.
                is_int($other) => 1,
                default => strcmp($part, $other) <=> 0,
            };

            if ($order !== 0) {
                return $order;
            }
        }

        return count($a) <=> count($b);
    }

    /**
     * `-dev`, other pre-releases, the release itself, then Composer's patches.
     *
     * @param  list<int|string>  $suffix
     */
    private static function stability(array $suffix): int
    {
        return match ($suffix[0] ?? null) {
            null => 2,
            'dev' => 0,
            'patch' => 3,
            default => 1,
        };
    }
}

<?php

namespace App\Advisories;

use Closure;

/**
 * Affected versions as advisories write them (SPEC §11.10): `>= 4.3.2, < 4.4.14`,
 * `<= 3.8.2` or `= 1.2.3`. Every bound has to hold. How two versions compare
 * depends on what they're versions of, so the comparison is passed in.
 */
final readonly class VersionRange
{
    /**
     * @param  list<array{operator: string, version: string}>  $bounds
     * @param  Closure(string, string): ?int  $compare  null when one can't be judged
     */
    private function __construct(private array $bounds, private Closure $compare) {}

    /**
     * @param  Closure(string, string): ?int  $compare
     *
     * @throws InvalidVersionRange
     */
    public static function parse(string $text, Closure $compare): self
    {
        $text = strtr(trim($text), ['≥' => '>=', '≤' => '<=']);
        $bounds = [];

        // `>= 1.0, < 2.0` and `>=1.0 <2.0` are the same.
        foreach (preg_split('/\s*,\s*|(?<=[^\s<>=,])\s+(?=[<>=])/', $text) ?: [] as $part) {
            if (preg_match('/^(>=|<=|>|<|=)\s*([^\s<>=,|]+)$/', $part, $match) !== 1) {
                throw new InvalidVersionRange('Start each version with >=, >, <=, < or =, e.g. >= 4.3.2, < 4.4.14.');
            }

            if ($compare($match[2], $match[2]) === null) {
                throw new InvalidVersionRange("{$match[2]} is not a version.");
            }

            $bounds[] = ['operator' => $match[1], 'version' => ltrim($match[2], 'vV')];
        }

        self::check($bounds, $compare);

        // The lower bound first, however it was typed.
        usort($bounds, fn (array $a, array $b): int => str_starts_with($b['operator'], '>') <=> str_starts_with($a['operator'], '>'));

        return new self($bounds, $compare);
    }

    /** A version that can't be judged, such as `dev-main`, is never in a range. */
    public function contains(string $version): bool
    {
        foreach ($this->bounds as $bound) {
            $order = ($this->compare)($version, $bound['version']);

            $holds = $order !== null && match ($bound['operator']) {
                '>=' => $order >= 0,
                '>' => $order > 0,
                '<=' => $order <= 0,
                '<' => $order < 0,
                default => $order === 0,
            };

            if (! $holds) {
                return false;
            }
        }

        return true;
    }

    /** `>= 4.3.2, < 4.4.14` */
    public function __toString(): string
    {
        return implode(', ', array_map(fn (array $bound): string => "{$bound['operator']} {$bound['version']}", $this->bounds));
    }

    /**
     * @param  list<array{operator: string, version: string}>  $bounds
     * @param  Closure(string, string): ?int  $compare
     *
     * @throws InvalidVersionRange
     */
    private static function check(array $bounds, Closure $compare): void
    {
        $exact = array_find($bounds, fn (array $bound): bool => $bound['operator'] === '=');

        if ($exact !== null && count($bounds) > 1) {
            // Copying an advisory into Markdown or chat eats a leading `>`.
            throw new InvalidVersionRange("= {$exact['version']} is only that one version. Did you mean >= {$exact['version']}?");
        }

        $lower = array_values(array_filter($bounds, fn (array $bound): bool => str_starts_with($bound['operator'], '>')));
        $upper = array_values(array_filter($bounds, fn (array $bound): bool => str_starts_with($bound['operator'], '<')));

        if (count($lower) > 1 || count($upper) > 1) {
            throw new InvalidVersionRange('Give one range per row: at most one lower and one upper version.');
        }

        if ($lower !== [] && $upper !== []) {
            $order = $compare($lower[0]['version'], $upper[0]['version']);

            if ($order > 0 || ($order === 0 && ($lower[0]['operator'] !== '>=' || $upper[0]['operator'] !== '<='))) {
                throw new InvalidVersionRange('No version is in this range: the lower one is not below the upper one.');
            }
        }
    }
}

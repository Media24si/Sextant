<?php

namespace App\Monitoring;

/**
 * What a `server.versions` or `repository.packages` result found (SPEC §6.3,
 * §11.10): versions below a minimum and versions an advisory affects. One
 * incident covers them all, so comparing two results tells whether something
 * new turned up while it's open.
 */
final class Findings
{
    /** `nginx 1.24.0 < 1.26.2` */
    public static function minimum(mixed $item): string
    {
        $item = (array) $item;

        return ($item['software'] ?? '?').' '.($item['version'] ?? '?').' < '.($item['min_version'] ?? '?');
    }

    /** `livewire/livewire v4.3.3: GHSA-cj62-77f8-5j8p (critical, fixed in 4.4.14)` */
    public static function advisory(mixed $item): string
    {
        $item = (array) $item;
        $fixed = is_string($item['fixed'] ?? null) ? "fixed in {$item['fixed']}" : 'no fix yet';

        return ($item['software'] ?? '?').' '.($item['version'] ?? '?').': '.($item['advisory'] ?? '?').' ('.($item['severity'] ?? '?').", {$fixed})";
    }

    /**
     * What the newer result found that the older one hadn't. The version
     * isn't part of the comparison: updating to one that's still affected is
     * nothing new.
     *
     * @param  array<string, mixed>  $before  result data
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public static function added(array $before, array $after): array
    {
        return array_values(array_diff_key(self::of($after), self::of($before)));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string> identity => text
     */
    private static function of(array $data): array
    {
        $findings = [];

        foreach ((array) ($data['advisories'] ?? []) as $item) {
            if (is_array($item)) {
                $findings['advisory:'.($item['advisory_id'] ?? '').':'.($item['software'] ?? '')] = self::advisory($item);
            }
        }

        foreach ((array) ($data['below'] ?? []) as $item) {
            if (is_array($item)) {
                $findings['minimum:'.($item['software'] ?? '').':'.($item['branch'] ?? '').':'.($item['min_version'] ?? '')] = self::minimum($item);
            }
        }

        return $findings;
    }
}

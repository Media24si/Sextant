<?php

namespace App\Versions;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Basic machine facts from a versions file (SPEC §11.3): memory,
 * filesystems, boot time and Debian's reboot-required flag. Collectors
 * before version 6 don't write them. Parsed leniently: a block that doesn't
 * make sense is left out, so a bad fact never costs the software versions.
 */
final readonly class MachineFacts
{
    private const MAX_FILESYSTEMS = 30;

    private const MAX_PACKAGES = 50;

    /**
     * @param  list<FilesystemReading>|null  $filesystems  null when the collector couldn't run df
     * @param  list<string>  $rebootRequiredPackages
     */
    public function __construct(
        public ?int $memoryTotalBytes,
        public ?int $memoryAvailableBytes,
        public ?array $filesystems,
        public ?CarbonImmutable $bootedAt,
        public ?bool $rebootRequired,
        public ?CarbonImmutable $rebootRequiredSince = null,
        public array $rebootRequiredPackages = [],
    ) {}

    /**
     * The facts in a versions file, or null when it has none (collector < 6).
     *
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (! array_key_exists('memory', $data) && ! array_key_exists('filesystems', $data) && ! array_key_exists('boot', $data) && ! array_key_exists('reboot_required', $data)) {
            return null;
        }

        $memory = is_array($data['memory'] ?? null) ? $data['memory'] : [];
        $boot = is_array($data['boot'] ?? null) ? $data['boot'] : [];
        $reboot = is_array($data['reboot_required'] ?? null) ? $data['reboot_required'] : null;

        return new self(
            memoryTotalBytes: self::bytes($memory['total_bytes'] ?? null),
            memoryAvailableBytes: self::bytes($memory['available_bytes'] ?? null),
            filesystems: self::filesystems($data['filesystems'] ?? null),
            bootedAt: self::date($boot['booted_at'] ?? null),
            rebootRequired: is_bool($reboot['required'] ?? null) ? $reboot['required'] : null,
            rebootRequiredSince: $reboot !== null ? self::date($reboot['since'] ?? null) : null,
            rebootRequiredPackages: $reboot !== null ? self::packages($reboot['packages'] ?? null) : [],
        );
    }

    /**
     * @return list<FilesystemReading>|null
     */
    private static function filesystems(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $readings = [];

        foreach (array_slice($value, 0, self::MAX_FILESYSTEMS) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $mount = is_string($entry['mount'] ?? null) ? trim($entry['mount']) : '';
            $size = self::bytes($entry['size_bytes'] ?? null);
            $used = self::bytes($entry['used_bytes'] ?? null);
            $available = self::bytes($entry['available_bytes'] ?? null);

            if ($mount === '' || mb_strlen($mount) > 255 || $size === null || $used === null || $available === null) {
                continue;
            }

            $inodesTotal = self::bytes($entry['inodes_total'] ?? null);

            $readings[] = new FilesystemReading(
                mount: $mount,
                device: self::shortString($entry['device'] ?? null),
                type: self::shortString($entry['type'] ?? null),
                sizeBytes: $size,
                usedBytes: $used,
                availableBytes: $available,
                inodesTotal: $inodesTotal === 0 ? null : $inodesTotal,
                inodesUsed: $inodesTotal === 0 ? null : self::bytes($entry['inodes_used'] ?? null),
            );
        }

        return $readings;
    }

    /**
     * @return list<string>
     */
    private static function packages(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $packages = array_values(array_filter(array_map(self::shortString(...), array_slice($value, 0, self::MAX_PACKAGES))));

        return array_values(array_unique($packages));
    }

    private static function bytes(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private static function shortString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_strimwidth(trim($value), 0, 100) : null;
    }
}

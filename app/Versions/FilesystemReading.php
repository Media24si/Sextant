<?php

namespace App\Versions;

/** One filesystem from a versions file's machine facts (SPEC §11.3). */
final readonly class FilesystemReading
{
    public function __construct(
        public string $mount,
        public ?string $device,
        public ?string $type,
        public int $sizeBytes,
        public int $usedBytes,
        public int $availableBytes,
        public ?int $inodesTotal = null,
        public ?int $inodesUsed = null,
    ) {}

    /**
     * Space used as df's Use% counts it: blocks reserved for root count as
     * neither used nor available, so a disk is 100 % full when non-root
     * users can't write to it any more.
     */
    public static function usedPercent(int $usedBytes, int $availableBytes): float
    {
        $usable = $usedBytes + $availableBytes;

        return $usable > 0 ? round($usedBytes / $usable * 100, 1) : 0.0;
    }

    /** Inodes used, or null for filesystems without a fixed inode count (btrfs, vfat). */
    public static function inodesUsedPercent(?int $inodesTotal, ?int $inodesUsed): ?float
    {
        if ($inodesTotal === null || $inodesUsed === null || $inodesTotal === 0) {
            return null;
        }

        return round($inodesUsed / $inodesTotal * 100, 1);
    }
}

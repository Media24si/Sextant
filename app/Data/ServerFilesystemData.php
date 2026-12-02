<?php

namespace App\Data;

use App\Models\ServerFilesystem;
use Spatie\LaravelData\Data;

/** One filesystem on a server page's Machine panel (SPEC §13.6). */
class ServerFilesystemData extends Data
{
    public function __construct(
        public string $mount,
        public ?string $type,
        public int $size_bytes,
        public int $used_bytes,
        public int $available_bytes,
        /** Used ÷ (used + available), as df's Use% */
        public float $used_percent,
        /** null for filesystems without a fixed inode count */
        public ?float $inodes_used_percent,
    ) {}

    public static function fromModel(ServerFilesystem $filesystem): self
    {
        return new self(
            mount: $filesystem->mount,
            type: $filesystem->type,
            size_bytes: $filesystem->size_bytes,
            used_bytes: $filesystem->used_bytes,
            available_bytes: $filesystem->available_bytes,
            used_percent: $filesystem->usedPercent(),
            inodes_used_percent: $filesystem->inodesUsedPercent(),
        );
    }
}

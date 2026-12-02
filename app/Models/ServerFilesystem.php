<?php

namespace App\Models;

use App\Versions\FilesystemReading;
use Carbon\CarbonInterface;
use Database\Factories\ServerFilesystemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a server's filesystems at the last reading (SPEC §3.14). Written
 * only by `VersionsRecorder`.
 *
 * @property int $id
 * @property int $server_id
 * @property string $mount
 * @property string|null $device
 * @property string|null $type
 * @property int $size_bytes
 * @property int $used_bytes
 * @property int $available_bytes
 * @property int|null $inodes_total
 * @property int|null $inodes_used
 * @property CarbonInterface $read_at
 * @property-read Server $server
 */
class ServerFilesystem extends Model
{
    /** @use HasFactory<ServerFilesystemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'used_bytes' => 'integer',
            'available_bytes' => 'integer',
            'inodes_total' => 'integer',
            'inodes_used' => 'integer',
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function usedPercent(): float
    {
        return FilesystemReading::usedPercent($this->used_bytes, $this->available_bytes);
    }

    public function inodesUsedPercent(): ?float
    {
        return FilesystemReading::inodesUsedPercent($this->inodes_total, $this->inodes_used);
    }
}

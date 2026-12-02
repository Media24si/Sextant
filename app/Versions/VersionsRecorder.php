<?php

namespace App\Versions;

use App\Activity\ActivityRecorder;
use App\Enums\ActivityCategory;
use App\Enums\Software;
use App\Models\Server;
use App\Models\ServerFilesystem;
use App\Models\ServerSoftware;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Stores a server's readings (SPEC §11.5): one row per software and PHP
 * branch, removals deleted, `os_reported`, the matching OS choice and
 * `collector_version` written quietly, and a `detected` entry per change.
 * The first reading records nothing in the feed. Machine facts (collector 6
 * and newer) go on the server and into `server_filesystems`; files without
 * them leave the last ones as they are.
 */
class VersionsRecorder
{
    private const MACHINE_FIELDS = ['memory_bytes', 'memory_available_bytes', 'booted_at', 'reboot_required', 'reboot_required_since', 'reboot_required_packages', 'machine_read_at'];

    public function __construct(private OsChoiceMatcher $osChoiceMatcher) {}

    public function record(Server $server, VersionsFile $file, CarbonInterface $fetchedAt): void
    {
        DB::transaction(function () use ($server, $file, $fetchedAt): void {
            $existing = ServerSoftware::query()->where('server_id', $server->id)->get()
                ->keyBy(fn (ServerSoftware $row): string => "{$row->software->value}:{$row->branch}");
            $firstReading = $existing->isEmpty();
            $seen = [];

            foreach ($file->readings as $reading) {
                $seen[$reading->key()] = true;
                $row = $existing->get($reading->key());

                if (! $firstReading) {
                    $this->recordChange($server, $reading, $row);
                }

                ServerSoftware::query()->updateOrCreate(
                    ['server_id' => $server->id, 'software' => $reading->software, 'branch' => $reading->branch],
                    [
                        'version' => mb_strimwidth($reading->version, 0, 50),
                        'package_version' => $reading->package,
                        'details' => $reading->details,
                        'read_at' => $file->generatedAt,
                        'fetched_at' => $fetchedAt,
                    ],
                );
            }

            foreach ($existing as $key => $row) {
                if (isset($seen[$key])) {
                    continue;
                }

                $row->delete();

                if (! $firstReading) {
                    $this->feed($server, 'software.removed', "{$server->name}: {$row->label()} {$row->version} removed", $row->label(), $row->version, null);
                }
            }

            $server->forceFill(['os_reported' => $file->osPrettyName, 'collector_version' => $file->collectorVersion]);
            $os = collect($file->readings)->first(fn (SoftwareReading $reading): bool => $reading->software === Software::Os);

            if ($os !== null) {
                $server->forceFill(['os_choice_id' => $this->osChoiceMatcher->forReading($os)->id]);
            }

            if ($file->machine !== null) {
                $this->recordMachine($server, $file->machine, $file);
            }

            if ($server->isDirty(['os_reported', 'collector_version', 'os_choice_id', ...self::MACHINE_FIELDS])) {
                $server->saveQuietly();
            }
        });
    }

    /**
     * Writes the facts onto the (not yet saved) server and replaces its
     * filesystems. A boot time later than the stored one is a reboot.
     */
    private function recordMachine(Server $server, MachineFacts $machine, VersionsFile $file): void
    {
        $previousBoot = $server->booted_at;

        $server->forceFill([
            'memory_bytes' => $machine->memoryTotalBytes,
            'memory_available_bytes' => $machine->memoryAvailableBytes,
            'booted_at' => $machine->bootedAt,
            'reboot_required' => $machine->rebootRequired,
            'reboot_required_since' => $machine->rebootRequired === true ? $machine->rebootRequiredSince : null,
            'reboot_required_packages' => $machine->rebootRequired === true ? $machine->rebootRequiredPackages : null,
            'machine_read_at' => $file->generatedAt,
        ]);

        // btime wobbles by a second between reads; only a real boot counts.
        if ($previousBoot !== null && $machine->bootedAt !== null && $machine->bootedAt->gt($previousBoot->copy()->addMinute())) {
            ActivityRecorder::record(
                ActivityCategory::Detected,
                'server.rebooted',
                $server,
                "{$server->name} rebooted",
                ['booted_at' => ['old' => $previousBoot->toIso8601String(), 'new' => $machine->bootedAt->toIso8601String()]],
                userId: null,
            );
        }

        if ($machine->filesystems === null) {
            return;
        }

        $mounts = [];

        foreach ($machine->filesystems as $filesystem) {
            $mounts[] = $filesystem->mount;

            ServerFilesystem::query()->updateOrCreate(
                ['server_id' => $server->id, 'mount' => $filesystem->mount],
                [
                    'device' => $filesystem->device,
                    'type' => $filesystem->type,
                    'size_bytes' => $filesystem->sizeBytes,
                    'used_bytes' => $filesystem->usedBytes,
                    'available_bytes' => $filesystem->availableBytes,
                    'inodes_total' => $filesystem->inodesTotal,
                    'inodes_used' => $filesystem->inodesUsed,
                    'read_at' => $file->generatedAt,
                ],
            );
        }

        ServerFilesystem::query()->where('server_id', $server->id)
            ->when($mounts !== [], fn ($query) => $query->whereNotIn('mount', $mounts))
            ->delete();
    }

    private function recordChange(Server $server, SoftwareReading $reading, ?ServerSoftware $row): void
    {
        $label = $reading->software->labelWithBranch($reading->branch);

        if ($row === null) {
            $this->feed($server, 'software.installed', "{$server->name}: {$label} {$reading->version} installed", $label, null, $reading->version);

            return;
        }

        if ($row->version === $reading->version) {
            return;
        }

        if ($reading->software === Software::Os) {
            $old = $row->details['pretty_name'] ?? $row->version;
            $new = $reading->details['pretty_name'] ?? $reading->version;
            $this->feed($server, 'server.os_changed', "{$server->name}: OS {$old} → {$new}", $label, (string) $old, (string) $new);

            return;
        }

        $type = VersionComparator::compare($reading->software, $reading->version, $row->version) >= 0 ? 'software.upgraded' : 'software.downgraded';
        $this->feed($server, $type, "{$server->name}: {$label} {$row->version} → {$reading->version}", $label, $row->version, $reading->version);
    }

    private function feed(Server $server, string $type, string $summary, string $software, ?string $old, ?string $new): void
    {
        ActivityRecorder::record(
            ActivityCategory::Detected,
            $type,
            $server,
            $summary,
            ['software' => $software, 'old' => $old, 'new' => $new],
            userId: null,
        );
    }
}

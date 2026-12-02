<?php

namespace App\Checks\Server;

use App\Checks\Argument;
use App\Checks\Arguments;
use App\Checks\CheckCouldNotRun;
use App\Checks\CheckResult;
use App\Checks\ServerChecker;
use App\Models\Server;
use App\Models\ServerFilesystem;
use App\Support\Duration;
use App\Versions\CollectorKit;
use Illuminate\Support\Number;

/**
 * `server.disk`: are any of the server's filesystems nearly full, by space
 * or by inodes (SPEC §9.11)? Judges what `server.versions` last stored, so
 * it never reads the server itself; that run claims this one after each
 * fresh reading. No reading, or a stale one, is Unknown.
 */
class DiskChecker extends ServerChecker
{
    public static function name(): string
    {
        return 'Disk space';
    }

    public static function arguments(): array
    {
        return [
            Argument::int('warning_percent', 'Warn when a filesystem is this full (%)')->rules(['between:1,100']),
            Argument::int('error_percent', 'Error when a filesystem is this full (%)')->rules(['between:1,100']),
            Argument::stringList('ignore_mounts', 'Ignore these mount points, e.g. /boot/efi'),
        ];
    }

    protected function check(Server $server, Arguments $arguments): CheckResult
    {
        if ($server->versions_url === null || $server->versions_token === null) {
            throw new CheckCouldNotRun('No versions endpoint configured');
        }

        if ($server->machine_read_at === null) {
            throw new CheckCouldNotRun(($server->collector_version ?? 1) < CollectorKit::MACHINE_FACTS_SINCE
                ? 'Collector too old to report disks: run the update command'
                : 'No disk readings yet');
        }

        if ($server->machine_read_at->lt(now()->subHours((int) config('sextant.versions.stale_hours')))) {
            throw new CheckCouldNotRun('Disks last read '.Duration::between($server->machine_read_at, now()).' ago');
        }

        $ignored = $arguments->stringList('ignore_mounts');
        $filesystems = ServerFilesystem::query()->where('server_id', $server->id)->orderBy('mount')->get()
            ->reject(fn (ServerFilesystem $filesystem): bool => in_array($filesystem->mount, $ignored, true));

        if ($filesystems->isEmpty()) {
            throw new CheckCouldNotRun('The collector reported no filesystems');
        }

        $warning = $arguments->int('warning_percent');
        $error = $arguments->int('error_percent');
        $data = [
            'read_at' => $server->machine_read_at->toIso8601String(),
            'filesystems' => $filesystems->map(fn (ServerFilesystem $filesystem): array => [
                'mount' => $filesystem->mount,
                'used_percent' => $filesystem->usedPercent(),
                'inodes_used_percent' => $filesystem->inodesUsedPercent(),
            ])->values()->all(),
        ];

        /** @var list<array{percent: float, text: string}> $full */
        $full = [];

        foreach ($filesystems as $filesystem) {
            $percent = $filesystem->usedPercent();
            $inodes = $filesystem->inodesUsedPercent();

            if ($percent >= $warning) {
                $full[] = ['percent' => $percent, 'text' => "{$filesystem->mount} ".self::percent($percent).' full ('.Number::fileSize($filesystem->available_bytes, maxPrecision: 1).' free of '.Number::fileSize($filesystem->size_bytes, maxPrecision: 1).')'];
            }

            if ($inodes !== null && $inodes >= $warning) {
                $full[] = ['percent' => $inodes, 'text' => "{$filesystem->mount} inodes ".self::percent($inodes).' used'];
            }
        }

        if ($full === []) {
            $fullest = $filesystems->sortByDesc(fn (ServerFilesystem $filesystem): float => $filesystem->usedPercent())->first();

            return CheckResult::ok(trans_choice('{1} 1 filesystem|[2,*] :count filesystems', $filesystems->count()).", fullest {$fullest->mount} at ".self::percent($fullest->usedPercent()), $data);
        }

        usort($full, fn (array $a, array $b): int => $b['percent'] <=> $a['percent']);
        $message = implode('; ', array_column($full, 'text'));

        return $full[0]['percent'] >= $error ? CheckResult::error($message, $data) : CheckResult::warning($message, $data);
    }

    private static function percent(float $percent): string
    {
        return ((int) round($percent)).'%';
    }
}

<?php

use App\Enums\Status;
use App\Jobs\RunMonitor;
use App\Models\Activity;
use App\Models\Monitor;
use App\Models\MonitorState;
use App\Models\Server;
use App\Models\ServerFilesystem;
use App\Models\User;
use App\Net\VersionsClient;
use App\Versions\VersionsFile;
use App\Versions\VersionsRecorder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Machine facts from collector 6 (SPEC §11.3, §11.5) and the `server.disk`
 * monitor that judges them (§9.10).
 */
const MACHINE_URL = 'https://web03.media24.si/.sextant/versions.php';

const GB = 1024 ** 3;

beforeEach(function () {
    $this->server = Server::factory()->create(['name' => 'web03']);
    $this->server->forceFill(['versions_url' => MACHINE_URL, 'versions_token' => 'sxt_'.str_repeat('c', 32), 'versions_token_last4' => 'cccc'])->saveQuietly();
});

/**
 * The web02 fixture from collector 6: 8 GB of memory, a 100 GB root at 40 %
 * and a 500 GB /var/backups at 60 %, booted two days ago, reboot required.
 */
function machineFile(array $changes = []): array
{
    $file = json_decode((string) file_get_contents(base_path('tests/Fixtures/versions/web02.json')), true);

    return array_replace($file, [
        'collector_version' => 6,
        'generated_at' => now()->subHour()->toIso8601String(),
        'memory' => ['total_bytes' => 8 * GB, 'available_bytes' => 5 * GB],
        'filesystems' => [
            filesystemEntry('/', 100, 40),
            filesystemEntry('/var/backups', 500, 60, device: '/dev/sdb1'),
        ],
        'boot' => ['booted_at' => now()->subDays(2)->startOfSecond()->toIso8601String()],
        'reboot_required' => ['required' => true, 'since' => now()->subDay()->startOfSecond()->toIso8601String(), 'packages' => ['linux-image-6.8.0-51-generic', 'linux-base']],
    ], $changes);
}

/**
 * @return array<string, mixed>
 */
function filesystemEntry(string $mount, int $sizeGb, float $usedPercent, string $device = '/dev/sda1', ?int $inodesTotal = 6_000_000, ?int $inodesUsed = 600_000): array
{
    $used = (int) round($sizeGb * GB * $usedPercent / 100);

    return [
        'mount' => $mount, 'device' => $device, 'type' => 'ext4',
        'size_bytes' => $sizeGb * GB, 'used_bytes' => $used, 'available_bytes' => $sizeGb * GB - $used,
        'inodes_total' => $inodesTotal, 'inodes_used' => $inodesUsed,
    ];
}

function recordMachine(array $file): void
{
    app(VersionsRecorder::class)->record(test()->server->fresh(), VersionsFile::fromArray($file), now());
}

/**
 * The disk monitor's state after one run.
 */
function runDiskMonitor(array $arguments = []): MonitorState
{
    $monitor = Monitor::factory()->on(test()->server, 'server.disk')->create(['arguments' => $arguments ?: null]);
    RunMonitor::dispatchSync($monitor->id);

    return $monitor->state()->firstOrFail();
}

it('reads machine facts, and none from collectors before version 6', function () {
    $machine = VersionsFile::fromArray(machineFile())->machine;

    expect($machine->memoryTotalBytes)->toBe(8 * GB)
        ->and($machine->filesystems)->toHaveCount(2)
        ->and($machine->filesystems[1]->mount)->toBe('/var/backups')
        ->and($machine->rebootRequired)->toBeTrue()
        ->and($machine->rebootRequiredPackages)->toBe(['linux-image-6.8.0-51-generic', 'linux-base'])
        ->and(VersionsFile::fromArray(json_decode((string) file_get_contents(base_path('tests/Fixtures/versions/web02.json')), true))->machine)->toBeNull();
});

it('drops machine facts that make no sense but keeps the versions', function () {
    $file = VersionsFile::fromArray(machineFile([
        'memory' => 'lots',
        'filesystems' => [['mount' => '/', 'size_bytes' => -1], 'nonsense', filesystemEntry('/srv', 10, 5)],
        'boot' => ['booted_at' => 'yesterday-ish'],
        'reboot_required' => null,
    ]));

    expect($file->readings)->toHaveCount(6)
        ->and($file->machine->memoryTotalBytes)->toBeNull()
        ->and(array_map(fn ($filesystem) => $filesystem->mount, $file->machine->filesystems))->toBe(['/srv'])
        ->and($file->machine->bootedAt)->toBeNull()
        ->and($file->machine->rebootRequired)->toBeNull();
});

it('stores the facts and filesystems, removes vanished mounts and keeps them when a file has none', function () {
    recordMachine(machineFile());
    recordMachine(machineFile(['filesystems' => [filesystemEntry('/', 100, 45)], 'reboot_required' => ['required' => false, 'since' => null, 'packages' => []]]));

    $server = $this->server->fresh();

    expect($server->memory_bytes)->toBe(8 * GB)
        ->and($server->reboot_required)->toBeFalse()
        ->and($server->reboot_required_packages)->toBeNull()
        ->and(ServerFilesystem::query()->pluck('mount')->all())->toBe(['/'])
        ->and(ServerFilesystem::query()->sole()->usedPercent())->toBe(45.0);

    $oldCollector = machineFile();
    unset($oldCollector['memory'], $oldCollector['filesystems'], $oldCollector['boot'], $oldCollector['reboot_required']);
    recordMachine($oldCollector);

    expect($this->server->fresh()->memory_bytes)->toBe(8 * GB)
        ->and(ServerFilesystem::query()->count())->toBe(1);
});

it('records a reboot when the boot time moves forward, not on the first reading or a wobble', function () {
    recordMachine(machineFile());
    recordMachine(machineFile(['boot' => ['booted_at' => now()->subDays(2)->startOfSecond()->addSecond()->toIso8601String()]]));

    expect(Activity::query()->where('type', 'server.rebooted')->exists())->toBeFalse();

    recordMachine(machineFile(['boot' => ['booted_at' => now()->subMinutes(10)->toIso8601String()]]));

    expect(Activity::query()->where('type', 'server.rebooted')->sole())
        ->summary->toBe('web03 rebooted')
        ->user_id->toBeNull();
});

it('judges filesystems by space and inodes against the thresholds', function (array $filesystems, array $arguments, Status $status, string $message) {
    recordMachine(machineFile(['filesystems' => $filesystems]));

    expect(runDiskMonitor($arguments))->status->toBe($status)->message->toBe($message);
})->with([
    'all fine' => [[filesystemEntry('/', 100, 40), filesystemEntry('/var/backups', 500, 60, '/dev/sdb1')], [], Status::Ok, '2 filesystems, fullest /var/backups at 60%'],
    'warning at 85 %' => [[filesystemEntry('/', 100, 85)], [], Status::Warning, '/ 85% full (15 GB free of 100 GB)'],
    'error at 95 %, fullest first' => [[filesystemEntry('/', 100, 88), filesystemEntry('/var/backups', 500, 96.5, '/dev/sdb1')], [], Status::Error, '/var/backups 97% full (17.5 GB free of 500 GB); / 88% full (12 GB free of 100 GB)'],
    'inodes' => [[filesystemEntry('/', 100, 10, inodesUsed: 5_400_000)], [], Status::Warning, '/ inodes 90% used'],
    'no inode count' => [[filesystemEntry('/', 100, 10, inodesTotal: 0, inodesUsed: 0)], [], Status::Ok, '1 filesystem, fullest / at 10%'],
    'ignored mount' => [[filesystemEntry('/', 100, 10), filesystemEntry('/boot/efi', 1, 99, '/dev/sda15')], ['ignore_mounts' => ['/boot/efi']], Status::Ok, '1 filesystem, fullest / at 10%'],
    'own thresholds' => [[filesystemEntry('/', 100, 75)], ['warning_percent' => 70, 'error_percent' => 75], Status::Error, '/ 75% full (25 GB free of 100 GB)'],
]);

it('is Unknown without a fresh reading', function (Closure $setUp, string $message) {
    $setUp($this->server);

    expect(runDiskMonitor())->status->toBe(Status::Unknown)->message->toBe($message);
})->with([
    'old collector' => [fn (Server $server) => $server->forceFill(['collector_version' => 5])->saveQuietly(), 'Collector too old to report disks: run the update command'],
    'not read yet' => [fn (Server $server) => $server->forceFill(['collector_version' => 6])->saveQuietly(), 'No disk readings yet'],
    'stale' => [fn (Server $server) => recordMachine(machineFile(['generated_at' => now()->subDays(3)->toIso8601String()])), 'Disks last read 3 d ago'],
    'no endpoint' => [fn (Server $server) => $server->forceFill(['versions_url' => null])->saveQuietly(), 'No versions endpoint configured'],
]);

it('runs the disk monitor right after the versions monitor reads a file with machine facts', function () {
    app(VersionsClient::class)->respond(MACHINE_URL, machineFile(['filesystems' => [filesystemEntry('/', 100, 96)]]));
    $disk = Monitor::factory()->on($this->server, 'server.disk')->create(['next_run_at' => now()->addDay()]);

    RunMonitor::dispatchSync(Monitor::factory()->on($this->server, 'server.versions')->create()->id);

    expect($disk->state->fresh())->status->toBe(Status::Error)->message->toBe('/ 96% full (4 GB free of 100 GB)');
});

it('shows the machine on the server page with the disk thresholds', function () {
    recordMachine(machineFile());
    Monitor::factory()->on($this->server, 'server.disk')->create(['arguments' => ['warning_percent' => 70]]);

    $this->actingAs(User::factory()->reader()->create())->get(route('servers.show', $this->server))
        ->assertInertia(fn (Assert $page) => $page
            ->where('machine.memory_bytes', 8 * GB)
            ->where('machine.reboot_required', true)
            ->where('machine.reboot_required_packages', ['linux-image-6.8.0-51-generic', 'linux-base'])
            ->where('machine.filesystems.1.mount', '/var/backups')
            ->where('machine.filesystems.1.used_percent', 60)
            ->where('machine.warning_percent', 70)
            ->where('machine.error_percent', 95)
            ->where('machine.collector_too_old', false));
});

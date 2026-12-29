<?php

namespace App\Checks\Server;

use App\Advisories\Advisories;
use App\Checks\Arguments;
use App\Checks\CheckCouldNotRun;
use App\Checks\CheckResult;
use App\Checks\ServerChecker;
use App\Enums\Status;
use App\Models\Monitor;
use App\Models\Server;
use App\Models\ServerSoftware;
use App\Monitoring\Findings;
use App\Monitoring\MonitorClaimer;
use App\Net\VersionsClient;
use App\Support\Duration;
use App\Versions\MinimumVersions;
use App\Versions\VersionsRecorder;

/**
 * `server.versions`: reads the server's versions file, stores the readings
 * and compares them with the minimums and advisories (SPEC §9.9): below a
 * minimum is a warning, a critical advisory an error. Anything that keeps it
 * from reading a fresh file is Unknown, and the last stored versions stay.
 */
class VersionsChecker extends ServerChecker
{
    public function __construct(
        private VersionsClient $client,
        private VersionsRecorder $recorder,
        private MinimumVersions $minimums,
        private Advisories $advisories,
        private MonitorClaimer $claimer,
    ) {}

    public static function name(): string
    {
        return 'Software versions';
    }

    protected function check(Server $server, Arguments $arguments): CheckResult
    {
        if ($server->versions_url === null || $server->versions_token === null) {
            throw new CheckCouldNotRun('No versions endpoint configured');
        }

        $file = $this->client->fetch($server->versions_url, $server->versions_token);
        $staleHours = (int) config('sextant.versions.stale_hours');

        if ($file->generatedAt->lt(now()->subHours($staleHours))) {
            throw new CheckCouldNotRun('Collector last ran '.Duration::between($file->generatedAt, now()).' ago');
        }

        $this->recorder->record($server, $file, now());

        if ($file->machine !== null) {
            $server->monitors()->where('checker', 'server.disk')->where('enabled', true)->get()
                ->each(fn (Monitor $monitor): bool => $this->claimer->claimNow($monitor));
        }

        $rows = ServerSoftware::query()->where('server_id', $server->id)->get();
        $below = $this->minimums->below($rows);
        $advisories = $this->advisories->findings($rows);
        $data = [
            'read_at' => $file->generatedAt->toIso8601String(),
            'below' => $below,
            'advisories' => $advisories,
            'counts' => ['readings' => $rows->count(), 'below' => count($below), 'advisories' => count($advisories)],
        ];

        if ($below === [] && $advisories === []) {
            return CheckResult::ok(trans_choice('{1} 1 reading, at or above minimum|[2,*] :count readings, all at or above minimum', $rows->count()), $data);
        }

        return new CheckResult(
            Status::worst(Advisories::status($advisories), $below === [] ? Status::Ok : Status::Warning),
            implode('; ', [...array_map(Findings::advisory(...), $advisories), ...array_map(Findings::minimum(...), $below)]),
            $data,
        );
    }
}

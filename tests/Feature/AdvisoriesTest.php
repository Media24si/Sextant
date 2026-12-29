<?php

use App\Enums\AdvisorySeverity;
use App\Enums\Ecosystem;
use App\Enums\IncidentEventType;
use App\Enums\Software;
use App\Enums\Status;
use App\Jobs\RunMonitor;
use App\Models\Activity;
use App\Models\Advisory;
use App\Models\GithubToken;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\PackageMinimum;
use App\Models\Repository;
use App\Models\RepositoryPackage;
use App\Models\Server;
use App\Models\ServerSoftware;
use App\Models\Site;
use App\Models\User;
use App\Monitoring\IncidentManager;
use App\Net\AdvisoryClient;
use App\Net\GithubClient;
use App\Net\VersionsClient;
use App\Notifications\Discord\NotificationFlusher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Advisories (SPEC §3.24, §11.10): any number per package or software, each
 * with the exact versions it affects, beside the minimums.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

/** A repository on GitHub whose composer.lock has livewire/livewire at this version. */
function livewireRepository(string $version = 'v4.3.3'): Repository
{
    $repository = Repository::query()->where('name', 'svet24')->first()
        ?? Repository::factory()->create(['owner' => 'media24', 'name' => 'svet24']);

    if (! $repository->monitors()->where('checker', 'repository.packages')->exists()) {
        Monitor::factory()->on($repository, 'repository.packages')->create();
    }

    GithubToken::query()->where('owner', 'media24')->exists() || GithubToken::factory()->create(['owner' => 'media24']);
    app(GithubClient::class)->repo('media24/svet24', ['composer.lock' => json_encode([
        'packages' => [['name' => 'livewire/livewire', 'version' => $version]],
        'packages-dev' => [],
    ])]);

    return $repository;
}

function checkPackages(Repository $repository): void
{
    RunMonitor::dispatchSync($repository->monitors()->where('checker', 'repository.packages')->sole()->id);
}

/** @return array<string, mixed> */
function advisoryInput(array $changes = []): array
{
    return array_replace([
        'target' => 'composer',
        'name' => 'livewire/livewire',
        'identifier' => 'CVE-2026-81887',
        'title' => 'Livewire DOM-based cross-site scripting',
        'url' => 'https://github.com/livewire/livewire/security/advisories/GHSA-g3hc-697w-wm82',
        'severity' => 'medium',
        'affected' => [
            ['range' => '>= 3.0.0-beta.1, <= 3.8.2', 'fixed' => '3.8.3'],
            ['range' => '>= 4.0.0-beta.1, <= 4.3.3', 'fixed' => '4.3.4'],
        ],
    ], $changes);
}

it('lists every advisory that affects a locked package, and is red with a critical one', function () {
    Advisory::factory()->create();
    $critical = Advisory::factory()->critical()->create();
    $repository = livewireRepository('v4.3.3');

    checkPackages($repository);

    $incident = Incident::query()->sole();

    expect($incident->severity)->toBe(Status::Error)
        ->and($repository->fresh()->status)->toBe(Status::Error)
        ->and($incident->message)->toBe('livewire/livewire v4.3.3: GHSA-cj62-77f8-5j8p (critical, fixed in 4.4.14); livewire/livewire v4.3.3: CVE-2026-81887 (medium, fixed in 4.3.4)')
        ->and($incident->last_result['data']['advisories'][0])->toEqual([
            'software' => 'livewire/livewire',
            'branch' => '',
            'version' => 'v4.3.3',
            'advisory_id' => $critical->id,
            'advisory' => 'GHSA-cj62-77f8-5j8p',
            'title' => $critical->title,
            'severity' => 'critical',
            'url' => $critical->url,
            'fixed' => '4.4.14',
        ]);
});

it('judges each version by the exact ranges', function (string $version, Status $status, array $advisories) {
    Advisory::factory()->create();
    Advisory::factory()->critical()->create();
    $repository = livewireRepository($version);

    checkPackages($repository);

    $state = $repository->monitors()->sole()->state;

    expect($state->status)->toBe($status)
        ->and(array_column($state->data['advisories'], 'advisory'))->toBe($advisories);
})->with([
    'an old major neither mentions' => ['v2.12.6', Status::Ok, []],
    'fixed on 3' => ['v3.8.3', Status::Ok, []],
    'only the medium one' => ['v4.3.1', Status::Warning, ['CVE-2026-81887']],
    'both' => ['v4.3.3', Status::Error, ['GHSA-cj62-77f8-5j8p', 'CVE-2026-81887']],
    'only the critical one' => ['v4.4.0', Status::Error, ['GHSA-cj62-77f8-5j8p']],
    'both fixed' => ['v4.4.14', Status::Ok, []],
    'a branch' => ['dev-main', Status::Ok, []],
]);

it('works beside a minimum, which stays a warning', function () {
    PackageMinimum::factory()->create(['name' => 'livewire/livewire', 'min_versions' => ['4.4.14']]);
    Advisory::factory()->create();
    $repository = livewireRepository('v4.3.3');

    checkPackages($repository);

    expect(Incident::query()->sole())
        ->severity->toBe(Status::Warning)
        ->message->toBe('livewire/livewire v4.3.3: CVE-2026-81887 (medium, fixed in 4.3.4); livewire/livewire v4.3.3 < 4.4.14');
});

it('checks server software too', function () {
    $server = Server::factory()->create(['name' => 'web02']);
    $server->forceFill(['versions_url' => 'https://web02.media24.si/v.php', 'versions_token' => 'sxt_'.str_repeat('a', 32)])->saveQuietly();
    $file = json_decode((string) file_get_contents(base_path('tests/Fixtures/versions/web02.json')), true);
    app(VersionsClient::class)->respond('https://web02.media24.si/v.php', [...$file, 'generated_at' => now()->toIso8601String()]);
    Advisory::factory()->critical()->forSoftware(Software::Php, '>= 8.2.0, < 8.2.26', '8.2.26')->create(['identifier' => 'CVE-2026-1']);
    Advisory::factory()->forSoftware(Software::Nginx, '>= 1.27.0, < 1.27.4', '1.27.4')->create(['identifier' => 'CVE-2026-2']);

    RunMonitor::dispatchSync(Monitor::factory()->on($server, 'server.versions')->create()->id);

    expect(Incident::query()->sole())->severity->toBe(Status::Error)->message->toBe('PHP 8.2 8.2.20: CVE-2026-1 (critical, fixed in 8.2.26)');

    $this->actingAs($this->admin)->get(route('servers.index', ['filter' => ['show' => 'advisories']]))
        ->assertInertia(fn (Assert $page) => $page->where('counts.advisories', 1)->where('counts.below_minimum', 0)->has('rows.data', 1));
    $this->get(route('servers.show', $server))
        ->assertInertia(fn (Assert $page) => $page
            ->where('versions.versions', fn ($versions) => collect($versions)->firstWhere('label', 'PHP 8.2')['advisories'][0]['label'] === 'CVE-2026-1'
                && collect($versions)->firstWhere('label', 'nginx')['advisories'] === []));
});

it('notifies about a new advisory during an open incident and undoes the acknowledgement', function () {
    config(['sextant.notifications.discord_webhook_url' => 'https://discord.test/webhook']);
    Http::fake(['discord.test/*' => Http::response(['id' => '1'])]);
    Advisory::factory()->create();
    $repository = livewireRepository('v4.3.3');
    checkPackages($repository);
    $incident = Incident::query()->sole();
    app(IncidentManager::class)->acknowledge($incident, $this->admin);

    // The same again says nothing new.
    checkPackages($repository);
    expect($incident->fresh()->isAcknowledged())->toBeTrue();

    Advisory::factory()->create(['identifier' => 'CVE-2026-9', 'title' => 'Another one', 'severity' => AdvisorySeverity::High]);

    $incident->refresh();
    $event = $incident->events()->where('type', IncidentEventType::NewFinding)->sole();

    expect(Incident::query()->count())->toBe(1)
        ->and($incident->isAcknowledged())->toBeFalse()
        ->and($event->notify)->toBeTrue()
        ->and($event->message)->toBe('livewire/livewire v4.3.3: CVE-2026-9 (high, fixed in 4.3.4)')
        ->and(Activity::query()->where('type', 'incident.new_finding')->count())->toBe(1);

    $incident->events()->whereKeyNot($event->id)->update(['notified_at' => now()]);
    $this->travel(21)->seconds();
    app(NotificationFlusher::class)->flush(now());

    Http::assertSent(fn ($request): bool => $request['embeds'][0]['title'] === '🟠 media24/svet24 — Packages'
        && str_contains($request['embeds'][0]['description'], '**New:** livewire/livewire v4.3.3: CVE-2026-9 (high, fixed in 4.3.4)')
        && str_contains($request['embeds'][0]['description'], '— Another one [Advisory](https://github.com/livewire/livewire/security/advisories/GHSA-g3hc-697w-wm82)'));
});

it('escalates once, not twice, when the new advisory is critical', function () {
    Advisory::factory()->create();
    $repository = livewireRepository('v4.3.3');
    checkPackages($repository);
    $incident = Incident::query()->sole();
    app(IncidentManager::class)->acknowledge($incident, $this->admin);

    Advisory::factory()->critical()->create();

    expect($incident->fresh())->severity->toBe(Status::Error)->acknowledged_at->toBeNull()
        ->and($incident->events()->orderBy('id')->pluck('type')->all())
        ->toBe([IncidentEventType::Opened, IncidentEventType::Acknowledged, IncidentEventType::Escalated]);
});

it('stays quiet when an update is still affected by the same advisory', function () {
    Advisory::factory()->create();
    $repository = livewireRepository('v4.3.1');
    checkPackages($repository);

    checkPackages(livewireRepository('v4.3.3'));

    expect(Incident::query()->sole()->events()->pluck('type')->all())->toBe([IncidentEventType::Opened]);
});

it('adds, changes and removes advisories, re-running only the checks they concern', function () {
    $packages = Monitor::factory()->on(Repository::factory()->create(), 'repository.packages')->create(['next_run_at' => now()->addDay()]);
    $versions = Monitor::factory()->on(Server::factory()->create(), 'server.versions')->create(['next_run_at' => now()->addDay()]);
    Queue::fake();

    $this->actingAs($this->admin)->post(route('advisories.store'), advisoryInput([
        'name' => ' Livewire/Livewire ',
        'affected' => [['range' => '>=4.3.2,<4.4.14', 'fixed' => 'v4.4.14'], ['range' => '', 'fixed' => '']],
    ]))->assertSessionHasNoErrors();
    $advisory = Advisory::query()->sole();

    expect($advisory)
        ->ecosystem->toBe(Ecosystem::Composer)
        ->software->toBeNull()
        ->name->toBe('livewire/livewire')
        ->set_by->toBe($this->admin->id)
        ->affected->toEqual([['range' => '>= 4.3.2, < 4.4.14', 'fixed' => '4.4.14']]);
    Queue::assertPushed(RunMonitor::class, 1);
    Queue::assertPushed(RunMonitor::class, fn (RunMonitor $job): bool => $job->monitorId === $packages->id);

    // A saved advisory keeps its target.
    $this->put(route('advisories.update', $advisory), advisoryInput(['target' => 'nginx', 'severity' => 'critical']))->assertSessionHasNoErrors();
    expect($advisory->fresh())->target()->toBe('composer')->severity->toBe(AdvisorySeverity::Critical)->affected->toHaveCount(2);

    $this->delete(route('advisories.destroy', $advisory));
    Queue::assertPushed(RunMonitor::class, 3);

    $this->post(route('advisories.store'), advisoryInput(['target' => 'nginx', 'name' => 'ignored', 'affected' => [['range' => '>= 1.3.0, <= 1.29.4', 'fixed' => '1.30.1']]]))
        ->assertSessionHasNoErrors();
    expect(Advisory::query()->sole())->software->toBe(Software::Nginx)->name->toBeNull()->ecosystem->toBeNull();
    Queue::assertPushed(RunMonitor::class, fn (RunMonitor $job): bool => $job->monitorId === $versions->id);

    expect(Activity::query()->where('type', 'like', 'advisory.%')->orderBy('id')->pluck('summary')->all())->toBe([
        'Advisory CVE-2026-81887 for livewire/livewire (Composer) added: >= 4.3.2, < 4.4.14',
        'Advisory CVE-2026-81887 for livewire/livewire (Composer) changed to >= 3.0.0-beta.1, <= 3.8.2 or >= 4.0.0-beta.1, <= 4.3.3',
        'Advisory CVE-2026-81887 for livewire/livewire (Composer) removed',
        'Advisory CVE-2026-81887 for nginx added: >= 1.3.0, <= 1.29.4',
    ]);
});

it('allows the same CVE for another package, and several per package', function () {
    Advisory::factory()->create();

    $this->actingAs($this->admin)->post(route('advisories.store'), advisoryInput(['name' => 'livewire/flux']))->assertSessionHasNoErrors();
    $this->post(route('advisories.store'), advisoryInput(['identifier' => 'CVE-2026-9']))->assertSessionHasNoErrors();
    $this->post(route('advisories.store'), advisoryInput(['target' => 'php', 'affected' => [['range' => '< 8.2.26']]]))->assertSessionHasNoErrors();

    expect(Advisory::query()->count())->toBe(4);
});

it('validates advisories', function (array $changes, string $field, string $message) {
    Advisory::factory()->create();
    Advisory::factory()->forSoftware(Software::Nginx, '< 1.30.1')->create(['identifier' => 'CVE-2026-3']);

    $this->actingAs($this->admin)->post(route('advisories.store'), advisoryInput(['identifier' => null, ...$changes]))
        ->assertSessionHasErrors([$field => $message]);
})->with([
    'no target' => [['target' => 'os'], 'target', 'Choose what the advisory applies to.'],
    'no package' => [['name' => ''], 'name', 'Enter the package the advisory is for.'],
    'no vendor' => [['name' => 'livewire'], 'name', 'Enter the package as vendor/name, e.g. laravel/framework.'],
    'listed already' => [['identifier' => 'cve-2026-81887'], 'identifier', 'This advisory is already listed for it; change that one instead.'],
    'listed already for software' => [['target' => 'nginx', 'identifier' => 'CVE-2026-3'], 'identifier', 'This advisory is already listed for it; change that one instead.'],
    'no severity' => [['severity' => ''], 'severity', 'Choose how severe it is.'],
    'no ranges' => [['affected' => [['range' => ' ', 'fixed' => '']]], 'affected', 'Enter at least one range, e.g. >= 4.3.2, < 4.4.14.'],
    'the > lost when pasting' => [['affected' => [['range' => '= 4.3.2, < 4.4.14', 'fixed' => '4.4.14']]], 'affected.0.range', '= 4.3.2 is only that one version. Did you mean >= 4.3.2?'],
    'a fix without a range' => [['affected' => [['range' => '', 'fixed' => '4.4.14']]], 'affected.0.range', 'Enter the affected versions, e.g. >= 4.3.2, < 4.4.14.'],
    'a fix that is affected' => [['affected' => [['range' => '<= 4.4.14', 'fixed' => '4.4.14']]], 'affected.0.fixed', '4.4.14 is still in the affected range.'],
    'a fix that is no version' => [['affected' => [['range' => '< 4.4.14', 'fixed' => 'latest']]], 'affected.0.fixed', 'Enter one version, e.g. 4.4.14.'],
    'a letter release Sextant reads without it' => [['target' => 'openssl', 'affected' => [['range' => '< 1.1.1w']]], 'affected.0.range', '1.1.1w is not a version.'],
]);

it('shows what an advisory affects on every page', function () {
    $repository = Repository::factory()->create(['owner' => 'media24', 'name' => 'svet24', 'read_at' => now()]);
    RepositoryPackage::query()->create(['repository_id' => $repository->id, 'ecosystem' => 'composer', 'name' => 'livewire/livewire', 'version' => 'v4.4.0', 'dev' => false, 'direct' => false]);
    RepositoryPackage::query()->create(['repository_id' => $repository->id, 'ecosystem' => 'composer', 'name' => 'laravel/framework', 'version' => 'v13.40.0', 'dev' => false, 'direct' => true]);
    $web02 = Server::factory()->create(['name' => 'web02']);
    ServerSoftware::query()->create(['server_id' => $web02->id, 'software' => 'nginx', 'branch' => '', 'version' => '1.26.2', 'read_at' => now(), 'fetched_at' => now()]);
    Advisory::factory()->create();
    Advisory::factory()->critical()->create();
    Advisory::factory()->forSoftware(Software::Nginx, '>= 1.3.0, <= 1.29.4')->create(['severity' => AdvisorySeverity::Low]);
    $site = Site::factory()->create(['github_url' => $repository->url]);

    $this->actingAs(User::factory()->reader()->create())->get(route('minimum-versions.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('advisories', 3)
            ->where('advisories.0.identifier', 'GHSA-cj62-77f8-5j8p')
            ->where('advisories.0.resources', [['type' => 'repository', 'id' => $repository->id, 'name' => 'media24/svet24', 'version' => 'v4.4.0']])
            ->where('advisories.1.identifier', 'CVE-2026-81887')
            ->where('advisories.1.resources', [])
            ->where('advisories.1.affected.1', ['range' => '>= 4.0.0-beta.1, <= 4.3.3', 'fixed' => '4.3.4'])
            ->where('advisories.2.resources.0.name', 'web02')
            ->where('advisory_targets.0', ['value' => 'composer', 'label' => 'Composer package', 'package' => true]));

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->has('advisories', 2));
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page->where('repositories.0.affected_count', 1)->where('repositories.0.below_count', 0));
    $this->get(route('repositories.show', $repository))
        ->assertInertia(fn (Assert $page) => $page->where('packages', fn ($packages) => collect($packages)->firstWhere('name', 'livewire/livewire')['advisories'][0]['fixed'] === '4.4.14'
            && collect($packages)->firstWhere('name', 'laravel/framework')['advisories'] === []));
    // Without a minimum, but affected: it belongs on the site's Packages card.
    $this->get(route('sites.show', $site))
        ->assertInertia(fn (Assert $page) => $page->has('repository.watched', 1)->where('repository.watched.0.name', 'livewire/livewire')->where('repository.watched.0.below_minimum', false));
});

/** @return array<string, mixed> as GitHub's API returns GHSA-g3hc-697w-wm82 */
function githubAdvisory(array $changes = []): array
{
    return array_replace([
        'ghsa_id' => 'GHSA-g3hc-697w-wm82',
        'cve_id' => 'CVE-2026-81887',
        'html_url' => 'https://github.com/advisories/GHSA-g3hc-697w-wm82',
        'summary' => 'Livewire DOM-based cross-site scripting during client-side state handling',
        'severity' => 'medium',
        'withdrawn_at' => null,
        'vulnerabilities' => [
            ['package' => ['ecosystem' => 'composer', 'name' => 'livewire/livewire'], 'vulnerable_version_range' => '>= 3.0.0-beta.1, <= 3.8.2', 'patched_versions' => '>=3.8.3'],
            ['package' => ['ecosystem' => 'composer', 'name' => 'livewire/livewire'], 'vulnerable_version_range' => '>= 4.0.0-beta.1, <= 4.3.3', 'patched_versions' => '>=4.3.4'],
        ],
    ], $changes);
}

it('imports a GitHub advisory into the form without saving it', function (string $link, ?string $owner, string $url) {
    $client = app(AdvisoryClient::class)->respond(githubAdvisory());

    $this->actingAs($this->admin)->postJson(route('advisories.import'), ['link' => $link])
        ->assertOk()
        ->assertExactJson([
            'identifier' => 'CVE-2026-81887',
            'title' => 'Livewire DOM-based cross-site scripting during client-side state handling',
            'url' => $url,
            'severity' => 'medium',
            'packages' => [[
                'ecosystem' => 'composer',
                'name' => 'livewire/livewire',
                'used' => false,
                'affected' => [
                    ['range' => '>= 3.0.0-beta.1, <= 3.8.2', 'fixed' => '3.8.3'],
                    ['range' => '>= 4.0.0-beta.1, <= 4.3.3', 'fixed' => '4.3.4'],
                ],
            ]],
        ]);

    expect($client->requests)->toBe([['id' => 'GHSA-g3hc-697w-wm82', 'owner' => $owner, 'repository' => $owner]])
        ->and(Advisory::query()->count())->toBe(0);
})->with([
    'repository page' => ['https://github.com/livewire/livewire/security/advisories/GHSA-g3hc-697w-wm82', 'livewire', 'https://github.com/livewire/livewire/security/advisories/GHSA-g3hc-697w-wm82'],
    'database page' => ['https://github.com/advisories/GHSA-g3hc-697w-wm82?tab=x', null, 'https://github.com/advisories/GHSA-g3hc-697w-wm82'],
    'bare id' => [' ghsa-G3HC-697w-wm82 ', null, 'https://github.com/advisories/GHSA-g3hc-697w-wm82'],
]);

it('offers every tracked package of an advisory, those in use first', function () {
    RepositoryPackage::query()->create(['repository_id' => Repository::factory()->create()->id, 'ecosystem' => 'npm', 'name' => 'axios', 'version' => '1.7.9', 'dev' => false, 'direct' => true]);
    $package = fn (string $ecosystem, string $name): array => ['package' => ['ecosystem' => $ecosystem, 'name' => $name], 'vulnerable_version_range' => '< 2', 'first_patched_version' => null];
    app(AdvisoryClient::class)->respond(githubAdvisory(['cve_id' => null, 'severity' => 'unknown', 'vulnerabilities' => [$package('composer', 'Acme/Axios'), $package('pip', 'axios'), $package('npm', 'axios')]]));

    $this->actingAs($this->admin)->postJson(route('advisories.import'), ['link' => 'GHSA-g3hc-697w-wm82'])
        ->assertJsonPath('identifier', 'GHSA-g3hc-697w-wm82')
        ->assertJsonPath('severity', null)
        ->assertJsonPath('packages.0', ['ecosystem' => 'npm', 'name' => 'axios', 'used' => true, 'affected' => [['range' => '< 2', 'fixed' => null]]])
        ->assertJsonPath('packages.1.name', 'acme/axios')
        ->assertJsonCount(2, 'packages');
});

it('explains why an advisory can\'t be imported', function (string $link, array $changes, string $message) {
    app(AdvisoryClient::class)->respond(githubAdvisory($changes));

    $this->actingAs($this->admin)->postJson(route('advisories.import'), ['link' => $link])
        ->assertJsonValidationErrors(['link' => $message]);
})->with([
    'another site' => ['https://evil.example/advisories/GHSA-g3hc-697w-wm82', [], 'Paste a GitHub advisory link'],
    'another page' => ['https://github.com/livewire/livewire', [], 'Paste a GitHub advisory link'],
    'unknown' => ['GHSA-2222-2222-2222', [], 'Advisory not found on GitHub.'],
    'withdrawn' => ['GHSA-g3hc-697w-wm82', ['withdrawn_at' => '2024-02-13T00:06:36Z'], 'GitHub withdrew this advisory.'],
    'nothing tracked' => ['GHSA-g3hc-697w-wm82', ['vulnerabilities' => [['package' => ['ecosystem' => 'pip', 'name' => 'django']]]], 'This advisory is for no Composer or npm package.'],
]);

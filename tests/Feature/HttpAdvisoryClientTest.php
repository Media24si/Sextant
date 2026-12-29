<?php

use App\Checks\CheckCouldNotRun;
use App\Net\Real\HttpAdvisoryClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The real advisory client (SPEC §11.10) against faked HTTP: the reviewed
 * database first, then the repository's own advisory.
 */
const REVIEWED = 'api.github.com/advisories/GHSA-cj62-77f8-5j8p';
const PUBLISHED = 'api.github.com/repos/livewire/livewire/security-advisories/GHSA-cj62-77f8-5j8p';

function advisoryJson(string $fixedKey, string $fixed): array
{
    return [
        'ghsa_id' => 'GHSA-cj62-77f8-5j8p', 'cve_id' => null, 'html_url' => 'https://github.com/x', 'summary' => 'RCE', 'severity' => 'critical',
        'vulnerabilities' => [['package' => ['ecosystem' => 'composer', 'name' => 'livewire/livewire'], 'vulnerable_version_range' => '>= 4.3.2, < 4.4.14', $fixedKey => $fixed]],
    ];
}

it('reads the reviewed advisory without a token', function () {
    Http::fake([REVIEWED => Http::response(advisoryJson('first_patched_version', '4.4.14'))]);

    $advisory = (new HttpAdvisoryClient)->find('GHSA-cj62-77f8-5j8p', 'livewire', 'livewire');

    expect($advisory->severity)->toBe('critical')
        ->and($advisory->vulnerabilities)->toBe([['ecosystem' => 'composer', 'name' => 'livewire/livewire', 'range' => '>= 4.3.2, < 4.4.14', 'fixed' => '4.4.14']]);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
});

it('falls back to the repository for an advisory that isn\'t reviewed yet', function () {
    Http::fake([REVIEWED => Http::response(['message' => 'Not Found'], 404), PUBLISHED => Http::response(advisoryJson('patched_versions', '>= 4.4.14'))]);

    expect((new HttpAdvisoryClient)->find('GHSA-cj62-77f8-5j8p', 'livewire', 'livewire')->vulnerabilities[0]['fixed'])->toBe('4.4.14');
});

it('explains what went wrong', function (int $status, array $headers, ?string $owner, string $message) {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'nope'], $status, $headers)]);

    expect(fn () => (new HttpAdvisoryClient)->find('GHSA-cj62-77f8-5j8p', $owner, $owner))->toThrow(CheckCouldNotRun::class, $message);
})->with([
    'not found' => [404, [], 'livewire', 'Advisory not found on GitHub.'],
    'not found, maybe new' => [404, [], null, 'paste the link to it in its repository'],
    'rate limited' => [403, ['x-ratelimit-remaining' => '0'], null, 'GitHub rate limit reached'],
    'server error' => [502, [], null, 'GitHub returned HTTP 502.'],
]);

<?php

namespace App\Net\Real;

use App\Checks\CheckCouldNotRun;
use App\Net\AdvisoryClient;
use App\Net\Results\GithubAdvisory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class HttpAdvisoryClient implements AdvisoryClient
{
    public function find(string $ghsaId, ?string $owner = null, ?string $repository = null): GithubAdvisory
    {
        $reviewed = $this->get('/advisories/'.rawurlencode($ghsaId));

        if ($reviewed !== null && ($reviewed->vulnerabilities !== [] || $owner === null || $repository === null)) {
            return $reviewed;
        }

        $published = $owner !== null && $repository !== null
            ? $this->get('/repos/'.rawurlencode($owner).'/'.rawurlencode($repository).'/security-advisories/'.rawurlencode($ghsaId))
            : null;

        return $published ?? $reviewed ?? throw new CheckCouldNotRun($owner === null
            ? 'Advisory not found on GitHub. If it is new, paste the link to it in its repository.'
            : 'Advisory not found on GitHub.');
    }

    /**
     * Null when GitHub doesn't have it.
     *
     * @throws CheckCouldNotRun
     */
    private function get(string $path): ?GithubAdvisory
    {
        try {
            $response = $this->send($path);
        } catch (ConnectionException) {
            throw new CheckCouldNotRun('GitHub could not be reached. Try again, or fill in the advisory by hand.');
        }

        if ($response->status() === 404) {
            return null;
        }

        if ($response->status() === 429 || ($response->status() === 403 && $response->header('x-ratelimit-remaining') === '0')) {
            throw new CheckCouldNotRun('GitHub rate limit reached. Try again within the hour, or fill in the advisory by hand.');
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json)) {
            throw new CheckCouldNotRun("GitHub returned HTTP {$response->status()}.");
        }

        return GithubAdvisory::fromJson($json);
    }

    private function send(string $path): Response
    {
        return Http::withUserAgent((string) config('sextant.user_agent'))
            ->accept('application/vnd.github+json')
            ->withHeaders(['X-GitHub-Api-Version' => (string) config('sextant.github.api_version')])
            ->timeout((int) config('sextant.github.timeout'))
            ->get(rtrim((string) config('sextant.github.api_url'), '/').$path);
    }
}

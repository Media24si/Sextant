<?php

namespace App\Net\Fake;

use App\Checks\CheckCouldNotRun;
use App\Net\AdvisoryClient;
use App\Net\Results\GithubAdvisory;

/** Canned advisories for tests, by GHSA id. Unknown ones are not found. */
class FakeAdvisoryClient implements AdvisoryClient
{
    /** @var array<string, GithubAdvisory> */
    private array $advisories = [];

    /** @var list<array{id: string, owner: string|null, repository: string|null}> */
    public array $requests = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(AdvisoryClient::class, $fake);

        return $fake;
    }

    /**
     * @param  array<string, mixed>  $json  as GitHub's API returns it
     */
    public function respond(array $json): self
    {
        $advisory = GithubAdvisory::fromJson($json);
        $this->advisories[$advisory->ghsaId] = $advisory;

        return $this;
    }

    public function find(string $ghsaId, ?string $owner = null, ?string $repository = null): GithubAdvisory
    {
        $this->requests[] = ['id' => $ghsaId, 'owner' => $owner, 'repository' => $repository];

        return $this->advisories[$ghsaId] ?? throw new CheckCouldNotRun('Advisory not found on GitHub.');
    }
}

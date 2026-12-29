<?php

namespace App\Net;

use App\Checks\CheckCouldNotRun;
use App\Net\Results\GithubAdvisory;

/** Reads one public security advisory from GitHub, without a token (SPEC §11.10). */
interface AdvisoryClient
{
    /**
     * From GitHub's reviewed database (`GET /advisories/{ghsa}`). A new
     * advisory isn't there for hours or days, so with a repository it falls
     * back to the one its maintainers published
     * (`GET /repos/{owner}/{repo}/security-advisories/{ghsa}`).
     *
     * @throws CheckCouldNotRun "Advisory not found on GitHub", "GitHub rate limit reached", …
     */
    public function find(string $ghsaId, ?string $owner = null, ?string $repository = null): GithubAdvisory;
}

<?php

namespace App\Data\Advisories;

use App\Enums\AdvisorySeverity;
use Spatie\LaravelData\Data;

/** An advisory read from GitHub, to fill in the form with (SPEC §11.10). Nothing is saved yet. */
class AdvisoryDraftData extends Data
{
    public function __construct(
        public string $identifier,
        public string $title,
        public string $url,
        /** Null when GitHub doesn't say. */
        public ?AdvisorySeverity $severity,
        /** @var list<AdvisoryDraftPackageData> packages locked in a repository first */
        public array $packages,
    ) {}
}

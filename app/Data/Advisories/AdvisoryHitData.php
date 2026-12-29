<?php

namespace App\Data\Advisories;

use App\Advisories\Advisories;
use App\Advisories\AdvisoryHit;
use App\Enums\AdvisorySeverity;
use App\Models\RepositoryPackage;
use App\Models\ServerSoftware;
use Spatie\LaravelData\Data;

/** An advisory that affects the version it's shown beside (SPEC §11.10). */
class AdvisoryHitData extends Data
{
    public function __construct(
        public int $id,
        /** The CVE or GHSA id, or the title. */
        public string $label,
        public string $title,
        public ?string $url,
        public AdvisorySeverity $severity,
        /** The version that fixes it on this version's line; null when there is none yet. */
        public ?string $fixed,
    ) {}

    /**
     * Every advisory affecting a version, worst first.
     *
     * @return list<self>
     */
    public static function listFor(RepositoryPackage|ServerSoftware $row): array
    {
        return array_map(fn (AdvisoryHit $hit): self => new self(
            id: $hit->advisory->id,
            label: $hit->advisory->shortLabel(),
            title: $hit->advisory->title,
            url: $hit->advisory->url,
            severity: $hit->advisory->severity,
            fixed: $hit->fixed,
        ), app(Advisories::class)->affecting($row));
    }
}

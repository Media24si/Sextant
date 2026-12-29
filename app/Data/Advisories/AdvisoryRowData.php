<?php

namespace App\Data\Advisories;

use App\Enums\AdvisorySeverity;
use App\Models\Advisory;
use Spatie\LaravelData\Data;

/** An advisory on the Minimum versions page and the dashboard (SPEC §13.6, §11.10). */
class AdvisoryRowData extends Data
{
    public function __construct(
        public int $id,
        /** composer, npm, nginx, php, … */
        public string $target,
        /** The package; null for server software. */
        public ?string $name,
        /** e.g. "livewire/livewire (Composer)" or "nginx" */
        public string $target_label,
        public ?string $identifier,
        public string $title,
        public ?string $url,
        public AdvisorySeverity $severity,
        /** @var list<AffectedRangeData> */
        public array $affected,
        public ?string $note,
        /** @var list<AdvisoryResourceData> servers or repositories with an affected version */
        public array $resources,
        public string $set_by,
        public string $updated_at,
    ) {}

    /**
     * @param  list<AdvisoryResourceData>  $resources
     */
    public static function fromModel(Advisory $advisory, array $resources): self
    {
        return new self(
            id: $advisory->id,
            target: $advisory->target(),
            name: $advisory->name,
            target_label: $advisory->targetLabel(),
            identifier: $advisory->identifier,
            title: $advisory->title,
            url: $advisory->url,
            severity: $advisory->severity,
            affected: array_map(fn (array $entry): AffectedRangeData => new AffectedRangeData($entry['range'], $entry['fixed']), $advisory->affected),
            note: $advisory->note,
            resources: $resources,
            set_by: $advisory->setBy->name,
            updated_at: ($advisory->updated_at ?? $advisory->created_at ?? now())->toIso8601String(),
        );
    }
}

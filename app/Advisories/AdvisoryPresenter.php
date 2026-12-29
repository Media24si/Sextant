<?php

namespace App\Advisories;

use App\Data\Advisories\AdvisoryResourceData;
use App\Data\Advisories\AdvisoryRowData;
use App\Models\Advisory;

/** Turns advisories into rows with the servers and repositories they affect (SPEC §13.6). */
class AdvisoryPresenter
{
    public function __construct(private Advisories $advisories) {}

    /**
     * Worst first, then newest first.
     *
     * @return list<AdvisoryRowData>
     */
    public function rows(): array
    {
        $resources = [];

        foreach ($this->advisories->software()->load('server') as $row) {
            foreach ($this->advisories->affecting($row) as $hit) {
                $resources[$hit->advisory->id]["{$row->server_id}@{$row->version}"] = new AdvisoryResourceData('server', $row->server_id, $row->server->name, $row->version);
            }
        }

        foreach ($this->advisories->packages()->load('repository') as $package) {
            foreach ($this->advisories->affecting($package) as $hit) {
                $resources[$hit->advisory->id]["{$package->repository_id}@{$package->version}"] = new AdvisoryResourceData('repository', $package->repository_id, $package->repository->fullName(), $package->version);
            }
        }

        return array_values(Advisory::query()->with('setBy')->orderByDesc('id')->get()
            ->sortBy(fn (Advisory $advisory): int => $advisory->severity->order())
            ->map(fn (Advisory $advisory): AdvisoryRowData => AdvisoryRowData::fromModel($advisory, array_values($resources[$advisory->id] ?? [])))
            ->all());
    }

    /**
     * Only those that affect something now, for the dashboard.
     *
     * @return list<AdvisoryRowData>
     */
    public function active(): array
    {
        return array_values(array_filter($this->rows(), fn (AdvisoryRowData $row): bool => $row->resources !== []));
    }
}

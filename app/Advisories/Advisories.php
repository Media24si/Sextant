<?php

namespace App\Advisories;

use App\Enums\AdvisorySeverity;
use App\Enums\Status;
use App\Models\Advisory;
use App\Models\RepositoryPackage;
use App\Models\ServerSoftware;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Which locked packages and server software an advisory affects (SPEC
 * §11.10). Independent of the minimums: a version can be below its minimum,
 * affected by any number of advisories, or both. Cached per request or job.
 *
 * @phpstan-type Finding array{software: string, branch: string, version: string, advisory_id: int, advisory: string, title: string, severity: string, url: string|null, fixed: string|null}
 */
class Advisories
{
    /** @var Collection<string, Collection<int, Advisory>>|null by target */
    private ?Collection $advisories = null;

    /**
     * The advisories that affect this version, worst first.
     *
     * @return list<AdvisoryHit>
     */
    public function affecting(RepositoryPackage|ServerSoftware $row): array
    {
        $key = $row instanceof RepositoryPackage
            ? self::key($row->ecosystem->value, $row->name)
            : self::key($row->software->value);
        $hits = [];

        foreach ($this->all()->get($key) ?? [] as $advisory) {
            $entry = $advisory->affects($row->version);

            if ($entry !== null) {
                $hits[] = new AdvisoryHit($advisory, $entry['fixed']);
            }
        }

        return $hits;
    }

    /**
     * Every advisory affecting these versions, worst first: what a check
     * stores and its incident and Discord message show.
     *
     * @param  iterable<RepositoryPackage>|iterable<ServerSoftware>  $rows
     * @return list<Finding>
     */
    public function findings(iterable $rows): array
    {
        $findings = [];

        foreach ($rows as $row) {
            foreach ($this->affecting($row) as $hit) {
                $findings[] = [
                    'software' => $row instanceof RepositoryPackage ? $row->name : $row->label(),
                    'branch' => $row instanceof RepositoryPackage ? '' : $row->branch,
                    'version' => $row->version,
                    'advisory_id' => $hit->advisory->id,
                    'advisory' => $hit->advisory->shortLabel(),
                    'title' => $hit->advisory->title,
                    'severity' => $hit->advisory->severity->value,
                    'url' => $hit->advisory->url,
                    'fixed' => $hit->fixed,
                ];
            }
        }

        // Stable, so equally bad ones keep the order of the rows.
        usort($findings, fn (array $a, array $b): int => AdvisorySeverity::from($a['severity'])->order() <=> AdvisorySeverity::from($b['severity'])->order());

        return $findings;
    }

    /**
     * Error with a critical advisory, Warning with any other, OK without.
     *
     * @param  list<Finding>  $findings
     */
    public static function status(array $findings): Status
    {
        return $findings === []
            ? Status::Ok
            : Status::worst(...array_map(fn (array $finding): Status => AdvisorySeverity::from($finding['severity'])->status(), $findings));
    }

    /**
     * Locked packages an advisory affects, of the given repositories or all.
     *
     * @param  list<int>|null  $repositoryIds
     * @return EloquentCollection<int, RepositoryPackage>
     */
    public function packages(?array $repositoryIds = null): EloquentCollection
    {
        $targets = $this->all()->map(fn (Collection $advisories): Advisory => $advisories->firstOrFail())
            ->filter(fn (Advisory $advisory): bool => $advisory->ecosystem !== null);

        if ($targets->isEmpty()) {
            return new EloquentCollection;
        }

        return RepositoryPackage::query()
            ->when($repositoryIds !== null, fn ($query) => $query->whereIn('repository_id', $repositoryIds))
            ->where(function ($query) use ($targets): void {
                foreach ($targets as $advisory) {
                    $query->orWhere(fn ($query) => $query->where('ecosystem', $advisory->ecosystem?->value)->where('name', $advisory->name));
                }
            })
            ->whereHas('repository')
            ->get()
            ->filter(fn (RepositoryPackage $package): bool => $this->affecting($package) !== [])
            ->values();
    }

    /**
     * Readings of existing servers an advisory affects.
     *
     * @return EloquentCollection<int, ServerSoftware>
     */
    public function software(): EloquentCollection
    {
        $software = $this->all()->map(fn (Collection $advisories): ?string => $advisories->firstOrFail()->software?->value)->filter()->values();

        if ($software->isEmpty()) {
            return new EloquentCollection;
        }

        return ServerSoftware::query()
            ->whereIn('software', $software->all())
            ->whereHas('server')
            ->get()
            ->filter(fn (ServerSoftware $row): bool => $this->affecting($row) !== [])
            ->values();
    }

    /**
     * Ids of the servers an advisory affects, for the Servers filter.
     *
     * @return list<int>
     */
    public function serverIds(): array
    {
        return array_values(array_unique($this->software()->map(fn (ServerSoftware $row): int => $row->server_id)->all()));
    }

    /** Forget cached advisories, e.g. after one changed. */
    public function flush(): void
    {
        $this->advisories = null;
    }

    /**
     * @return Collection<string, Collection<int, Advisory>>
     */
    private function all(): Collection
    {
        return $this->advisories ??= Advisory::query()->orderBy('id')->get()->toBase()
            ->sortBy(fn (Advisory $advisory): int => $advisory->severity->order())
            ->groupBy(fn (Advisory $advisory): string => self::key($advisory->target(), $advisory->name));
    }

    private static function key(string $target, ?string $name = null): string
    {
        return $name === null ? $target : $target.':'.strtolower($name);
    }
}

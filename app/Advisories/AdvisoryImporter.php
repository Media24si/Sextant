<?php

namespace App\Advisories;

use App\Checks\CheckCouldNotRun;
use App\Data\Advisories\AdvisoryDraftData;
use App\Data\Advisories\AdvisoryDraftPackageData;
use App\Data\Advisories\AffectedRangeData;
use App\Enums\AdvisorySeverity;
use App\Enums\Ecosystem;
use App\Models\Advisory;
use App\Models\RepositoryPackage;
use App\Net\AdvisoryClient;

/**
 * Turns a GitHub advisory link into a draft for the form (SPEC §11.10). Only
 * on an admin's request: Sextant never looks for advisories itself.
 */
class AdvisoryImporter
{
    private const GHSA = 'GHSA(?:-[23456789cfghjmpqrvwx]{4}){3}';

    public function __construct(private AdvisoryClient $client) {}

    /**
     * @param  string  $link  a GitHub advisory page, of a repository or github.com/advisories, or a bare GHSA id
     *
     * @throws CheckCouldNotRun when it can't be read or has nothing Sextant tracks
     */
    public function draft(string $link): AdvisoryDraftData
    {
        $link = trim($link);

        if (preg_match('~^(?:https://github\.com/(?:advisories|(?<owner>[\w.-]+)/(?<repository>[\w.-]+)/security/advisories)/)?(?<id>'.self::GHSA.')/?(?:[?#].*)?$~i', $link, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new CheckCouldNotRun('Paste a GitHub advisory link, e.g. https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p.');
        }

        // The API only knows the id as GHSA-xxxx-xxxx-xxxx.
        $id = 'GHSA'.strtolower(substr((string) $match['id'], 4));
        $advisory = $this->client->find($id, $match['owner'], $match['repository']);

        if ($advisory->withdrawn) {
            throw new CheckCouldNotRun('GitHub withdrew this advisory.');
        }

        $packages = [];

        foreach ($advisory->vulnerabilities as $item) {
            $ecosystem = Ecosystem::tryFrom($item['ecosystem']);

            if ($ecosystem !== null) {
                $name = $ecosystem === Ecosystem::Composer ? strtolower($item['name']) : $item['name'];
                $packages["{$ecosystem->value}:{$name}"]['ecosystem'] = $ecosystem;
                $packages["{$ecosystem->value}:{$name}"]['name'] = $name;
                $packages["{$ecosystem->value}:{$name}"]['affected'][] = new AffectedRangeData($this->range($item['range']), $item['fixed']);
            }
        }

        if ($packages === []) {
            throw new CheckCouldNotRun('This advisory is for no Composer or npm package. Fill it in by hand if it concerns server software.');
        }

        $drafts = array_map(fn (array $package): AdvisoryDraftPackageData => new AdvisoryDraftPackageData(
            ecosystem: $package['ecosystem'],
            name: $package['name'],
            used: RepositoryPackage::query()->where('ecosystem', $package['ecosystem'])->where('name', $package['name'])->whereHas('repository')->exists(),
            affected: $package['affected'],
        ), array_values($packages));
        usort($drafts, fn (AdvisoryDraftPackageData $a, AdvisoryDraftPackageData $b): int => $b->used <=> $a->used);

        return new AdvisoryDraftData(
            identifier: $advisory->cveId ?? $id,
            title: mb_strimwidth($advisory->title, 0, 255, '…'),
            url: $match['owner'] !== null ? "https://github.com/{$match['owner']}/{$match['repository']}/security/advisories/{$id}" : "https://github.com/advisories/{$id}",
            severity: AdvisorySeverity::fromGithub($advisory->severity),
            packages: $drafts,
        );
    }

    /** As Sextant writes ranges; one it can't read is kept for the admin to fix. */
    private function range(string $range): string
    {
        try {
            return (string) VersionRange::parse($range, Advisory::comparison(null));
        } catch (InvalidVersionRange) {
            return $range;
        }
    }
}

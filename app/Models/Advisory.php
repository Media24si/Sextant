<?php

namespace App\Models;

use App\Advisories\InvalidVersionRange;
use App\Advisories\VersionRange;
use App\Enums\AdvisorySeverity;
use App\Enums\Ecosystem;
use App\Enums\Software;
use App\Observers\AdvisoryObserver;
use App\Versions\PreciseVersion;
use App\Versions\VersionComparator;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\AdvisoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A security advisory (SPEC §3.24, §11.10) for one package (`ecosystem` and
 * `name`) or one piece of server software (`software`), with the version
 * ranges it affects and the version that fixes each.
 *
 * @property int $id
 * @property Software|null $software
 * @property Ecosystem|null $ecosystem
 * @property string|null $name
 * @property string|null $identifier CVE-2026-81887 or GHSA-cj62-77f8-5j8p
 * @property string $title
 * @property string|null $url
 * @property AdvisorySeverity $severity
 * @property list<array{range: string, fixed: string|null}> $affected
 * @property string|null $note
 * @property int $set_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read User $setBy
 */
#[ObservedBy(AdvisoryObserver::class)]
#[Fillable(['software', 'ecosystem', 'name', 'identifier', 'title', 'url', 'severity', 'affected', 'note'])]
class Advisory extends Model
{
    /** @use HasFactory<AdvisoryFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'software' => Software::class,
            'ecosystem' => Ecosystem::class,
            'severity' => AdvisorySeverity::class,
            'affected' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by')->withTrashed();
    }

    /** `composer`, `npm`, `nginx`, `php`, …: what the form's "Applies to" chooses. */
    public function target(): string
    {
        return (string) ($this->ecosystem->value ?? $this->software?->value);
    }

    /** "livewire/livewire (Composer)" or "nginx". */
    public function targetLabel(): string
    {
        return $this->ecosystem !== null
            ? "{$this->name} ({$this->ecosystem->label()})"
            : (string) $this->software?->label();
    }

    /** The CVE or GHSA id, or the title when it has neither. */
    public function shortLabel(): string
    {
        return $this->identifier ?? $this->title;
    }

    /** ">= 3.0.0-beta.1, <= 3.8.2 or >= 4.0.0-beta.1, <= 4.3.3" */
    public function rangesList(): string
    {
        return implode(' or ', array_column($this->affected, 'range'));
    }

    /**
     * The range a version is in, with the version that fixes it; null when
     * the advisory doesn't affect it.
     *
     * @return array{range: string, fixed: string|null}|null
     */
    public function affects(string $version): ?array
    {
        $compare = self::comparison($this->software);

        foreach ($this->affected as $entry) {
            try {
                if (VersionRange::parse($entry['range'], $compare)->contains($version)) {
                    return $entry;
                }
            } catch (InvalidVersionRange) {
                // Validated on save; one bad range must not stop the check.
                report(new InvalidVersionRange("Advisory {$this->id} has an unreadable range: {$entry['range']}"));
            }
        }

        return null;
    }

    /**
     * Packages compare exactly, pre-releases included. Server software
     * compares by its upstream version, normalised as for minimums (§11.6).
     *
     * @return Closure(string, string): ?int
     */
    public static function comparison(?Software $software): Closure
    {
        if ($software === null) {
            return PreciseVersion::compare(...);
        }

        return function (string $a, string $b) use ($software): ?int {
            $a = VersionComparator::normalise($software, $a);
            $b = VersionComparator::normalise($software, $b);

            return $a === null || $b === null ? null : PreciseVersion::compare($a, $b);
        };
    }
}

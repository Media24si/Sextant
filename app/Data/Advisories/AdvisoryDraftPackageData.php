<?php

namespace App\Data\Advisories;

use App\Enums\Ecosystem;
use Spatie\LaravelData\Data;

/** One package of an imported advisory; each is saved as its own advisory. */
class AdvisoryDraftPackageData extends Data
{
    public function __construct(
        public Ecosystem $ecosystem,
        public string $name,
        /** Locked in at least one repository. */
        public bool $used,
        /** @var list<AffectedRangeData> */
        public array $affected,
    ) {}
}

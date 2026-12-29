<?php

namespace App\Data\Advisories;

use Spatie\LaravelData\Data;

/** One affected range of an advisory and the version that fixes it. */
class AffectedRangeData extends Data
{
    public function __construct(
        /** e.g. ">= 4.0.0-beta.1, <= 4.3.3" */
        public string $range,
        public ?string $fixed,
    ) {}
}

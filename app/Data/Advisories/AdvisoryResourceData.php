<?php

namespace App\Data\Advisories;

use Spatie\LaravelData\Data;

/** A server or repository an advisory affects, with the version it has. */
class AdvisoryResourceData extends Data
{
    public function __construct(
        /** server or repository */
        public string $type,
        public int $id,
        public string $name,
        public string $version,
    ) {}
}

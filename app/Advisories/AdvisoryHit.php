<?php

namespace App\Advisories;

use App\Models\Advisory;

/** An advisory that affects a version, and what fixes it on that version's line. */
final readonly class AdvisoryHit
{
    public function __construct(
        public Advisory $advisory,
        public ?string $fixed,
    ) {}
}

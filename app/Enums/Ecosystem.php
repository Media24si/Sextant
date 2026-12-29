<?php

namespace App\Enums;

/** Where a package comes from (SPEC §11.9). */
enum Ecosystem: string
{
    case Composer = 'composer';
    case Npm = 'npm';

    public function label(): string
    {
        return match ($this) {
            self::Composer => 'Composer',
            self::Npm => 'npm',
        };
    }

    /** A package name; Composer's are stored lowercase. */
    public function namePattern(): string
    {
        return match ($this) {
            self::Composer => '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/',
            self::Npm => '/^(@[a-z0-9-~][a-z0-9-._~]*\/)?[a-z0-9-~][a-z0-9-._~]*$/i',
        };
    }

    public function nameHint(): string
    {
        return match ($this) {
            self::Composer => 'Enter the package as vendor/name, e.g. laravel/framework.',
            self::Npm => 'Enter the npm package name, e.g. axios or @inertiajs/vue3.',
        };
    }
}

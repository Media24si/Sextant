<?php

namespace App\Enums;

/** How bad an advisory is, in GitHub's words (SPEC §3.24). Declared worst first. */
enum AdvisorySeverity: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** A critical advisory is an Error, the others a Warning (§11.10). */
    public function status(): Status
    {
        return $this === self::Critical ? Status::Error : Status::Warning;
    }

    /** 0 for the worst, for sorting. */
    public function order(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    /** GitHub's API says `medium` where its pages say "Moderate"; null when it says neither. */
    public static function fromGithub(?string $severity): ?self
    {
        $severity = strtolower((string) $severity);

        return self::tryFrom($severity === 'moderate' ? 'medium' : $severity);
    }
}

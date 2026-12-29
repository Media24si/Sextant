<?php

namespace App\Net\Results;

/** A security advisory as GitHub's API gives it, from either of its endpoints. */
final readonly class GithubAdvisory
{
    /**
     * @param  list<array{ecosystem: string, name: string, range: string, fixed: string|null}>  $vulnerabilities
     */
    public function __construct(
        public string $ghsaId,
        public ?string $cveId,
        public string $url,
        public string $title,
        /** low, medium, high, critical or unknown */
        public ?string $severity,
        public bool $withdrawn,
        public array $vulnerabilities,
    ) {}

    /**
     * @param  array<mixed>  $json
     */
    public static function fromJson(array $json): self
    {
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $vulnerabilities = [];

        foreach ((array) ($json['vulnerabilities'] ?? []) as $item) {
            $name = $text($item['package']['name'] ?? null);

            if ($name !== null) {
                $vulnerabilities[] = [
                    'ecosystem' => strtolower((string) $text($item['package']['ecosystem'] ?? null)),
                    'name' => $name,
                    'range' => (string) $text($item['vulnerable_version_range'] ?? null),
                    'fixed' => self::version($text($item['first_patched_version'] ?? $item['patched_versions'] ?? null)),
                ];
            }
        }

        return new self(
            ghsaId: (string) $text($json['ghsa_id'] ?? null),
            cveId: $text($json['cve_id'] ?? null),
            url: (string) $text($json['html_url'] ?? null),
            title: (string) $text($json['summary'] ?? null),
            severity: $text($json['severity'] ?? null),
            withdrawn: ($json['withdrawn_at'] ?? null) !== null,
            vulnerabilities: $vulnerabilities,
        );
    }

    /** Maintainers write "4.4.14", ">=3.8.3" or "v2.1"; anything else is left for the admin. */
    private static function version(?string $text): ?string
    {
        return $text !== null && preg_match('/^(?:>=|=)?\s*v?(\d[0-9A-Za-z.+-]*)$/', $text, $match) === 1 ? $match[1] : null;
    }
}

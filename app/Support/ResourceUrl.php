<?php

namespace App\Support;

/**
 * The page of a resource by its morph type and id, for links in the change
 * feed and search. Null when the resource has no page of its own.
 */
class ResourceUrl
{
    public static function for(string $type, int $id): ?string
    {
        return match ($type) {
            'server' => route('servers.show', $id, false),
            'domain' => route('domains.show', $id, false),
            'site' => route('sites.show', $id, false),
            'application' => route('applications.show', $id, false),
            'repository' => route('repositories.show', $id, false),
            'external_service' => route('external-services.show', $id, false),
            'minimum_version' => route('minimum-versions.index', [], false),
            'github_token' => route('github-access.index', [], false),
            'package_minimum' => route('minimum-versions.index', [], false),
            'advisory' => route('minimum-versions.index', [], false).'#advisories',
            default => null,
        };
    }
}

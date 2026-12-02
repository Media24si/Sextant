<?php

namespace App\Observers;

use App\Enums\IncidentResolution;
use App\Models\Server;
use App\Monitoring\DefaultMonitors;
use App\Monitoring\IncidentManager;
use App\Monitoring\MonitorEffects;

class ServerObserver extends InventoryObserver
{
    protected function excluded(): array
    {
        return [
            'os_reported', 'collector_version', 'versions_token', 'versions_token_last4',
            'memory_bytes', 'memory_available_bytes', 'booted_at', 'reboot_required', 'reboot_required_since', 'reboot_required_packages', 'machine_read_at',
        ];
    }

    public function created(Server $server): void
    {
        $this->record('server.created', $server, "Server {$server->name} added");
    }

    public function updated(Server $server): void
    {
        if ($server->wasChanged('versions_token')) {
            $this->record('server.versions_token_rotated', $server, "{$server->name}: versions token rotated");
        }

        // The versions and disk monitors join once the endpoint and a token are set (§4.4).
        if ($server->wasChanged(['versions_url', 'versions_token'])) {
            app(DefaultMonitors::class)->attach($server, onlyChecker: 'server.versions');
            app(DefaultMonitors::class)->attach($server, onlyChecker: 'server.disk');
        }

        $changes = $this->changes($server);

        if ($changes !== []) {
            $this->record('server.updated', $server, "Server {$server->name} changed: ".implode(', ', array_keys($changes)), $changes);
        }
    }

    public function deleted(Server $server): void
    {
        $this->record('server.deleted', $server, "Server {$server->name} deleted");
        app(IncidentManager::class)->resolveFor($server->monitors()->get(), IncidentResolution::ResourceDeleted);
    }

    public function restored(Server $server): void
    {
        $this->record('server.restored', $server, "Server {$server->name} restored");
        MonitorEffects::runSoon($server);
    }
}

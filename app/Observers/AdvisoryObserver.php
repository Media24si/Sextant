<?php

namespace App\Observers;

use App\Advisories\Advisories;
use App\Models\Advisory;
use App\Models\Monitor;
use App\Monitoring\MonitorClaimer;

/**
 * `advisory.added` / `changed` / `removed` (SPEC §8.4); every change claims
 * an immediate run of the monitors that compare with it (§6.4): repositories
 * for a package, servers for software.
 */
class AdvisoryObserver extends InventoryObserver
{
    public function created(Advisory $advisory): void
    {
        $this->record('advisory.added', $advisory, "Advisory {$this->label($advisory)} added: {$advisory->rangesList()}", ['affected' => ['old' => null, 'new' => $advisory->affected]]);
        $this->runChecks($advisory);
    }

    public function updated(Advisory $advisory): void
    {
        $changes = $this->changes($advisory, ['identifier', 'title', 'url', 'severity', 'affected', 'note']);

        if ($changes === []) {
            return;
        }

        $summary = isset($changes['affected'])
            ? "Advisory {$this->label($advisory)} changed to {$advisory->rangesList()}"
            : "Advisory {$this->label($advisory)} changed: ".implode(', ', array_keys($changes));

        $this->record('advisory.changed', $advisory, $summary, $changes);
        $this->runChecks($advisory);
    }

    public function deleted(Advisory $advisory): void
    {
        $this->record('advisory.removed', $advisory, "Advisory {$this->label($advisory)} removed", ['affected' => ['old' => $advisory->affected, 'new' => null]]);
        $this->runChecks($advisory);
    }

    private function label(Advisory $advisory): string
    {
        return "{$advisory->shortLabel()} for {$advisory->targetLabel()}";
    }

    private function runChecks(Advisory $advisory): void
    {
        app(Advisories::class)->flush();
        $claimer = app(MonitorClaimer::class);

        Monitor::query()
            ->where('checker', $advisory->software === null ? 'repository.packages' : 'server.versions')
            ->where('enabled', true)
            ->whereHasMorph('monitorable', '*')
            ->get()
            ->each(fn (Monitor $monitor): bool => $claimer->claimNow($monitor));
    }
}

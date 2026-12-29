<?php

namespace Database\Factories;

use App\Enums\AdvisorySeverity;
use App\Enums\Ecosystem;
use App\Enums\Software;
use App\Models\Advisory;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Advisory>
 */
class AdvisoryFactory extends Factory
{
    /**
     * Livewire's CVE-2026-81887, with a range per major.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ecosystem' => Ecosystem::Composer,
            'name' => 'livewire/livewire',
            'identifier' => 'CVE-2026-81887',
            'title' => 'Livewire DOM-based cross-site scripting during client-side state handling',
            'url' => 'https://github.com/livewire/livewire/security/advisories/GHSA-g3hc-697w-wm82',
            'severity' => AdvisorySeverity::Medium,
            'affected' => [
                ['range' => '>= 3.0.0-beta.1, <= 3.8.2', 'fixed' => '3.8.3'],
                ['range' => '>= 4.0.0-beta.1, <= 4.3.3', 'fixed' => '4.3.4'],
            ],
            'set_by' => User::factory()->admin(),
        ];
    }

    /** Livewire's remote code execution, GHSA-cj62-77f8-5j8p. */
    public function critical(): static
    {
        return $this->state([
            'identifier' => 'GHSA-cj62-77f8-5j8p',
            'title' => 'Livewire remote code execution via paginated components',
            'url' => 'https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p',
            'severity' => AdvisorySeverity::Critical,
            'affected' => [['range' => '>= 4.3.2, < 4.4.14', 'fixed' => '4.4.14']],
        ]);
    }

    public function forPackage(string $name, string $range, ?string $fixed = null, Ecosystem $ecosystem = Ecosystem::Composer): static
    {
        return $this->state(['ecosystem' => $ecosystem, 'name' => $name, 'affected' => [['range' => $range, 'fixed' => $fixed]]]);
    }

    public function forSoftware(Software $software, string $range, ?string $fixed = null): static
    {
        return $this->state(['software' => $software, 'ecosystem' => null, 'name' => null, 'affected' => [['range' => $range, 'fixed' => $fixed]]]);
    }
}

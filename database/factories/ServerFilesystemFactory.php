<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\ServerFilesystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServerFilesystem>
 */
class ServerFilesystemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'mount' => '/',
            'device' => '/dev/sda1',
            'type' => 'ext4',
            'size_bytes' => 100 * 1024 ** 3,
            'used_bytes' => 40 * 1024 ** 3,
            'available_bytes' => 60 * 1024 ** 3,
            'inodes_total' => 6_000_000,
            'inodes_used' => 600_000,
            'read_at' => now(),
        ];
    }

    /**
     * Space used as a percentage of what non-root users can use.
     */
    public function usedPercent(float $percent): static
    {
        return $this->state(fn (array $attributes): array => [
            'used_bytes' => (int) round($attributes['size_bytes'] * $percent / 100),
            'available_bytes' => $attributes['size_bytes'] - (int) round($attributes['size_bytes'] * $percent / 100),
        ]);
    }
}

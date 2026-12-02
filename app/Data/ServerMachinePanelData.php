<?php

namespace App\Data;

use Spatie\LaravelData\Data;

/**
 * The Machine panel of a server page (SPEC §13.6, §11.3): memory, boot time,
 * reboot required and filesystems from the collector's last reading, with
 * the `server.disk` thresholds that colour the bars.
 */
class ServerMachinePanelData extends Data
{
    public function __construct(
        /** When the collector read these facts; null before collector 6 */
        public ?string $read_at,
        public ?int $memory_bytes,
        public ?int $memory_available_bytes,
        public ?string $booted_at,
        /** null on systems without Debian's reboot-required flag */
        public ?bool $reboot_required,
        public ?string $reboot_required_since,
        /** @var list<string> */
        public array $reboot_required_packages,
        /** @var list<ServerFilesystemData> */
        public array $filesystems,
        public int $warning_percent,
        public int $error_percent,
        /** The server has read versions but its collector can't report machine facts yet */
        public bool $collector_too_old,
    ) {}
}

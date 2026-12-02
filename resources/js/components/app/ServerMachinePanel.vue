<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import RelativeTime from '@/components/app/RelativeTime.vue';
import VersionsInstallCommand from '@/components/app/VersionsInstallCommand.vue';
import { formatBytes } from '@/lib/bytes';
import { formatDateTime } from '@/lib/datetime';

/*
 * Machine facts on a server page (SPEC §13.6, §11.3): memory, when it
 * booted, Debian's reboot-required flag and one usage bar per filesystem,
 * amber and red at the `server.disk` thresholds. All from the collector's
 * last reading; a collector before version 6 gets the update command.
 */
const props = defineProps<{
    serverId: number;
    panel: App.Data.ServerMachinePanelData;
}>();

const page = usePage();

function level(percent: number | null): 'ok' | 'warning' | 'error' {
    if (percent === null || percent < props.panel.warning_percent) {
        return 'ok';
    }

    return percent >= props.panel.error_percent ? 'error' : 'warning';
}

const barClass = {
    ok: 'bg-primary/70',
    warning: 'bg-status-warning',
    error: 'bg-status-error',
};

const textClass = {
    ok: 'text-muted-foreground',
    warning: 'font-semibold text-status-warning-fg',
    error: 'font-semibold text-status-error-fg',
};

function percent(value: number): string {
    return `${Math.round(value)}%`;
}
</script>

<template>
    <section
        class="overflow-hidden rounded-xl border bg-card"
        aria-labelledby="machine"
    >
        <div class="border-b px-5 py-4">
            <h2 id="machine" class="text-lg font-semibold">Machine</h2>
            <p v-if="panel.read_at" class="text-sm text-muted-foreground">
                Collector ran {{ formatDateTime(panel.read_at) }} (<RelativeTime
                    :datetime="panel.read_at"
                />)
            </p>
        </div>

        <div
            v-if="panel.collector_too_old"
            class="flex flex-col gap-2 bg-muted/20 px-5 py-4 text-sm"
        >
            <p class="text-muted-foreground">
                Update the collector to see memory, disks and uptime.
            </p>
            <VersionsInstallCommand
                v-if="page.props.can.manage"
                :server-id="serverId"
                label="Copy update command"
            />
        </div>

        <template v-else>
            <dl
                class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 px-5 py-4 text-sm"
            >
                <template v-if="panel.memory_bytes !== null">
                    <dt class="text-muted-foreground">Memory</dt>
                    <dd>
                        {{ formatBytes(panel.memory_bytes) }}
                        <span
                            v-if="panel.memory_available_bytes !== null"
                            class="text-muted-foreground"
                            >({{
                                formatBytes(panel.memory_available_bytes)
                            }}
                            available at last reading)</span
                        >
                    </dd>
                </template>
                <template v-if="panel.booted_at">
                    <dt class="text-muted-foreground">Up since</dt>
                    <dd>
                        {{ formatDateTime(panel.booted_at) }} (<RelativeTime
                            :datetime="panel.booted_at"
                        />)
                    </dd>
                </template>
                <template v-if="panel.reboot_required !== null">
                    <dt class="text-muted-foreground">Reboot</dt>
                    <dd v-if="panel.reboot_required">
                        <span class="font-semibold text-status-warning-fg"
                            >Required</span
                        ><template v-if="panel.reboot_required_since">
                            since
                            {{ formatDateTime(panel.reboot_required_since) }}
                        </template>
                        <span
                            v-if="panel.reboot_required_packages.length > 0"
                            class="block font-mono text-xs break-all text-muted-foreground"
                            >{{
                                panel.reboot_required_packages.join(', ')
                            }}</span
                        >
                    </dd>
                    <dd v-else class="text-muted-foreground">Not required</dd>
                </template>
            </dl>

            <ul
                v-if="panel.filesystems.length > 0"
                class="divide-y border-t text-sm"
            >
                <li
                    v-for="filesystem in panel.filesystems"
                    :key="filesystem.mount"
                    class="flex flex-col gap-1.5 px-5 py-3"
                >
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-x-3"
                    >
                        <span>
                            <span class="font-mono">{{
                                filesystem.mount
                            }}</span>
                            <span
                                v-if="filesystem.type"
                                class="ml-2 text-xs text-muted-foreground"
                                >{{ filesystem.type }}</span
                            >
                        </span>
                        <span
                            :class="textClass[level(filesystem.used_percent)]"
                        >
                            {{ formatBytes(filesystem.used_bytes) }} of
                            {{ formatBytes(filesystem.size_bytes) }} ·
                            {{ percent(filesystem.used_percent) }}
                        </span>
                    </div>
                    <div
                        class="h-2 overflow-hidden rounded-full bg-muted"
                        role="meter"
                        :aria-label="`${filesystem.mount} used`"
                        :aria-valuenow="filesystem.used_percent"
                        aria-valuemin="0"
                        aria-valuemax="100"
                    >
                        <div
                            class="h-full rounded-full"
                            :class="barClass[level(filesystem.used_percent)]"
                            :style="{
                                width: `${Math.min(100, filesystem.used_percent)}%`,
                            }"
                        />
                    </div>
                    <p
                        v-if="level(filesystem.inodes_used_percent) !== 'ok'"
                        class="text-xs"
                        :class="
                            textClass[level(filesystem.inodes_used_percent)]
                        "
                    >
                        Inodes
                        {{ percent(filesystem.inodes_used_percent ?? 0) }}
                        used
                    </p>
                </li>
            </ul>
        </template>
    </section>
</template>

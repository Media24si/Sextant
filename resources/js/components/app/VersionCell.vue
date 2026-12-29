<script setup lang="ts">
import { computed } from 'vue';
import { hasCritical } from '@/lib/advisories';

/*
 * A software version in the mono font (SPEC §13.4). Orange and bold when
 * below the minimum an admin set or affected by an advisory, red when that's
 * critical (§11.10); the distribution package version shows on
 * hover, so an admin can spot a backported fix (GOAL open question).
 */
const props = withDefaults(
    defineProps<{
        version: string | null;
        packageVersion?: string | null;
        belowMinimum?: boolean;
        advisories?: App.Data.Advisories.AdvisoryHitData[];
        placeholder?: string;
    }>(),
    {
        packageVersion: null,
        belowMinimum: false,
        advisories: () => [],
        placeholder: '—',
    },
);

const title = computed(() => {
    const parts = [];

    if (props.packageVersion) {
        parts.push(`Package ${props.packageVersion}`);
    }

    if (props.belowMinimum) {
        parts.push('Below the minimum version');
    }

    if (props.advisories.length > 0) {
        parts.push(
            `Affected by ${props.advisories.map((item) => item.label).join(', ')}`,
        );
    }

    return parts.length > 0 ? parts.join(' · ') : undefined;
});
</script>

<template>
    <span
        v-if="version"
        class="font-mono whitespace-nowrap"
        :class="
            hasCritical(advisories)
                ? 'font-semibold text-status-error-fg'
                : belowMinimum || advisories.length > 0
                  ? 'font-semibold text-orange-700 dark:text-orange-400'
                  : 'text-foreground'
        "
        :title="title"
    >
        {{ version }}
        <span v-if="belowMinimum" class="sr-only">(below minimum)</span>
        <span v-if="advisories.length > 0" class="sr-only"
            >(affected by an advisory)</span
        >
    </span>
    <span v-else class="font-mono text-muted-foreground">{{
        placeholder
    }}</span>
</template>

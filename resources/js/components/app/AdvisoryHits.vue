<script setup lang="ts">
import AdvisorySeverityBadge from '@/components/app/AdvisorySeverityBadge.vue';

/*
 * The advisories that affect a version, worst first, each with its link and
 * the version that fixes it (SPEC §11.10).
 */
defineProps<{
    advisories: App.Data.Advisories.AdvisoryHitData[];
}>();
</script>

<template>
    <ul v-if="advisories.length > 0" class="flex flex-col gap-1 font-sans">
        <li
            v-for="advisory in advisories"
            :key="advisory.id"
            class="flex flex-wrap items-center gap-x-2 gap-y-0.5"
            :title="advisory.title"
        >
            <AdvisorySeverityBadge :severity="advisory.severity" />
            <a
                v-if="advisory.url"
                :href="advisory.url"
                target="_blank"
                rel="noopener"
                class="text-primary underline"
                >{{ advisory.label }}</a
            >
            <span v-else class="text-foreground">{{ advisory.label }}</span>
            <span class="text-muted-foreground"
                ><template v-if="advisory.fixed"
                    >fixed in
                    <span class="font-mono text-foreground">{{
                        advisory.fixed
                    }}</span></template
                ><template v-else>no fix yet</template></span
            >
        </li>
    </ul>
</template>

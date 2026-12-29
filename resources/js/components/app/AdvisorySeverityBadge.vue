<script setup lang="ts">
import { advisoryToneClasses } from '@/lib/advisories';

/* How bad an advisory is, in GitHub's words (SPEC §3.24). */
defineProps<{
    severity: App.Enums.AdvisorySeverity;
}>();
</script>

<template>
    <span
        class="inline-flex items-center rounded-full px-2 py-0.5 font-sans text-[11px] font-bold uppercase"
        :class="advisoryToneClasses[severity]"
    >
        {{ severity }}
    </span>
</template>

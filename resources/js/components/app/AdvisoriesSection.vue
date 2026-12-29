<script setup lang="ts">
import { Link, router, useForm, useHttp, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AdvisoryController from '@/actions/App/Http/Controllers/AdvisoryController';
import RepositoryController from '@/actions/App/Http/Controllers/RepositoryController';
import ServerController from '@/actions/App/Http/Controllers/ServerController';
import AdvisorySeverityBadge from '@/components/app/AdvisorySeverityBadge.vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import EmptyState from '@/components/app/EmptyState.vue';
import FormField from '@/components/app/FormField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatDate } from '@/lib/datetime';

/*
 * Advisories on the Minimum versions page (SPEC §11.10, §13.6): any number
 * per package or software, each with the exact ranges it affects and the
 * version that fixes each. "Fill in from GitHub" reads a GitHub advisory
 * into the form; nothing is saved until the admin does.
 */
type Row = App.Data.Advisories.AdvisoryRowData;
type Draft = App.Data.Advisories.AdvisoryDraftData;

const props = defineProps<{
    advisories: Row[];
    targets: { value: string; label: string; package: boolean }[];
    severities: { value: App.Enums.AdvisorySeverity; label: string }[];
    packageNames: string[];
}>();

const page = usePage();

const open = ref(false);
const editing = ref<Row | null>(null);
const deleting = ref<Row | null>(null);

const emptyRange = () => ({ range: '', fixed: '' });

const blank = () => ({
    target: 'composer',
    name: '',
    identifier: '',
    title: '',
    url: '',
    severity: '' as App.Enums.AdvisorySeverity | '',
    affected: [emptyRange()],
    note: '',
});

const form = useForm(blank());

const isPackage = computed(
    () =>
        props.targets.find((target) => target.value === form.target)?.package ??
        false,
);

// Not inline: vue-tsc 3.3 loses the template's types after a `//` in a static attribute.
const linkPlaceholder =
    'https://github.com/livewire/livewire/security/advisories/GHSA-…';

const importer = useHttp<{ link: string }, Draft>({ link: '' });
const draft = ref<Draft | null>(null);
const draftPackage = ref(0);

function show(values: ReturnType<typeof blank>, row: Row | null): void {
    editing.value = row;
    draft.value = null;
    importer.reset();
    importer.clearErrors();
    form.defaults(values);
    form.reset();
    form.clearErrors();
    open.value = true;
}

function edit(row: Row): void {
    show(
        {
            target: row.target,
            name: row.name ?? '',
            identifier: row.identifier ?? '',
            title: row.title,
            url: row.url ?? '',
            severity: row.severity,
            affected: row.affected.map((entry) => ({
                range: entry.range,
                fixed: entry.fixed ?? '',
            })),
            note: row.note ?? '',
        },
        row,
    );
}

async function fillIn(): Promise<void> {
    draft.value = null;

    try {
        draft.value = await importer.post(AdvisoryController.import().url);
    } catch {
        return;
    }

    form.identifier = draft.value.identifier;
    form.title = draft.value.title;
    form.url = draft.value.url;
    form.severity = draft.value.severity ?? '';
    form.clearErrors();
    choosePackage(0);
}

/** An advisory can cover several packages; each is saved as its own. */
function choosePackage(index: number): void {
    const chosen = draft.value?.packages[index];

    if (!chosen) {
        return;
    }

    draftPackage.value = index;
    form.target = chosen.ecosystem;
    form.name = chosen.name;
    form.affected = chosen.affected.map((entry) => ({
        range: entry.range,
        fixed: entry.fixed ?? '',
    }));
}

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (editing.value) {
        form.put(AdvisoryController.update(editing.value.id).url, options);
    } else {
        form.post(AdvisoryController.store().url, options);
    }
}

function destroy(): void {
    if (deleting.value) {
        router.delete(AdvisoryController.destroy(deleting.value.id).url, {
            preserveScroll: true,
            onFinish: () => (deleting.value = null),
        });
    }
}

// Errors for one range come back as `affected.0.range`, `affected.1.fixed`, ….
const rangeError = (index: number) => {
    const errors = form.errors as Record<string, string>;

    return (
        errors[`affected.${index}.range`] ?? errors[`affected.${index}.fixed`]
    );
};

const fieldClasses =
    'border-input w-full rounded-md border bg-card px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';
</script>

<template>
    <div
        id="advisories"
        class="flex flex-wrap items-end justify-between gap-4 pt-2"
    >
        <div>
            <h2 class="text-xl font-bold tracking-tight">Advisories</h2>
            <p class="mt-1 text-muted-foreground">
                CVEs and security advisories with the exact versions they
                affect, as many per package or software as there are. A critical
                one turns what it affects red, the others orange.
            </p>
        </div>
        <Button v-if="page.props.can.manage" @click="show(blank(), null)"
            >+ Add an advisory</Button
        >
    </div>

    <section class="overflow-x-auto rounded-xl border bg-card">
        <EmptyState
            v-if="advisories.length === 0"
            title="No advisories"
            description="Paste a GitHub advisory link to add one, or enter the affected versions, e.g. >= 4.3.2, < 4.4.14."
        />
        <table v-else class="w-full text-sm">
            <thead class="text-left text-muted-foreground">
                <tr class="border-b">
                    <th class="px-5 py-3 font-medium">Advisory</th>
                    <th class="px-5 py-3 font-medium">Affected versions</th>
                    <th class="px-5 py-3 font-medium whitespace-nowrap">
                        Fixed in
                    </th>
                    <th class="px-5 py-3 font-medium">Affects</th>
                    <th class="px-5 py-3 font-medium">Set by</th>
                    <th v-if="page.props.can.manage" class="px-5 py-3">
                        <span class="sr-only">Actions</span>
                    </th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <tr v-for="row in advisories" :key="row.id" class="align-top">
                    <td class="max-w-sm px-5 py-3">
                        <span class="flex flex-wrap items-center gap-2">
                            <span
                                class="font-medium"
                                :class="{ 'font-mono': row.name }"
                                >{{ row.name ?? row.target_label }}</span
                            >
                            <AdvisorySeverityBadge :severity="row.severity" />
                        </span>
                        <a
                            v-if="row.url"
                            :href="row.url"
                            target="_blank"
                            rel="noopener"
                            class="text-primary underline"
                            >{{ row.identifier ?? 'Advisory' }}</a
                        >
                        <span v-else-if="row.identifier">{{
                            row.identifier
                        }}</span>
                        <p>{{ row.title }}</p>
                        <p v-if="row.note" class="text-muted-foreground">
                            {{ row.note }}
                        </p>
                    </td>
                    <td class="px-5 py-3 font-mono whitespace-nowrap">
                        <span
                            v-for="entry in row.affected"
                            :key="entry.range"
                            class="block"
                            >{{ entry.range }}</span
                        >
                    </td>
                    <td class="px-5 py-3 font-mono whitespace-nowrap">
                        <span
                            v-for="entry in row.affected"
                            :key="entry.range"
                            class="block"
                            >{{ entry.fixed ?? '—' }}</span
                        >
                    </td>
                    <td class="px-5 py-3">
                        <span
                            v-if="row.resources.length === 0"
                            class="text-status-ok-fg"
                            >None</span
                        >
                        <span
                            v-else
                            class="flex flex-col gap-0.5"
                            :class="
                                row.severity === 'critical'
                                    ? 'text-status-error-fg'
                                    : 'text-status-warning-fg'
                            "
                        >
                            <Link
                                v-for="resource in row.resources"
                                :key="`${resource.id}@${resource.version}`"
                                :href="
                                    resource.type === 'server'
                                        ? ServerController.show(resource.id)
                                        : RepositoryController.show(resource.id)
                                "
                                class="hover:underline"
                            >
                                {{ resource.name }}
                                <span class="font-mono">{{
                                    resource.version
                                }}</span>
                            </Link>
                        </span>
                    </td>
                    <td class="px-5 py-3 text-muted-foreground">
                        {{ row.set_by }} ·
                        {{ formatDate(row.updated_at.slice(0, 10)) }}
                    </td>
                    <td
                        v-if="page.props.can.manage"
                        class="px-5 py-3 text-right whitespace-nowrap"
                    >
                        <Button size="sm" variant="outline" @click="edit(row)"
                            >Edit</Button
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            class="text-destructive"
                            @click="deleting = row"
                            >Remove</Button
                        >
                    </td>
                </tr>
            </tbody>
        </table>
    </section>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{
                    editing
                        ? `Edit advisory for ${editing.target_label}`
                        : 'Add an advisory'
                }}</DialogTitle>
                <DialogDescription
                    >Saving checks everything it can affect right
                    away.</DialogDescription
                >
            </DialogHeader>

            <form
                v-if="!editing"
                class="grid gap-2 rounded-lg border bg-muted/40 p-4"
                novalidate
                @submit.prevent="fillIn"
            >
                <label for="advisory-link" class="text-sm font-medium"
                    >Fill in from GitHub</label
                >
                <div class="flex gap-2">
                    <Input
                        id="advisory-link"
                        v-model="importer.link"
                        type="url"
                        :placeholder="linkPlaceholder"
                        :aria-invalid="!!importer.errors.link"
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="
                            importer.processing || importer.link.trim() === ''
                        "
                        >{{
                            importer.processing ? 'Reading…' : 'Fill in'
                        }}</Button
                    >
                </div>
                <InputError :message="importer.errors.link" />
                <div
                    v-if="draft && draft.packages.length > 1"
                    class="grid gap-1 text-sm"
                >
                    <label for="advisory-package"
                        >It covers {{ draft.packages.length }} packages. Each is
                        added on its own:</label
                    >
                    <select
                        id="advisory-package"
                        :value="draftPackage"
                        :class="fieldClasses"
                        @change="
                            choosePackage(
                                Number(
                                    ($event.target as HTMLSelectElement).value,
                                ),
                            )
                        "
                    >
                        <option
                            v-for="(item, index) in draft.packages"
                            :key="`${item.ecosystem}:${item.name}`"
                            :value="index"
                        >
                            {{ item.name }} ({{ item.ecosystem
                            }}{{ item.used ? ', in use' : '' }})
                        </option>
                    </select>
                </div>
            </form>

            <form
                id="advisory-form"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <FormField
                        label="Applies to"
                        for="advisory-target"
                        :error="form.errors.target"
                    >
                        <select
                            id="advisory-target"
                            v-model="form.target"
                            :class="fieldClasses"
                            :disabled="editing !== null"
                        >
                            <option
                                v-for="target in targets"
                                :key="target.value"
                                :value="target.value"
                            >
                                {{ target.label }}
                            </option>
                        </select>
                    </FormField>
                    <FormField
                        v-if="isPackage"
                        label="Package"
                        for="advisory-name"
                        :error="form.errors.name"
                        required
                    >
                        <Input
                            id="advisory-name"
                            v-model="form.name"
                            class="font-mono"
                            list="advisory-package-names"
                            :placeholder="
                                form.target === 'composer'
                                    ? 'livewire/livewire'
                                    : 'axios'
                            "
                            :readonly="editing !== null"
                        />
                        <datalist id="advisory-package-names">
                            <option
                                v-for="name in packageNames"
                                :key="name"
                                :value="name"
                            />
                        </datalist>
                    </FormField>
                </div>

                <fieldset class="grid gap-2">
                    <legend class="mb-2 text-sm leading-none font-medium">
                        Affected versions
                        <span class="text-destructive" aria-hidden="true"
                            >*</span
                        >
                    </legend>
                    <div
                        v-for="(entry, index) in form.affected"
                        :key="index"
                        class="grid gap-1"
                    >
                        <div class="flex items-center gap-2">
                            <Input
                                v-model="entry.range"
                                class="font-mono"
                                placeholder=">= 4.3.2, < 4.4.14"
                                :aria-label="`Affected versions ${index + 1}`"
                                :aria-invalid="!!rangeError(index)"
                            />
                            <Input
                                v-model="entry.fixed"
                                class="w-40 shrink-0 font-mono"
                                placeholder="Fixed in"
                                :aria-label="`Fixed in ${index + 1}`"
                            />
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                :disabled="form.affected.length === 1"
                                :aria-label="`Remove range ${index + 1}`"
                                @click="form.affected.splice(index, 1)"
                                >✕</Button
                            >
                        </div>
                        <InputError :message="rangeError(index)" />
                    </div>
                    <InputError :message="form.errors.affected" />
                    <p class="text-sm text-muted-foreground">
                        One row per range, with &gt;=, &gt;, &lt;=, &lt; or =.
                        Leave "Fixed in" empty while there is no fix.
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        class="justify-self-start"
                        :disabled="form.affected.length >= 20"
                        @click="form.affected.push(emptyRange())"
                        >+ Add a range</Button
                    >
                </fieldset>

                <FormField
                    label="Title"
                    for="advisory-title"
                    :error="form.errors.title"
                    required
                >
                    <Input
                        id="advisory-title"
                        v-model="form.title"
                        maxlength="255"
                    />
                </FormField>
                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <FormField
                        label="CVE or GHSA number"
                        for="advisory-identifier"
                        :error="form.errors.identifier"
                    >
                        <Input
                            id="advisory-identifier"
                            v-model="form.identifier"
                            maxlength="50"
                            placeholder="CVE-2026-81887"
                        />
                    </FormField>
                    <FormField
                        label="Severity"
                        for="advisory-severity"
                        :error="form.errors.severity"
                        required
                    >
                        <select
                            id="advisory-severity"
                            v-model="form.severity"
                            :class="fieldClasses"
                        >
                            <option value="" disabled>Choose…</option>
                            <option
                                v-for="severity in severities"
                                :key="severity.value"
                                :value="severity.value"
                            >
                                {{ severity.label }}
                            </option>
                        </select>
                    </FormField>
                </div>
                <FormField
                    label="Link"
                    for="advisory-url"
                    :error="form.errors.url"
                >
                    <Input id="advisory-url" v-model="form.url" type="url" />
                </FormField>
                <FormField
                    label="Note"
                    for="advisory-note"
                    :error="form.errors.note"
                >
                    <Input
                        id="advisory-note"
                        v-model="form.note"
                        maxlength="255"
                    />
                </FormField>
            </form>
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="open = false">Cancel</Button>
                <Button
                    type="submit"
                    form="advisory-form"
                    :disabled="form.processing"
                    >Save advisory</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <ConfirmDialog
        :open="deleting !== null"
        :title="`Remove ${deleting?.identifier ?? 'the advisory'} for ${deleting?.target_label}?`"
        confirm-label="Remove"
        @update:open="(value) => !value && (deleting = null)"
        @confirm="destroy"
    >
        What it affects stops warning about it.
    </ConfirmDialog>
</template>

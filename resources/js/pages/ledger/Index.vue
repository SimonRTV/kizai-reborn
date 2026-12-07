<script setup lang="ts">
import { Form, Link } from '@inertiajs/vue3';
import { Download, FileClock, RotateCcw } from '@lucide/vue';
import { computed } from 'vue';
import { EmptyState, PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import LedgerTimelineEntry from '@/components/ledger/LedgerTimelineEntry.vue';
import SimplePagination from '@/components/material/SimplePagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    correct as correctionStore,
    exportMethod,
    index,
} from '@/actions/App/Http/Controllers/LedgerController';
import type { LedgerEntry } from '@/types';

type LedgerFilters = Partial<
    Record<'search' | 'event_type' | 'from' | 'to', string>
>;

const props = defineProps<{
    entries: {
        data: LedgerEntry[];
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: LedgerFilters;
    eventTypes: Array<{ value: string; label: string }>;
    canCorrect: boolean;
    canExport: boolean;
    timezone: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Registre du matériel', href: index() }],
    },
});

const exportUrl = computed(() => exportMethod({ query: props.filters }).url);
const hasFilters = computed(() =>
    Object.values(props.filters).some((value) => value),
);
</script>

<template>
    <div
        class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
    >
        <PageHeader
            title="Registre immuable"
            description="La numérotation à l’échelle de la station permet de reconstituer chaque changement opérationnel."
        >
            <template v-if="canExport" #actions>
                <Button as-child variant="outline">
                    <a :href="exportUrl">
                        <Download class="size-4" />Exporter en CSV
                    </a>
                </Button>
            </template>
        </PageHeader>

        <Form
            v-bind="index.form()"
            #default="{ errors }"
            class="admin-panel bg-card grid grid-cols-1 gap-3 rounded-xl border p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-[2fr_2fr_1fr_1fr_auto] lg:items-end"
        >
            <div class="grid gap-2">
                <Label for="ledger-search">Recherche</Label>
                <Input
                    id="ledger-search"
                    name="search"
                    :default-value="filters.search"
                    placeholder="Résumé ou auteur"
                />
                <InputError :message="errors.search" />
            </div>
            <div class="grid gap-2">
                <Label for="ledger-event-type">Type d’événement</Label>
                <NativeSelect
                    id="ledger-event-type"
                    name="event_type"
                    class="min-h-9"
                    :default-value="filters.event_type ?? ''"
                >
                    <option value="">Tous les types d’événements</option>
                    <option
                        v-for="eventType in eventTypes"
                        :key="eventType.value"
                        :value="eventType.value"
                    >
                        {{ eventType.label }}
                    </option>
                </NativeSelect>
                <InputError :message="errors.event_type" />
            </div>
            <div class="grid gap-2">
                <Label for="ledger-from">Du</Label>
                <Input
                    id="ledger-from"
                    name="from"
                    type="date"
                    :default-value="filters.from"
                />
                <InputError :message="errors.from" />
            </div>
            <div class="grid gap-2">
                <Label for="ledger-to">Au</Label>
                <Input
                    id="ledger-to"
                    name="to"
                    type="date"
                    :default-value="filters.to"
                />
                <InputError :message="errors.to" />
            </div>
            <div class="flex gap-2">
                <Button type="submit">Filtrer la chronologie</Button>
                <Button v-if="hasFilters" as-child variant="ghost">
                    <Link :href="index()">Réinitialiser</Link>
                </Button>
            </div>
        </Form>

        <section
            v-if="entries.data.length"
            class="border-border relative ml-3 grid gap-5 border-l pl-6 md:ml-6 md:pl-9"
            aria-label="Chronologie du registre"
        >
            <LedgerTimelineEntry
                v-for="entry in entries.data"
                :key="entry.id"
                :entry="entry"
                :timezone="timezone"
            >
                <Form
                    v-if="
                        canCorrect && entry.event_type !== 'ledger.correction'
                    "
                    v-bind="correctionStore.form(entry)"
                    #default="{ errors, processing }"
                    reset-on-success
                    :options="{ preserveScroll: true }"
                    class="mt-4 flex flex-col gap-2 border-t pt-4 sm:flex-row sm:items-start"
                >
                    <div class="flex-1">
                        <Label
                            :for="`ledger-correction-${entry.id}`"
                            class="sr-only"
                            >Motif de la correction</Label
                        >
                        <Input
                            :id="`ledger-correction-${entry.id}`"
                            name="reason"
                            required
                            maxlength="4000"
                            placeholder="Ajoutez un motif de correction ; les données d’origine ne sont jamais modifiées"
                        />
                        <InputError :message="errors.reason" />
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="processing"
                    >
                        <RotateCcw class="size-4" />Ajouter la correction
                    </Button>
                </Form>
            </LedgerTimelineEntry>
        </section>
        <EmptyState
            v-else
            :icon="FileClock"
            title="Aucune écriture"
            description="Aucune écriture de registre ne correspond à ces filtres."
        />

        <SimplePagination
            label="Pagination du registre"
            :current-page="entries.current_page"
            :last-page="entries.last_page"
            :prev-url="entries.prev_page_url"
            :next-url="entries.next_page_url"
            :summary="`${entries.from}–${entries.to} sur ${entries.total} écritures`"
        />
    </div>
</template>

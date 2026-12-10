<script
    setup
    lang="ts"
    generic="
        T extends {
            id: number;
            name: string;
            is_active: boolean;
            type?: string;
        }
    "
>
import { ListFilter, Plus, Search, SearchX } from '@lucide/vue';
import { computed, ref, shallowRef, useTemplateRef } from 'vue';
import { EmptyState } from '@/components/application';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import type { LocationTypeOption } from './types';

const props = defineProps<{
    entries: T[];
    title: string;
    createLabel: string;
    editLabel: string;
    emptyLabel: string;
    searchLabel: string;
    activeLabel: string;
    inactiveLabel: string;
    types?: LocationTypeOption[];
    searchText?: (entry: T) => string;
}>();

const query = ref('');
const status = ref('');
const type = ref('');
const open = ref(false);
const selected = shallowRef<T | null>(null);
const trigger = shallowRef<HTMLElement | null>(null);
const directory = useTemplateRef<HTMLElement>('directory');

function searchable(value: string): string {
    return value
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLocaleLowerCase('fr')
        .trim();
}

const results = computed(() => {
    const text = searchable(query.value);
    return props.entries.filter(
        (entry) =>
            (!type.value || entry.type === type.value) &&
            (!status.value ||
                entry.is_active === (status.value === 'active')) &&
            (!text ||
                searchable(props.searchText?.(entry) ?? entry.name).includes(
                    text,
                )),
    );
});

function edit(entry: T | null, event: MouseEvent): void {
    selected.value = entry;
    trigger.value = event.currentTarget as HTMLElement;
    open.value = true;
}

function restoreFocus(event: Event): void {
    event.preventDefault();
    (trigger.value?.isConnected ? trigger.value : directory.value)?.focus();
}

function clearFilters(): void {
    query.value = '';
    status.value = '';
    type.value = '';
}
</script>

<template>
    <section
        ref="directory"
        tabindex="-1"
        class="@container min-w-0 space-y-4 outline-none"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2.5">
                <h2 class="text-xl font-semibold tracking-tight">
                    {{ title }}
                </h2>
                <span
                    aria-live="polite"
                    aria-atomic="true"
                    class="bg-card text-muted-foreground rounded-full border px-2.5 py-0.5 text-xs font-semibold tabular-nums"
                >
                    {{ results.length }}<span class="sr-only"> résultats</span>
                </span>
            </div>
            <Button type="button" size="lg" @click="edit(null, $event)"
                ><Plus /> {{ createLabel }}</Button
            >
        </div>
        <div class="grid grid-cols-1 gap-2 @xs:grid-cols-2 @2xl:flex">
            <div class="relative col-span-full min-w-0 flex-1">
                <Search
                    aria-hidden="true"
                    class="text-muted-foreground pointer-events-none absolute top-1/2 left-3.5 z-10 size-4 -translate-y-1/2"
                />
                <Input
                    v-model="query"
                    type="search"
                    :aria-label="searchLabel"
                    :placeholder="searchLabel"
                    class="bg-card! pl-10"
                />
            </div>
            <div v-if="types" class="min-w-0 @2xl:min-w-36">
                <NativeSelect
                    v-model="type"
                    aria-label="Filtrer par type"
                    class="bg-card! pr-8"
                >
                    <option value="">Tous les types</option>
                    <option
                        v-for="option in types"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </NativeSelect>
            </div>
            <div
                class="relative min-w-0 @2xl:min-w-40"
                :class="{ 'col-span-full': !types }"
            >
                <ListFilter
                    aria-hidden="true"
                    class="text-muted-foreground pointer-events-none absolute top-1/2 left-3 hidden size-4 -translate-y-1/2 @lg:block"
                />
                <NativeSelect
                    v-model="status"
                    aria-label="Filtrer par statut"
                    class="bg-card! pr-7 @lg:pl-9"
                >
                    <option value="">Tous les statuts</option>
                    <option value="active">{{ activeLabel }}</option>
                    <option value="inactive">{{ inactiveLabel }}</option>
                </NativeSelect>
            </div>
        </div>
        <slot v-if="results.length" :entries="results" :edit="edit" />
        <EmptyState
            v-else
            class="bg-card rounded-xl border"
            :icon="SearchX"
            :title="entries.length ? 'Aucun résultat' : emptyLabel"
        >
            <template v-if="entries.length" #actions>
                <Button type="button" variant="outline" @click="clearFilters"
                    >Effacer les filtres</Button
                >
            </template>
        </EmptyState>
        <Dialog v-model:open="open">
            <DialogContent
                class="gap-6 rounded-2xl"
                :aria-describedby="undefined"
                @close-auto-focus="restoreFocus"
            >
                <DialogHeader
                    ><DialogTitle>{{
                        selected ? editLabel : createLabel
                    }}</DialogTitle></DialogHeader
                >
                <slot
                    name="editor"
                    :entry="selected"
                    :close="() => (open = false)"
                />
            </DialogContent>
        </Dialog>
    </section>
</template>

<script setup lang="ts">
import { Download, FileClock } from '@lucide/vue';
import { exportEquipment } from '@/actions/App/Http/Controllers/LedgerController';
import { EmptyState } from '@/components/application';
import LedgerTimelineEntry from '@/components/ledger/LedgerTimelineEntry.vue';
import SimplePagination from '@/components/material/SimplePagination.vue';
import { Button } from '@/components/ui/button';
import type { LedgerEntrySummaryPage } from '@/types';

/**
 * Ledger tab of an equipment item (`equipment/Show.vue`): paginated timeline of its entries and the CSV export.
 *
 * Paging reloads only the `ledger` prop and keeps the `#ledger` fragment so the tab stays open.
 */
defineProps<{
    equipmentItem: { id: string; asset_tag: string };
    entries: LedgerEntrySummaryPage;
    canExport: boolean;
    timezone: string;
}>();
</script>

<template>
    <section class="grid gap-4" aria-labelledby="equipment-ledger-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 id="equipment-ledger-title" class="font-semibold">
                    Registre du matériel
                </h2>
                <p class="text-muted-foreground mt-1 text-xs">
                    Écritures immuables concernant
                    {{ equipmentItem.asset_tag }}.
                </p>
            </div>
            <Button v-if="canExport" as-child variant="outline" size="sm">
                <a :href="exportEquipment(equipmentItem.id).url">
                    <Download class="size-4" />Exporter en CSV
                </a>
            </Button>
        </div>

        <div
            v-if="entries.data.length"
            class="border-border relative ml-3 grid gap-5 border-l pl-6 md:ml-6 md:pl-9"
        >
            <LedgerTimelineEntry
                v-for="entry in entries.data"
                :key="entry.id"
                :entry="entry"
                :timezone="timezone"
                :show-items="false"
            />
        </div>
        <EmptyState
            v-else
            :icon="FileClock"
            title="Aucune écriture"
            description="Aucune écriture de registre n’a encore été enregistrée pour ce matériel."
        />

        <SimplePagination
            label="Pagination du registre du matériel"
            :current-page="entries.current_page"
            :last-page="entries.last_page"
            :prev-url="entries.prev_page_url"
            :next-url="entries.next_page_url"
            :summary="`${entries.from}–${entries.to} sur ${entries.total} écritures`"
            :only="['ledger']"
            fragment="ledger"
            preserve-scroll
            preserve-state
        />
    </section>
</template>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import LedgerStateDetails from '@/components/material/LedgerStateDetails.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import type { LedgerEntrySummary } from '@/types';

/**
 * One ledger entry of a timeline (station ledger and equipment ledger tab).
 *
 * The default slot renders below the entry (the station ledger puts its correction form there).
 */
const props = withDefaults(
    defineProps<{
        entry: LedgerEntrySummary;
        timezone: string;
        showItems?: boolean;
    }>(),
    { showItems: true },
);

const dateFormatter = computed(
    () =>
        new Intl.DateTimeFormat('fr-CH', {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone: props.timezone,
        }),
);

const hasPayload = computed(
    () => Object.keys(props.entry.payload ?? {}).length > 0,
);
const hasDetails = computed(
    () =>
        hasPayload.value ||
        props.entry.items.some((item) => item.before_state || item.after_state),
);
</script>

<template>
    <article
        class="admin-panel bg-card relative rounded-xl border p-5 shadow-sm"
    >
        <span
            class="border-background bg-primary absolute top-6 -left-[2.08rem] flex size-4 rounded-full border-4 md:-left-[2.82rem]"
            aria-hidden="true"
        />
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-primary font-mono text-xs font-semibold"
                >#{{ entry.sequence }}</span
            >
            <StatusBadge :value="entry.event_type" />
            <span
                v-if="entry.corrects_entry_id"
                class="text-kizai-terracotta text-xs font-medium"
                >Correction</span
            >
        </div>
        <h2 class="mt-2 font-semibold break-words">{{ entry.summary }}</h2>
        <p class="text-muted-foreground mt-1 text-xs">
            <time :datetime="entry.occurred_at">{{
                dateFormatter.format(new Date(entry.occurred_at))
            }}</time>
            · {{ entry.actor_name
            }}<span v-if="entry.actor_email"> · {{ entry.actor_email }}</span>
        </p>

        <div
            v-if="showItems && entry.items.length"
            class="mt-4 flex flex-wrap gap-2"
        >
            <template v-for="item in entry.items" :key="item.id">
                <Link
                    v-if="item.equipment_item"
                    :href="equipmentShow(item.equipment_item)"
                    class="bg-muted/50 hover:border-primary rounded-full border px-2.5 py-1 text-xs"
                >
                    <span class="text-primary font-mono">{{
                        item.equipment_item.asset_tag
                    }}</span>
                    {{ item.equipment_item.name }}
                </Link>
                <span
                    v-else
                    class="bg-muted/50 text-muted-foreground rounded-full border px-2.5 py-1 text-xs"
                    >Élément supprimé</span
                >
            </template>
        </div>

        <details
            v-if="hasDetails"
            class="group border-border/70 bg-muted/30 open:bg-muted/20 mt-4 rounded-xl border"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 text-xs font-semibold select-none"
            >
                Voir les modifications enregistrées
                <ChevronDown
                    class="text-muted-foreground size-4 transition-transform group-open:rotate-180"
                    aria-hidden="true"
                />
            </summary>
            <div class="grid gap-4 border-t px-4 py-4">
                <LedgerStateDetails
                    v-if="hasPayload"
                    :payload="entry.payload"
                    :timezone="timezone"
                />
                <template v-for="item in entry.items" :key="`state-${item.id}`">
                    <div
                        v-if="item.before_state || item.after_state"
                        class="grid gap-3"
                    >
                        <div
                            v-if="entry.items.length > 1"
                            class="flex items-center gap-2 text-xs font-semibold"
                        >
                            <span class="text-primary font-mono">{{
                                item.equipment_item?.asset_tag ??
                                'Élément supprimé'
                            }}</span>
                            <span>{{ item.equipment_item?.name }}</span>
                        </div>
                        <LedgerStateDetails
                            :before-state="item.before_state"
                            :after-state="item.after_state"
                            :timezone="timezone"
                        />
                    </div>
                </template>
            </div>
        </details>

        <slot />
    </article>
</template>

<script setup lang="ts">
import { ArrowRight } from '@lucide/vue';
import { computed } from 'vue';
import LedgerValue from '@/components/material/LedgerValue.vue';

type LedgerState = Record<string, unknown> | null;

const props = withDefaults(
    defineProps<{
        beforeState?: LedgerState;
        afterState?: LedgerState;
        payload?: Record<string, unknown> | null;
        timezone?: string;
    }>(),
    {
        beforeState: null,
        afterState: null,
        payload: null,
        timezone: undefined,
    },
);

const fieldLabels: Record<string, string> = {
    asset_tag: 'Identifiant d’actif',
    serial_number: 'Numéro de série',
    equipment_category_id: 'Catégorie',
    current_location_id: 'Emplacement actuel',
    home_location_id: 'Emplacement habituel',
    condition: 'État',
    lifecycle_status: 'Cycle de vie',
    custody_status: 'Garde',
    manufacturer: 'Fabricant',
    model: 'Modèle',
    name: 'Nom',
    retired_at: 'Retiré le',
};

const stateRows = computed(() => {
    const keys = new Set([
        ...Object.keys(props.beforeState ?? {}),
        ...Object.keys(props.afterState ?? {}),
    ]);

    return [...keys].map((key) => {
        const hasBefore = Object.prototype.hasOwnProperty.call(
            props.beforeState ?? {},
            key,
        );
        const hasAfter = Object.prototype.hasOwnProperty.call(
            props.afterState ?? {},
            key,
        );
        const before = props.beforeState?.[key];
        const after = props.afterState?.[key];

        return {
            key,
            label:
                fieldLabels[key] ??
                key
                    .replaceAll('_', ' ')
                    .replace(/\b\w/g, (letter) => letter.toUpperCase()),
            hasBefore,
            hasAfter,
            before,
            after,
            changed: JSON.stringify(before) !== JSON.stringify(after),
        };
    });
});

const hasPayload = computed(() => Object.keys(props.payload ?? {}).length > 0);
</script>

<template>
    <div class="grid gap-4">
        <section v-if="stateRows.length" class="grid gap-2">
            <div class="flex items-center justify-between gap-3">
                <p
                    class="text-muted-foreground text-[11px] font-semibold tracking-[0.12em] uppercase"
                >
                    {{
                        beforeState
                            ? 'Comparaison des états'
                            : 'État enregistré'
                    }}
                </p>
                <span
                    v-if="beforeState"
                    class="text-muted-foreground text-[11px]"
                >
                    {{ stateRows.filter((row) => row.changed).length }}
                    modifié(s)
                </span>
            </div>

            <div class="bg-background/80 overflow-hidden rounded-xl border">
                <div
                    v-for="(row, index) in stateRows"
                    :key="row.key"
                    class="grid grid-cols-1 gap-3 px-3 py-3 sm:grid-cols-[minmax(7.5rem,0.4fr)_minmax(0,1fr)] sm:items-center sm:px-4"
                    :class="{
                        'border-t': index > 0,
                        'bg-kizai-soft-jade/8 dark:bg-kizai-soft-jade/5':
                            row.changed && row.hasBefore && row.hasAfter,
                    }"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-xs font-semibold">{{
                            row.label
                        }}</span>
                        <span
                            v-if="row.changed && row.hasBefore && row.hasAfter"
                            class="bg-kizai-jade size-1.5 rounded-full"
                            title="Valeur modifiée"
                        ></span>
                    </div>

                    <div
                        v-if="row.hasBefore && row.hasAfter"
                        class="grid min-w-0 grid-cols-1 items-center gap-2 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]"
                    >
                        <div
                            class="min-w-0 rounded-lg border px-3 py-2"
                            :class="
                                row.changed
                                    ? 'border-kizai-terracotta/25 bg-kizai-terracotta/5'
                                    : 'border-border/70 bg-muted/30'
                            "
                        >
                            <span
                                class="text-muted-foreground mb-1 block text-[10px] font-semibold tracking-wide uppercase"
                                >Avant</span
                            >
                            <LedgerValue
                                :value="row.before"
                                :field="row.key"
                                :timezone="timezone"
                            />
                        </div>
                        <ArrowRight
                            class="size-4 shrink-0 rotate-90 justify-self-center sm:rotate-0"
                            :class="
                                row.changed
                                    ? 'text-kizai-jade'
                                    : 'text-muted-foreground/50'
                            "
                        />
                        <div
                            class="min-w-0 rounded-lg border px-3 py-2"
                            :class="
                                row.changed
                                    ? 'border-kizai-jade/25 bg-kizai-soft-jade/10'
                                    : 'border-border/70 bg-muted/30'
                            "
                        >
                            <span
                                class="text-muted-foreground mb-1 block text-[10px] font-semibold tracking-wide uppercase"
                                >Après</span
                            >
                            <LedgerValue
                                :value="row.after"
                                :field="row.key"
                                :timezone="timezone"
                            />
                        </div>
                    </div>

                    <div
                        v-else
                        class="border-border/70 bg-muted/30 min-w-0 rounded-lg border px-3 py-2"
                    >
                        <LedgerValue
                            :value="row.hasAfter ? row.after : row.before"
                            :field="row.key"
                            :timezone="timezone"
                        />
                    </div>
                </div>
            </div>
        </section>

        <section v-if="hasPayload" class="grid gap-2">
            <p
                class="text-muted-foreground text-[11px] font-semibold tracking-[0.12em] uppercase"
            >
                Détails de l’événement
            </p>
            <LedgerValue :value="payload" :timezone="timezone" />
        </section>
    </div>
</template>

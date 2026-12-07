<script setup lang="ts">
import { computed } from 'vue';
import StatusBadge from '@/components/material/StatusBadge.vue';

defineOptions({ name: 'LedgerValue' });

const props = withDefaults(
    defineProps<{
        value: unknown;
        field?: string;
        timezone?: string;
    }>(),
    {
        field: '',
        timezone: undefined,
    },
);

const statusFields = new Set([
    'condition',
    'custody_status',
    'lifecycle_status',
    'status',
    'line_status',
    'resulting_condition',
    'resulting_lifecycle_status',
]);

const isArray = computed(() => Array.isArray(props.value));
const isRecord = computed(
    () =>
        props.value !== null &&
        typeof props.value === 'object' &&
        !Array.isArray(props.value),
);
const recordEntries = computed(() =>
    isRecord.value
        ? Object.entries(props.value as Record<string, unknown>)
        : [],
);
const arrayValues = computed(() =>
    isArray.value ? (props.value as unknown[]) : [],
);
const isStatus = computed(
    () =>
        statusFields.has(props.field) &&
        typeof props.value === 'string' &&
        props.value.length > 0,
);

function fieldLabel(field: string): string {
    const labels: Record<string, string> = {
        after: 'Après',
        asset_tag: 'Identifiant d’actif',
        before: 'Avant',
        condition: 'État',
        conflicting_reservation_ids: 'Réservations en conflit',
        serial_number: 'Numéro de série',
        description: 'Description',
        destination: 'Destination',
        equipment_category_id: 'Catégorie',
        current_location_id: 'Emplacement actuel',
        home_location_id: 'Emplacement habituel',
        equipment_item_id: 'Matériel',
        equipment_item_ids: 'Matériels',
        issue_type: 'Type d’incident',
        kit_id: 'Kit',
        reservation_id: 'Réservation',
        reason: 'Motif',
        responsible_user_id: 'Personne responsable',
        requested_by_id: 'Demandeur',
        source_kit_id: 'Kit source',
        source_kit_name: 'Kit source',
        lifecycle_status: 'Cycle de vie',
        custody_status: 'Garde',
        conflict_override_reason: 'Motif de dérogation au conflit',
        starts_at: 'Début',
        ends_at: 'Fin',
        retired_at: 'Retiré le',
        occurred_at: 'Date de l’événement',
        resolution_notes: 'Notes de résolution',
        status: 'Statut',
        title: 'Titre',
    };

    return (
        labels[field] ??
        field
            .replaceAll('_', ' ')
            .replace(/\b\w/g, (letter) => letter.toUpperCase())
    );
}

function formatPrimitive(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return 'Non renseigné';
    }

    if (typeof value === 'boolean') {
        return value ? 'Oui' : 'Non';
    }

    if (typeof value === 'number') {
        return new Intl.NumberFormat('fr-CH').format(value);
    }

    if (typeof value === 'string') {
        const looksLikeDate = /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(value);

        if (looksLikeDate) {
            const date = new Date(value);

            if (!Number.isNaN(date.getTime())) {
                return new Intl.DateTimeFormat('fr-CH', {
                    dateStyle: 'medium',
                    timeStyle: 'short',
                    timeZone: props.timezone,
                }).format(date);
            }
        }

        const translatedValues: Record<string, string> = {
            checkout: 'Sortie',
            manager: 'Responsable',
            member: 'Membre',
            offsite: 'Hors site',
            other: 'Autre',
            owner: 'Propriétaire',
            return_accepted: 'Retour accepté',
            return_reported: 'Retour signalé',
            self_service: 'Libre-service',
            storage: 'Stockage',
            studio: 'Studio',
            vehicle: 'Véhicule',
        };

        return translatedValues[value] ?? value.replaceAll('_', ' ');
    }

    return String(value);
}
</script>

<template>
    <StatusBadge v-if="isStatus" :status="String(value)" />

    <div v-else-if="isRecord" class="grid gap-2">
        <div
            v-for="([key, nestedValue], index) in recordEntries"
            :key="`${key}-${index}`"
            class="border-border/70 bg-background/70 grid grid-cols-1 gap-1.5 rounded-lg border px-3 py-2.5 sm:grid-cols-[minmax(8rem,0.45fr)_minmax(0,1fr)] sm:items-start sm:gap-4"
        >
            <span
                class="text-muted-foreground text-[11px] font-semibold tracking-wide uppercase"
            >
                {{ fieldLabel(key) }}
            </span>
            <LedgerValue
                :value="nestedValue"
                :field="key"
                :timezone="timezone"
            />
        </div>
    </div>

    <div v-else-if="isArray" class="grid gap-2">
        <span
            v-if="arrayValues.length === 0"
            class="text-muted-foreground text-sm italic"
        >
            Aucun
        </span>
        <div
            v-for="(nestedValue, index) in arrayValues"
            v-else
            :key="index"
            class="border-border/70 bg-background/70 flex min-w-0 items-start gap-2 rounded-lg border px-3 py-2.5"
        >
            <span
                class="bg-muted text-muted-foreground mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-semibold"
            >
                {{ index + 1 }}
            </span>
            <div class="min-w-0 flex-1">
                <LedgerValue
                    :value="nestedValue"
                    :field="field"
                    :timezone="timezone"
                />
            </div>
        </div>
    </div>

    <span
        v-else
        class="text-foreground block min-w-0 text-sm leading-5 font-medium break-words"
        :class="{
            'text-muted-foreground italic':
                value === null || value === undefined || value === '',
        }"
    >
        {{ formatPrimitive(value) }}
    </span>
</template>

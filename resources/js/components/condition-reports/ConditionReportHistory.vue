<script setup lang="ts">
import { computed } from 'vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { formatKilometres } from '@/components/vehicles/vehicleLabels';
import evidenceShow from '@/actions/App/Http/Controllers/EvidenceController';
import type { ConditionReportSummary, EquipmentItemReference } from '@/types';

/**
 * Condition reports (handover, return, inspection) with their private evidence photos.
 *
 * Thumbnails and originals are served by the authorized `evidence.show` route.
 * When the server attaches `equipment_item`, each report names the item it concerns
 * (a reservation lists the reports of all its lines together).
 */
type ConditionReport = ConditionReportSummary & {
    equipment_item?: EquipmentItemReference | null;
};

const props = withDefaults(
    defineProps<{
        reports: ConditionReport[];
        timezone: string;
        /** Set to `false` where the surrounding card already names the item (e.g. an incident card). */
        showItem?: boolean;
    }>(),
    { showItem: true },
);

const dispositionLabels: Record<string, string> = {
    active: 'Remis en service',
    maintenance: 'Envoyé en maintenance',
    missing: 'Signalé manquant',
    retired: 'Retiré du service',
};

const dateFormatter = computed(
    () =>
        new Intl.DateTimeFormat('fr-CH', {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone: props.timezone,
        }),
);

function evidenceUrl(
    report: ConditionReport,
    mediaId: string,
    thumbnail = false,
): string {
    return evidenceShow(
        { condition_report: report.id, media: mediaId },
        thumbnail ? { query: { size: 'thumb' } } : undefined,
    ).url;
}
</script>

<template>
    <ol class="grid gap-4">
        <li
            v-for="report in reports"
            :key="report.id"
            class="grid min-w-0 gap-3 rounded-lg border p-4"
        >
            <p
                v-if="showItem && report.equipment_item"
                class="min-w-0 text-sm font-medium wrap-anywhere"
            >
                <span class="text-primary font-mono text-xs font-semibold">{{
                    report.equipment_item.asset_tag
                }}</span>
                · {{ report.equipment_item.name }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <StatusBadge :value="report.phase" />
                <StatusBadge :value="report.condition" />
                <span
                    v-if="report.disposition"
                    class="text-muted-foreground text-xs"
                >
                    {{
                        dispositionLabels[report.disposition] ??
                        report.disposition
                    }}
                </span>
            </div>
            <p
                v-if="report.notes"
                class="text-sm break-words whitespace-pre-line"
            >
                {{ report.notes }}
            </p>
            <p class="text-muted-foreground text-xs">
                <time :datetime="report.reported_at">{{
                    dateFormatter.format(new Date(report.reported_at))
                }}</time>
                <template v-if="report.actor">
                    · {{ report.actor.name }}</template
                >
                <template v-if="report.location">
                    · {{ report.location.name }}</template
                >
                <template v-if="report.odometer_km != null">
                    · {{ formatKilometres(report.odometer_km) }} au
                    compteur</template
                >
            </p>
            <ul
                v-if="report.photos.length"
                class="flex flex-wrap gap-2"
                :aria-label="`Preuves du constat « ${report.phase_label} »`"
            >
                <li v-for="photo in report.photos" :key="photo.id">
                    <a
                        :href="evidenceUrl(report, photo.id)"
                        target="_blank"
                        rel="noopener"
                        class="hover:border-primary block overflow-hidden rounded-md border"
                    >
                        <img
                            :src="evidenceUrl(report, photo.id, true)"
                            :alt="`Preuve : ${photo.name}`"
                            class="size-20 object-cover"
                            loading="lazy"
                            decoding="async"
                        />
                    </a>
                </li>
            </ul>
        </li>
    </ol>
</template>

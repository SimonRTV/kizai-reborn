<script setup lang="ts">
import LocationController from '@/actions/App/Http/Controllers/LocationController';
import StationController from '@/actions/App/Http/Controllers/StationController';
import { PageHeader } from '@/components/application';
import StationLocationsPanel from '@/components/stations/StationLocationsPanel.vue';
import StationSettingsNav from '@/components/stations/StationSettingsNav.vue';
import type {
    LocationTypeOption,
    StationLocation,
    StationSettingsSection,
} from '@/components/stations/types';
import type { Station } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Paramètres de la station',
                href: StationController.edit(),
            },
            {
                title: 'Emplacements',
                href: LocationController.index(),
            },
        ],
    },
});

defineProps<{
    station: Pick<Station, 'id' | 'name'>;
    sections: StationSettingsSection[];
    locations: StationLocation[];
    locationTypes: LocationTypeOption[];
    canViewEquipment: boolean;
}>();
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-7 p-4 md:p-8"
        >
            <PageHeader
                title="Emplacements"
                :description="`Lieux de stockage, véhicules et sites où se trouve le matériel de ${station.name}.`"
            />

            <StationSettingsNav :sections="sections" />

            <div class="w-full max-w-3xl">
                <StationLocationsPanel
                    :locations="locations"
                    :location-types="locationTypes"
                    :can-view-equipment="canViewEquipment"
                />
            </div>
        </main>
    </div>
</template>

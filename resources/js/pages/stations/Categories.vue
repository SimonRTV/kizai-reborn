<script setup lang="ts">
import EquipmentCategoryController from '@/actions/App/Http/Controllers/EquipmentCategoryController';
import StationController from '@/actions/App/Http/Controllers/StationController';
import { PageHeader } from '@/components/application';
import StationCategoriesPanel from '@/components/stations/StationCategoriesPanel.vue';
import StationSettingsNav from '@/components/stations/StationSettingsNav.vue';
import type {
    StationCategory,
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
                title: 'Catégories de matériel',
                href: EquipmentCategoryController.index(),
            },
        ],
    },
});

defineProps<{
    station: Pick<Station, 'id' | 'name'>;
    sections: StationSettingsSection[];
    categories: StationCategory[];
    canViewEquipment: boolean;
}>();
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-7 p-4 md:p-8"
        >
            <PageHeader
                title="Catégories de matériel"
                :description="`Familles et couleurs qui classent l’inventaire de ${station.name}.`"
            />

            <StationSettingsNav :sections="sections" />

            <div class="w-full max-w-3xl">
                <StationCategoriesPanel
                    :categories="categories"
                    :can-view-equipment="canViewEquipment"
                />
            </div>
        </main>
    </div>
</template>

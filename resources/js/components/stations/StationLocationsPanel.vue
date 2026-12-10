<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    Clapperboard,
    Globe,
    MapPin,
    Pencil,
    Truck,
    Warehouse,
} from '@lucide/vue';
import { computed } from 'vue';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import LocationController from '@/actions/App/Http/Controllers/LocationController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import StationDirectory from './StationDirectory.vue';
import StationDirectoryForm from './StationDirectoryForm.vue';
import StationDirectoryStatus from './StationDirectoryStatus.vue';
import { countLabel } from './types';
import type { LocationTypeOption, StationLocation } from './types';

const props = defineProps<{
    locations: StationLocation[];
    locationTypes: LocationTypeOption[];
    canViewEquipment: boolean;
}>();

const typeLabels = computed(() =>
    Object.fromEntries(
        props.locationTypes.map((type) => [type.value, type.label]),
    ),
);
const typeStyles = {
    storage: {
        icon: Warehouse,
        color: 'bg-blue-50 text-blue-700 dark:bg-blue-950 dark:text-blue-300',
    },
    studio: {
        icon: Clapperboard,
        color: 'bg-purple-50 text-purple-700 dark:bg-purple-950 dark:text-purple-300',
    },
    vehicle: {
        icon: Truck,
        color: 'bg-amber-50 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
    },
    offsite: {
        icon: Globe,
        color: 'bg-teal-50 text-teal-700 dark:bg-teal-950 dark:text-teal-300',
    },
    other: { icon: MapPin, color: 'bg-muted text-muted-foreground' },
};

function searchText(location: StationLocation): string {
    return [
        location.name,
        typeLabels.value[location.type],
        location.address,
        location.notes,
    ].join(' ');
}

function deactivationDescription(
    location: StationLocation | null,
): string | null {
    if (!location || location.items_count + location.kits_count === 0) {
        return null;
    }
    const contents = [
        location.items_count &&
            countLabel(location.items_count, 'objet', 'objets'),
        location.kits_count && countLabel(location.kits_count, 'kit', 'kits'),
    ]
        .filter(Boolean)
        .join(' et ');
    return `« ${location.name} » compte encore ${contents}. Le matériel y restera rattaché après la désactivation.`;
}
</script>

<template>
    <StationDirectory
        :entries="locations"
        title="Répertoire des emplacements"
        create-label="Nouvel emplacement"
        edit-label="Modifier l’emplacement"
        empty-label="Aucun emplacement enregistré"
        search-label="Rechercher un emplacement…"
        active-label="Actifs"
        inactive-label="Inactifs"
        :types="locationTypes"
        :search-text="searchText"
    >
        <template #default="{ entries, edit }">
            <div class="bg-card overflow-hidden rounded-xl border">
                <table class="block w-full text-left text-sm @2xl:table">
                    <caption class="sr-only">
                        Emplacements de la station
                    </caption>
                    <thead
                        class="bg-muted/50 text-muted-foreground hidden border-b text-xs @2xl:table-header-group"
                    >
                        <tr>
                            <th scope="col" class="px-5 py-3 font-medium">
                                Emplacement
                            </th>
                            <th scope="col" class="px-3 py-3 font-medium">
                                Type
                            </th>
                            <th scope="col" class="px-3 py-3 font-medium">
                                Matériel
                            </th>
                            <th scope="col" class="px-3 py-3 font-medium">
                                Statut
                            </th>
                            <th scope="col" class="w-14">
                                <span class="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="block divide-y @2xl:table-row-group">
                        <tr
                            v-for="location in entries"
                            :key="location.id"
                            class="hover:bg-muted/25 grid grid-cols-[1fr_auto] items-center gap-2 px-4 py-3.5 @2xl:table-row"
                        >
                            <td
                                class="min-w-0 @2xl:w-[44%] @2xl:px-5 @2xl:py-3.5"
                            >
                                <div class="flex min-w-0 items-center gap-3">
                                    <span
                                        class="grid size-10 shrink-0 place-items-center rounded-xl"
                                        :class="typeStyles[location.type].color"
                                    >
                                        <component
                                            :is="typeStyles[location.type].icon"
                                            class="size-5"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <div class="min-w-0">
                                        <button
                                            type="button"
                                            class="hover:text-primary text-left font-semibold break-words hover:underline"
                                            @click="edit(location, $event)"
                                        >
                                            {{ location.name }}
                                        </button>
                                        <p
                                            v-if="location.address"
                                            class="text-muted-foreground mt-0.5 text-xs break-words"
                                        >
                                            {{ location.address }}
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td
                                class="text-muted-foreground col-start-1 row-start-2 pl-13 text-xs @2xl:px-3 @2xl:text-sm"
                            >
                                {{ typeLabels[location.type] }}
                            </td>
                            <td
                                class="col-start-1 row-start-3 flex flex-wrap items-center gap-x-2 pl-13 text-xs @2xl:table-cell @2xl:px-3 @2xl:text-sm"
                            >
                                <Link
                                    v-if="
                                        canViewEquipment &&
                                        location.items_count > 0
                                    "
                                    :href="
                                        EquipmentItemController.index({
                                            query: { location: location.id },
                                        })
                                    "
                                    class="text-primary inline-flex items-center gap-0.5 font-medium underline-offset-4 hover:underline"
                                >
                                    {{
                                        countLabel(
                                            location.items_count,
                                            'objet',
                                            'objets',
                                        )
                                    }}<ArrowUpRight class="size-3" />
                                </Link>
                                <span v-else class="text-muted-foreground">{{
                                    countLabel(
                                        location.items_count,
                                        'objet',
                                        'objets',
                                    )
                                }}</span>
                                <span
                                    v-if="location.kits_count"
                                    class="text-muted-foreground block text-xs"
                                    >{{
                                        countLabel(
                                            location.kits_count,
                                            'kit',
                                            'kits',
                                        )
                                    }}</span
                                >
                            </td>
                            <td
                                class="col-start-2 row-span-2 row-start-2 justify-self-end @2xl:px-3"
                            >
                                <StationDirectoryStatus
                                    :active="location.is_active"
                                />
                            </td>
                            <td
                                class="col-start-2 row-start-1 justify-self-end @2xl:pr-3"
                            >
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    class="text-muted-foreground"
                                    :aria-label="`Modifier ${location.name}`"
                                    @click="edit(location, $event)"
                                    ><Pencil class="size-4"
                                /></Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
        <template #editor="{ entry: location, close }">
            <StationDirectoryForm
                :key="location?.id ?? 'create'"
                :entry="location"
                :endpoint="
                    location
                        ? LocationController.update.form(location.id)
                        : LocationController.store.form()
                "
                name-label="Nom de l’emplacement"
                placeholder="Local matériel A"
                active-label="Emplacement actif"
                confirm-title="Désactiver cet emplacement ?"
                :deactivation-description="deactivationDescription(location)"
                @close="close"
                v-slot="{ errors }"
            >
                <div class="grid gap-2">
                    <Label for="location-type">Type d’emplacement</Label>
                    <NativeSelect
                        id="location-type"
                        name="type"
                        :default-value="
                            location?.type ?? locationTypes[0]?.value
                        "
                        :aria-invalid="Boolean(errors.type)"
                    >
                        <option
                            v-for="type in locationTypes"
                            :key="type.value"
                            :value="type.value"
                        >
                            {{ type.label }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.type" />
                </div>
                <div class="grid gap-2">
                    <Label for="location-address"
                        >Adresse
                        <span class="text-muted-foreground font-normal"
                            >(facultatif)</span
                        ></Label
                    >
                    <Input
                        id="location-address"
                        name="address"
                        :default-value="location?.address ?? ''"
                        maxlength="255"
                        :aria-invalid="Boolean(errors.address)"
                    />
                    <InputError :message="errors.address" />
                </div>
                <div class="grid gap-2">
                    <Label for="location-notes"
                        >Notes
                        <span class="text-muted-foreground font-normal"
                            >(facultatif)</span
                        ></Label
                    >
                    <Textarea
                        id="location-notes"
                        name="notes"
                        :default-value="location?.notes ?? ''"
                        rows="2"
                        maxlength="2000"
                        placeholder="Accès, clés, horaires…"
                        :aria-invalid="Boolean(errors.notes)"
                    />
                    <InputError :message="errors.notes" />
                </div>
            </StationDirectoryForm>
        </template>
    </StationDirectory>
</template>

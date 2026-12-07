<script setup lang="ts">
import { Form, Link, setLayoutProps } from '@inertiajs/vue3';
import { Save, Truck } from '@lucide/vue';
import { computed, ref } from 'vue';
import VehicleController from '@/actions/App/Http/Controllers/VehicleController';
import { PageHeader } from '@/components/application';
import CatalogImageField from '@/components/equipment/CatalogImageField.vue';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { vehicleLabel } from '@/components/vehicles/vehicleLabels';
import type { NamedOption } from '@/types';

type VehicleFormData = {
    id: string;
    plate: string;
    vin: string | null;
    seats: number | null;
    payload_kg: number | null;
    license_category: string | null;
    fuel_type: string | null;
    odometer_km: number;
    notes: string | null;
    /** The loadout kit of the van: its own members stay selectable. */
    kit_id: string | null;
    location: NamedOption | null;
    chassis: {
        id: string;
        asset_tag: string;
        name: string;
        manufacturer: string | null;
        model: string | null;
        serial_number: string | null;
        description: string | null;
        image_url: string | null;
        acquired_on: string | null;
    };
    fitted_equipment_item_ids: string[];
};

/** Equipment that can be fitted in the van (`VehicleController::formOptions`). */
type FittableEquipment = {
    id: string;
    asset_tag: string;
    name: string;
    thumbnail_url: string | null;
    category: string | null;
    location: string | null;
    kit: { id: string; name: string } | null;
    /** Retired since it was fitted: it can only be removed from the loadout. */
    retired: boolean;
};

const props = defineProps<{
    vehicle: VehicleFormData | null;
    equipment: FittableEquipment[];
    /** Active vehicle locations no van uses yet (creation only). */
    freeLocations: NamedOption[];
    fuelTypes: Array<{ value: string; label: string }>;
    licenseCategories: string[];
}>();

setLayoutProps({
    breadcrumbs: props.vehicle
        ? [
              { title: 'Véhicules', href: VehicleController.index() },
              {
                  title: vehicleLabel({
                      plate: props.vehicle.plate,
                      name: props.vehicle.chassis.name,
                  }),
                  href: VehicleController.show(props.vehicle.id),
              },
              {
                  title: 'Modifier',
                  href: VehicleController.edit(props.vehicle.id),
              },
          ]
        : [
              { title: 'Véhicules', href: VehicleController.index() },
              {
                  title: 'Nouveau véhicule',
                  href: VehicleController.create(),
              },
          ],
});

/*
 * Selects, notes and the fitted items are held in state: the form slot re-renders on every keystroke in the
 * equipment filter and on every ticked item, which would revert one-way `:value` bindings.
 */
const licenseCategory = ref(props.vehicle?.license_category ?? '');
const fuelType = ref(props.vehicle?.fuel_type ?? '');
const locationId = ref<number | ''>('');
const notes = ref(props.vehicle?.notes ?? '');
const description = ref(props.vehicle?.chassis.description ?? '');
const odometer = ref<number | string>(props.vehicle?.odometer_km ?? '');
const odometerCorrectionReason = ref('');
/** A reading below the last one is a correction (a typo at handover or return) and needs its reason. */
const isOdometerCorrection = computed(
    () =>
        props.vehicle !== null &&
        odometer.value !== '' &&
        Number(odometer.value) < props.vehicle.odometer_km,
);
const fittedIds = ref<string[]>([
    ...(props.vehicle?.fitted_equipment_item_ids ?? []),
]);
const search = ref('');
const normalizedSearch = computed(() => search.value.trim().toLowerCase());
const loadoutKitId = computed(() => props.vehicle?.kit_id ?? null);
const visibleEquipment = computed(() =>
    props.equipment.filter((item) =>
        [item.asset_tag, item.name, item.category, item.location]
            .filter(Boolean)
            .join(' ')
            .toLowerCase()
            .includes(normalizedSearch.value),
    ),
);
const fittedItems = computed(() =>
    props.equipment.filter((item) => fittedIds.value.includes(item.id)),
);

/** An item already in another kit cannot be fitted: it must leave that kit first. */
function inAnotherKit(item: FittableEquipment): boolean {
    return item.kit !== null && item.kit.id !== loadoutKitId.value;
}

/** Items that cannot be ticked: in another kit, or retired (a retired fitted item can only be removed). */
function isLocked(item: FittableEquipment): boolean {
    return (
        inAnotherKit(item) ||
        (item.retired && !fittedIds.value.includes(item.id))
    );
}

/** First error about the fitted items, including per-item errors (`fitted_equipment_item_ids.0`). */
function fittedError(errors: Record<string, string>): string | undefined {
    return (
        errors.fitted_equipment_item_ids ??
        Object.entries(errors).find(([key]) =>
            key.startsWith('fitted_equipment_item_ids.'),
        )?.[1]
    );
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                :title="vehicle ? 'Modifier le véhicule' : 'Nouveau véhicule'"
                description="Le véhicule est un matériel réservable : son châssis, sa dotation fixe et son espace de chargement voyagent ensemble."
            />

            <Form
                v-bind="
                    vehicle
                        ? {
                              action: VehicleController.update.url(vehicle.id),
                              method: 'post',
                          }
                        : VehicleController.store.form()
                "
                v-slot="{ errors, processing }"
                enctype="multipart/form-data"
                class="grid gap-6"
            >
                <input
                    v-if="vehicle"
                    type="hidden"
                    name="_method"
                    value="put"
                />

                <section
                    class="admin-panel bg-card grid gap-5 rounded-xl border p-5 shadow-sm md:p-7"
                    aria-labelledby="vehicle-profile-title"
                >
                    <h2 id="vehicle-profile-title" class="font-semibold">
                        Fiche du véhicule
                    </h2>
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="plate">Plaque</Label>
                            <Input
                                id="plate"
                                name="plate"
                                required
                                maxlength="20"
                                autocapitalize="characters"
                                class="min-h-11 font-mono uppercase"
                                :default-value="vehicle?.plate"
                                :aria-invalid="Boolean(errors.plate)"
                            />
                            <InputError :message="errors.plate" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="vin">Numéro de châssis (VIN)</Label>
                            <Input
                                id="vin"
                                name="vin"
                                maxlength="40"
                                class="min-h-11 font-mono"
                                :default-value="vehicle?.vin ?? ''"
                                :aria-invalid="Boolean(errors.vin)"
                            />
                            <InputError :message="errors.vin" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="seats">Places</Label>
                            <Input
                                id="seats"
                                name="seats"
                                type="number"
                                inputmode="numeric"
                                min="1"
                                max="60"
                                class="min-h-11"
                                :default-value="vehicle?.seats ?? ''"
                                :aria-invalid="Boolean(errors.seats)"
                            />
                            <InputError :message="errors.seats" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="payload_kg">Charge utile (kg)</Label>
                            <Input
                                id="payload_kg"
                                name="payload_kg"
                                type="number"
                                inputmode="numeric"
                                min="0"
                                max="100000"
                                class="min-h-11"
                                :default-value="vehicle?.payload_kg ?? ''"
                                :aria-invalid="Boolean(errors.payload_kg)"
                            />
                            <InputError :message="errors.payload_kg" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="license_category">Permis requis</Label>
                            <NativeSelect
                                id="license_category"
                                v-model="licenseCategory"
                                name="license_category"
                                class="min-h-11"
                            >
                                <option value="">Non précisé</option>
                                <option
                                    v-for="category in licenseCategories"
                                    :key="category"
                                    :value="category"
                                >
                                    {{ category }}
                                </option>
                            </NativeSelect>
                            <InputError :message="errors.license_category" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="fuel_type">Carburant</Label>
                            <NativeSelect
                                id="fuel_type"
                                v-model="fuelType"
                                name="fuel_type"
                                class="min-h-11"
                            >
                                <option value="">Non précisé</option>
                                <option
                                    v-for="fuel in fuelTypes"
                                    :key="fuel.value"
                                    :value="fuel.value"
                                >
                                    {{ fuel.label }}
                                </option>
                            </NativeSelect>
                            <InputError :message="errors.fuel_type" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="odometer_km">Kilométrage</Label>
                            <Input
                                id="odometer_km"
                                v-model="odometer"
                                name="odometer_km"
                                type="number"
                                inputmode="numeric"
                                min="0"
                                step="1"
                                class="min-h-11"
                                :aria-invalid="Boolean(errors.odometer_km)"
                                aria-describedby="odometer_km_help"
                            />
                            <p
                                id="odometer_km_help"
                                class="text-muted-foreground text-xs"
                            >
                                Les relevés de sortie et de retour le mettent à
                                jour. Un relevé plus bas que le dernier n’est
                                accepté qu’avec le motif de la correction.
                            </p>
                            <InputError :message="errors.odometer_km" />
                        </div>
                        <div v-if="isOdometerCorrection" class="grid gap-2">
                            <Label for="odometer_correction_reason"
                                >Motif de la correction du kilométrage</Label
                            >
                            <Input
                                id="odometer_correction_reason"
                                v-model="odometerCorrectionReason"
                                name="odometer_correction_reason"
                                required
                                maxlength="500"
                                class="min-h-11"
                                placeholder="Faute de frappe au retour du 3 décembre…"
                                :aria-invalid="
                                    Boolean(errors.odometer_correction_reason)
                                "
                            />
                            <InputError
                                :message="errors.odometer_correction_reason"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="location_id"
                                >Espace de chargement</Label
                            >
                            <template v-if="vehicle">
                                <p
                                    id="location_id"
                                    class="bg-muted flex min-h-11 items-center gap-2 rounded-md px-3 text-sm"
                                >
                                    <Truck
                                        class="text-primary size-4"
                                        aria-hidden="true"
                                    />
                                    {{
                                        vehicle.location?.name ??
                                        'Aucun espace de chargement'
                                    }}
                                </p>
                            </template>
                            <template v-else>
                                <NativeSelect
                                    id="location_id"
                                    v-model="locationId"
                                    name="location_id"
                                    class="min-h-11"
                                    aria-describedby="location_id_help"
                                >
                                    <option value="">
                                        Créer un nouvel emplacement véhicule
                                    </option>
                                    <option
                                        v-for="location in freeLocations"
                                        :key="location.id"
                                        :value="location.id"
                                    >
                                        {{ location.name }}
                                    </option>
                                </NativeSelect>
                                <p
                                    id="location_id_help"
                                    class="text-muted-foreground text-xs"
                                >
                                    L’emplacement de type véhicule où l’on range
                                    le matériel chargé.
                                </p>
                            </template>
                            <InputError :message="errors.location_id" />
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="notes">Notes</Label>
                        <Textarea
                            id="notes"
                            v-model="notes"
                            name="notes"
                            maxlength="4000"
                            rows="3"
                            placeholder="Particularités, cartes carburant, consignes de conduite…"
                        />
                        <InputError :message="errors.notes" />
                    </div>
                </section>

                <section
                    class="admin-panel bg-card grid gap-5 rounded-xl border p-5 shadow-sm md:p-7"
                    aria-labelledby="vehicle-chassis-title"
                >
                    <div>
                        <h2 id="vehicle-chassis-title" class="font-semibold">
                            Châssis
                        </h2>
                        <p class="text-muted-foreground mt-1 text-sm">
                            Le véhicule apparaît au catalogue comme un matériel
                            de la catégorie « Véhicules », avec son identifiant
                            d’actif et son code QR.
                        </p>
                    </div>
                    <CatalogImageField
                        input-id="image"
                        label="Photo du véhicule"
                        :alt="vehicle?.chassis.name ?? 'Aperçu du véhicule'"
                        :current-url="vehicle?.chassis.image_url"
                        :error="errors.image"
                    />
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="asset_tag">Identifiant d’actif</Label>
                            <Input
                                id="asset_tag"
                                name="asset_tag"
                                required
                                maxlength="80"
                                class="min-h-11"
                                :default-value="vehicle?.chassis.asset_tag"
                                :aria-invalid="Boolean(errors.asset_tag)"
                            />
                            <InputError :message="errors.asset_tag" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="name">Nom du véhicule</Label>
                            <Input
                                id="name"
                                name="name"
                                required
                                maxlength="160"
                                class="min-h-11"
                                placeholder="Car régie 1"
                                :default-value="vehicle?.chassis.name"
                                :aria-invalid="Boolean(errors.name)"
                            />
                            <InputError :message="errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="manufacturer">Marque</Label>
                            <Input
                                id="manufacturer"
                                name="manufacturer"
                                maxlength="120"
                                class="min-h-11"
                                :default-value="
                                    vehicle?.chassis.manufacturer ?? ''
                                "
                            />
                            <InputError :message="errors.manufacturer" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="model">Modèle</Label>
                            <Input
                                id="model"
                                name="model"
                                maxlength="120"
                                class="min-h-11"
                                :default-value="vehicle?.chassis.model ?? ''"
                            />
                            <InputError :message="errors.model" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="serial_number">Numéro de série</Label>
                            <Input
                                id="serial_number"
                                name="serial_number"
                                maxlength="120"
                                class="min-h-11"
                                :default-value="
                                    vehicle?.chassis.serial_number ?? ''
                                "
                            />
                            <InputError :message="errors.serial_number" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="acquired_on">Date d’acquisition</Label>
                            <Input
                                id="acquired_on"
                                name="acquired_on"
                                type="date"
                                class="min-h-11"
                                :default-value="
                                    vehicle?.chassis.acquired_on ?? ''
                                "
                            />
                            <InputError :message="errors.acquired_on" />
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="description">Description</Label>
                        <Textarea
                            id="description"
                            v-model="description"
                            name="description"
                            rows="3"
                        />
                        <InputError :message="errors.description" />
                    </div>
                </section>

                <section
                    class="admin-panel bg-card grid gap-4 rounded-xl border p-5 shadow-sm md:p-7"
                    aria-labelledby="vehicle-loadout-title"
                >
                    <div>
                        <h2 id="vehicle-loadout-title" class="font-semibold">
                            Dotation fixe
                            <span class="text-muted-foreground font-normal">
                                ({{ fittedIds.length }} élément(s))
                            </span>
                        </h2>
                        <p class="text-muted-foreground mt-1 text-sm">
                            L’équipement installé à demeure voyage toujours avec
                            le véhicule : il forme avec lui un kit indivisible
                            et ne se réserve plus séparément.
                        </p>
                    </div>
                    <input
                        v-for="id in fittedIds"
                        :key="id"
                        type="hidden"
                        name="fitted_equipment_item_ids[]"
                        :value="id"
                    />
                    <ul
                        v-if="fittedItems.length"
                        class="flex flex-wrap gap-2"
                        aria-label="Équipement installé"
                    >
                        <li
                            v-for="item in fittedItems"
                            :key="item.id"
                            class="bg-muted rounded-full px-3 py-1 text-xs"
                        >
                            <span class="text-primary font-mono">{{
                                item.asset_tag
                            }}</span>
                            · {{ item.name }}
                        </li>
                    </ul>
                    <Input
                        v-model="search"
                        type="search"
                        class="min-h-11"
                        placeholder="Filtrer le matériel…"
                        aria-label="Filtrer le matériel à installer"
                    />
                    <div
                        class="grid max-h-96 grid-cols-1 gap-2 overflow-y-auto rounded-lg border p-3 sm:grid-cols-2"
                    >
                        <label
                            v-for="item in visibleEquipment"
                            :key="item.id"
                            class="hover:bg-muted/60 flex min-h-11 items-start gap-3 rounded-lg p-2"
                            :class="isLocked(item) ? 'opacity-45' : ''"
                        >
                            <input
                                v-model="fittedIds"
                                type="checkbox"
                                :value="item.id"
                                :disabled="isLocked(item)"
                                class="accent-kizai-jade mt-1 size-4"
                            />
                            <CatalogImage
                                :src="item.thumbnail_url"
                                :alt="item.name"
                                class="size-12 shrink-0 rounded-lg border"
                            />
                            <span class="min-w-0 text-sm">
                                <strong
                                    class="text-primary font-mono text-xs"
                                    >{{ item.asset_tag }}</strong
                                >
                                <span class="block truncate">{{
                                    item.name
                                }}</span>
                                <span
                                    class="text-muted-foreground block text-xs"
                                >
                                    <template v-if="inAnotherKit(item)">
                                        Dans le kit {{ item.kit?.name }}
                                    </template>
                                    <template v-else-if="item.retired">
                                        Retiré du service : à retirer de la
                                        dotation
                                    </template>
                                    <template v-else>
                                        {{
                                            [item.category, item.location]
                                                .filter(Boolean)
                                                .join(' · ')
                                        }}
                                    </template>
                                </span>
                            </span>
                        </label>
                        <p
                            v-if="!visibleEquipment.length"
                            class="text-muted-foreground text-sm"
                        >
                            Aucun matériel ne correspond à ce filtre.
                        </p>
                    </div>
                    <InputError :message="fittedError(errors)" />
                </section>

                <InputError :message="errors.vehicle" />

                <div
                    class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                >
                    <Button as-child variant="outline" class="min-h-11">
                        <Link
                            :href="
                                vehicle
                                    ? VehicleController.show(vehicle.id)
                                    : VehicleController.index()
                            "
                        >
                            Annuler
                        </Link>
                    </Button>
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" data-icon="inline-start" />
                        <Save v-else data-icon="inline-start" />
                        {{
                            vehicle
                                ? 'Enregistrer les modifications'
                                : 'Créer le véhicule'
                        }}
                    </Button>
                </div>
            </Form>
        </main>
    </div>
</template>

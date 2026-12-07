<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { PackagePlus, Save } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import KitController from '@/actions/App/Http/Controllers/KitController';
import CatalogImageField from '@/components/equipment/CatalogImageField.vue';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { Kit, NamedOption } from '@/types';
import type { KitMemberOption } from './types';

const props = defineProps<{
    kit?: Kit | null;
    /** Equipment in service of the station (slim rows, sent to managers only). */
    equipment: KitMemberOption[];
    /** Active locations, plus deactivated ones still used as a kit home (`is_active` false). */
    locations: Array<NamedOption & { is_active?: boolean }>;
}>();

const open = defineModel<boolean>('open', { default: false });
const search = ref('');
const idPrefix = computed(() =>
    props.kit ? `kit-${props.kit.id}` : 'kit-new',
);
const memberIds = computed(
    () => new Set(props.kit?.equipment_items.map((item) => item.id) ?? []),
);
const normalizedSearch = computed(() => search.value.trim().toLowerCase());
/**
 * Selectable items: the station's active catalog plus current members missing from it
 * (e.g. retired items), so they stay visible and can still be removed from the kit.
 */
const equipmentOptions = computed<KitMemberOption[]>(() => {
    const listedIds = new Set(props.equipment.map((item) => item.id));
    const kit = props.kit;

    return [
        ...props.equipment,
        ...(kit?.equipment_items
            .filter((item) => !listedIds.has(item.id))
            .map((item) => ({
                id: item.id,
                asset_tag: item.asset_tag,
                name: item.name,
                thumbnail_url: item.thumbnail_url ?? item.image_url,
                kit: { id: kit.id, name: kit.name },
            })) ?? []),
    ];
});
const visibleEquipment = computed(() =>
    equipmentOptions.value.filter((item) =>
        `${item.asset_tag} ${item.name}`
            .toLowerCase()
            .includes(normalizedSearch.value),
    ),
);
const selectedIds = ref<string[]>([...memberIds.value]);
/**
 * Location and description are held in state: the form slot re-renders on every keystroke in the
 * equipment filter and on every ticked item, which would revert one-way `:value` bindings.
 */
const homeLocationId = ref<number | ''>(props.kit?.home_location_id ?? '');
const description = ref(props.kit?.description ?? '');
const isIndivisible = ref(props.kit?.is_indivisible ?? false);
/**
 * The fitted loadout of a vehicle is always indivisible, and its tag and home (the van's cargo space)
 * follow the vehicle: they are shown read-only and only the vehicle form changes them.
 */
const isVehicleLoadout = computed(() => Boolean(props.kit?.vehicle));
const homeLocationName = computed(
    () =>
        props.kit?.home_location?.name ??
        props.locations.find(
            (location) => location.id === props.kit?.home_location_id,
        )?.name ??
        'Aucun',
);

/** Each opening starts from the stored kit (or a blank kit), never from an abandoned edit. */
watch(open, (isOpen) => {
    if (isOpen) {
        selectedIds.value = [...memberIds.value];
        search.value = '';
        homeLocationId.value = props.kit?.home_location_id ?? '';
        description.value = props.kit?.description ?? '';
        isIndivisible.value = props.kit?.is_indivisible ?? false;
    }
});

function assignedElsewhere(item: KitMemberOption): boolean {
    return item.kit !== null && item.kit.id !== props.kit?.id;
}

/**
 * First error about the kit members, including per-item errors (`equipment_item_ids.0`).
 */
function membersError(errors: Record<string, string>): string | undefined {
    return (
        errors.equipment_item_ids ??
        Object.entries(errors).find(([key]) =>
            key.startsWith('equipment_item_ids.'),
        )?.[1]
    );
}

function close(): void {
    open.value = false;
    search.value = '';
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent class="sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>
                    {{ kit ? 'Modifier le kit' : 'Créer un kit suivi' }}
                </DialogTitle>
                <DialogDescription>
                    Réservez les valises physiques comme une unité tout en
                    vérifiant chaque élément individuellement.
                </DialogDescription>
            </DialogHeader>

            <Form
                v-bind="
                    kit
                        ? {
                              action: KitController.update.url(kit.id),
                              method: 'post',
                          }
                        : KitController.store.form()
                "
                v-slot="{ errors, processing }"
                enctype="multipart/form-data"
                class="grid grid-cols-1 gap-5"
                :reset-on-success="!kit"
                :options="{ preserveScroll: true }"
                @success="close"
            >
                <input v-if="kit" type="hidden" name="_method" value="put" />
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    <div class="grid gap-2">
                        <Label :for="`${idPrefix}-asset-tag`">
                            Identifiant du kit
                        </Label>
                        <Input
                            :id="`${idPrefix}-asset-tag`"
                            name="asset_tag"
                            required
                            maxlength="80"
                            placeholder="KIT-001"
                            :default-value="kit?.asset_tag"
                            :readonly="isVehicleLoadout"
                            :aria-describedby="
                                isVehicleLoadout
                                    ? `${idPrefix}-loadout-hint`
                                    : undefined
                            "
                            :aria-invalid="Boolean(errors.asset_tag)"
                        />
                        <InputError :message="errors.asset_tag" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`${idPrefix}-name`">Nom du kit</Label>
                        <Input
                            :id="`${idPrefix}-name`"
                            name="name"
                            required
                            maxlength="160"
                            placeholder="Kit caméra ENG"
                            :default-value="kit?.name"
                            :aria-invalid="Boolean(errors.name)"
                        />
                        <InputError :message="errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`${idPrefix}-home-location`">
                            Emplacement habituel
                        </Label>
                        <template v-if="isVehicleLoadout">
                            <input
                                type="hidden"
                                name="home_location_id"
                                :value="kit?.home_location_id ?? ''"
                            />
                            <Input
                                :id="`${idPrefix}-home-location`"
                                :model-value="homeLocationName"
                                readonly
                                :aria-describedby="`${idPrefix}-loadout-hint`"
                                :aria-invalid="Boolean(errors.home_location_id)"
                            />
                        </template>
                        <NativeSelect
                            v-else
                            :id="`${idPrefix}-home-location`"
                            v-model="homeLocationId"
                            name="home_location_id"
                            :aria-invalid="Boolean(errors.home_location_id)"
                        >
                            <option value="">Aucun</option>
                            <option
                                v-for="location in locations"
                                :key="location.id"
                                :value="location.id"
                            >
                                {{
                                    location.is_active === false
                                        ? `${location.name} (inactif)`
                                        : location.name
                                }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.home_location_id" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label :for="`${idPrefix}-description`">Description</Label>
                    <Textarea
                        :id="`${idPrefix}-description`"
                        v-model="description"
                        name="description"
                        rows="2"
                        maxlength="4000"
                        :aria-invalid="Boolean(errors.description)"
                    />
                    <InputError :message="errors.description" />
                </div>
                <p
                    v-if="isVehicleLoadout"
                    :id="`${idPrefix}-loadout-hint`"
                    class="text-muted-foreground text-sm"
                >
                    Ce kit est la dotation fixe d’un véhicule : il reste
                    indivisible, et son identifiant comme son emplacement
                    suivent le véhicule {{ kit?.vehicle?.plate }} (modifiez-les
                    depuis sa fiche).
                </p>
                <div v-else class="grid gap-2">
                    <input
                        type="hidden"
                        name="is_indivisible"
                        :value="isIndivisible ? '1' : '0'"
                    />
                    <label
                        :for="`${idPrefix}-indivisible`"
                        class="hover:bg-muted/60 flex min-h-11 items-start gap-3 rounded-lg border p-3 text-sm"
                    >
                        <input
                            :id="`${idPrefix}-indivisible`"
                            v-model="isIndivisible"
                            type="checkbox"
                            class="accent-kizai-jade mt-0.5 size-4"
                        />
                        <span>
                            Kit indivisible — son contenu ne peut pas être
                            réservé séparément
                        </span>
                    </label>
                    <InputError :message="errors.is_indivisible" />
                </div>
                <CatalogImageField
                    :input-id="`${idPrefix}-image`"
                    label="Image du kit"
                    kind="kit"
                    :alt="kit?.name ?? 'Aperçu du kit'"
                    :current-url="kit?.image_url"
                    :error="errors.image"
                />
                <fieldset class="grid min-w-0 grid-cols-1 gap-2">
                    <legend class="text-sm font-medium">
                        Éléments du kit
                        <span class="text-muted-foreground font-normal">
                            ({{ selectedIds.length }} sélectionné(s))
                        </span>
                    </legend>
                    <input
                        v-for="id in selectedIds"
                        :key="id"
                        type="hidden"
                        name="equipment_item_ids[]"
                        :value="id"
                    />
                    <p
                        v-if="isVehicleLoadout"
                        class="text-muted-foreground text-sm"
                    >
                        La composition de la dotation fixe se modifie depuis la
                        fiche du véhicule {{ kit?.vehicle?.plate }}.
                    </p>
                    <Input
                        v-else
                        v-model="search"
                        type="search"
                        class="mt-2"
                        placeholder="Filtrer le matériel…"
                        aria-label="Filtrer le matériel du kit"
                    />
                    <div
                        v-if="!isVehicleLoadout"
                        class="grid max-h-72 grid-cols-1 gap-2 overflow-y-auto rounded-lg border p-3 sm:grid-cols-2"
                    >
                        <label
                            v-for="item in visibleEquipment"
                            :key="item.id"
                            class="hover:bg-muted/60 flex items-start gap-3 rounded-lg p-2"
                            :class="assignedElsewhere(item) ? 'opacity-45' : ''"
                        >
                            <input
                                v-model="selectedIds"
                                type="checkbox"
                                :value="item.id"
                                :disabled="assignedElsewhere(item)"
                                class="accent-kizai-jade mt-1"
                            />
                            <CatalogImage
                                :src="item.thumbnail_url"
                                :alt="item.name"
                                class="size-12 rounded-lg border"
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
                                    v-if="assignedElsewhere(item)"
                                    class="text-muted-foreground text-xs"
                                >
                                    Dans {{ item.kit?.name }}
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
                    <InputError :message="membersError(errors)" />
                </fieldset>
                <InputError :message="errors.kit" />
                <DialogFooter>
                    <DialogClose as-child>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="processing"
                        >
                            Annuler
                        </Button>
                    </DialogClose>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" data-icon="inline-start" />
                        <Save v-else-if="kit" data-icon="inline-start" />
                        <PackagePlus v-else data-icon="inline-start" />
                        {{ kit ? 'Enregistrer le kit' : 'Créer le kit' }}
                    </Button>
                </DialogFooter>
            </Form>
        </DialogScrollContent>
    </Dialog>
</template>

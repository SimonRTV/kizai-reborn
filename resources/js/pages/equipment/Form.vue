<script setup lang="ts">
import { Form, Link, setLayoutProps } from '@inertiajs/vue3';
import { Save } from '@lucide/vue';
import { ref } from 'vue';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import { PageHeader } from '@/components/application';
import CatalogImageField from '@/components/equipment/CatalogImageField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { EquipmentItem, NamedOption } from '@/types';

type FormOption = NamedOption & { is_active: boolean };

const props = defineProps<{
    equipmentItem?: EquipmentItem;
    /** Active categories and locations, plus the item's current ones when they were deactivated. */
    categories: FormOption[];
    locations: FormOption[];
    conditions: Array<{ value: string; label: string }>;
    maximumAcquisitionDate: string;
    /** ISO 4217 currency of the station, in which the amounts are typed. */
    currency: string;
}>();

/** Shows the due-back date only for equipment rented from outside. */
const isExternalRental = ref(Boolean(props.equipmentItem?.is_external_rental));

function optionLabel(option: FormOption): string {
    return option.is_active ? option.name : `${option.name} (inactif)`;
}

/** Amounts are stored in cents and edited as decimal numbers. */
function amountValue(cents: number | null | undefined): string {
    return typeof cents === 'number' ? (cents / 100).toFixed(2) : '';
}

setLayoutProps({
    breadcrumbs: props.equipmentItem
        ? [
              { title: 'Matériel', href: EquipmentItemController.index() },
              {
                  title: props.equipmentItem.name,
                  href: EquipmentItemController.show(props.equipmentItem.id),
              },
              {
                  title: 'Modifier',
                  href: EquipmentItemController.edit(props.equipmentItem.id),
              },
          ]
        : [
              { title: 'Matériel', href: EquipmentItemController.index() },
              {
                  title: 'Nouveau matériel',
                  href: EquipmentItemController.create(),
              },
          ],
});
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader
                :title="
                    equipmentItem
                        ? 'Modifier le matériel'
                        : 'Ajouter du matériel'
                "
                description="Donnez à chaque matériel une identité unique et un état initial traçable."
            />

            <Form
                v-bind="
                    equipmentItem
                        ? {
                              action: EquipmentItemController.update.url(
                                  equipmentItem.id,
                              ),
                              method: 'post',
                          }
                        : EquipmentItemController.store.form()
                "
                v-slot="{ errors, processing }"
                enctype="multipart/form-data"
                class="admin-panel bg-card grid gap-6 rounded-xl border p-5 shadow-sm md:p-7"
            >
                <input
                    v-if="equipmentItem"
                    type="hidden"
                    name="_method"
                    value="put"
                />
                <CatalogImageField
                    input-id="image"
                    label="Image du matériel"
                    :alt="equipmentItem?.name ?? 'Aperçu du matériel'"
                    :current-url="equipmentItem?.image_url"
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
                            :default-value="equipmentItem?.asset_tag"
                            :aria-invalid="Boolean(errors.asset_tag)"
                        />
                        <InputError :message="errors.asset_tag" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="name">Nom du matériel</Label>
                        <Input
                            id="name"
                            name="name"
                            required
                            maxlength="160"
                            :default-value="equipmentItem?.name"
                            :aria-invalid="Boolean(errors.name)"
                        />
                        <InputError :message="errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="manufacturer">Fabricant</Label>
                        <Input
                            id="manufacturer"
                            name="manufacturer"
                            maxlength="120"
                            :default-value="equipmentItem?.manufacturer ?? ''"
                        />
                        <InputError :message="errors.manufacturer" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="model">Modèle</Label>
                        <Input
                            id="model"
                            name="model"
                            maxlength="120"
                            :default-value="equipmentItem?.model ?? ''"
                        />
                        <InputError :message="errors.model" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="serial_number">Numéro de série</Label>
                        <Input
                            id="serial_number"
                            name="serial_number"
                            maxlength="160"
                            :default-value="equipmentItem?.serial_number ?? ''"
                        />
                        <InputError :message="errors.serial_number" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="acquired_on">Date d’acquisition</Label>
                        <Input
                            id="acquired_on"
                            name="acquired_on"
                            type="date"
                            :max="maximumAcquisitionDate"
                            :default-value="equipmentItem?.acquired_on ?? ''"
                            :aria-invalid="Boolean(errors.acquired_on)"
                            aria-describedby="acquired_on-help"
                        />
                        <p
                            id="acquired_on-help"
                            class="text-muted-foreground text-xs"
                        >
                            Utilisée pour calculer l’âge du matériel.
                        </p>
                        <InputError :message="errors.acquired_on" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="equipment_category_id">Catégorie</Label>
                        <NativeSelect
                            id="equipment_category_id"
                            name="equipment_category_id"
                            :default-value="
                                equipmentItem?.equipment_category_id ?? ''
                            "
                            :aria-invalid="
                                Boolean(errors.equipment_category_id)
                            "
                        >
                            <option value="">Sans catégorie</option>
                            <option
                                v-for="option in categories"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ optionLabel(option) }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.equipment_category_id" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="current_location_id">
                            Emplacement actuel
                        </Label>
                        <NativeSelect
                            id="current_location_id"
                            name="current_location_id"
                            :default-value="
                                equipmentItem?.current_location_id ?? ''
                            "
                            :aria-invalid="Boolean(errors.current_location_id)"
                        >
                            <option value="">Non attribué</option>
                            <option
                                v-for="option in locations"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ optionLabel(option) }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.current_location_id" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="condition">État</Label>
                        <NativeSelect
                            id="condition"
                            name="condition"
                            required
                            :default-value="equipmentItem?.condition ?? 'good'"
                            :aria-invalid="Boolean(errors.condition)"
                        >
                            <option
                                v-for="option in conditions"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                        <p class="text-muted-foreground text-xs">
                            Un matériel inutilisable ou manquant se déclare en
                            signalant un problème, pas ici.
                        </p>
                        <InputError :message="errors.condition" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="description">
                        Description et notes d’identification
                    </Label>
                    <Textarea
                        id="description"
                        name="description"
                        rows="4"
                        maxlength="4000"
                        :default-value="equipmentItem?.description ?? ''"
                        :aria-invalid="Boolean(errors.description)"
                    />
                    <InputError :message="errors.description" />
                </div>
                <fieldset class="grid gap-5 border-t pt-6">
                    <legend class="sr-only">Location externe</legend>
                    <div>
                        <h2 class="font-semibold">Location externe</h2>
                        <p class="text-muted-foreground mt-1 text-sm">
                            Pour du matériel loué à l’extérieur le temps d’une
                            production. Une fois rendu au loueur, retirez-le du
                            service : il disparaît du catalogue et des
                            réservations, son historique est conservé.
                        </p>
                    </div>
                    <input type="hidden" name="is_external_rental" value="0" />
                    <label class="flex items-center gap-3 text-sm font-medium">
                        <input
                            v-model="isExternalRental"
                            type="checkbox"
                            name="is_external_rental"
                            value="1"
                            class="accent-kizai-jade size-4"
                        />
                        Matériel loué à l’extérieur
                    </label>
                    <div v-if="isExternalRental" class="grid gap-2 md:w-1/2">
                        <Label for="rental_due_back_on">
                            Retour au loueur prévu le
                        </Label>
                        <Input
                            id="rental_due_back_on"
                            name="rental_due_back_on"
                            type="date"
                            :default-value="
                                equipmentItem?.rental_due_back_on?.slice(
                                    0,
                                    10,
                                ) ?? ''
                            "
                            :aria-invalid="Boolean(errors.rental_due_back_on)"
                        />
                        <InputError :message="errors.rental_due_back_on" />
                    </div>
                </fieldset>
                <fieldset class="grid gap-5 border-t pt-6">
                    <legend class="sr-only">Valeur et garantie</legend>
                    <div>
                        <h2 class="font-semibold">Valeur et garantie</h2>
                        <p class="text-muted-foreground mt-1 text-sm">
                            Visibles uniquement par les responsables de la
                            station. Montants en {{ currency }}.
                        </p>
                    </div>
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="purchase_price">
                                Prix d’achat ({{ currency }})
                            </Label>
                            <Input
                                id="purchase_price"
                                name="purchase_price"
                                inputmode="decimal"
                                autocomplete="off"
                                placeholder="0.00"
                                :default-value="
                                    amountValue(
                                        equipmentItem?.purchase_price_cents,
                                    )
                                "
                                :aria-invalid="Boolean(errors.purchase_price)"
                            />
                            <InputError :message="errors.purchase_price" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="replacement_value">
                                Valeur de remplacement ({{ currency }})
                            </Label>
                            <Input
                                id="replacement_value"
                                name="replacement_value"
                                inputmode="decimal"
                                autocomplete="off"
                                placeholder="0.00"
                                :default-value="
                                    amountValue(
                                        equipmentItem?.replacement_value_cents,
                                    )
                                "
                                :aria-invalid="
                                    Boolean(errors.replacement_value)
                                "
                            />
                            <InputError :message="errors.replacement_value" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="warranty_until">
                                Garantie jusqu’au
                            </Label>
                            <Input
                                id="warranty_until"
                                name="warranty_until"
                                type="date"
                                :default-value="
                                    equipmentItem?.warranty_until?.slice(
                                        0,
                                        10,
                                    ) ?? ''
                                "
                                :aria-invalid="Boolean(errors.warranty_until)"
                            />
                            <InputError :message="errors.warranty_until" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="supplier">Fournisseur</Label>
                            <Input
                                id="supplier"
                                name="supplier"
                                maxlength="160"
                                :default-value="equipmentItem?.supplier ?? ''"
                                :aria-invalid="Boolean(errors.supplier)"
                            />
                            <InputError :message="errors.supplier" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="invoice_reference">
                                Référence de facture
                            </Label>
                            <Input
                                id="invoice_reference"
                                name="invoice_reference"
                                maxlength="120"
                                :default-value="
                                    equipmentItem?.invoice_reference ?? ''
                                "
                                :aria-invalid="
                                    Boolean(errors.invoice_reference)
                                "
                            />
                            <InputError :message="errors.invoice_reference" />
                        </div>
                    </div>
                </fieldset>
                <div
                    class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                >
                    <Button as-child variant="outline">
                        <Link
                            :href="
                                equipmentItem
                                    ? EquipmentItemController.show(
                                          equipmentItem.id,
                                      )
                                    : EquipmentItemController.index()
                            "
                        >
                            Annuler
                        </Link>
                    </Button>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" data-icon="inline-start" />
                        <Save v-else data-icon="inline-start" />
                        {{
                            equipmentItem
                                ? 'Enregistrer les modifications'
                                : 'Créer le matériel'
                        }}
                    </Button>
                </div>
            </Form>
        </main>
    </div>
</template>

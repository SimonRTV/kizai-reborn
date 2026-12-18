<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CalendarPlus, Pencil } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import MaintenancePlanController from '@/actions/App/Http/Controllers/MaintenancePlanController';
import InputError from '@/components/InputError.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import type { NamedOption, UserReference } from '@/types';

type TargetItem = {
    id: string;
    asset_tag: string;
    name: string;
    /** Odometer of the vehicle the item is the chassis of; `null` for anything that is not a vehicle. */
    odometer_km: number | null;
};

type EditablePlan = {
    id: number;
    name: string;
    equipment_item_id: string | null;
    equipment_category_id: number | null;
    interval_months: number | null;
    interval_km: number | null;
    lead_days: number;
    next_due_on: string | null;
    next_due_km: number | null;
    is_active: boolean;
    notes: string | null;
    equipment_item?: { id: string; asset_tag: string; name: string } | null;
    category?: NamedOption | null;
    odometer_km?: number | null;
    assignees?: UserReference[];
};

/**
 * Create or edit a preventive maintenance plan.
 *
 * A plan targets one equipment item or one whole category; the target of an existing plan is fixed.
 * Mileage fields only appear for the chassis of a vehicle. Pass `presetItem` to plan an entretien for a
 * given item (equipment page). The members ticked as responsible get every work order the plan opens.
 */
const props = withDefaults(
    defineProps<{
        plan?: EditablePlan | null;
        items?: TargetItem[];
        categories?: NamedOption[];
        presetItem?: TargetItem | null;
        /** Members who can be made responsible for the plan. */
        members?: UserReference[];
        triggerLabel?: string;
        size?: 'default' | 'sm';
        variant?: 'default' | 'outline' | 'ghost';
        /** The target lists are being fetched (the maintenance page loads them when the dialog opens). */
        loadingTargets?: boolean;
    }>(),
    {
        loadingTargets: false,
        plan: null,
        items: () => [],
        categories: () => [],
        presetItem: null,
        members: () => [],
        triggerLabel: undefined,
        size: 'default',
        variant: 'default',
    },
);

const emit = defineEmits<{
    /** The dialog was opened: the page may (re)load the target lists. */
    opened: [];
}>();

const open = ref(false);
const itemSearch = ref('');
const isEditing = computed(() => props.plan !== null);

function initialState() {
    const plan = props.plan;

    return {
        target: (plan
            ? plan.equipment_item_id
                ? 'item'
                : 'category'
            : 'item') as 'item' | 'category',
        equipment_item_id:
            plan?.equipment_item_id ?? props.presetItem?.id ?? '',
        equipment_category_id: (plan?.equipment_category_id ?? '') as
            number | '',
        name: plan?.name ?? '',
        interval_months: (plan?.interval_months ?? '') as number | '',
        interval_km: (plan?.interval_km ?? '') as number | '',
        lead_days: (plan?.lead_days ?? 14) as number | '',
        next_due_on: plan?.next_due_on ?? '',
        next_due_km: (plan?.next_due_km ?? '') as number | '',
        notes: plan?.notes ?? '',
        is_active: plan?.is_active ?? true,
        // Responsible people who can no longer be assigned (disabled, access revoked) have no checkbox: leave them out.
        assignee_ids: (plan?.assignees ?? [])
            .map((user) => user.id)
            .filter((id) => props.members.some((member) => member.id === id)),
    };
}

const form = useForm(initialState());

watch(open, (isOpen) => {
    if (isOpen) {
        form.defaults(initialState());
        form.reset();
        form.clearErrors();
        itemSearch.value = '';
        emit('opened');
    }
});

/** A new plan without a preset target waits for the lists of equipment and categories. */
const waitsForTargets = computed(
    () => props.loadingTargets && !isEditing.value && !props.presetItem,
);

const filteredItems = computed(() => {
    const term = itemSearch.value.trim().toLowerCase();

    if (!term) {
        return props.items;
    }

    return props.items.filter(
        (item) =>
            item.id === form.equipment_item_id ||
            `${item.asset_tag} ${item.name}`.toLowerCase().includes(term),
    );
});

/** The odometer of the targeted vehicle, or `null` when the target is not a vehicle. */
const odometer = computed<number | null>(() => {
    if (props.plan) {
        return props.plan.odometer_km ?? null;
    }

    if (form.target !== 'item') {
        return null;
    }

    if (props.presetItem) {
        return props.presetItem.odometer_km;
    }

    return (
        props.items.find((item) => item.id === form.equipment_item_id)
            ?.odometer_km ?? null
    );
});
const hasMileage = computed(() => odometer.value !== null);

const targetLabel = computed(() => {
    if (props.plan) {
        return props.plan.equipment_item
            ? `${props.plan.equipment_item.asset_tag} · ${props.plan.equipment_item.name}`
            : `Catégorie ${props.plan.category?.name ?? ''}`;
    }

    return props.presetItem
        ? `${props.presetItem.asset_tag} · ${props.presetItem.name}`
        : null;
});

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const assigneesError = computed(
    () =>
        errors.value.assignee_ids ??
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('assignee_ids.'),
        )?.[1],
);

function submit(): void {
    form.transform((data) => ({
        ...(isEditing.value
            ? {}
            : {
                  equipment_item_id:
                      data.target === 'item' ? data.equipment_item_id : null,
                  equipment_category_id:
                      data.target === 'category'
                          ? data.equipment_category_id
                          : null,
              }),
        name: data.name,
        interval_months: data.interval_months,
        interval_km: hasMileage.value ? data.interval_km : null,
        lead_days: data.lead_days,
        next_due_on: data.next_due_on,
        next_due_km: hasMileage.value ? data.next_due_km : null,
        notes: data.notes,
        is_active: data.is_active,
        assignee_ids: data.assignee_ids,
    })).submit(
        props.plan
            ? MaintenancePlanController.update(props.plan.id)
            : MaintenancePlanController.store(),
        {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
            },
        },
    );
}
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogTrigger as-child>
            <Button type="button" :variant="variant" :size="size">
                <Pencil v-if="isEditing" class="size-4" />
                <CalendarPlus v-else class="size-4" />
                {{ triggerLabel ?? (isEditing ? 'Modifier' : 'Nouveau plan') }}
            </Button>
        </AlertDialogTrigger>
        <AlertDialogContent class="sm:max-w-xl">
            <form class="grid gap-4" @submit.prevent="submit">
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        {{
                            isEditing
                                ? 'Modifier le plan d’entretien'
                                : 'Planifier un entretien'
                        }}
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        Un entretien préventif revient à intervalle régulier :
                        un ordre de travail est ouvert automatiquement à
                        l’approche de l’échéance, sans immobiliser le matériel.
                    </AlertDialogDescription>
                </AlertDialogHeader>

                <div v-if="targetLabel" class="grid gap-2">
                    <p class="bg-muted/60 rounded-lg p-3 text-sm font-medium">
                        {{ targetLabel }}
                    </p>
                    <InputError :message="errors.equipment_item_id" />
                </div>
                <div
                    v-else-if="waitsForTargets"
                    role="status"
                    class="text-muted-foreground flex min-h-11 items-center gap-2 rounded-lg border border-dashed px-3 text-sm"
                >
                    <Spinner />
                    Chargement du matériel et des catégories…
                </div>
                <template v-else>
                    <fieldset class="grid gap-2">
                        <legend class="text-sm font-medium">
                            Ce plan concerne
                        </legend>
                        <div class="mt-2 grid grid-cols-2 gap-2">
                            <label
                                class="has-checked:border-primary has-checked:bg-primary/5 flex min-h-11 cursor-pointer items-center gap-2 rounded-md border px-3 text-sm"
                            >
                                <input
                                    v-model="form.target"
                                    type="radio"
                                    value="item"
                                />
                                Un matériel
                            </label>
                            <label
                                class="has-checked:border-primary has-checked:bg-primary/5 flex min-h-11 cursor-pointer items-center gap-2 rounded-md border px-3 text-sm"
                            >
                                <input
                                    v-model="form.target"
                                    type="radio"
                                    value="category"
                                />
                                Une catégorie
                            </label>
                        </div>
                    </fieldset>
                    <div v-if="form.target === 'item'" class="grid gap-2">
                        <Label for="plan-item">Matériel ou véhicule</Label>
                        <Input
                            v-if="items.length > 12"
                            v-model="itemSearch"
                            type="search"
                            class="min-h-11"
                            placeholder="Filtrer par identifiant ou nom…"
                            aria-label="Filtrer la liste du matériel"
                            autocomplete="off"
                        />
                        <NativeSelect
                            id="plan-item"
                            v-model="form.equipment_item_id"
                            required
                            class="min-h-11"
                        >
                            <option value="" disabled>
                                Choisir un matériel
                            </option>
                            <option
                                v-for="item in filteredItems"
                                :key="item.id"
                                :value="item.id"
                            >
                                {{ item.asset_tag }} · {{ item.name }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.equipment_item_id" />
                    </div>
                    <div v-else class="grid gap-2">
                        <Label for="plan-category">Catégorie</Label>
                        <NativeSelect
                            id="plan-category"
                            v-model="form.equipment_category_id"
                            required
                            class="min-h-11"
                        >
                            <option value="" disabled>
                                Choisir une catégorie
                            </option>
                            <option
                                v-for="category in categories"
                                :key="category.id"
                                :value="category.id"
                            >
                                {{ category.name }}
                            </option>
                        </NativeSelect>
                        <p class="text-muted-foreground text-xs">
                            Chaque matériel actif de la catégorie reçoit son
                            propre ordre de travail à l’échéance.
                        </p>
                        <InputError :message="errors.equipment_category_id" />
                    </div>
                </template>

                <div class="grid gap-2">
                    <Label for="plan-name">Nom de l’entretien</Label>
                    <Input
                        id="plan-name"
                        v-model="form.name"
                        required
                        maxlength="160"
                        autocomplete="off"
                        class="min-h-11"
                        placeholder="Nettoyage du capteur, contrôle électrique, service…"
                    />
                    <InputError :message="errors.name" />
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="plan-interval-months">
                            Tous les (mois)
                        </Label>
                        <Input
                            id="plan-interval-months"
                            v-model="form.interval_months"
                            type="number"
                            inputmode="numeric"
                            min="1"
                            max="120"
                            class="min-h-11"
                            placeholder="12"
                        />
                        <InputError :message="errors.interval_months" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="plan-next-due-on">Prochaine échéance</Label>
                        <Input
                            id="plan-next-due-on"
                            v-model="form.next_due_on"
                            type="date"
                            class="min-h-11"
                        />
                        <p class="text-muted-foreground text-xs">
                            Vide : calculée à partir d’aujourd’hui.
                        </p>
                        <InputError :message="errors.next_due_on" />
                    </div>
                    <template v-if="hasMileage">
                        <div class="grid gap-2">
                            <Label for="plan-interval-km">Tous les (km)</Label>
                            <Input
                                id="plan-interval-km"
                                v-model="form.interval_km"
                                type="number"
                                inputmode="numeric"
                                min="1"
                                step="1"
                                class="min-h-11"
                                placeholder="20000"
                            />
                            <InputError :message="errors.interval_km" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="plan-next-due-km">
                                Prochain kilométrage
                            </Label>
                            <Input
                                id="plan-next-due-km"
                                v-model="form.next_due_km"
                                type="number"
                                inputmode="numeric"
                                min="0"
                                step="1"
                                class="min-h-11"
                            />
                            <p class="text-muted-foreground text-xs">
                                Compteur actuel :
                                {{ odometer?.toLocaleString('fr-CH') }} km.
                            </p>
                            <InputError :message="errors.next_due_km" />
                        </div>
                    </template>
                    <div class="grid gap-2">
                        <Label for="plan-lead-days">
                            Prévenir (jours avant)
                        </Label>
                        <Input
                            id="plan-lead-days"
                            v-model="form.lead_days"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            max="365"
                            class="min-h-11"
                        />
                        <InputError :message="errors.lead_days" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label for="plan-notes">Consignes (facultatif)</Label>
                    <textarea
                        id="plan-notes"
                        v-model="form.notes"
                        maxlength="2000"
                        rows="3"
                        class="bg-background rounded-md border px-3 py-2 text-base md:text-sm"
                        placeholder="Procédure, prestataire habituel, pièces à prévoir…"
                    ></textarea>
                    <InputError :message="errors.notes" />
                </div>

                <div v-if="members.length" class="grid gap-2">
                    <fieldset
                        class="grid max-h-48 gap-1 overflow-y-auto rounded-lg border p-2 sm:grid-cols-2"
                    >
                        <legend class="px-1 text-sm font-medium">
                            Responsables (facultatif)
                        </legend>
                        <label
                            v-for="member in members"
                            :key="member.id"
                            class="hover:bg-muted/60 flex min-h-11 items-center gap-3 rounded-md px-2 text-sm"
                        >
                            <input
                                v-model="form.assignee_ids"
                                type="checkbox"
                                :value="member.id"
                                class="accent-kizai-jade size-4"
                            />
                            {{ member.name }}
                        </label>
                    </fieldset>
                    <p class="text-muted-foreground text-xs">
                        Les ordres de travail ouverts par ce plan leur sont
                        assignés et ils sont prévenus à l’échéance.
                    </p>
                    <InputError :message="assigneesError" />
                </div>

                <label
                    v-if="isEditing"
                    class="flex min-h-11 items-center gap-3 text-sm"
                >
                    <input
                        v-model="form.is_active"
                        type="checkbox"
                        class="size-4"
                    />
                    Plan actif (ouvre ses ordres de travail à l’échéance)
                </label>

                <AlertDialogFooter>
                    <AlertDialogCancel :disabled="form.processing">
                        Annuler
                    </AlertDialogCancel>
                    <Button
                        type="submit"
                        :disabled="form.processing || waitsForTargets"
                    >
                        <Spinner v-if="form.processing" />
                        {{ isEditing ? 'Enregistrer' : 'Créer le plan' }}
                    </Button>
                </AlertDialogFooter>
            </form>
        </AlertDialogContent>
    </AlertDialog>
</template>

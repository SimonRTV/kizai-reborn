<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CheckCircle2, ChevronDown } from '@lucide/vue';
import { computed, watch } from 'vue';
import EquipmentIssueController from '@/actions/App/Http/Controllers/EquipmentIssueController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { EquipmentItem, NamedOption } from '@/types';

/**
 * Resolution form of one open issue.
 *
 * The state lives in the form, so a validation error keeps what was typed. The defaults describe the
 * usual outcome: the equipment goes back into service, usable, where it already is. The vendor and
 * the final cost start from what the follow-up already recorded.
 *
 * A lost item (« missing » incident) reads its outcomes as found or lost: lost equipment leaves the inventory
 * and may be marked replaced, optionally naming the replacement by its asset tag.
 */
const props = defineProps<{
    issue: {
        id: number;
        type: string;
        vendor?: string | null;
        cost_cents?: number | null;
        equipment_item: Pick<
            EquipmentItem,
            'condition' | 'custody_status' | 'current_location_id'
        >;
    };
    locations: NamedOption[];
    conditions: Array<{ value: string; label: string }>;
    lifecycleStatuses: string[];
}>();

/** Conditions an item going back into service cannot keep. */
const outOfServiceConditions = ['missing', 'unusable'];

const isLoss = computed(() => props.issue.type === 'missing');
const lifecycleLabels = computed<Record<string, string>>(() =>
    isLoss.value
        ? {
              active: 'Retrouvé : remettre en service',
              retired: 'Perdu : retirer de l’inventaire',
          }
        : {
              active: 'Remettre en service',
              retired: 'Retirer du service',
          },
);

function usableCondition(): string {
    return outOfServiceConditions.includes(props.issue.equipment_item.condition)
        ? 'good'
        : props.issue.equipment_item.condition;
}

const form = useForm({
    condition: usableCondition(),
    lifecycle_status: props.lifecycleStatuses.includes('active')
        ? 'active'
        : (props.lifecycleStatuses[0] ?? 'active'),
    location_id: (props.issue.equipment_item.current_location_id ?? '') as
        | number
        | '',
    resolution_notes: '',
    vendor: props.issue.vendor ?? '',
    is_replaced: false,
    replacement_asset_tag: '',
    cost:
        typeof props.issue.cost_cents === 'number'
            ? (props.issue.cost_cents / 100).toFixed(2)
            : '',
});

const returnsToService = computed(() => form.lifecycle_status === 'active');
const recordsLoss = computed(() => isLoss.value && !returnsToService.value);
const isCheckedOut = computed(
    () => props.issue.equipment_item.custody_status === 'checked_out',
);
const availableConditions = computed(() =>
    returnsToService.value
        ? props.conditions.filter(
              (condition) => !outOfServiceConditions.includes(condition.value),
          )
        : props.conditions,
);

watch(returnsToService, (active) => {
    form.condition = active
        ? usableCondition()
        : props.issue.equipment_item.condition;
});

const errorMessage = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;

    return (
        errors.issue ??
        errors.resolution_notes ??
        errors.lifecycle_status ??
        errors.condition ??
        errors.location_id ??
        errors.is_replaced ??
        errors.replacement_asset_tag ??
        errors.vendor ??
        errors.cost
    );
});

function submit(): void {
    form.transform((data) =>
        recordsLoss.value && data.is_replaced
            ? data
            : { ...data, is_replaced: false, replacement_asset_tag: '' },
    ).submit(EquipmentIssueController.update(props.issue), {
        preserveScroll: true,
    });
}
</script>

<template>
    <form
        class="mt-5 grid grid-cols-1 items-start gap-4 border-t pt-5 md:grid-cols-4"
        @submit.prevent="submit"
    >
        <div class="grid gap-2">
            <Label :for="`issue-${issue.id}-lifecycle`">Résolution</Label>
            <div class="relative self-start">
                <select
                    :id="`issue-${issue.id}-lifecycle`"
                    v-model="form.lifecycle_status"
                    class="bg-background block w-full appearance-none rounded-md border py-2 pr-10 pl-3 text-sm forced-colors:appearance-auto"
                >
                    <option
                        v-for="lifecycle in lifecycleStatuses"
                        :key="lifecycle"
                        :value="lifecycle"
                    >
                        {{ lifecycleLabels[lifecycle] ?? lifecycle }}
                    </option>
                </select>
                <ChevronDown
                    aria-hidden="true"
                    data-test="issue-select-chevron"
                    class="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 forced-colors:hidden"
                />
            </div>
        </div>
        <div class="grid gap-2">
            <Label :for="`issue-${issue.id}-condition`">État résultant</Label>
            <div class="relative self-start">
                <select
                    :id="`issue-${issue.id}-condition`"
                    v-model="form.condition"
                    class="bg-background block w-full appearance-none rounded-md border py-2 pr-10 pl-3 text-sm forced-colors:appearance-auto"
                >
                    <option
                        v-for="condition in availableConditions"
                        :key="condition.value"
                        :value="condition.value"
                    >
                        {{ condition.label }}
                    </option>
                </select>
                <ChevronDown
                    aria-hidden="true"
                    data-test="issue-select-chevron"
                    class="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 forced-colors:hidden"
                />
            </div>
        </div>
        <div class="grid gap-2">
            <Label :for="`issue-${issue.id}-location`">
                {{
                    returnsToService
                        ? 'Emplacement de rangement'
                        : 'Emplacement (facultatif)'
                }}
            </Label>
            <p
                v-if="isCheckedOut"
                :id="`issue-${issue.id}-location`"
                class="text-muted-foreground text-sm"
            >
                Matériel actuellement sorti : son emplacement sera enregistré à
                son retour.
            </p>
            <div v-else class="relative self-start">
                <select
                    :id="`issue-${issue.id}-location`"
                    v-model="form.location_id"
                    :required="returnsToService"
                    class="bg-background block w-full appearance-none rounded-md border py-2 pr-10 pl-3 text-sm forced-colors:appearance-auto"
                >
                    <option value="" :disabled="returnsToService">
                        {{
                            returnsToService
                                ? 'Choisir un emplacement'
                                : 'Aucun emplacement'
                        }}
                    </option>
                    <option
                        v-for="location in locations"
                        :key="location.id"
                        :value="location.id"
                    >
                        {{ location.name }}
                    </option>
                </select>
                <ChevronDown
                    aria-hidden="true"
                    data-test="issue-select-chevron"
                    class="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 forced-colors:hidden"
                />
            </div>
        </div>
        <div v-if="recordsLoss" class="grid gap-2 md:col-span-2">
            <label class="flex items-center gap-2 text-sm font-medium">
                <input
                    v-model="form.is_replaced"
                    type="checkbox"
                    class="accent-kizai-jade size-4"
                />
                Le matériel perdu a été remplacé
            </label>
            <template v-if="form.is_replaced">
                <Label :for="`issue-${issue.id}-replacement`"
                    >N° d’inventaire du remplaçant (facultatif)</Label
                >
                <Input
                    :id="`issue-${issue.id}-replacement`"
                    v-model="form.replacement_asset_tag"
                    maxlength="255"
                    autocomplete="off"
                    placeholder="CAM-042"
                />
            </template>
        </div>
        <div class="grid gap-2">
            <Label :for="`issue-${issue.id}-notes`">Note de résolution</Label>
            <textarea
                :id="`issue-${issue.id}-notes`"
                v-model="form.resolution_notes"
                required
                maxlength="4000"
                rows="2"
                class="bg-background rounded-md border px-3 py-2 text-sm"
            ></textarea>
        </div>
        <div class="grid gap-2">
            <Label :for="`issue-${issue.id}-vendor`"
                >Prestataire (facultatif)</Label
            >
            <Input
                :id="`issue-${issue.id}-vendor`"
                v-model="form.vendor"
                maxlength="160"
                autocomplete="off"
            />
        </div>
        <div class="grid gap-2">
            <Label :for="`issue-${issue.id}-cost`"
                >Coût final (facultatif)</Label
            >
            <Input
                :id="`issue-${issue.id}-cost`"
                v-model="form.cost"
                inputmode="decimal"
                placeholder="0.00"
                autocomplete="off"
            />
        </div>
        <div class="grid gap-2 self-end md:col-span-2 md:justify-items-end">
            <InputError :message="errorMessage" />
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                <CheckCircle2 v-else class="size-4" />Résoudre l’incident
            </Button>
        </div>
    </form>
</template>

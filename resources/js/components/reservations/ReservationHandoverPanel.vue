<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { AlertTriangle, ClipboardCheck, ShieldCheck } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import ReservationCheckoutController from '@/actions/App/Http/Controllers/ReservationCheckoutController';
import ConditionSelect from '@/components/checkouts/ConditionSelect.vue';
import { custodyItemError } from '@/components/checkouts/custodyErrors';
import EvidencePhotoInput from '@/components/checkouts/EvidencePhotoInput.vue';
import { needsEvidencePhoto } from '@/components/checkouts/evidencePhotos';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import OdometerInput from '@/components/vehicles/OdometerInput.vue';
import type {
    EquipmentCondition,
    LocationOption,
    ReservationDetail,
    ReservationItem,
} from '@/types';

/**
 * Handover of reserved lines: condition, note (optional when the condition is good) and evidence per selected line.
 *
 * As on the server, a photo is only required when the observed condition differs from the recorded one
 * (never for a missing item), damaged-but-usable equipment must be acknowledged, and an unusable or
 * missing item is released instead of handed over (the note is kept as the reason).
 *
 * A van's fitted item that cannot leave now (maintenance, missing…) is listed apart, without inputs: when the
 * rest of its van is handed over, the server records it as not issued with the reason shown here.
 *
 * Unchecked lines have their inputs disabled, so the browser leaves them out of the multipart submission.
 * The observed conditions are held in state keyed by line id so re-renders of the form never revert them.
 */
const props = defineProps<{
    reservation: ReservationDetail;
    locations: LocationOption[];
    timezone: string;
}>();

const reservedItems = computed(() =>
    props.reservation.items.filter(
        (item) => item.status === 'reserved' && !item.left_behind_reason,
    ),
);
const selected = reactive<Record<number, boolean>>({});
const conditions = reactive<Record<number, EquipmentCondition>>({});
/**
 * A van's fitted line that cannot leave now stays at the depot: the server records it as not issued, but only
 * when the rest of its van is handed over (one of its lines is ticked).
 */
const leftBehindItems = computed(() =>
    props.reservation.items.filter(
        (item) =>
            item.status === 'reserved' &&
            item.left_behind_reason &&
            reservedItems.value.some(
                (line) =>
                    selected[line.id] &&
                    line.source_kit_id !== null &&
                    line.source_kit_id === item.source_kit_id,
            ),
    ),
);

/** Seed the defaults of lines that appear; lines already being filled in keep the user's choices. */
watch(
    reservedItems,
    (items) => {
        for (const item of items) {
            if (item.id in selected) {
                continue;
            }

            selected[item.id] = true;
            conditions[item.id] = item.equipment_item.condition;
        }
    },
    { immediate: true },
);
/**
 * An early pickup is allowed when no other approved booking needs the equipment in the meantime (the server
 * checks it); the panel only warns so the gear of a later booking is not taken out by mistake.
 */
const startsLater = computed(
    () => new Date(props.reservation.starts_at).getTime() > Date.now(),
);
const startsAtLabel = computed(() =>
    new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(props.reservation.starts_at)),
);
const selectedCount = computed(
    () => reservedItems.value.filter((item) => selected[item.id]).length,
);

/**
 * Ticks or unticks a line; the lines of an indivisible kit (a van's fitted loadout) follow together,
 * as the server refuses to hand over only part of such a kit.
 */
function toggle(item: ReservationItem, isSelected: boolean): void {
    const kit = item.source_kit;
    const lines = kit?.is_indivisible
        ? reservedItems.value.filter((line) => line.source_kit_id === kit.id)
        : [item];

    for (const line of lines) {
        selected[line.id] = isSelected;
    }
}
</script>

<template>
    <section
        class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
        aria-labelledby="handover-title"
    >
        <div class="flex items-center gap-3">
            <ClipboardCheck class="text-primary size-5" aria-hidden="true" />
            <div>
                <h2 id="handover-title" class="font-semibold">
                    Remettre le matériel
                </h2>
                <p class="text-muted-foreground text-xs">
                    Enregistrez l’état de chaque ligne sélectionnée. Une photo
                    n’est demandée que si l’état constaté diffère de l’état
                    enregistré.
                </p>
            </div>
        </div>
        <Form
            v-bind="ReservationCheckoutController.form(reservation.id)"
            #default="{ errors, processing }"
            :options="{ preserveScroll: true }"
            class="mt-5 grid gap-4"
        >
            <div
                v-if="startsLater"
                class="border-kizai-mustard/50 bg-kizai-pale-mustard/15 flex items-start gap-2 rounded-lg border p-4 text-sm"
                role="status"
            >
                <AlertTriangle
                    class="text-kizai-mustard mt-0.5 size-4 shrink-0"
                    aria-hidden="true"
                />
                <p>
                    Sortie anticipée : cette réservation ne commence que le
                    <strong>{{ startsAtLabel }}</strong
                    >. Vérifiez qu’il s’agit bien du matériel de cette
                    réservation.
                </p>
            </div>
            <div
                v-if="leftBehindItems.length"
                class="border-kizai-mustard/50 bg-kizai-pale-mustard/15 grid gap-2 rounded-lg border p-4 text-sm"
                role="status"
            >
                <p class="flex items-center gap-2 font-medium">
                    <AlertTriangle
                        class="text-kizai-mustard size-4 shrink-0"
                        aria-hidden="true"
                    />
                    Reste au dépôt, le véhicule part sans :
                </p>
                <ul class="grid gap-1">
                    <li
                        v-for="item in leftBehindItems"
                        :key="item.id"
                        class="min-w-0 wrap-anywhere"
                    >
                        <span class="text-primary font-mono text-xs">{{
                            item.equipment_item.asset_tag
                        }}</span>
                        · {{ item.equipment_item.name }} —
                        {{ item.left_behind_label ?? item.left_behind_reason }}
                    </li>
                </ul>
            </div>
            <article
                v-for="item in reservedItems"
                :key="item.id"
                class="grid min-w-0 gap-4 rounded-lg border p-4"
                :class="{ 'opacity-60': !selected[item.id] }"
            >
                <label class="flex items-center gap-3 font-medium">
                    <input
                        :checked="selected[item.id]"
                        type="checkbox"
                        class="accent-kizai-jade size-4"
                        @change="
                            toggle(
                                item,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span class="min-w-0">
                        <span class="text-primary font-mono text-xs">{{
                            item.equipment_item.asset_tag
                        }}</span>
                        · {{ item.equipment_item.name }}
                    </span>
                </label>
                <input
                    :disabled="!selected[item.id]"
                    type="hidden"
                    :name="`items[${item.id}][reservation_item_id]`"
                    :value="item.id"
                />
                <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                    <ConditionSelect
                        :id="`handover-${item.id}-condition`"
                        :name="`items[${item.id}][condition]`"
                        v-model="conditions[item.id]"
                        label="État constaté"
                        :disabled="!selected[item.id]"
                    />
                    <div class="grid min-w-0 gap-2 md:col-span-2">
                        <label
                            :for="`handover-${item.id}-notes`"
                            class="text-sm font-medium"
                            >{{
                                conditions[item.id] === 'good'
                                    ? 'Note de remise (facultative)'
                                    : 'Note de remise obligatoire'
                            }}</label
                        >
                        <Input
                            :id="`handover-${item.id}-notes`"
                            :disabled="!selected[item.id]"
                            :name="`items[${item.id}][notes]`"
                            :required="conditions[item.id] !== 'good'"
                            maxlength="2000"
                            placeholder="Accessoires vérifiés, usure visible, confirmation…"
                        />
                    </div>
                </div>
                <p
                    v-if="
                        selected[item.id] &&
                        ['unusable', 'missing'].includes(conditions[item.id])
                    "
                    class="text-kizai-terracotta text-xs"
                >
                    Cet élément ne sera pas remis : la ligne est libérée et la
                    note en devient le motif.
                </p>
                <OdometerInput
                    v-if="item.equipment_item.vehicle"
                    :id="`handover-${item.id}-odometer`"
                    :name="`items[${item.id}][odometer_km]`"
                    label="Kilométrage au départ"
                    :plate="item.equipment_item.vehicle.plate"
                    :last-reading="item.equipment_item.vehicle.odometer_km"
                    :disabled="!selected[item.id]"
                />
                <EvidencePhotoInput
                    :id="`handover-${item.id}-photos`"
                    :name="`items[${item.id}][photos][]`"
                    :disabled="!selected[item.id]"
                    :required="
                        needsEvidencePhoto(
                            conditions[item.id],
                            item.equipment_item.condition,
                        )
                    "
                />
                <label
                    class="bg-muted/50 flex items-start gap-2 rounded-lg p-3 text-xs"
                >
                    <input
                        type="hidden"
                        :name="`items[${item.id}][damage_acknowledged]`"
                        value="0"
                        :disabled="!selected[item.id]"
                    />
                    <input
                        type="checkbox"
                        :name="`items[${item.id}][damage_acknowledged]`"
                        value="1"
                        :disabled="!selected[item.id]"
                        :required="
                            selected[item.id] &&
                            conditions[item.id] === 'damaged_usable'
                        "
                        class="accent-kizai-jade mt-0.5"
                    />
                    Je reconnais tout dommage utilisable enregistré avant de
                    prendre le matériel sous ma garde.
                </label>
                <InputError
                    :message="
                        custodyItemError(errors, item.id, [
                            'reservation_item_id',
                            'condition',
                            'notes',
                            'photos',
                            'damage_acknowledged',
                            'odometer_km',
                        ])
                    "
                />
            </article>
            <InputError :message="errors.items ?? errors.reservation" />
            <Button
                type="submit"
                class="justify-self-start"
                :disabled="processing || selectedCount === 0"
            >
                <Spinner v-if="processing" />
                <ShieldCheck v-else class="size-4" />Enregistrer la sortie
            </Button>
        </Form>
    </section>
</template>

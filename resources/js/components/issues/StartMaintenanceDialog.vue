<script setup lang="ts">
import { Form, useHttp, usePage } from '@inertiajs/vue3';
import { AlertTriangle, Wrench } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import EquipmentMaintenanceController from '@/actions/App/Http/Controllers/EquipmentMaintenanceController';
import EquipmentMaintenanceImpactController from '@/actions/App/Http/Controllers/EquipmentMaintenanceImpactController';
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
import { Spinner } from '@/components/ui/spinner';

type ImpactedReservation = {
    id: number;
    title: string;
    status: string;
    starts_at: string;
    ends_at: string;
    responsible_user: { id: number; name: string } | null;
};

/**
 * "Mettre en maintenance" button and confirmation dialog of the equipment page.
 * Only rendered for equipment that is active and available on site.
 *
 * Opening the dialog loads the upcoming reservations that still expect the item, so the manager
 * sees who is affected before confirming; their crews are notified once the maintenance starts.
 */
const props = withDefaults(
    defineProps<{
        equipmentItem: {
            id: string;
            asset_tag: string;
            name: string;
            custody_status: string;
            lifecycle_status: string;
        };
        /** Work to do proposed in the form, e.g. the name of the preventive plan that is due. */
        defaultDescription?: string;
        /**
         * The open work order the maintenance completes (a preventive row of the maintenance page);
         * without it the server uses the oldest open incident of the item (never a preventive order).
         */
        issueId?: number | null;
        /** Trigger label; the maintenance page uses « Démarrer la maintenance ». */
        label?: string;
        size?: 'default' | 'sm';
    }>(),
    {
        defaultDescription: '',
        issueId: null,
        label: 'Mettre en maintenance',
        size: 'default',
    },
);

const page = usePage();
const open = ref(false);
const impactedReservations = ref<ImpactedReservation[]>([]);
const impactHttp = useHttp<
    Record<string, never>,
    { reservations: ImpactedReservation[] }
>({});

const timezone = computed(
    () => page.props.auth.activeStation?.timezone ?? undefined,
);
const today = computed(() =>
    new Intl.DateTimeFormat('en-CA', { timeZone: timezone.value }).format(
        new Date(),
    ),
);

function formatPeriod(reservation: ImpactedReservation): string {
    const formatter = new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: timezone.value,
    });

    return `${formatter.format(new Date(reservation.starts_at))} → ${formatter.format(new Date(reservation.ends_at))}`;
}

async function loadImpact(): Promise<void> {
    impactedReservations.value = [];

    try {
        const response = await impactHttp.get(
            EquipmentMaintenanceImpactController.url(props.equipmentItem),
            {
                headers: { Accept: 'application/json' },
                onHttpException: () => false,
                onNetworkError: () => false,
            },
        );

        impactedReservations.value = response.reservations;
    } catch {
        // The warning is a convenience: the server notifies the crews whatever the dialog showed.
        impactedReservations.value = [];
    }
}

watch(open, (isOpen) => {
    if (isOpen) {
        void loadImpact();
    }
});
</script>

<template>
    <div
        v-if="
            equipmentItem.lifecycle_status === 'active' &&
            equipmentItem.custody_status === 'available'
        "
        class="contents"
    >
        <AlertDialog v-model:open="open">
            <AlertDialogTrigger as-child>
                <Button
                    type="button"
                    variant="outline"
                    :size="size"
                    class="min-h-11 sm:min-h-9"
                >
                    <Wrench class="size-4" />{{ label }}
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent class="max-h-[90vh] overflow-y-auto">
                <Form
                    v-bind="EquipmentMaintenanceController.form(equipmentItem)"
                    #default="{ errors, processing }"
                    class="grid gap-4"
                    reset-on-success
                    @success="open = false"
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            Mettre ce matériel en maintenance ?
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {{ equipmentItem.name }} deviendra immédiatement
                            indisponible à la réservation et à la sortie.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <input
                        v-if="issueId !== null"
                        type="hidden"
                        name="issue_id"
                        :value="issueId"
                    />
                    <div
                        v-if="impactedReservations.length"
                        class="border-kizai-terracotta/30 bg-kizai-terracotta/5 grid gap-2 rounded-lg border p-3 text-sm"
                        role="alert"
                    >
                        <p class="flex items-start gap-2 font-medium">
                            <AlertTriangle
                                class="text-kizai-terracotta mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            {{
                                impactedReservations.length === 1
                                    ? 'Une réservation à venir compte sur ce matériel.'
                                    : `${impactedReservations.length} réservations à venir comptent sur ce matériel.`
                            }}
                        </p>
                        <ul class="grid gap-1">
                            <li
                                v-for="reservation in impactedReservations"
                                :key="reservation.id"
                                class="text-muted-foreground text-xs"
                            >
                                <strong class="text-foreground">{{
                                    reservation.title
                                }}</strong>
                                · {{ formatPeriod(reservation) }}
                                <span v-if="reservation.responsible_user">
                                    ·
                                    {{ reservation.responsible_user.name }}
                                </span>
                            </li>
                        </ul>
                        <p class="text-muted-foreground text-xs">
                            Leurs responsables seront prévenus pour adapter la
                            réservation.
                        </p>
                    </div>
                    <p
                        v-else-if="impactHttp.processing"
                        class="text-muted-foreground flex items-center gap-2 text-xs"
                        role="status"
                    >
                        <Spinner />Vérification des réservations à venir…
                    </p>
                    <div class="grid gap-2">
                        <Label
                            :for="`maintenance-description-${equipmentItem.id}`"
                        >
                            Travail à effectuer
                        </Label>
                        <textarea
                            :id="`maintenance-description-${equipmentItem.id}`"
                            name="description"
                            required
                            maxlength="4000"
                            rows="4"
                            class="bg-background rounded-md border px-3 py-2 text-sm"
                            placeholder="Décrivez la maintenance, le diagnostic ou les pièces à remplacer…"
                            v-text="defaultDescription"
                        ></textarea>
                        <InputError
                            :message="
                                errors.description ??
                                errors.equipment ??
                                errors.issue_id
                            "
                        />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label
                                :for="`maintenance-expected-${equipmentItem.id}`"
                            >
                                Retour prévu (facultatif)
                            </Label>
                            <Input
                                :id="`maintenance-expected-${equipmentItem.id}`"
                                name="expected_back_on"
                                type="date"
                                :min="today"
                            />
                            <InputError :message="errors.expected_back_on" />
                        </div>
                        <div class="grid gap-2">
                            <Label
                                :for="`maintenance-vendor-${equipmentItem.id}`"
                            >
                                Prestataire (facultatif)
                            </Label>
                            <Input
                                :id="`maintenance-vendor-${equipmentItem.id}`"
                                name="vendor"
                                maxlength="160"
                                autocomplete="off"
                                placeholder="Atelier, réparateur…"
                            />
                            <InputError :message="errors.vendor" />
                        </div>
                    </div>
                    <AlertDialogFooter>
                        <AlertDialogCancel :disabled="processing">
                            Annuler
                        </AlertDialogCancel>
                        <Button type="submit" :disabled="processing">
                            <Spinner v-if="processing" />
                            <Wrench v-else class="size-4" />Démarrer la
                            maintenance
                        </Button>
                    </AlertDialogFooter>
                </Form>
            </AlertDialogContent>
        </AlertDialog>
    </div>
</template>

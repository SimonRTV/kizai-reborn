<script setup lang="ts">
import { Link, router, setLayoutProps, useHttp } from '@inertiajs/vue3';
import {
    CheckCircle2,
    CloudOff,
    PackageCheck,
    RefreshCw,
    RotateCcw,
    Search,
    Trash2,
    Truck,
} from '@lucide/vue';
import { computed, ref, watch, watchEffect } from 'vue';
import {
    index as reservationsIndex,
    show as reservationShow,
} from '@/actions/App/Http/Controllers/ReservationController';
import {
    destroy as resetPacking,
    show as packingShow,
    store as storeScan,
} from '@/actions/App/Http/Controllers/ReservationPackingController';
import { ConfirmationAction, PageHeader } from '@/components/application';
import CatalogImage from '@/components/material/CatalogImage.vue';
import PwaInstallButton from '@/components/PwaInstallButton.vue';
import MobileQrScanner from '@/components/scanning/MobileQrScanner.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOfflineScanQueue } from '@/composables/useOfflineScanQueue';
import type { Reservation, ReservationItem } from '@/types';

type PackingProgress = {
    items: Array<{
        id: number;
        equipment_item_id: string;
        prepared_at: string | null;
        prepared_by: { id: number; name: string } | null;
    }>;
    prepared_count: number;
    remaining_count: number;
};

const props = defineProps<{
    reservation: Reservation;
    timezone: string;
}>();

watchEffect(() => {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Réservations', href: reservationsIndex() },
            {
                title: props.reservation.title,
                href: reservationShow(props.reservation),
            },
            { title: 'Préparation', href: packingShow(props.reservation) },
        ],
    });
});

function copyItems(reservation: Reservation): ReservationItem[] {
    return reservation.items.map((item) => ({
        ...item,
        prepared_by: item.prepared_by ? { ...item.prepared_by } : null,
    }));
}

const items = ref<ReservationItem[]>(copyItems(props.reservation));

/** Server responses (for example after a reset) replace the local progress. */
watch(
    () => props.reservation,
    (reservation) => {
        items.value = copyItems(reservation);
    },
);

const manualCode = ref('');
const message = ref<string | null>(null);
const scanError = ref<string | null>(null);
const resetOpen = ref(false);
const resetting = ref(false);
const scanHttp = useHttp<{ code: string }, PackingProgress>({ code: '' });
const preparedCount = computed(
    () => items.value.filter((item) => item.prepared_at).length,
);
const remainingCount = computed(() => items.value.length - preparedCount.value);
const progressPercent = computed(() =>
    items.value.length
        ? Math.round((preparedCount.value / items.value.length) * 100)
        : 100,
);

const scanFailedMessage = 'Ce scan n’a pas pu être enregistré.';

/** A scan the server answered and refused (unknown code, material of another reservation…). */
class ScanRejectedError extends Error {}

let lastSubmission: Promise<unknown> = Promise.resolve();

async function sendCode(code: string): Promise<void> {
    scanHttp.code = code;
    scanHttp.clearErrors();
    const response = (await scanHttp.submit(storeScan(props.reservation))) as
        | PackingProgress
        | undefined;

    // A validation error resolves without a payload and fills `scanHttp.errors`. The reason is read here,
    // before the next queued scan starts and replaces the errors of the shared request state.
    if (!response) {
        const errors = scanHttp.errors as Record<string, string | undefined>;

        throw new ScanRejectedError(
            errors.code ?? errors.reservation ?? scanFailedMessage,
        );
    }

    for (const progressItem of response.items) {
        const item = items.value.find(
            (candidate) => candidate.id === progressItem.id,
        );

        if (item) {
            item.prepared_at = progressItem.prepared_at;
            item.prepared_by = progressItem.prepared_by;
        }
    }
}

/**
 * Scans are sent one at a time: continuous scanning and the offline replay share a single request state,
 * and a second submission would otherwise cancel the one in flight.
 */
function submitCode(code: string): Promise<void> {
    const submission = lastSubmission.then(() => sendCode(code));
    lastSubmission = submission.catch(() => undefined);

    return submission;
}

const queue = useOfflineScanQueue(
    `packing:${props.reservation.id}`,
    submitCode,
);
const scanFeedback = computed(() => {
    if (scanError.value) {
        return { tone: 'error' as const, message: scanError.value };
    }

    return message.value
        ? { tone: 'success' as const, message: message.value }
        : null;
});

async function recordCode(code: string): Promise<void> {
    const normalized = code.trim();

    if (!normalized) {
        scanError.value = 'Saisissez ou scannez un code.';

        return;
    }

    scanError.value = null;
    message.value = null;

    try {
        const result = await queue.stageOrSubmit(normalized);
        manualCode.value = '';
        message.value =
            result === 'staged'
                ? 'Scan conservé sur cet appareil. Il sera vérifié au retour du réseau.'
                : 'Matériel ajouté à la préparation.';
    } catch (error) {
        scanError.value =
            error instanceof ScanRejectedError
                ? error.message
                : scanFailedMessage;
    }
}

function resetPreparation(): void {
    router.delete(resetPacking(props.reservation), {
        preserveScroll: true,
        onStart: () => {
            resetting.value = true;
        },
        onSuccess: () => {
            resetOpen.value = false;
            message.value = null;
            scanError.value = null;
        },
        onError: (errors) => {
            resetOpen.value = false;
            message.value = null;
            scanError.value =
                errors.reservation ??
                'La préparation n’a pas pu être réinitialisée.';
        },
        onFinish: () => {
            resetting.value = false;
        },
    });
}

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}
</script>

<template>
    <div
        class="admin-page mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 p-4 pb-28 md:p-8 md:pb-12"
    >
        <PageHeader
            :title="
                reservation.vehicle
                    ? `Charger ${reservation.vehicle.plate} · ${reservation.title}`
                    : `Préparer ${reservation.title}`
            "
            :description="`${formatDate(reservation.starts_at)} · ${reservation.responsible_user?.name ?? 'Non attribué'}`"
        >
            <template #meta>
                <span
                    class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                >
                    {{
                        reservation.vehicle
                            ? 'Contrôle du chargement'
                            : 'Remise mobile'
                    }}
                </span>
                <p
                    v-if="reservation.vehicle"
                    class="border-primary/20 bg-primary/5 mt-2 flex items-start gap-2 rounded-lg border p-3 text-sm"
                >
                    <Truck
                        class="text-primary mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        Le matériel voyage dans le véhicule
                        <strong
                            >{{
                                reservation.vehicle.equipment_item?.name ??
                                'Véhicule'
                            }}
                            · {{ reservation.vehicle.plate }}</strong
                        >. Scannez chaque élément au moment de le charger : la
                        dotation fixe et le matériel en plus forment une seule
                        liste.
                    </span>
                </p>
            </template>
            <template #actions>
                <PwaInstallButton />
            </template>
        </PageHeader>

        <section class="bg-card grid gap-4 rounded-2xl border p-5 shadow-sm">
            <div class="flex items-end justify-between gap-4">
                <div>
                    <p class="text-sm font-medium">
                        {{ preparedCount }} sur {{ items.length }} préparés
                    </p>
                    <p class="text-muted-foreground text-xs">
                        {{ remainingCount }} éléments restent à scanner
                    </p>
                </div>
                <strong class="text-primary text-2xl"
                    >{{ progressPercent }} %</strong
                >
            </div>
            <div class="bg-muted h-2 overflow-hidden rounded-full">
                <div
                    class="bg-primary h-full rounded-full transition-all"
                    :style="{ width: `${progressPercent}%` }"
                ></div>
            </div>
        </section>

        <section
            class="bg-card grid gap-4 rounded-2xl border p-4 shadow-sm sm:p-5"
        >
            <MobileQrScanner
                continuous
                :feedback="scanFeedback"
                @decoded="recordCode"
            />
            <form
                class="grid grid-cols-1 gap-3 border-t pt-4 sm:grid-cols-[1fr_auto]"
                @submit.prevent="recordCode(manualCode)"
            >
                <label class="relative">
                    <span class="sr-only">Identifiant du matériel ou kit</span>
                    <Search
                        class="text-muted-foreground absolute top-3.5 left-3 size-4"
                    />
                    <Input
                        v-model="manualCode"
                        class="min-h-11 pl-9"
                        placeholder="Identifiant du matériel ou du kit"
                        autocomplete="off"
                    />
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    class="min-h-11"
                    :disabled="scanHttp.processing"
                >
                    <Spinner v-if="scanHttp.processing" />Enregistrer le scan
                </Button>
            </form>
            <p v-if="message" role="status" class="text-primary text-sm">
                {{ message }}
            </p>
            <p v-if="scanError" role="alert" class="text-destructive text-sm">
                {{ scanError }}
            </p>
        </section>

        <section
            v-if="queue.pendingCodes.value.length"
            class="border-kizai-mustard/30 bg-kizai-mustard/5 grid gap-3 rounded-2xl border p-5"
        >
            <div class="flex items-start gap-3">
                <CloudOff
                    class="text-kizai-mustard mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div class="flex-1">
                    <h2 class="font-semibold">
                        {{ queue.pendingCodes.value.length }} scan(s) en attente
                        de synchronisation
                    </h2>
                    <p class="text-muted-foreground text-xs">
                        Ils restent sur cet appareil et ne compteront comme
                        préparés qu’après validation par le serveur.
                    </p>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    class="min-h-11"
                    :disabled="queue.syncing.value"
                    @click="queue.syncNow"
                >
                    <Spinner v-if="queue.syncing.value" />
                    <RefreshCw v-else class="size-4" />
                    {{
                        queue.syncing.value
                            ? 'Synchronisation…'
                            : 'Synchroniser'
                    }}
                </Button>
            </div>
            <div
                v-for="(code, index) in queue.pendingCodes.value"
                :key="`${code}-${index}`"
                class="bg-background flex items-center justify-between rounded-lg p-2 text-xs"
            >
                <span class="truncate font-mono">{{ code }}</span>
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    @click="queue.removePending(index)"
                >
                    <Trash2 class="size-4" />
                    <span class="sr-only">Retirer le scan en attente</span>
                </Button>
            </div>
            <p
                v-if="queue.syncError.value"
                role="alert"
                class="text-destructive text-sm"
            >
                {{ queue.syncError.value }}
            </p>
        </section>

        <section class="bg-card overflow-hidden rounded-2xl border shadow-sm">
            <div class="border-b p-5">
                <h2 class="font-semibold">Liste de préparation</h2>
                <p class="text-muted-foreground mt-1 text-xs">
                    Les scans hors ligne n’apparaissent ici qu’une fois validés.
                </p>
            </div>
            <div class="divide-y">
                <article
                    v-for="item in items"
                    :key="item.id"
                    class="flex items-center gap-3 p-4"
                    :class="{ 'bg-primary/5': item.prepared_at }"
                >
                    <CatalogImage
                        :src="item.equipment_item.image_url"
                        :alt="item.equipment_item.name"
                        class="size-12 rounded-lg border"
                    />
                    <div class="min-w-0 flex-1">
                        <p class="text-primary font-mono text-xs font-semibold">
                            {{ item.equipment_item.asset_tag }}
                        </p>
                        <h3 class="truncate font-medium">
                            {{ item.equipment_item.name }}
                        </h3>
                        <p class="text-muted-foreground text-xs">
                            {{
                                item.equipment_item.current_location?.name ??
                                'Aucun emplacement'
                            }}
                            <span v-if="item.source_kit_name">
                                · {{ item.source_kit_name }}</span
                            >
                        </p>
                    </div>
                    <div
                        v-if="item.prepared_at"
                        class="text-primary flex shrink-0 items-center gap-2 text-xs"
                    >
                        <CheckCircle2 class="size-5" />
                        <span class="hidden sm:inline"
                            >Préparé par {{ item.prepared_by?.name }}</span
                        >
                    </div>
                    <span v-else class="text-muted-foreground text-xs"
                        >À scanner</span
                    >
                </article>
            </div>
        </section>

        <div class="flex flex-col justify-between gap-3 sm:flex-row">
            <ConfirmationAction
                v-if="preparedCount"
                v-model:open="resetOpen"
                title="Réinitialiser la préparation ?"
                description="Les validations de scan seront retirées et l’opération sera inscrite au registre."
                confirm-label="Réinitialiser"
                pending-label="Réinitialisation…"
                cancel-label="Conserver"
                :processing="resetting"
                @confirm="resetPreparation"
            >
                <template #trigger>
                    <Button type="button" variant="outline">
                        <RotateCcw class="size-4" />Réinitialiser
                    </Button>
                </template>
            </ConfirmationAction>
            <span v-else />
            <Button v-if="remainingCount === 0" as-child>
                <Link :href="reservationShow(reservation)">
                    <PackageCheck class="size-4" />Continuer vers la remise
                </Link>
            </Button>
            <Button v-else disabled>
                <PackageCheck class="size-4" />{{ remainingCount }} éléments à
                préparer
            </Button>
        </div>
    </div>
</template>

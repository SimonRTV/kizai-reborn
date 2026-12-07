<script setup lang="ts">
import { Link, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import {
    ArchiveRestore,
    Boxes,
    CalendarDays,
    CircleAlert,
    Lock,
    Pencil,
    Printer,
    Truck,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import KitController from '@/actions/App/Http/Controllers/KitController';
import QrLabelController from '@/actions/App/Http/Controllers/QrLabelController';
import { show as reservationShow } from '@/actions/App/Http/Controllers/ReservationController';
import { EmptyState, PageHeader } from '@/components/application';
import CartToggleButton from '@/components/checkouts/CartToggleButton.vue';
import KitFormDialog from '@/components/kits/KitFormDialog.vue';
import type { KitMemberOption } from '@/components/kits/types';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { leftOutFittedItemLabel } from '@/components/vehicles/vehicleLabels';
import type { Kit, NamedOption, ReservationStatus } from '@/types';

type KitReservation = {
    id: string;
    title: string;
    starts_at: string;
    ends_at: string;
    status: ReservationStatus;
    can_view_details: boolean;
    responsible_user: { id: number; name: string } | null;
};

const props = defineProps<{
    kit: Kit;
    /** Current and upcoming reservations holding the kit; titles are masked for unrelated colleagues. */
    upcomingReservations: KitReservation[];
    timezone: string;
    qrCode: string;
    /** Page of the vehicle whose fitted loadout this kit is, when that page exists. */
    vehicleUrl: string | null;
    equipment: KitMemberOption[];
    locations: Array<NamedOption & { is_active?: boolean }>;
    permissions: {
        update: boolean;
        restore: boolean;
        printLabels: boolean;
    };
    checkoutCart: {
        equipment_item_ids: string[];
        kit_ids: string[];
        requires_replacement: boolean;
    };
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Kits', href: KitController.index() },
        { title: props.kit.name, href: KitController.show(props.kit.id) },
    ],
});

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);
const editOpen = ref(false);
const restoring = ref(false);
const isArchived = computed(() => Boolean(props.kit.archived_at));
const inCart = computed(() =>
    props.checkoutCart.kit_ids.includes(props.kit.id),
);
const availableCount = computed(
    () =>
        props.kit.equipment_items.filter(
            (item) =>
                item.lifecycle_status === 'active' &&
                item.custody_status === 'available',
        ).length,
);
/** A van's fitted items left at the depot now (server rule): they do not keep the van back. */
const leftOutFittedItems = computed(
    () => props.kit.left_out_fitted_items ?? [],
);
/**
 * An indivisible kit (a van's fitted loadout, a flight case) only leaves complete, except for
 * the van's fitted items left at the depot.
 */
const isCartable = computed(() =>
    props.kit.is_indivisible || props.kit.vehicle
        ? props.kit.equipment_items.length > 0 &&
          availableCount.value + leftOutFittedItems.value.length ===
              props.kit.equipment_items.length
        : availableCount.value > 0,
);
const periodFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.timezone,
});
const dateFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'long',
    timeZone: props.timezone,
});

function period(reservation: KitReservation): string {
    return `${periodFormatter.format(new Date(reservation.starts_at))} – ${periodFormatter.format(new Date(reservation.ends_at))}`;
}

function modelLabel(item: Kit['equipment_items'][number]): string {
    return [item.manufacturer, item.model].filter(Boolean).join(' ');
}

function restore(): void {
    router.post(
        KitController.restore(props.kit.id),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                restoring.value = true;
            },
            onFinish: () => {
                restoring.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader :title="kit.name">
                <template #badge>
                    <Badge
                        v-if="kit.is_indivisible"
                        variant="secondary"
                        title="Son contenu ne peut pas être réservé séparément."
                    >
                        <Lock aria-hidden="true" />Kit indivisible
                    </Badge>
                    <Badge v-if="isArchived" variant="outline">Archivé</Badge>
                </template>
                <template #meta>
                    <p
                        class="text-primary font-mono text-sm font-semibold tracking-wider"
                    >
                        {{ kit.asset_tag }}
                    </p>
                    <p
                        v-if="kit.archived_at"
                        class="text-muted-foreground text-sm"
                    >
                        Archivé le
                        {{ dateFormatter.format(new Date(kit.archived_at)) }}
                    </p>
                </template>
                <template #actions>
                    <Button
                        v-if="permissions.printLabels && !isArchived"
                        as-child
                        variant="outline"
                    >
                        <a
                            :href="
                                QrLabelController.print({
                                    query: { kit_ids: [kit.id] },
                                }).url
                            "
                            target="_blank"
                            rel="noopener"
                        >
                            <Printer data-icon="inline-start" />Imprimer
                            l’étiquette QR
                        </a>
                    </Button>
                    <Button
                        v-if="permissions.update"
                        type="button"
                        @click="editOpen = true"
                    >
                        <Pencil data-icon="inline-start" />Modifier le kit
                    </Button>
                    <Button
                        v-if="permissions.restore && !kit.vehicle"
                        type="button"
                        :disabled="restoring"
                        @click="restore"
                    >
                        <ArchiveRestore data-icon="inline-start" />Restaurer le
                        kit
                    </Button>
                </template>
            </PageHeader>

            <Alert v-if="errors.kit" variant="destructive">
                <CircleAlert />
                <AlertTitle>Action impossible</AlertTitle>
                <AlertDescription>{{ errors.kit }}</AlertDescription>
            </Alert>

            <section
                class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4"
            >
                <CatalogImage
                    :src="kit.image_url"
                    :alt="kit.name"
                    kind="kit"
                    class="w-full max-w-72 place-self-center rounded-xl border shadow-sm"
                />
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <p
                        class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                    >
                        Emplacement habituel
                    </p>
                    <p class="mt-3 text-lg font-semibold">
                        {{ kit.home_location?.name ?? 'Aucun' }}
                    </p>
                    <template v-if="kit.vehicle">
                        <p
                            class="admin-eyebrow text-muted-foreground mt-5 text-xs font-semibold uppercase"
                        >
                            Véhicule
                        </p>
                        <p class="mt-2 font-medium">
                            <Link
                                v-if="vehicleUrl"
                                :href="vehicleUrl"
                                class="text-primary inline-flex min-h-11 items-center gap-2 underline-offset-4 hover:underline"
                            >
                                <Truck class="size-4" aria-hidden="true" />
                                Dotation fixe du véhicule
                                {{ kit.vehicle.plate }}
                            </Link>
                            <span v-else class="inline-flex items-center gap-2">
                                <Truck class="size-4" aria-hidden="true" />
                                Dotation fixe du véhicule
                                {{ kit.vehicle.plate }}
                            </span>
                        </p>
                        <p
                            v-if="leftOutFittedItems.length"
                            class="text-kizai-mustard mt-2 text-sm wrap-anywhere"
                            role="status"
                        >
                            Dotation incomplète :
                            {{
                                leftOutFittedItems
                                    .map(leftOutFittedItemLabel)
                                    .join(', ')
                            }}
                            — le véhicule partira sans.
                        </p>
                    </template>
                </div>
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <p
                        class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                    >
                        Contenu
                    </p>
                    <p class="mt-3 text-lg font-semibold">
                        {{ kit.equipment_items.length }} élément(s)
                    </p>
                    <p
                        v-if="!isArchived"
                        class="text-muted-foreground mt-1 text-sm"
                    >
                        {{ availableCount }} disponible(s) actuellement
                    </p>
                    <p
                        v-if="kit.is_indivisible"
                        class="text-muted-foreground mt-3 text-sm"
                    >
                        Kit indivisible : son contenu ne peut pas être réservé
                        séparément.
                    </p>
                </div>
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <img
                        :src="qrCode"
                        :alt="`Code QR de ${kit.asset_tag}`"
                        class="size-28 rounded-md bg-white"
                    />
                </div>
            </section>

            <p
                v-if="kit.description"
                class="admin-panel bg-card rounded-xl border p-5 text-sm wrap-anywhere whitespace-pre-line shadow-sm"
            >
                {{ kit.description }}
            </p>

            <div v-if="!isArchived" class="sm:max-w-sm">
                <CartToggleButton
                    :item="kit"
                    kind="kit"
                    :in-cart="inCart"
                    :available="isCartable"
                    :requires-replacement="checkoutCart.requires_replacement"
                />
            </div>

            <section
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                aria-labelledby="kit-content-title"
            >
                <div class="flex items-center gap-2">
                    <Boxes class="text-primary size-5" aria-hidden="true" />
                    <h2 id="kit-content-title" class="font-semibold">
                        Éléments du kit
                    </h2>
                </div>
                <ul v-if="kit.equipment_items.length" class="mt-4 divide-y">
                    <li
                        v-for="item in kit.equipment_items"
                        :key="item.id"
                        class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <Link
                            :href="equipmentShow(item.id)"
                            class="group flex min-h-11 min-w-0 items-center gap-3"
                        >
                            <CatalogImage
                                :src="item.thumbnail_url ?? item.image_url"
                                :alt="item.name"
                                class="size-12 shrink-0 rounded-lg border"
                            />
                            <span class="min-w-0">
                                <span
                                    class="text-primary block font-mono text-xs font-semibold"
                                >
                                    {{ item.asset_tag }}
                                </span>
                                <span
                                    class="group-hover:text-primary block font-medium wrap-anywhere"
                                >
                                    {{ item.name }}
                                </span>
                                <span
                                    class="text-muted-foreground block text-xs"
                                >
                                    {{
                                        [
                                            modelLabel(item),
                                            item.current_location?.name,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') ||
                                        'Emplacement non attribué'
                                    }}
                                </span>
                            </span>
                        </Link>
                        <div class="flex flex-wrap gap-1.5">
                            <StatusBadge :status="item.lifecycle_status" />
                            <StatusBadge :status="item.custody_status" />
                            <StatusBadge :status="item.condition" />
                        </div>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground mt-4 text-sm">
                    {{
                        isArchived
                            ? 'Les éléments d’un kit archivé sont libérés. La restauration lui rend ceux qui sont encore libres.'
                            : 'Ce kit ne contient plus aucun élément. Modifiez-le pour le compléter.'
                    }}
                </p>
            </section>

            <section
                v-if="!isArchived"
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                aria-labelledby="kit-reservations-title"
            >
                <div class="flex items-center gap-2">
                    <CalendarDays
                        class="text-primary size-5"
                        aria-hidden="true"
                    />
                    <h2 id="kit-reservations-title" class="font-semibold">
                        Réservations en cours et à venir
                    </h2>
                </div>
                <p class="text-muted-foreground mt-1 text-sm">
                    Les heures sont affichées dans le fuseau {{ timezone }}.
                </p>
                <ul v-if="upcomingReservations.length" class="mt-4 divide-y">
                    <li
                        v-for="reservation in upcomingReservations"
                        :key="reservation.id"
                        class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <Link
                                v-if="reservation.can_view_details"
                                :href="reservationShow(reservation.id)"
                                class="hover:text-primary inline-flex min-h-11 items-center font-medium wrap-anywhere sm:min-h-0"
                            >
                                {{ reservation.title }}
                            </Link>
                            <p v-else class="font-medium">
                                {{ reservation.title }}
                            </p>
                            <p class="text-muted-foreground text-sm">
                                {{ period(reservation) }}
                                <template v-if="reservation.responsible_user">
                                    · {{ reservation.responsible_user.name }}
                                </template>
                            </p>
                        </div>
                        <StatusBadge :status="reservation.status" />
                    </li>
                </ul>
                <EmptyState
                    v-else
                    class="mt-4"
                    title="Aucune réservation en cours ou à venir pour ce kit."
                    :icon="CalendarDays"
                />
            </section>

            <KitFormDialog
                v-if="permissions.update"
                v-model:open="editOpen"
                :kit="kit"
                :equipment="equipment"
                :locations="locations"
            />
        </main>
    </div>
</template>

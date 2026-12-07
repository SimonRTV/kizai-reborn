<script setup lang="ts">
import { Link, router, setLayoutProps } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarClock,
    Gauge,
    Plus,
    Truck,
    Users,
    Wrench,
} from '@lucide/vue';
import { show as productionShow } from '@/actions/App/Http/Controllers/ProductionController';
import VehicleController from '@/actions/App/Http/Controllers/VehicleController';
import { EmptyState, PageHeader } from '@/components/application';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type {
    VehicleBoardEntry,
    VehicleProfile,
} from '@/components/vehicles/types';
import {
    formatKilometres,
    formatVehiclePeriod,
    leftOutFittedItemLabel,
    maintenanceDueLabel,
    vehicleStatusLabel,
} from '@/components/vehicles/vehicleLabels';
import type { VehicleReservationSummary } from '@/types';

type VehicleCard = VehicleProfile &
    VehicleBoardEntry & { fitted_count: number };

const props = defineProps<{
    vehicles: VehicleCard[];
    filters: { archived: boolean };
    /** Number of archived vans of the station (their plates stay reserved). */
    archivedCount: number;
    canCreate: boolean;
    timezone: string;
}>();

setLayoutProps({
    breadcrumbs: [{ title: 'Véhicules', href: VehicleController.index() }],
});

function showArchived(archived: boolean): void {
    if (archived === props.filters.archived) {
        return;
    }

    router.get(
        VehicleController.index().url,
        archived ? { archived: '1' } : {},
        {
            only: ['vehicles', 'filters', 'archivedCount'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
        },
    );
}

function period(reservation: VehicleReservationSummary): string {
    return formatVehiclePeriod(
        reservation.starts_at,
        reservation.ends_at,
        props.timezone,
    );
}

function reservationLines(
    vehicle: VehicleCard,
): Array<{ label: string; reservation: VehicleReservationSummary }> {
    return [
        vehicle.current_reservation
            ? { label: 'En cours', reservation: vehicle.current_reservation }
            : null,
        vehicle.next_reservation
            ? { label: 'Prochaine', reservation: vehicle.next_reservation }
            : null,
    ].filter(
        (
            line,
        ): line is { label: string; reservation: VehicleReservationSummary } =>
            line !== null,
    );
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                title="Véhicules"
                description="Les véhicules de production se réservent avec toute leur dotation fixe et emportent le matériel des réservations qui y sont chargées."
            >
                <template v-if="canCreate" #actions>
                    <Button as-child class="min-h-11">
                        <Link :href="VehicleController.create()">
                            <Plus data-icon="inline-start" />Nouveau véhicule
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <div
                v-if="archivedCount || filters.archived"
                class="bg-muted grid w-full grid-cols-2 rounded-lg p-1 sm:w-fit"
                role="group"
                aria-label="Véhicules affichés"
            >
                <Button
                    type="button"
                    size="sm"
                    class="min-h-11 shadow-none sm:min-h-9"
                    :variant="filters.archived ? 'ghost' : 'secondary'"
                    :aria-pressed="!filters.archived"
                    @click="showArchived(false)"
                >
                    En service
                </Button>
                <Button
                    type="button"
                    size="sm"
                    class="min-h-11 shadow-none sm:min-h-9"
                    :variant="filters.archived ? 'secondary' : 'ghost'"
                    :aria-pressed="filters.archived"
                    @click="showArchived(true)"
                >
                    Archivés ({{ archivedCount }})
                </Button>
            </div>

            <ul
                v-if="vehicles.length"
                class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
                aria-label="Véhicules"
            >
                <li
                    v-for="vehicle in vehicles"
                    :key="vehicle.id"
                    class="admin-panel bg-card flex flex-col overflow-hidden rounded-xl border shadow-sm"
                >
                    <Link
                        :href="VehicleController.show(vehicle.id)"
                        class="group flex items-center gap-4 p-4"
                    >
                        <CatalogImage
                            :src="
                                vehicle.equipment_item.thumbnail_url ??
                                vehicle.equipment_item.image_url
                            "
                            :alt="vehicle.equipment_item.name"
                            class="size-20 shrink-0 rounded-lg border"
                        />
                        <span class="grid min-w-0 gap-1">
                            <strong
                                class="group-hover:text-primary truncate text-base"
                                >{{ vehicle.equipment_item.name }}</strong
                            >
                            <span
                                class="text-primary font-mono text-sm font-semibold tracking-wider"
                                >{{ vehicle.plate }}</span
                            >
                            <span class="flex flex-wrap gap-1.5">
                                <StatusBadge
                                    v-if="!vehicle.archived_at"
                                    :status="vehicle.status"
                                    :label="
                                        vehicle.status === 'available' &&
                                        vehicle.left_out_fitted_items.length
                                            ? vehicleStatusLabel(
                                                  vehicle.status,
                                                  vehicle.left_out_fitted_items
                                                      .length,
                                              )
                                            : undefined
                                    "
                                />
                                <Badge
                                    v-if="vehicle.archived_at"
                                    variant="outline"
                                    >Archivé</Badge
                                >
                            </span>
                        </span>
                    </Link>
                    <dl
                        class="text-muted-foreground grid grid-cols-3 gap-2 border-t px-4 py-3 text-xs"
                    >
                        <div class="flex items-center gap-1.5">
                            <dt>
                                <Users class="size-3.5" aria-hidden="true" />
                                <span class="sr-only">Places</span>
                            </dt>
                            <dd>{{ vehicle.seats ?? '–' }} places</dd>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <dt>
                                <Truck class="size-3.5" aria-hidden="true" />
                                <span class="sr-only">Dotation fixe</span>
                            </dt>
                            <dd>{{ vehicle.fitted_count }} installé(s)</dd>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <dt>
                                <Gauge class="size-3.5" aria-hidden="true" />
                                <span class="sr-only">Kilométrage</span>
                            </dt>
                            <dd>{{ formatKilometres(vehicle.odometer_km) }}</dd>
                        </div>
                    </dl>
                    <div
                        class="grid flex-1 content-start gap-2 border-t p-4 text-sm"
                    >
                        <p
                            v-if="
                                !vehicle.archived_at &&
                                vehicle.left_out_fitted_items.length
                            "
                            class="flex items-start gap-2"
                        >
                            <AlertTriangle
                                class="text-kizai-mustard mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="min-w-0">
                                <span class="font-medium">Part sans :</span>
                                {{
                                    vehicle.left_out_fitted_items
                                        .map(leftOutFittedItemLabel)
                                        .join(', ')
                                }}
                            </span>
                        </p>
                        <p
                            v-for="line in reservationLines(vehicle)"
                            :key="line.label"
                            class="flex items-start gap-2"
                        >
                            <CalendarClock
                                class="text-primary mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="min-w-0">
                                <span class="font-medium"
                                    >{{ line.label }} :</span
                                >
                                {{ line.reservation.title }}
                                <span
                                    class="text-muted-foreground block text-xs"
                                >
                                    {{ period(line.reservation) }}
                                    <template
                                        v-if="line.reservation.production"
                                    >
                                        ·
                                        <Link
                                            :href="
                                                productionShow(
                                                    line.reservation.production
                                                        .id,
                                                )
                                            "
                                            class="hover:text-primary underline-offset-4 hover:underline"
                                            >{{
                                                line.reservation.production.name
                                            }}</Link
                                        >
                                    </template>
                                </span>
                            </span>
                        </p>
                        <p
                            v-if="!reservationLines(vehicle).length"
                            class="text-muted-foreground"
                        >
                            Aucune réservation à venir.
                        </p>
                        <p
                            v-if="vehicle.next_maintenance"
                            class="flex items-start gap-2"
                        >
                            <Wrench
                                class="text-kizai-mustard mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="min-w-0">
                                <span class="font-medium">{{
                                    vehicle.next_maintenance.name
                                }}</span>
                                <span
                                    class="text-muted-foreground block text-xs"
                                >
                                    {{
                                        maintenanceDueLabel(
                                            vehicle.next_maintenance,
                                        )
                                    }}
                                </span>
                            </span>
                        </p>
                    </div>
                </li>
            </ul>
            <EmptyState
                v-else
                :title="
                    filters.archived
                        ? 'Aucun véhicule archivé.'
                        : 'Aucun véhicule pour l’instant.'
                "
                :description="
                    filters.archived
                        ? undefined
                        : 'Ajoutez les véhicules de production pour les réserver avec leur dotation fixe.'
                "
                :icon="Truck"
            >
                <template v-if="canCreate && !filters.archived" #actions>
                    <Button as-child class="min-h-11">
                        <Link :href="VehicleController.create()">
                            <Plus data-icon="inline-start" />Nouveau véhicule
                        </Link>
                    </Button>
                </template>
            </EmptyState>
        </main>
    </div>
</template>

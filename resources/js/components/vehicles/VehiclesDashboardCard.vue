<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Truck, Wrench } from '@lucide/vue';
import VehicleController from '@/actions/App/Http/Controllers/VehicleController';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import type { VehicleBoardEntry } from '@/components/vehicles/types';
import {
    formatVehiclePeriod,
    maintenanceDueLabel,
} from '@/components/vehicles/vehicleLabels';

export type DashboardVehicle = VehicleBoardEntry & {
    id: string;
    plate: string;
    name: string;
    thumbnail_url: string | null;
};

/**
 * "Véhicules" card of the management dashboard: where each van stands, who has it now or next,
 * and its next maintenance.
 */
const props = defineProps<{
    board: { total: number; vehicles: DashboardVehicle[] };
    timezone: string;
}>();

function nextLine(vehicle: DashboardVehicle): string | null {
    const reservation = vehicle.current_reservation ?? vehicle.next_reservation;

    if (!reservation) {
        return null;
    }

    const who = reservation.production?.name ?? reservation.title;

    return `${vehicle.current_reservation ? 'En cours' : 'Prochaine'} : ${who} · ${formatVehiclePeriod(reservation.starts_at, reservation.ends_at, props.timezone)}`;
}
</script>

<template>
    <article class="bg-card overflow-hidden rounded-xl border shadow-sm">
        <div class="flex items-center justify-between gap-3 p-5">
            <div class="flex items-center gap-3">
                <Truck class="text-primary size-5" aria-hidden="true" />
                <div>
                    <h2 class="font-semibold">Véhicules</h2>
                    <p class="text-muted-foreground text-xs">
                        {{ board.total }} véhicule(s) en service
                    </p>
                </div>
            </div>
            <Button
                as-child
                variant="ghost"
                size="sm"
                class="min-h-11 sm:min-h-9"
            >
                <Link :href="VehicleController.index()">Tout voir</Link>
            </Button>
        </div>
        <ul class="divide-y border-t" aria-label="Véhicules en service">
            <li v-for="vehicle in board.vehicles" :key="vehicle.id">
                <Link
                    :href="VehicleController.show(vehicle.id)"
                    class="hover:bg-muted/50 flex min-h-16 items-center gap-3 px-5 py-3 transition"
                >
                    <CatalogImage
                        :src="vehicle.thumbnail_url"
                        :alt="vehicle.name"
                        class="size-10 shrink-0 rounded-lg border"
                    />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium">
                            {{ vehicle.name }}
                            <span class="text-primary font-mono text-xs">
                                · {{ vehicle.plate }}</span
                            >
                        </span>
                        <span
                            v-if="nextLine(vehicle)"
                            class="text-muted-foreground block truncate text-xs"
                        >
                            {{ nextLine(vehicle) }}
                        </span>
                        <span
                            v-if="vehicle.next_maintenance"
                            class="text-muted-foreground flex items-center gap-1 truncate text-xs"
                        >
                            <Wrench class="size-3" aria-hidden="true" />
                            {{ vehicle.next_maintenance.name }} ·
                            {{ maintenanceDueLabel(vehicle.next_maintenance) }}
                        </span>
                        <span
                            v-if="vehicle.left_out_fitted_items.length"
                            class="text-kizai-mustard truncate text-xs"
                        >
                            Dotation incomplète :
                            {{
                                vehicle.left_out_fitted_items
                                    .map((item) => item.asset_tag)
                                    .join(', ')
                            }}
                        </span>
                    </span>
                    <StatusBadge :status="vehicle.status" />
                </Link>
            </li>
        </ul>
    </article>
</template>

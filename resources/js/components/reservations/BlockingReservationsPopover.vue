<script setup lang="ts">
import { CalendarClock, ExternalLink } from '@lucide/vue';
import { show } from '@/actions/App/Http/Controllers/ReservationController';
import StatusBadge from '@/components/material/StatusBadge.vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { BlockingReservation } from './types';

/*
 * The reservations that hold a unit for the searched period, behind a small trigger next to the reason.
 * A reservation the user may open is linked in a new tab, so the booking being filled in is not lost.
 */
const props = defineProps<{
    /** `asset_tags` tells which units a reservation holds, when the popover stands for several units. */
    reservations: Array<BlockingReservation & { asset_tags?: string[] }>;
    /** What is booked (asset tags), for the accessible name of the trigger. */
    subject: string;
    timezone: string;
}>();

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}
</script>

<template>
    <Popover v-if="reservations.length">
        <PopoverTrigger as-child>
            <button
                type="button"
                class="text-primary inline-flex min-h-6 items-center gap-1 text-xs font-medium hover:underline"
                :aria-label="`${reservations.length > 1 ? 'Voir les réservations' : 'Voir la réservation'} · ${subject}`"
            >
                <CalendarClock class="size-3.5 shrink-0" aria-hidden="true" />
                {{
                    reservations.length > 1
                        ? 'Voir les réservations'
                        : 'Voir la réservation'
                }}
            </button>
        </PopoverTrigger>
        <PopoverContent align="start" class="grid w-80 gap-3 p-0">
            <article
                v-for="reservation in reservations"
                :key="reservation.id"
                class="grid gap-2 p-4 text-sm not-first:border-t"
            >
                <div
                    class="grid grid-cols-[minmax(0,1fr)] justify-items-start gap-1.5"
                >
                    <a
                        v-if="reservation.can_view_details"
                        :href="show(reservation.id).url"
                        target="_blank"
                        rel="noopener"
                        class="hover:text-primary inline-flex max-w-full items-center gap-1 font-medium"
                    >
                        <span class="truncate">{{ reservation.title }}</span>
                        <ExternalLink
                            class="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="sr-only">(nouvel onglet)</span>
                    </a>
                    <p v-else class="max-w-full truncate font-medium">
                        {{ reservation.title }}
                    </p>
                    <StatusBadge :value="reservation.status" />
                </div>
                <dl class="grid gap-1 text-xs">
                    <div>
                        <dt class="text-muted-foreground">Période</dt>
                        <dd class="tabular-nums">
                            {{ formatDate(reservation.starts_at) }} –
                            {{ formatDate(reservation.ends_at) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Responsable</dt>
                        <dd>
                            {{ reservation.responsible_user.name }}
                            <a
                                v-if="reservation.responsible_user.email"
                                :href="`mailto:${reservation.responsible_user.email}`"
                                class="text-primary block hover:underline"
                            >
                                {{ reservation.responsible_user.email }}
                            </a>
                        </dd>
                    </div>
                </dl>
                <div
                    v-if="reservation.asset_tags?.length"
                    class="flex flex-wrap gap-1.5"
                >
                    <span
                        v-for="assetTag in reservation.asset_tags"
                        :key="assetTag"
                        class="bg-kizai-terracotta/10 text-kizai-terracotta rounded-full px-2 py-1 font-mono text-[0.6875rem] font-semibold"
                    >
                        {{ assetTag }}
                    </span>
                </div>
            </article>
        </PopoverContent>
    </Popover>
</template>

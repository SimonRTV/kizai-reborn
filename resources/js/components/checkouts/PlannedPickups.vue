<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, CalendarPlus, ClipboardList } from '@lucide/vue';
import { computed } from 'vue';
import {
    create,
    index,
    show,
} from '@/actions/App/Http/Controllers/ReservationController';
import { show as packing } from '@/actions/App/Http/Controllers/ReservationPackingController';
import { Button } from '@/components/ui/button';

export type PlannedPickup = {
    id: string;
    title: string;
    starts_at: string;
    responsible: string | null;
    production: string | null;
    remaining: number;
    can_pack: boolean;
};

const props = defineProps<{
    pickups: PlannedPickup[];
    productionId?: string | null;
    timezone: string;
}>();
const page = usePage();
const dateFormat = computed(
    () =>
        new Intl.DateTimeFormat('fr-CH', {
            timeZone: props.timezone,
            dateStyle: 'medium',
            timeStyle: 'short',
        }),
);
const productionQuery = computed(() => ({
    production: props.productionId || undefined,
}));
</script>

<template>
    <section
        class="admin-panel bg-card grid gap-5 rounded-xl border p-4 shadow-sm sm:p-6"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">Retraits sur réservation</h2>
                <p class="text-muted-foreground mt-1 text-sm">
                    Retrouvez la liste de matériel prévue pour le tournage.
                </p>
            </div>
            <Button as-child variant="outline" class="min-h-11">
                <Link :href="create({ query: productionQuery })">
                    <CalendarPlus />Planifier une sortie
                </Link>
            </Button>
        </div>
        <template v-if="page.props.auth.can.viewReservations">
            <ul v-if="pickups.length" class="divide-y rounded-lg border">
                <li
                    v-for="pickup in pickups"
                    :key="pickup.id"
                    class="grid gap-3 p-4 sm:grid-cols-[1fr_auto] sm:items-center"
                >
                    <div class="min-w-0 space-y-1">
                        <p
                            v-if="pickup.production"
                            class="text-primary text-xs font-semibold"
                        >
                            {{ pickup.production }}
                        </p>
                        <Link
                            :href="show(pickup.id)"
                            class="font-semibold wrap-anywhere hover:underline"
                            >{{ pickup.title }}</Link
                        >
                        <p class="text-muted-foreground text-sm">
                            <time :datetime="pickup.starts_at">{{
                                dateFormat.format(new Date(pickup.starts_at))
                            }}</time>
                            <template v-if="pickup.responsible">
                                · {{ pickup.responsible }}</template
                            >
                        </p>
                        <p class="text-sm">
                            {{ pickup.remaining }}
                            {{
                                pickup.remaining === 1
                                    ? 'élément à remettre'
                                    : 'éléments à remettre'
                            }}
                        </p>
                    </div>
                    <Button as-child variant="outline" class="min-h-11">
                        <Link
                            :href="
                                pickup.can_pack
                                    ? packing(pickup.id)
                                    : show(pickup.id)
                            "
                        >
                            <ClipboardList />{{
                                pickup.can_pack
                                    ? 'Préparer le retrait'
                                    : 'Voir la réservation'
                            }}
                        </Link>
                    </Button>
                </li>
            </ul>
            <p v-else class="bg-muted/40 rounded-lg p-4 text-sm">
                Aucun retrait à préparer pour le moment.
            </p>
            <Link
                :href="
                    index({
                        query: {
                            ...productionQuery,
                            view: 'list',
                            attention: 'handover',
                        },
                    })
                "
                class="text-primary inline-flex min-h-11 w-fit items-center gap-2 text-sm font-medium hover:underline"
            >
                Toutes les remises à effectuer <ArrowRight class="size-4" />
            </Link>
        </template>
    </section>
</template>

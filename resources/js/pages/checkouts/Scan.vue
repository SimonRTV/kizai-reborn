<script setup lang="ts">
import { Form, Link, setLayoutProps, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    PackageCheck,
    RotateCcw,
    Truck,
} from '@lucide/vue';
import { computed } from 'vue';
import { PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import ReportIssueDialog from '@/components/issues/ReportIssueDialog.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    storeEquipment,
    storeKit,
} from '@/actions/App/Http/Controllers/CheckoutCartController';
import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';
import {
    index as reservationsIndex,
    show as showReservation,
} from '@/actions/App/Http/Controllers/ReservationController';

type ScanTarget = {
    type: 'equipment' | 'kit';
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    thumbnail_url: string | null;
    item_count: number;
    condition?: string;
    lifecycle_status?: string;
    custody_status?: string;
    return_reservation_id?: string | null;
    archived_at?: string | null;
    category?: { id: number; name: string } | null;
    current_location?: { id: number; name: string } | null;
    home_location?: { id: number; name: string } | null;
    /** Set when the scanned item belongs to an indivisible kit (a van's fitted loadout): it only leaves with it. */
    indivisible_kit?: {
        id: string;
        asset_tag: string;
        name: string;
        vehicle_plate: string | null;
        reason: string;
    } | null;
    equipment_items?: Array<{
        id: string;
        asset_tag: string;
        name: string;
        image_url: string | null;
        thumbnail_url: string | null;
        condition: string;
        lifecycle_status: string;
        custody_status: string;
    }>;
};

const props = defineProps<{
    target: ScanTarget;
    station: { id: number; name: string };
    requiresStationSwitch: boolean;
}>();

const page = usePage();
setLayoutProps({
    breadcrumbs: page.props.auth.can.checkout
        ? [{ title: 'Scanner et sortir', href: checkoutCreate() }]
        : [{ title: 'Réservations', href: reservationsIndex() }],
});

/** A fitted item of a van (or of a flight-cased kit) is never carted alone: its whole kit is added instead. */
const indivisibleKit = computed(() => props.target.indivisible_kit ?? null);
const addRoute = computed(() => {
    if (indivisibleKit.value) {
        return storeKit.form(indivisibleKit.value.id);
    }

    return props.target.type === 'equipment'
        ? storeEquipment.form(props.target.id)
        : storeKit.form(props.target.id);
});
const addLabel = computed(() => {
    const tag = indivisibleKit.value
        ? indivisibleKit.value.vehicle_plate
            ? `le véhicule ${indivisibleKit.value.vehicle_plate}`
            : indivisibleKit.value.asset_tag
        : props.target.asset_tag;

    return props.requiresStationSwitch
        ? `Changer de station et ajouter ${tag}`
        : `Ajouter ${tag} à la sortie`;
});

/** Anyone allowed to report a fault can do it straight from the scan, for equipment of the active station. */
const canReportIssue = computed(
    () =>
        props.target.type === 'equipment' &&
        !props.requiresStationSwitch &&
        props.target.lifecycle_status !== 'retired' &&
        page.props.auth.can.reportIssues,
);
</script>

<template>
    <div class="admin-page flex flex-1 flex-col">
        <PageHeader
            title="Confirmer le matériel scanné"
            eyebrow="Code QR reconnu"
        >
            <template v-if="page.props.auth.can.checkout" #actions>
                <Button as-child variant="outline">
                    <Link :href="checkoutCreate()">
                        <ArrowLeft class="size-4" />Panier de sortie
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <div class="mx-auto flex w-full max-w-2xl flex-col gap-6">
            <section
                class="admin-panel bg-card overflow-hidden rounded-xl border shadow-sm"
            >
                <div class="flex items-start gap-4 p-5 sm:p-6">
                    <CatalogImage
                        :src="target.thumbnail_url ?? target.image_url"
                        :alt="target.name"
                        :kind="target.type"
                        class="size-20 rounded-xl border"
                    />
                    <div class="min-w-0 flex-1">
                        <p class="text-primary font-mono text-sm font-semibold">
                            {{ target.asset_tag }}
                        </p>
                        <h2 class="mt-1 text-xl font-semibold">
                            {{ target.name }}
                        </h2>
                        <p class="text-muted-foreground mt-1 text-sm">
                            {{ station.name }} ·
                            {{
                                target.type === 'kit'
                                    ? `${target.item_count} éléments suivis`
                                    : (target.category?.name ??
                                      'Matériel individuel')
                            }}
                        </p>
                        <div
                            v-if="target.type === 'equipment'"
                            class="mt-4 flex flex-wrap gap-2"
                        >
                            <StatusBadge :value="target.lifecycle_status" />
                            <StatusBadge :value="target.custody_status" />
                            <StatusBadge :value="target.condition" />
                        </div>
                    </div>
                </div>

                <div
                    v-if="target.equipment_items?.length"
                    class="bg-muted/20 border-t p-5"
                >
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Contenu du kit
                    </p>
                    <div class="mt-3 grid grid-cols-1 gap-2">
                        <div
                            v-for="item in target.equipment_items"
                            :key="item.id"
                            class="bg-background flex items-center justify-between gap-3 rounded-lg border p-3"
                        >
                            <CatalogImage
                                :src="item.thumbnail_url ?? item.image_url"
                                :alt="item.name"
                                class="size-12 rounded-lg border"
                            />
                            <div class="min-w-0 flex-1">
                                <p
                                    class="text-primary font-mono text-xs font-semibold"
                                >
                                    {{ item.asset_tag }}
                                </p>
                                <p class="truncate text-sm font-medium">
                                    {{ item.name }}
                                </p>
                            </div>
                            <StatusBadge :value="item.custody_status" />
                        </div>
                    </div>
                </div>
            </section>

            <div
                v-if="indivisibleKit"
                role="status"
                class="border-primary/30 bg-primary/5 flex gap-3 rounded-xl border p-4"
            >
                <Truck
                    class="text-primary mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div>
                    <p class="font-semibold">
                        {{
                            indivisibleKit.vehicle_plate
                                ? `Équipement installé dans le véhicule ${indivisibleKit.vehicle_plate}`
                                : `Élément du kit indivisible « ${indivisibleKit.name} »`
                        }}
                    </p>
                    <p class="text-muted-foreground mt-1 text-sm">
                        {{ indivisibleKit.reason }} Il ne sort qu’avec
                        {{
                            indivisibleKit.vehicle_plate
                                ? 'le véhicule et toute sa dotation fixe'
                                : 'le kit complet'
                        }}
                        ({{ indivisibleKit.asset_tag }}).
                    </p>
                </div>
            </div>

            <div
                v-if="requiresStationSwitch && !target.return_reservation_id"
                role="status"
                class="border-kizai-mustard/50 bg-kizai-pale-mustard/15 flex gap-3 rounded-xl border p-4"
            >
                <AlertTriangle
                    class="text-kizai-mustard mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div>
                    <p class="font-semibold">Passer à {{ station.name }}</p>
                    <p class="text-muted-foreground mt-1 text-sm">
                        L’ajout de ce matériel changera votre station active et
                        remplacera tout panier de sortie d’une autre station.
                    </p>
                </div>
            </div>

            <Button v-if="target.return_reservation_id" as-child>
                <Link
                    :href="
                        showReservation.url(target.return_reservation_id, {
                            query: { return_item: target.id },
                        }) + '#return-report'
                    "
                >
                    <RotateCcw class="size-4" />Signaler le retour
                </Link>
            </Button>
            <Form
                v-else
                v-bind="addRoute"
                #default="{ errors, processing }"
                class="grid gap-3"
            >
                <input
                    v-if="requiresStationSwitch"
                    type="hidden"
                    name="replace_station"
                    value="1"
                />
                <InputError :message="errors.station" />
                <Button type="submit" class="w-full" :disabled="processing">
                    <PackageCheck class="size-4" />
                    {{ addLabel }}
                </Button>
            </Form>

            <ReportIssueDialog
                v-if="canReportIssue"
                :equipment-item="target"
                variant="outline"
                block
            />
        </div>
    </div>
</template>

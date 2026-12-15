<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    ArchiveRestore,
    Boxes,
    CircleAlert,
    Lock,
    PackagePlus,
    Pencil,
    Printer,
    Search,
    ShoppingCart,
    Trash2,
    Truck,
} from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import KitController from '@/actions/App/Http/Controllers/KitController';
import QrLabelController from '@/actions/App/Http/Controllers/QrLabelController';
import {
    ConfirmationAction,
    EmptyState,
    PageHeader,
} from '@/components/application';
import CartToggleButton from '@/components/checkouts/CartToggleButton.vue';
import CheckoutCartBar from '@/components/checkouts/CheckoutCartBar.vue';
import KitPreviewPopover from '@/components/kits/KitPreviewPopover.vue';
import KitFormDialog from '@/components/kits/KitFormDialog.vue';
import type { KitMemberOption } from '@/components/kits/types';
import CatalogImage from '@/components/material/CatalogImage.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { leftOutFittedItemLabel } from '@/components/vehicles/vehicleLabels';
import { useInstantItemSearch } from '@/composables/useInstantItemSearch';
import type { Kit, NamedOption } from '@/types';

const props = defineProps<{
    kits: Kit[];
    filters: { search: string | null; archived: boolean };
    /** Number of archived kits of the station (their asset tags stay reserved). */
    archivedCount: number;
    /** Slim list of the equipment in service; empty for colleagues who cannot manage kits. */
    equipment: KitMemberOption[];
    locations: Array<NamedOption & { is_active?: boolean }>;
    canManage: boolean;
    canPrintLabels: boolean;
    checkoutCart: {
        equipment_item_ids: string[];
        kit_ids: string[];
        requires_replacement: boolean;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Kits', href: KitController.index() }],
    },
});

const filters = reactive({ search: props.filters.search ?? '' });
let lastAppliedSearch = filters.search;

function listQuery(archived: boolean): Record<string, string> {
    return {
        ...(filters.search.trim() !== '' ? { search: filters.search } : {}),
        ...(archived ? { archived: '1' } : {}),
    };
}

function applyFilters(): void {
    lastAppliedSearch = filters.search;
    router.get(KitController.index().url, listQuery(props.filters.archived), {
        only: ['kits', 'filters'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function showArchived(archived: boolean): void {
    if (archived === props.filters.archived) {
        return;
    }

    lastAppliedSearch = filters.search;
    router.get(KitController.index().url, listQuery(archived), {
        only: ['kits', 'filters', 'archivedCount'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

useInstantItemSearch(
    () => filters.search,
    () => {
        if (filters.search !== lastAppliedSearch) {
            applyFilters();
        }
    },
);

const createOpen = ref(false);
const editedKit = ref<Kit | null>(null);
const editOpen = computed({
    get: () => editedKit.value !== null,
    set: (value: boolean) => {
        if (!value) {
            editedKit.value = null;
        }
    },
});
const archiveKitId = ref<string | null>(null);
const archiving = ref(false);
const archiveError = ref<string | null>(null);
const restoringKitId = ref<string | null>(null);
const archivedDateFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
});
const kitIdsInCart = computed(() => new Set(props.checkoutCart.kit_ids));
const selectedSourceCount = computed(
    () =>
        props.checkoutCart.equipment_item_ids.length +
        props.checkoutCart.kit_ids.length,
);

/**
 * A kit can go to the cart when one of its members can leave; an indivisible kit (a van's fitted
 * loadout, a flight case) only leaves complete, so every member must be available. A van's fitted item
 * left at the depot (`left_out_fitted_items`, computed by the server) does not keep the van back.
 */
function isKitAvailable(kit: Kit): boolean {
    const leftOutIds = new Set(
        (kit.left_out_fitted_items ?? []).map((item) => item.equipment_item_id),
    );
    const isMemberAvailable = (item: Kit['equipment_items'][number]) =>
        leftOutIds.has(item.id) ||
        (item.lifecycle_status === 'active' &&
            item.custody_status === 'available');

    return kit.is_indivisible || kit.vehicle
        ? kit.equipment_items.length > 0 &&
              kit.equipment_items.every(isMemberAvailable)
        : kit.equipment_items.some(isMemberAvailable);
}

/** Warning shown when a van's fitted items stay at the depot; `null` when the kit leaves complete. */
function leftOutLabel(kit: Kit): string | null {
    if (kit.archived_at || !kit.left_out_fitted_items?.length) {
        return null;
    }

    return `Dotation incomplète : ${kit.left_out_fitted_items
        .map(leftOutFittedItemLabel)
        .join(', ')} — le véhicule partira sans.`;
}

/** The single summary line of a card: the archive date for an archived kit, its description otherwise. */
function summaryLabel(kit: Kit): string {
    if (kit.archived_at) {
        return `Archivé le ${archivedDateFormatter.format(new Date(kit.archived_at))}`;
    }

    return kit.description || 'Aucune description';
}

/** Full wording behind the summary line, shown on hover since the line itself is truncated. */
function summaryTitle(kit: Kit): string {
    if (kit.archived_at && kit.vehicle) {
        return `Dotation fixe archivée avec le véhicule ${kit.vehicle.plate} : elle revient en restaurant le véhicule.`;
    }

    if (kit.archived_at) {
        return 'Kit archivé : son identifiant reste réservé. La restauration lui rend ses anciens éléments encore libres.';
    }

    return summaryLabel(kit);
}

function restore(kit: Kit): void {
    router.post(
        KitController.restore(kit.id),
        {},
        {
            onStart: () => {
                restoringKitId.value = kit.id;
                archiveError.value = null;
            },
            onError: (errors) => {
                archiveError.value =
                    errors.kit ?? `${kit.name} n’a pas pu être restauré.`;
            },
            onFinish: () => {
                restoringKitId.value = null;
            },
        },
    );
}

function setArchiveOpen(kit: Kit, value: boolean): void {
    archiveKitId.value = value ? kit.id : null;
}

function archive(kit: Kit): void {
    router.delete(KitController.destroy(kit.id), {
        preserveScroll: true,
        onStart: () => {
            archiving.value = true;
            archiveError.value = null;
        },
        onSuccess: () => {
            archiveKitId.value = null;
        },
        onError: (errors) => {
            archiveKitId.value = null;
            archiveError.value =
                errors.kit ?? `${kit.name} n’a pas pu être archivé.`;
        },
        onFinish: () => {
            archiving.value = false;
        },
    });
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col pb-24">
            <PageHeader
                title="Kits de matériel"
                description="Réservez les valises physiques comme une unité tout en vérifiant chaque élément individuellement."
            >
                <template #actions>
                    <Button as-child variant="outline">
                        <Link :href="checkoutCreate()">
                            <ShoppingCart data-icon="inline-start" />Panier
                            <span
                                class="bg-primary text-primary-foreground rounded-full px-1.5 py-0.5 text-[0.65rem] leading-none font-semibold"
                            >
                                {{ selectedSourceCount }}
                            </span>
                        </Link>
                    </Button>
                    <Button
                        v-if="canManage"
                        type="button"
                        @click="createOpen = true"
                    >
                        <PackagePlus data-icon="inline-start" />Créer un kit
                        suivi
                    </Button>
                </template>
            </PageHeader>

            <Alert v-if="archiveError" variant="destructive">
                <CircleAlert />
                <AlertTitle>Action impossible</AlertTitle>
                <AlertDescription>{{ archiveError }}</AlertDescription>
            </Alert>

            <div
                v-if="archivedCount || props.filters.archived"
                class="bg-muted grid w-full grid-cols-2 rounded-lg p-1 sm:w-fit"
                role="group"
                aria-label="Kits affichés"
            >
                <Button
                    type="button"
                    size="sm"
                    :variant="props.filters.archived ? 'ghost' : 'outline'"
                    :aria-pressed="!props.filters.archived"
                    @click="showArchived(false)"
                >
                    Actifs
                </Button>
                <Button
                    type="button"
                    size="sm"
                    :variant="props.filters.archived ? 'outline' : 'ghost'"
                    :aria-pressed="props.filters.archived"
                    @click="showArchived(true)"
                >
                    Archivés ({{ archivedCount }})
                </Button>
            </div>

            <form
                v-if="kits.length || props.filters.search"
                class="admin-panel bg-card grid grid-cols-1 gap-3 rounded-xl border p-4 shadow-sm sm:grid-cols-[minmax(14rem,1fr)_auto]"
                role="search"
                @submit.prevent="applyFilters"
            >
                <label class="relative">
                    <span class="sr-only">Rechercher un kit</span>
                    <Search
                        class="text-muted-foreground absolute top-3 left-3 size-4"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="filters.search"
                        type="search"
                        class="pl-9"
                        placeholder="Identifiant, nom, contenu…"
                    />
                </label>
                <Button type="submit" variant="outline">Rechercher</Button>
            </form>

            <div
                v-if="kits.length"
                class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
            >
                <article
                    v-for="kit in kits"
                    :key="kit.id"
                    class="group bg-card hover:border-kizai-soft-jade overflow-hidden rounded-xl border shadow-sm transition hover:-translate-y-0.5 hover:shadow-md"
                    :class="
                        kitIdsInCart.has(kit.id)
                            ? 'border-primary ring-primary/15 ring-2'
                            : ''
                    "
                >
                    <div class="flex items-center gap-3 p-3">
                        <Link
                            :href="KitController.show(kit.id)"
                            class="block w-14 shrink-0"
                            tabindex="-1"
                        >
                            <CatalogImage
                                :src="kit.thumbnail_url ?? kit.image_url"
                                :alt="kit.name"
                                kind="kit"
                                class="w-full rounded-lg border"
                            />
                        </Link>
                        <div class="min-w-0 flex-1">
                            <div class="flex h-4 items-center gap-2">
                                <p
                                    class="text-primary min-w-0 flex-1 truncate font-mono text-xs font-semibold tracking-wider"
                                >
                                    {{ kit.asset_tag }}
                                </p>
                                <span
                                    v-if="leftOutLabel(kit)"
                                    class="text-kizai-mustard shrink-0"
                                    :title="leftOutLabel(kit) ?? undefined"
                                >
                                    <CircleAlert
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    <span class="sr-only">{{
                                        leftOutLabel(kit)
                                    }}</span>
                                </span>
                                <span
                                    v-if="kit.is_indivisible"
                                    class="text-muted-foreground shrink-0"
                                    title="Indivisible : son contenu ne peut pas être réservé séparément."
                                >
                                    <Lock class="size-4" aria-hidden="true" />
                                    <span class="sr-only">Indivisible</span>
                                </span>
                                <span
                                    v-if="kit.vehicle"
                                    class="text-muted-foreground shrink-0"
                                    :title="`Dotation ${kit.vehicle.plate}`"
                                >
                                    <Truck class="size-4" aria-hidden="true" />
                                    <span class="sr-only"
                                        >Dotation {{ kit.vehicle.plate }}</span
                                    >
                                </span>
                            </div>
                            <h2
                                class="group-hover:text-primary mt-0.5 truncate text-sm font-semibold"
                                :title="kit.name"
                            >
                                <Link :href="KitController.show(kit.id)">
                                    {{ kit.name }}
                                </Link>
                            </h2>
                            <p
                                class="text-muted-foreground truncate text-xs"
                                :title="
                                    kit.home_location?.name ??
                                    'Aucun emplacement habituel'
                                "
                            >
                                {{
                                    kit.home_location?.name ??
                                    'Aucun emplacement habituel'
                                }}
                            </p>
                        </div>
                    </div>
                    <p
                        class="text-muted-foreground truncate px-3 text-xs"
                        :title="summaryTitle(kit)"
                    >
                        {{ summaryLabel(kit) }}
                    </p>
                    <div class="flex h-11 items-center gap-2 px-3">
                        <span
                            class="text-muted-foreground flex shrink-0 items-center gap-1 text-xs font-medium"
                        >
                            <Boxes class="size-3.5" aria-hidden="true" />
                            {{ kit.equipment_items.length }}
                            <span class="sr-only">élément(s)</span>
                        </span>
                        <ul
                            class="flex min-w-0 flex-1 gap-1.5 overflow-hidden mask-r-from-85%"
                            aria-label="Éléments du kit"
                        >
                            <li
                                v-for="item in kit.equipment_items"
                                :key="item.id"
                                class="shrink-0"
                            >
                                <Link
                                    :href="equipmentShow(item.id)"
                                    class="bg-muted/50 hover:border-primary inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs whitespace-nowrap"
                                >
                                    <span class="text-primary font-mono">{{
                                        item.asset_tag
                                    }}</span>
                                    {{ item.name }}
                                </Link>
                            </li>
                        </ul>
                    </div>
                    <div
                        v-if="kit.archived_at"
                        class="bg-muted/15 flex h-12 items-center gap-1.5 border-t p-2"
                    >
                        <Button
                            v-if="canManage && !kit.vehicle"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="min-w-0 flex-1"
                            :disabled="restoringKitId === kit.id"
                            @click="restore(kit)"
                        >
                            <ArchiveRestore data-icon="inline-start" />
                            Restaurer le kit
                        </Button>
                        <p
                            v-else
                            class="text-muted-foreground min-w-0 flex-1 truncate px-1 text-xs"
                        >
                            {{
                                kit.vehicle
                                    ? 'Revient en restaurant le véhicule'
                                    : 'Kit archivé'
                            }}
                        </p>
                        <KitPreviewPopover :kit="kit" />
                    </div>
                    <div
                        v-else
                        class="bg-muted/15 flex h-12 items-center gap-1.5 border-t p-2"
                    >
                        <div class="min-w-0 flex-1">
                            <CartToggleButton
                                :item="kit"
                                kind="kit"
                                size="sm"
                                :in-cart="kitIdsInCart.has(kit.id)"
                                :available="isKitAvailable(kit)"
                                :requires-replacement="
                                    checkoutCart.requires_replacement
                                "
                            />
                        </div>
                        <KitPreviewPopover :kit="kit" />
                        <Button
                            v-if="canPrintLabels"
                            as-child
                            variant="outline"
                            size="icon-sm"
                        >
                            <a
                                :href="
                                    QrLabelController.print({
                                        query: { kit_ids: [kit.id] },
                                    }).url
                                "
                                target="_blank"
                                rel="noopener"
                                title="Imprimer l’étiquette QR"
                                :aria-label="`Imprimer l’étiquette QR de ${kit.asset_tag}`"
                            >
                                <Printer aria-hidden="true" />
                            </a>
                        </Button>
                        <Button
                            v-if="canManage"
                            type="button"
                            variant="outline"
                            size="icon-sm"
                            title="Modifier le kit"
                            :aria-label="`Modifier ${kit.asset_tag}`"
                            @click="editedKit = kit"
                        >
                            <Pencil aria-hidden="true" />
                        </Button>
                        <ConfirmationAction
                            v-if="canManage && !kit.vehicle"
                            :open="archiveKitId === kit.id"
                            title="Archiver ce kit ?"
                            :description="`${kit.name} sera archivé, mais l’historique de son matériel sera conservé.`"
                            confirm-label="Archiver le kit"
                            pending-label="Archivage…"
                            :processing="archiving"
                            @update:open="setArchiveOpen(kit, $event)"
                            @confirm="archive(kit)"
                        >
                            <template #trigger>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon-sm"
                                    title="Archiver"
                                    :aria-label="`Archiver ${kit.asset_tag}`"
                                >
                                    <Trash2 aria-hidden="true" />
                                </Button>
                            </template>
                        </ConfirmationAction>
                    </div>
                </article>
            </div>
            <EmptyState
                v-else-if="props.filters.search"
                title="Aucun kit ne correspond à cette recherche."
                :icon="Boxes"
            />
            <EmptyState
                v-else-if="props.filters.archived"
                title="Aucun kit archivé."
                :icon="Boxes"
            />
            <EmptyState
                v-else
                title="Aucun kit pour le moment."
                :description="
                    canManage
                        ? 'Regroupez une valise physique avec « Créer un kit suivi ».'
                        : 'Les responsables de la station peuvent regrouper le matériel en kits.'
                "
                :icon="Boxes"
            />

            <KitFormDialog
                v-if="canManage"
                v-model:open="createOpen"
                :equipment="equipment"
                :locations="locations"
            />
            <KitFormDialog
                v-if="canManage && editedKit"
                :key="editedKit.id"
                v-model:open="editOpen"
                :kit="editedKit"
                :equipment="equipment"
                :locations="locations"
            />

            <CheckoutCartBar :count="selectedSourceCount" />
        </main>
    </div>
</template>

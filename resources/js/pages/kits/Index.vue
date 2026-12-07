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
import KitFormDialog from '@/components/kits/KitFormDialog.vue';
import type { KitMemberOption } from '@/components/kits/types';
import CatalogImage from '@/components/material/CatalogImage.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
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
        <main
            class="admin-page mx-auto flex w-full max-w-[1600px] flex-1 flex-col gap-6 p-4 pb-24 md:p-6 md:pb-24 lg:p-8 lg:pb-24"
        >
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
                    class="min-h-11 shadow-none sm:min-h-9"
                    :variant="props.filters.archived ? 'ghost' : 'secondary'"
                    :aria-pressed="!props.filters.archived"
                    @click="showArchived(false)"
                >
                    Actifs
                </Button>
                <Button
                    type="button"
                    size="sm"
                    class="min-h-11 shadow-none sm:min-h-9"
                    :variant="props.filters.archived ? 'secondary' : 'ghost'"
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
                class="grid grid-cols-1 gap-4 lg:grid-cols-2"
            >
                <article
                    v-for="kit in kits"
                    :key="kit.id"
                    class="admin-panel bg-card flex flex-col overflow-hidden rounded-xl border shadow-sm"
                    :class="
                        kitIdsInCart.has(kit.id)
                            ? 'border-primary ring-primary/15 ring-2'
                            : ''
                    "
                >
                    <div class="flex items-center gap-4 p-5 pb-0">
                        <Link
                            :href="KitController.show(kit.id)"
                            class="block w-24 shrink-0"
                            tabindex="-1"
                        >
                            <CatalogImage
                                :src="kit.thumbnail_url ?? kit.image_url"
                                :alt="kit.name"
                                kind="kit"
                                class="w-full rounded-lg border"
                            />
                        </Link>
                        <div class="min-w-0 wrap-anywhere">
                            <p
                                class="text-primary font-mono text-xs font-semibold"
                            >
                                {{ kit.asset_tag }}
                            </p>
                            <h2 class="mt-1 text-lg font-semibold">
                                <Link
                                    :href="KitController.show(kit.id)"
                                    class="hover:text-primary"
                                >
                                    {{ kit.name }}
                                </Link>
                            </h2>
                            <p class="text-muted-foreground mt-1 text-sm">
                                {{
                                    kit.home_location?.name ??
                                    'Aucun emplacement habituel'
                                }}
                            </p>
                            <div
                                v-if="
                                    kit.is_indivisible ||
                                    kit.vehicle ||
                                    kit.archived_at
                                "
                                class="mt-2 flex flex-wrap gap-1.5"
                            >
                                <Badge
                                    v-if="kit.is_indivisible"
                                    variant="secondary"
                                    title="Son contenu ne peut pas être réservé séparément."
                                >
                                    <Lock aria-hidden="true" />Indivisible
                                </Badge>
                                <Badge v-if="kit.vehicle" variant="outline">
                                    <Truck aria-hidden="true" />Dotation
                                    {{ kit.vehicle.plate }}
                                </Badge>
                                <Badge v-if="kit.archived_at" variant="outline">
                                    Archivé le
                                    {{
                                        archivedDateFormatter.format(
                                            new Date(kit.archived_at),
                                        )
                                    }}
                                </Badge>
                            </div>
                        </div>
                    </div>
                    <p
                        v-if="kit.description"
                        class="text-muted-foreground mt-4 px-5 text-sm wrap-anywhere"
                    >
                        {{ kit.description }}
                    </p>
                    <ul
                        class="mt-4 flex flex-wrap gap-2 px-5"
                        aria-label="Éléments du kit"
                    >
                        <li v-for="item in kit.equipment_items" :key="item.id">
                            <Link
                                :href="equipmentShow(item.id)"
                                class="bg-muted/50 hover:border-primary inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs"
                            >
                                <span class="text-primary font-mono">{{
                                    item.asset_tag
                                }}</span>
                                {{ item.name }}
                            </Link>
                        </li>
                    </ul>
                    <p
                        v-if="
                            !kit.archived_at &&
                            kit.left_out_fitted_items?.length
                        "
                        class="text-kizai-mustard mt-4 flex items-start gap-2 px-5 text-sm"
                    >
                        <CircleAlert
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 wrap-anywhere">
                            Dotation incomplète :
                            {{
                                kit.left_out_fitted_items
                                    .map(leftOutFittedItemLabel)
                                    .join(', ')
                            }}
                            — le véhicule partira sans.
                        </span>
                    </p>
                    <p
                        v-if="kit.archived_at && kit.vehicle"
                        class="text-muted-foreground mt-4 px-5 text-sm"
                    >
                        Dotation fixe archivée avec le véhicule
                        {{ kit.vehicle.plate }} : elle revient en restaurant le
                        véhicule.
                    </p>
                    <p
                        v-else-if="kit.archived_at"
                        class="text-muted-foreground mt-4 px-5 text-sm"
                    >
                        Kit archivé : son identifiant reste réservé. La
                        restauration lui rend ses anciens éléments encore
                        libres.
                    </p>
                    <div v-if="kit.archived_at" class="mt-auto p-5">
                        <Button
                            v-if="canManage && !kit.vehicle"
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            :disabled="restoringKitId === kit.id"
                            @click="restore(kit)"
                        >
                            <ArchiveRestore data-icon="inline-start" />
                            Restaurer le kit
                        </Button>
                    </div>
                    <div v-else class="mt-auto grid gap-3 p-5">
                        <CartToggleButton
                            :item="kit"
                            kind="kit"
                            :in-cart="kitIdsInCart.has(kit.id)"
                            :available="isKitAvailable(kit)"
                            :requires-replacement="
                                checkoutCart.requires_replacement
                            "
                        />
                        <div
                            v-if="canManage || canPrintLabels"
                            class="flex flex-wrap gap-2"
                        >
                            <Button
                                v-if="canPrintLabels"
                                as-child
                                variant="outline"
                                size="sm"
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
                                v-if="canManage"
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="editedKit = kit"
                            >
                                <Pencil data-icon="inline-start" />Modifier le
                                kit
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
                                        variant="ghost"
                                        size="sm"
                                        class="text-kizai-terracotta"
                                    >
                                        <Trash2 data-icon="inline-start" />
                                        Archiver
                                    </Button>
                                </template>
                            </ConfirmationAction>
                        </div>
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

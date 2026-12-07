<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    Download,
    LayoutGrid,
    List,
    PackageOpen,
    Plus,
    Printer,
    Search,
    ShoppingCart,
    Upload,
} from '@lucide/vue';
import { computed, reactive } from 'vue';
import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';
import { create as importCreate } from '@/actions/App/Http/Controllers/CsvImportController';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import KitController from '@/actions/App/Http/Controllers/KitController';
import QrLabelController from '@/actions/App/Http/Controllers/QrLabelController';
import { EmptyState, PageHeader } from '@/components/application';
import CartToggleButton from '@/components/checkouts/CartToggleButton.vue';
import CheckoutCartBar from '@/components/checkouts/CheckoutCartBar.vue';
import WarrantyBadge from '@/components/equipment/WarrantyBadge.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import SimplePagination from '@/components/material/SimplePagination.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useInstantItemSearch } from '@/composables/useInstantItemSearch';
import type { EquipmentItem, NamedOption } from '@/types';

type EquipmentPaginator = {
    data: EquipmentItem[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    total: number;
};
type FilterOption = NamedOption & { is_active: boolean };
type CatalogView = 'cards' | 'list';

/** Select value standing for « Sans catégorie » / « Sans emplacement » (sent as the `without` parameter). */
const NONE = 'none';

const props = defineProps<{
    equipment: EquipmentPaginator;
    filters: {
        search: string | null;
        category: string | null;
        location: string | null;
        lifecycle: string | null;
        custody: string | null;
        without: 'category' | 'location' | 'both' | null;
        view: CatalogView;
    };
    categories: FilterOption[];
    locations: FilterOption[];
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
        breadcrumbs: [
            { title: 'Matériel', href: EquipmentItemController.index() },
        ],
    },
});

const filters = reactive({
    search: props.filters.search ?? '',
    category: ['category', 'both'].includes(props.filters.without ?? '')
        ? NONE
        : (props.filters.category ?? ''),
    location: ['location', 'both'].includes(props.filters.without ?? '')
        ? NONE
        : (props.filters.location ?? ''),
    lifecycle: props.filters.lifecycle ?? '',
    custody: props.filters.custody ?? '',
    view: props.filters.view,
});
let lastAppliedSearch = filters.search;
const selectedEquipmentIds = computed(
    () => new Set(props.checkoutCart.equipment_item_ids),
);
const selectedSourceCount = computed(
    () =>
        props.checkoutCart.equipment_item_ids.length +
        props.checkoutCart.kit_ids.length,
);

/** The active filters as query parameters; empty filters are left out of the URL. */
function filterQuery(): Record<string, string> {
    const withoutCategory = filters.category === NONE;
    const withoutLocation = filters.location === NONE;
    const without =
        withoutCategory && withoutLocation
            ? 'both'
            : withoutCategory
              ? 'category'
              : withoutLocation
                ? 'location'
                : '';
    const query: Record<string, string> = {
        search: filters.search.trim(),
        category: withoutCategory ? '' : filters.category,
        location: withoutLocation ? '' : filters.location,
        lifecycle: filters.lifecycle,
        custody: filters.custody,
        without,
        view: filters.view === 'list' ? 'list' : '',
    };

    return Object.fromEntries(
        Object.entries(query).filter(([, value]) => value !== ''),
    );
}

/** The export follows the filters that were last applied, not a selection still being edited. */
const exportUrl = computed(() => {
    const query = Object.fromEntries(
        Object.entries(props.filters).filter(
            ([key, value]) => key !== 'view' && value !== null,
        ),
    ) as Record<string, string>;

    return EquipmentItemController.export({ query }).url;
});

function applyFilters(): void {
    lastAppliedSearch = filters.search;
    router.get(EquipmentItemController.index().url, filterQuery(), {
        preserveState: true,
        replace: true,
    });
}

function changeView(view: CatalogView): void {
    if (filters.view === view) {
        return;
    }

    filters.view = view;
    router.get(EquipmentItemController.index().url, filterQuery(), {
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

function isSelected(item: EquipmentItem): boolean {
    return selectedEquipmentIds.value.has(item.id);
}

function isAvailable(item: EquipmentItem): boolean {
    return (
        item.lifecycle_status === 'active' &&
        item.custody_status === 'available'
    );
}

function modelLabel(item: EquipmentItem): string {
    return (
        [item.manufacturer, item.model].filter(Boolean).join(' ') ||
        'Aucun modèle renseigné'
    );
}

function optionLabel(option: FilterOption): string {
    return option.is_active ? option.name : `${option.name} (inactif)`;
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-[1600px] flex-1 flex-col gap-6 p-4 pb-24 md:p-6 md:pb-24 lg:p-8 lg:pb-24"
        >
            <PageHeader
                title="Matériel"
                :description="`${equipment.total} matériel(s) suivi(s) individuellement et leur garde actuelle.`"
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
                    <Button v-if="canPrintLabels" as-child variant="outline">
                        <Link :href="QrLabelController.index()">
                            <Printer data-icon="inline-start" />Étiquettes QR
                        </Link>
                    </Button>
                    <Button as-child variant="outline">
                        <a :href="exportUrl" download>
                            <Download data-icon="inline-start" />Exporter (CSV)
                        </a>
                    </Button>
                    <Button v-if="canManage" as-child variant="outline">
                        <Link :href="importCreate('equipment')">
                            <Upload data-icon="inline-start" />Importer (CSV)
                        </Link>
                    </Button>
                    <Button v-if="canManage" as-child>
                        <Link :href="EquipmentItemController.create()">
                            <Plus data-icon="inline-start" />Ajouter du matériel
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <form
                class="admin-panel bg-card grid grid-cols-1 gap-3 rounded-xl border p-4 shadow-sm md:grid-cols-[minmax(14rem,1fr)_repeat(4,minmax(0,0.55fr))_auto]"
                @submit.prevent="applyFilters"
            >
                <label class="relative">
                    <span class="sr-only">Rechercher du matériel</span>
                    <Search
                        class="text-muted-foreground absolute top-3 left-3 size-4"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="filters.search"
                        type="search"
                        class="pl-9"
                        placeholder="Identifiant, nom, modèle…"
                    />
                </label>
                <label class="grid">
                    <span class="sr-only">Catégorie</span>
                    <NativeSelect v-model="filters.category">
                        <option value="">Toutes les catégories</option>
                        <option :value="NONE">Sans catégorie</option>
                        <option
                            v-for="option in categories"
                            :key="option.id"
                            :value="String(option.id)"
                        >
                            {{ optionLabel(option) }}
                        </option>
                    </NativeSelect>
                </label>
                <label class="grid">
                    <span class="sr-only">Emplacement</span>
                    <NativeSelect v-model="filters.location">
                        <option value="">Tous les emplacements</option>
                        <option :value="NONE">Sans emplacement</option>
                        <option
                            v-for="option in locations"
                            :key="option.id"
                            :value="String(option.id)"
                        >
                            {{ optionLabel(option) }}
                        </option>
                    </NativeSelect>
                </label>
                <label class="grid">
                    <span class="sr-only">Cycle de vie</span>
                    <NativeSelect v-model="filters.lifecycle">
                        <option value="">En service (hors retirés)</option>
                        <option value="active">Actif</option>
                        <option value="maintenance">Maintenance</option>
                        <option value="missing">Manquant</option>
                        <option value="retired">Retiré du service</option>
                        <option value="all">Tout, retirés inclus</option>
                    </NativeSelect>
                </label>
                <label class="grid">
                    <span class="sr-only">Garde</span>
                    <NativeSelect v-model="filters.custody">
                        <option value="">Tous les états de garde</option>
                        <option value="available">Disponible</option>
                        <option value="checked_out">Sorti</option>
                        <option value="pending_inspection">
                            Inspection en attente
                        </option>
                    </NativeSelect>
                </label>
                <Button type="submit" variant="outline">Filtrer</Button>
            </form>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <p v-if="canManage" class="text-muted-foreground text-sm">
                    Import CSV :
                    <a
                        :href="EquipmentItemController.importTemplate().url"
                        class="text-primary font-medium underline-offset-4 hover:underline"
                        download
                    >
                        télécharger le modèle de fichier
                    </a>
                </p>
                <span v-else />
                <div
                    class="bg-muted grid grid-cols-2 rounded-lg p-1"
                    role="group"
                    aria-label="Affichage du matériel"
                >
                    <Button
                        type="button"
                        size="sm"
                        class="min-h-9 shadow-none"
                        :variant="
                            filters.view === 'cards' ? 'secondary' : 'ghost'
                        "
                        :aria-pressed="filters.view === 'cards'"
                        @click="changeView('cards')"
                    >
                        <LayoutGrid data-icon="inline-start" />Cartes
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        class="min-h-9 shadow-none"
                        :variant="
                            filters.view === 'list' ? 'secondary' : 'ghost'
                        "
                        :aria-pressed="filters.view === 'list'"
                        @click="changeView('list')"
                    >
                        <List data-icon="inline-start" />Liste
                    </Button>
                </div>
            </div>

            <div
                v-if="equipment.data.length && filters.view === 'list'"
                class="admin-panel bg-card overflow-x-auto rounded-xl border shadow-sm"
            >
                <table class="w-full min-w-[44rem] text-left text-sm">
                    <caption class="sr-only">
                        Liste compacte du matériel
                    </caption>
                    <thead
                        class="text-muted-foreground border-b text-xs tracking-wide uppercase"
                    >
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Identifiant
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Nom
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Catégorie
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Emplacement
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Statut
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="item in equipment.data"
                            :key="item.id"
                            class="hover:bg-muted/40"
                            :class="isSelected(item) ? 'bg-primary/5' : ''"
                        >
                            <td
                                class="text-primary px-4 py-2 font-mono text-xs font-semibold whitespace-nowrap"
                            >
                                {{ item.asset_tag }}
                            </td>
                            <td class="px-4 py-2">
                                <Link
                                    :href="
                                        EquipmentItemController.show(item.id)
                                    "
                                    class="hover:text-primary inline-flex min-h-11 items-center font-medium wrap-anywhere"
                                >
                                    {{ item.name }}
                                </Link>
                            </td>
                            <td class="px-4 py-2">
                                {{ item.category?.name ?? '—' }}
                            </td>
                            <td class="px-4 py-2">
                                {{ item.current_location?.name ?? '—' }}
                            </td>
                            <td class="px-4 py-2">
                                <div class="flex flex-wrap gap-1.5">
                                    <StatusBadge
                                        :status="item.lifecycle_status"
                                    />
                                    <StatusBadge
                                        :status="item.custody_status"
                                    />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div
                v-else-if="equipment.data.length"
                class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
            >
                <article
                    v-for="item in equipment.data"
                    :key="item.id"
                    class="group bg-card hover:border-kizai-soft-jade overflow-hidden rounded-xl border shadow-sm transition hover:-translate-y-0.5 hover:shadow-md"
                    :class="
                        isSelected(item)
                            ? 'border-primary ring-primary/15 ring-2'
                            : ''
                    "
                >
                    <div class="flex items-center gap-4 p-5 pb-0">
                        <Link
                            :href="EquipmentItemController.show(item.id)"
                            class="block w-24 shrink-0"
                            tabindex="-1"
                        >
                            <CatalogImage
                                :src="item.thumbnail_url ?? item.image_url"
                                :alt="item.name"
                                class="w-full rounded-lg border"
                            />
                        </Link>
                        <div class="min-w-0 wrap-anywhere">
                            <p
                                class="text-primary font-mono text-xs font-semibold tracking-wider"
                            >
                                {{ item.asset_tag }}
                            </p>
                            <h2
                                class="group-hover:text-primary mt-1 font-semibold"
                            >
                                <Link
                                    :href="
                                        EquipmentItemController.show(item.id)
                                    "
                                >
                                    {{ item.name }}
                                </Link>
                            </h2>
                            <p class="text-muted-foreground mt-1 text-sm">
                                {{ modelLabel(item) }}
                            </p>
                        </div>
                    </div>
                    <dl
                        class="mt-5 flex flex-wrap items-start gap-x-4 gap-y-3 px-5"
                    >
                        <div>
                            <dt
                                class="text-muted-foreground text-[0.65rem] font-medium tracking-wide uppercase"
                            >
                                Cycle de vie
                            </dt>
                            <dd class="mt-1">
                                <StatusBadge :status="item.lifecycle_status" />
                            </dd>
                        </div>
                        <div>
                            <dt
                                class="text-muted-foreground text-[0.65rem] font-medium tracking-wide uppercase"
                            >
                                Garde
                            </dt>
                            <dd class="mt-1">
                                <StatusBadge :status="item.custody_status" />
                            </dd>
                        </div>
                        <div>
                            <dt
                                class="text-muted-foreground text-[0.65rem] font-medium tracking-wide uppercase"
                            >
                                État
                            </dt>
                            <dd class="mt-1">
                                <StatusBadge :status="item.condition" />
                            </dd>
                        </div>
                        <div v-if="item.warranty_until" class="self-end">
                            <WarrantyBadge
                                :warranty-until="item.warranty_until"
                            />
                        </div>
                    </dl>
                    <dl
                        class="mt-5 grid grid-cols-2 gap-3 border-t p-5 pt-4 text-sm"
                    >
                        <div>
                            <dt class="text-muted-foreground">Emplacement</dt>
                            <dd class="mt-1 font-medium">
                                {{
                                    item.current_location?.name ??
                                    'Non attribué'
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Kit</dt>
                            <dd class="mt-1 font-medium">
                                <Link
                                    v-if="item.kits?.[0]"
                                    :href="KitController.show(item.kits[0].id)"
                                    class="hover:text-primary underline-offset-4 hover:underline"
                                >
                                    {{ item.kits[0].name }}
                                </Link>
                                <template v-else>Individuel</template>
                            </dd>
                        </div>
                    </dl>
                    <div class="bg-muted/15 border-t p-3">
                        <CartToggleButton
                            :item="item"
                            kind="equipment"
                            :in-cart="isSelected(item)"
                            :available="isAvailable(item)"
                            :requires-replacement="
                                checkoutCart.requires_replacement
                            "
                        />
                    </div>
                </article>
            </div>
            <EmptyState
                v-else
                title="Aucun matériel ne correspond à ces filtres."
                :icon="PackageOpen"
            />

            <SimplePagination
                label="Pagination du matériel"
                :current-page="equipment.current_page"
                :last-page="equipment.last_page"
                :prev-url="equipment.prev_page_url"
                :next-url="equipment.next_page_url"
            />

            <CheckoutCartBar :count="selectedSourceCount" />
        </main>
    </div>
</template>

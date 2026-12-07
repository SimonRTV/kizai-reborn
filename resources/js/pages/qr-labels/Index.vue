<script setup lang="ts">
import { Form, usePage } from '@inertiajs/vue3';
import {
    CheckSquare2,
    CircleAlert,
    Printer,
    QrCode,
    Search,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import QrLabelController from '@/actions/App/Http/Controllers/QrLabelController';
import { EmptyState, PageHeader } from '@/components/application';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';

type LabelOption = {
    id: string;
    asset_tag: string;
    name: string;
    equipment_items_count?: number;
};

type GroupOption = { id: number; name: string; equipment_count: number };

const printButtonLabel = 'Ouvrir la feuille d’impression';

const props = defineProps<{
    equipment: LabelOption[];
    kits: LabelOption[];
    /** Locations and categories holding active equipment, for « tout l’emplacement / toute la catégorie ». */
    locations: GroupOption[];
    categories: GroupOption[];
    maximumLabels: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Matériel', href: EquipmentItemController.index() },
            { title: 'Étiquettes QR', href: QrLabelController.index() },
        ],
    },
});

const page = usePage();
/** Errors of a refused print request (the print tab is redirected back here). */
const printErrors = computed(() =>
    Array.from(
        new Set(
            Object.entries(
                (page.props.errors ?? {}) as Record<string, string | undefined>,
            )
                .filter(
                    ([key, message]) =>
                        message !== undefined &&
                        (key === 'labels' ||
                            key === 'location_id' ||
                            key === 'category_id' ||
                            key.startsWith('equipment_item_ids') ||
                            key.startsWith('kit_ids')),
                )
                .map(([, message]) => message as string),
        ),
    ),
);
const search = ref('');
const selectedEquipment = ref<string[]>([]);
const selectedKits = ref<string[]>([]);
/** Whole-group selections are resolved by the server from the chosen location and/or category. */
const wholeLocation = ref('');
const wholeCategory = ref('');
const hasGroupSelection = computed(
    () => wholeLocation.value !== '' || wholeCategory.value !== '',
);
const selectedCount = computed(
    () => selectedEquipment.value.length + selectedKits.value.length,
);
const normalizedSearch = computed(() => search.value.trim().toLowerCase());
const filteredEquipment = computed(() =>
    props.equipment.filter((item) =>
        `${item.asset_tag} ${item.name}`
            .toLowerCase()
            .includes(normalizedSearch.value),
    ),
);
const filteredKits = computed(() =>
    props.kits.filter((kit) =>
        `${kit.asset_tag} ${kit.name}`
            .toLowerCase()
            .includes(normalizedSearch.value),
    ),
);
const hiddenSelectionCount = computed(
    () =>
        selectedEquipment.value.filter(
            (id) => !filteredEquipment.value.some((item) => item.id === id),
        ).length +
        selectedKits.value.filter(
            (id) => !filteredKits.value.some((kit) => kit.id === id),
        ).length,
);

function trackedItemsLabel(count = 0): string {
    return count === 1 ? '1 élément suivi' : `${count} éléments suivis`;
}

function selectVisible(): void {
    selectedEquipment.value = Array.from(
        new Set([
            ...selectedEquipment.value,
            ...filteredEquipment.value.map((item) => item.id),
        ]),
    );
    selectedKits.value = Array.from(
        new Set([
            ...selectedKits.value,
            ...filteredKits.value.map((kit) => kit.id),
        ]),
    );
}

function clearSelection(): void {
    selectedEquipment.value = [];
    selectedKits.value = [];
    wholeLocation.value = '';
    wholeCategory.value = '';
}

function groupLabel(option: GroupOption): string {
    return `${option.name} (${option.equipment_count})`;
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                title="Imprimer les étiquettes QR"
                :description="`Sélectionnez jusqu’à ${maximumLabels} matériels et kits actifs. Chaque étiquette ouvre sa page mobile de confirmation de sortie.`"
            />

            <Alert v-if="printErrors.length" variant="destructive">
                <CircleAlert />
                <AlertTitle>Impression impossible</AlertTitle>
                <AlertDescription>
                    <ul class="grid gap-1">
                        <li v-for="message in printErrors" :key="message">
                            {{ message }}
                        </li>
                    </ul>
                </AlertDescription>
            </Alert>

            <div
                class="admin-panel bg-card grid grid-cols-1 gap-3 rounded-xl border p-4 shadow-sm sm:grid-cols-[1fr_auto_auto]"
            >
                <label class="relative">
                    <span class="sr-only">Filtrer les étiquettes</span>
                    <Search
                        class="text-muted-foreground absolute top-3 left-3 size-4"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="search"
                        type="search"
                        class="min-h-11 pl-9"
                        placeholder="Identifiant ou nom"
                    />
                </label>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    @click="selectVisible"
                >
                    <CheckSquare2 data-icon="inline-start" />Sélectionner les
                    visibles
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    class="min-h-11"
                    @click="clearSelection"
                >
                    Effacer
                </Button>
            </div>

            <Form
                v-bind="QrLabelController.print.form.post()"
                v-slot="{ processing }"
                class="grid gap-6"
            >
                <section
                    v-if="locations.length || categories.length"
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                    aria-labelledby="group-selection-title"
                >
                    <div class="flex items-center gap-2">
                        <QrCode
                            class="text-primary size-5"
                            aria-hidden="true"
                        />
                        <h2 id="group-selection-title" class="font-semibold">
                            Tout un emplacement ou toute une catégorie
                        </h2>
                    </div>
                    <p class="text-muted-foreground mt-1 text-sm">
                        Imprime une étiquette pour chaque matériel actif du
                        groupe (par exemple tout le contenu d’un véhicule), en
                        plus de la sélection ci-dessous. Les deux choix ensemble
                        se combinent.
                    </p>
                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label v-if="locations.length" class="grid gap-2">
                            <span class="text-sm font-medium">
                                Tout l’emplacement
                            </span>
                            <NativeSelect
                                v-model="wholeLocation"
                                name="location_id"
                                class="min-h-11"
                            >
                                <option value="">Aucun</option>
                                <option
                                    v-for="option in locations"
                                    :key="option.id"
                                    :value="String(option.id)"
                                >
                                    {{ groupLabel(option) }}
                                </option>
                            </NativeSelect>
                        </label>
                        <label v-if="categories.length" class="grid gap-2">
                            <span class="text-sm font-medium">
                                Toute la catégorie
                            </span>
                            <NativeSelect
                                v-model="wholeCategory"
                                name="category_id"
                                class="min-h-11"
                            >
                                <option value="">Aucune</option>
                                <option
                                    v-for="option in categories"
                                    :key="option.id"
                                    :value="String(option.id)"
                                >
                                    {{ groupLabel(option) }}
                                </option>
                            </NativeSelect>
                        </label>
                    </div>
                </section>

                <input
                    v-for="id in selectedKits"
                    :key="`kit-${id}`"
                    type="hidden"
                    name="kit_ids[]"
                    :value="id"
                />
                <input
                    v-for="id in selectedEquipment"
                    :key="`equipment-${id}`"
                    type="hidden"
                    name="equipment_item_ids[]"
                    :value="id"
                />

                <section
                    v-if="filteredKits.length"
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <div class="flex items-center gap-2">
                        <QrCode
                            class="text-primary size-5"
                            aria-hidden="true"
                        />
                        <h2 class="font-semibold">Kits</h2>
                    </div>
                    <div
                        class="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <label
                            v-for="kit in filteredKits"
                            :key="kit.id"
                            class="hover:bg-muted/50 flex min-h-16 items-start gap-3 rounded-lg border p-3"
                        >
                            <input
                                v-model="selectedKits"
                                type="checkbox"
                                :value="kit.id"
                                class="accent-kizai-jade mt-1 size-4"
                            />
                            <span class="min-w-0">
                                <span
                                    class="text-primary font-mono text-xs font-semibold"
                                    >{{ kit.asset_tag }}</span
                                >
                                <span class="block truncate font-medium">{{
                                    kit.name
                                }}</span>
                                <span class="text-muted-foreground text-xs">{{
                                    trackedItemsLabel(kit.equipment_items_count)
                                }}</span>
                            </span>
                        </label>
                    </div>
                </section>

                <section
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <div class="flex items-center gap-2">
                        <QrCode
                            class="text-primary size-5"
                            aria-hidden="true"
                        />
                        <h2 class="font-semibold">Matériel individuel</h2>
                    </div>
                    <div
                        v-if="filteredEquipment.length"
                        class="mt-4 grid max-h-[38rem] grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <label
                            v-for="item in filteredEquipment"
                            :key="item.id"
                            class="hover:bg-muted/50 flex min-h-16 items-start gap-3 rounded-lg border p-3"
                        >
                            <input
                                v-model="selectedEquipment"
                                type="checkbox"
                                :value="item.id"
                                class="accent-kizai-jade mt-1 size-4"
                            />
                            <span class="min-w-0">
                                <span
                                    class="text-primary font-mono text-xs font-semibold"
                                    >{{ item.asset_tag }}</span
                                >
                                <span class="block truncate font-medium">{{
                                    item.name
                                }}</span>
                            </span>
                        </label>
                    </div>
                    <EmptyState
                        v-else
                        title="Aucun matériel actif ne correspond à ce filtre."
                        :icon="QrCode"
                    />
                </section>

                <div
                    class="bg-background/95 sticky bottom-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 shadow-lg backdrop-blur"
                >
                    <p class="text-sm" aria-live="polite">
                        <strong>{{ selectedCount }}</strong>
                        <span class="text-muted-foreground">
                            sélectionné(s)</span
                        >
                        <span
                            v-if="hiddenSelectionCount"
                            class="text-muted-foreground"
                        >
                            · {{ hiddenSelectionCount }} masqué(s) par le filtre
                        </span>
                        <span
                            v-if="hasGroupSelection"
                            class="text-muted-foreground"
                        >
                            · plus le groupe choisi
                        </span>
                        <span
                            v-if="selectedCount > maximumLabels"
                            class="text-destructive ml-2"
                            >Maximum : {{ maximumLabels }}</span
                        >
                    </p>
                    <Button
                        type="submit"
                        size="lg"
                        :disabled="
                            processing ||
                            (selectedCount < 1 && !hasGroupSelection) ||
                            selectedCount > maximumLabels
                        "
                    >
                        <Spinner v-if="processing" data-icon="inline-start" />
                        <Printer v-else data-icon="inline-start" />{{
                            printButtonLabel
                        }}
                    </Button>
                </div>
            </Form>
        </main>
    </div>
</template>

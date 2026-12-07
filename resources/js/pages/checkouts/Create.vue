<script setup lang="ts">
import { Form, Link, router, useHttp } from '@inertiajs/vue3';
import {
    AlertCircle,
    AlertTriangle,
    Boxes,
    Camera,
    CheckCircle2,
    PackageCheck,
    Printer,
    Search,
    Trash2,
    X,
} from '@lucide/vue';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { PageHeader } from '@/components/application';
import ConditionSelect from '@/components/checkouts/ConditionSelect.vue';
import { custodyItemError } from '@/components/checkouts/custodyErrors';
import EvidencePhotoInput from '@/components/checkouts/EvidencePhotoInput.vue';
import { needsEvidencePhoto } from '@/components/checkouts/evidencePhotos';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import ProductionSelect from '@/components/productions/ProductionSelect.vue';
import MobileQrScanner from '@/components/scanning/MobileQrScanner.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useInstantItemSearch } from '@/composables/useInstantItemSearch';
import {
    destroy as clearCart,
    destroyEquipment as removeEquipment,
    destroyKit as removeKit,
    storeEquipment as addEquipment,
    storeKit as addKit,
} from '@/actions/App/Http/Controllers/CheckoutCartController';
import {
    create,
    lookup,
    store,
} from '@/actions/App/Http/Controllers/CheckoutController';
import { index as qrLabelsIndex } from '@/actions/App/Http/Controllers/QrLabelController';
import type { EquipmentCondition, ProductionOption } from '@/types';

type CheckoutSource = {
    type: 'equipment' | 'kit';
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    thumbnail_url: string | null;
    item_count: number;
};

type CheckoutItem = {
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    thumbnail_url: string | null;
    condition: EquipmentCondition;
    lifecycle_status: string;
    custody_status: string;
    category: { id: number; name: string } | null;
    current_location: { id: number; name: string } | null;
    source_kit: { id: string; asset_tag: string; name: string } | null;
    available: boolean;
    unavailable_reason: string | null;
    /** A van's fitted item that stays at the depot: the van leaves without it. */
    left_out: boolean;
};

type LookupResult = {
    type: 'equipment' | 'kit';
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    thumbnail_url: string | null;
    condition?: string;
    lifecycle_status?: string;
    custody_status?: string;
    archived_at?: string | null;
    item_count?: number;
};

type LookupResponse = {
    results: LookupResult[];
};

const props = defineProps<{
    cart: {
        station_id: number;
        sources: CheckoutSource[];
        items: CheckoutItem[];
        item_ids: string[];
        available_item_ids: string[];
        available_count: number;
        fingerprint: string;
    };
    defaults: {
        ends_at: string;
        responsible_user_id: number;
        production_id?: string | null;
    };
    /** Productions of the station the checkout may be linked to (empty without the permission to see them). */
    productions: ProductionOption[];
    members: Array<{ id: number; name: string }>;
    canManage: boolean;
    canCheckoutImmediately: boolean;
    canPrintLabels: boolean;
    timezone: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Scanner et sortir', href: create() }],
    },
});

const scanError = ref<string | null>(null);
const manualSearch = ref('');
const lookupResults = ref<LookupResult[]>([]);
const lookupError = ref<string | null>(null);
const lookupHttp = useHttp<Record<string, never>, LookupResponse>();
let activeLookup: Promise<LookupResponse> | null = null;
let lookupSequence = 0;
let lastRequestedSearch = '';

const availableItems = computed(() =>
    props.cart.items.filter((item) => item.available),
);
const unavailableItems = computed(() =>
    props.cart.items.filter((item) => !item.available),
);

/**
 * Borrower and observed conditions are held in state: the checkout form re-renders when a submit starts
 * or fails, and a one-way `:value` binding would put both back on their defaults.
 */
const responsibleUserId = ref(props.defaults.responsible_user_id);
const conditions = reactive<Record<string, EquipmentCondition>>({});

/** Choosing a production fills in the destination while it is still empty; it never overwrites what was typed. */
const productionId = ref(props.defaults.production_id ?? '');
const destination = ref('');

function prefillFromProduction(): void {
    const production = props.productions.find(
        (candidate) => candidate.id === productionId.value,
    );

    if (production && !destination.value.trim()) {
        destination.value = [
            production.location_name,
            production.location_address,
        ]
            .filter(Boolean)
            .join(', ');
    }
}

watch(productionId, prefillFromProduction, { immediate: true });

/** Server rule: an observed condition that differs from the recorded one must be described in the note. */
function conditionDiffers(item: CheckoutItem): boolean {
    return (
        conditions[item.id] !== undefined &&
        conditions[item.id] !== item.condition
    );
}

/** Seed the recorded condition of items entering the cart; items already reviewed keep the user's choice. */
watch(
    availableItems,
    (items) => {
        for (const item of items) {
            if (!(item.id in conditions)) {
                conditions[item.id] = item.condition;
            }
        }
    },
    { immediate: true },
);

/**
 * Only same-origin Kizai asset URLs (`/scan/equipment/{ulid}` or `/scan/kits/{ulid}`) are followed.
 */
function openDecodedUrl(value: string): void {
    scanError.value = null;

    try {
        const url = new URL(value, window.location.origin);
        const allowedPath =
            /^\/scan\/(equipment\/[0-9a-hjkmnp-tv-z]{26}|kits\/[0-9a-hjkmnp-tv-z]{26})\/?$/i;

        if (
            url.origin !== window.location.origin ||
            !allowedPath.test(url.pathname)
        ) {
            scanError.value =
                'Ce code QR ne correspond pas à du matériel Kizai.';

            return;
        }

        router.visit(url.pathname);
    } catch {
        scanError.value = 'Ce code QR n’a pas pu être lu.';
    }
}

async function cancelActiveLookup(): Promise<void> {
    const request = activeLookup;

    if (!request) {
        return;
    }

    activeLookup = null;
    lookupHttp.cancel();
    await request.catch(() => undefined);
}

async function runAssetSearch(
    showMinimumLengthError = false,
    force = false,
): Promise<void> {
    const search = manualSearch.value.trim();
    const sequence = ++lookupSequence;

    lookupError.value = null;

    if (search.length < 2) {
        lastRequestedSearch = '';
        lookupResults.value = [];
        await cancelActiveLookup();

        if (sequence === lookupSequence && showMinimumLengthError) {
            lookupError.value = 'Saisissez au moins deux caractères.';
        }

        return;
    }

    if (!force && search === lastRequestedSearch) {
        return;
    }

    await cancelActiveLookup();

    if (sequence !== lookupSequence) {
        return;
    }

    lastRequestedSearch = search;
    lookupResults.value = [];

    const request = lookupHttp.submit(
        lookup({ query: { search } }),
    ) as Promise<LookupResponse>;
    activeLookup = request;

    try {
        const response = await request;

        if (activeLookup === request) {
            lookupResults.value = response.results;
        }
    } catch {
        if (activeLookup === request) {
            lastRequestedSearch = '';
            lookupError.value =
                'La recherche dans l’inventaire n’a pas pu aboutir.';
        }
    } finally {
        if (activeLookup === request) {
            activeLookup = null;
        }
    }
}

async function searchAssets(): Promise<void> {
    await runAssetSearch(true, true);
}

function addResult(result: LookupResult): void {
    router.visit(
        result.type === 'equipment'
            ? addEquipment(result.id)
            : addKit(result.id),
    );
}

function removeSource(source: CheckoutSource): void {
    router.visit(
        source.type === 'equipment'
            ? removeEquipment(source.id)
            : removeKit(source.id),
    );
}

function displayedStatus(item: CheckoutItem): string {
    if (!item.available && item.lifecycle_status !== 'active') {
        return item.lifecycle_status;
    }

    return item.available ? item.condition : item.custody_status;
}

useInstantItemSearch(manualSearch, () => {
    void runAssetSearch();
});

onBeforeUnmount(() => {
    activeLookup = null;
    lookupHttp.cancel();
});
</script>

<template>
    <div
        class="admin-page mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 p-4 pb-28 md:p-6 md:pb-12 lg:p-8"
    >
        <PageHeader
            title="Scanner et sortir"
            description="Scannez un matériel individuel ou un kit physique, confirmez son état et enregistrez la remise depuis votre téléphone."
        >
            <template v-if="canPrintLabels" #actions>
                <Button as-child variant="outline">
                    <Link :href="qrLabelsIndex()">
                        <Printer class="size-4" />Imprimer les étiquettes QR
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <section
            class="admin-panel bg-card grid gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
        >
            <MobileQrScanner
                denied-hint="Utilisez la recherche par identifiant."
                insecure-hint="Utilisez la caméra du téléphone ou la recherche par identifiant."
                @decoded="openDecodedUrl"
            />

            <div
                v-if="scanError"
                role="alert"
                class="bg-destructive/10 text-destructive flex gap-3 rounded-lg p-3 text-sm"
            >
                <AlertCircle class="mt-0.5 size-4 shrink-0" />{{ scanError }}
            </div>

            <form
                class="grid grid-cols-1 gap-3 border-t pt-4 sm:grid-cols-[1fr_auto]"
                @submit.prevent="searchAssets"
            >
                <label class="relative">
                    <span class="sr-only"
                        >Rechercher par identifiant ou nom</span
                    >
                    <Search
                        class="text-muted-foreground absolute top-3 left-3 size-4"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="manualSearch"
                        class="min-h-11 pl-9"
                        placeholder="Identifiant ou nom du matériel"
                    />
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    class="min-h-11"
                    :disabled="lookupHttp.processing"
                >
                    <Spinner v-if="lookupHttp.processing" />Rechercher dans
                    l’inventaire
                </Button>
            </form>
            <p v-if="lookupError" class="text-destructive text-sm">
                {{ lookupError }}
            </p>
            <div
                v-if="lookupResults.length"
                class="grid grid-cols-1 gap-2 sm:grid-cols-2"
            >
                <button
                    v-for="result in lookupResults"
                    :key="`${result.type}-${result.id}`"
                    type="button"
                    class="hover:border-primary hover:bg-primary/5 flex min-h-16 items-center justify-between gap-3 rounded-xl border p-3 text-left"
                    @click="addResult(result)"
                >
                    <CatalogImage
                        :src="result.thumbnail_url ?? result.image_url"
                        :alt="result.name"
                        :kind="result.type"
                        class="size-12 rounded-lg border"
                    />
                    <span class="min-w-0 flex-1">
                        <span
                            class="text-primary font-mono text-xs font-semibold"
                            >{{ result.asset_tag }}</span
                        >
                        <span class="block truncate font-medium">{{
                            result.name
                        }}</span>
                    </span>
                </button>
            </div>
        </section>

        <section
            class="admin-panel bg-card overflow-hidden rounded-xl border shadow-sm"
        >
            <div class="flex items-center justify-between gap-3 border-b p-5">
                <div>
                    <h2 class="font-semibold">Panier de sortie</h2>
                    <p class="text-muted-foreground mt-1 text-xs">
                        {{ cart.available_count }} sur {{ cart.items.length }}
                        éléments suivis disponibles
                    </p>
                </div>
                <Form v-if="cart.sources.length" v-bind="clearCart.form()">
                    <Button
                        type="submit"
                        variant="ghost"
                        size="sm"
                        class="text-destructive"
                    >
                        <Trash2 class="size-4" />Vider
                    </Button>
                </Form>
            </div>

            <div v-if="cart.sources.length" class="bg-muted/20 border-b p-4">
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="source in cart.sources"
                        :key="`${source.type}-${source.id}`"
                        type="button"
                        class="bg-background flex items-center gap-2 rounded-full border px-3 py-2 text-xs font-medium"
                        :aria-label="`Retirer ${source.asset_tag}`"
                        @click="removeSource(source)"
                    >
                        <Boxes
                            v-if="source.type === 'kit'"
                            class="text-primary size-3.5"
                        />
                        <PackageCheck v-else class="text-primary size-3.5" />
                        {{ source.asset_tag }} · {{ source.item_count }}
                        <X class="text-muted-foreground size-3.5" />
                    </button>
                </div>
            </div>

            <div v-if="cart.items.length" class="divide-y">
                <article
                    v-for="item in cart.items"
                    :key="item.id"
                    class="flex items-start gap-3 p-4 sm:p-5"
                >
                    <CatalogImage
                        :src="item.thumbnail_url ?? item.image_url"
                        :alt="item.name"
                        class="size-14 rounded-lg border"
                    />
                    <CheckCircle2
                        v-if="item.available"
                        class="text-kizai-jade mt-1 size-5 shrink-0"
                        aria-hidden="true"
                    />
                    <AlertTriangle
                        v-else-if="item.left_out"
                        class="text-kizai-mustard mt-1 size-5 shrink-0"
                        aria-hidden="true"
                    />
                    <AlertCircle
                        v-else
                        class="text-kizai-terracotta mt-1 size-5 shrink-0"
                        aria-hidden="true"
                    />
                    <div class="min-w-0 flex-1">
                        <div
                            class="flex flex-wrap items-start justify-between gap-2"
                        >
                            <div class="min-w-0">
                                <p
                                    class="text-primary font-mono text-xs font-semibold"
                                >
                                    {{ item.asset_tag }}
                                </p>
                                <p class="truncate font-medium">
                                    {{ item.name }}
                                </p>
                                <p class="text-muted-foreground mt-1 text-xs">
                                    {{
                                        item.source_kit?.name ??
                                        item.category?.name ??
                                        'Élément individuel'
                                    }}
                                    ·
                                    {{
                                        item.current_location?.name ??
                                        'Aucun emplacement'
                                    }}
                                </p>
                            </div>
                            <StatusBadge :value="displayedStatus(item)" />
                        </div>
                        <p
                            v-if="item.unavailable_reason"
                            class="mt-2 text-sm font-medium"
                            :class="
                                item.left_out
                                    ? 'text-kizai-mustard'
                                    : 'text-kizai-terracotta'
                            "
                        >
                            {{ item.unavailable_reason }}
                        </p>
                    </div>
                </article>
            </div>
            <div
                v-else
                class="text-muted-foreground grid place-items-center gap-3 p-10 text-center"
            >
                <Camera class="size-9" aria-hidden="true" />
                <p>Aucun matériel scanné pour le moment.</p>
            </div>
        </section>

        <Form
            v-if="cart.available_count"
            v-bind="store.form()"
            #default="{ errors, processing }"
            class="admin-panel bg-card grid min-w-0 gap-6 rounded-xl border p-5 shadow-sm sm:p-6"
        >
            <input
                type="hidden"
                name="manifest_fingerprint"
                :value="cart.fingerprint"
            />
            <section class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div v-if="productions.length" class="grid gap-2 sm:col-span-2">
                    <Label for="production_id">Production (facultatif)</Label>
                    <ProductionSelect
                        id="production_id"
                        v-model="productionId"
                        name="production_id"
                        :productions="productions"
                    />
                    <InputError :message="errors.production_id" />
                </div>
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="purpose">Objet</Label>
                    <Textarea
                        id="purpose"
                        name="purpose"
                        required
                        rows="3"
                        placeholder="Production, mission ou motif de la sortie du matériel"
                    />
                    <InputError :message="errors.purpose" />
                </div>
                <div class="grid gap-2">
                    <Label for="destination">Destination / plateau</Label>
                    <Input
                        id="destination"
                        v-model="destination"
                        name="destination"
                        required
                        maxlength="1000"
                        placeholder="Studio 2 ou lieu de tournage"
                    />
                    <InputError :message="errors.destination" />
                </div>
                <div class="grid gap-2">
                    <Label for="ends_at">Retour prévu</Label>
                    <Input
                        id="ends_at"
                        name="ends_at"
                        type="datetime-local"
                        required
                        :default-value="defaults.ends_at"
                    />
                    <p class="text-muted-foreground text-xs">{{ timezone }}</p>
                    <InputError :message="errors.ends_at" />
                </div>
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="responsible_user_id"
                        >Emprunteur responsable</Label
                    >
                    <NativeSelect
                        id="responsible_user_id"
                        v-model="responsibleUserId"
                        name="responsible_user_id"
                        required
                        class="min-h-11"
                        :disabled="!canManage"
                    >
                        <option
                            v-for="member in members"
                            :key="member.id"
                            :value="member.id"
                        >
                            {{ member.name }}
                        </option>
                    </NativeSelect>
                    <input
                        v-if="!canManage"
                        type="hidden"
                        name="responsible_user_id"
                        :value="defaults.responsible_user_id"
                    />
                    <InputError :message="errors.responsible_user_id" />
                </div>
            </section>

            <section
                v-if="canCheckoutImmediately"
                class="grid min-w-0 gap-4 border-t pt-5"
            >
                <div>
                    <h2 class="font-semibold">Confirmation de l’état</h2>
                    <p class="text-muted-foreground mt-1 text-xs">
                        Confirmez chaque élément disponible. Si son état diffère
                        de celui enregistré, ajoutez une note et une photo (la
                        note suffit pour un élément manquant).
                    </p>
                </div>
                <article
                    v-for="item in availableItems"
                    :key="item.id"
                    class="grid min-w-0 gap-4 rounded-xl border p-4"
                >
                    <input
                        type="hidden"
                        :name="`items[${item.id}][equipment_item_id]`"
                        :value="item.id"
                    />
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p
                                class="text-primary font-mono text-xs font-semibold"
                            >
                                {{ item.asset_tag }}
                            </p>
                            <p class="font-medium">{{ item.name }}</p>
                        </div>
                        <StatusBadge :value="item.condition" />
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <ConditionSelect
                            :id="`checkout-${item.id}-condition`"
                            v-model="conditions[item.id]"
                            :name="`items[${item.id}][condition]`"
                            label="État constaté"
                        />
                        <label class="grid min-w-0 gap-2 text-sm font-medium">
                            Note d’exception
                            <Input
                                :name="`items[${item.id}][notes]`"
                                class="font-normal"
                                maxlength="2000"
                                :required="conditionDiffers(item)"
                                placeholder="Obligatoire uniquement si l’état diffère"
                            />
                        </label>
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label
                            class="bg-muted/50 flex min-h-11 items-start gap-3 rounded-lg p-3 text-sm"
                        >
                            <input
                                type="checkbox"
                                :name="`items[${item.id}][condition_confirmed]`"
                                value="1"
                                required
                                class="accent-kizai-jade mt-0.5 size-4"
                            />
                            Je confirme l’état de cet élément.
                        </label>
                        <label
                            class="bg-muted/50 flex min-h-11 items-start gap-3 rounded-lg p-3 text-sm"
                        >
                            <input
                                type="hidden"
                                :name="`items[${item.id}][damage_acknowledged]`"
                                value="0"
                            />
                            <input
                                type="checkbox"
                                :name="`items[${item.id}][damage_acknowledged]`"
                                value="1"
                                :required="
                                    conditions[item.id] === 'damaged_usable'
                                "
                                class="accent-kizai-jade mt-0.5 size-4"
                            />
                            Je reconnais tout dommage utilisable enregistré.
                        </label>
                    </div>
                    <EvidencePhotoInput
                        :id="`checkout-${item.id}-photos`"
                        :name="`items[${item.id}][photos][]`"
                        label="Preuve photo d’un changement ou dommage"
                        :required="
                            needsEvidencePhoto(
                                conditions[item.id],
                                item.condition,
                            )
                        "
                    />
                    <InputError
                        :message="
                            custodyItemError(errors, item.id, [
                                'condition_confirmed',
                                'condition',
                                'notes',
                                'photos',
                                'damage_acknowledged',
                            ])
                        "
                    />
                </article>
            </section>

            <div
                v-else
                class="border-primary/20 bg-primary/5 rounded-xl border p-4"
            >
                <p class="font-semibold">
                    Remise par un responsable obligatoire
                </p>
                <p class="text-muted-foreground mt-1 text-sm">
                    Une réservation sera créée selon vos autorisations dans la
                    station. La garde du matériel ne changera pas avant une
                    remise autorisée.
                </p>
            </div>

            <InputError
                :message="errors.manifest ?? errors.items ?? errors.reservation"
            />
            <div
                class="bg-background/95 fixed inset-x-0 bottom-0 z-20 border-t p-3 backdrop-blur md:static md:border-0 md:bg-transparent md:p-0"
            >
                <div
                    class="mx-auto flex max-w-5xl items-center justify-between gap-3"
                >
                    <div class="hidden text-sm sm:block">
                        <strong>{{ cart.available_count }}</strong>
                        <span class="text-muted-foreground">
                            éléments prêts</span
                        >
                    </div>
                    <Button
                        type="submit"
                        size="lg"
                        class="min-h-12 w-full md:w-auto"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        <PackageCheck v-else class="size-5" />
                        {{
                            canCheckoutImmediately
                                ? 'Confirmer la sortie maintenant'
                                : 'Demander la réservation'
                        }}
                    </Button>
                </div>
            </div>
        </Form>

        <div
            v-if="unavailableItems.length && !cart.available_count"
            class="rounded-xl border border-dashed p-6 text-center"
        >
            <p class="font-semibold">
                Aucun matériel n’est disponible pour une sortie immédiate.
            </p>
            <p class="text-muted-foreground mt-1 text-sm">
                Retirez les sources bloquées ou modifiez la période de sortie,
                puis réessayez.
            </p>
        </div>
    </div>
</template>

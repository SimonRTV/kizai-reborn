<script setup lang="ts">
import { Link, router, useHttp } from '@inertiajs/vue3';
import { AlertCircle, Check, Plus, Search } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';
import {
    storeEquipment as addEquipment,
    storeKit as addKit,
} from '@/actions/App/Http/Controllers/CheckoutCartController';
import { lookup } from '@/actions/App/Http/Controllers/CheckoutController';
import {
    showEquipment,
    showKit,
} from '@/actions/App/Http/Controllers/ScanController';
import CatalogImage from '@/components/material/CatalogImage.vue';
import MobileQrScanner from '@/components/scanning/MobileQrScanner.vue';
import { parseScanLabel } from '@/components/scanning/parseScanLabel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useInstantItemSearch } from '@/composables/useInstantItemSearch';
import type { CheckoutCart, CheckoutSource } from '@/types';

const props = defineProps<{ cart: CheckoutCart; busy: boolean }>();
const emit = defineEmits<{ adding: [pending: boolean] }>();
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

const scanFeedback = ref<{ tone: 'success' | 'error'; message: string } | null>(
    null,
);
const stationReview = ref<string | null>(null);
const completedSearch = ref('');
const manualSearch = ref('');
const lookupResults = ref<LookupResult[]>([]);
const lookupError = ref<string | null>(null);
const lookupHttp = useHttp<Record<string, never>, LookupResponse>();
let activeLookup: Promise<LookupResponse> | null = null;
let lookupSequence = 0;
let lastRequestedSearch = '';

watch(
    () => props.cart.fingerprint,
    () => {
        scanFeedback.value = null;
        stationReview.value = null;
    },
);

function inCart(kind: CheckoutSource['type'], id: string): boolean {
    return kind === 'equipment'
        ? props.cart.item_ids.includes(id)
        : props.cart.sources.some(
              (source) => source.type === 'kit' && source.id === id,
          );
}

function addAsset(
    kind: CheckoutSource['type'],
    id: string,
    scanned = false,
): void {
    if (props.busy) {
        return;
    }

    stationReview.value = null;
    if (
        inCart(kind, id) &&
        !(
            scanned &&
            kind === 'equipment' &&
            props.cart.items.find((item) => item.id === id)?.custody_status ===
                'checked_out'
        )
    ) {
        scanFeedback.value = {
            tone: 'success',
            message: 'Ce matériel figure déjà dans la liste.',
        };
        return;
    }
    emit('adding', true);
    scanFeedback.value = null;
    const failed = () => {
        scanFeedback.value = {
            tone: 'error',
            message:
                'Ajout impossible. Vérifiez le code et la connexion, puis réessayez.',
        };
        return false;
    };

    router.visit(kind === 'equipment' ? addEquipment(id) : addKit(id), {
        data: { continue_browsing: true, scanned },
        preserveScroll: true,
        preserveState: true,
        only: ['cart', 'defaults', 'errors'],
        onSuccess: (page) => {
            if (page.component === 'checkouts/Scan') {
                return;
            }
            const item = props.cart.items.find((entry) => entry.id === id);
            const source =
                props.cart.sources.find((entry) => entry.id === id) ??
                item?.source_kit;
            if (!source && !item) {
                failed();
                return;
            }
            if (item?.unavailable_reason) {
                scanFeedback.value = {
                    tone: 'error',
                    message: `${item.asset_tag} · ${item.unavailable_reason}`,
                };
                return;
            }
            const name = source?.name ?? item?.name;
            scanFeedback.value = {
                tone: 'success',
                message: `Dans la liste · ${name}`,
            };
        },
        onError: (errors) => {
            scanFeedback.value = {
                tone: 'error',
                message:
                    errors.station ?? 'Ce matériel n’a pas pu être ajouté.',
            };
            if (errors.station) {
                stationReview.value =
                    kind === 'equipment'
                        ? showEquipment.url(id)
                        : showKit.url(id);
            }
        },
        onHttpException: failed,
        onNetworkError: failed,
        onFinish: () => {
            emit('adding', false);
        },
    });
}

/** Only same-origin Kizai equipment and kit labels may add to the cart. */
function openDecodedUrl(value: string): void {
    stationReview.value = null;
    const label = parseScanLabel(value, window.location.origin);
    if (label) {
        addAsset(label.type, label.id, true);
        return;
    }
    scanFeedback.value = {
        tone: 'error',
        message: 'Ce code QR ne correspond pas à du matériel Kizai.',
    };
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
        completedSearch.value = '';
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
            completedSearch.value = search;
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

useInstantItemSearch(manualSearch, () => {
    void runAssetSearch();
});

onBeforeUnmount(() => {
    activeLookup = null;
    lookupHttp.cancel();
});
</script>

<template>
    <section
        class="admin-panel bg-card grid gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
    >
        <div>
            <h2 class="text-lg font-semibold">Ajouter le matériel</h2>
            <p class="text-muted-foreground mt-1 text-sm">
                Scannez les étiquettes des appareils et des kits, ou recherchez
                leur nom.
            </p>
        </div>
        <MobileQrScanner
            continuous
            :busy="busy"
            :feedback="scanFeedback"
            denied-hint="Utilisez la recherche par identifiant."
            insecure-hint="Utilisez la caméra du téléphone ou la recherche par identifiant."
            @decoded="openDecodedUrl"
        />
        <div
            v-if="scanFeedback"
            role="status"
            class="flex flex-wrap items-center gap-2 text-sm"
            :class="
                scanFeedback.tone === 'error'
                    ? 'text-destructive'
                    : 'text-primary'
            "
        >
            <AlertCircle
                v-if="scanFeedback.tone === 'error'"
                class="size-4"
            /><Check v-else class="size-4" />
            {{ scanFeedback.message }}
            <Link
                v-if="stationReview"
                class="font-semibold underline"
                :href="stationReview"
                >Vérifier la station</Link
            >
        </div>

        <form
            class="grid grid-cols-1 gap-3 border-t pt-4 sm:grid-cols-[1fr_auto]"
            @submit.prevent="searchAssets"
        >
            <label class="relative">
                <span class="sr-only">Rechercher par identifiant ou nom</span>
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
                :disabled="busy || inCart(result.type, result.id)"
                @click="addAsset(result.type, result.id)"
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
                <span
                    v-if="inCart(result.type, result.id)"
                    class="text-primary flex items-center gap-1 text-xs"
                    ><Check class="size-4" />Ajouté</span
                >
                <Plus v-else class="text-primary size-4" aria-label="Ajouter" />
            </button>
        </div>
        <p
            v-else-if="
                completedSearch &&
                completedSearch === manualSearch.trim() &&
                !lookupHttp.processing &&
                !lookupError
            "
            role="status"
            class="text-muted-foreground text-sm"
        >
            Aucun matériel ni kit trouvé pour « {{ completedSearch }} ».
        </p>
    </section>
</template>

<script setup lang="ts">
import { Form, Link, useHttp } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    Ban,
    CheckCircle2,
    CloudOff,
    MapPin,
    PackageSearch,
    RefreshCw,
    Search,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InventoryAuditController from '@/actions/App/Http/Controllers/InventoryAuditController';
import { PageHeader } from '@/components/application';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import PwaInstallButton from '@/components/PwaInstallButton.vue';
import MobileQrScanner from '@/components/scanning/MobileQrScanner.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOfflineScanQueue } from '@/composables/useOfflineScanQueue';
import type { InventoryAudit, InventoryAuditItem } from '@/types';

type AuditProgress = {
    items: InventoryAuditItem[];
    expected_count: number;
    scanned_count: number;
    remaining_count: number;
    discrepancy_count: number;
    /** Asset tags of missing equipment this scan found again and put back in service. */
    reactivated_asset_tags?: string[];
};

const props = defineProps<{
    audit: InventoryAudit;
    isOpen: boolean;
    isCancelled: boolean;
    timezone: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Inventaires physiques',
                href: InventoryAuditController.index(),
            },
        ],
    },
});

const items = ref<InventoryAuditItem[]>([...props.audit.items]);
const manualCode = ref('');
const message = ref<string | null>(null);
const scanError = ref<string | null>(null);
const reactivatedAssetTags = ref<string[]>([]);
const scanHttp = useHttp<{ code: string }, AuditProgress>({ code: '' });

watch(
    () => props.audit.items,
    (auditItems) => {
        items.value = [...auditItems];
    },
);

const expectedItems = computed(() =>
    items.value.filter((item) => item.expected),
);
const scannedCount = computed(
    () => items.value.filter((item) => item.scanned_at).length,
);
const pendingItems = computed(() =>
    items.value.filter((item) => item.result === 'pending'),
);
const movedItems = computed(() =>
    items.value.filter((item) => item.result === 'moved'),
);
const unknownItems = computed(() =>
    items.value.filter((item) => item.result === 'unknown'),
);
const presentItems = computed(() =>
    items.value.filter((item) => item.result === 'present'),
);
const missingItems = computed(() =>
    items.value.filter((item) => item.result === 'missing'),
);
const discrepancyCount = computed(
    () =>
        movedItems.value.length +
        unknownItems.value.length +
        missingItems.value.length,
);
const progressPercent = computed(() =>
    expectedItems.value.length
        ? Math.round(
              ((expectedItems.value.length - pendingItems.value.length) /
                  expectedItems.value.length) *
                  100,
          )
        : 100,
);

const dateFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.timezone,
});

const scanFailedMessage = 'Ce scan n’a pas pu être enregistré.';

/** A scan the server answered and refused (unknown code, closed inventory…). */
class ScanRejectedError extends Error {}

let lastSubmission: Promise<unknown> = Promise.resolve();

async function sendCode(code: string): Promise<void> {
    scanHttp.code = code;
    scanHttp.clearErrors();
    const response = (await scanHttp.submit(
        InventoryAuditController.scan(props.audit),
    )) as AuditProgress | undefined;

    // A validation error resolves without a payload and fills `scanHttp.errors`. The reason is read here,
    // before the next queued scan starts and replaces the errors of the shared request state.
    if (!response) {
        const errors = scanHttp.errors as Record<string, string | undefined>;

        throw new ScanRejectedError(
            errors.code ?? errors.inventory_audit ?? scanFailedMessage,
        );
    }

    items.value = response.items;
    reactivatedAssetTags.value = response.reactivated_asset_tags ?? [];
}

/**
 * Sends the scans one after the other: the continuous scanner can read two labels within the same
 * second, and a second submission would otherwise cancel the one in flight.
 */
function submitCode(code: string): Promise<void> {
    const submission = lastSubmission.then(() => sendCode(code));
    lastSubmission = submission.catch(() => undefined);

    return submission;
}

const queue = useOfflineScanQueue(`audit:${props.audit.id}`, submitCode);

/** Outcome of the last scan, repeated over the camera preview while scanning labels in a row. */
const scanFeedback = computed(() => {
    if (scanError.value) {
        return { tone: 'error' as const, message: scanError.value };
    }

    return message.value
        ? { tone: 'success' as const, message: message.value }
        : null;
});

function submittedMessage(): string {
    if (!reactivatedAssetTags.value.length) {
        return 'Scan rapproché avec la liste attendue.';
    }

    return reactivatedAssetTags.value.length === 1
        ? `${reactivatedAssetTags.value[0]} était déclaré manquant : il est retrouvé et remis en service.`
        : `${reactivatedAssetTags.value.join(', ')} étaient déclarés manquants : ils sont retrouvés et remis en service.`;
}

async function recordCode(code: string): Promise<void> {
    const normalized = code.trim();

    if (!normalized) {
        scanError.value = 'Saisissez ou scannez un code.';

        return;
    }

    scanError.value = null;
    message.value = null;
    reactivatedAssetTags.value = [];

    try {
        const result = await queue.stageOrSubmit(normalized);
        manualCode.value = '';
        message.value =
            result === 'staged'
                ? 'Scan conservé sur cet appareil jusqu’au retour du réseau.'
                : submittedMessage();
    } catch (error) {
        scanError.value =
            error instanceof ScanRejectedError
                ? error.message
                : scanFailedMessage;
    }
}
</script>

<template>
    <div
        class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 pb-28 md:p-6 md:pb-12 lg:p-8"
    >
        <div>
            <Button as-child variant="ghost" size="sm" class="-ml-3">
                <Link :href="InventoryAuditController.index()"
                    ><ArrowLeft class="size-4" />Inventaires</Link
                >
            </Button>
        </div>

        <PageHeader :title="audit.name">
            <template #badge>
                <StatusBadge :value="audit.status" />
            </template>
            <template #meta>
                <p
                    class="text-muted-foreground flex items-center gap-1 text-sm"
                >
                    <MapPin class="size-4" aria-hidden="true" />{{
                        audit.location.name
                    }}
                    · {{ dateFormatter.format(new Date(audit.started_at)) }}
                </p>
            </template>
            <template v-if="isOpen" #actions>
                <PwaInstallButton />
            </template>
        </PageHeader>

        <p
            v-if="isCancelled"
            class="bg-muted text-muted-foreground flex items-start gap-2 rounded-2xl border p-4 text-sm"
            role="status"
        >
            <Ban class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            Cet inventaire a été annulé : aucun écart n’a été reporté sur le
            matériel. Démarrez un nouvel inventaire pour contrôler cet
            emplacement.
        </p>

        <section
            class="admin-panel bg-card grid gap-4 rounded-2xl border p-5 shadow-sm"
            aria-label="Progression de l’inventaire"
        >
            <div class="grid grid-cols-3 gap-3 text-center">
                <div>
                    <strong class="block text-2xl tabular-nums">{{
                        expectedItems.length
                    }}</strong>
                    <span class="text-muted-foreground text-xs">attendus</span>
                </div>
                <div>
                    <strong class="text-primary block text-2xl tabular-nums">{{
                        scannedCount
                    }}</strong>
                    <span class="text-muted-foreground text-xs">scannés</span>
                </div>
                <div>
                    <strong
                        class="text-kizai-terracotta block text-2xl tabular-nums"
                        >{{ discrepancyCount }}</strong
                    >
                    <span class="text-muted-foreground text-xs">écarts</span>
                </div>
            </div>
            <div
                v-if="isOpen"
                class="bg-muted h-2 overflow-hidden rounded-full"
                role="progressbar"
                :aria-valuenow="progressPercent"
                aria-valuemin="0"
                aria-valuemax="100"
            >
                <div
                    class="bg-primary h-full rounded-full transition-all"
                    :style="{ width: `${progressPercent}%` }"
                ></div>
            </div>
        </section>

        <section
            v-if="isOpen"
            class="admin-panel bg-card grid gap-4 rounded-2xl border p-4 shadow-sm sm:p-5"
        >
            <MobileQrScanner
                continuous
                :feedback="scanFeedback"
                @decoded="recordCode"
            />
            <form
                class="grid gap-3 border-t pt-4 sm:grid-cols-[1fr_auto]"
                @submit.prevent="recordCode(manualCode)"
            >
                <label class="relative">
                    <span class="sr-only">Identifiant du matériel ou kit</span>
                    <Search
                        class="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="manualCode"
                        class="min-h-11 pl-9"
                        placeholder="Identifiant du matériel ou du kit"
                        autocomplete="off"
                    />
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    class="min-h-11"
                    :disabled="scanHttp.processing"
                >
                    <Spinner v-if="scanHttp.processing" />Enregistrer le scan
                </Button>
            </form>
            <p v-if="message" class="text-primary text-sm" role="status">
                {{ message }}
            </p>
            <p v-if="scanError" class="text-destructive text-sm" role="alert">
                {{ scanError }}
            </p>
        </section>

        <section
            v-if="queue.pendingCodes.value.length"
            class="grid gap-3 rounded-2xl border border-amber-500/30 bg-amber-500/5 p-5"
        >
            <div class="flex items-start gap-3">
                <CloudOff
                    class="mt-0.5 size-5 shrink-0 text-amber-700"
                    aria-hidden="true"
                />
                <div class="flex-1">
                    <h2 class="font-semibold">
                        {{ queue.pendingCodes.value.length }} scans hors ligne
                    </h2>
                    <p class="text-muted-foreground text-xs">
                        Le rapprochement final reste bloqué tant qu’ils n’ont
                        pas été vérifiés par le serveur.
                    </p>
                    <p
                        v-if="queue.syncError.value"
                        class="text-destructive mt-1 text-xs"
                        role="alert"
                    >
                        {{ queue.syncError.value }}
                    </p>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="queue.syncing.value"
                    @click="queue.syncNow"
                >
                    <RefreshCw class="size-4" />Synchroniser
                </Button>
            </div>
            <div
                v-for="(code, pendingIndex) in queue.pendingCodes.value"
                :key="`${code}-${pendingIndex}`"
                class="bg-background flex items-center justify-between rounded-lg p-2 text-xs"
            >
                <span class="truncate font-mono">{{ code }}</span>
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    @click="queue.removePending(pendingIndex)"
                >
                    <Trash2 class="size-4" /><span class="sr-only"
                        >Retirer le scan</span
                    >
                </Button>
            </div>
        </section>

        <section
            v-if="movedItems.length || unknownItems.length"
            class="border-kizai-terracotta/30 bg-kizai-terracotta/5 grid gap-4 rounded-2xl border p-5"
        >
            <div class="flex items-start gap-3">
                <AlertTriangle
                    class="text-kizai-terracotta mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div>
                    <h2 class="font-semibold">Écarts trouvés</h2>
                    <p class="text-muted-foreground text-xs">
                        Aucun emplacement n’est modifié avant le rapprochement
                        final explicite.
                    </p>
                </div>
            </div>
            <article
                v-for="item in movedItems"
                :key="item.id"
                class="bg-background flex items-center gap-3 rounded-xl border p-3"
            >
                <CatalogImage
                    :src="item.equipment_item?.thumbnail_url"
                    :alt="item.equipment_item?.name ?? 'Matériel'"
                    class="size-12 rounded-lg border"
                />
                <div class="min-w-0 flex-1">
                    <p class="text-primary font-mono text-xs">
                        {{ item.equipment_item?.asset_tag }}
                    </p>
                    <p class="truncate font-medium">
                        {{ item.equipment_item?.name }}
                    </p>
                    <p class="text-muted-foreground text-xs">
                        Enregistré à
                        {{
                            item.equipment_item?.current_location?.name ??
                            'aucun emplacement'
                        }}
                    </p>
                </div>
            </article>
            <article
                v-for="item in unknownItems"
                :key="item.id"
                class="bg-background rounded-xl border p-3 text-sm break-all"
            >
                Code inconnu :
                <strong class="font-mono">{{ item.raw_code }}</strong>
            </article>
        </section>

        <section
            class="admin-panel bg-card overflow-hidden rounded-2xl border shadow-sm"
        >
            <div class="flex items-start justify-between gap-3 border-b p-5">
                <div>
                    <h2 class="font-semibold">Liste attendue</h2>
                    <p class="text-muted-foreground mt-1 text-xs">
                        {{ presentItems.length }} présents ·
                        {{ pendingItems.length }} restent à vérifier
                    </p>
                </div>
                <PackageSearch class="text-primary size-5" aria-hidden="true" />
            </div>
            <div class="divide-y">
                <article
                    v-for="item in expectedItems"
                    :key="item.id"
                    class="flex items-center gap-3 p-4"
                    :class="{ 'bg-primary/5': item.result === 'present' }"
                >
                    <CatalogImage
                        :src="item.equipment_item?.thumbnail_url"
                        :alt="item.equipment_item?.name ?? 'Matériel'"
                        class="size-11 rounded-lg border"
                    />
                    <div class="min-w-0 flex-1">
                        <p class="text-primary font-mono text-xs font-semibold">
                            {{ item.equipment_item?.asset_tag }}
                        </p>
                        <p class="truncate font-medium">
                            {{ item.equipment_item?.name }}
                        </p>
                    </div>
                    <span
                        v-if="item.result === 'present'"
                        class="text-primary flex items-center gap-1 text-xs"
                        ><CheckCircle2 class="size-4" />Présent</span
                    >
                    <StatusBadge v-else :value="item.result" />
                </article>
                <p
                    v-if="!expectedItems.length"
                    class="text-muted-foreground p-5 text-sm"
                >
                    Aucun matériel n’était attendu à cet emplacement.
                </p>
            </div>
        </section>

        <div
            v-if="isOpen"
            class="flex flex-wrap items-center justify-end gap-3"
        >
            <AlertDialog>
                <AlertDialogTrigger as-child>
                    <Button type="button" size="lg" variant="outline">
                        <Ban class="size-4" />Annuler l’inventaire
                    </Button>
                </AlertDialogTrigger>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle
                            >Annuler cet inventaire ?</AlertDialogTitle
                        >
                        <AlertDialogDescription>
                            Les scans déjà enregistrés sont conservés pour
                            mémoire, mais aucun écart ne sera reporté sur le
                            matériel. L’emplacement pourra être contrôlé par un
                            nouvel inventaire.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <Form
                        v-bind="InventoryAuditController.cancel.form(audit)"
                        #default="{ errors, processing }"
                        class="grid gap-4"
                    >
                        <p
                            v-if="errors.inventory_audit"
                            class="text-destructive text-sm"
                            role="alert"
                        >
                            {{ errors.inventory_audit }}
                        </p>
                        <AlertDialogFooter>
                            <AlertDialogCancel :disabled="processing"
                                >Continuer le scan</AlertDialogCancel
                            >
                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="processing"
                            >
                                <Spinner v-if="processing" />Annuler
                                l’inventaire
                            </Button>
                        </AlertDialogFooter>
                    </Form>
                </AlertDialogContent>
            </AlertDialog>
            <AlertDialog>
                <AlertDialogTrigger as-child>
                    <Button
                        size="lg"
                        :disabled="queue.pendingCodes.value.length > 0"
                    >
                        Terminer et rapprocher
                    </Button>
                </AlertDialogTrigger>
                <AlertDialogContent
                    class="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle
                            >Terminer l’inventaire ?</AlertDialogTitle
                        >
                        <AlertDialogDescription>
                            Les éléments attendus non scannés deviendront des
                            écarts « manquants ». Cochez uniquement les
                            corrections à reporter dans l’état opérationnel du
                            matériel.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <Form
                        v-bind="InventoryAuditController.complete.form(audit)"
                        #default="{ errors, processing }"
                        class="grid gap-5"
                    >
                        <fieldset v-if="movedItems.length" class="grid gap-2">
                            <legend class="mb-2 text-sm font-semibold">
                                Déplacer vers {{ audit.location.name }}
                            </legend>
                            <label
                                v-for="item in movedItems"
                                :key="`move-${item.id}`"
                                class="flex items-start gap-3 rounded-lg border p-3 text-sm"
                            >
                                <input
                                    v-if="item.equipment_item_id"
                                    type="checkbox"
                                    name="move_equipment_item_ids[]"
                                    :value="item.equipment_item_id"
                                    class="accent-primary mt-1"
                                />
                                <span
                                    ><strong>{{
                                        item.equipment_item?.asset_tag
                                    }}</strong>
                                    · {{ item.equipment_item?.name }}</span
                                >
                            </label>
                        </fieldset>
                        <fieldset v-if="pendingItems.length" class="grid gap-2">
                            <legend class="mb-2 text-sm font-semibold">
                                Déclarer manquant dans le catalogue
                            </legend>
                            <label
                                v-for="item in pendingItems"
                                :key="`missing-${item.id}`"
                                class="flex items-start gap-3 rounded-lg border p-3 text-sm"
                            >
                                <input
                                    v-if="item.equipment_item_id"
                                    type="checkbox"
                                    name="missing_equipment_item_ids[]"
                                    :value="item.equipment_item_id"
                                    class="accent-primary mt-1"
                                />
                                <span
                                    ><strong>{{
                                        item.equipment_item?.asset_tag
                                    }}</strong>
                                    · {{ item.equipment_item?.name }}</span
                                >
                            </label>
                        </fieldset>
                        <p
                            v-if="
                                errors.inventory_audit ??
                                errors.move_equipment_item_ids ??
                                errors.missing_equipment_item_ids
                            "
                            class="text-destructive text-sm"
                            role="alert"
                        >
                            {{
                                errors.inventory_audit ??
                                errors.move_equipment_item_ids ??
                                errors.missing_equipment_item_ids
                            }}
                        </p>
                        <AlertDialogFooter>
                            <AlertDialogCancel :disabled="processing"
                                >Continuer le scan</AlertDialogCancel
                            >
                            <Button type="submit" :disabled="processing">
                                <Spinner v-if="processing" />Confirmer le
                                rapprochement
                            </Button>
                        </AlertDialogFooter>
                    </Form>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    </div>
</template>

<script setup lang="ts">
import { Form, Link, router, useRemember } from '@inertiajs/vue3';
import {
    AlertCircle,
    AlertTriangle,
    Boxes,
    CalendarDays,
    ClipboardList,
    MapPin,
    ScanLine,
    CheckCircle2,
    PackageCheck,
    Printer,
    Trash2,
    X,
} from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import { ConfirmationAction, PageHeader } from '@/components/application';
import ConditionSelect from '@/components/checkouts/ConditionSelect.vue';
import { custodyItemError } from '@/components/checkouts/custodyErrors';
import PlannedPickups from '@/components/checkouts/PlannedPickups.vue';
import type { PlannedPickup } from '@/components/checkouts/PlannedPickups.vue';
import EvidencePhotoInput from '@/components/checkouts/EvidencePhotoInput.vue';
import { needsEvidencePhoto } from '@/components/checkouts/evidencePhotos';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import ProductionSelect from '@/components/productions/ProductionSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import {
    destroy as clearCart,
    destroyEquipment as removeEquipment,
    destroyKit as removeKit,
} from '@/actions/App/Http/Controllers/CheckoutCartController';
import {
    create,
    store,
} from '@/actions/App/Http/Controllers/CheckoutController';
import { index as qrLabelsIndex } from '@/actions/App/Http/Controllers/QrLabelController';
import CheckoutItemPicker from '@/components/checkouts/CheckoutItemPicker.vue';
import type {
    CheckoutCart,
    CheckoutSource,
    CheckoutItem,
    EquipmentCondition,
    ProductionOption,
} from '@/types';

const props = defineProps<{
    cart: CheckoutCart;
    defaults: {
        ends_at: string;
        responsible_user_id: number;
        production_id?: string | null;
    };
    /** Productions of the station the checkout may be linked to (empty without the permission to see them). */
    productions: ProductionOption[];
    pickups: PlannedPickup[];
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

const mode = useRemember(
    ref<'walkup' | 'planned'>('walkup'),
    `checkout-mode:${props.cart.station_id}`,
);
const cartBusy = ref(false);
const clearDialogOpen = ref(false);
const availableItems = computed(() =>
    props.cart.items.filter((item) => item.available),
);
const unavailableItems = computed(() =>
    props.cart.items.filter((item) => !item.available),
);

const manifestItems = computed(() =>
    props.canCheckoutImmediately ? unavailableItems.value : props.cart.items,
);

/**
 * Borrower and observed conditions are held in state: the checkout form re-renders when a submit starts
 * or fails, and a one-way `:value` binding would put both back on their defaults.
 */
const responsibleUserId = ref(props.defaults.responsible_user_id);
const conditions = reactive<Record<string, EquipmentCondition>>({});

const confirmed = reactive<Record<string, boolean>>({});
const confirmedCount = computed(
    () => availableItems.value.filter((item) => confirmed[item.id]).length,
);
const productionId = ref(props.defaults.production_id ?? '');
const destination = ref('');
const purpose = ref('');
const endsAt = ref(props.defaults.ends_at);
const periodError = ref('');
const periodChanged = computed(() => endsAt.value !== props.defaults.ends_at);

watch(
    () => props.defaults.ends_at,
    (value, previous) => {
        if (endsAt.value === previous) {
            endsAt.value = value;
        }
    },
);

function reviewPeriod(): void {
    const requested = endsAt.value;
    periodError.value = '';
    cartBusy.value = true;
    router.visit(
        create({
            query: {
                ends_at: requested,
                production: props.defaults.production_id ?? undefined,
            },
        }),
        {
            only: ['cart', 'defaults', 'errors'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
            onSuccess: () => {
                if (props.defaults.ends_at !== requested) {
                    periodError.value =
                        'Choisissez une date de retour dans le futur.';
                }
            },
            onFinish: () => {
                cartBusy.value = false;
            },
        },
    );
}

const selectedProduction = computed(() =>
    props.productions.find((entry) => entry.id === productionId.value),
);
watch(
    selectedProduction,
    (production, previous) => {
        const location = (entry?: ProductionOption) =>
            [entry?.location_name, entry?.location_address]
                .filter(Boolean)
                .join(', ');
        if (
            !destination.value.trim() ||
            destination.value === location(previous)
        ) {
            destination.value = location(production);
        }
        if (!purpose.value.trim() || purpose.value === previous?.name) {
            purpose.value = production?.name ?? '';
        }
    },
    { immediate: true },
);

function conditionDiffers(item: CheckoutItem): boolean {
    return conditions[item.id] !== item.condition;
}

// A removed item or a newly recorded condition needs a fresh physical check.
watch(
    availableItems,
    (items, previous) => {
        const recorded = new Map(
            previous?.map((item) => [item.id, item.condition]),
        );
        const present = new Set(items.map((item) => item.id));
        for (const id of Object.keys(conditions)) {
            if (!present.has(id)) {
                delete conditions[id];
                delete confirmed[id];
            }
        }
        for (const item of items) {
            if (recorded.get(item.id) !== item.condition) {
                conditions[item.id] = item.condition;
                confirmed[item.id] = false;
            }
        }
    },
    { immediate: true },
);

function clearStaleChecks(errors: Record<string, string>): void {
    if (errors.manifest) {
        for (const item of availableItems.value) {
            confirmed[item.id] = false;
        }
    }
}

function removeSource(source: CheckoutSource): void {
    cartBusy.value = true;
    router.visit(
        source.type === 'equipment'
            ? removeEquipment(source.id)
            : removeKit(source.id),
        {
            data: { continue_browsing: true },
            preserveState: true,
            preserveScroll: true,
            only: ['cart', 'defaults', 'errors'],
            onFinish: () => {
                cartBusy.value = false;
            },
        },
    );
}

function emptyCart(): void {
    cartBusy.value = true;
    router.visit(clearCart(), {
        preserveState: false,
        onFinish: () => {
            cartBusy.value = false;
            clearDialogOpen.value = false;
        },
    });
}

function displayedStatus(item: CheckoutItem): string {
    if (!item.available && item.lifecycle_status !== 'active') {
        return item.lifecycle_status;
    }

    return item.available ? item.condition : item.custody_status;
}
</script>

<template>
    <div
        class="admin-page mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 p-4 pb-28 md:p-6 md:pb-12 lg:p-8"
    >
        <PageHeader title="Sortie de matériel">
            <template v-if="canPrintLabels" #actions>
                <Button as-child variant="ghost" size="sm">
                    <Link :href="qrLabelsIndex()"
                        ><Printer />Étiquettes QR</Link
                    >
                </Button>
            </template>
        </PageHeader>

        <fieldset
            class="grid min-w-0 grid-cols-2 gap-2 sm:gap-3"
            :disabled="cartBusy"
        >
            <legend class="sr-only">Type de sortie</legend>
            <label
                v-for="option in [
                    {
                        value: 'walkup',
                        label: 'Sortie sur place',
                        icon: ScanLine,
                    },
                    {
                        value: 'planned',
                        label: 'Sortie planifiée',
                        icon: CalendarDays,
                    },
                ] as const"
                :key="option.value"
                class="bg-card hover:bg-muted/40 has-checked:border-primary has-checked:bg-primary/5 has-checked:text-primary has-focus-visible:ring-ring flex min-h-14 cursor-pointer items-center gap-2 rounded-xl border px-3 text-sm font-semibold has-focus-visible:ring-2 sm:px-5 sm:text-base"
            >
                <input
                    v-model="mode"
                    type="radio"
                    name="checkout-mode"
                    :value="option.value"
                    class="sr-only"
                />
                <component :is="option.icon" class="size-5 shrink-0" />{{
                    option.label
                }}
            </label>
        </fieldset>

        <PlannedPickups
            v-if="mode === 'planned'"
            :pickups="pickups"
            :production-id="defaults.production_id"
            :timezone="timezone"
        />

        <div v-show="mode === 'walkup'" class="grid min-w-0 gap-5">
            <CheckoutItemPicker
                v-if="mode === 'walkup'"
                :cart="cart"
                :busy="cartBusy"
                @adding="cartBusy = $event"
            />

            <section
                v-if="cart.sources.length"
                class="admin-panel bg-card grid gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="font-semibold">Matériel sélectionné</h2>
                        <p class="text-muted-foreground text-sm">
                            {{ cart.available_count }} sur
                            {{ cart.items.length }} disponibles pour cette
                            sortie
                        </p>
                    </div>
                    <ConfirmationAction
                        v-model:open="clearDialogOpen"
                        title="Vider la liste de sortie ?"
                        description="Les appareils et les kits sélectionnés seront retirés de cette sortie."
                        confirm-label="Vider la liste"
                        :processing="cartBusy"
                        @confirm="emptyCart"
                    >
                        <template #trigger>
                            <Button
                                type="button"
                                variant="ghost"
                                :disabled="cartBusy"
                                class="min-h-11"
                                ><Trash2 />Vider</Button
                            >
                        </template>
                    </ConfirmationAction>
                </div>
                <form class="grid min-w-0 gap-2" @submit.prevent="reviewPeriod">
                    <Label for="ends_at"
                        >Retour prévu
                        <span class="text-muted-foreground font-normal"
                            >({{ timezone }})</span
                        ></Label
                    >
                    <div class="flex flex-wrap items-center gap-2">
                        <Input
                            id="ends_at"
                            v-model="endsAt"
                            type="datetime-local"
                            required
                            class="min-h-11 sm:w-auto"
                            :disabled="cartBusy"
                            @update:model-value="periodError = ''"
                        />
                        <Button
                            v-if="periodChanged"
                            type="submit"
                            variant="outline"
                            class="min-h-11"
                            :disabled="cartBusy"
                            >Vérifier la disponibilité</Button
                        >
                    </div>
                    <InputError
                        :message="periodError || $page.props.errors.ends_at"
                    />
                </form>
                <div>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="source in cart.sources"
                            :key="`${source.type}-${source.id}`"
                            type="button"
                            class="bg-background flex min-h-11 items-center gap-2 rounded-full border px-3 py-2 text-xs font-medium"
                            :disabled="cartBusy"
                            :aria-label="`Retirer ${source.name} (${source.asset_tag})`"
                            @click="removeSource(source)"
                        >
                            <Boxes
                                v-if="source.type === 'kit'"
                                class="text-primary size-3.5"
                            />
                            <PackageCheck
                                v-else
                                class="text-primary size-3.5"
                            />
                            {{ source.asset_tag
                            }}<template v-if="source.type === 'kit'">
                                · {{ source.item_count }} éléments</template
                            >
                            <X class="text-muted-foreground size-3.5" />
                        </button>
                    </div>
                </div>

                <div v-if="manifestItems.length" class="divide-y border-t">
                    <article
                        v-for="item in manifestItems"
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
                                    <p
                                        class="text-muted-foreground mt-1 text-xs"
                                    >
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
                <p
                    v-if="!cart.available_count"
                    class="text-muted-foreground rounded-lg border border-dashed p-4 text-sm"
                >
                    Aucun élément disponible. Vérifiez la date de retour ou
                    ajoutez un autre matériel.
                </p>
            </section>
            <div
                v-else
                class="text-muted-foreground flex items-center gap-3 rounded-xl border border-dashed p-5 text-sm"
            >
                <ClipboardList class="size-5 shrink-0" />La liste de sortie est
                vide.
            </div>
            <InputError
                :message="
                    $page.props.errors.manifest ??
                    $page.props.errors.items ??
                    $page.props.errors.reservation
                "
            />

            <Form
                v-if="cart.available_count"
                v-bind="store.form()"
                @start="cartBusy = true"
                @finish="cartBusy = false"
                @error="clearStaleChecks"
                #default="{ errors, processing }"
                class="admin-panel bg-card grid min-w-0 gap-6 rounded-xl border p-5 shadow-sm sm:p-6"
            >
                <input
                    type="hidden"
                    name="manifest_fingerprint"
                    :value="cart.fingerprint"
                />
                <input type="hidden" name="ends_at" :value="defaults.ends_at" />
                <section
                    v-if="canCheckoutImmediately"
                    class="grid min-w-0 gap-4"
                >
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-2"
                    >
                        <h2 class="text-lg font-semibold">
                            Vérification du matériel
                        </h2>
                        <p
                            aria-live="polite"
                            class="text-primary text-sm font-semibold"
                        >
                            {{ confirmedCount }} /
                            {{ cart.available_count }} vérifiés
                        </p>
                    </div>
                    <article
                        v-for="item in availableItems"
                        :key="`${item.id}-${item.condition}`"
                        class="grid min-w-0 gap-3 rounded-xl border p-4"
                        :class="{ 'border-primary/40': confirmed[item.id] }"
                    >
                        <input
                            type="hidden"
                            :name="`items[${item.id}][equipment_item_id]`"
                            :value="item.id"
                        />
                        <div class="flex items-start gap-3">
                            <CatalogImage
                                :src="item.thumbnail_url ?? item.image_url"
                                :alt="item.name"
                                class="size-14 rounded-lg border"
                            />
                            <div class="min-w-0 flex-1">
                                <p
                                    class="text-primary font-mono text-xs font-semibold"
                                >
                                    {{ item.asset_tag }}
                                </p>
                                <p class="font-semibold wrap-anywhere">
                                    {{ item.name }}
                                </p>
                                <p
                                    v-if="
                                        item.source_kit || item.current_location
                                    "
                                    class="text-muted-foreground mt-1 flex items-center gap-1 text-xs"
                                >
                                    <MapPin class="size-3 shrink-0" />{{
                                        [
                                            item.source_kit?.name,
                                            item.current_location?.name,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}
                                </p>
                            </div>
                        </div>
                        <label
                            class="bg-muted/50 flex min-h-12 cursor-pointer flex-wrap items-center gap-2 rounded-lg px-3 py-2 text-sm"
                        >
                            <input
                                v-model="confirmed[item.id]"
                                type="checkbox"
                                :name="`items[${item.id}][condition_confirmed]`"
                                value="1"
                                required
                                class="accent-kizai-jade size-5"
                            />
                            <span
                                >État vérifié
                                <span class="sr-only"
                                    >pour {{ item.name }}</span
                                ></span
                            >
                            <StatusBadge :value="conditions[item.id]" />
                        </label>
                        <label
                            v-if="conditions[item.id] === 'damaged_usable'"
                            class="flex min-h-11 items-center gap-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                :name="`items[${item.id}][damage_acknowledged]`"
                                value="1"
                                required
                                class="accent-kizai-jade size-5 shrink-0"
                            />
                            J’ai pris connaissance des dommages sur cet élément.
                        </label>
                        <details
                            class="min-w-0"
                            :open="
                                conditionDiffers(item) ||
                                !!custodyItemError(errors, item.id, [
                                    'condition',
                                    'notes',
                                    'photos',
                                ])
                            "
                        >
                            <summary
                                class="text-primary w-fit cursor-pointer py-3 text-sm font-medium"
                            >
                                Modifier l’état ou ajouter une note ou une photo
                            </summary>
                            <div class="grid min-w-0 gap-3 pt-2">
                                <ConditionSelect
                                    :id="`checkout-${item.id}-condition`"
                                    v-model="conditions[item.id]"
                                    :name="`items[${item.id}][condition]`"
                                    label="État constaté"
                                    @update:model-value="
                                        confirmed[item.id] = false
                                    "
                                />
                                <label class="grid gap-2 text-sm font-medium">
                                    {{
                                        conditionDiffers(item)
                                            ? 'Note sur le changement d’état (obligatoire)'
                                            : 'Note (facultatif)'
                                    }}
                                    <Input
                                        :name="`items[${item.id}][notes]`"
                                        class="min-h-11 font-normal"
                                        maxlength="2000"
                                        :required="conditionDiffers(item)"
                                    />
                                </label>
                                <EvidencePhotoInput
                                    :id="`checkout-${item.id}-photos`"
                                    :name="`items[${item.id}][photos][]`"
                                    label="Photos de l’élément"
                                    :required="
                                        needsEvidencePhoto(
                                            conditions[item.id],
                                            item.condition,
                                        )
                                    "
                                />
                            </div>
                        </details>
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
                        Une réservation sera créée selon vos autorisations dans
                        la station. La garde du matériel ne changera pas avant
                        une remise autorisée.
                    </p>
                </div>

                <section
                    class="grid grid-cols-1 gap-4 border-t pt-5 sm:grid-cols-2"
                >
                    <h2 class="text-lg font-semibold sm:col-span-2">
                        Détails de la sortie
                    </h2>
                    <div
                        v-if="productions.length"
                        class="grid gap-2 sm:col-span-2"
                    >
                        <Label for="production_id"
                            >Production (facultatif)</Label
                        >
                        <ProductionSelect
                            id="production_id"
                            v-model="productionId"
                            name="production_id"
                            :productions="productions"
                        />
                        <InputError :message="errors.production_id" />
                    </div>
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="purpose">Motif de la sortie</Label>
                        <Textarea
                            id="purpose"
                            v-model="purpose"
                            maxlength="4000"
                            name="purpose"
                            required
                            rows="2"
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

                <div
                    class="bg-background/95 fixed inset-x-0 bottom-0 z-20 border-t p-3 backdrop-blur md:static md:border-0 md:bg-transparent md:p-0"
                >
                    <div
                        class="mx-auto flex max-w-5xl items-center justify-between gap-3"
                    >
                        <p class="text-muted-foreground text-sm">
                            {{ cart.available_count }}
                            {{
                                cart.available_count === 1
                                    ? 'élément sélectionné'
                                    : 'éléments sélectionnés'
                            }}
                        </p>
                        <Button
                            type="submit"
                            size="lg"
                            class="min-h-12 flex-1 sm:flex-none"
                            :disabled="processing || cartBusy || periodChanged"
                        >
                            <Spinner v-if="processing" />
                            <PackageCheck v-else class="size-5" />
                            {{
                                canCheckoutImmediately
                                    ? 'Enregistrer la sortie'
                                    : 'Demander la réservation'
                            }}
                        </Button>
                    </div>
                </div>
            </Form>
        </div>
    </div>
</template>

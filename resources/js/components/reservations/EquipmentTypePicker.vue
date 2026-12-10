<script setup lang="ts">
import { Ban, Check, ChevronDown, Minus, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import { Button } from '@/components/ui/button';
import BlockingReservationsPopover from './BlockingReservationsPopover.vue';
import type {
    AvailabilityEquipment,
    AvailabilityEquipmentGroup,
    BlockingReservation,
    UnavailableAvailabilityEquipment,
} from './types';

/*
 * Free equipment by type: a quantity takes the first free units of the type, so nobody has to know
 * the asset tags. The quantity is read from the selection itself, and the units stay reachable
 * ("Choisir les unités") for whoever wants a precise one. Units that are booked, out or in maintenance
 * for the period stay listed with the reason, but cannot be picked; a type without any free unit shows
 * its reasons right away. A unit held by a reservation opens that reservation in a popover.
 */
const props = defineProps<{
    groups: AvailabilityEquipmentGroup[];
    selectedIds: ReadonlySet<string>;
    /** Station timezone the periods of the blocking reservations are shown in. */
    timezone: string;
}>();

const emit = defineEmits<{
    toggle: [item: AvailabilityEquipment];
}>();

const openGroups = ref(new Set<string>());

const categories = computed(() => {
    const byCategory = new Map<string, AvailabilityEquipmentGroup[]>();

    for (const group of props.groups) {
        const category = group.category ?? 'Sans catégorie';
        byCategory.set(category, [...(byCategory.get(category) ?? []), group]);
    }

    return [...byCategory.entries()].map(([name, groups]) => ({
        name,
        groups,
        availableCount: groups.reduce(
            (total, group) => total + group.available_count,
            0,
        ),
    }));
});

function modelLabel(group: AvailabilityEquipmentGroup): string {
    return [group.manufacturer, group.model].filter(Boolean).join(' ');
}

function title(group: AvailabilityEquipmentGroup): string {
    return (
        group.name ??
        (modelLabel(group) ||
            (group.items[0] ?? group.unavailable_items[0]).name)
    );
}

function subtitle(group: AvailabilityEquipmentGroup): string {
    return group.name ? modelLabel(group) : '';
}

function unitCount(count: number, label: string): string {
    return `${count} ${label}${count > 1 ? 's' : ''}`;
}

/** The reasons of a type, each with the asset tags it applies to and the reservations behind it. */
function unavailableReasons(group: AvailabilityEquipmentGroup): Array<{
    reason: string;
    assetTags: string;
    reservations: Array<BlockingReservation & { asset_tags?: string[] }>;
}> {
    const byReason = new Map<string, UnavailableAvailabilityEquipment[]>();

    for (const item of group.unavailable_items) {
        byReason.set(item.reason, [...(byReason.get(item.reason) ?? []), item]);
    }

    return [...byReason.entries()].map(([reason, items]) => ({
        reason,
        assetTags: items.map((item) => item.asset_tag).join(', '),
        reservations: [
            ...new Map(
                items
                    .flatMap((item) => item.reservations)
                    .map((reservation) => [reservation.id, reservation]),
            ).values(),
        ].map((reservation) => ({
            ...reservation,
            // Several units share the line: tell which ones each reservation holds.
            asset_tags:
                items.length > 1
                    ? items
                          .filter((item) =>
                              item.reservations.some(
                                  (held) => held.id === reservation.id,
                              ),
                          )
                          .map((item) => item.asset_tag)
                    : undefined,
        })),
    }));
}

function selectedUnits(
    group: AvailabilityEquipmentGroup,
): AvailabilityEquipment[] {
    return group.items.filter((item) => props.selectedIds.has(item.id));
}

function addUnit(group: AvailabilityEquipmentGroup): void {
    const next = group.items.find((item) => !props.selectedIds.has(item.id));

    if (next) {
        emit('toggle', next);
    }
}

function removeUnit(group: AvailabilityEquipmentGroup): void {
    const last = selectedUnits(group).at(-1);

    if (last) {
        emit('toggle', last);
    }
}

function toggleGroup(key: string): void {
    if (openGroups.value.has(key)) {
        openGroups.value.delete(key);
    } else {
        openGroups.value.add(key);
    }
}
</script>

<template>
    <div class="grid gap-6">
        <section
            v-for="category in categories"
            :key="category.name"
            class="grid gap-2"
            :aria-label="category.name"
        >
            <h4
                class="text-muted-foreground flex items-baseline justify-between gap-3 text-xs font-semibold tracking-wide uppercase"
            >
                <span>{{ category.name }}</span>
                <span class="font-normal normal-case"
                    >{{ category.availableCount }} disponible{{
                        category.availableCount > 1 ? 's' : ''
                    }}</span
                >
            </h4>
            <ul class="grid gap-2">
                <li
                    v-for="group in category.groups"
                    :key="group.key"
                    class="rounded-lg border transition"
                    :class="{
                        'border-primary bg-primary/5':
                            selectedUnits(group).length,
                        'bg-muted/40 border-dashed': !group.available_count,
                    }"
                >
                    <div class="flex flex-wrap items-center gap-3 p-3">
                        <CatalogImage
                            :src="group.image_url"
                            :alt="title(group)"
                            class="size-12 shrink-0 rounded-lg border"
                            :class="{
                                'opacity-60 grayscale': !group.available_count,
                            }"
                        />
                        <div class="min-w-32 flex-1 text-sm">
                            <p class="font-medium">
                                {{ title(group) }}
                            </p>
                            <p
                                v-if="subtitle(group)"
                                class="text-muted-foreground text-xs"
                            >
                                {{ subtitle(group) }}
                            </p>
                            <p
                                v-if="group.available_count"
                                class="text-xs font-medium"
                            >
                                {{
                                    unitCount(
                                        group.available_count,
                                        'disponible',
                                    )
                                }}
                                <span
                                    v-if="group.unavailable_items.length"
                                    class="text-kizai-terracotta"
                                >
                                    ·
                                    {{
                                        unitCount(
                                            group.unavailable_items.length,
                                            'indisponible',
                                        )
                                    }}
                                </span>
                            </p>
                            <div
                                v-if="group.unavailable_items.length"
                                class="mt-1 grid gap-1 text-xs"
                            >
                                <p
                                    v-if="!group.available_count"
                                    class="text-kizai-terracotta inline-flex items-center gap-1 font-semibold"
                                >
                                    <Ban
                                        class="size-3.5 shrink-0"
                                        aria-hidden="true"
                                    />
                                    Indisponible sur cette période
                                </p>
                                <div
                                    v-for="entry in unavailableReasons(group)"
                                    :key="entry.reason"
                                    class="flex flex-wrap items-center gap-x-2"
                                >
                                    <p class="text-muted-foreground">
                                        <span class="font-mono">{{
                                            entry.assetTags
                                        }}</span>
                                        · {{ entry.reason }}
                                    </p>
                                    <BlockingReservationsPopover
                                        :reservations="entry.reservations"
                                        :subject="entry.assetTags"
                                        :timezone="timezone"
                                    />
                                </div>
                            </div>
                            <button
                                v-if="group.available_count"
                                type="button"
                                class="text-primary mt-1 inline-flex min-h-6 items-center gap-1 text-xs font-medium"
                                :aria-expanded="openGroups.has(group.key)"
                                @click="toggleGroup(group.key)"
                            >
                                Choisir les unités
                                <ChevronDown
                                    class="size-3.5 transition"
                                    :class="{
                                        'rotate-180': openGroups.has(group.key),
                                    }"
                                    aria-hidden="true"
                                />
                            </button>
                        </div>
                        <div
                            v-if="group.available_count"
                            class="ml-auto flex shrink-0 items-center gap-1"
                            role="group"
                            :aria-label="`Quantité · ${title(group)}`"
                        >
                            <Button
                                type="button"
                                size="icon"
                                variant="outline"
                                class="size-11 sm:size-9"
                                :disabled="!selectedUnits(group).length"
                                :aria-label="`Retirer un ${title(group)}`"
                                @click="removeUnit(group)"
                            >
                                <Minus class="size-4" />
                            </Button>
                            <output
                                class="w-7 text-center text-sm font-semibold tabular-nums"
                                aria-live="polite"
                                >{{ selectedUnits(group).length }}</output
                            >
                            <Button
                                type="button"
                                size="icon"
                                variant="outline"
                                class="size-11 sm:size-9"
                                :disabled="
                                    selectedUnits(group).length >=
                                    group.available_count
                                "
                                :aria-label="`Ajouter un ${title(group)}`"
                                @click="addUnit(group)"
                            >
                                <Plus class="size-4" />
                            </Button>
                        </div>
                    </div>
                    <div
                        v-if="openGroups.has(group.key)"
                        class="grid grid-cols-1 gap-2 border-t p-3 sm:grid-cols-2"
                        role="group"
                        :aria-label="`Unités · ${title(group)}`"
                    >
                        <button
                            v-for="item in group.items"
                            :key="item.id"
                            type="button"
                            class="bg-background hover:border-primary flex min-h-11 items-center gap-2 rounded-lg border p-2 text-left text-xs"
                            :class="{
                                'border-primary': selectedIds.has(item.id),
                            }"
                            :aria-pressed="selectedIds.has(item.id)"
                            @click="emit('toggle', item)"
                        >
                            <span class="min-w-0 flex-1">
                                <span
                                    class="text-primary font-mono font-semibold"
                                    >{{ item.asset_tag }}</span
                                >
                                <span class="block truncate">{{
                                    item.name
                                }}</span>
                                <span class="text-muted-foreground block">{{
                                    item.location ?? 'Aucun emplacement'
                                }}</span>
                            </span>
                            <Check
                                v-if="selectedIds.has(item.id)"
                                class="text-primary size-4 shrink-0"
                                aria-hidden="true"
                            />
                        </button>
                        <div
                            v-for="item in group.unavailable_items"
                            :key="item.id"
                            class="bg-muted/40 flex min-h-11 items-center gap-2 rounded-lg border border-dashed p-2 text-xs"
                        >
                            <span class="min-w-0 flex-1">
                                <span
                                    class="text-muted-foreground font-mono font-semibold"
                                    >{{ item.asset_tag }}</span
                                >
                                <span
                                    class="text-muted-foreground block truncate"
                                    >{{ item.name }}</span
                                >
                                <span
                                    class="text-kizai-terracotta block font-medium"
                                    >Indisponible · {{ item.reason }}</span
                                >
                                <BlockingReservationsPopover
                                    :reservations="item.reservations"
                                    :subject="item.asset_tag"
                                    :timezone="timezone"
                                />
                            </span>
                            <Ban
                                class="text-kizai-terracotta size-4 shrink-0"
                                aria-hidden="true"
                            />
                        </div>
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>

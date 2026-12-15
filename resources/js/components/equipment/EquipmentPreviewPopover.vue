<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Eye, Handshake } from '@lucide/vue';
import { computed } from 'vue';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import { show as kitShow } from '@/actions/App/Http/Controllers/KitController';
import WarrantyBadge from '@/components/equipment/WarrantyBadge.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { EquipmentItem } from '@/types';

/**
 * Eye button that previews an equipment item from a catalog card: everything the compact card
 * truncates or hides, without leaving the list. It only shows what the list already received.
 */
const props = defineProps<{ item: EquipmentItem }>();

const dateFormatter = new Intl.DateTimeFormat('fr-CH', { dateStyle: 'medium' });

/** Formats a `Y-m-d` date in local time, so the day does not shift with the time zone. */
function formatDate(value: string): string {
    const [year, month, day] = value.slice(0, 10).split('-').map(Number);

    return dateFormatter.format(new Date(year, month - 1, day));
}

const modelLabel = computed(() =>
    [props.item.manufacturer, props.item.model].filter(Boolean).join(' '),
);
const details = computed(() =>
    [
        { label: 'Catégorie', value: props.item.category?.name },
        {
            label: 'Emplacement',
            value: props.item.current_location?.name ?? 'Non attribué',
        },
        { label: 'N° de série', value: props.item.serial_number },
        {
            label: 'Acquis le',
            value: props.item.acquired_on
                ? formatDate(props.item.acquired_on)
                : null,
        },
        {
            label: 'Retour au loueur',
            value: props.item.rental_due_back_on
                ? formatDate(props.item.rental_due_back_on)
                : null,
        },
    ].filter((detail) => detail.value),
);
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                title="Aperçu"
                :aria-label="`Aperçu de ${item.asset_tag}`"
            >
                <Eye aria-hidden="true" />
            </Button>
        </PopoverTrigger>
        <PopoverContent align="end" class="w-80 p-0">
            <div class="flex items-start gap-3 p-4">
                <CatalogImage
                    :src="item.image_url ?? item.thumbnail_url"
                    :alt="item.name"
                    class="w-24 rounded-lg border"
                />
                <div class="min-w-0 flex-1 wrap-anywhere">
                    <p
                        class="text-primary font-mono text-xs font-semibold tracking-wider"
                    >
                        {{ item.asset_tag }}
                    </p>
                    <p class="mt-0.5 leading-snug font-semibold">
                        {{ item.name }}
                    </p>
                    <p
                        v-if="modelLabel"
                        class="text-muted-foreground mt-0.5 text-sm"
                    >
                        {{ modelLabel }}
                    </p>
                </div>
            </div>

            <dl class="grid grid-cols-3 gap-2 border-t px-4 py-3">
                <div class="min-w-0">
                    <dt
                        class="text-muted-foreground text-[0.65rem] font-medium tracking-wide uppercase"
                    >
                        Cycle de vie
                    </dt>
                    <dd class="mt-1">
                        <StatusBadge
                            :status="item.lifecycle_status"
                            class="h-auto max-w-full text-center whitespace-normal!"
                        />
                    </dd>
                </div>
                <div class="min-w-0">
                    <dt
                        class="text-muted-foreground text-[0.65rem] font-medium tracking-wide uppercase"
                    >
                        Garde
                    </dt>
                    <dd class="mt-1">
                        <StatusBadge
                            :status="item.custody_status"
                            class="h-auto max-w-full text-center whitespace-normal!"
                        />
                    </dd>
                </div>
                <div class="min-w-0">
                    <dt
                        class="text-muted-foreground text-[0.65rem] font-medium tracking-wide uppercase"
                    >
                        État
                    </dt>
                    <dd class="mt-1">
                        <StatusBadge
                            :status="item.condition"
                            class="h-auto max-w-full text-center whitespace-normal!"
                        />
                    </dd>
                </div>
            </dl>

            <div
                v-if="item.is_external_rental || item.warranty_until"
                class="flex flex-wrap gap-1.5 border-t px-4 py-3"
            >
                <Badge
                    v-if="item.is_external_rental"
                    variant="outline"
                    class="border-kizai-mustard/50 text-kizai-mustard"
                >
                    <Handshake aria-hidden="true" />Location externe
                </Badge>
                <WarrantyBadge :warranty-until="item.warranty_until" />
            </div>

            <dl class="grid gap-1.5 border-t px-4 py-3 text-sm">
                <div
                    v-for="detail in details"
                    :key="detail.label"
                    class="grid grid-cols-[7rem_minmax(0,1fr)] gap-2"
                >
                    <dt class="text-muted-foreground">{{ detail.label }}</dt>
                    <dd class="font-medium wrap-anywhere">
                        {{ detail.value }}
                    </dd>
                </div>
                <div class="grid grid-cols-[7rem_minmax(0,1fr)] gap-2">
                    <dt class="text-muted-foreground">Kit</dt>
                    <dd class="font-medium wrap-anywhere">
                        <template v-if="item.kits?.length">
                            <Link
                                v-for="kit in item.kits"
                                :key="kit.id"
                                :href="kitShow(kit.id)"
                                class="hover:text-primary block underline-offset-4 hover:underline"
                            >
                                {{ kit.name }}
                            </Link>
                        </template>
                        <template v-else>Individuel</template>
                    </dd>
                </div>
            </dl>

            <p
                v-if="item.description"
                class="text-muted-foreground border-t px-4 py-3 text-sm wrap-anywhere whitespace-pre-line"
            >
                {{ item.description }}
            </p>

            <div class="bg-muted/15 border-t p-2">
                <Button as-child variant="ghost" size="sm" class="w-full">
                    <Link :href="equipmentShow(item.id)">
                        Ouvrir la fiche
                        <ArrowRight data-icon="inline-end" />
                    </Link>
                </Button>
            </div>
        </PopoverContent>
    </Popover>
</template>

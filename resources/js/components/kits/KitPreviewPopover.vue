<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, CircleAlert, Eye, Lock, Truck } from '@lucide/vue';
import { computed } from 'vue';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import { show as kitShow } from '@/actions/App/Http/Controllers/KitController';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { leftOutFittedItemLabel } from '@/components/vehicles/vehicleLabels';
import type { Kit } from '@/types';

/**
 * Eye button that previews a kit from a catalog card: its full description, its warnings and every
 * member with its current state. It only shows what the list already received.
 */
const props = defineProps<{ kit: Kit }>();

const archivedLabel = computed(() =>
    props.kit.archived_at
        ? new Intl.DateTimeFormat('fr-CH', { dateStyle: 'medium' }).format(
              new Date(props.kit.archived_at),
          )
        : null,
);
const leftOutLabels = computed(() =>
    props.kit.archived_at
        ? []
        : (props.kit.left_out_fitted_items ?? []).map(leftOutFittedItemLabel),
);

/** The state worth showing for a member: what keeps it in, or its custody when it is in service. */
function memberStatus(item: Kit['equipment_items'][number]): string {
    return item.lifecycle_status === 'active'
        ? item.custody_status
        : item.lifecycle_status;
}
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                title="Aperçu"
                :aria-label="`Aperçu de ${kit.asset_tag}`"
            >
                <Eye aria-hidden="true" />
            </Button>
        </PopoverTrigger>
        <PopoverContent align="end" class="w-96 p-0">
            <div class="flex items-start gap-3 p-4">
                <CatalogImage
                    :src="kit.image_url ?? kit.thumbnail_url"
                    :alt="kit.name"
                    kind="kit"
                    class="w-24 rounded-lg border"
                />
                <div class="min-w-0 flex-1 wrap-anywhere">
                    <p
                        class="text-primary font-mono text-xs font-semibold tracking-wider"
                    >
                        {{ kit.asset_tag }}
                    </p>
                    <p class="mt-0.5 leading-snug font-semibold">
                        {{ kit.name }}
                    </p>
                    <p class="text-muted-foreground mt-0.5 text-sm">
                        {{
                            kit.home_location?.name ??
                            'Aucun emplacement habituel'
                        }}
                    </p>
                    <div
                        v-if="
                            kit.is_indivisible || kit.vehicle || archivedLabel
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
                        <Badge v-if="archivedLabel" variant="outline">
                            Archivé le {{ archivedLabel }}
                        </Badge>
                    </div>
                </div>
            </div>

            <p
                v-if="kit.description"
                class="text-muted-foreground border-t px-4 py-3 text-sm wrap-anywhere whitespace-pre-line"
            >
                {{ kit.description }}
            </p>

            <p
                v-if="leftOutLabels.length"
                class="text-kizai-mustard flex items-start gap-2 border-t px-4 py-3 text-sm"
            >
                <CircleAlert
                    class="mt-0.5 size-4 shrink-0"
                    aria-hidden="true"
                />
                <span class="min-w-0 wrap-anywhere">
                    Dotation incomplète : {{ leftOutLabels.join(', ') }} — le
                    véhicule partira sans.
                </span>
            </p>

            <div class="border-t py-3">
                <p
                    class="text-muted-foreground px-4 text-[0.65rem] font-medium tracking-wide uppercase"
                >
                    Contenu · {{ kit.equipment_items.length }} élément(s)
                </p>
                <ul
                    v-if="kit.equipment_items.length"
                    class="mt-1.5 max-h-56 overflow-y-auto px-2"
                >
                    <li v-for="item in kit.equipment_items" :key="item.id">
                        <Link
                            :href="equipmentShow(item.id)"
                            class="hover:bg-muted/60 flex items-center gap-2 rounded-md px-2 py-1.5 text-sm"
                        >
                            <span
                                class="text-primary shrink-0 font-mono text-xs font-semibold"
                                >{{ item.asset_tag }}</span
                            >
                            <span class="min-w-0 flex-1 truncate">{{
                                item.name
                            }}</span>
                            <StatusBadge
                                :status="memberStatus(item)"
                                class="shrink-0 px-2! py-0.5!"
                            />
                        </Link>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground mt-1.5 px-4 text-sm">
                    Ce kit est vide.
                </p>
            </div>

            <div class="bg-muted/15 border-t p-2">
                <Button as-child variant="ghost" size="sm" class="w-full">
                    <Link :href="kitShow(kit.id)">
                        Ouvrir la fiche
                        <ArrowRight data-icon="inline-end" />
                    </Link>
                </Button>
            </div>
        </PopoverContent>
    </Popover>
</template>

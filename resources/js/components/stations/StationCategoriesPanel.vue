<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight, Package, Pencil, Tag } from '@lucide/vue';
import EquipmentCategoryController from '@/actions/App/Http/Controllers/EquipmentCategoryController';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import { Button } from '@/components/ui/button';
import StationCategoryColorField from './StationCategoryColorField.vue';
import StationDirectory from './StationDirectory.vue';
import StationDirectoryForm from './StationDirectoryForm.vue';
import StationDirectoryStatus from './StationDirectoryStatus.vue';
import { countLabel, defaultCategoryColor } from './types';
import type { StationCategory } from './types';

defineProps<{
    categories: StationCategory[];
    canViewEquipment: boolean;
}>();

function deactivationDescription(
    category: StationCategory | null,
): string | null {
    if (!category?.items_count) {
        return null;
    }
    return `« ${category.name} » regroupe encore ${countLabel(category.items_count, 'objet', 'objets')}. Le matériel gardera cette catégorie après la désactivation.`;
}
</script>

<template>
    <StationDirectory
        :entries="categories"
        title="Familles de matériel"
        create-label="Nouvelle catégorie"
        edit-label="Modifier la catégorie"
        empty-label="Aucune catégorie enregistrée"
        search-label="Rechercher une catégorie…"
        active-label="Actives"
        inactive-label="Inactives"
    >
        <template #default="{ entries, edit }">
            <ul class="grid gap-3 @lg:grid-cols-2 @4xl:grid-cols-3">
                <li
                    v-for="category in entries"
                    :key="category.id"
                    class="bg-card flex min-w-0 flex-col gap-4 rounded-xl border p-4"
                >
                    <div class="flex items-center justify-between gap-3">
                        <span
                            class="category-icon grid size-10 shrink-0 place-items-center rounded-xl"
                            :style="{
                                '--category-color':
                                    category.color ?? 'var(--muted-foreground)',
                            }"
                            ><Tag class="size-5"
                        /></span>
                        <StationDirectoryStatus
                            :active="category.is_active"
                            feminine
                        />
                    </div>
                    <div class="min-w-0 flex-1">
                        <button
                            type="button"
                            class="hover:text-primary text-left text-base font-semibold break-words hover:underline"
                            @click="edit(category, $event)"
                        >
                            {{ category.name }}
                        </button>
                        <p
                            class="text-muted-foreground mt-1 flex items-center gap-1.5 text-xs"
                        >
                            <span
                                class="size-2.5 rounded-full border border-black/10"
                                :style="{
                                    backgroundColor:
                                        category.color ?? 'transparent',
                                }"
                            ></span>
                            {{
                                category.color?.toUpperCase() ?? 'Sans couleur'
                            }}
                        </p>
                    </div>
                    <div
                        class="flex items-center justify-between gap-2 border-t pt-2"
                    >
                        <div
                            class="text-muted-foreground flex items-center gap-2 text-sm"
                        >
                            <Package class="size-4" />
                            <Link
                                v-if="
                                    canViewEquipment && category.items_count > 0
                                "
                                :href="
                                    EquipmentItemController.index({
                                        query: { category: category.id },
                                    })
                                "
                                class="text-primary inline-flex items-center gap-0.5 font-medium underline-offset-4 hover:underline"
                            >
                                {{
                                    countLabel(
                                        category.items_count,
                                        'objet',
                                        'objets',
                                    )
                                }}<ArrowUpRight class="size-3" />
                            </Link>
                            <span v-else>{{
                                countLabel(
                                    category.items_count,
                                    'objet',
                                    'objets',
                                )
                            }}</span>
                        </div>
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            class="text-muted-foreground"
                            :aria-label="`Modifier ${category.name}`"
                            @click="edit(category, $event)"
                            ><Pencil class="size-4"
                        /></Button>
                    </div>
                </li>
            </ul>
        </template>
        <template #editor="{ entry: category, close }">
            <StationDirectoryForm
                :key="category?.id ?? 'create'"
                :entry="category"
                :endpoint="
                    category
                        ? EquipmentCategoryController.update.form(category.id)
                        : EquipmentCategoryController.store.form()
                "
                name-label="Nom de la catégorie"
                placeholder="Caméras"
                active-label="Catégorie active"
                confirm-title="Désactiver cette catégorie ?"
                :deactivation-description="deactivationDescription(category)"
                @close="close"
                v-slot="{ errors }"
            >
                <StationCategoryColorField
                    :initial="category ? category.color : defaultCategoryColor"
                    :error="errors.color"
                />
            </StationDirectoryForm>
        </template>
    </StationDirectory>
</template>

<style scoped>
.category-icon {
    background: color-mix(in srgb, var(--category-color) 12%, var(--card));
    color: color-mix(in srgb, var(--category-color) 65%, var(--foreground));
}
</style>

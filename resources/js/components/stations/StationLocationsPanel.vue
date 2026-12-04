<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { MapPin } from '@lucide/vue';
import LocationController from '@/actions/App/Http/Controllers/LocationController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import StationLocationRow from './StationLocationRow.vue';
import type { LocationTypeOption, StationLocation } from './types';

defineProps<{
    locations: StationLocation[];
    locationTypes: LocationTypeOption[];
    canViewEquipment: boolean;
}>();
</script>

<template>
    <section class="admin-panel bg-card rounded-xl border p-5 shadow-sm">
        <div class="flex items-center gap-3">
            <MapPin class="text-primary size-5" />
            <h2 class="font-semibold">Emplacements enregistrés</h2>
        </div>
        <Form
            v-bind="LocationController.store.form()"
            v-slot="{ errors, processing }"
            :options="{ preserveScroll: true }"
            reset-on-success
            class="bg-muted/30 mt-5 grid gap-3 rounded-lg border p-4"
        >
            <Input
                name="name"
                required
                maxlength="120"
                aria-label="Nom de l’emplacement"
                placeholder="Local matériel A"
                :aria-invalid="Boolean(errors.name)"
            />
            <div class="grid grid-cols-2 gap-3">
                <NativeSelect
                    name="type"
                    class="h-10"
                    aria-label="Type d’emplacement"
                    :default-value="locationTypes[0]?.value"
                >
                    <option
                        v-for="type in locationTypes"
                        :key="type.value"
                        :value="type.value"
                    >
                        {{ type.label }}
                    </option>
                </NativeSelect>
                <Input
                    name="address"
                    maxlength="255"
                    aria-label="Adresse"
                    placeholder="Adresse (facultative)"
                />
            </div>
            <Textarea
                name="notes"
                rows="2"
                maxlength="2000"
                aria-label="Notes"
                placeholder="Notes (facultatives) : accès, clés, horaires…"
                :aria-invalid="Boolean(errors.notes)"
            />
            <input type="hidden" name="is_active" value="1" />
            <InputError
                :message="
                    errors.name ?? errors.type ?? errors.address ?? errors.notes
                "
            />
            <Button type="submit" :disabled="processing">
                <Spinner v-if="processing" data-icon="inline-start" />
                Ajouter l’emplacement
            </Button>
        </Form>
        <div class="mt-4 grid gap-3">
            <StationLocationRow
                v-for="location in locations"
                :key="location.id"
                :location="location"
                :location-types="locationTypes"
                :can-view-equipment="canViewEquipment"
            />
        </div>
    </section>
</template>

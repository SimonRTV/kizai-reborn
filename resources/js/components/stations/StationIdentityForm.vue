<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Building2, Save } from '@lucide/vue';
import StationController from '@/actions/App/Http/Controllers/StationController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { Station } from '@/types';
import TimezoneSelect from './TimezoneSelect.vue';

defineProps<{ station: Station; timezones: string[] }>();
</script>

<template>
    <section class="admin-panel bg-card rounded-xl border p-5 shadow-sm">
        <div class="flex items-center gap-3">
            <Building2 class="text-primary size-5" />
            <h2 class="font-semibold">
                Identité de la station et politique de retour
            </h2>
        </div>
        <Form
            v-bind="StationController.update.form()"
            v-slot="{ errors, processing }"
            :options="{ preserveScroll: true }"
            class="mt-5 grid grid-cols-1 gap-4 md:grid-cols-2"
        >
            <div class="grid gap-2">
                <Label for="station-name">Nom</Label>
                <Input
                    id="station-name"
                    name="name"
                    required
                    maxlength="120"
                    :default-value="station.name"
                    :aria-invalid="Boolean(errors.name)"
                />
                <InputError :message="errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="station-timezone">Fuseau horaire</Label>
                <TimezoneSelect
                    id="station-timezone"
                    :timezones="timezones"
                    :default-value="station.timezone"
                    :invalid="Boolean(errors.timezone)"
                />
                <InputError :message="errors.timezone" />
            </div>
            <label
                class="bg-muted/40 flex items-start gap-3 rounded-lg border p-4 md:col-span-2"
            >
                <input
                    type="hidden"
                    name="self_return_requires_inspection"
                    value="0"
                />
                <input
                    type="checkbox"
                    name="self_return_requires_inspection"
                    value="1"
                    :checked="station.self_return_requires_inspection"
                    class="accent-kizai-jade mt-1"
                />
                <span>
                    <strong class="block text-sm">
                        Inspection des retours autonomes par un responsable
                    </strong>
                    <span class="text-muted-foreground text-xs">
                        Les éléments restent indisponibles jusqu’à leur
                        acceptation par un responsable.
                    </span>
                </span>
            </label>
            <div>
                <Button type="submit" :disabled="processing">
                    <Spinner v-if="processing" data-icon="inline-start" />
                    <Save v-else class="size-4" />
                    Enregistrer la station
                </Button>
            </div>
        </Form>
    </section>
</template>

<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Building2 } from '@lucide/vue';
import StationController from '@/actions/App/Http/Controllers/StationController';
import { PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import TimezoneSelect from '@/components/stations/TimezoneSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Créer une station', href: StationController.create() },
        ],
    },
});

defineProps<{ defaultTimezone: string; timezones: string[] }>();
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader title="Créer une station" />

            <Card
                class="mx-auto w-full max-w-3xl gap-0 overflow-hidden py-0 shadow-sm"
            >
                <CardHeader
                    class="bg-kizai-deep-jade border-b p-6 text-white md:p-8"
                >
                    <div
                        class="mb-3 flex size-11 items-center justify-center rounded-xl bg-white/10"
                    >
                        <Building2 class="size-6" />
                    </div>
                    <h2
                        data-slot="card-title"
                        class="text-2xl leading-none font-semibold"
                    >
                        Créez l’espace de travail de votre station
                    </h2>
                    <CardDescription class="text-white/70">
                        Le matériel, les réservations, les emplacements et
                        l’historique des gardes restent isolés dans cet espace.
                    </CardDescription>
                </CardHeader>
                <CardContent class="p-6 md:p-8">
                    <Form
                        v-bind="StationController.store.form()"
                        v-slot="{ errors, processing }"
                        class="grid gap-6"
                    >
                        <div class="grid gap-2">
                            <Label for="name">
                                Nom de la station ou de l’entreprise
                            </Label>
                            <Input
                                id="name"
                                name="name"
                                required
                                autofocus
                                maxlength="120"
                                placeholder="Télévision Exemple"
                                :aria-invalid="Boolean(errors.name)"
                            />
                            <InputError :message="errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="timezone">
                                Fuseau horaire opérationnel
                            </Label>
                            <TimezoneSelect
                                id="timezone"
                                :timezones="timezones"
                                :default-value="defaultTimezone"
                                :invalid="Boolean(errors.timezone)"
                            />
                            <InputError :message="errors.timezone" />
                        </div>
                        <label
                            class="bg-muted/40 flex items-start gap-3 rounded-xl border p-4"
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
                                checked
                                class="accent-kizai-jade mt-1"
                            />
                            <span>
                                <span class="block text-sm font-semibold">
                                    Inspecter les retours en libre-service
                                </span>
                                <span
                                    class="text-muted-foreground mt-1 block text-sm"
                                >
                                    Le matériel retourné reste indisponible
                                    jusqu’à ce qu’un responsable accepte son
                                    état.
                                </span>
                            </span>
                        </label>
                        <InputError
                            :message="errors.self_return_requires_inspection"
                        />
                        <div>
                            <Button
                                type="submit"
                                class="w-full sm:w-auto"
                                :disabled="processing"
                            >
                                <Spinner
                                    v-if="processing"
                                    data-icon="inline-start"
                                />
                                Créer l’espace
                            </Button>
                        </div>
                    </Form>
                </CardContent>
            </Card>
        </main>
    </div>
</template>

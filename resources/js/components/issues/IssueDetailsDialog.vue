<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { ClipboardList } from '@lucide/vue';
import { ref } from 'vue';
import { updateDetails } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import InputError from '@/components/InputError.vue';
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
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

/**
 * "Suivi" button and dialog of an open issue: planned date, expected return, vendor, cost so far and a
 * follow-up note added to the description. The dialog content is mounted on opening, so the fields
 * always start from the saved values.
 */
defineProps<{
    issue: {
        id: number;
        scheduled_for?: string | null;
        expected_back_on?: string | null;
        vendor?: string | null;
        cost_cents?: number | null;
    };
    /** Asset tag and name shown in the dialog. */
    equipmentLabel: string;
    /** ISO 4217 code of the station currency. */
    currency: string;
    size?: 'default' | 'sm';
}>();

const open = ref(false);

function costValue(cents: number | null | undefined): string {
    return typeof cents === 'number' ? (cents / 100).toFixed(2) : '';
}
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogTrigger as-child>
            <Button
                type="button"
                variant="outline"
                :size="size ?? 'sm'"
                class="min-h-11 sm:min-h-9"
            >
                <ClipboardList class="size-4" />Suivi
            </Button>
        </AlertDialogTrigger>
        <AlertDialogContent class="max-h-[90vh] overflow-y-auto">
            <Form
                v-bind="updateDetails.form(issue.id)"
                #default="{ errors, processing }"
                class="grid gap-4"
                :options="{ preserveScroll: true }"
                @success="open = false"
            >
                <AlertDialogHeader>
                    <AlertDialogTitle>Suivi de l’intervention</AlertDialogTitle>
                    <AlertDialogDescription>
                        {{ equipmentLabel }}. Le retour prévu libère le matériel
                        pour les réservations qui commencent après cette date.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label :for="`details-scheduled-${issue.id}`">
                            Intervention prévue le
                        </Label>
                        <Input
                            :id="`details-scheduled-${issue.id}`"
                            name="scheduled_for"
                            type="date"
                            class="min-h-11"
                            :default-value="issue.scheduled_for ?? ''"
                        />
                        <InputError :message="errors.scheduled_for" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`details-expected-${issue.id}`">
                            Retour prévu le
                        </Label>
                        <Input
                            :id="`details-expected-${issue.id}`"
                            name="expected_back_on"
                            type="date"
                            class="min-h-11"
                            :default-value="issue.expected_back_on ?? ''"
                        />
                        <InputError :message="errors.expected_back_on" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`details-vendor-${issue.id}`">
                            Prestataire
                        </Label>
                        <Input
                            :id="`details-vendor-${issue.id}`"
                            name="vendor"
                            maxlength="160"
                            autocomplete="off"
                            class="min-h-11"
                            placeholder="Atelier, garage, réparateur…"
                            :default-value="issue.vendor ?? ''"
                        />
                        <InputError :message="errors.vendor" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`details-cost-${issue.id}`">
                            Coût ({{ currency }})
                        </Label>
                        <Input
                            :id="`details-cost-${issue.id}`"
                            name="cost"
                            inputmode="decimal"
                            autocomplete="off"
                            class="min-h-11"
                            placeholder="0.00"
                            :default-value="costValue(issue.cost_cents)"
                        />
                        <InputError :message="errors.cost" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label :for="`details-note-${issue.id}`">
                        Note de suivi (ajoutée à la description)
                    </Label>
                    <textarea
                        :id="`details-note-${issue.id}`"
                        name="note"
                        maxlength="2000"
                        rows="3"
                        class="bg-background rounded-md border px-3 py-2 text-base md:text-sm"
                        placeholder="Devis reçu, pièce commandée, date repoussée…"
                    ></textarea>
                    <InputError :message="errors.note ?? errors.issue" />
                </div>
                <AlertDialogFooter>
                    <AlertDialogCancel :disabled="processing">
                        Annuler
                    </AlertDialogCancel>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" />Enregistrer le suivi
                    </Button>
                </AlertDialogFooter>
            </Form>
        </AlertDialogContent>
    </AlertDialog>
</template>

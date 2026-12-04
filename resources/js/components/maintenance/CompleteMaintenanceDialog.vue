<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { CircleCheck } from '@lucide/vue';
import { ref } from 'vue';
import { complete as completeIssue } from '@/actions/App/Http/Controllers/EquipmentIssueController';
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
 * "Marquer comme fait" button and dialog of a preventive work order whose equipment stayed in service.
 * The work order is closed with the final vendor and cost, and its plan is rescheduled.
 */
defineProps<{
    issue: {
        id: number;
        vendor?: string | null;
        cost_cents?: number | null;
    };
    /** Asset tag and name shown in the dialog. */
    equipmentLabel: string;
    /** Name of the plan the work order comes from, if any. */
    planName?: string | null;
    /** ISO 4217 code of the station currency. */
    currency: string;
}>();

const open = ref(false);

function costValue(cents: number | null | undefined): string {
    return typeof cents === 'number' ? (cents / 100).toFixed(2) : '';
}
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogTrigger as-child>
            <Button type="button" size="sm" class="min-h-11 sm:min-h-9">
                <CircleCheck class="size-4" />Marquer comme fait
            </Button>
        </AlertDialogTrigger>
        <AlertDialogContent class="max-h-[90vh] overflow-y-auto">
            <Form
                v-bind="completeIssue.form(issue.id)"
                #default="{ errors, processing }"
                class="grid gap-4"
                :options="{ preserveScroll: true }"
                @success="open = false"
            >
                <AlertDialogHeader>
                    <AlertDialogTitle>Entretien effectué ?</AlertDialogTitle>
                    <AlertDialogDescription>
                        {{ equipmentLabel
                        }}<template v-if="planName"> · {{ planName }}</template
                        >. Le matériel reste en service et la prochaine échéance
                        du plan est recalculée à partir d’aujourd’hui.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div class="grid gap-2">
                    <Label :for="`complete-notes-${issue.id}`">
                        Ce qui a été fait (facultatif)
                    </Label>
                    <textarea
                        :id="`complete-notes-${issue.id}`"
                        name="resolution_notes"
                        maxlength="4000"
                        rows="3"
                        class="bg-background rounded-md border px-3 py-2 text-base md:text-sm"
                        placeholder="Capteur nettoyé, contrôle électrique passé, vidange faite…"
                    ></textarea>
                    <InputError
                        :message="errors.resolution_notes ?? errors.issue"
                    />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label :for="`complete-vendor-${issue.id}`">
                            Prestataire (facultatif)
                        </Label>
                        <Input
                            :id="`complete-vendor-${issue.id}`"
                            name="vendor"
                            maxlength="160"
                            autocomplete="off"
                            class="min-h-11"
                            :default-value="issue.vendor ?? ''"
                        />
                        <InputError :message="errors.vendor" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`complete-cost-${issue.id}`">
                            Coût final ({{ currency }})
                        </Label>
                        <Input
                            :id="`complete-cost-${issue.id}`"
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
                <AlertDialogFooter>
                    <AlertDialogCancel :disabled="processing">
                        Annuler
                    </AlertDialogCancel>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" />
                        <CircleCheck v-else class="size-4" />Marquer comme fait
                    </Button>
                </AlertDialogFooter>
            </Form>
        </AlertDialogContent>
    </AlertDialog>
</template>

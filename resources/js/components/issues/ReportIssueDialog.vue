<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { MessageSquareWarning } from '@lucide/vue';
import { ref } from 'vue';
import { store as reportIssue } from '@/actions/App/Http/Controllers/EquipmentIssueController';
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
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';

/**
 * "Signaler un problème" button and dialog, for any colleague of the station.
 *
 * The report opens an issue (or completes the one already open) and warns the managers. The equipment
 * stays in service: a manager decides whether it must go to maintenance.
 */
withDefaults(
    defineProps<{
        equipmentItem: { id: string; asset_tag: string; name: string };
        /** Problems already being followed up on this item, to avoid reporting the same fault twice. */
        openIssuesCount?: number;
        size?: 'default' | 'sm' | 'lg';
        variant?: 'outline' | 'ghost' | 'secondary';
        /** Stretch the trigger to the full width (phone layouts). */
        block?: boolean;
    }>(),
    { openIssuesCount: 0, size: 'default', variant: 'outline', block: false },
);

const open = ref(false);

const types = [
    { value: 'damage', label: 'Dommage ou panne' },
    { value: 'maintenance', label: 'Entretien nécessaire' },
    { value: 'missing', label: 'Matériel ou accessoire manquant' },
];
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogTrigger as-child>
            <Button
                type="button"
                :variant="variant"
                :size="size"
                class="min-h-11"
                :class="{ 'w-full': block }"
            >
                <MessageSquareWarning class="size-4" />Signaler un problème
            </Button>
        </AlertDialogTrigger>
        <AlertDialogContent class="max-h-[90vh] overflow-y-auto">
            <Form
                v-bind="reportIssue.form(equipmentItem)"
                #default="{ errors, processing }"
                class="grid gap-4"
                :options="{ preserveScroll: true }"
                reset-on-success
                @success="open = false"
            >
                <AlertDialogHeader>
                    <AlertDialogTitle>Signaler un problème</AlertDialogTitle>
                    <AlertDialogDescription>
                        {{ equipmentItem.asset_tag }} ·
                        {{ equipmentItem.name }}. Les responsables de la station
                        sont prévenus ; le matériel reste en service tant qu’ils
                        ne l’ont pas mis en maintenance.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <p
                    v-if="openIssuesCount > 0"
                    class="bg-kizai-pale-mustard/25 rounded-lg p-3 text-sm"
                    role="status"
                >
                    {{
                        openIssuesCount === 1
                            ? 'Un problème est déjà suivi sur ce matériel : votre signalement le complétera.'
                            : `${openIssuesCount} problèmes sont déjà suivis sur ce matériel : votre signalement les complétera.`
                    }}
                </p>
                <div class="grid gap-2">
                    <Label :for="`report-type-${equipmentItem.id}`">
                        Type de problème
                    </Label>
                    <NativeSelect
                        :id="`report-type-${equipmentItem.id}`"
                        name="type"
                        required
                        default-value="damage"
                        class="min-h-11"
                    >
                        <option
                            v-for="type in types"
                            :key="type.value"
                            :value="type.value"
                        >
                            {{ type.label }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.type" />
                </div>
                <div class="grid gap-2">
                    <Label :for="`report-description-${equipmentItem.id}`">
                        Ce que vous avez constaté
                    </Label>
                    <textarea
                        :id="`report-description-${equipmentItem.id}`"
                        name="description"
                        required
                        maxlength="4000"
                        rows="4"
                        class="bg-background rounded-md border px-3 py-2 text-base md:text-sm"
                        placeholder="Écran fissuré, batterie qui ne tient plus la charge, câble manquant…"
                    ></textarea>
                    <InputError
                        :message="errors.description ?? errors.equipment"
                    />
                </div>
                <AlertDialogFooter>
                    <AlertDialogCancel :disabled="processing" class="min-h-11">
                        Annuler
                    </AlertDialogCancel>
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        <MessageSquareWarning v-else class="size-4" />Envoyer le
                        signalement
                    </Button>
                </AlertDialogFooter>
            </Form>
        </AlertDialogContent>
    </AlertDialog>
</template>

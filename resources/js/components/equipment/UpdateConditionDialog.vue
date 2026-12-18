<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { ClipboardPen } from '@lucide/vue';
import { ref } from 'vue';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import CatalogImageField from '@/components/equipment/CatalogImageField.vue';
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
 * "État et photo" button and dialog of the equipment page, for technicians who keep the
 * condition and the catalog photo up to date without access to the full catalogue form.
 */
defineProps<{
    equipmentItem: {
        id: string;
        name: string;
        condition: string;
        image_url?: string | null;
    };
    conditions: Array<{ value: string; label: string }>;
}>();

const open = ref(false);
</script>

<template>
    <AlertDialog v-model:open="open">
        <AlertDialogTrigger as-child>
            <Button type="button" variant="outline">
                <ClipboardPen class="size-4" />État et photo
            </Button>
        </AlertDialogTrigger>
        <AlertDialogContent>
            <Form
                v-bind="
                    EquipmentItemController.updateCondition.form(
                        equipmentItem.id,
                    )
                "
                #default="{ errors, processing }"
                class="grid gap-4"
                @success="open = false"
            >
                <AlertDialogHeader>
                    <AlertDialogTitle
                        >État et photo du matériel</AlertDialogTitle
                    >
                    <AlertDialogDescription>
                        Mettez à jour l’état constaté et la photo de
                        {{ equipmentItem.name }}.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div class="grid gap-2">
                    <Label for="condition-update">État</Label>
                    <NativeSelect
                        id="condition-update"
                        name="condition"
                        :default-value="equipmentItem.condition"
                        :aria-invalid="Boolean(errors.condition)"
                    >
                        <option
                            v-for="option in conditions"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.condition" />
                </div>
                <CatalogImageField
                    input-id="condition-update-image"
                    label="Photo du matériel"
                    :alt="equipmentItem.name"
                    :current-url="equipmentItem.image_url"
                    :error="errors.image"
                />
                <AlertDialogFooter>
                    <AlertDialogCancel :disabled="processing">
                        Annuler
                    </AlertDialogCancel>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" />Enregistrer
                    </Button>
                </AlertDialogFooter>
            </Form>
        </AlertDialogContent>
    </AlertDialog>
</template>

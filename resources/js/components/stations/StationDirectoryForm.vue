<script setup lang="ts">
import type { FormComponentRef } from '@inertiajs/core';
import { Form } from '@inertiajs/vue3';
import { ref, useTemplateRef } from 'vue';
import { ConfirmationAction } from '@/components/application';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { DialogFooter } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { RouteFormDefinition } from '@/wayfinder';

const props = defineProps<{
    entry: { name: string; is_active: boolean } | null;
    endpoint: RouteFormDefinition<'post'>;
    nameLabel: string;
    placeholder: string;
    activeLabel: string;
    confirmTitle: string;
    deactivationDescription: string | null;
}>();
const emit = defineEmits<{ close: [] }>();

const form = useTemplateRef<FormComponentRef>('form');
const isActive = ref(props.entry?.is_active ?? true);
const confirmOpen = ref(false);
const confirmed = ref(false);

function confirmBeforeDeactivation(): boolean {
    if (
        props.entry?.is_active &&
        !isActive.value &&
        props.deactivationDescription &&
        !confirmed.value
    ) {
        confirmOpen.value = true;
        return false;
    }
    confirmed.value = false;
    return true;
}

function deactivate(): void {
    confirmOpen.value = false;
    confirmed.value = true;
    form.value?.submit();
}
</script>

<template>
    <Form
        ref="form"
        v-bind="endpoint"
        v-slot="{ errors, processing }"
        :options="{ preserveScroll: true }"
        :on-before="confirmBeforeDeactivation"
        class="grid gap-5"
        @success="emit('close')"
    >
        <div class="grid gap-2">
            <Label for="directory-name">{{ nameLabel }}</Label>
            <Input
                id="directory-name"
                name="name"
                :default-value="entry?.name"
                :placeholder="placeholder"
                required
                maxlength="120"
                :aria-invalid="Boolean(errors.name)"
                :aria-describedby="
                    errors.name ? 'directory-name-error' : undefined
                "
            />
            <InputError id="directory-name-error" :message="errors.name" />
        </div>
        <slot :errors="errors" />
        <div v-if="entry" class="grid gap-1 rounded-lg border p-3.5">
            <label class="flex items-center gap-2.5 text-sm font-medium">
                <input type="hidden" name="is_active" value="0" />
                <input
                    v-model="isActive"
                    type="checkbox"
                    name="is_active"
                    value="1"
                    class="accent-primary size-4"
                />
                {{ activeLabel }}
            </label>
            <p class="text-muted-foreground pl-6.5 text-xs">
                Disponible dans les formulaires de matériel.
            </p>
        </div>
        <input v-else type="hidden" name="is_active" value="1" />
        <InputError :message="errors.is_active" />
        <DialogFooter class="border-t pt-4">
            <Button
                type="button"
                variant="outline"
                :disabled="processing"
                @click="emit('close')"
                >Annuler</Button
            >
            <Button type="submit" :disabled="processing"
                ><Spinner v-if="processing" />{{
                    entry ? 'Enregistrer' : 'Créer'
                }}</Button
            >
        </DialogFooter>
        <ConfirmationAction
            v-if="deactivationDescription"
            v-model:open="confirmOpen"
            :title="confirmTitle"
            :description="deactivationDescription"
            confirm-label="Désactiver"
            @confirm="deactivate"
        />
    </Form>
</template>

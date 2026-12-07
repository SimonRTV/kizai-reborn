<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { fitEvidencePhotos } from '@/components/checkouts/evidencePhotos';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import { Label } from '@/components/ui/label';

const props = withDefaults(
    defineProps<{
        inputId: string;
        label: string;
        alt: string;
        currentUrl?: string | null;
        kind?: 'equipment' | 'kit';
        error?: string;
        previewClass?: string;
    }>(),
    {
        currentUrl: null,
        kind: 'equipment',
        error: undefined,
        previewClass: 'w-full max-w-48 rounded-xl border',
    },
);

const selectedPreview = ref<string | null>(null);
const removeImage = ref(false);
const preparing = ref(false);
const previewUrl = computed(() => {
    if (selectedPreview.value) {
        return selectedPreview.value;
    }

    return removeImage.value ? null : props.currentUrl;
});

function revokePreview(): void {
    if (selectedPreview.value) {
        URL.revokeObjectURL(selectedPreview.value);
        selectedPreview.value = null;
    }
}

/**
 * Preview the chosen image after scaling it down to the server pixel limit, exactly like evidence photos:
 * a default 12.2 MP phone photo would otherwise be rejected by the 12 MP validation rule.
 */
async function selectFile(event: Event): Promise<void> {
    const input = event.target;

    if (!(input instanceof HTMLInputElement)) {
        return;
    }

    preparing.value = true;

    try {
        await fitEvidencePhotos(input);
    } finally {
        preparing.value = false;
    }

    revokePreview();
    const file = input.files?.[0];

    if (file) {
        selectedPreview.value = URL.createObjectURL(file);
    }
}

onBeforeUnmount(revokePreview);
</script>

<template>
    <div
        class="grid grid-cols-1 gap-4 sm:grid-cols-[12rem_1fr] sm:items-center"
    >
        <CatalogImage
            :src="previewUrl"
            :alt="alt"
            :kind="kind"
            :class="previewClass"
        />
        <div class="grid min-w-0 gap-2">
            <Label :for="inputId">{{ label }}</Label>
            <input
                :id="inputId"
                name="image"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                class="file:bg-background w-full min-w-0 text-base file:mr-3 file:rounded-md file:border file:px-3 file:py-2 file:text-sm file:font-medium md:text-sm"
                :aria-invalid="Boolean(error)"
                :aria-describedby="`${inputId}-help`"
                @change="selectFile"
            />
            <p
                :id="`${inputId}-help`"
                class="text-muted-foreground text-xs"
                aria-live="polite"
            >
                {{
                    preparing
                        ? 'Préparation de l’image…'
                        : 'JPG, PNG ou WebP, 10 Mo maximum. Les photos de plus de 12 mégapixels sont réduites automatiquement.'
                }}
            </p>
            <label
                v-if="currentUrl"
                class="text-muted-foreground flex items-center gap-2 text-sm"
            >
                <input
                    v-model="removeImage"
                    type="checkbox"
                    name="remove_image"
                    value="1"
                    class="accent-kizai-jade"
                />
                Supprimer l’image actuelle
            </label>
            <InputError :message="error" />
        </div>
    </div>
</template>

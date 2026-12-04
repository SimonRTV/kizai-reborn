<script setup lang="ts">
import { Camera, X } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import { fitEvidencePhotos } from '@/components/checkouts/evidencePhotos';

/**
 * Evidence photo picker (up to 5 JPEG/PNG/WebP images).
 *
 * The input has no `capture` attribute: the system chooser offers both the camera and the gallery.
 * Each pick is added to the earlier ones (a camera shot returns a single photo) and shown as a removable
 * thumbnail. Photos above the server pixel limit (typical 12.2 MP phone shots) are scaled down before submission.
 */
defineProps<{
    id: string;
    name: string;
    label?: string;
    disabled?: boolean;
    /** At least one photo is needed (the reported condition differs from the recorded one). */
    required?: boolean;
}>();

type SelectedPhoto = { file: File; url: string };

const maximumPhotos = 5;
const input = ref<HTMLInputElement | null>(null);
const photos = shallowRef<SelectedPhoto[]>([]);
const preparing = ref(false);
const truncated = ref(false);
/** Without `DataTransfer` the browser selection cannot be rewritten: photos are neither merged nor removable. */
const canRewriteSelection = typeof DataTransfer !== 'undefined';
let form: HTMLFormElement | null = null;

function isSamePhoto(first: File, second: File): boolean {
    return (
        first.name === second.name &&
        first.size === second.size &&
        first.lastModified === second.lastModified
    );
}

/**
 * Show the given files and, when possible, make them the submitted selection of the input.
 */
function showPhotos(files: File[]): void {
    const kept = photos.value.filter((photo) => files.includes(photo.file));

    photos.value
        .filter((photo) => !kept.includes(photo))
        .forEach((photo) => URL.revokeObjectURL(photo.url));

    photos.value = files.map(
        (file) =>
            kept.find((photo) => photo.file === file) ?? {
                file,
                url: URL.createObjectURL(file),
            },
    );

    if (canRewriteSelection && input.value) {
        const transfer = new DataTransfer();
        files.forEach((file) => transfer.items.add(file));
        input.value.files = transfer.files;
    }
}

async function preparePhotos(event: Event): Promise<void> {
    if (!(event.target instanceof HTMLInputElement)) {
        return;
    }

    preparing.value = true;

    try {
        await fitEvidencePhotos(event.target);

        const picked = Array.from(event.target.files ?? []);
        const merged = canRewriteSelection
            ? photos.value.map((photo) => photo.file)
            : [];

        for (const file of picked) {
            if (!merged.some((existing) => isSamePhoto(existing, file))) {
                merged.push(file);
            }
        }

        truncated.value = merged.length > maximumPhotos;
        showPhotos(
            canRewriteSelection ? merged.slice(0, maximumPhotos) : merged,
        );
    } finally {
        preparing.value = false;
    }
}

function removePhoto(photo: SelectedPhoto): void {
    truncated.value = false;
    showPhotos(
        photos.value
            .filter((candidate) => candidate !== photo)
            .map((candidate) => candidate.file),
    );
}

/** A form reset empties the file input without a `change` event. */
function clearPhotos(): void {
    photos.value.forEach((photo) => URL.revokeObjectURL(photo.url));
    photos.value = [];
    truncated.value = false;
}

onMounted(() => {
    form = input.value?.form ?? null;
    form?.addEventListener('reset', clearPhotos);
});

onBeforeUnmount(() => {
    form?.removeEventListener('reset', clearPhotos);
    photos.value.forEach((photo) => URL.revokeObjectURL(photo.url));
});
</script>

<template>
    <div class="grid min-w-0 gap-2">
        <label :for="id" class="flex items-center gap-2 text-sm font-medium">
            <Camera class="size-4" aria-hidden="true" />{{
                label ?? 'Photos / preuves'
            }}
            <span
                v-if="required && !disabled"
                class="text-kizai-terracotta text-xs font-semibold"
                >(obligatoire)</span
            >
        </label>
        <input
            :id="id"
            ref="input"
            type="file"
            accept="image/jpeg,image/png,image/webp"
            multiple
            :name="name"
            :disabled="disabled"
            :required="required && !disabled"
            :aria-describedby="`${id}-help`"
            class="block w-full min-w-0 text-base disabled:opacity-50 md:text-sm"
            @change="preparePhotos"
        />
        <ul
            v-if="photos.length"
            class="flex flex-wrap gap-2"
            :class="{ 'opacity-50': disabled }"
            aria-label="Photos sélectionnées"
        >
            <li
                v-for="photo in photos"
                :key="photo.url"
                class="relative overflow-hidden rounded-md border"
            >
                <img
                    :src="photo.url"
                    :alt="`Photo sélectionnée : ${photo.file.name}`"
                    class="size-16 object-cover"
                />
                <button
                    v-if="canRewriteSelection"
                    type="button"
                    class="bg-background/90 text-foreground hover:bg-background focus-visible:ring-ring absolute top-0.5 right-0.5 grid size-6 place-items-center rounded-full border shadow-xs outline-none focus-visible:ring-2"
                    :disabled="disabled"
                    :aria-label="`Retirer la photo ${photo.file.name}`"
                    @click="removePhoto(photo)"
                >
                    <X class="size-3.5" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <p
            :id="`${id}-help`"
            class="text-muted-foreground text-xs"
            aria-live="polite"
        >
            {{
                preparing
                    ? 'Préparation des photos…'
                    : truncated
                      ? 'Seules les 5 premières photos sont conservées.'
                      : required && !disabled && !photos.length
                        ? 'Une photo est obligatoire : l’état signalé diffère de l’état enregistré. Jusqu’à 5 photos JPEG, PNG ou WebP de 10 Mo maximum.'
                        : 'Jusqu’à 5 photos JPEG, PNG ou WebP de 10 Mo maximum, prises avec l’appareil photo ou choisies dans la galerie.'
            }}
        </p>
    </div>
</template>

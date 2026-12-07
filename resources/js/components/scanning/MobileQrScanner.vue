<script setup lang="ts">
import { AlertCircle, CameraOff, CheckCircle2, QrCode } from '@lucide/vue';
import QrScanner from 'qr-scanner';
import { onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

/** In continuous mode the same code is ignored for this long, so a label held in front of the lens counts once. */
const repeatedCodeDelayMilliseconds = 2000;
const flashMilliseconds = 700;

const props = defineProps<{
    /** Appended to the camera-denied error, e.g. to point at the manual search. */
    deniedHint?: string;
    /** Appended to the HTTPS-required error. */
    insecureHint?: string;
    /**
     * Keep the camera open after a decode to scan several labels in a row (packing, audits).
     * Without it the camera closes after the first code.
     */
    continuous?: boolean;
    /** Pause decoding until the current label has been added to the checkout. */
    busy?: boolean;
    /**
     * Outcome of the last scan, repeated over the camera preview in continuous mode so it is visible
     * without scrolling. Visual only: the page keeps announcing its own status message.
     */
    feedback?: { tone: 'success' | 'error'; message: string } | null;
}>();
const emit = defineEmits<{ decoded: [code: string] }>();
const video = ref<HTMLVideoElement | null>(null);
const scannerOpen = ref(false);
const scannerStarting = ref(false);
const scannerError = ref<string | null>(null);
const flashing = ref(false);
const scanCount = ref(0);
let scanner: QrScanner | null = null;
let lastCode: string | null = null;
let lastCodeAt = 0;
let flashTimer: number | undefined;

function vibrate(pattern: number | number[]): void {
    if (typeof navigator !== 'undefined' && 'vibrate' in navigator) {
        navigator.vibrate(pattern);
    }
}

function handleDecoded(code: string): void {
    if (props.busy) {
        return;
    }

    if (!props.continuous) {
        emit('decoded', code);
        stopScanner();

        return;
    }

    const now = Date.now();

    if (code === lastCode && now - lastCodeAt < repeatedCodeDelayMilliseconds) {
        return;
    }

    lastCode = code;
    lastCodeAt = now;
    scanCount.value += 1;
    flashing.value = true;
    window.clearTimeout(flashTimer);
    flashTimer = window.setTimeout(() => {
        flashing.value = false;
    }, flashMilliseconds);
    vibrate(60);
    emit('decoded', code);
}

async function startScanner() {
    scannerError.value = null;
    scannerOpen.value = true;
    scannerStarting.value = true;
    lastCode = null;
    scanCount.value = 0;
    await new Promise<void>((resolve) =>
        requestAnimationFrame(() => resolve()),
    );

    if (!video.value) {
        scannerError.value = 'L’aperçu de la caméra n’a pas pu être ouvert.';
        scannerStarting.value = false;

        return;
    }

    try {
        scanner?.destroy();
        scanner = new QrScanner(
            video.value,
            (result) => handleDecoded(result.data),
            {
                preferredCamera: 'environment',
                returnDetailedScanResult: true,
                highlightScanRegion: true,
                highlightCodeOutline: true,
                maxScansPerSecond: 10,
            },
        );
        await scanner.start();
    } catch {
        scannerError.value =
            window.isSecureContext || window.location.hostname === 'localhost'
                ? withHint(
                      'L’accès à la caméra a été refusé ou aucune caméra n’est disponible.',
                      props.deniedHint,
                  )
                : withHint(
                      'Le scan par caméra nécessite HTTPS.',
                      props.insecureHint,
                  );
        stopScanner();
    } finally {
        scannerStarting.value = false;
    }
}

function withHint(message: string, hint?: string): string {
    return hint ? `${message} ${hint}` : message;
}

function stopScanner() {
    scanner?.stop();
    scanner?.destroy();
    scanner = null;
    scannerOpen.value = false;
    scannerStarting.value = false;
    flashing.value = false;
    window.clearTimeout(flashTimer);
}

/** A rejected scan gets a distinct double buzz while the camera stays open. */
watch(
    () => props.feedback,
    (feedback) => {
        if (scannerOpen.value && feedback?.tone === 'error') {
            vibrate([90, 60, 90]);
        }
    },
);

onBeforeUnmount(() => {
    window.clearTimeout(flashTimer);
    scanner?.destroy();
});
</script>

<template>
    <div class="grid gap-3">
        <div class="flex flex-col gap-3 sm:flex-row">
            <Button
                v-if="!scannerOpen"
                type="button"
                size="lg"
                class="min-h-12 flex-1"
                @click="startScanner"
            >
                <QrCode class="size-5" />{{
                    continuous
                        ? 'Scanner des codes QR à la suite'
                        : 'Scanner un code QR'
                }}
            </Button>
            <Button
                v-if="scannerOpen"
                type="button"
                size="lg"
                variant="outline"
                class="min-h-12"
                @click="stopScanner()"
            >
                <CameraOff class="size-5" />Fermer la caméra
            </Button>
        </div>
        <div
            v-if="scannerOpen"
            class="relative overflow-hidden rounded-xl bg-black transition-shadow"
            :class="{ 'ring-kizai-soft-jade ring-4': flashing }"
        >
            <video
                ref="video"
                class="aspect-square w-full object-cover sm:aspect-video"
                muted
                playsinline
            ></video>
            <div
                v-if="scannerStarting"
                class="absolute inset-0 grid place-items-center bg-black/60 text-white"
            >
                <span class="flex items-center gap-2"
                    ><Spinner />Ouverture de la caméra…</span
                >
            </div>
            <div
                v-if="continuous && flashing"
                class="bg-kizai-jade/35 pointer-events-none absolute inset-0 grid place-items-center"
                aria-hidden="true"
            >
                <CheckCircle2 class="size-16 text-white drop-shadow" />
            </div>
            <div
                v-if="continuous && !scannerStarting"
                class="absolute inset-x-0 bottom-0 grid gap-1 bg-black/70 p-3 text-sm text-white"
                aria-hidden="true"
            >
                <p v-if="busy" class="flex items-center gap-2 font-medium">
                    <Spinner />Ajout en cours…
                </p>
                <p
                    v-else-if="feedback"
                    class="flex items-start gap-2 font-medium"
                    :class="
                        feedback.tone === 'error'
                            ? 'text-kizai-pale-mustard'
                            : 'text-white'
                    "
                >
                    <AlertCircle
                        v-if="feedback.tone === 'error'"
                        class="mt-0.5 size-4 shrink-0"
                    />
                    <CheckCircle2 v-else class="mt-0.5 size-4 shrink-0" />
                    {{ feedback.message }}
                </p>
                <p v-if="!busy" class="text-xs text-white/80">
                    {{ scanCount }} code(s) lu(s) · la caméra reste ouverte pour
                    le suivant.
                </p>
            </div>
        </div>
        <div
            v-if="scannerError"
            role="alert"
            class="bg-destructive/10 text-destructive flex gap-3 rounded-lg p-3 text-sm"
        >
            <AlertCircle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{
                scannerError
            }}
        </div>
    </div>
</template>

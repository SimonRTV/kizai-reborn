<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowLeft, Printer } from '@lucide/vue';
import QrLabelController from '@/actions/App/Http/Controllers/QrLabelController';
import { Button } from '@/components/ui/button';

defineProps<{
    station: { id: number; name: string };
    labels: Array<{
        type: string;
        asset_tag: string;
        name: string;
        detail: string;
        url: string;
        qr_code: string;
    }>;
}>();

function printPage(): void {
    window.print();
}
</script>

<template>
    <main class="qr-print-page min-h-screen bg-white p-4 text-black sm:p-8">
        <header
            class="qr-print-controls mx-auto mb-6 flex max-w-5xl items-center justify-between gap-3"
        >
            <Button as-child variant="outline">
                <Link :href="QrLabelController.index()">
                    <ArrowLeft data-icon="inline-start" />Retour aux étiquettes
                </Link>
            </Button>
            <Button type="button" @click="printPage">
                <Printer data-icon="inline-start" />Imprimer
            </Button>
        </header>

        <div
            class="qr-label-grid mx-auto grid max-w-5xl grid-cols-1 gap-4 sm:grid-cols-2"
        >
            <article
                v-for="label in labels"
                :key="label.url"
                class="qr-label flex break-inside-avoid gap-4 border-2 border-black p-4"
            >
                <img
                    :src="label.qr_code"
                    :alt="`Code QR pour ${label.asset_tag}`"
                    class="size-36 shrink-0"
                />
                <div class="min-w-0 self-center">
                    <p
                        class="text-[10px] font-bold tracking-[0.18em] uppercase"
                    >
                        {{ station.name }} · {{ label.type }}
                    </p>
                    <p class="mt-2 font-mono text-lg font-bold">
                        {{ label.asset_tag }}
                    </p>
                    <h1 class="mt-1 text-xl leading-tight font-bold">
                        {{ label.name }}
                    </h1>
                    <p class="mt-2 text-xs">{{ label.detail }}</p>
                    <p
                        class="mt-3 text-[8px] leading-tight break-all text-gray-600"
                    >
                        {{ label.url }}
                    </p>
                </div>
            </article>
        </div>
    </main>
</template>

<style>
@page {
    margin: 10mm;
}

@media print {
    .qr-print-page {
        padding: 0 !important;
    }

    .qr-print-controls {
        display: none !important;
    }

    .qr-label-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 5mm !important;
    }

    .qr-label {
        min-height: 50mm;
        page-break-inside: avoid;
    }
}
</style>

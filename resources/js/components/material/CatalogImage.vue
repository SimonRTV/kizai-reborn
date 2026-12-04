<script setup lang="ts">
import { Boxes, PackageOpen } from '@lucide/vue';

withDefaults(
    defineProps<{
        src?: string | null;
        alt: string;
        kind?: 'equipment' | 'kit';
    }>(),
    {
        src: null,
        kind: 'equipment',
    },
);
</script>

<template>
    <div
        class="bg-muted grid aspect-square shrink-0 place-items-center overflow-hidden"
    >
        <img
            v-if="src"
            :src="src"
            :alt="alt"
            class="size-full object-cover"
            loading="lazy"
            decoding="async"
        />
        <Boxes
            v-else-if="kind === 'kit'"
            class="text-muted-foreground/60 size-1/3"
            aria-hidden="true"
        />
        <PackageOpen
            v-else
            class="text-muted-foreground/60 size-1/3"
            aria-hidden="true"
        />
    </div>
</template>

<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();

const page = usePage();
const iconUrl = computed(() => page.props.branding.iconUrl);
</script>

<template>
    <img
        v-if="iconUrl"
        :src="iconUrl"
        alt=""
        aria-hidden="true"
        class="object-contain"
        v-bind="$attrs"
    />
    <svg
        v-else
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 48 48"
        :class="className"
        v-bind="$attrs"
    >
        <path
            d="M37.6 15.8a16 16 0 1 0 0 16.4"
            fill="none"
            stroke="currentColor"
            stroke-width="4.5"
            stroke-linecap="square"
        />
        <rect x="36" y="20" width="8" height="8" fill="#CD6D4C" />
    </svg>
</template>

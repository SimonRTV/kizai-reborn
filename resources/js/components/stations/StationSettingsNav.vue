<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { StationSettingsSection } from './types';

defineProps<{
    sections: StationSettingsSection[];
}>();

const { isCurrentUrl } = useCurrentUrl();
</script>

<template>
    <nav
        v-if="sections.length > 1"
        class="flex flex-wrap gap-1"
        aria-label="Paramètres de la station"
    >
        <Button
            v-for="section in sections"
            :key="section.key"
            variant="ghost"
            class="admin-settings-link min-h-11 px-4"
            as-child
        >
            <Link
                :href="section.href"
                :aria-current="isCurrentUrl(section.href) ? 'page' : undefined"
            >
                {{ section.title }}
            </Link>
        </Button>
    </nav>
</template>

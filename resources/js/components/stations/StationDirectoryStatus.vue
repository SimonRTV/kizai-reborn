<script setup lang="ts">
defineProps<{ active: boolean; feminine?: boolean }>();
</script>

<template>
    <span
        class="inline-flex w-fit items-center gap-1.5 rounded-full px-2 py-1 text-xs leading-none font-medium"
        :class="
            active
                ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                : 'bg-muted text-muted-foreground'
        "
    >
        <span aria-hidden="true" class="size-1.5 rounded-full bg-current" />
        {{
            active
                ? feminine
                    ? 'Active'
                    : 'Actif'
                : feminine
                  ? 'Inactive'
                  : 'Inactif'
        }}
    </span>
</template>

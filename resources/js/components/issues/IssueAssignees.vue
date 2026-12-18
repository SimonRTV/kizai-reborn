<script setup lang="ts">
import { UserRound } from '@lucide/vue';
import type { UserReference } from '@/types';

/**
 * "Responsables : …" line of an issue or of a maintenance work order: the members assigned to it.
 * Renders nothing when nobody is assigned, unless `placeholder` is set (open work a manager can assign).
 */
defineProps<{
    assignees: UserReference[];
    /** Shown instead of the names when nobody is assigned. */
    placeholder?: string;
}>();
</script>

<template>
    <p
        v-if="assignees.length || placeholder"
        data-test="issue-assignees"
        class="flex flex-wrap items-center gap-1.5 text-sm"
    >
        <UserRound class="text-muted-foreground size-4" aria-hidden="true" />
        <span class="text-muted-foreground">Responsables :</span>
        <span v-if="assignees.length" class="font-medium">{{
            assignees.map((user) => user.name).join(', ')
        }}</span>
        <span v-else class="text-muted-foreground">{{ placeholder }}</span>
    </p>
</template>

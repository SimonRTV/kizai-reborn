<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { UserRoundPlus } from '@lucide/vue';
import { ref } from 'vue';
import { assign } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import InputError from '@/components/InputError.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { UserReference } from '@/types';

/**
 * "Assigner" button and dialog of an open issue: tick the members responsible for the repair or its
 * follow-up. The selection restarts from the saved assignees each time the dialog opens; newly assigned
 * members are notified by the server. Maintenance work orders (`workOrder`) use the maintenance wording.
 */
const props = defineProps<{
    issue: { id: number; assignees: UserReference[] };
    members: UserReference[];
    /** Asset tag and name shown in the dialog. */
    equipmentLabel: string;
    /** The issue is maintenance work (maintenance or preventive type), not an incident. */
    workOrder?: boolean;
}>();

const open = ref(false);
const form = useForm<{ assignee_ids: number[] }>({ assignee_ids: [] });

function onOpenChange(value: boolean): void {
    if (value) {
        form.clearErrors();
        // Assignees who can no longer be assigned (disabled, access revoked) have no checkbox: leave them out.
        form.assignee_ids = props.issue.assignees
            .map((user) => user.id)
            .filter((id) => props.members.some((member) => member.id === id));
    }

    open.value = value;
}

function submit(): void {
    form.submit(assign(props.issue.id), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}

function firstError(): string | undefined {
    const errors = form.errors as Record<string, string | undefined>;

    return (
        errors.assignee_ids ??
        Object.entries(errors).find(([key]) =>
            key.startsWith('assignee_ids.'),
        )?.[1]
    );
}
</script>

<template>
    <AlertDialog :open="open" @update:open="onOpenChange">
        <AlertDialogTrigger as-child>
            <Button type="button" variant="outline" size="sm">
                <UserRoundPlus class="size-4" />Assigner
            </Button>
        </AlertDialogTrigger>
        <AlertDialogContent>
            <form class="grid gap-4" @submit.prevent="submit">
                <AlertDialogHeader>
                    <AlertDialogTitle>{{
                        workOrder
                            ? 'Responsables de la maintenance'
                            : 'Responsables de l’incident'
                    }}</AlertDialogTitle>
                    <AlertDialogDescription>
                        {{ equipmentLabel }}.
                        {{
                            workOrder
                                ? 'Les personnes cochées réalisent ou suivent l’intervention et sont prévenues de leur assignation.'
                                : 'Les personnes cochées suivent la réparation et sont prévenues de leur assignation.'
                        }}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <fieldset
                    class="grid max-h-72 gap-1 overflow-y-auto rounded-lg border p-2"
                >
                    <legend class="sr-only">Responsables de la station</legend>
                    <label
                        v-for="member in members"
                        :key="member.id"
                        class="hover:bg-muted/60 flex min-h-11 items-center gap-3 rounded-md px-2 text-sm"
                    >
                        <input
                            v-model="form.assignee_ids"
                            type="checkbox"
                            :value="member.id"
                            class="accent-kizai-jade size-4"
                        />
                        {{ member.name }}
                    </label>
                </fieldset>
                <InputError :message="firstError()" />
                <AlertDialogFooter>
                    <AlertDialogCancel type="button">Annuler</AlertDialogCancel>
                    <Button type="submit" :disabled="form.processing">
                        <Spinner v-if="form.processing" />Enregistrer
                    </Button>
                </AlertDialogFooter>
            </form>
        </AlertDialogContent>
    </AlertDialog>
</template>

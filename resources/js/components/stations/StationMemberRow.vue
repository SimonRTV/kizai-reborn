<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import StationController from '@/actions/App/Http/Controllers/StationController';
import InputError from '@/components/InputError.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import type { StationMember } from './types';

defineProps<{
    member: StationMember;
    canManageMembers: boolean;
    canAssignElevatedRoles: boolean;
    removalError?: string;
}>();

const emit = defineEmits<{
    remove: [member: StationMember];
}>();
</script>

<template>
    <article class="py-4">
        <template v-if="canManageMembers && member.can_manage">
            <Form
                v-bind="StationController.updateMember.form(member.id)"
                v-slot="{ errors, processing }"
                :options="{ preserveScroll: true }"
                class="grid grid-cols-1 items-end gap-3 md:grid-cols-[minmax(0,1.5fr)_10rem_1fr_1fr_auto]"
            >
                <div class="min-w-0">
                    <p class="truncate font-medium">{{ member.name }}</p>
                    <p class="text-muted-foreground truncate text-xs">
                        {{ member.email }}
                    </p>
                </div>
                <div class="grid gap-1">
                    <Label :for="`member-role-${member.id}`">Rôle</Label>
                    <NativeSelect
                        :id="`member-role-${member.id}`"
                        name="role"
                        class="h-10"
                        :default-value="member.role"
                    >
                        <option value="member">Membre</option>
                        <option
                            v-if="canAssignElevatedRoles"
                            value="technician"
                        >
                            Technicien
                        </option>
                        <option v-if="canAssignElevatedRoles" value="manager">
                            Responsable
                        </option>
                    </NativeSelect>
                </div>
                <label class="flex items-center gap-2 pb-2 text-sm">
                    <input type="hidden" name="can_auto_approve" value="0" />
                    <input
                        type="checkbox"
                        name="can_auto_approve"
                        value="1"
                        :checked="member.can_auto_approve"
                        class="accent-kizai-jade"
                    />
                    Approbation automatique
                </label>
                <label class="flex items-center gap-2 pb-2 text-sm">
                    <input type="hidden" name="can_self_service" value="0" />
                    <input
                        type="checkbox"
                        name="can_self_service"
                        value="1"
                        :checked="member.can_self_service"
                        class="accent-kizai-jade"
                    />
                    Libre-service
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    size="sm"
                    :disabled="processing"
                >
                    <Spinner v-if="processing" data-icon="inline-start" />
                    Enregistrer
                </Button>
                <InputError
                    class="md:col-span-5"
                    :message="errors.role ?? errors.member"
                />
            </Form>
            <InputError class="mt-2" :message="removalError" />
            <Button
                type="button"
                variant="outline"
                size="sm"
                class="mt-2"
                @click="emit('remove', member)"
            >
                <Trash2 class="size-4" />
                Retirer le membre
            </Button>
        </template>
        <div v-else class="flex items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="truncate font-medium">{{ member.name }}</p>
                <p class="text-muted-foreground truncate text-xs">
                    {{ member.email }}
                </p>
            </div>
            <StatusBadge :value="member.role" />
        </div>
    </article>
</template>

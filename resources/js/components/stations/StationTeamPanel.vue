<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { MailPlus, Users } from '@lucide/vue';
import { computed } from 'vue';
import StationInvitationController from '@/actions/App/Http/Controllers/StationInvitationController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import type { Station } from '@/types';
import StationInvitationRow from './StationInvitationRow.vue';
import StationMemberRow from './StationMemberRow.vue';
import type { StationInvitationSummary, StationMember } from './types';

const props = defineProps<{
    station: Station;
    members: StationMember[];
    invitations: StationInvitationSummary[];
    invitationExpiryDays: number;
    canManageMembers: boolean;
    canAssignElevatedRoles: boolean;
    removalErrors: Record<number, string>;
    resendErrors: Record<number, string>;
    resendingInvitationId: number | null;
}>();

const emit = defineEmits<{
    removeMember: [member: StationMember];
    revokeInvitation: [invitation: StationInvitationSummary];
    resendInvitation: [invitation: StationInvitationSummary];
}>();

const invitationValidity = computed(() =>
    props.invitationExpiryDays === 1
        ? '1 jour'
        : `${props.invitationExpiryDays} jours`,
);

const pendingInvitations = computed(() =>
    props.invitations.filter((invitation) => !invitation.is_expired),
);

const expiredInvitations = computed(() =>
    props.invitations.filter((invitation) => invitation.is_expired),
);

const invitationGroups = computed(() =>
    [
        {
            title: 'Invitations en attente',
            invitations: pendingInvitations.value,
        },
        {
            title: 'Invitations expirées',
            invitations: expiredInvitations.value,
        },
    ].filter((group) => group.invitations.length > 0),
);
</script>

<template>
    <section class="admin-panel bg-card rounded-xl border p-5 shadow-sm">
        <div class="flex items-center gap-3">
            <Users class="text-primary size-5" />
            <h2 class="font-semibold">Équipe et autorisations</h2>
        </div>
        <Form
            v-if="canManageMembers"
            v-bind="StationInvitationController.store.form()"
            v-slot="{ errors, processing }"
            :options="{ preserveScroll: true }"
            reset-on-success
            class="bg-muted/30 mt-5 grid grid-cols-1 gap-3 rounded-lg border p-4 md:grid-cols-5"
        >
            <div class="grid gap-2 md:col-span-2">
                <Label for="invitation-email">Invitation par e-mail</Label>
                <Input
                    id="invitation-email"
                    name="email"
                    type="email"
                    required
                    maxlength="255"
                    placeholder="prenom.nom@exemple.ch"
                    :aria-invalid="Boolean(errors.email)"
                />
                <InputError :message="errors.email" />
            </div>
            <div class="grid gap-2">
                <Label for="invitation-role">Rôle</Label>
                <NativeSelect
                    id="invitation-role"
                    name="role"
                    class="h-10"
                    default-value="member"
                >
                    <option value="member">Membre</option>
                    <option v-if="canAssignElevatedRoles" value="technician">
                        Technicien
                    </option>
                    <option v-if="canAssignElevatedRoles" value="manager">
                        Responsable
                    </option>
                </NativeSelect>
                <InputError :message="errors.role" />
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input type="hidden" name="can_auto_approve" value="0" />
                <input
                    type="checkbox"
                    name="can_auto_approve"
                    value="1"
                    class="accent-kizai-jade"
                />
                Approbation automatique
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input type="hidden" name="can_self_service" value="0" />
                <input
                    type="checkbox"
                    name="can_self_service"
                    value="1"
                    class="accent-kizai-jade"
                />
                Libre-service
            </label>
            <Button
                type="submit"
                :disabled="processing"
                class="md:col-span-5 md:w-fit"
            >
                <Spinner v-if="processing" data-icon="inline-start" />
                <MailPlus v-else class="size-4" />
                Envoyer l’invitation valable {{ invitationValidity }}
            </Button>
        </Form>

        <div class="mt-5 divide-y">
            <StationMemberRow
                v-for="member in members"
                :key="member.id"
                :member="member"
                :can-manage-members="canManageMembers"
                :can-assign-elevated-roles="canAssignElevatedRoles"
                :removal-error="removalErrors[member.id]"
                @remove="emit('removeMember', $event)"
            />
        </div>

        <div
            v-for="group in invitationGroups"
            :key="group.title"
            class="mt-5 border-t pt-5"
        >
            <h3 class="text-sm font-semibold">{{ group.title }}</h3>
            <div class="mt-3 grid grid-cols-1 gap-2">
                <StationInvitationRow
                    v-for="invitation in group.invitations"
                    :key="invitation.id"
                    :invitation="invitation"
                    :can-manage-members="canManageMembers"
                    :timezone="station.timezone"
                    :resending="resendingInvitationId === invitation.id"
                    :resend-error="resendErrors[invitation.id]"
                    @revoke="emit('revokeInvitation', $event)"
                    @resend="emit('resendInvitation', $event)"
                />
            </div>
        </div>
    </section>
</template>

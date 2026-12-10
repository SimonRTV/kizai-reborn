<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import StationController from '@/actions/App/Http/Controllers/StationController';
import StationInvitationController from '@/actions/App/Http/Controllers/StationInvitationController';
import { ConfirmationAction, PageHeader } from '@/components/application';
import StationIdentityForm from '@/components/stations/StationIdentityForm.vue';
import StationSettingsNav from '@/components/stations/StationSettingsNav.vue';
import StationTeamPanel from '@/components/stations/StationTeamPanel.vue';
import type {
    StationInvitationSummary,
    StationMember,
    StationSettingsSection,
} from '@/components/stations/types';
import type { Station } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Paramètres de la station',
                href: StationController.edit(),
            },
        ],
    },
});

const props = defineProps<{
    station: Station;
    members: StationMember[];
    invitations: StationInvitationSummary[];
    sections: StationSettingsSection[];
    invitationExpiryDays: number;
    timezones: string[];
    canManageMembers: boolean;
    canUpdateStation: boolean;
}>();

const memberToRemove = ref<StationMember | null>(null);
const removeMemberOpen = ref(false);
const removingMember = ref(false);
const removalErrors = ref<Record<number, string>>({});

const invitationToRevoke = ref<StationInvitationSummary | null>(null);
const revokeInvitationOpen = ref(false);
const revokingInvitation = ref(false);

const resendingInvitationId = ref<number | null>(null);
const resendErrors = ref<Record<number, string>>({});

const removeMemberDescription = computed(() =>
    memberToRemove.value
        ? `${memberToRemove.value.name} (${memberToRemove.value.email}) perdra l’accès à ${props.station.name}.`
        : '',
);

const revokeInvitationDescription = computed(() =>
    invitationToRevoke.value
        ? `L’invitation envoyée à ${invitationToRevoke.value.email} ne pourra plus être utilisée.`
        : '',
);

function askRemoveMember(member: StationMember): void {
    memberToRemove.value = member;
    removeMemberOpen.value = true;
}

function removeMember(): void {
    const member = memberToRemove.value;

    if (!member) {
        return;
    }

    router.delete(StationController.removeMember(member.id), {
        preserveScroll: true,
        onStart: () => {
            removingMember.value = true;
            removalErrors.value = {};
        },
        onSuccess: () => {
            removeMemberOpen.value = false;
        },
        onError: (errors) => {
            removeMemberOpen.value = false;

            if (errors.member) {
                removalErrors.value = { [member.id]: errors.member };
            }
        },
        onFinish: () => {
            removingMember.value = false;
        },
    });
}

function resendInvitation(invitation: StationInvitationSummary): void {
    router.post(
        StationInvitationController.resend(invitation.id),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                resendingInvitationId.value = invitation.id;
                resendErrors.value = {};
            },
            onError: (errors) => {
                if (errors.invitation) {
                    resendErrors.value = { [invitation.id]: errors.invitation };
                }
            },
            onFinish: () => {
                resendingInvitationId.value = null;
            },
        },
    );
}

function askRevokeInvitation(invitation: StationInvitationSummary): void {
    invitationToRevoke.value = invitation;
    revokeInvitationOpen.value = true;
}

function revokeInvitation(): void {
    const invitation = invitationToRevoke.value;

    if (!invitation) {
        return;
    }

    router.delete(StationInvitationController.destroy(invitation.id), {
        preserveScroll: true,
        onStart: () => {
            revokingInvitation.value = true;
        },
        onSuccess: () => {
            revokeInvitationOpen.value = false;
        },
        onFinish: () => {
            revokingInvitation.value = false;
        },
    });
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-7 p-4 md:p-8"
        >
            <PageHeader
                title="Paramètres de la station"
                :description="`Identité, membres et invitations de ${station.name}.`"
            />

            <StationSettingsNav :sections="sections" />

            <StationIdentityForm
                v-if="canUpdateStation"
                :station="station"
                :timezones="timezones"
            />

            <StationTeamPanel
                :station="station"
                :members="members"
                :invitations="invitations"
                :invitation-expiry-days="invitationExpiryDays"
                :can-manage-members="canManageMembers"
                :can-assign-elevated-roles="canUpdateStation"
                :removal-errors="removalErrors"
                :resend-errors="resendErrors"
                :resending-invitation-id="resendingInvitationId"
                @remove-member="askRemoveMember"
                @revoke-invitation="askRevokeInvitation"
                @resend-invitation="resendInvitation"
            />

            <ConfirmationAction
                v-model:open="removeMemberOpen"
                title="Retirer ce membre ?"
                :description="removeMemberDescription"
                confirm-label="Retirer le membre"
                pending-label="Retrait…"
                :processing="removingMember"
                @confirm="removeMember"
            />
            <ConfirmationAction
                v-model:open="revokeInvitationOpen"
                title="Révoquer cette invitation ?"
                :description="revokeInvitationDescription"
                confirm-label="Révoquer l’invitation"
                pending-label="Révocation…"
                :processing="revokingInvitation"
                @confirm="revokeInvitation"
            />
        </main>
    </div>
</template>

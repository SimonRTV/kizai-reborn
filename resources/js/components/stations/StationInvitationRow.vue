<script setup lang="ts">
import { Send } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { membershipRoleLabels } from './types';
import type { StationInvitationSummary } from './types';

const props = defineProps<{
    invitation: StationInvitationSummary;
    canManageMembers: boolean;
    timezone: string;
    resending?: boolean;
    resendError?: string;
}>();

const emit = defineEmits<{
    revoke: [invitation: StationInvitationSummary];
    resend: [invitation: StationInvitationSummary];
}>();

const expiresAt = computed(() =>
    new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(props.invitation.expires_at)),
);
</script>

<template>
    <div class="bg-muted/40 rounded-lg p-3">
        <div
            class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center"
        >
            <div class="min-w-0">
                <p class="flex items-center gap-2 text-sm font-medium">
                    <span class="truncate">{{ invitation.email }}</span>
                    <Badge v-if="invitation.is_expired" variant="outline">
                        Expirée
                    </Badge>
                </p>
                <p class="text-muted-foreground text-xs">
                    {{ membershipRoleLabels[invitation.role] }} ·
                    {{ invitation.is_expired ? 'expirée le' : 'expire le' }}
                    {{ expiresAt }}
                </p>
            </div>
            <div v-if="canManageMembers" class="flex shrink-0 gap-1">
                <Button
                    v-if="invitation.can_resend"
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="resending"
                    @click="emit('resend', invitation)"
                >
                    <Spinner v-if="resending" data-icon="inline-start" />
                    <Send v-else class="size-4" />
                    Renvoyer
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="emit('revoke', invitation)"
                >
                    Révoquer
                </Button>
            </div>
        </div>
        <InputError class="mt-2" :message="resendError" />
    </div>
</template>

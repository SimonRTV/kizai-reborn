<script setup lang="ts">
import { Form, Link } from '@inertiajs/vue3';
import { Building2, CheckCircle2, LogOut } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { MembershipRole } from '@/types';

defineOptions({
    layout: {
        title: 'Invitation à une station',
        description: 'Rejoignez un espace partagé de gestion du matériel Kizai',
    },
});

const props = defineProps<{
    invitation: {
        station: { name: string };
        email: string;
        role: MembershipRole;
        expires_at: string;
    };
    acceptUrl: string;
    isAuthenticated: boolean;
    emailMatches: boolean;
    currentEmail: string | null;
    switchAccountUrl: string | null;
    registrationEnabled: boolean;
    registrationUrl: string | null;
    loginUrl: string;
}>();

const roleLabels: Record<MembershipRole, string> = {
    manager: 'responsable',
    technician: 'technicien',
    member: 'membre',
};

const roleLabel = computed(
    () => roleLabels[props.invitation.role] ?? roleLabels.member,
);
</script>

<template>
    <div class="grid gap-6">
        <div class="bg-card rounded-2xl border p-6 text-center shadow-sm">
            <div
                class="bg-kizai-soft-jade/30 text-kizai-deep-jade mx-auto flex size-12 items-center justify-center rounded-xl"
            >
                <Building2 class="size-6" />
            </div>
            <h1 class="mt-4 text-xl font-semibold">
                Rejoindre {{ invitation.station.name }}
            </h1>
            <p class="text-muted-foreground mt-2 text-sm leading-6">
                L’invitation est destinée à
                <strong>{{ invitation.email }}</strong> avec le rôle
                {{ roleLabel }}.
            </p>
        </div>

        <div v-if="!isAuthenticated" class="grid gap-3">
            <Button as-child>
                <Link :href="loginUrl">Se connecter pour accepter</Link>
            </Button>
            <Button
                v-if="registrationEnabled && registrationUrl"
                as-child
                variant="outline"
            >
                <Link :href="registrationUrl">Créer un compte</Link>
            </Button>
            <p v-else class="text-muted-foreground text-center text-sm">
                Demandez à un administrateur de créer votre compte avec
                {{ invitation.email }}.
            </p>
        </div>

        <div v-else-if="!emailMatches" class="grid gap-3">
            <div
                class="border-kizai-terracotta/30 bg-kizai-terracotta/10 text-kizai-terracotta rounded-xl border p-4 text-sm"
            >
                <template v-if="currentEmail">
                    Vous êtes connecté avec <strong>{{ currentEmail }}</strong
                    >.
                </template>
                Connectez-vous avec {{ invitation.email }} pour accepter cette
                invitation.
            </div>
            <Form
                v-if="switchAccountUrl"
                :action="switchAccountUrl"
                method="post"
                v-slot="{ processing }"
                class="grid"
            >
                <Button type="submit" variant="outline" :disabled="processing">
                    <Spinner v-if="processing" data-icon="inline-start" />
                    <LogOut v-else class="size-4" />
                    Se déconnecter et changer de compte
                </Button>
            </Form>
        </div>

        <Form
            v-else
            :action="acceptUrl"
            method="post"
            v-slot="{ errors, processing }"
            class="grid gap-3"
        >
            <InputError :message="errors.invitation" />
            <Button type="submit" :disabled="processing">
                <Spinner v-if="processing" data-icon="inline-start" />
                <CheckCircle2 v-else class="size-4" />
                Accepter l’invitation
            </Button>
        </Form>
    </div>
</template>

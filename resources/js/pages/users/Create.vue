<script setup lang="ts">
import UserController from '@/actions/App/Http/Controllers/UserController';
import { PageHeader } from '@/components/application';
import { Alert, AlertDescription } from '@/components/ui/alert';
import UserForm from '@/components/users/UserForm.vue';
import type { UserRoleOption } from '@/types';

defineProps<{
    roles: UserRoleOption[];
    canManageVerification: boolean;
    /** Name of the station the new account joins automatically (single-station installs), if any. */
    automaticStation: string | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Utilisateurs',
                href: UserController.index(),
            },
            {
                title: 'Nouvel utilisateur',
                href: UserController.create(),
            },
        ],
    },
});
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                title="Nouvel utilisateur"
                description="Créez un compte, attribuez ses accès et envoyez une invitation sécurisée."
            />

            <Alert
                v-if="automaticStation"
                role="status"
                data-test="automatic-station-notice"
            >
                <AlertDescription>
                    Ce compte rejoindra automatiquement la station «
                    {{ automaticStation }} ».
                </AlertDescription>
            </Alert>

            <UserForm
                :roles="roles"
                :can-manage-verification="canManageVerification"
            />
        </main>
    </div>
</template>

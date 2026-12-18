<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { RotateCcw, Save, ShieldCheck } from '@lucide/vue';
import { computed } from 'vue';
import StationController from '@/actions/App/Http/Controllers/StationController';
import StationRoleController from '@/actions/App/Http/Controllers/StationRoleController';
import { PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import StationSettingsNav from '@/components/stations/StationSettingsNav.vue';
import type {
    StationCapabilityOption,
    StationRoleOption,
    StationSettingsSection,
} from '@/components/stations/types';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { MembershipRole, Station } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Paramètres de la station',
                href: StationController.edit(),
            },
            {
                title: 'Rôles',
                href: StationRoleController.edit(),
            },
        ],
    },
});

const props = defineProps<{
    station: Pick<Station, 'id' | 'name'>;
    sections: StationSettingsSection[];
    roles: StationRoleOption[];
    capabilities: StationCapabilityOption[];
    granted: Record<string, string[]>;
}>();

const configurableRoles = computed(() =>
    props.roles.filter((role) => role.configurable),
);

const form = useForm({
    capabilities: Object.fromEntries(
        configurableRoles.value.map((role) => [
            role.value,
            [...(props.granted[role.value] ?? [])],
        ]),
    ) as Record<string, string[]>,
});

const errorMessages = computed(() =>
    Object.entries(form.errors)
        .filter(([key]) => key.startsWith('capabilities'))
        .map(([, message]) => message),
);

const matchesDefaults = computed(() =>
    configurableRoles.value.every((role) =>
        props.capabilities.every(
            (capability) =>
                isGranted(role.value, capability.value) ===
                capability.default_roles.includes(role.value),
        ),
    ),
);

function isGranted(role: MembershipRole, capability: string): boolean {
    return form.capabilities[role]?.includes(capability) ?? false;
}

/**
 * Granting a capability also grants the ones it requires; withdrawing one also withdraws those that require it.
 */
function toggle(
    role: MembershipRole,
    capability: StationCapabilityOption,
    granted: boolean,
): void {
    const next = new Set(form.capabilities[role]);

    if (granted) {
        next.add(capability.value);
        capability.requires.forEach((required) => next.add(required));
    } else {
        next.delete(capability.value);
        props.capabilities
            .filter((other) => other.requires.includes(capability.value))
            .forEach((other) => next.delete(other.value));
    }

    form.capabilities[role] = props.capabilities
        .map((option) => option.value)
        .filter((value) => next.has(value));
}

function restoreDefaults(): void {
    configurableRoles.value.forEach((role) => {
        form.capabilities[role.value] = props.capabilities
            .filter((capability) =>
                capability.default_roles.includes(role.value),
            )
            .map((capability) => capability.value);
    });
}

function save(): void {
    form.submit(StationRoleController.update(), { preserveScroll: true });
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader
                title="Rôles de la station"
                :description="`Ce que les techniciens et les membres de ${station.name} peuvent faire.`"
            />

            <StationSettingsNav :sections="sections" />

            <form
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                @submit.prevent="save"
            >
                <div class="flex items-center gap-3">
                    <ShieldCheck class="text-primary size-5" />
                    <h2 class="font-semibold">Droits par rôle</h2>
                </div>
                <p class="text-muted-foreground mt-2 text-sm">
                    Les responsables disposent toujours de tous les droits. Le
                    rôle de chaque personne se choisit dans « Station et équipe
                    ».
                </p>

                <div class="mt-5 overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead class="min-w-64">Droit</TableHead>
                                <TableHead
                                    v-for="role in roles"
                                    :key="role.value"
                                    class="w-28 text-center"
                                >
                                    {{ role.label }}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow
                                v-for="capability in capabilities"
                                :key="capability.value"
                            >
                                <TableCell class="whitespace-normal">
                                    <strong class="block text-sm">
                                        {{ capability.label }}
                                    </strong>
                                    <span class="text-muted-foreground text-xs">
                                        {{ capability.description }}
                                    </span>
                                </TableCell>
                                <TableCell
                                    v-for="role in roles"
                                    :key="role.value"
                                    class="text-center"
                                >
                                    <input
                                        v-if="role.configurable"
                                        type="checkbox"
                                        class="accent-kizai-jade size-4"
                                        :aria-label="`${capability.label} — ${role.label}`"
                                        :checked="
                                            isGranted(
                                                role.value,
                                                capability.value,
                                            )
                                        "
                                        @change="
                                            toggle(
                                                role.value,
                                                capability,
                                                (
                                                    $event.target as HTMLInputElement
                                                ).checked,
                                            )
                                        "
                                    />
                                    <input
                                        v-else
                                        type="checkbox"
                                        class="accent-kizai-jade size-4"
                                        :aria-label="`${capability.label} — ${role.label}`"
                                        checked
                                        disabled
                                    />
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>

                <InputError
                    v-for="message in errorMessages"
                    :key="message"
                    class="mt-3"
                    :message="message"
                />

                <div class="mt-5 flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing || matchesDefaults"
                        @click="restoreDefaults"
                    >
                        <RotateCcw class="size-4" />
                        Rétablir les droits par défaut
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || !form.isDirty"
                    >
                        <Spinner
                            v-if="form.processing"
                            data-icon="inline-start"
                        />
                        <Save v-else class="size-4" />
                        Enregistrer les droits
                    </Button>
                </div>
            </form>
        </main>
    </div>
</template>

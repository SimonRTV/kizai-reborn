<script setup lang="ts">
import { Form, router } from '@inertiajs/vue3';
import { Archive, ArchiveRestore, Building2, Crown } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import {
    archive,
    assignManager,
    index,
    restore,
} from '@/actions/App/Http/Controllers/StationAdministrationController';
import {
    ConfirmationAction,
    EmptyState,
    PageHeader,
} from '@/components/application';
import InputError from '@/components/InputError.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';

type StationStatus = 'active' | 'managerless' | 'archived';

type StationManager = {
    id: number;
    name: string;
    email: string;
    is_disabled: boolean;
};

type AdministeredStation = {
    id: number;
    name: string;
    slug: string;
    timezone: string;
    status: StationStatus;
    archived_at: string | null;
    created_at: string | null;
    members_count: number;
    managers_count: number;
    active_managers_count: number;
    equipment_count: number;
    items_in_custody_count: number;
    managers: StationManager[];
};

type AccountOption = { id: number; name: string; email: string };

const props = defineProps<{
    stations: AdministeredStation[];
    users: AccountOption[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Stations',
                href: index(),
            },
        ],
    },
});

const statusLabels: Record<StationStatus, string> = {
    active: 'Active',
    managerless: 'Sans responsable actif',
    archived: 'Archivée',
};

const managerStation = ref<AdministeredStation | null>(null);
const managerOpen = ref(false);
const stationToArchive = ref<AdministeredStation | null>(null);
const archiveOpen = ref(false);
const processingId = ref<number | null>(null);

/** Accounts that are not already an active manager of the station being repaired. */
const managerCandidates = computed(() => {
    const managerIds = new Set(
        (managerStation.value?.managers ?? [])
            .filter((manager) => !manager.is_disabled)
            .map((manager) => manager.id),
    );

    return props.users.filter((user) => !managerIds.has(user.id));
});

const archiveDescription = computed(() => {
    const station = stationToArchive.value;

    if (!station) {
        return '';
    }

    const audience =
        station.members_count === 0
            ? 'Cette station n’a aucun membre : elle disparaîtra simplement des listes.'
            : station.members_count === 1
              ? 'Son unique membre ne verra plus cette station ni son matériel.'
              : `Ses ${station.members_count} membres ne verront plus cette station ni son matériel.`;

    return `${audience} L’historique est conservé et la station peut être réactivée à tout moment.`;
});

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('fr-CH', { dateStyle: 'medium' }).format(
        new Date(value),
    );
}

function openManagerDialog(station: AdministeredStation): void {
    managerStation.value = station;
    managerOpen.value = true;
}

function openArchiveDialog(station: AdministeredStation): void {
    stationToArchive.value = station;
    archiveOpen.value = true;
}

function showError(errors: Record<string, string>): void {
    toast.error(
        errors.station ??
            Object.values(errors)[0] ??
            'L’action n’a pas pu être effectuée.',
    );
}

function archiveStation(): void {
    const station = stationToArchive.value;

    if (!station) {
        return;
    }

    router.post(
        archive.url(station.id),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                processingId.value = station.id;
            },
            onSuccess: () => {
                archiveOpen.value = false;
            },
            onError: (errors) => {
                archiveOpen.value = false;
                showError(errors);
            },
            onFinish: () => {
                processingId.value = null;
            },
        },
    );
}

function restoreStation(station: AdministeredStation): void {
    router.delete(restore.url(station.id), {
        preserveScroll: true,
        onStart: () => {
            processingId.value = station.id;
        },
        onError: showError,
        onFinish: () => {
            processingId.value = null;
        },
    });
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader
                title="Stations"
                description="Supervisez toutes les stations : nommez un responsable quand une station n’en a plus, archivez ou réactivez un espace."
            />

            <Card class="admin-resource-table">
                <CardHeader>
                    <CardTitle>Toutes les stations</CardTitle>
                    <CardDescription>
                        Une station sans responsable actif ne peut plus être
                        gérée par ses membres : nommez-lui un responsable.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <!-- Below md every station is a stacked block: no sideways scrolling on a phone. -->
                    <Table
                        v-if="stations.length"
                        class="max-md:block"
                        data-test="stations-table"
                    >
                        <TableHeader class="max-md:hidden">
                            <TableRow>
                                <TableHead>Station</TableHead>
                                <TableHead>Statut</TableHead>
                                <TableHead>Responsables</TableHead>
                                <TableHead class="text-right">
                                    Membres
                                </TableHead>
                                <TableHead class="text-right">
                                    Matériel
                                </TableHead>
                                <TableHead class="text-right">
                                    Actions
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody class="max-md:block">
                            <TableRow
                                v-for="station in stations"
                                :key="station.id"
                                class="max-md:grid max-md:gap-3 max-md:py-4"
                                :data-test="`station-row-${station.id}`"
                            >
                                <TableCell
                                    class="align-top max-md:block max-md:p-0 max-md:whitespace-normal md:min-w-48"
                                >
                                    <p class="font-medium">
                                        {{ station.name }}
                                    </p>
                                    <p class="text-muted-foreground text-xs">
                                        {{ station.timezone }} · créée le
                                        {{ formatDate(station.created_at) }}
                                    </p>
                                </TableCell>
                                <TableCell
                                    class="align-top max-md:block max-md:p-0 max-md:whitespace-normal"
                                >
                                    <Badge
                                        :variant="
                                            station.status === 'active'
                                                ? 'outline'
                                                : station.status === 'archived'
                                                  ? 'secondary'
                                                  : 'destructive'
                                        "
                                    >
                                        {{ statusLabels[station.status] }}
                                    </Badge>
                                    <p
                                        v-if="station.archived_at"
                                        class="text-muted-foreground mt-1 text-xs"
                                    >
                                        depuis le
                                        {{ formatDate(station.archived_at) }}
                                    </p>
                                </TableCell>
                                <TableCell
                                    class="align-top max-md:block max-md:p-0 max-md:whitespace-normal md:min-w-48"
                                >
                                    <p
                                        class="text-muted-foreground text-xs md:hidden"
                                    >
                                        Responsables
                                    </p>
                                    <ul
                                        v-if="station.managers.length"
                                        class="grid gap-1"
                                    >
                                        <li
                                            v-for="manager in station.managers"
                                            :key="manager.id"
                                        >
                                            <span
                                                :class="
                                                    manager.is_disabled
                                                        ? 'text-muted-foreground line-through'
                                                        : ''
                                                "
                                                >{{ manager.name }}</span
                                            >
                                            <span
                                                v-if="manager.is_disabled"
                                                class="text-kizai-terracotta ml-1 text-xs"
                                                >compte suspendu</span
                                            >
                                        </li>
                                    </ul>
                                    <span v-else class="text-muted-foreground"
                                        >Aucun responsable</span
                                    >
                                </TableCell>
                                <TableCell
                                    class="text-right align-top tabular-nums max-md:block max-md:p-0 max-md:text-left max-md:whitespace-normal"
                                >
                                    <span
                                        class="text-muted-foreground text-xs md:hidden"
                                        >Membres :
                                    </span>
                                    {{ station.members_count }}
                                </TableCell>
                                <TableCell
                                    class="text-right align-top tabular-nums max-md:block max-md:p-0 max-md:text-left max-md:whitespace-normal"
                                >
                                    <span
                                        class="text-muted-foreground text-xs md:hidden"
                                        >Matériel :
                                    </span>
                                    {{ station.equipment_count }}
                                    <p
                                        v-if="station.items_in_custody_count"
                                        class="text-muted-foreground text-xs"
                                    >
                                        dont
                                        {{ station.items_in_custody_count }}
                                        sorti(s) ou à inspecter
                                    </p>
                                </TableCell>
                                <TableCell
                                    class="align-top max-md:block max-md:p-0 max-md:whitespace-normal"
                                >
                                    <div
                                        class="flex flex-wrap justify-end gap-2 max-md:justify-start"
                                    >
                                        <Button
                                            v-if="station.status !== 'archived'"
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                processingId === station.id
                                            "
                                            @click="openManagerDialog(station)"
                                        >
                                            <Crown data-icon="inline-start" />
                                            Nommer un responsable
                                        </Button>
                                        <Button
                                            v-if="station.status !== 'archived'"
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                processingId === station.id
                                            "
                                            @click="openArchiveDialog(station)"
                                        >
                                            <Archive data-icon="inline-start" />
                                            Archiver
                                        </Button>
                                        <Button
                                            v-else
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                processingId === station.id
                                            "
                                            @click="restoreStation(station)"
                                        >
                                            <Spinner
                                                v-if="
                                                    processingId === station.id
                                                "
                                                data-icon="inline-start"
                                            />
                                            <ArchiveRestore
                                                v-else
                                                data-icon="inline-start"
                                            />
                                            Réactiver
                                        </Button>
                                    </div>
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                    <EmptyState
                        v-else
                        title="Aucune station"
                        description="Aucun espace de station n’a encore été créé."
                        :icon="Building2"
                    />
                </CardContent>
            </Card>
        </main>

        <AlertDialog v-model:open="managerOpen">
            <AlertDialogContent v-if="managerStation">
                <Form
                    :key="managerStation.id"
                    v-bind="assignManager.form(managerStation.id)"
                    #default="{ errors, processing }"
                    class="grid gap-4"
                    :options="{ preserveScroll: true }"
                    reset-on-success
                    @success="managerOpen = false"
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            Nommer un responsable pour «
                            {{ managerStation.name }} »
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            Le compte choisi devient responsable de la station
                            (il y est ajouté s’il n’en est pas encore membre) et
                            reçoit le rôle d’équipe. Les responsables actuels
                            conservent leur accès.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <div class="grid gap-2">
                        <Label for="station-manager-user">Compte</Label>
                        <NativeSelect
                            id="station-manager-user"
                            name="user_id"
                            class="min-h-11"
                            required
                            default-value=""
                            :aria-invalid="errors.user_id ? true : undefined"
                        >
                            <option value="" disabled>Choisir un compte</option>
                            <option
                                v-for="user in managerCandidates"
                                :key="user.id"
                                :value="user.id"
                            >
                                {{ user.name }} — {{ user.email }}
                            </option>
                        </NativeSelect>
                        <p
                            v-if="!managerCandidates.length"
                            class="text-muted-foreground text-sm"
                        >
                            Aucun autre compte actif ne peut être nommé : créez
                            ou réactivez d’abord un compte.
                        </p>
                        <InputError :message="errors.user_id" />
                    </div>
                    <AlertDialogFooter>
                        <AlertDialogCancel :disabled="processing">
                            Annuler
                        </AlertDialogCancel>
                        <Button
                            type="submit"
                            :disabled="processing || !managerCandidates.length"
                        >
                            <Spinner v-if="processing" />
                            <Crown v-else class="size-4" />
                            Nommer responsable
                        </Button>
                    </AlertDialogFooter>
                </Form>
            </AlertDialogContent>
        </AlertDialog>

        <ConfirmationAction
            v-model:open="archiveOpen"
            :title="
                'Archiver la station « ' +
                (stationToArchive?.name ?? '') +
                ' » ?'
            "
            :description="archiveDescription"
            confirm-label="Archiver la station"
            pending-label="Archivage…"
            :processing="processingId !== null && archiveOpen"
            @confirm="archiveStation"
        />
    </div>
</template>

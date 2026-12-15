<script setup lang="ts">
import { Form, Link } from '@inertiajs/vue3';
import {
    Ban,
    CheckCircle2,
    ChevronDown,
    ClipboardCheck,
    MapPin,
    Play,
} from '@lucide/vue';
import InventoryAuditController from '@/actions/App/Http/Controllers/InventoryAuditController';
import { EmptyState, PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { InventoryAudit, NamedOption } from '@/types';
import type { Pagination } from '@/types/pagination';

type AuditSummary = Omit<InventoryAudit, 'items'> & {
    expected_count: number;
    scanned_count: number;
    discrepancy_count: number;
};

const props = defineProps<{
    audits: Pagination<AuditSummary>;
    timezone: string;
    locations: NamedOption[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Inventaires physiques',
                href: InventoryAuditController.index(),
            },
        ],
    },
});

const defaultName = `Inventaire du ${new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'long',
    timeZone: props.timezone,
}).format(new Date())}`;

const dateFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.timezone,
});

function pageUrl(page: number): string {
    return InventoryAuditController.index({ query: { page } }).url;
}
</script>

<template>
    <div class="admin-page flex flex-1 flex-col">
        <PageHeader
            title="Inventaires physiques"
            description="Figez la liste attendue d’un emplacement, scannez sur place, puis rapprochez seulement les écarts confirmés."
        />

        <Form
            v-bind="InventoryAuditController.store.form()"
            #default="{ errors, processing }"
            class="admin-panel bg-card grid grid-cols-1 items-start gap-4 rounded-2xl border p-5 shadow-sm md:grid-cols-[1fr_1fr_auto]"
        >
            <div class="grid gap-2">
                <Label for="audit-name">Nom du contrôle</Label>
                <Input
                    id="audit-name"
                    name="name"
                    required
                    maxlength="160"
                    :default-value="defaultName"
                />
                <InputError :message="errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="audit-location">Emplacement contrôlé</Label>
                <div class="relative">
                    <select
                        id="audit-location"
                        name="location_id"
                        required
                        class="bg-background h-10 w-full appearance-none rounded-md border py-2 pr-9 pl-3 text-sm forced-colors:appearance-auto"
                    >
                        <option value="" disabled selected>
                            Choisir un emplacement
                        </option>
                        <option
                            v-for="location in locations"
                            :key="location.id"
                            :value="location.id"
                        >
                            {{ location.name }}
                        </option>
                    </select>
                    <ChevronDown
                        aria-hidden="true"
                        class="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 forced-colors:hidden"
                    />
                </div>
                <InputError :message="errors.location_id" />
            </div>
            <Button
                type="submit"
                class="md:mt-[1.375rem]"
                :disabled="processing"
            >
                <Spinner v-if="processing" />
                <Play v-else class="size-4" />Démarrer
            </Button>
        </Form>

        <section
            v-if="audits.data.length"
            class="grid grid-cols-1 gap-4 md:grid-cols-2"
        >
            <Link
                v-for="audit in audits.data"
                :key="audit.id"
                :href="InventoryAuditController.show(audit)"
                class="group admin-panel bg-card hover:border-primary rounded-2xl border p-5 shadow-sm transition"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <ClipboardCheck
                                class="text-primary size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <h2
                                class="group-hover:text-primary truncate font-semibold"
                            >
                                {{ audit.name }}
                            </h2>
                        </div>
                        <p
                            class="text-muted-foreground mt-2 flex items-center gap-1 text-xs"
                        >
                            <MapPin class="size-3.5" aria-hidden="true" />{{
                                audit.location.name
                            }}
                            ·
                            {{
                                dateFormatter.format(new Date(audit.started_at))
                            }}
                        </p>
                    </div>
                    <StatusBadge :value="audit.status" />
                </div>
                <div class="mt-5 grid grid-cols-3 gap-2 text-center">
                    <div class="bg-muted rounded-lg p-2">
                        <strong class="block tabular-nums">{{
                            audit.expected_count
                        }}</strong>
                        <span class="text-muted-foreground text-[11px]"
                            >attendus</span
                        >
                    </div>
                    <div class="bg-muted rounded-lg p-2">
                        <strong class="block tabular-nums">{{
                            audit.scanned_count
                        }}</strong>
                        <span class="text-muted-foreground text-[11px]"
                            >scannés</span
                        >
                    </div>
                    <div class="bg-muted rounded-lg p-2">
                        <strong
                            class="text-kizai-terracotta block tabular-nums"
                            >{{ audit.discrepancy_count }}</strong
                        >
                        <span class="text-muted-foreground text-[11px]"
                            >écarts</span
                        >
                    </div>
                </div>
                <p
                    v-if="audit.status === 'completed'"
                    class="text-primary mt-4 flex items-center gap-2 text-xs"
                >
                    <CheckCircle2 class="size-4" aria-hidden="true" />
                    Rapprochement terminé
                </p>
                <p
                    v-else-if="audit.status === 'cancelled'"
                    class="text-muted-foreground mt-4 flex items-center gap-2 text-xs"
                >
                    <Ban class="size-4" aria-hidden="true" />
                    Annulé sans rapprochement
                </p>
            </Link>
        </section>
        <EmptyState
            v-else
            :icon="ClipboardCheck"
            title="Aucun inventaire n’a encore été démarré."
            class="rounded-2xl border border-dashed"
        />

        <nav
            v-if="audits.last_page > 1"
            aria-label="Pagination des inventaires"
            class="flex items-center justify-between gap-4"
        >
            <Button
                v-if="audits.current_page > 1"
                variant="outline"
                size="sm"
                as-child
            >
                <Link :href="pageUrl(audits.current_page - 1)">Précédent</Link>
            </Button>
            <span v-else />
            <span class="text-muted-foreground text-sm"
                >Page {{ audits.current_page }} sur {{ audits.last_page }}</span
            >
            <Button
                v-if="audits.current_page < audits.last_page"
                variant="outline"
                size="sm"
                as-child
            >
                <Link :href="pageUrl(audits.current_page + 1)">Suivant</Link>
            </Button>
            <span v-else />
        </nav>
    </div>
</template>

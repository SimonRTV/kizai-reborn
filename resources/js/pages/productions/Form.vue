<script setup lang="ts">
import { Form, Link, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Save, Trash2, UsersRound } from '@lucide/vue';
import { computed, ref } from 'vue';
import {
    create,
    edit,
    index,
    show,
    store,
    update,
} from '@/actions/App/Http/Controllers/ProductionController';
import { PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { ProductionStatus } from '@/types';

type CrewRow = { user_id: number; role_label: string };

const props = defineProps<{
    members: Array<{ id: number; name: string }>;
    statuses: Array<{ value: ProductionStatus; label: string }>;
    production?: {
        id: string;
        code: string | null;
        name: string;
        client: string | null;
        status: ProductionStatus;
        starts_on: string;
        ends_on: string;
        location_name: string | null;
        location_address: string | null;
        lead_user_id: number | null;
        notes: string | null;
        crew: Array<{ user_id: number; role_label: string | null }>;
    };
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Productions', href: index() },
        ...(props.production
            ? [
                  {
                      title: props.production.name,
                      href: show(props.production.id),
                  },
                  { title: 'Modifier', href: edit(props.production.id) },
              ]
            : [{ title: 'Nouvelle production', href: create() }]),
    ],
});

/** Usual crew roles offered as suggestions; any free text is accepted. */
const roleSuggestions = [
    'Réalisateur',
    'Journaliste',
    'Cadreur',
    'Ingénieur du son',
    'Éclairagiste',
    'Monteur',
    'Assistant de production',
    'Chauffeur',
];

/*
 * Selects, dates and the crew are held in state: the form slot re-renders on every submit,
 * and one-way bindings would put them back on their initial values.
 */
const status = ref<ProductionStatus>(props.production?.status ?? 'planned');
const leadUserId = ref<number | ''>(props.production?.lead_user_id ?? '');
const startsOn = ref(props.production?.starts_on ?? '');
const endsOn = ref(props.production?.ends_on ?? '');
const notes = ref(props.production?.notes ?? '');
const crew = ref<CrewRow[]>(
    (props.production?.crew ?? []).map((member) => ({
        user_id: member.user_id,
        role_label: member.role_label ?? '',
    })),
);
const memberToAdd = ref<number | ''>('');

const memberNames = computed(
    () => new Map(props.members.map((member) => [member.id, member.name])),
);
const availableMembers = computed(() =>
    props.members.filter(
        (member) => !crew.value.some((row) => row.user_id === member.id),
    ),
);

function addCrewMember(): void {
    const userId = Number(memberToAdd.value);

    if (!userId || crew.value.some((row) => row.user_id === userId)) {
        return;
    }

    crew.value.push({ user_id: userId, role_label: '' });
    memberToAdd.value = '';
}

function removeCrewMember(userId: number): void {
    crew.value = crew.value.filter((row) => row.user_id !== userId);
}

/** A production cannot end before it starts: moving the start past the end drags the end along. */
function alignEnd(): void {
    if (startsOn.value && (!endsOn.value || endsOn.value < startsOn.value)) {
        endsOn.value = startsOn.value;
    }
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                :title="
                    production
                        ? 'Modifier la production'
                        : 'Nouvelle production'
                "
                description="Un tournage ou une émission : ses dates, son lieu, son équipe. Les réservations de matériel s’y rattachent ensuite."
            >
                <template #actions>
                    <Button as-child variant="outline" class="min-h-11">
                        <Link
                            :href="production ? show(production.id) : index()"
                        >
                            <ArrowLeft data-icon="inline-start" />Retour
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <Form
                v-bind="production ? update.form(production.id) : store.form()"
                #default="{ errors, processing }"
                class="grid gap-6"
            >
                <section
                    class="admin-panel bg-card grid grid-cols-1 gap-5 rounded-xl border p-5 shadow-sm md:grid-cols-2 md:p-7"
                >
                    <h2 class="text-lg font-semibold md:col-span-2">
                        Identité
                    </h2>
                    <div class="grid gap-2 md:col-span-2">
                        <Label for="name">Nom de la production</Label>
                        <Input
                            id="name"
                            name="name"
                            required
                            maxlength="160"
                            class="min-h-11"
                            :default-value="production?.name"
                            placeholder="Match de samedi, Journal du soir…"
                            :aria-invalid="Boolean(errors.name)"
                        />
                        <InputError :message="errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="code">Code (facultatif)</Label>
                        <Input
                            id="code"
                            name="code"
                            maxlength="40"
                            class="min-h-11 font-mono"
                            :default-value="production?.code ?? ''"
                            placeholder="PROD-2026-014"
                            aria-describedby="code-help"
                            :aria-invalid="Boolean(errors.code)"
                        />
                        <p id="code-help" class="text-muted-foreground text-xs">
                            Unique dans la station.
                        </p>
                        <InputError :message="errors.code" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="client">Client / programme</Label>
                        <Input
                            id="client"
                            name="client"
                            maxlength="160"
                            class="min-h-11"
                            :default-value="production?.client ?? ''"
                            placeholder="Sport régional"
                        />
                        <InputError :message="errors.client" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="status">Statut</Label>
                        <NativeSelect
                            id="status"
                            v-model="status"
                            name="status"
                            required
                            class="min-h-11"
                        >
                            <option
                                v-for="option in statuses"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.status" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="lead_user_id">Chef de production</Label>
                        <NativeSelect
                            id="lead_user_id"
                            v-model="leadUserId"
                            name="lead_user_id"
                            class="min-h-11"
                        >
                            <option value="">Aucun pour l’instant</option>
                            <option
                                v-for="member in members"
                                :key="member.id"
                                :value="member.id"
                            >
                                {{ member.name }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.lead_user_id" />
                    </div>
                </section>

                <section
                    class="admin-panel bg-card grid grid-cols-1 gap-5 rounded-xl border p-5 shadow-sm md:grid-cols-2 md:p-7"
                >
                    <h2 class="text-lg font-semibold md:col-span-2">
                        Dates et lieu
                    </h2>
                    <div class="grid gap-2">
                        <Label for="starts_on">Premier jour</Label>
                        <Input
                            id="starts_on"
                            v-model="startsOn"
                            name="starts_on"
                            type="date"
                            required
                            class="min-h-11"
                            :aria-invalid="Boolean(errors.starts_on)"
                            @change="alignEnd"
                        />
                        <InputError :message="errors.starts_on" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="ends_on">Dernier jour</Label>
                        <Input
                            id="ends_on"
                            v-model="endsOn"
                            name="ends_on"
                            type="date"
                            required
                            class="min-h-11"
                            :min="startsOn || undefined"
                            :aria-invalid="Boolean(errors.ends_on)"
                        />
                        <InputError :message="errors.ends_on" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="location_name">Lieu</Label>
                        <Input
                            id="location_name"
                            name="location_name"
                            maxlength="160"
                            class="min-h-11"
                            :default-value="production?.location_name ?? ''"
                            placeholder="Stade de Genève, Studio 2…"
                        />
                        <InputError :message="errors.location_name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="location_address">Adresse</Label>
                        <Input
                            id="location_address"
                            name="location_address"
                            maxlength="255"
                            class="min-h-11"
                            :default-value="production?.location_address ?? ''"
                        />
                        <InputError :message="errors.location_address" />
                    </div>
                    <div class="grid gap-2 md:col-span-2">
                        <Label for="notes">Notes</Label>
                        <Textarea
                            id="notes"
                            v-model="notes"
                            name="notes"
                            rows="3"
                            maxlength="4000"
                            placeholder="Accès, contraintes techniques, contacts sur place…"
                        />
                        <InputError :message="errors.notes" />
                    </div>
                </section>

                <section
                    class="admin-panel bg-card grid gap-5 rounded-xl border p-5 shadow-sm md:p-7"
                    aria-labelledby="crew-title"
                >
                    <div class="flex items-center gap-3">
                        <UsersRound
                            class="text-primary size-5"
                            aria-hidden="true"
                        />
                        <div>
                            <h2 id="crew-title" class="text-lg font-semibold">
                                Équipe
                            </h2>
                            <p class="text-muted-foreground text-xs">
                                Les membres de l’équipe suivent la production et
                                son manifeste. Le rôle est libre : « Cadreur »,
                                « Ingénieur du son »…
                            </p>
                        </div>
                    </div>

                    <ul v-if="crew.length" class="grid gap-3">
                        <li
                            v-for="(row, position) in crew"
                            :key="row.user_id"
                            class="grid grid-cols-1 gap-3 rounded-lg border p-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-center"
                        >
                            <input
                                type="hidden"
                                :name="`crew[${position}][user_id]`"
                                :value="row.user_id"
                            />
                            <p class="min-w-0 truncate font-medium">
                                {{
                                    memberNames.get(row.user_id) ??
                                    'Membre retiré de la station'
                                }}
                            </p>
                            <div class="grid gap-1">
                                <label
                                    :for="`crew-${row.user_id}-role`"
                                    class="sr-only"
                                    >Rôle de
                                    {{ memberNames.get(row.user_id) }}</label
                                >
                                <Input
                                    :id="`crew-${row.user_id}-role`"
                                    v-model="row.role_label"
                                    :name="`crew[${position}][role_label]`"
                                    maxlength="80"
                                    list="crew-role-suggestions"
                                    class="min-h-11"
                                    placeholder="Rôle (facultatif)"
                                />
                                <InputError
                                    :message="
                                        errors[`crew.${position}.user_id`] ??
                                        errors[`crew.${position}.role_label`]
                                    "
                                />
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                class="text-kizai-terracotta min-h-11 justify-self-start sm:justify-self-end"
                                :aria-label="`Retirer ${memberNames.get(row.user_id) ?? 'ce membre'} de l’équipe`"
                                @click="removeCrewMember(row.user_id)"
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                                <span class="sm:sr-only">Retirer</span>
                            </Button>
                        </li>
                    </ul>
                    <p
                        v-else
                        class="bg-muted text-muted-foreground rounded-lg p-4 text-sm"
                    >
                        Aucun membre dans l’équipe pour l’instant.
                    </p>
                    <datalist id="crew-role-suggestions">
                        <option
                            v-for="role in roleSuggestions"
                            :key="role"
                            :value="role"
                        />
                    </datalist>

                    <div
                        v-if="availableMembers.length"
                        class="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end"
                    >
                        <div class="grid gap-2">
                            <Label for="crew-member-to-add"
                                >Ajouter un membre de la station</Label
                            >
                            <NativeSelect
                                id="crew-member-to-add"
                                v-model="memberToAdd"
                                class="min-h-11"
                            >
                                <option value="">Choisir une personne…</option>
                                <option
                                    v-for="member in availableMembers"
                                    :key="member.id"
                                    :value="member.id"
                                >
                                    {{ member.name }}
                                </option>
                            </NativeSelect>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            :disabled="memberToAdd === ''"
                            @click="addCrewMember"
                        >
                            <Plus data-icon="inline-start" />Ajouter à l’équipe
                        </Button>
                    </div>
                    <InputError :message="errors.crew" />
                </section>

                <InputError :message="errors.production" />
                <div
                    class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"
                >
                    <Button as-child variant="outline" class="min-h-11">
                        <Link :href="production ? show(production.id) : index()"
                            >Annuler</Link
                        >
                    </Button>
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        <Save v-else data-icon="inline-start" />
                        {{
                            production
                                ? 'Enregistrer les modifications'
                                : 'Créer la production'
                        }}
                    </Button>
                </div>
            </Form>
        </main>
    </div>
</template>

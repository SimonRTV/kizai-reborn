<script setup lang="ts">
import { Form, Link } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarDays,
    Check,
    ExternalLink,
    Package,
    X,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import {
    approve,
    reject,
} from '@/actions/App/Http/Controllers/ReservationApprovalController';
import { show } from '@/actions/App/Http/Controllers/ReservationController';
import InputError from '@/components/InputError.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import type { Reservation } from '@/types';

const props = defineProps<{
    reservation: Reservation | null;
    timezone: string;
}>();
const emit = defineEmits<{ decided: [] }>();
const open = defineModel<boolean>('open', { default: false });
const approveOpen = ref(false);
const rejectOpen = ref(false);

const formatDate = (value: string): string =>
    new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));

function finishDecision(): void {
    approveOpen.value = false;
    rejectOpen.value = false;
    open.value = false;
    emit('decided');
}

watch(
    () => props.reservation?.id,
    () => {
        approveOpen.value = false;
        rejectOpen.value = false;
    },
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            v-if="reservation"
            class="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
        >
            <DialogHeader>
                <div class="flex flex-wrap items-center gap-2 pr-8">
                    <DialogTitle>{{ reservation.title }}</DialogTitle>
                    <StatusBadge :value="reservation.status" />
                </div>
                <DialogDescription>
                    Décidez avec les dates, le matériel et les conflits visibles
                    dans le même écran.
                </DialogDescription>
            </DialogHeader>

            <div class="grid gap-4">
                <div
                    class="bg-muted/35 grid gap-3 rounded-lg border p-4 sm:grid-cols-2"
                >
                    <div class="flex gap-3">
                        <CalendarDays
                            class="text-primary mt-0.5 size-4 shrink-0"
                        />
                        <div class="text-sm">
                            <p class="font-medium">
                                {{ formatDate(reservation.starts_at) }}
                            </p>
                            <p class="text-muted-foreground">
                                au {{ formatDate(reservation.ends_at) }}
                            </p>
                        </div>
                    </div>
                    <div class="text-sm">
                        <p class="font-medium">
                            {{ reservation.responsible_user?.name }}
                        </p>
                        <p class="text-muted-foreground">
                            {{ reservation.destination }}
                        </p>
                    </div>
                </div>

                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Objet
                    </p>
                    <p class="mt-1 text-sm whitespace-pre-line">
                        {{ reservation.purpose }}
                    </p>
                </div>

                <div>
                    <div class="flex items-center gap-2">
                        <Package class="text-primary size-4" />
                        <p class="text-sm font-semibold">
                            {{ reservation.items.length }} élément(s)
                        </p>
                    </div>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <span
                            v-for="item in reservation.items"
                            :key="item.id"
                            class="bg-card rounded-md border px-2.5 py-1 text-xs"
                        >
                            {{ item.equipment_item.asset_tag }} ·
                            {{ item.equipment_item.name }}
                        </span>
                    </div>
                </div>

                <section
                    v-if="reservation.approval_conflicts?.length"
                    class="border-kizai-terracotta/30 bg-kizai-terracotta/5 rounded-lg border p-4"
                >
                    <div class="flex items-start gap-3">
                        <AlertTriangle
                            class="text-kizai-terracotta mt-0.5 size-5 shrink-0"
                        />
                        <div>
                            <h3 class="font-semibold">
                                {{ reservation.approval_conflicts.length }}
                                conflit(s) à examiner
                            </h3>
                            <p class="text-muted-foreground mt-1 text-xs">
                                Une justification sera exigée pour passer outre.
                            </p>
                        </div>
                    </div>
                    <div class="mt-3 grid gap-2">
                        <Link
                            v-for="conflict in reservation.approval_conflicts"
                            :key="conflict.id"
                            :href="show(conflict.id)"
                            class="bg-card hover:bg-muted/50 rounded-md border p-3 text-sm transition"
                        >
                            <span class="font-medium">{{
                                conflict.title
                            }}</span>
                            <span
                                class="text-muted-foreground mt-1 block text-xs"
                            >
                                {{ conflict.responsible_user?.name }} ·
                                {{ formatDate(conflict.starts_at) }} –
                                {{ formatDate(conflict.ends_at) }}
                            </span>
                            <span
                                class="text-kizai-terracotta mt-1 block text-xs"
                            >
                                {{
                                    conflict.equipment
                                        .map((item) => item.asset_tag)
                                        .join(', ')
                                }}
                            </span>
                        </Link>
                    </div>
                </section>
                <div
                    v-else
                    class="border-primary/20 bg-primary/5 flex items-center gap-3 rounded-lg border p-4 text-sm"
                >
                    <Check class="text-primary size-4 shrink-0" />
                    Aucun conflit de matériel détecté actuellement.
                </div>
            </div>

            <DialogFooter class="gap-2 sm:justify-between">
                <Button as-child variant="ghost">
                    <Link :href="show(reservation)">
                        <ExternalLink class="size-4" />Voir la fiche complète
                    </Link>
                </Button>
                <div class="flex flex-col-reverse gap-2 sm:flex-row">
                    <AlertDialog v-model:open="rejectOpen">
                        <AlertDialogTrigger as-child>
                            <Button type="button" variant="destructive">
                                <X class="size-4" />Refuser
                            </Button>
                        </AlertDialogTrigger>
                        <AlertDialogContent>
                            <Form
                                v-bind="reject.form(reservation)"
                                #default="{ errors, processing }"
                                class="grid gap-4"
                                @success="finishDecision"
                            >
                                <AlertDialogHeader>
                                    <AlertDialogTitle>
                                        Refuser cette réservation ?
                                    </AlertDialogTitle>
                                    <AlertDialogDescription>
                                        Le demandeur recevra le motif et la
                                        décision sera enregistrée dans le
                                        registre.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                <Textarea
                                    name="reason"
                                    required
                                    rows="4"
                                    placeholder="Expliquez clairement le motif du refus"
                                />
                                <InputError
                                    :message="
                                        errors.reason ?? errors.reservation
                                    "
                                />
                                <AlertDialogFooter>
                                    <AlertDialogCancel :disabled="processing">
                                        Annuler
                                    </AlertDialogCancel>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        :disabled="processing"
                                    >
                                        <X class="size-4" />Confirmer le refus
                                    </Button>
                                </AlertDialogFooter>
                            </Form>
                        </AlertDialogContent>
                    </AlertDialog>

                    <AlertDialog v-model:open="approveOpen">
                        <AlertDialogTrigger as-child>
                            <Button type="button">
                                <Check class="size-4" />Approuver
                            </Button>
                        </AlertDialogTrigger>
                        <AlertDialogContent>
                            <Form
                                v-bind="approve.form(reservation)"
                                #default="{ errors, processing }"
                                class="grid gap-4"
                                @success="finishDecision"
                            >
                                <AlertDialogHeader>
                                    <AlertDialogTitle>
                                        Approuver cette réservation ?
                                    </AlertDialogTitle>
                                    <AlertDialogDescription>
                                        Le matériel sera bloqué sur cette
                                        période et le demandeur sera averti.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                <div
                                    v-if="
                                        reservation.approval_conflicts?.length
                                    "
                                    class="grid gap-2"
                                >
                                    <label
                                        for="conflict-override-reason"
                                        class="text-sm font-medium"
                                    >
                                        Justification de la dérogation
                                    </label>
                                    <Textarea
                                        id="conflict-override-reason"
                                        name="conflict_override_reason"
                                        required
                                        rows="4"
                                        placeholder="Expliquez pourquoi ce conflit peut être accepté"
                                    />
                                </div>
                                <InputError
                                    :message="
                                        errors.conflict_override_reason ??
                                        errors.reservation
                                    "
                                />
                                <AlertDialogFooter>
                                    <AlertDialogCancel :disabled="processing">
                                        Annuler
                                    </AlertDialogCancel>
                                    <Button
                                        type="submit"
                                        :disabled="processing"
                                    >
                                        <Check class="size-4" />Confirmer
                                        l’approbation
                                    </Button>
                                </AlertDialogFooter>
                            </Form>
                        </AlertDialogContent>
                    </AlertDialog>
                </div>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

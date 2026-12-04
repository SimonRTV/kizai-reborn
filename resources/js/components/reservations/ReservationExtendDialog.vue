<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CalendarClock } from '@lucide/vue';
import { computed, watch } from 'vue';
import extend from '@/actions/App/Http/Controllers/ReservationExtensionController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { Reservation } from '@/types';

/**
 * « Prolonger » an approved or checked-out reservation: the new end is typed in station time. A conflict with
 * another booking of the same equipment is refused for members; a manager may override it with a reason.
 */
const props = defineProps<{
    reservation: Pick<Reservation, 'id' | 'title' | 'ends_at'>;
    timezone: string;
    /** Station managers may override a conflict with a reason. */
    canOverride: boolean;
}>();
const open = defineModel<boolean>('open', { default: false });

/** `YYYY-MM-DDTHH:mm` in the station timezone. */
function stationLocalInput(date: Date): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: props.timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(date);
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((candidate) => candidate.type === type)?.value;

    return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`;
}

/** One more day from the current end, or from now when the return is already late. */
function suggestedEnd(): string {
    const base = Math.max(
        new Date(props.reservation.ends_at).getTime(),
        Date.now(),
    );

    return stationLocalInput(new Date(base + 24 * 60 * 60 * 1000));
}

const currentEnd = computed(() =>
    new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'full',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(props.reservation.ends_at)),
);

const form = useForm({
    ends_at: suggestedEnd(),
    reason: '',
    conflict_override_reason: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

watch(open, (isOpen) => {
    if (isOpen) {
        form.clearErrors();
        form.ends_at = suggestedEnd();
    }
});

function submit(): void {
    form.submit(extend(props.reservation.id), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.reset();
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-lg">
            <form class="grid gap-4" @submit.prevent="submit">
                <DialogHeader>
                    <DialogTitle>Prolonger la réservation</DialogTitle>
                    <DialogDescription>
                        Fin prévue actuellement : {{ currentEnd }}. Seule la
                        période ajoutée est vérifiée pour le matériel encore
                        réservé ou sorti.
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="extension-ends-at">Nouvelle fin</Label>
                    <Input
                        id="extension-ends-at"
                        v-model="form.ends_at"
                        type="datetime-local"
                        name="ends_at"
                        required
                        class="min-h-11"
                    />
                    <p class="text-muted-foreground text-xs">
                        Heure locale de la station ({{ timezone }}).
                    </p>
                    <InputError :message="form.errors.ends_at" />
                </div>

                <div class="grid gap-2">
                    <Label for="extension-reason"
                        >Motif de la prolongation</Label
                    >
                    <Textarea
                        id="extension-reason"
                        v-model="form.reason"
                        name="reason"
                        required
                        maxlength="2000"
                        placeholder="Par exemple : tournage prolongé d’une journée"
                    />
                    <InputError :message="form.errors.reason" />
                </div>

                <div v-if="canOverride" class="grid gap-2">
                    <Label for="extension-override-reason">
                        Motif de dérogation (uniquement en cas de conflit)
                    </Label>
                    <Textarea
                        id="extension-override-reason"
                        v-model="form.conflict_override_reason"
                        name="conflict_override_reason"
                        maxlength="2000"
                        placeholder="Pourquoi la réservation suivante peut attendre ou être adaptée"
                    />
                    <InputError
                        :message="form.errors.conflict_override_reason"
                    />
                </div>

                <InputError :message="errors.reservation" />

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        @click="open = false"
                    >
                        Annuler
                    </Button>
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="form.processing"
                    >
                        <Spinner v-if="form.processing" />
                        <CalendarClock v-else class="size-4" />Prolonger
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

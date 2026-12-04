<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, RefreshCw } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { dashboard, home } from '@/routes';

type ErrorContent = { eyebrow: string; title: string; description: string };

const props = defineProps<{ status: number }>();

const page = usePage();

/**
 * Shared props are missing when the error happens before the web middleware ran (unknown URL).
 */
const appName = computed(() => {
    const name = (page.props as { name?: unknown }).name;

    return typeof name === 'string' && name.trim() !== '' ? name : 'Kizai';
});
const isAuthenticated = computed(() => {
    const user = (page.props as { auth?: { user?: unknown } }).auth?.user;

    return user !== null && user !== undefined;
});
const backHref = computed(() => (isAuthenticated.value ? dashboard() : home()));

const content = computed<ErrorContent>(() => {
    const messages: Record<number, ErrorContent> = {
        403: {
            eyebrow: 'Accès restreint',
            title: 'Vous n’avez pas l’autorisation d’ouvrir cette page.',
            description:
                'Passez au bon espace de station ou demandez à un propriétaire de mettre à jour votre accès.',
        },
        404: {
            eyebrow: 'Page introuvable',
            title: 'Cette page est introuvable.',
            description:
                'Le lien n’est plus disponible, ou la page appartient peut-être à un autre espace de station.',
        },
        500: {
            eyebrow: 'Problème inattendu',
            title: `${appName.value} n’a pas pu traiter cette demande.`,
            description:
                'Vos données n’ont pas été modifiées intentionnellement. Réessayez, puis contactez le support si le problème persiste.',
        },
        503: {
            eyebrow: 'Indisponibilité temporaire',
            title: `${appName.value} est momentanément indisponible.`,
            description:
                'Une maintenance ou une interruption temporaire est en cours. Réessayez dans quelques instants.',
        },
    };

    return (
        messages[props.status] ?? {
            eyebrow: 'Échec de la demande',
            title: `${appName.value} n’a pas pu ouvrir cette page.`,
            description: `Revenez à ${appName.value} et réessayez.`,
        }
    );
});
</script>

<template>
    <main
        class="bg-muted/30 flex min-h-screen items-center justify-center px-4 py-12"
    >
        <section
            class="bg-card w-full max-w-xl rounded-2xl border p-7 shadow-sm md:p-10"
        >
            <Link
                :href="backHref"
                class="text-sm font-bold tracking-[0.2em] uppercase"
            >
                {{ appName }}
            </Link>
            <p
                class="text-primary mt-10 text-xs font-semibold tracking-[0.16em] uppercase"
            >
                {{ content.eyebrow }} · {{ status }}
            </p>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">
                {{ content.title }}
            </h1>
            <p class="text-muted-foreground mt-4 leading-7">
                {{ content.description }}
            </p>
            <div class="mt-8 flex flex-wrap gap-3">
                <Button as-child>
                    <Link :href="backHref">
                        <ArrowLeft class="size-4" />Revenir à {{ appName }}
                    </Link>
                </Button>
                <Button
                    v-if="status === 500 || status === 503"
                    type="button"
                    variant="outline"
                    @click="router.reload()"
                >
                    <RefreshCw class="size-4" />Réessayer
                </Button>
            </div>
        </section>
    </main>
</template>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/**
 * Previous / next pagination shared by the material lists.
 *
 * The URLs come from a Laravel paginator built with `withQueryString()`, so the active filters are kept.
 * At the first and last page the control is a real disabled button, never a link to the unfiltered list.
 */
const props = defineProps<{
    /** Accessible name of the navigation landmark, e.g. « Pagination du matériel ». */
    label: string;
    currentPage: number;
    lastPage: number;
    prevUrl: string | null;
    nextUrl: string | null;
    /** Optional result summary shown before the controls, e.g. « 1–40 sur 120 écritures ». */
    summary?: string;
    /** Inertia partial reload: only these props are requested when paging. */
    only?: string[];
    preserveScroll?: boolean;
    preserveState?: boolean;
    /** URL fragment kept while paging, e.g. `ledger` to stay on a tab. */
    fragment?: string;
}>();

function pageUrl(url: string): string {
    return props.fragment ? `${url.split('#')[0]}#${props.fragment}` : url;
}
</script>

<template>
    <nav
        v-if="lastPage > 1"
        class="flex flex-wrap items-center justify-between gap-3 text-sm"
        :aria-label="label"
    >
        <p v-if="summary" class="text-muted-foreground">{{ summary }}</p>
        <div
            class="flex items-center gap-2"
            :class="{ 'w-full justify-between': !summary }"
        >
            <Button v-if="prevUrl" as-child size="sm" variant="outline">
                <Link
                    :href="pageUrl(prevUrl)"
                    :only="only"
                    :preserve-scroll="preserveScroll"
                    :preserve-state="preserveState"
                    rel="prev"
                >
                    <ChevronLeft class="size-4" aria-hidden="true" />Précédent
                </Link>
            </Button>
            <Button v-else type="button" size="sm" variant="outline" disabled>
                <ChevronLeft class="size-4" aria-hidden="true" />Précédent
            </Button>
            <span class="text-muted-foreground" aria-current="page">
                Page {{ currentPage }} sur {{ lastPage }}
            </span>
            <Button v-if="nextUrl" as-child size="sm" variant="outline">
                <Link
                    :href="pageUrl(nextUrl)"
                    :only="only"
                    :preserve-scroll="preserveScroll"
                    :preserve-state="preserveState"
                    rel="next"
                >
                    Suivant<ChevronRight class="size-4" aria-hidden="true" />
                </Link>
            </Button>
            <Button v-else type="button" size="sm" variant="outline" disabled>
                Suivant<ChevronRight class="size-4" aria-hidden="true" />
            </Button>
        </div>
    </nav>
</template>

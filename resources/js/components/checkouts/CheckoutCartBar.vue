<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';

/**
 * Floating shortcut to the checkout cart, shown by catalog lists while the cart holds selections.
 */
defineProps<{
    count: number;
}>();
</script>

<template>
    <div
        v-if="count > 0"
        class="bg-background/95 fixed right-4 bottom-4 z-40 flex max-w-[calc(100%-2rem)] items-center gap-3 rounded-2xl border p-2 pl-4 shadow-xl backdrop-blur sm:right-6 sm:bottom-6"
        role="status"
    >
        <div class="min-w-0">
            <p class="truncate text-sm font-semibold">
                {{ count }} sélection(s) dans le panier
            </p>
            <p class="text-muted-foreground truncate text-xs">
                Vérifiez la disponibilité avant de confirmer.
            </p>
        </div>
        <Button as-child size="lg" class="shrink-0">
            <Link :href="checkoutCreate()">
                Continuer <ArrowRight class="size-4" />
            </Link>
        </Button>
    </div>
</template>

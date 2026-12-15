<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Check, LoaderCircle, ShoppingCart } from '@lucide/vue';
import { ref } from 'vue';
import { ConfirmationAction } from '@/components/application';
import { Button } from '@/components/ui/button';
import {
    destroyEquipment as removeEquipment,
    destroyKit as removeKit,
    storeEquipment as addEquipment,
    storeKit as addKit,
} from '@/actions/App/Http/Controllers/CheckoutCartController';

/**
 * Adds or removes an equipment item or kit from the QR checkout cart while browsing the catalog.
 *
 * When the cart belongs to another station (`requiresReplacement`), adding asks for confirmation first
 * and then sends `replace_station`.
 */
const props = defineProps<{
    item: { id: string; asset_tag: string; name: string };
    kind: 'equipment' | 'kit';
    inCart: boolean;
    available: boolean;
    requiresReplacement: boolean;
    /** Opt-in smaller button for dense layouts such as the compact catalog cards. */
    size?: 'default' | 'sm';
}>();

const pending = ref(false);
const replacementDialogOpen = ref(false);

function toggle(): void {
    if (props.inCart) {
        updateCart(false);

        return;
    }

    if (props.requiresReplacement) {
        replacementDialogOpen.value = true;

        return;
    }

    updateCart(true);
}

function updateCart(add: boolean, replaceStation = false): void {
    const route =
        props.kind === 'equipment'
            ? add
                ? addEquipment(props.item.id)
                : removeEquipment(props.item.id)
            : add
              ? addKit(props.item.id)
              : removeKit(props.item.id);

    router.visit(route, {
        data: {
            continue_browsing: true,
            ...(replaceStation ? { replace_station: true } : {}),
        },
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            pending.value = true;
        },
        onSuccess: () => {
            replacementDialogOpen.value = false;
        },
        onFinish: () => {
            pending.value = false;
        },
    });
}
</script>

<template>
    <div class="contents">
        <Button
            type="button"
            class="w-full"
            :size="size ?? 'default'"
            :variant="inCart ? 'outline' : 'default'"
            :disabled="pending || (!inCart && !available)"
            :aria-pressed="inCart"
            :aria-label="
                inCart
                    ? `Retirer ${item.asset_tag} du panier`
                    : `Ajouter ${item.asset_tag} au panier`
            "
            @click="toggle"
        >
            <LoaderCircle v-if="pending" class="size-4 animate-spin" />
            <Check v-else-if="inCart" class="size-4" />
            <ShoppingCart v-else class="size-4" />
            {{
                inCart
                    ? 'Dans le panier'
                    : available
                      ? 'Ajouter au panier'
                      : 'Indisponible'
            }}
        </Button>

        <ConfirmationAction
            v-model:open="replacementDialogOpen"
            title="Remplacer le panier d’une autre station ?"
            :description="`Votre panier actuel appartient à une autre station. Il sera vidé avant d’ajouter ${item.asset_tag}.`"
            confirm-label="Remplacer et ajouter"
            pending-label="Remplacement…"
            confirm-variant="default"
            :processing="pending"
            @confirm="updateCart(true, true)"
        />
    </div>
</template>

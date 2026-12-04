<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Download, Smartphone } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';

interface BeforeInstallPromptEvent extends Event {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

withDefaults(
    defineProps<{
        /** `menu` renders a dropdown menu item (used in the user menu). */
        variant?: 'button' | 'menu';
    }>(),
    {
        variant: 'button',
    },
);

const page = usePage();
const label = computed(() => `Installer ${page.props.name}`);
const installPrompt = ref<BeforeInstallPromptEvent | null>(null);
const installed = ref(false);
const showIosHint = ref(false);

function rememberPrompt(event: Event) {
    event.preventDefault();
    installPrompt.value = event as BeforeInstallPromptEvent;
}

function markInstalled() {
    installed.value = true;
    installPrompt.value = null;
}

async function install() {
    if (installPrompt.value) {
        await installPrompt.value.prompt();
        const choice = await installPrompt.value.userChoice;

        if (choice.outcome === 'accepted') {
            markInstalled();
        }

        return;
    }

    showIosHint.value = !showIosHint.value;
}

function selectMenuItem(event: Event) {
    event.preventDefault();
    void install();
}

onMounted(() => {
    installed.value = window.matchMedia('(display-mode: standalone)').matches;
    window.addEventListener('beforeinstallprompt', rememberPrompt);
    window.addEventListener('appinstalled', markInstalled);
});
onBeforeUnmount(() => {
    window.removeEventListener('beforeinstallprompt', rememberPrompt);
    window.removeEventListener('appinstalled', markInstalled);
});
</script>

<template>
    <div v-if="!installed" class="grid gap-2">
        <DropdownMenuItem
            v-if="variant === 'menu'"
            class="cursor-pointer"
            data-test="pwa-install"
            @select="selectMenuItem"
        >
            <Download v-if="installPrompt" class="mr-2 h-4 w-4" />
            <Smartphone v-else class="mr-2 h-4 w-4" />
            {{ label }}
        </DropdownMenuItem>
        <Button
            v-else
            type="button"
            variant="outline"
            size="sm"
            data-test="pwa-install"
            @click="install"
        >
            <Download v-if="installPrompt" class="size-4" />
            <Smartphone v-else class="size-4" />{{ label }}
        </Button>
        <p
            v-if="showIosHint"
            class="text-muted-foreground max-w-xs text-xs"
            :class="{ 'px-2 pb-1': variant === 'menu' }"
        >
            Sur iPhone ou iPad, ouvrez le menu Partager puis choisissez « Sur
            l’écran d’accueil ».
        </p>
    </div>
</template>

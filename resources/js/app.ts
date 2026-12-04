import { createInertiaApp } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';
import { initializeGoogleAnalytics } from '@/lib/googleAnalytics';

void createInertiaApp({
    serverHead: true,
    layout: (name) => {
        switch (true) {
            case name === 'Welcome' || name.startsWith('content/'):
            case name === 'qr-labels/Print':
            case name === 'Error':
                return null;
            case name.startsWith('auth/') || name.startsWith('invitations/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    progress: {
        color: '#4B5563',
    },
    defaults: {
        visitOptions: () => ({ viewTransition: true }),
    },
});

// This will listen for flash toast data from the server...
initializeFlashToast();

// This will load Google Analytics on public pages once consent allows it...
initializeGoogleAnalytics();

// This will register the offline service worker in production builds...
if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        void navigator.serviceWorker.register('/sw.js');
    });
}

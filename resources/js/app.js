import { createInertiaApp } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { applyCrt } from '@/lib/crt';

applyCrt(); // CRT screen effect, before the first page draws

const appName = import.meta.env.VITE_APP_NAME || 'D100';

createInertiaApp({
    title: (title) => (title ? `${title} · ${appName}` : appName),
    // pages are found automatically in resources/js/pages by the Inertia Vite plugin
    layout: (name) => (name.startsWith('auth/') ? AuthLayout : AppLayout),
    progress: { color: '#35d47a' },
});

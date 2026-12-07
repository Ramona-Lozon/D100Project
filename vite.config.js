import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => {
    // Set VITE_LAN_HOST in .env to your computer's IP (e.g. 192.168.1.25) to use the dev server
    // (composer run dev / npm run dev) from phones and other devices on your Wi-Fi.
    // Leave it empty to keep the dev server private to this computer.
    const lanHost = loadEnv(mode, process.cwd(), '').VITE_LAN_HOST;

    return {
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.js'],
                refresh: true,
            }),
            // no server-side rendering: the app runs in the browser only (it touches document/localStorage)
            inertia({ ssr: false }),
            tailwindcss(),
            vue({
                template: {
                    transformAssetUrls: { base: null, includeAbsolute: false },
                },
            }),
        ],
        resolve: {
            alias: { '@': '/resources/js' },
        },
        server: {
            watch: { ignored: ['**/vendor/**', '**/storage/**'] },
            ...(lanHost
                ? {
                      host: '0.0.0.0', // listen on the network, not just localhost
                      port: 5173,
                      strictPort: true,
                      origin: `http://${lanHost}:5173`, // the address pages tell browsers to load scripts from
                      hmr: { host: lanHost }, // live reload over Wi-Fi
                      cors: { origin: true }, // pages are served from :8000, scripts from :5173
                  }
                : {}),
        },
    };
});

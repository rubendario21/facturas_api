import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

// Frontend web en Vue 3 + TypeScript (resources/js/app), servido en /app.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/app/main.ts', 'resources/js/portal/subscription.ts'],
            refresh: true,
        }),
        vue({
            template: { transformAssetUrls: { base: null, includeAbsolute: false } },
        }),
        tailwindcss(),
    ],
    build: {
        rollupOptions: {
            output: {
                // Nginx no reconoce .mjs y el navegador bloquea el lector de PDF del QR: sale como .js.
                assetFileNames: (asset) => (asset.names.some((n) => n.endsWith('.mjs'))
                    ? 'assets/[name]-[hash].js' : 'assets/[name]-[hash][extname]'),
            },
        },
    },
    resolve: {
        alias: { '@': '/resources/js/app' },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

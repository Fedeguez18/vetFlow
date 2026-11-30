import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/pos-offline.js'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        tailwindcss(),
    ],
    build: {
        // The ERP runs on Windows 7 (Chrome 109 / Firefox ESR 115): Tailwind 4 writes every color as oklch(),
        // which Chrome 109 ignores (borders turn black, backgrounds disappear). Targeting those browsers
        // makes Lightning CSS add a hex fallback before each modern color; newer browsers look the same.
        cssTarget: ['chrome109', 'edge109', 'firefox115', 'safari15'],
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

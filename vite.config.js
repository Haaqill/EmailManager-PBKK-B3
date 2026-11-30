import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

// Folder besar yang bukan sumber aset. Tanpa daftar ini, pemindai dependensi Vite mencari
// berkas .html di seluruh proyek (termasuk gmail-agent/.venv dan nativephp) dan permintaan
// app.js tertahan lebih dari semenit.
const notAssets = [
    '**/gmail-agent/**',
    '**/nativephp/**',
    '**/vendor/**',
    '**/storage/**',
    '**/database/**',
    '**/tests/**',
    '**/docs/**',
];

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
    optimizeDeps: {
        entries: ['resources/js/app.js'],
    },
    server: {
        watch: {
            ignored: notAssets,
        },
    },
});

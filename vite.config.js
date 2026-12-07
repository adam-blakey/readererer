import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { viteStaticCopy } from 'vite-plugin-static-copy';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/seating-plan.js',
                'resources/images/favicon.png',
                'resources/images/readererer-long-logo.png',
                'resources/images/readererer-long-logo.svg',
                'resources/images/readererer-long-logo-dark.svg',
                'resources/images/readererer-square-logo.svg',
                'resources/images/placeholders/ensembles.svg',
                'resources/images/placeholders/users.svg',
                'resources/images/tabler/icons-gray-question-mark.png',
                'resources/images/tabler/icons-gray-social-facebook-square.png',
                'resources/images/tabler/icons-gray-social-instagram.png',
                'resources/images/tabler/icons-gray-social-twitter.png',
                'resources/images/tabler/icons-gray-social-youtube.png',
                'resources/images/tabler/icons-green-check.png',
                'resources/images/tabler/icons-red-x.png'
            ],
            refresh: true,
        }),
        viteStaticCopy({
            targets: [
                {
                    src: 'node_modules/@tabler/icons/icons/outline/*',
                    dest: 'icons',
                    // v4 keeps the source directory path by default; <x-icon> reads icons/<name>.svg.
                    rename: { stripBase: true },
                },
            ],
        }),
    ],
    treeShake: false,
});

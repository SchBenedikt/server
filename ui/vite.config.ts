import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

/**
 * Builds the host mount into `public/ui/` with stable file names, so the PHP
 * template can reference `/ui/app.js` and `/ui/app.css` without a manifest.
 */
export default defineConfig({
	// Assets are served from /ui/, so chunk and preload URLs must be
	// absolute there. Without a base, Vite emits relative preload hrefs
	// that resolve against the document URL (/app) and 404.
	base: '/ui/',
	plugins: [vue()],
	build: {
		outDir: '../public/ui',
		emptyOutDir: true,
		cssCodeSplit: false,
		rollupOptions: {
			input: 'src/main.ts',
			output: {
				entryFileNames: 'app.js',
				chunkFileNames: 'app-[name].js',
				assetFileNames: 'app.[ext]',
			},
		},
	},
});

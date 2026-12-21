import { defineConfig } from 'vite-plus';

// Separate from vite.config.js, whose Laravel plugin refuses to run in CI environments
export default defineConfig({
    test: {
        include: ['tests/js/**/*.test.ts'],
    },
});

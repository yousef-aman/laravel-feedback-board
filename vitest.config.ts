import { defineConfig } from 'vitest/config'

export default defineConfig({
    test: {
        environment: 'jsdom',
        include: ['tests/ui/**/*.test.{ts,tsx}'],
        // Some tests walk through a whole screen, which takes a busy machine long.
        testTimeout: 60_000,
    },
})

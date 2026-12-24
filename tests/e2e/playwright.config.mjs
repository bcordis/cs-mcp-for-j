// Playwright set-up for the end-to-end tests. run.sh starts the site first
// and passes its address in E2E_BASE_URL.
import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
	testDir: './specs',
	// One site, shared state (clients, tokens, sessions): one worker.
	workers: 1,
	fullyParallel: false,
	// Two retries in CI only; a test that passes on retry is still shown as
	// flaky in the summary (Proclaim's set-up).
	retries: process.env.CI ? 2 : 0,
	timeout: 60_000,
	reporter: process.env.CI ? [['github'], ['html', { open: 'never' }]] : [['list']],
	use: {
		baseURL: process.env.E2E_BASE_URL || 'http://localhost:8089',
		trace: process.env.CI ? 'on-first-retry' : 'retain-on-failure',
		screenshot: 'only-on-failure',
		...devices['Desktop Chrome'],
		// Full Chromium, not the headless shell: color-contrast and target-size
		// measure what is really drawn (Proclaim's lesson).
		channel: 'chromium',
	},
});

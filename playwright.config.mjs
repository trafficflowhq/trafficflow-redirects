/**
 * Browser tests (`pnpm test:e2e`) against the wp-env site at http://localhost:8888, see tests/README.md.
 *
 * Same tools as WordPress core, WooCommerce, kingnature and Lenn & Lucy: `@playwright/test` with
 * `@wordpress/e2e-test-utils-playwright`. The specs share one site, so they run one after the other.
 */
import { defineConfig } from '@playwright/test';

process.env.WP_BASE_URL ??= 'http://localhost:8888';
process.env.STORAGE_STATE_PATH ??= 'test-results/storage-states/admin.json';

export default defineConfig( {
	testDir: 'tests/e2e/specs',
	outputDir: 'test-results/output',
	globalSetup: './tests/e2e/global-setup.mjs',
	fullyParallel: false,
	workers: 1,
	retries: process.env.CI ? 1 : 0,
	timeout: 60000,
	reporter: process.env.CI
		? [
				[ 'list' ],
				[
					'html',
					{ open: 'never', outputFolder: 'test-results/report' },
				],
			]
		: 'list',
	use: {
		baseURL: process.env.WP_BASE_URL,
		storageState: process.env.STORAGE_STATE_PATH,
		browserName: 'chromium',
		viewport: { width: 1440, height: 900 },
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
} );

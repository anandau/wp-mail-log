/**
 * Playwright configuration for the admin screen's end-to-end and
 * accessibility tests (checkpoint 1E-3). The disposable site is built by
 * tests/e2e/site/setup.sh; WML_E2E_URL is its address.
 */
import { defineConfig, devices } from '@playwright/test';

const baseURL = process.env.WML_E2E_URL;
if ( ! baseURL ) {
	throw new Error( 'Set WML_E2E_URL to the disposable test site.' );
}

export default defineConfig( {
	testDir: './specs',
	outputDir: '../../.e2e/test-results',
	// The specs share one seeded site and change it, so they run in order.
	workers: 1,
	fullyParallel: false,
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: [
		[ 'list' ],
		[ 'html', { outputFolder: '../../.e2e/report', open: 'never' } ],
	],
	use: {
		baseURL,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
} );

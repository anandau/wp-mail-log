/**
 * The D36 old-log screen in a real browser, with an axe check of each view
 * (checkpoint 1G-2). Runs after admin.spec.ts on the same seeded site, whose
 * old log holds two emails logged by v1.1.6: "Old welcome" and "Old receipt".
 *
 * The flow: the notice, the numbers, the CSV download, copying all, then
 * deleting the old log after the warning.
 */
import { readFile } from 'node:fs/promises';

import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const OLD_LOG = '/wp-admin/admin.php?page=wp-mail-log-old-log';
const LOG = '/wp-admin/admin.php?page=wp-mail-log';

test.describe.configure( { mode: 'serial' } );

async function login(
	page: Page,
	user = 'admin',
	password = 'synthetic-admin-password'
): Promise< void > {
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( user );
	await page.locator( '#user_pass' ).fill( password );
	await page.locator( '#wp-submit' ).click();
	await page.waitForURL( /\/wp-admin\// );
}

/**
 * Fails on any WCAG 2.1 A/AA violation in the plugin's own markup: the
 * notice or screen root and, when open, its dialog.
 * @param page
 * @param root
 */
async function expectAccessible( page: Page, root: string ): Promise< void > {
	let builder = new AxeBuilder( { page } )
		.include( root )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] );
	if ( ( await page.locator( '.components-modal__frame' ).count() ) > 0 ) {
		builder = builder.include( '.components-modal__frame' );
	}
	// Measure the settled screen: while a dialog fades in, its text is
	// part-transparent and its contrast reads too low.
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => animation.playState !== 'running' )
	);
	const results = await builder.analyze();
	expect(
		results.violations.map(
			( violation ) =>
				`${ violation.id }: ${ violation.nodes
					.map( ( node ) => node.target.join( ' ' ) )
					.join( ', ' ) }`
		)
	).toEqual( [] );
}

/*
 * The "Migrate old table" submenu link, visible or not.
 */
function menuLink( page: Page ) {
	return page.locator( '#adminmenu a[href$="page=wp-mail-log-old-log"]' );
}

function value( page: Page, term: string ) {
	return page
		.locator( '.wml-old-log-numbers dt', { hasText: term } )
		.locator( 'xpath=following-sibling::dd[1]' );
}

test( 'an editor cannot open the old-log screen', async ( { page } ) => {
	await login( page, 'editor', 'synthetic-editor-password' );
	await page.goto( OLD_LOG );
	await expect( page.locator( '#wml-old-log-root' ) ).toHaveCount( 0 );
	await page.goto( '/wp-admin/' );
	await expect( page.locator( '.wml-old-log-notice' ) ).toHaveCount( 0 );
} );

test( 'the notice links to the screen and can be dismissed', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( '/wp-admin/' );
	const notice = page.locator( '.wml-old-log-notice' );
	await expect( notice ).toContainText(
		'The old table from version 1.1.6 has 2 emails that are not in the new table yet.'
	);
	await expectAccessible( page, '.wml-old-log-notice' );

	await notice.getByRole( 'link', { name: 'Dismiss' } ).click();
	await page.waitForURL( /\/wp-admin\/(index\.php)?$/ );
	await expect( page.locator( '.wml-old-log-notice' ) ).toHaveCount( 0 );

	// Still reachable from the menu (a submenu link, hidden until hovered).
	await expect( menuLink( page ) ).toHaveCount( 1 );
	await page.goto( OLD_LOG );
	await expect(
		page.getByRole( 'heading', { name: 'Migrate the old table', level: 1 } )
	).toBeVisible();
} );

test( 'opens on Review with the numbers and downloads the old table as CSV', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( OLD_LOG );
	await expect(
		page.getByRole( 'heading', {
			name: 'Step 1 of 4: Review the old table',
		} )
	).toBeVisible();
	await expect( page.locator( '[aria-current=step]' ) ).toContainText(
		'Review'
	);
	await expect( value( page, 'Emails in the old table' ) ).toHaveText( '2' );
	await expect( value( page, 'Not in the new table yet' ) ).toHaveText( '2' );
	await expectAccessible( page, '#wml-old-log-root' );

	const [ download ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page
			.getByRole( 'link', { name: 'Download the old table as CSV' } )
			.click(),
	] );
	expect( download.suggestedFilename() ).toMatch( /\.csv$/ );
	const csv = await readFile( ( await download.path() ) as string, 'utf8' );
	expect( csv.startsWith( '\uFEFF' ) ).toBe( true );
	expect( csv ).toContain( 'Old welcome' );
	expect( csv ).toContain( 'Old receipt' );
} );

test( 'migrates all emails from the old table into the new table', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( OLD_LOG );
	await page
		.getByRole( 'button', { name: 'Migrate to the new table' } )
		.click();
	await expect( page.getByLabel( 'All emails (2)' ) ).toBeChecked();
	await expectAccessible( page, '#wml-old-log-root' );
	await page.getByRole( 'button', { name: 'Start migration' } ).click();

	// The wizard moves on to Clean up by itself when the migration ends.
	await expect(
		page.getByRole( 'heading', {
			name: 'Step 3 of 4: Migration finished',
		} )
	).toBeVisible( { timeout: 30_000 } );
	await expect(
		page.locator( '#wml-old-log-root .components-notice.is-success' )
	).toContainText( '2 emails migrated.' );
	await expect( page.locator( '#wml-old-log-root' ) ).not.toContainText(
		'skipped'
	);
	await expect(
		page.getByRole( 'button', { name: 'Migrate to the new table' } )
	).toHaveCount( 0 );
	await expect(
		page.getByRole( 'button', { name: 'Delete old table' } )
	).toBeVisible();

	// A reload opens on the same step: it comes from the site, not the browser.
	await page.reload();
	await expect( page.locator( '[aria-current=step]' ) ).toContainText(
		'Clean up'
	);
	// Kept as a CI artifact (e2e-screenshots) so the screen can be reviewed.
	await page.screenshot( {
		path: '.e2e/screenshots/old-log-all-copied.png',
		fullPage: true,
	} );
	await expectAccessible( page, '#wml-old-log-root' );

	// The copies are in the new log; the old rows are no longer listed twice.
	await page.goto( LOG );
	const welcome = page
		.locator( '.wml-log-table tbody tr' )
		.filter( { hasText: 'Old welcome' } );
	await expect( welcome ).toHaveCount( 1 );
	await expect( welcome.locator( '.wml-old-tag' ) ).toHaveCount( 0 );
} );

test( 'deletes the old table only after the warning is confirmed', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( OLD_LOG );
	await page
		.locator( '.wml-old-log-section' )
		.getByRole( 'button', { name: 'Delete old table' } )
		.click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Delete the old table?',
	} );
	await expect( dialog ).toContainText(
		'This permanently deletes the old table and its 2 emails from version 1.1.6. You will not be able to go back to version 1.1.6 with them. Emails already migrated stay in the new table. Take a backup first if you are unsure.'
	);
	const confirm = dialog.getByRole( 'button', { name: 'Delete old table' } );
	await expect( confirm ).toHaveAttribute( 'aria-disabled', 'true' );
	await expectAccessible( page, '#wml-old-log-root' );

	await dialog
		.getByLabel(
			'I understand that the old table will be permanently deleted.'
		)
		.check();
	await confirm.click();

	await expect(
		page.getByRole( 'heading', { name: 'Step 4 of 4: Done' } )
	).toBeVisible();
	await expect(
		// The notice text is also in the screen-reader announcement region.
		page
			.getByText(
				'The old table was deleted. Every email is logged in the new table.'
			)
			.first()
	).toBeVisible();
	await expectAccessible( page, '#wml-old-log-root' );

	// A reload opens on Done, not on "not allowed" (QA-2).
	await page.reload();
	await expect(
		page.getByRole( 'heading', { name: 'Step 4 of 4: Done' } )
	).toBeVisible();
	await expect(
		page.getByText(
			'There is no old table on this site. Every email is logged in the new table.'
		)
	).toBeVisible();

	// The copies stay; the menu entry is gone.
	await page.goto( LOG );
	await expect(
		page
			.locator( '.wml-log-table tbody tr' )
			.filter( { hasText: 'Old receipt' } )
	).toHaveCount( 1 );
	await expect( menuLink( page ) ).toHaveCount( 0 );
} );

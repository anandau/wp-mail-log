/**
 * The Settings screen (Phase 2) in a real browser, with an axe check: the
 * test email (2B, D57), automatic clean-up (2D, D52) and privacy rules
 * (2E, D53). No email leaves the site: the must-use plugin in
 * tests/e2e/site answers every wp_mail() call, and fails any whose subject
 * contains "[fail]" with "Synthetic failure".
 *
 * Runs after admin.spec.ts, whose counts assume the seeded log only.
 */
import { test, expect, type Page, type Locator } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const SETTINGS = '/wp-admin/admin.php?page=wpv-wpml-settings';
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

/*
 * A visible notice with this text (wp.a11y also copies it into a live region).
 */
function notice( page: Page, text: string ): Locator {
	return page.locator( '.components-notice' ).filter( { hasText: text } );
}

async function expectAccessible( page: Page ): Promise< void > {
	// A notice still fading in reads as low contrast: wait for it to settle.
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => animation.playState !== 'running' )
	);
	const results = await new AxeBuilder( { page } )
		.include( '#wml-settings-root' )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] )
		.analyze();
	expect(
		results.violations.map(
			( violation ) =>
				`${ violation.id }: ${ violation.nodes
					.map( ( node ) => node.target.join( ' ' ) )
					.join( ', ' ) }`
		)
	).toEqual( [] );
}

test( 'Settings is in the menu and opens with the test email', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( LOG );
	await page
		.locator( '#adminmenu a[href$="page=wpv-wpml-settings"]' )
		.click();
	await expect(
		page.getByRole( 'heading', { name: 'Settings', level: 1 } )
	).toBeVisible();
	await expect(
		page.getByRole( 'heading', { name: 'Send a test email', level: 2 } )
	).toBeVisible();
	await expect( page.getByLabel( 'Send to' ) ).toHaveValue(
		'admin@example.test'
	);
	await expect( page.locator( '.wml-topbar' ) ).toBeVisible();
	await expectAccessible( page );
} );

test( 'sends a test email and logs it marked Test', async ( { page } ) => {
	await login( page );
	await page.goto( SETTINGS );
	await page.getByLabel( 'Subject (optional)' ).fill( 'E2E test email' );
	await page.getByRole( 'button', { name: 'Send test email' } ).click();

	const success = notice(
		page,
		'WordPress handed the test email to the mail system for admin@example.test.'
	).first();
	await expect( success ).toBeVisible();
	await expectAccessible( page );

	await success
		.getByRole( 'link', { name: 'View this email in Email Logs' } )
		.click();
	// The link opens that email's details over the log.
	await expect( page.locator( '.wml-detail' ) ).toContainText(
		'E2E test email'
	);
	await page.keyboard.press( 'Escape' );
	const row = page
		.locator( '.wml-log-table tbody tr' )
		.filter( { hasText: 'E2E test email' } );
	await expect( row ).toHaveCount( 1 );
	await expect( row.locator( '.wml-test-tag' ) ).toHaveText( 'Test' );
} );

test( 'shows the error when the test email fails', async ( { page } ) => {
	await login( page );
	await page.goto( SETTINGS );
	await page.getByLabel( 'Subject (optional)' ).fill( 'Check [fail]' );
	await page.getByRole( 'button', { name: 'Send test email' } ).click();

	const failure = notice(
		page,
		'WordPress could not send the test email.'
	).first();
	await expect( failure ).toBeVisible();
	await expect( failure ).toContainText(
		'Reported error (wp_mail_failed): Synthetic failure'
	);
	await expectAccessible( page );
} );

test( 'automatic clean-up asks before turning on, and turns off', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( SETTINGS );
	const section = page.locator( '.wml-settings-section' ).filter( {
		has: page.getByRole( 'heading', { name: 'Automatic clean-up' } ),
	} );
	await expect( section ).toContainText( 'Automatic clean-up is off.' );
	const select = section.getByLabel( 'Delete emails older than' );
	await expect( select ).toHaveValue( '0' );
	await expectAccessible( page );

	await select.selectOption( '365' );
	await section.getByRole( 'button', { name: 'Save' } ).click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Delete old emails automatically?',
	} );
	await expect( dialog ).toContainText( 'older than 365 days' );
	await expect( dialog ).toContainText(
		'Deleted emails cannot be recovered.'
	);
	const results = await new AxeBuilder( { page } )
		.include( '[role="dialog"]' )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] )
		.analyze();
	expect( results.violations.map( ( violation ) => violation.id ) ).toEqual(
		[]
	);

	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	await page.reload();
	await expect(
		section.getByLabel( 'Delete emails older than' )
	).toHaveValue( '0' );

	// 365 days keeps every seeded email; the first run is an hour away.
	await section
		.getByLabel( 'Delete emails older than' )
		.selectOption( '365' );
	await section.getByRole( 'button', { name: 'Save' } ).click();
	await dialog.getByRole( 'button', { name: 'Turn on clean-up' } ).click();
	await expect( notice( page, 'Saved.' ).first() ).toBeVisible();
	await expect( section ).toContainText( 'Next clean-up:' );
	await page.reload();
	await expect(
		section.getByLabel( 'Delete emails older than' )
	).toHaveValue( '365' );
	await expectAccessible( page );

	await section.getByLabel( 'Delete emails older than' ).selectOption( '0' );
	await section.getByRole( 'button', { name: 'Save' } ).click();
	await expect( section ).toContainText( 'Automatic clean-up is off.' );
	await expect( dialog ).toHaveCount( 0 );
} );

test( 'without message content, a new email is logged without it and cannot be resent', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( SETTINGS );
	const privacy = page.locator( '.wml-privacy' );
	await expect( privacy ).toContainText( 'No rules.' );
	await privacy.getByLabel( 'Log message content' ).uncheck();
	await privacy
		.getByRole( 'button', { name: 'Save privacy settings' } )
		.click();
	await expect(
		notice(
			page,
			'Saved. The settings apply to emails sent from now on'
		).first()
	).toBeVisible();
	await expectAccessible( page );

	await page.getByLabel( 'Subject (optional)' ).fill( 'E2E private email' );
	await page.getByRole( 'button', { name: 'Send test email' } ).click();
	await notice( page, 'WordPress handed the test email' )
		.first()
		.getByRole( 'link', { name: 'View this email in Email Logs' } )
		.click();
	const detail = page.locator( '.wml-detail' );
	await expect( detail ).toContainText( 'Content not logged (privacy rule)' );
	await expect(
		detail.getByRole( 'button', { name: 'Resend' } )
	).toBeDisabled();
	await page.keyboard.press( 'Escape' );
	const row = page
		.locator( '.wml-log-table tbody tr' )
		.filter( { hasText: 'E2E private email' } );
	await expect( row ).toContainText( 'Content not logged' );

	// Back to the default, so later specs log content again.
	await page.goto( SETTINGS );
	await privacy.getByLabel( 'Log message content' ).check();
	await privacy
		.getByRole( 'button', { name: 'Save privacy settings' } )
		.click();
	await expect(
		notice(
			page,
			'Saved. The settings apply to emails sent from now on'
		).first()
	).toBeVisible();
} );

test( 'an editor cannot open Settings', async ( { page } ) => {
	await login( page, 'editor', 'synthetic-editor-password' );
	await page.goto( SETTINGS );
	await expect( page.locator( '#wml-settings-root' ) ).toHaveCount( 0 );
} );

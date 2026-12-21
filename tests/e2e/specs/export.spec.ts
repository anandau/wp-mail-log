/**
 * The CSV export of Email Logs (Phase 2, 2C) in a real browser: the dialog,
 * the download and what the file holds. PHP quotes every cell with a space,
 * so "Not tracked (old table)" appears in quotes. Runs after admin.spec.ts, which
 * resends and deletes some seeded emails, so it checks rows by subject.
 */
import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const LOG = '/wp-admin/admin.php?page=wp-mail-log';

test.describe.configure( { mode: 'serial' } );

async function login( page: Page ): Promise< void > {
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( 'admin' );
	await page.locator( '#user_pass' ).fill( 'synthetic-admin-password' );
	await page.locator( '#wp-submit' ).click();
	await page.waitForURL( /\/wp-admin\// );
}

async function download( page: Page, content: boolean ): Promise< string > {
	await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Export emails' } );
	await expect( dialog ).toBeVisible();
	if ( content ) {
		await dialog.getByLabel( 'Include message content' ).check();
	}
	const [ file ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		dialog.getByRole( 'link', { name: 'Download CSV' } ).click(),
	] );
	expect( file.suggestedFilename() ).toMatch(
		/^wp-mail-log-\d{4}-\d{2}-\d{2}\.csv$/
	);
	const path = await file.path();
	const { readFile } = await import( 'node:fs/promises' );
	return readFile( path, 'utf8' );
}

test.beforeEach( async ( { page } ) => {
	await login( page );
} );

test( 'the export dialog is accessible', async ( { page } ) => {
	await page.goto( LOG );
	await expect(
		page.locator( '.wml-log-table tbody tr' ).first()
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
	await expect(
		page.getByRole( 'dialog', { name: 'Export emails' } )
	).toBeVisible();
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => animation.playState !== 'running' )
	);
	const results = await new AxeBuilder( { page } )
		.include( '.components-modal__frame' )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] )
		.analyze();
	expect( results.violations.map( ( violation ) => violation.id ) ).toEqual(
		[]
	);
} );

test( 'downloads the log details, then with content', async ( { page } ) => {
	await page.goto( LOG );
	await expect(
		page.locator( '.wml-log-table tbody tr' ).first()
	).toBeVisible();

	const details = await download( page, false );
	expect( details.charCodeAt( 0 ) ).toBe( 0xfeff );
	const lines = details.slice( 1 ).split( '\r\n' );
	expect( lines[ 0 ] ).toBe(
		'Date,Recipients,Subject,Status,Source,Context,Failure'
	);
	const failed = lines.find( ( line ) =>
		line.includes( 'Order confirmation [fail]' )
	);
	expect( failed ).toContain( ',Failed,' );
	expect(
		lines.some( ( line ) => line.includes( ',"Not tracked (old table)",' ) )
	).toBe( true );
	expect( details ).not.toContain( 'Welcome from the old log.' );

	const full = await download( page, true );
	expect( full.slice( 1 ).split( '\r\n' )[ 0 ] ).toBe(
		'Date,Recipients,Subject,Status,Source,Context,Failure,Message,Headers'
	);
	expect( full ).toContain( 'Your order.' );
} );

test( 'exports only what the current tab shows', async ( { page } ) => {
	await page.goto( `${ LOG }&wml_status=old` );
	await expect(
		page.locator( '.wml-log-table tbody tr' ).first()
	).toBeVisible();

	const rows = ( await download( page, false ) )
		.slice( 1 )
		.split( '\r\n' )
		.slice( 1 )
		.filter( ( line ) => line !== '' );
	expect( rows.length ).toBeGreaterThan( 0 );
	for ( const row of rows ) {
		expect( row ).toContain( ',"Not tracked (old table)",' );
	}
} );

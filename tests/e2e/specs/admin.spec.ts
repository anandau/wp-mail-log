/**
 * The new admin screen in a real browser, with an axe check of each view
 * (checkpoint 1E-3). The site is seeded by tests/e2e/site/setup.sh:
 *
 * - new log: "Plain notice" (alice, bob), "HTML newsletter" (with a script
 *   and a remote image), "Monthly report" (report.pdf attached) and
 *   "Order confirmation [fail]", whose send failed in its own request;
 * - old log (read-only): "Old welcome" and "Old receipt".
 *
 * No email leaves the site: a must-use plugin answers every wp_mail() call.
 */
import { test, expect, type Page, type Locator } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const SCREEN = '/wp-admin/admin.php?page=wp-mail-log';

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

async function openScreen( page: Page ): Promise< Locator > {
	await page.goto( SCREEN );
	const rows = page.locator( '.wml-log-table tbody tr' );
	await expect( rows.first() ).toBeVisible();
	return rows;
}

/*
 * A visible notice with this text (wp.a11y also copies it into a live region).
 */
function notice( page: Page, text: string ): Locator {
	return page.locator( '.components-notice' ).filter( { hasText: text } );
}

function row( page: Page, subject: string ): Locator {
	return page.locator( '.wml-log-table tbody tr' ).filter( {
		has: page.getByRole( 'button', { name: subject, exact: true } ),
	} );
}

/**
 * Fails on any WCAG 2.1 A/AA violation inside the plugin's own markup: the
 * screen root and, when open, its dialogs (rendered outside the root).
 * @param page
 */
async function expectAccessible( page: Page ): Promise< void > {
	// A dialog still fading in reads as low contrast: wait for it to settle.
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => animation.playState !== 'running' )
	);
	let builder = new AxeBuilder( { page } )
		.include( '#wml-admin-root' )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] );
	if ( ( await page.locator( '.components-modal__frame' ).count() ) > 0 ) {
		builder = builder.include( '.components-modal__frame' );
	}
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

test.beforeEach( async ( { page } ) => {
	await login( page );
} );

test( 'lists new and old emails with their status', async ( { page } ) => {
	const rows = await openScreen( page );

	await expect( rows ).toHaveCount( 6 );
	await expect(
		row( page, 'Order confirmation [fail]' ).locator( '.wml-status' )
	).toContainText( 'Failed' );
	await expect(
		row( page, 'Plain notice' ).locator( '.wml-status' )
	).toContainText( 'Logged' );

	for ( const subject of [ 'Old welcome', 'Old receipt' ] ) {
		const old = row( page, subject );
		await expect( old.locator( '.wml-old-tag' ) ).toHaveText( 'Old table' );
		await expect( old.locator( 'input[type=checkbox]' ) ).toHaveCount( 0 );
	}
	await expectAccessible( page );

	// Old entries open read-only: no resend, forward or delete.
	await page
		.getByRole( 'button', { name: 'Old welcome', exact: true } )
		.click();
	const dialog = page.getByRole( 'dialog', { name: 'Old welcome' } );
	await expect( dialog ).toContainText( 'read-only' );
	await expect(
		page.frameLocator( 'iframe.wml-preview' ).locator( 'body' )
	).toContainText( 'Welcome from the old log.' );
	await expect( dialog.locator( '.wml-detail-actions' ) ).toHaveCount( 0 );
	await expectAccessible( page );

	// The side panel docks right and leaves the list visible (D45).
	const panel = await dialog.boundingBox();
	const viewport = page.viewportSize();
	expect( panel && viewport ).toBeTruthy();
	if ( panel && viewport ) {
		expect( Math.round( panel.x + panel.width ) ).toBe( viewport.width );
		expect( panel.width ).toBeLessThan( viewport.width );
	}
	// The dialog hides the page from role queries, so match the row by class.
	await expect(
		page.locator( '.wml-log-table tbody tr.wml-open' )
	).toContainText( 'Old welcome' );
} );

test( 'filters by subject', async ( { page } ) => {
	const rows = await openScreen( page );
	const filters = page.getByRole( 'form', { name: 'Filter emails' } );

	// The builder is folded away until asked for (D45) and starts with one condition.
	await expect( filters ).toHaveCount( 0 );
	await page.getByRole( 'button', { name: 'Filters', exact: true } ).click();
	await filters.getByLabel( 'Field' ).selectOption( 'subject' );
	await filters.getByLabel( 'Rule' ).selectOption( 'LIKE' );
	await filters.getByLabel( 'Value' ).fill( 'Monthly' );
	await filters.getByRole( 'button', { name: 'Apply filters' } ).click();

	await expect( rows ).toHaveCount( 1 );
	await expect( rows.first() ).toContainText( 'Monthly report' );
	await expect( filters ).toHaveCount( 0 );
	await expect( page.locator( '.wml-chips' ) ).toContainText(
		'Subject contains “Monthly”'
	);
	expect( page.url() ).toContain( 'wml_cond=subject' );
	await expectAccessible( page );

	await page
		.getByRole( 'button', {
			name: 'Remove filter: Subject contains “Monthly”',
		} )
		.click();
	await expect( rows ).toHaveCount( 6 );
} );

test( 'previews an HTML email without running its scripts or loading remote images', async ( {
	page,
} ) => {
	// A request the CSP blocks never reaches the network layer, so it never
	// reaches this route; anything that does is recorded and aborted.
	const reached: string[] = [];
	const blocked: string[] = [];
	await page.route( 'https://example.test/**', ( route ) => {
		reached.push( route.request().url() );
		return route.abort();
	} );
	page.on( 'requestfailed', ( request ) => {
		if ( request.url().includes( 'pixel.png' ) ) {
			blocked.push( request.failure()?.errorText ?? '' );
		}
	} );
	await openScreen( page );
	await page
		.getByRole( 'button', { name: 'HTML newsletter', exact: true } )
		.click();

	const frame = page.locator( 'iframe.wml-preview' );
	await expect( frame ).toHaveAttribute( 'sandbox', '' );
	const body = page.frameLocator( 'iframe.wml-preview' ).locator( 'body' );
	await expect( body ).toContainText( 'Newsletter body' );
	await expect( body ).not.toContainText( 'SCRIPT RAN' );
	expect( reached ).toEqual( [] );
	// The image was requested and Chromium refused it under the CSP.
	await expect.poll( () => blocked ).toEqual( [ 'csp' ] );
	await expectAccessible( page );
} );

test( 'failure panel shows the failure and its request', async ( { page } ) => {
	const rows = await openScreen( page );
	const panel = page.getByRole( 'region', { name: 'Mail problems' } );

	await expect( panel ).toContainText( '1 recent mail failure recorded.' );
	await panel.getByRole( 'button', { name: 'Show failure details' } ).click();
	await expect( panel ).toContainText( 'Critical mail library error' );
	await expect( panel ).toContainText( 'While an email was being sent' );
	await expectAccessible( page );

	await panel
		.getByRole( 'button', { name: 'Show 1 email from this request' } )
		.click();
	await expect( rows ).toHaveCount( 1 );
	await expect( rows.first() ).toContainText( 'Order confirmation [fail]' );

	await page.getByRole( 'button', { name: 'Show all emails' } ).click();
	await expect( rows ).toHaveCount( 6 );
} );

test( 'failure filter keeps only emails from requests with a failure', async ( {
	page,
} ) => {
	const rows = await openScreen( page );
	const filters = page.getByRole( 'form', { name: 'Filter emails' } );

	await page.getByRole( 'button', { name: 'Filters', exact: true } ).click();
	await filters
		.getByLabel( 'Only emails from requests with a mail failure' )
		.check();
	await filters.getByRole( 'button', { name: 'Apply filters' } ).click();
	await expect( rows ).toHaveCount( 1 );
	await expect( rows.first() ).toContainText( 'Order confirmation [fail]' );
} );

test( 'reports a resend that WordPress could not send', async ( { page } ) => {
	await openScreen( page );
	await page
		.getByRole( 'button', {
			name: 'Order confirmation [fail]',
			exact: true,
		} )
		.click();
	await page.getByRole( 'button', { name: 'Resend', exact: true } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Resend email' } );
	await dialog.getByLabel( 'customer@example.test' ).check();
	await dialog.getByRole( 'button', { name: 'Resend to 1' } ).click();
	await expect(
		notice( page, 'WordPress reported that the email could not be sent.' )
	).toBeVisible();
} );

test( 'resends only to the confirmed recipient', async ( { page } ) => {
	const rows = await openScreen( page );
	await page
		.getByRole( 'button', { name: 'Plain notice', exact: true } )
		.click();
	await page.getByRole( 'button', { name: 'Resend', exact: true } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Resend email' } );
	await expect( dialog.getByLabel( 'alice@example.test' ) ).not.toBeChecked();
	await expect( dialog.getByLabel( 'bob@example.test' ) ).not.toBeChecked();
	await expectAccessible( page );
	await dialog.getByLabel( 'alice@example.test' ).check();
	await dialog.getByRole( 'button', { name: 'Resend to 1' } ).click();
	await expect(
		notice(
			page,
			'WordPress accepted the resent email for sending. This does not confirm delivery.'
		)
	).toBeVisible();

	await page.getByRole( 'button', { name: 'Refresh' } ).click();
	const copies = rows.filter( { hasText: 'Plain notice' } );
	await expect( copies ).toHaveCount( 2 );
	await expect( copies.first().locator( '.wml-recipients' ) ).toHaveText(
		'alice@example.test'
	);

	// Resend history (Phase 2, 2F): the original lists the resend and links to the copy.
	await copies
		.last()
		.getByRole( 'button', { name: 'Plain notice', exact: true } )
		.click();
	const original = page.getByRole( 'dialog', { name: 'Plain notice' } );
	await original.getByRole( 'tab', { name: 'History (1)' } ).click();
	await expect( original ).toContainText( 'Resent by' );
	await expectAccessible( page );
	// Beta test bug 2 and D63: the action buttons sit in a fixed footer,
	// inside the panel, without scrolling.
	const actions = original.locator(
		'.wml-detail-footer .wml-detail-actions'
	);
	await expect( actions ).toBeInViewport();
	const edges = await actions.evaluate( ( element ) => {
		const panel = element.closest( '.wml-detail-panel' );
		return {
			buttons: element.getBoundingClientRect().bottom,
			panel: panel ? panel.getBoundingClientRect().bottom : 0,
		};
	} );
	expect( edges.buttons ).toBeLessThanOrEqual( edges.panel );
	await original.getByRole( 'button', { name: 'View', exact: true } ).click();
	await expect(
		page.getByRole( 'dialog', { name: 'Plain notice' } )
	).toContainText( 'from another email' );
} );

test( 'forwards with the chosen attachment', async ( { page } ) => {
	const rows = await openScreen( page );
	await page
		.getByRole( 'button', { name: 'Monthly report', exact: true } )
		.click();
	await page.getByRole( 'button', { name: 'Forward', exact: true } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Forward email' } );
	await dialog.getByLabel( 'Forward to' ).fill( 'auditor@example.test' );
	await dialog.getByLabel( /report\.pdf/ ).check();
	await expectAccessible( page );
	await dialog
		.getByRole( 'button', { name: 'Forward', exact: true } )
		.click();
	await expect(
		notice(
			page,
			'WordPress accepted the forwarded email for sending. This does not confirm delivery.'
		)
	).toBeVisible();

	await page.getByRole( 'button', { name: 'Refresh' } ).click();
	await expect(
		rows.filter( { hasText: 'auditor@example.test' } )
	).toContainText( 'Monthly report' );
} );

test( 'status tabs, quick search and row actions (D45)', async ( { page } ) => {
	const rows = await openScreen( page );

	await page.getByRole( 'button', { name: 'Failed', exact: true } ).click();
	// Earlier tests may add failed resends of the same email.
	await expect(
		rows.filter( { hasText: 'Order confirmation [fail]' } ).first()
	).toBeVisible();
	await expect( rows.filter( { hasText: 'Monthly report' } ) ).toHaveCount(
		0
	);
	await expect( rows.filter( { hasText: 'Old welcome' } ) ).toHaveCount( 0 );
	await page
		.getByRole( 'button', { name: 'Old table', exact: true } )
		.click();
	await expect( rows ).toHaveCount( 2 );
	await expect( rows.filter( { hasText: 'Old welcome' } ) ).toHaveCount( 1 );
	await expect( rows.filter( { hasText: 'Monthly report' } ) ).toHaveCount(
		0
	);
	await page.getByRole( 'button', { name: 'All', exact: true } ).click();
	await expect( rows.filter( { hasText: 'Old welcome' } ) ).toHaveCount( 1 );
	await expect(
		rows.filter( { hasText: 'Monthly report' } )
	).not.toHaveCount( 0 );

	await page.getByLabel( 'Search To or Subject' ).fill( 'newsletter' );
	await expect( rows.filter( { hasText: 'Monthly report' } ) ).toHaveCount(
		0
	);
	await expect( rows.first() ).toContainText( 'HTML newsletter' );
	expect( page.url() ).toContain( 'wml_search=newsletter' );

	// The row's own Resend opens the same confirmation dialog.
	await rows.first().hover();
	await page
		.getByRole( 'button', { name: 'Resend “HTML newsletter”' } )
		.click();
	const dialog = page.getByRole( 'dialog', { name: 'Resend email' } );
	await expect( dialog ).toBeVisible();
	await expectAccessible( page );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
} );

test( 'bulk resend starts with every recipient unticked (D45)', async ( {
	page,
} ) => {
	await openScreen( page );
	for ( const subject of [ 'Plain notice', 'HTML newsletter' ] ) {
		await row( page, subject )
			.first()
			.getByLabel( `Select “${ subject }”` )
			.check();
	}
	await page.getByLabel( 'Bulk actions' ).selectOption( 'resend' );
	await page.getByRole( 'button', { name: 'Apply', exact: true } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Resend emails' } );
	const boxes = dialog.locator( '.wml-bulk-list input[type=checkbox]' );
	await expect( boxes.first() ).toBeVisible();
	for ( const box of await boxes.all() ) {
		await expect( box ).not.toBeChecked();
	}
	await expect(
		dialog.getByRole( 'button', { name: 'Send 0 emails' } )
	).toBeDisabled();
	await dialog.getByLabel( 'Send to all original recipients' ).check();
	for ( const box of await boxes.all() ) {
		await expect( box ).toBeChecked();
	}
	await expect(
		dialog.getByRole( 'button', { name: 'Send 2 emails' } )
	).toBeEnabled();
	await expectAccessible( page );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( dialog ).toHaveCount( 0 );
} );

test( 'deletes only after confirmation', async ( { page } ) => {
	await openScreen( page );
	const target = row( page, 'HTML newsletter' );
	await target.getByLabel( 'Select “HTML newsletter”' ).check();

	await page.getByLabel( 'Bulk actions' ).selectOption( 'delete' );
	await page.getByRole( 'button', { name: 'Apply', exact: true } ).click();
	let dialog = page.getByRole( 'dialog', { name: 'Delete emails?' } );
	await expect( dialog.locator( '.wml-delete-list' ) ).toContainText(
		'HTML newsletter'
	);
	await expectAccessible( page );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	await expect( target ).toHaveCount( 1 );

	await page.getByRole( 'button', { name: 'Apply', exact: true } ).click();
	dialog = page.getByRole( 'dialog', { name: 'Delete emails?' } );
	await dialog.getByRole( 'button', { name: 'Delete', exact: true } ).click();
	await expect( notice( page, '1 email deleted.' ) ).toBeVisible();
	await expect( target ).toHaveCount( 0 );
} );

test.describe( 'without manage_options', () => {
	test( 'an editor gets neither the screen nor the API', async ( {
		page,
		context,
	} ) => {
		await context.clearCookies();
		await login( page, 'editor', 'synthetic-editor-password' );
		await page.goto( SCREEN );
		await expect( page.locator( '#wml-admin-root' ) ).toHaveCount( 0 );

		// Without a REST nonce WordPress treats cookie requests as anonymous,
		// so the editor's own nonce is needed to test the editor.
		const nonceResponse = await page.request.get(
			'/wp-admin/admin-ajax.php?action=rest-nonce'
		);
		expect( nonceResponse.status() ).toBe( 200 );
		const nonce = ( await nonceResponse.text() ).trim();
		expect( nonce ).toMatch( /^[0-9a-f]{10}$/ );
		const headers = { 'X-WP-Nonce': nonce };

		// Control: the request is authenticated as the editor.
		const me = await page.request.get(
			'/index.php?rest_route=/wp/v2/users/me&context=edit',
			{ headers }
		);
		expect( me.status() ).toBe( 200 );
		expect( ( await me.json() ).roles ).toEqual( [ 'editor' ] );

		for ( const route of [ '/wml/v2/logs', '/wml/v2/failures' ] ) {
			const response = await page.request.get(
				`/index.php?rest_route=${ route }`,
				{ headers }
			);
			expect( response.status(), route ).toBe( 403 );
			expect( ( await response.json() ).code, route ).toBe(
				'rest_forbidden'
			);
		}
	} );

	test( 'an anonymous visitor gets 401 from the API', async ( {
		page,
		context,
	} ) => {
		await context.clearCookies();
		const response = await page.request.get(
			'/index.php?rest_route=/wml/v2/logs'
		);
		expect( response.status() ).toBe( 401 );
		expect( ( await response.json() ).code ).toBe( 'rest_forbidden' );
	} );
} );

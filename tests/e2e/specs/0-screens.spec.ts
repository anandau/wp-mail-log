/**
 * A screenshot of every screen and state of the plugin, for the screen
 * report (`e2e-screenshots` CI artifact). Runs first ("0-" sorts before the
 * other specs), on the freshly seeded site, and changes nothing on it:
 * dialogs are cancelled, and every action that would change data, and every
 * state that is hard to reach on a real site (a copy in progress, errors, an
 * unfinished delete), is answered by a simulated REST response instead.
 *
 * Each file name is "<area>-<nn>-<state>.png"; the report explains when each
 * screen appears.
 */
import { test, expect, type Page, type Route } from '@playwright/test';

const LOG = '/wp-admin/admin.php?page=wp-mail-log';
const OLD_LOG = '/wp-admin/admin.php?page=wp-mail-log-old-log';
const SETTINGS = '/wp-admin/admin.php?page=wpv-wpml-settings';
const DIR = '.e2e/screenshots';

test.describe.configure( { mode: 'serial' } );
test.use( { viewport: { width: 1280, height: 900 } } );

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
 * A screenshot: the whole page, with the fixed admin bar pinned to the top
 * so it does not show in the middle; or, with a dialog open, the window.
 * @param page
 * @param name
 */
async function shot( page: Page, name: string ): Promise< void > {
	const dialog =
		( await page.locator( '.components-modal__frame' ).count() ) > 0;
	await page.addStyleTag( {
		content: '#wpadminbar{position:absolute!important;top:-32px!important}',
	} );
	await page.waitForTimeout( 250 );
	await page.screenshot( {
		path: `${ DIR }/${ name }.png`,
		fullPage: ! dialog,
	} );
}

/*
 * Answers REST requests whose route contains `route` (and, when given, has
 * this method) with `body` and `status`. Works for both REST URL forms.
 */
async function fake(
	page: Page,
	route: string,
	body: unknown,
	options: { method?: string; status?: number } = {}
): Promise< void > {
	await page.route(
		( url ) => decodeURIComponent( url.toString() ).includes( route ),
		( request: Route ) => {
			// api-fetch sends DELETE as POST with an override header.
			const method =
				request.request().headers()[ 'x-http-method-override' ] ??
				request.request().method();
			if ( options.method && method !== options.method ) {
				return request.fallback();
			}
			return request.fulfill( {
				status: options.status ?? 200,
				contentType: 'application/json',
				body: JSON.stringify( body ),
			} );
		}
	);
}

async function openLog( page: Page ): Promise< void > {
	await page.goto( LOG );
	await expect(
		page.locator( '.wml-log-table tbody tr' ).first()
	).toBeVisible();
}

async function openEmail( page: Page, subject: string ): Promise< void > {
	await page.getByRole( 'button', { name: subject, exact: true } ).click();
	await expect( page.getByRole( 'dialog', { name: subject } ) ).toBeVisible();
	await page.waitForTimeout( 500 ); // Let the preview frame paint.
}

test.beforeEach( async ( { page } ) => {
	await login( page );
} );

/* ---------------------------------------------------------------- Email log */

test( 'email log', async ( { page } ) => {
	await openLog( page );
	await shot( page, 'log-01-list' );

	const rows = page.locator( '.wml-log-table tbody tr' );
	const toggle = page.locator( '.wml-filters-toggle' );
	const filters = page.getByRole( 'form', { name: 'Filter emails' } );
	await toggle.click();
	await filters.getByLabel( 'Field' ).selectOption( 'subject' );
	await filters.getByLabel( 'Rule' ).selectOption( 'LIKE' );
	await filters.getByLabel( 'Value' ).fill( 'Monthly' );
	await shot( page, 'log-09-filters-open' );
	await filters.getByRole( 'button', { name: 'Apply filters' } ).click();
	await expect( rows ).toHaveCount( 1 );
	await expect( filters ).toHaveCount( 0 );
	await shot( page, 'log-02-filtered' );

	await toggle.click();
	await filters.getByLabel( 'Value' ).fill( 'nothing matches this' );
	await filters.getByRole( 'button', { name: 'Apply filters' } ).click();
	await expect( page.locator( '.wml-empty' ) ).toContainText(
		'No emails match these filters.'
	);
	await shot( page, 'log-03-no-matches' );
	await page.locator( '.wml-empty' ).getByRole( 'button' ).click();
	await expect( rows ).toHaveCount( 6 );

	await page.getByRole( 'button', { name: 'Failed', exact: true } ).click();
	await expect( rows ).toHaveCount( 1 );
	await shot( page, 'log-10-failed-tab' );
	await page.getByRole( 'button', { name: 'All', exact: true } ).click();
	await expect( rows ).toHaveCount( 6 );

	await page.getByLabel( 'Search To or Subject' ).fill( 'order' );
	await expect( page.locator( '.wml-chips' ) ).toContainText( 'order' );
	await shot( page, 'log-11-search' );
	await page.getByLabel( 'Search To or Subject' ).fill( '' );
	await expect( rows ).toHaveCount( 6 );

	await rows.first().hover();
	await expect( rows.first().locator( '.wml-row-actions' ) ).toBeVisible();
	await shot( page, 'log-12-row-actions' );

	const panel = page.getByRole( 'region', { name: 'Mail problems' } );
	await panel.getByRole( 'button', { name: 'Show failure details' } ).click();
	await expect( panel ).toContainText( 'Critical mail library error' );
	await shot( page, 'log-04-failures-open' );

	await panel
		.getByRole( 'button', { name: 'Show 1 email from this request' } )
		.click();
	await expect( page.locator( '.wml-log-table tbody tr' ) ).toHaveCount( 1 );
	await shot( page, 'log-05-one-request' );
} );

test( 'email details', async ( { page } ) => {
	await openLog( page );
	await openEmail( page, 'Plain notice' );
	await shot( page, 'detail-01-plain' );
	await page.keyboard.press( 'Escape' );

	await openEmail( page, 'HTML newsletter' );
	await shot( page, 'detail-02-html' );
	await page.keyboard.press( 'Escape' );

	await openEmail( page, 'Monthly report' );
	await shot( page, 'detail-03-attachment' );
	await page.keyboard.press( 'Escape' );

	await openEmail( page, 'Order confirmation [fail]' );
	await shot( page, 'detail-04-failed' );
	await page.keyboard.press( 'Escape' );

	await openEmail( page, 'Old welcome' );
	await shot( page, 'detail-05-old-read-only' );
} );

test( 'email details that cannot be resent', async ( { page } ) => {
	await openLog( page );
	// The real record, with its attachment reported missing.
	await page.route(
		( url ) =>
			/\/wml\/v2\/logs\/\d+(?:[?&]|$)/.test(
				decodeURIComponent( url.toString() )
			),
		async ( route ) => {
			const response = await route.fetch();
			const detail = await response.json();
			if ( detail.subject === 'Monthly report' ) {
				detail.attachments = detail.attachments.map(
					( attachment: Record< string, unknown > ) => ( {
						...attachment,
						exists: false,
					} )
				);
			}
			return route.fulfill( { response, json: detail } );
		}
	);
	await openLog( page );
	await openEmail( page, 'Monthly report' );
	await shot( page, 'detail-06-attachment-missing' );
} );

test( 'resend history and missing attachments (simulated)', async ( {
	page,
} ) => {
	// The real records, with history added to one and an attachment marked missing in the list.
	await page.route(
		( url ) =>
			/\/wml\/v2\/logs(?:\/\d+)?(?:[?&]|$)/.test(
				decodeURIComponent( url.toString() )
			),
		async ( route ) => {
			const response = await route.fetch();
			const body = await response.json();
			if ( Array.isArray( body.items ) ) {
				body.items = body.items.map(
					( item: Record< string, unknown > ) =>
						item.subject === 'Monthly report'
							? { ...item, attachments_unavailable: 1 }
							: item
				);
			} else if ( body.subject === 'Plain notice' ) {
				body.history = {
					origin: null,
					replays: [
						{
							kind: 'resend',
							user: 'admin',
							date: '2026-12-22 10:00:00',
							state: 'linked',
							id: body.id,
						},
						{
							kind: 'forward',
							user: 'admin',
							date: '2026-12-22 11:30:00',
							state: 'deleted',
							id: null,
						},
						{
							kind: 'resend',
							user: 'admin',
							date: '2026-12-22 12:15:00',
							state: 'not_logged',
							id: null,
						},
					],
				};
			}
			return route.fulfill( { response, json: body } );
		}
	);
	await openLog( page );
	await expect(
		page.locator( '.wml-missing-tag', { hasText: 'Attachment missing' } )
	).toHaveCount( 1 );
	await shot( page, 'log-06-attachment-missing' );
	await openEmail( page, 'Plain notice' );
	await expect( page.getByRole( 'dialog' ) ).toContainText(
		'Resend history'
	);
	await page
		.getByRole( 'dialog' )
		.getByRole( 'heading', { name: 'Resend history' } )
		.scrollIntoViewIfNeeded();
	await shot( page, 'detail-07-resend-history' );
} );

test( 'resend, forward and delete dialogs', async ( { page } ) => {
	await openLog( page );
	await openEmail( page, 'Plain notice' );
	await page.getByRole( 'button', { name: 'Resend', exact: true } ).click();
	const resend = page.getByRole( 'dialog', { name: 'Resend email' } );
	await resend.getByLabel( 'alice@example.test' ).check();
	await shot( page, 'replay-01-resend' );
	await page.keyboard.press( 'Escape' );
	await page.keyboard.press( 'Escape' );

	await openEmail( page, 'Monthly report' );
	await page.getByRole( 'button', { name: 'Forward', exact: true } ).click();
	const forward = page.getByRole( 'dialog', { name: 'Forward email' } );
	await forward.getByLabel( 'Forward to' ).fill( 'auditor@example.test' );
	await forward.getByLabel( /report\.pdf/ ).check();
	await shot( page, 'replay-02-forward' );
	await page.keyboard.press( 'Escape' );
	await page.keyboard.press( 'Escape' );

	const row = page
		.locator( '.wml-log-table tbody tr' )
		.filter( { hasText: 'HTML newsletter' } );
	await row.getByLabel( 'Select “HTML newsletter”' ).check();
	await page.getByLabel( 'Bulk actions' ).selectOption( 'delete' );
	await page.getByRole( 'button', { name: 'Apply', exact: true } ).click();
	await expect(
		page.getByRole( 'dialog', { name: 'Delete emails?' } )
	).toBeVisible();
	await shot( page, 'replay-03-delete-confirm' );
	await page.keyboard.press( 'Escape' );
} );

test( 'bulk resend (D45)', async ( { page } ) => {
	await openLog( page );
	const rows = page.locator( '.wml-log-table tbody tr' );
	for ( const subject of [ 'Plain notice', 'Monthly report' ] ) {
		await rows
			.filter( { hasText: subject } )
			.first()
			.getByLabel( `Select “${ subject }”` )
			.check();
	}
	await page.getByLabel( 'Bulk actions' ).selectOption( 'resend' );
	await page.getByRole( 'button', { name: 'Apply', exact: true } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Resend emails' } );
	await dialog.getByLabel( 'Send to all original recipients' ).check();
	await shot( page, 'replay-07-bulk-resend' );

	// Simulated: the first email is accepted, the second loses its response.
	let calls = 0;
	await page.route(
		( url ) =>
			/\/resend(?:[?&]|$)/.test( decodeURIComponent( url.toString() ) ),
		async ( route ) => {
			if ( route.request().method() !== 'POST' ) {
				return route.fallback();
			}
			calls++;
			return calls === 1
				? route.fulfill( { json: { type: 'resend', sent: true } } )
				: route.abort( 'connectionreset' );
		}
	);
	await dialog.getByRole( 'button', { name: 'Send 2 emails' } ).click();
	await expect( dialog ).toContainText( 'could not be confirmed' );
	await shot( page, 'replay-08-bulk-results' );
	await page.unrouteAll();
	// The footer Close; the header also has a Close (×) button.
	await dialog
		.getByRole( 'button', { name: 'Close', exact: true } )
		.last()
		.click();
	await expect( dialog ).toHaveCount( 0 );
} );

test( 'results of resend, forward and delete (simulated)', async ( {
	page,
} ) => {
	await fake(
		page,
		'/resend',
		{ type: 'resend', sent: true },
		{ method: 'POST' }
	);
	await openLog( page );
	await openEmail( page, 'Plain notice' );
	await page.getByRole( 'button', { name: 'Resend', exact: true } ).click();
	let dialog = page.getByRole( 'dialog', { name: 'Resend email' } );
	await dialog.getByLabel( 'alice@example.test' ).check();
	await dialog.getByRole( 'button', { name: 'Resend to 1' } ).click();
	await expect(
		page
			.locator( '.components-notice' )
			.filter( { hasText: 'accepted the resent email' } )
	).toBeVisible();
	await shot( page, 'replay-04-resend-accepted' );

	await page.unrouteAll();
	await fake(
		page,
		'/resend',
		{ type: 'resend', sent: false },
		{ method: 'POST' }
	);
	await openLog( page );
	await openEmail( page, 'Plain notice' );
	await page.getByRole( 'button', { name: 'Resend', exact: true } ).click();
	dialog = page.getByRole( 'dialog', { name: 'Resend email' } );
	await dialog.getByLabel( 'alice@example.test' ).check();
	await dialog.getByRole( 'button', { name: 'Resend to 1' } ).click();
	await expect(
		page
			.locator( '.components-notice' )
			.filter( { hasText: 'could not be sent' } )
	).toBeVisible();
	await shot( page, 'replay-05-resend-refused' );

	await page.unrouteAll();
	await fake(
		page,
		'/wml/v2/logs/',
		{ deleted: true },
		{ method: 'DELETE' }
	);
	await openLog( page );
	const row = page
		.locator( '.wml-log-table tbody tr' )
		.filter( { hasText: 'HTML newsletter' } );
	await row.getByLabel( 'Select “HTML newsletter”' ).check();
	await page.getByLabel( 'Bulk actions' ).selectOption( 'delete' );
	await page.getByRole( 'button', { name: 'Apply', exact: true } ).click();
	await page
		.getByRole( 'dialog', { name: 'Delete emails?' } )
		.getByRole( 'button', { name: 'Delete', exact: true } )
		.click();
	await expect(
		page.locator( '.components-notice' ).filter( { hasText: 'deleted' } )
	).toBeVisible();
	await shot( page, 'replay-06-deleted' );
} );

test( 'email log edge states (simulated)', async ( { page } ) => {
	const empty = {
		items: [],
		total: 0,
		total_new: 0,
		total_old: 0,
		page: 1,
		per_page: 20,
	};
	await fake( page, '/wml/v2/logs', empty );
	await fake( page, '/wml/v2/failures', { failures: [], omissions: {} } );
	await page.goto( LOG );
	await page.waitForTimeout( 1000 );
	await shot( page, 'log-06-empty' );

	await page.unrouteAll();
	await fake( page, '/wml/v2/failures', {
		failures: [],
		omissions: {
			insert_failed: { count: 3, last_date_gmt: '2026-12-20 09:14:00' },
		},
	} );
	await openLog( page );
	await shot( page, 'log-07-not-recorded' );

	await page.unrouteAll();
	await fake(
		page,
		'/wml/v2/logs',
		{ code: 'internal_error', message: 'The email log could not be read.' },
		{ status: 500 }
	);
	await page.goto( LOG );
	await page.waitForTimeout( 1000 );
	await shot( page, 'log-08-load-error' );
} );

test( 'without permission', async ( { page, context } ) => {
	await context.clearCookies();
	await login( page, 'editor', 'synthetic-editor-password' );
	await page.goto( LOG );
	await shot( page, 'access-01-editor' );
} );

test( 'unsupported PHP or WordPress version', async ( { page, context } ) => {
	const url = new URL( page.url() );
	await context.addCookies( [
		{
			name: 'wml_e2e_old_wp',
			value: '1',
			domain: url.hostname,
			path: '/',
		},
	] );
	await page.goto( '/wp-admin/plugins.php' );
	await expect(
		page.getByText( 'WP Mail Log needs PHP 8.1 or later' )
	).toBeVisible();
	await shot( page, 'notice-02-unsupported-platform' );
	await context.clearCookies( { name: 'wml_e2e_old_wp' } );
} );

/* ------------------------------------------------------------ Old email log */

function numbers( changes: Record< string, unknown > = {} ) {
	return {
		as_of_gmt: '2026-12-20 12:00:00',
		total: 2840,
		last_7: 112,
		last_30: 486,
		oldest: '2024-03-02 09:41:00',
		size_bytes: 14_680_064,
		not_copied: 2840,
		...changes,
	};
}

function migration( changes: Record< string, unknown > = {} ) {
	return {
		status: 'running',
		requested: null,
		scope: 'all',
		cutoff: null,
		copied: 1120,
		already_copied: 0,
		skipped: { copy_failed: 0, unreadable_date: 0 },
		handled: 1120,
		in_scope: null,
		complete: false,
		started_gmt: '2026-12-20 12:01:00',
		finished_gmt: null,
		...changes,
	};
}

function oldState( changes: Record< string, unknown > = {} ) {
	return {
		old_log: numbers(),
		csv_url: '/wp-admin/admin-post.php?action=wml_old_log_csv',
		migration: null,
		cleanup_pending: false,
		old_log_absent: false,
		...changes,
	};
}

async function oldLogAs(
	page: Page,
	name: string,
	state: unknown,
	step?: { status: number; body: unknown }
): Promise< void > {
	await page.unrouteAll();
	// The handler added last is tried first.
	await fake( page, '/wml/v2/migration', state );
	await fake( page, '/wml/v2/old-log', state );
	if ( step ) {
		await fake( page, '/wml/v2/migration/step', step.body, {
			status: step.status,
		} );
	}
	await page.goto( OLD_LOG );
	await expect( page.locator( '#wml-old-log-root h1' ) ).toBeVisible();
	await page.waitForTimeout( 1200 );
	await shot( page, name );
}

test( 'old table migration wizard (real)', async ( { page } ) => {
	await page.goto( '/wp-admin/index.php' );
	await expect( page.locator( '.wml-old-log-notice' ) ).toBeVisible();
	await shot( page, 'notice-01-old-log' );

	await page.goto( OLD_LOG );
	await expect( page.locator( '.wml-old-log-numbers' ) ).toBeVisible();
	await shot( page, 'old-01-start' );

	// Step 2's choices, then back; nothing is started.
	await page
		.getByRole( 'button', { name: 'Migrate to the new table' } )
		.click();
	await expect( page.getByLabel( 'All emails (2)' ) ).toBeVisible();
	await shot( page, 'old-01b-choose' );
	await page.getByRole( 'button', { name: 'Back', exact: true } ).click();

	// "I don't need them": Clean up, then the delete warning, cancelled.
	await page.getByRole( 'button', { name: "I don't need them" } ).click();
	await expect(
		page.getByRole( 'heading', { name: 'Step 3 of 4: Clean up' } )
	).toBeVisible();
	await shot( page, 'old-01c-skip-cleanup' );
	await page
		.locator( '.wml-old-log-section' )
		.getByRole( 'button', { name: 'Delete old table' } )
		.click();
	await expect(
		page.getByRole( 'dialog', { name: 'Delete the old table?' } )
	).toBeVisible();
	await shot( page, 'old-09-delete-confirm' );
	await page.keyboard.press( 'Escape' );
} );

test( 'old table migration wizard states (simulated)', async ( { page } ) => {
	await oldLogAs(
		page,
		'old-02-large',
		oldState( {
			old_log: numbers( {
				total: 48_210,
				last_30: 3_904,
				last_7: 871,
				not_copied: 48_210,
				size_bytes: 412_090_368,
			} ),
		} )
	);
	await oldLogAs(
		page,
		'old-03-copying',
		oldState( { migration: migration() } )
	);
	await oldLogAs(
		page,
		'old-04-pausing',
		oldState( { migration: migration( { requested: 'paused' } ) } )
	);
	await oldLogAs(
		page,
		'old-05-paused',
		oldState( {
			old_log: numbers( { not_copied: 1720 } ),
			migration: migration( { status: 'paused' } ),
		} )
	);
	await oldLogAs(
		page,
		'old-06-step-error',
		oldState( { migration: migration() } ),
		{
			status: 500,
			body: {
				code: 'internal_error',
				message: 'The database did not answer.',
			},
		}
	);
	await oldLogAs(
		page,
		'old-07-done-partial',
		oldState( {
			old_log: numbers( { not_copied: 2357 } ),
			migration: migration( {
				status: 'done',
				scope: '30',
				copied: 480,
				already_copied: 3,
				skipped: { copy_failed: 1, unreadable_date: 2 },
				handled: 486,
				in_scope: 486,
				complete: true,
				finished_gmt: '2026-12-20 12:03:00',
			} ),
		} )
	);
	await oldLogAs(
		page,
		'old-08-all-copied',
		oldState( {
			old_log: numbers( { not_copied: 0 } ),
			migration: migration( {
				status: 'done',
				copied: 2840,
				handled: 2840,
				in_scope: 2840,
				complete: true,
				finished_gmt: '2026-12-20 12:09:00',
			} ),
		} )
	);
	await oldLogAs(
		page,
		'old-10-cancelled',
		oldState( {
			old_log: numbers( { not_copied: 1720 } ),
			migration: migration( {
				status: 'cancelled',
				finished_gmt: '2026-12-20 12:04:00',
			} ),
		} )
	);
	await oldLogAs(
		page,
		'old-11-empty',
		oldState( {
			old_log: numbers( {
				total: 0,
				last_7: 0,
				last_30: 0,
				not_copied: 0,
				oldest: null,
				size_bytes: 16384,
			} ),
		} )
	);
	await oldLogAs(
		page,
		'old-12-deleted',
		oldState( { old_log: null, csv_url: null, old_log_absent: true } )
	);
	await oldLogAs(
		page,
		'old-13-cleanup-pending',
		oldState( { old_log: null, csv_url: null, cleanup_pending: true } )
	);
	await oldLogAs(
		page,
		'old-14-unreadable',
		oldState( { old_log: null, csv_url: null } )
	);
} );

test( 'export dialog (Phase 2, 2C)', async ( { page } ) => {
	await openLog( page );
	await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
	await expect(
		page.getByRole( 'dialog', { name: 'Export emails' } )
	).toBeVisible();
	await shot( page, 'log-export-01-dialog' );
	await page.getByLabel( 'Include message content' ).check();
	await shot( page, 'log-export-02-with-content' );
	await page.keyboard.press( 'Escape' );
} );

test( 'settings and the test email (Phase 2)', async ( { page } ) => {
	await page.goto( SETTINGS );
	await expect(
		page.getByRole( 'heading', { name: 'Send a test email' } )
	).toBeVisible();
	await shot( page, 'settings-01-test-email' );

	// Sending is simulated, so the site and its log stay unchanged.
	await fake( page, '/wml/v2/test-email', {
		sent: true,
		email_id: 9001,
		error: null,
	} );
	await page.getByRole( 'button', { name: 'Send test email' } ).click();
	await expect(
		page.locator( '.components-notice.is-success' ).first()
	).toBeVisible();
	await shot( page, 'settings-02-test-sent' );

	await page.unrouteAll();
	await fake( page, '/wml/v2/test-email', {
		sent: false,
		email_id: 9002,
		error: {
			code: 'wp_mail_failed',
			message: 'SMTP Error: Could not connect to SMTP host.',
		},
	} );
	await page.getByRole( 'button', { name: 'Send test email' } ).click();
	await expect(
		page.locator( '.components-notice.is-error' ).first()
	).toBeVisible();
	await shot( page, 'settings-03-test-failed' );

	await page.unrouteAll();
	await fake(
		page,
		'/wml/v2/test-email',
		{
			code: 'wml_test_rate_limited',
			message: 'Too many test emails. Wait a minute and try again.',
		},
		{ status: 429 }
	);
	await page.getByRole( 'button', { name: 'Send test email' } ).click();
	await expect(
		page
			.locator( '.components-notice' )
			.filter( {
				hasText: 'Too many test emails',
			} )
			.first()
	).toBeVisible();
	await shot( page, 'settings-04-rate-limited' );
	await page.unrouteAll();
} );

test( 'automatic clean-up (Phase 2, 2D)', async ( { page } ) => {
	const off = {
		retention_days: 0,
		retention_choices: [ 7, 14, 30, 60, 90, 180, 365 ],
		retention_max: 3650,
		last_run: null,
		next_run: null,
		log_content: true,
		privacy_rules: [],
		privacy_limits: { rules: 50, value: 200 },
	};
	// Every settings call is simulated, so nothing is saved or deleted.
	await fake( page, '/wml/v2/settings', off, { method: 'GET' } );
	await fake( page, '/wml/v2/settings/retention-preview', { count: 1284 } );
	await page.goto( SETTINGS );
	const section = page.locator( '.wml-settings-section' ).filter( {
		has: page.getByRole( 'heading', { name: 'Automatic clean-up' } ),
	} );
	await section.scrollIntoViewIfNeeded();
	await expect( section ).toContainText( 'Automatic clean-up is off.' );
	await shot( page, 'settings-05-cleanup-off' );

	await section.getByLabel( 'Delete emails older than' ).selectOption( '30' );
	await section.getByRole( 'button', { name: 'Save' } ).click();
	await expect(
		page.getByRole( 'dialog', { name: 'Delete old emails automatically?' } )
	).toContainText( '1,284 emails are older than 30 days' );
	await shot( page, 'settings-06-cleanup-confirm' );

	await fake(
		page,
		'/wml/v2/settings',
		{
			...off,
			retention_days: 30,
			last_run: {
				at: 'December 22, 2026 3:12 am',
				deleted: 1284,
				complete: true,
				error: false,
			},
			next_run: 'December 23, 2026 3:12 am',
		},
		{ method: 'POST' }
	);
	await page.getByRole( 'button', { name: 'Turn on clean-up' } ).click();
	await expect( section ).toContainText( 'Next clean-up:' );
	await shot( page, 'settings-07-cleanup-on' );
	await page.unrouteAll();

	// Privacy rules (2E): simulated too.
	await fake(
		page,
		'/wml/v2/settings',
		{
			...off,
			log_content: true,
			privacy_rules: [
				{
					id: 'r1',
					field: 'subject',
					value: 'password',
					action: 'skip',
					skipped: 14,
					last_skipped: '2026-12-22 09:41',
				},
				{
					id: 'r2',
					field: 'source',
					value: 'woocommerce',
					action: 'no_content',
					skipped: 0,
					last_skipped: null,
				},
			],
		},
		{ method: 'GET' }
	);
	await page.goto( SETTINGS );
	const privacy = page.locator( '.wml-privacy' );
	await privacy.scrollIntoViewIfNeeded();
	await expect( privacy ).toContainText(
		'At least 14 emails; last recorded on'
	);
	await shot( page, 'settings-08-privacy-rules' );
	await page.unrouteAll();
} );

test( 'the screenshots changed nothing on the site', async ( { page } ) => {
	await openLog( page );
	await expect( page.locator( '.wml-log-table tbody tr' ) ).toHaveCount( 6 );
} );

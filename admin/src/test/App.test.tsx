import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import type { Summary } from '../api';
import { App } from '../App';
import { detail, oldRow, summary } from '../testing/fixtures';

const mockApi = jest.fn();
const mockFailures = jest.fn();
const mockSources = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: ( options: { path: string } ) => {
		if ( options.path === '/wml/v2/failures' ) {
			return mockFailures( options );
		}
		return options.path === '/wml/v2/logs/sources'
			? mockSources( options )
			: mockApi( options );
	},
} ) );

// List, detail, delete and replay calls; the failure panel has its own mock.
const fetchMock = mockApi;

declare global {
	// eslint-disable-next-line no-var
	var IS_REACT_ACT_ENVIRONMENT: boolean | undefined;
}

let container: HTMLDivElement;
let root: Root;

function page( items = [ summary(), oldRow() ], total = items.length ) {
	return {
		items,
		total,
		total_new: items.filter( ( item ) => ! item.read_only ).length,
		total_old: items.filter( ( item ) => item.read_only ).length,
		page: 1,
		per_page: 20,
	};
}

async function render() {
	await act( async () => {
		root.render( <App /> );
	} );
}

/**
 * A pager control; `disabled` is its aria-disabled state.
 *
 * @param label    The control's accessible name, e.g. "Next page".
 * @param position Which pager: "top" or "bottom".
 */
function pagerStep(
	label: string,
	position = 'top'
): { disabled: boolean; el: HTMLButtonElement } {
	const found = container.querySelector< HTMLButtonElement >(
		`.wml-tablenav.${ position } button[aria-label="${ label }"]`
	);
	if ( ! found ) {
		throw new Error( `No pager control ${ label }` );
	}
	return {
		disabled: found.getAttribute( 'aria-disabled' ) === 'true',
		el: found,
	};
}

function button( name: string ): HTMLButtonElement {
	// An open dialog's buttons first: rows repeat names such as "Resend".
	const scope =
		document.querySelector( '.components-modal__frame' ) ?? document;
	const found = [ ...scope.querySelectorAll( 'button' ) ].find(
		( element ) => element.textContent?.trim() === name
	);
	if ( ! found ) {
		throw new Error( `No button "${ name }"` );
	}
	return found;
}

async function click( element: HTMLElement ) {
	await act( async () => {
		element.click();
	} );
}

async function chooseDelete() {
	const select = container.querySelector< HTMLSelectElement >(
		'.wml-toolbar select'
	) as HTMLSelectElement;
	await act( async () => {
		select.value = 'delete';
		select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
}

function bulkApply(): HTMLButtonElement {
	return button( 'Apply' );
}

/**
 * A tab of the email detail panel, by the start of its name.
 *
 * @param name The tab's name without its count, e.g. "Headers".
 */
function detailTab( name: string ): HTMLButtonElement {
	const found = [
		...document.querySelectorAll< HTMLButtonElement >( '[role="tab"]' ),
	].find( ( element ) => element.textContent?.startsWith( name ) );
	if ( ! found ) {
		throw new Error( `No tab "${ name }"` );
	}
	return found;
}

function labelled( name: string ): HTMLButtonElement {
	const found = [ ...document.querySelectorAll( 'button' ) ].find(
		( element ) => element.getAttribute( 'aria-label' ) === name
	);
	if ( ! found ) {
		throw new Error( `No button labelled "${ name }"` );
	}
	return found;
}

async function type( input: HTMLInputElement, text: string ) {
	await act( async () => {
		Object.getOwnPropertyDescriptor(
			HTMLInputElement.prototype,
			'value'
		)?.set?.call( input, text );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
}

function currentPage( position = 'top' ): HTMLInputElement {
	return container.querySelector(
		`#wml-current-page-${ position }`
	) as HTMLInputElement;
}

function refreshButton(): HTMLButtonElement {
	return container.querySelector(
		'button[aria-label="Refresh"]'
	) as HTMLButtonElement;
}

function lastPath(): string {
	const all = paths();
	return all[ all.length - 1 ] ?? '';
}

function paths(): string[] {
	return fetchMock.mock.calls.map( ( [ options ] ) =>
		String( options.path )
	);
}

beforeAll( () => {
	globalThis.IS_REACT_ACT_ENVIRONMENT = true;
} );

beforeEach( () => {
	fetchMock.mockReset();
	mockFailures.mockReset();
	mockFailures.mockResolvedValue( { failures: [], omissions: {} } );
	window.wmlAdmin = {
		restRoot: 'https://site.example.test/wp-json/wml/v2/',
		nonce: 'n1',
	};
	// Filters live in the page address (D45): start every test without any.
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wp-mail-log'
	);
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
	delete window.wmlAdmin;
} );

describe( 'App', () => {
	it( 'lists new and old emails with their status', async () => {
		fetchMock.mockResolvedValueOnce( page() );
		await render();

		expect( paths() ).toEqual( [ '/wml/v2/logs?page=1&per_page=20' ] );
		expect( container.textContent ).not.toContain(
			'does not confirm the email reached the inbox'
		);
		const rows = container.querySelectorAll( 'tbody tr' );
		expect( rows ).toHaveLength( 2 );
		expect( rows[ 0 ]?.textContent ).toContain( 'Welcome' );
		expect( rows[ 0 ]?.textContent ).toContain( 'Logged' );
		expect(
			rows[ 0 ]?.querySelector( 'input[type=checkbox]' )
		).not.toBeNull();
		expect( rows[ 1 ]?.textContent ).toContain( 'Not tracked' );
		expect( rows[ 1 ]?.textContent ).toContain( 'Old table' );
		expect( rows[ 1 ]?.querySelector( 'input[type=checkbox]' ) ).toBeNull();
		expect( container.textContent ).toContain( '2 emails' );
	} );

	it( 'marks emails whose attachments can no longer be sent (Phase 2, 2G)', async () => {
		fetchMock.mockResolvedValueOnce(
			page( [
				summary( { attachment_count: 2, attachments_unavailable: 1 } ),
				summary( { id: 2, subject: 'Fine', attachment_count: 1 } ),
			] )
		);
		await render();

		const rows = container.querySelectorAll( 'tbody tr' );
		const tag = rows[ 0 ]?.querySelector( '.wml-missing-tag' );
		expect( tag?.textContent ).toBe( 'Attachment missing' );
		expect( tag?.getAttribute( 'title' ) ).toContain(
			'cannot be resent or forwarded'
		);
		expect( rows[ 1 ]?.querySelector( '.wml-missing-tag' ) ).toBeNull();
	} );

	it( 'steps to the next and previous pages', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValue( page( many, 45 ) );
		await render();
		expect( pagerStep( 'Previous page' ).disabled ).toBe( true );

		await click( pagerStep( 'Next page' ).el );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=2&per_page=20' );
		expect( container.textContent ).toContain( '45 emails' );
		expect( currentPage().value ).toBe( '2' );
		expect( container.textContent ).toContain( 'of 3' );

		await click( pagerStep( 'Previous page' ).el );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=1&per_page=20' );
	} );

	it( 'shows WordPress pagination above and below the list (D62)', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValue( page( many, 75 ) );
		await render();

		expect( container.querySelectorAll( '.tablenav-pages' ) ).toHaveLength(
			2
		);
		expect( currentPage( 'top' ).value ).toBe( '1' );
		expect( currentPage( 'bottom' ).value ).toBe( '1' );
		expect( container.textContent ).toContain( '75 emails' );
		expect( container.textContent ).toContain( 'of 4' );
		expect( pagerStep( 'First page' ).disabled ).toBe( true );

		await click( pagerStep( 'Last page' ).el );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=4&per_page=20' );
		expect( currentPage( 'bottom' ).value ).toBe( '4' );

		await click( pagerStep( 'First page' ).el );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=1&per_page=20' );
	} );

	it( 'keeps keyboard focus on the pager while pages load (PR #63 F1)', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( many, 75 ) );
		await render();

		for ( const position of [ 'top', 'bottom' ] ) {
			// An interior page: the request is held open, then answered.
			let resolve: ( value: unknown ) => void = () => undefined;
			fetchMock.mockReturnValueOnce(
				new Promise( ( done ) => {
					resolve = done;
				} )
			);
			const next = pagerStep( 'Next page', position ).el;
			next.focus();
			await click( next );
			expect( container.ownerDocument.activeElement ).toBe( next );
			expect( pagerStep( 'Next page', position ).disabled ).toBe( true );
			expect( next.isConnected ).toBe( true );
			await act( async () => {
				resolve( { ...page( many, 75 ), page: 2 } );
			} );
			expect( container.ownerDocument.activeElement ).toBe( next );
			expect( pagerStep( 'Next page', position ).disabled ).toBe( false );

			// Keyboard use goes on: the same button steps again.
			fetchMock.mockResolvedValueOnce( { ...page( many, 75 ), page: 3 } );
			await click( next );
			expect( lastPath() ).toBe( '/wml/v2/logs?page=3&per_page=20' );
			expect( container.ownerDocument.activeElement ).toBe( next );

			fetchMock.mockResolvedValueOnce( page( many, 75 ) );
			await click( pagerStep( 'First page', position ).el );
		}
	} );

	it( 'keeps focus on a control that reaches the last page (PR #63 F1)', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( many, 75 ) );
		await render();

		const last = pagerStep( 'Last page' ).el;
		last.focus();
		fetchMock.mockResolvedValueOnce( {
			...page( many.slice( 0, 15 ), 75 ),
			page: 4,
		} );
		await click( last );
		expect( currentPage().value ).toBe( '4' );
		expect( container.ownerDocument.activeElement ).toBe( last );
		expect( pagerStep( 'Last page' ).disabled ).toBe( true );

		// An unavailable control ignores activation.
		const calls = fetchMock.mock.calls.length;
		await click( last );
		expect( fetchMock.mock.calls.length ).toBe( calls );
	} );

	it( 'keeps the bottom pager and its focus on an empty later page (PR #63 F1)', async () => {
		const full = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( full, 20 ) );
		await render();

		const next = pagerStep( 'Next page', 'bottom' ).el;
		next.focus();
		fetchMock.mockResolvedValueOnce( { ...page( [], 20 ), page: 2 } );
		await click( next );
		expect( container.textContent ).toContain(
			'There are no emails on this page.'
		);
		expect( next.isConnected ).toBe( true );
		expect( container.ownerDocument.activeElement ).toBe( next );
		expect( pagerStep( 'Next page', 'bottom' ).disabled ).toBe( true );

		const previous = pagerStep( 'Previous page', 'bottom' ).el;
		previous.focus();
		fetchMock.mockResolvedValueOnce( page( full, 20 ) );
		await click( previous );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=1&per_page=20' );
		expect( container.ownerDocument.activeElement ).toBe( previous );
		expect( currentPage( 'bottom' ).value ).toBe( '1' );
	} );

	it( 'keeps focus on the pager when a page fails to load (PR #63 F1)', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( many, 75 ) );
		await render();

		const next = pagerStep( 'Next page', 'bottom' ).el;
		next.focus();
		fetchMock.mockRejectedValueOnce( {
			code: 'server_error',
			message: 'Server error',
		} );
		await click( next );
		expect( container.ownerDocument.activeElement ).toBe( next );
	} );

	it( 'goes to a typed page number, kept within the pages (D62)', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValue( page( many, 75 ) );
		await render();

		const enter = async ( input: HTMLInputElement, text: string ) => {
			await type( input, text );
			await act( async () => {
				input.dispatchEvent(
					new KeyboardEvent( 'keydown', {
						key: 'Enter',
						bubbles: true,
					} )
				);
			} );
		};

		await enter( currentPage( 'bottom' ), '3' );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=3&per_page=20' );
		expect( currentPage( 'top' ).value ).toBe( '3' );

		await enter( currentPage(), '99' );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=4&per_page=20' );

		const calls = fetchMock.mock.calls.length;
		await enter( currentPage(), 'abc' );
		expect( fetchMock.mock.calls.length ).toBe( calls );
		expect( currentPage().value ).toBe( '4' );
	} );

	it( 'disables Next page on the last page', async () => {
		fetchMock.mockResolvedValueOnce( page() );
		await render();
		expect( pagerStep( 'Next page' ).disabled ).toBe( true );
	} );

	it( 'opens an email with its body in a sandboxed preview frame, never inline', async () => {
		const item = summary();
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, {
				message: '<script>window.bad=1</script><p>Body</p>',
			} )
		);
		await click( button( 'Welcome' ) );

		expect( lastPath() ).toBe( '/wml/v2/logs/1' );
		const frame = document.querySelector( 'iframe.wml-preview' );
		expect( frame?.getAttribute( 'sandbox' ) ).toBe( '' );
		expect( frame?.getAttribute( 'src' ) ).toBe(
			'https://site.example.test/wp-json/wml/v2/logs/1/preview?_wpnonce=n1'
		);
		expect( document.body.innerHTML ).not.toContain( 'window.bad' );
		await click( detailTab( 'Headers' ) );
		expect( document.body.textContent ).toContain(
			'Content-Type: text/html'
		);
	} );

	it( 'opens the email a link names, such as the test email’s (Phase 2)', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=wp-mail-log&wml_email=7'
		);
		const item = summary( { id: 7, subject: 'Test email' } );
		fetchMock.mockImplementation( ( options: { path: string } ) =>
			Promise.resolve(
				options.path === '/wml/v2/logs/7'
					? detail( item )
					: page( [ summary() ] )
			)
		);
		await render();

		expect( paths() ).toContain( '/wml/v2/logs/7' );
		expect( document.querySelector( '.wml-detail' ) ).not.toBeNull();
		expect( document.body.textContent ).toContain( 'Test email' );
		expect( window.location.search ).toBe( '?page=wp-mail-log' );
	} );

	it( 'reports a linked email that cannot be loaded', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=wp-mail-log&wml_email=8'
		);
		fetchMock.mockImplementation( ( options: { path: string } ) =>
			options.path === '/wml/v2/logs/8'
				? Promise.reject( {
						code: 'wml_not_found',
						message: 'Email not found.',
				  } )
				: Promise.resolve( page( [ summary() ] ) )
		);
		await render();

		expect( document.body.textContent ).toContain( 'Email not found.' );
		expect( document.querySelector( '.wml-detail' ) ).toBeNull();
	} );

	it( 'exports what the list shows (Phase 2, 2C)', async () => {
		window.wmlAdmin = {
			restRoot: 'https://site.example.test/wp-json/wml/v2/',
			nonce: 'n1',
			exportUrl:
				'https://site.example.test/wp-admin/admin-post.php?action=wml_log_csv&_wpnonce=e1',
		};
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=wp-mail-log&wml_status=failed'
		);
		fetchMock.mockResolvedValue( page( [ summary() ] ) );
		await render();

		await click( button( 'Export' ) );

		const link = [ ...document.querySelectorAll( 'a' ) ].find(
			( element ) => element.textContent === 'Download CSV'
		);
		const args = new URL( link?.href ?? 'https://x.test' ).searchParams;
		expect( args.get( 'action' ) ).toBe( 'wml_log_csv' );
		expect( args.get( 'status' ) ).toBe( 'failed' );
	} );

	it( 'has no Export button without an export address', async () => {
		fetchMock.mockResolvedValue( page( [ summary() ] ) );
		await render();
		expect(
			[ ...document.querySelectorAll( 'button' ) ].some(
				( element ) => element.textContent === 'Export'
			)
		).toBe( false );
	} );

	it( 'shows "No emails found." in the table when filters match nothing', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=wp-mail-log&wml_cond=subject%7CLIKE%7Cnothing'
		);
		fetchMock.mockResolvedValueOnce( page( [], 0 ) );
		await render();

		const row = container.querySelector(
			'.wml-log-table tbody tr.no-items'
		);
		expect( row?.textContent ).toContain( 'No emails found.' );
		expect( row?.textContent ).toContain( 'Show all emails' );
		expect(
			container.querySelectorAll( '.wml-log-table thead th' ).length
		).toBe( 5 );
	} );

	it( 'keeps the actions, Previous, Next and the position in a footer (D63)', async () => {
		const first = summary( { id: 1, subject: 'First' } );
		const failed = summary( {
			id: 2,
			subject: 'Second',
			failed: { code: 'phpmailer_0', date_gmt: '2026-12-22 10:00:00' },
		} );
		fetchMock.mockResolvedValueOnce( page( [ first, failed ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( failed ) );
		await click( button( 'Second' ) );

		const footer = document.querySelector(
			'.wml-detail-footer'
		) as HTMLElement;
		expect( footer.textContent ).toContain( '2 of 2' );
		for ( const name of [
			'‹ Previous',
			'Next ›',
			'Delete',
			'Forward',
			'Resend',
		] ) {
			expect(
				[ ...footer.querySelectorAll( 'button' ) ].some(
					( element ) => element.textContent === name
				)
			).toBe( true );
		}
		// The failure is shown above the tabs, not on a tab.
		const notice = document.querySelector(
			'.wml-detail-body > .components-notice.is-error'
		);
		expect( notice?.textContent ).toContain( 'phpmailer_0' );
		expect( detailTab( 'Message' ).getAttribute( 'aria-selected' ) ).toBe(
			'true'
		);
	} );

	it( 'moves through the list in the side panel (D45)', async () => {
		const first = summary( { id: 1, subject: 'First' } );
		const second = summary( { id: 2, subject: 'Second' } );
		fetchMock.mockResolvedValueOnce( page( [ first, second ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( first ) );
		await click( button( 'First' ) );

		const frame = () =>
			document.querySelector( '.wml-detail-panel' ) as HTMLElement;
		expect( frame() ).not.toBeNull();
		expect(
			document.querySelector( '.wml-detail-overlay' )
		).not.toBeNull();
		expect( button( '‹ Previous' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
		const rows = () => [
			...container.querySelectorAll< HTMLTableRowElement >( 'tbody tr' ),
		];
		expect( rows()[ 0 ]?.className ).toContain( 'wml-open' );
		expect( rows()[ 0 ]?.getAttribute( 'aria-current' ) ).toBe( 'true' );

		fetchMock.mockResolvedValueOnce( detail( second ) );
		await click( button( 'Next ›' ) );
		expect( lastPath() ).toBe( '/wml/v2/logs/2' );
		expect( frame().textContent ).toContain( 'Second' );
		expect( rows()[ 1 ]?.className ).toContain( 'wml-open' );
		expect( rows()[ 0 ]?.className ?? '' ).not.toContain( 'wml-open' );
		expect( button( 'Next ›' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);

		fetchMock.mockResolvedValueOnce( detail( first ) );
		await click( button( '‹ Previous' ) );
		expect( lastPath() ).toBe( '/wml/v2/logs/1' );
		expect( frame().textContent ).toContain( 'First' );
	} );

	it( 'shows resend history and opens a linked email (Phase 2, 2F)', async () => {
		const item = summary();
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, {
				history: {
					origin: null,
					replays: [
						{
							kind: 'resend',
							user: 'Admin',
							date: '2026-12-22 10:00:00',
							state: 'linked',
							id: 7,
						},
						{
							kind: 'forward',
							user: 'Admin',
							date: '2026-12-22 11:00:00',
							state: 'deleted',
							id: null,
						},
						{
							kind: 'resend',
							user: 'Editor',
							date: '2026-12-22 12:00:00',
							state: 'not_logged',
							id: null,
						},
					],
				},
			} )
		);
		await click( button( 'Welcome' ) );
		expect( detailTab( 'History' ).textContent ).toBe( 'History (3)' );
		await click( detailTab( 'History' ) );

		const text = document.body.textContent ?? '';
		expect( text ).toContain( 'Resent by Admin on 2026-12-22 10:00:00.' );
		expect( text ).toContain(
			'Forwarded by Admin on 2026-12-22 11:00:00. The new email was deleted.'
		);
		expect( text ).toContain( 'The new email was not logged.' );

		const copy = summary( { id: 7, subject: 'The copy' } );
		// The app loads the email, then the panel loads it again.
		fetchMock.mockResolvedValue(
			detail( copy, {
				history: {
					replays: [],
					origin: {
						kind: 'resend',
						user: 'Admin',
						date: '2026-12-22 10:00:00',
						state: 'deleted',
						id: null,
					},
				},
			} )
		);
		await click( button( 'View' ) );

		expect( lastPath() ).toBe( '/wml/v2/logs/7' );
		await act( async () => {} );
		// The History tab stays chosen for the newly opened email.
		expect( detailTab( 'History' ).getAttribute( 'aria-selected' ) ).toBe(
			'true'
		);
		expect( document.body.textContent ).toContain(
			'Resent by Admin on 2026-12-22 10:00:00 from another email. The original email was deleted.'
		);
	} );

	it( 'opens an old entry read-only, with no delete action', async () => {
		const item = oldRow();
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( item ) );
		await click( button( 'Old notice' ) );

		expect( lastPath() ).toBe( '/wml/v2/old-log/5' );
		expect( document.body.textContent ).toContain(
			'the old table, which is read-only'
		);
		expect( document.querySelector( '.wml-detail-actions' ) ).toBeNull();
	} );

	it( 'deletes selected emails after confirmation and reloads', async () => {
		const items = [
			summary( { id: 1 } ),
			summary( { id: 2, subject: 'Second' } ),
			oldRow(),
		];
		fetchMock.mockResolvedValueOnce( page( items ) );
		await render();
		await chooseDelete();

		const boxes = container.querySelectorAll< HTMLInputElement >(
			'tbody input[type=checkbox]'
		);
		expect( boxes ).toHaveLength( 2 );
		await click( boxes[ 0 ] as HTMLInputElement );
		await click( boxes[ 1 ] as HTMLInputElement );
		await click( bulkApply() );
		expect( document.body.textContent ).toContain(
			'These 2 emails will be permanently deleted'
		);

		fetchMock.mockResolvedValueOnce( { deleted: true, id: 1 } );
		fetchMock.mockResolvedValueOnce( { deleted: true, id: 2 } );
		fetchMock.mockResolvedValueOnce( page( [ oldRow() ] ) );
		await click( button( 'Delete' ) );

		const calls = fetchMock.mock.calls.map( ( [ options ] ) => [
			options.method ?? 'GET',
			options.path,
		] );
		expect( calls.slice( 1 ) ).toEqual( [
			[ 'DELETE', '/wml/v2/logs/1' ],
			[ 'DELETE', '/wml/v2/logs/2' ],
			[ 'GET', '/wml/v2/logs?page=1&per_page=20' ],
		] );
		expect( container.textContent ).toContain( '2 emails deleted.' );
	} );

	it( 'names every email in the delete confirmation', async () => {
		const items = [
			summary( { id: 1, subject: 'First' } ),
			summary( { id: 2, subject: 'Second' } ),
		];
		fetchMock.mockResolvedValueOnce( page( items ) );
		await render();
		await chooseDelete();
		const boxes = container.querySelectorAll< HTMLInputElement >(
			'tbody input[type=checkbox]'
		);
		await click( boxes[ 1 ] as HTMLInputElement );
		await click( bulkApply() );

		const listed = [
			...document.querySelectorAll( '.wml-delete-list li' ),
		].map( ( element ) => element.textContent );
		expect( listed ).toEqual( [
			'2026-12-19 10:00:00 · Second · to one@example.test',
		] );
	} );

	it( 'offers Next page after a full page even when the cached total says it is the last (F1)', async () => {
		const full = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( full, 20 ) );
		await render();
		expect( pagerStep( 'Next page' ).disabled ).toBe( false );

		const late = summary( { id: 3, subject: 'Late arrival' } );
		fetchMock.mockResolvedValueOnce( { ...page( [ late ], 20 ), page: 2 } );
		await click( pagerStep( 'Next page' ).el );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=2&per_page=20' );
		expect( container.textContent ).toContain( 'Late arrival' );
		expect( container.textContent ).toContain( '21 emails' );
		expect( pagerStep( 'Next page' ).disabled ).toBe( true );
	} );

	it( 'ends safely on an empty page past the last email (F1)', async () => {
		const full = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( full, 20 ) );
		await render();
		await chooseDelete();
		fetchMock.mockResolvedValueOnce( { ...page( [], 20 ), page: 2 } );
		await click( pagerStep( 'Next page' ).el );

		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( container.textContent ).toContain(
			'There are no emails on this page.'
		);
		expect( pagerStep( 'Next page' ).disabled ).toBe( true );
		expect( pagerStep( 'Previous page' ).disabled ).toBe( false );
		expect( bulkApply().disabled ).toBe( true );
	} );

	it( 'drops a selected email that a refresh moves off the page (F2)', async () => {
		const first = summary( { id: 1, subject: 'First' } );
		fetchMock.mockResolvedValueOnce( page( [ first ] ) );
		await render();
		await chooseDelete();
		await click(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			) as HTMLInputElement
		);
		expect( bulkApply().disabled ).toBe( false );

		fetchMock.mockResolvedValueOnce(
			page( [ summary( { id: 9, subject: 'Newer arrival' } ) ] )
		);
		await click( refreshButton() );

		expect( container.textContent ).toContain( 'Newer arrival' );
		expect( bulkApply().disabled ).toBe( true );
		expect(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			)?.checked
		).toBe( false );

		// The dropped selection does not come back with the row.
		fetchMock.mockResolvedValueOnce( page( [ first ] ) );
		await click( refreshButton() );
		expect(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			)?.checked
		).toBe( false );
		expect( bulkApply().disabled ).toBe( true );
	} );

	it( 'locks the rows and delete while a request is pending (F2)', async () => {
		const full = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValueOnce( page( full, 45 ) );
		await render();
		await chooseDelete();
		await click(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			) as HTMLInputElement
		);
		expect( bulkApply().disabled ).toBe( false );

		let resolve: ( value: unknown ) => void = () => undefined;
		fetchMock.mockReturnValueOnce(
			new Promise( ( done ) => {
				resolve = done;
			} )
		);
		await click( refreshButton() );

		const boxes = [
			...container.querySelectorAll< HTMLInputElement >(
				'.wml-log-table input[type=checkbox]'
			),
		];
		expect( boxes.length ).toBe( 21 );
		expect( boxes.every( ( box ) => box.disabled ) ).toBe( true );
		expect( bulkApply().disabled ).toBe( true );
		expect( pagerStep( 'Next page' ).disabled ).toBe( true );

		await act( async () => {
			resolve( page( full, 45 ) );
		} );
		const after = [
			...container.querySelectorAll< HTMLInputElement >(
				'tbody input[type=checkbox]'
			),
		];
		expect( after.every( ( box ) => ! box.disabled ) ).toBe( true );
		expect( after[ 0 ]?.checked ).toBe( true );
		expect( bulkApply().disabled ).toBe( false );
	} );

	it( 'ignores a slower earlier response', async () => {
		fetchMock.mockResolvedValueOnce(
			page( [ summary( { id: 1, subject: 'Start' } ) ] )
		);
		await render();

		let slow: ( value: unknown ) => void = () => undefined;
		fetchMock.mockReturnValueOnce(
			new Promise( ( done ) => {
				slow = done;
			} )
		);
		await click( refreshButton() );
		fetchMock.mockResolvedValueOnce(
			page( [ summary( { id: 2, subject: 'Current' } ) ] )
		);
		await click( button( 'Filters' ) );
		await click( button( 'Add condition' ) );
		const value = [
			...container.querySelectorAll< HTMLInputElement >(
				'.wml-condition input'
			),
		].pop() as HTMLInputElement;
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			)?.set?.call( value, 'Current' );
			value.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click( button( 'Apply filters' ) );
		await act( async () => {
			slow( page( [ summary( { id: 3, subject: 'Stale' } ) ] ) );
		} );

		expect( container.textContent ).toContain( 'Current' );
		expect( container.textContent ).not.toContain( 'Stale' );
	} );

	it( 'reports deletes that fail', async () => {
		fetchMock.mockResolvedValueOnce( page( [ summary() ] ) );
		await render();
		await chooseDelete();
		await click(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			) as HTMLInputElement
		);
		await click( bulkApply() );
		fetchMock.mockRejectedValueOnce( {
			code: 'not_found',
			message: 'Not found',
		} );
		fetchMock.mockResolvedValueOnce( page( [ summary() ] ) );
		await click( button( 'Delete' ) );

		expect( container.textContent ).toContain(
			'0 deleted, 1 could not be deleted'
		);
	} );

	it( 'applies filters from the first page', async () => {
		fetchMock.mockResolvedValue( page() );
		await render();
		await click( button( 'Filters' ) );
		await click( button( 'Add condition' ) );
		const value = [
			...container.querySelectorAll< HTMLInputElement >(
				'.wml-condition input'
			),
		].pop() as HTMLInputElement;
		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			)?.set;
			setter?.call( value, 'Invoice' );
			value.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click( button( 'Apply filters' ) );

		expect( decodeURIComponent( lastPath() ) ).toBe(
			'/wml/v2/logs?page=1&per_page=20&filter[0][key]=subject&filter[0][operator]=LIKE&filter[0][value]=Invoice&relation=AND'
		);
	} );

	it( 'filters by Status and Source with values picked from a list (D65)', async () => {
		mockSources.mockReset();
		mockSources.mockResolvedValue( {
			sources: [
				{ type: 'core', slug: 'wordpress' },
				{ type: 'plugin', slug: 'harbor-shop' },
				{ type: 'unknown', slug: '' },
			],
		} );
		fetchMock.mockResolvedValue( page() );
		await render();
		await click( button( 'Filters' ) );
		const select = ( at: number ) =>
			container.querySelectorAll< HTMLSelectElement >(
				'.wml-condition select'
			)[ at ] as HTMLSelectElement;
		const choose = async ( field: HTMLSelectElement, value: string ) => {
			await act( async () => {
				field.value = value;
				field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		};

		// Field, Rule and Value of the first condition.
		await choose( select( 0 ), 'status' );
		expect(
			[ ...select( 1 ).options ].map( ( option ) => option.text )
		).toEqual( [ 'is', 'is not' ] );
		expect(
			[ ...select( 2 ).options ].map( ( option ) => option.text )
		).toEqual( [
			'Logged',
			'Failed',
			'Failure in request',
			'Not tracked (old table)',
		] );
		expect( select( 2 ).value ).toBe( 'failed' );
		expect( mockSources ).not.toHaveBeenCalled();

		await click( button( 'Add condition' ) );
		await choose( select( 3 ), 'source' );
		expect( mockSources ).toHaveBeenCalledTimes( 1 );
		expect(
			[ ...select( 5 ).options ].map( ( option ) => option.text )
		).toEqual( [
			'WordPress core',
			'Plugin: harbor-shop',
			'Unknown',
			'Not tracked (old table)',
		] );
		await choose( select( 5 ), 'plugin:harbor-shop' );
		await choose( select( 4 ), '!=' );
		await click( button( 'Apply filters' ) );

		expect( decodeURIComponent( lastPath() ) ).toBe(
			'/wml/v2/logs?page=1&per_page=20&filter[0][key]=status&filter[0][operator]==&filter[0][value]=failed&filter[1][key]=source&filter[1][operator]=!=&filter[1][value]=plugin:harbor-shop&relation=AND'
		);
		expect( document.body.textContent ).toContain(
			'AND Source is not “Plugin: harbor-shop”'
		);
	} );

	it( 'resends only to the recipients the administrator ticks', async () => {
		const item = summary( {
			recipients: [ 'Alice <alice@example.test>', 'bob@example.test' ],
		} );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, {
				headers: [
					'Content-Type: text/html',
					'Cc: carol@example.test',
				],
			} )
		);
		await click( button( 'Welcome' ) );
		await click( button( 'Resend' ) );

		expect( document.body.textContent ).toContain(
			'Tick each recipient to send the email to again'
		);
		expect( document.body.textContent ).toContain(
			'They are left out, so only the addresses above receive it.'
		);
		const boxes = [
			...document.querySelectorAll< HTMLInputElement >(
				'.wml-replay-recipients input[type=checkbox]'
			),
		];
		expect( boxes.map( ( box ) => box.checked ) ).toEqual( [
			false,
			false,
		] );
		expect( button( 'Resend to 0' ).disabled ).toBe( true );

		await click( boxes[ 1 ] as HTMLInputElement );
		fetchMock.mockResolvedValueOnce( { type: 'resend', sent: true } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await click( button( 'Resend to 1' ) );

		const send = fetchMock.mock.calls.find(
			( [ options ] ) => options.method === 'POST'
		)?.[ 0 ];
		expect( send ).toEqual( {
			path: '/wml/v2/logs/1/resend',
			method: 'POST',
			data: { recipients: [ 'bob@example.test' ] },
		} );
		expect( container.textContent ).toContain(
			'WordPress accepted the resent email for sending. This does not confirm delivery.'
		);
		expect( container.textContent ).not.toContain( 'in the log' );
		expect( document.querySelector( '.wml-detail' ) ).toBeNull();
	} );

	it( 'forwards to one address with only the ticked attachments', async () => {
		const item = summary( { attachment_count: 2 } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, {
				attachments: [
					{
						name: 'a.pdf',
						reference: '/uploads/a.pdf',
						exists: true,
						outside_uploads: false,
					},
					{
						name: 'b.pdf',
						reference: '/uploads/b.pdf',
						exists: true,
						outside_uploads: false,
					},
				],
			} )
		);
		await click( button( 'Welcome' ) );
		await click( button( 'Forward' ) );
		expect( button( 'Forward' ) ).toBeTruthy();

		const input = document.querySelector< HTMLInputElement >(
			'.components-modal__content input[type=email]'
		) as HTMLInputElement;
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			)?.set?.call( input, ' dave@example.test ' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click(
			document.querySelectorAll< HTMLInputElement >(
				'.wml-replay-attachments input[type=checkbox]'
			)[ 1 ] as HTMLInputElement
		);
		fetchMock.mockResolvedValueOnce( { type: 'forward', sent: false } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		const submit = [ ...document.querySelectorAll( 'button' ) ].filter(
			( element ) => element.textContent === 'Forward'
		);
		await click( submit[ submit.length - 1 ] as HTMLButtonElement );

		expect(
			fetchMock.mock.calls.find(
				( [ options ] ) => options.method === 'POST'
			)?.[ 0 ]
		).toEqual( {
			path: '/wml/v2/logs/1/forward',
			method: 'POST',
			data: {
				to: 'dave@example.test',
				attachments: [ '/uploads/b.pdf' ],
			},
		} );
		expect( container.textContent ).toContain(
			'WordPress reported that the email could not be sent.'
		);
		expect( container.textContent ).not.toContain( 'in the log' );
	} );

	it( 'forwards with files added from the computer as form data (D64)', async () => {
		const item = summary();
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( item ) );
		await click( button( 'Welcome' ) );
		await click( button( 'Forward' ) );

		const input = document.querySelector< HTMLInputElement >(
			'.components-modal__content input[type=email]'
		) as HTMLInputElement;
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			)?.set?.call( input, 'dave@example.test' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		const picker = document.querySelector< HTMLInputElement >(
			'.wml-replay-upload input[type=file]'
		) as HTMLInputElement;
		const note = new File( [ 'Synthetic' ], 'note.txt', {
			type: 'text/plain',
		} );
		await act( async () => {
			Object.defineProperty( picker, 'files', {
				value: [ note, note ],
				configurable: true,
			} );
			picker.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		expect(
			document.querySelectorAll( '.wml-replay-files li' )
		).toHaveLength( 1 );

		fetchMock.mockResolvedValueOnce( { type: 'forward', sent: true } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		const submit = [ ...document.querySelectorAll( 'button' ) ].filter(
			( element ) => element.textContent === 'Forward'
		);
		await click( submit[ submit.length - 1 ] as HTMLButtonElement );

		const sent = fetchMock.mock.calls.find(
			( [ options ] ) => options.method === 'POST'
		)?.[ 0 ];
		expect( sent?.path ).toBe( '/wml/v2/logs/1/forward' );
		expect( sent?.data ).toBeUndefined();
		const body = sent?.body as FormData;
		expect( body.get( 'to' ) ).toBe( 'dave@example.test' );
		expect( body.getAll( 'files[]' ) ).toHaveLength( 1 );
		expect( ( body.get( 'files[]' ) as File ).name ).toBe( 'note.txt' );
	} );

	it( 'links attachments whose file is on the site (D64)', async () => {
		const item = summary( { attachment_count: 2 } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, {
				attachments: [
					{
						name: 'a.pdf',
						reference: '/uploads/a.pdf',
						exists: true,
						outside_uploads: false,
					},
					{
						name: 'gone.pdf',
						reference: '/uploads/gone.pdf',
						exists: false,
						outside_uploads: false,
					},
				],
			} )
		);
		await click( button( 'Welcome' ) );
		await click( detailTab( 'Attachments' ) );

		const links =
			document.querySelectorAll< HTMLAnchorElement >(
				'.wml-attachments a'
			);
		expect( links ).toHaveLength( 1 );
		expect( links[ 0 ]?.getAttribute( 'href' ) ).toContain(
			'logs/1/attachments/0'
		);
		expect( links[ 0 ]?.getAttribute( 'href' ) ).toContain( '_wpnonce=' );
		expect( links[ 0 ]?.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( links[ 0 ]?.getAttribute( 'rel' ) ).toBe(
			'noopener noreferrer'
		);
		expect( document.body.textContent ).toContain( 'gone.pdf' );
	} );

	it( 'shows a refused replay and keeps the dialog open', async () => {
		const item = summary();
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( item ) );
		await click( button( 'Welcome' ) );
		await click( button( 'Resend' ) );
		await click(
			document.querySelector< HTMLInputElement >(
				'.wml-replay-recipients input[type=checkbox]'
			) as HTMLInputElement
		);
		fetchMock.mockRejectedValueOnce( {
			code: 'wml_replay_incomplete',
			message: 'This email cannot be resent or forwarded.',
		} );
		await click( button( 'Resend to 1' ) );

		expect( document.body.textContent ).toContain(
			'This email cannot be resent or forwarded.'
		);
		expect( button( 'Resend to 1' ).disabled ).toBe( false );
	} );

	it( 'disables resend and forward for an email with inline images', async () => {
		const item = summary( { embed_count: 1 } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, { embeds: [ { cid: 'logo', name: 'logo.png' } ] } )
		);
		await click( button( 'Welcome' ) );

		expect( button( 'Resend' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
		expect( button( 'Forward' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
		expect( document.body.textContent ).toContain( 'inline images' );
	} );

	it( 'shows failures and lists the emails of a failing request', async () => {
		mockFailures.mockReset();
		mockFailures.mockResolvedValue( {
			failures: [
				{
					id: 4,
					code: 'phpmailer_2',
					date_gmt: '2026-12-19 09:00:00',
					date: '2026-12-19 09:00:00',
					request_id: 'b'.repeat( 32 ),
					emails: 2,
					labelled_id: null,
					while_sending: true,
				},
				{
					id: 3,
					code: 'other',
					date_gmt: '2026-12-19 08:00:00',
					date: '2026-12-19 08:00:00',
					request_id: 'c'.repeat( 32 ),
					emails: 0,
					labelled_id: null,
					while_sending: false,
				},
			],
			omissions: {
				insert_failed: {
					count: 3,
					last_date_gmt: '2026-12-18 08:00:00',
				},
			},
		} );
		fetchMock.mockResolvedValue( page() );
		await render();

		expect( container.textContent ).toContain(
			'At least 3 emails could not be logged because the database refused the record. Last time: 2026-12-18 08:00:00 UTC.'
		);
		expect( container.textContent ).toContain(
			'2 recent mail failures recorded.'
		);
		await click( button( 'Show failure details' ) );
		expect( container.textContent ).toContain(
			'Critical mail library error'
		);
		expect( container.textContent ).toContain(
			'While an email was being sent'
		);
		expect( container.textContent ).toContain(
			'No active send identified'
		);
		expect( container.textContent ).not.toContain( 'Outside' );
		await click( button( 'Show 2 emails from this request' ) );

		expect( lastPath() ).toBe(
			`/wml/v2/logs?page=1&per_page=20&request=${ 'b'.repeat( 32 ) }`
		);
		expect( container.textContent ).toContain(
			'Showing only the emails logged in the request'
		);
		await click( button( 'Show all emails' ) );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=1&per_page=20' );
	} );

	it( 'filters to requests with a failure', async () => {
		fetchMock.mockResolvedValue( page() );
		await render();
		await click( button( 'Filters' ) );
		const box = [
			...container.querySelectorAll< HTMLInputElement >(
				'.wml-filter-failure input[type=checkbox]'
			),
		][ 0 ] as HTMLInputElement;
		await click( box );
		await click( button( 'Apply filters' ) );

		expect( lastPath() ).toBe(
			'/wml/v2/logs?page=1&per_page=20&with_failure=true'
		);
	} );

	it( 'resends from the row after loading the email', async () => {
		const item = summary( { recipients: [ 'bob@example.test' ] } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( item ) );
		await click( labelled( 'Resend “Welcome”' ) );

		expect( lastPath() ).toBe( '/wml/v2/logs/1' );
		expect( document.body.textContent ).toContain( 'bob@example.test' );
		expect( button( 'Resend to 0' ).disabled ).toBe( true );
	} );

	it( 'says why a row cannot be forwarded instead of opening the dialog', async () => {
		const item = summary( { embed_count: 1 } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce(
			detail( item, { embeds: [ { cid: 'logo', name: 'logo.png' } ] } )
		);
		await click( labelled( 'Forward “Welcome”' ) );

		expect(
			document.querySelector( '.components-modal__frame' )
		).toBeNull();
		expect( container.textContent ).toContain( 'inline images' );
	} );

	it( 'a late detail load cannot replace the open dialog (F2)', async () => {
		const first = summary( {
			id: 1,
			subject: 'First',
			recipients: [ 'a@example.test' ],
		} );
		const second = summary( {
			id: 2,
			subject: 'Second',
			recipients: [ 'b@example.test' ],
		} );
		fetchMock.mockResolvedValueOnce( page( [ first, second ] ) );
		await render();

		let resolveFirst: ( value: unknown ) => void = () => undefined;
		let resolveSecond: ( value: unknown ) => void = () => undefined;
		fetchMock
			.mockImplementationOnce(
				() => new Promise( ( done ) => ( resolveFirst = done ) )
			)
			.mockImplementationOnce(
				() => new Promise( ( done ) => ( resolveSecond = done ) )
			);
		await click( labelled( 'Forward “First”' ) );
		await click( labelled( 'Forward “Second”' ) );
		await act( async () => resolveSecond( detail( second ) ) );
		const to = document.querySelector(
			'.components-modal__frame input[type=email]'
		) as HTMLInputElement;
		await type( to, 'someone@example.test' );
		await act( async () => resolveFirst( detail( first ) ) );

		const frame = document.querySelector(
			'.components-modal__frame'
		) as HTMLElement;
		expect( frame.textContent ).toContain( 'Subject: Second' );
		expect(
			( frame.querySelector( 'input[type=email]' ) as HTMLInputElement )
				.value
		).toBe( 'someone@example.test' );
	} );

	it( 'a detail load finishing after Cancel opens nothing (F2)', async () => {
		const item = summary( { recipients: [ 'a@example.test' ] } );
		fetchMock.mockResolvedValueOnce( page( [ item ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( item ) );
		await click( labelled( 'Resend “Welcome”' ) );
		await click( button( 'Cancel' ) );

		let resolveLate: ( value: unknown ) => void = () => undefined;
		fetchMock.mockImplementationOnce(
			() => new Promise( ( done ) => ( resolveLate = done ) )
		);
		await click( labelled( 'Forward “Welcome”' ) );
		// A newer replay from another row action wins.
		fetchMock.mockResolvedValueOnce( detail( item ) );
		await click( labelled( 'Resend “Welcome”' ) );
		expect( document.body.textContent ).toContain( 'Resend to 0' );
		await click( button( 'Cancel' ) );
		await act( async () => resolveLate( detail( item ) ) );
		expect(
			document.querySelector( '.components-modal__frame' )
		).toBeNull();
	} );

	it( 'a dialog for another email starts with nothing ticked (F2)', async () => {
		const shared = [ 'same@example.test' ];
		const first = summary( {
			id: 1,
			subject: 'First',
			recipients: shared,
		} );
		const second = summary( {
			id: 2,
			subject: 'Second',
			recipients: shared,
		} );
		fetchMock.mockResolvedValueOnce( page( [ first, second ] ) );
		await render();
		fetchMock.mockResolvedValueOnce( detail( first ) );
		await click( labelled( 'Resend “First”' ) );
		await click(
			document.querySelector(
				'.components-modal__frame input[type=checkbox]'
			) as HTMLInputElement
		);
		expect( button( 'Resend to 1' ).disabled ).toBe( false );
		fetchMock.mockResolvedValueOnce( detail( second ) );
		await click( labelled( 'Resend “Second”' ) );
		expect( document.body.textContent ).toContain( 'Subject: Second' );
		expect( button( 'Resend to 0' ).disabled ).toBe( true );
	} );

	it( 'applying the filter panel keeps a status tab chosen meanwhile (F1)', async () => {
		fetchMock.mockResolvedValue( page() );
		await render();
		await click( button( 'Filters' ) );
		await click( button( 'Failed' ) );
		await click( button( 'Apply filters' ) );
		expect( lastPath() ).toContain( 'status=failed' );
		expect( window.location.search ).toContain( 'wml_status=failed' );
	} );

	it( 'old-log rows offer only View', async () => {
		fetchMock.mockResolvedValueOnce( page( [ oldRow() ] ) );
		await render();
		const actions = container.querySelector( '.wml-row-actions' );
		expect( actions?.textContent ).toBe( 'View' );
	} );

	it( 'deletes one email from its row after confirmation', async () => {
		fetchMock.mockResolvedValueOnce( page( [ summary() ] ) );
		await render();
		await click( labelled( 'Delete “Welcome”' ) );
		expect( document.body.textContent ).toContain(
			'will be permanently deleted'
		);
		fetchMock.mockResolvedValueOnce( { deleted: true, id: 1 } );
		fetchMock.mockResolvedValueOnce( page( [] ) );
		await click( button( 'Delete' ) );
		expect(
			fetchMock.mock.calls.map(
				( [ options ] ) => options.method ?? 'GET'
			)
		).toContain( 'DELETE' );
		expect( container.textContent ).toContain( '1 email deleted.' );
	} );

	it( 'switches status tabs from the first page', async () => {
		fetchMock.mockResolvedValue( page() );
		await render();
		await click( button( 'Failed' ) );
		expect( lastPath() ).toBe(
			'/wml/v2/logs?page=1&per_page=20&status=failed'
		);
		expect( button( 'Failed' ).getAttribute( 'aria-current' ) ).toBe(
			'true'
		);
		expect( window.location.search ).toContain( 'wml_status=failed' );
		await click( button( 'Old table' ) );
		expect( lastPath() ).toBe(
			'/wml/v2/logs?page=1&per_page=20&status=old'
		);
	} );

	it( 'hides the Old table tab once the old table is gone', async () => {
		fetchMock.mockResolvedValue( {
			...page( [ summary() ] ),
			old_available: false,
		} );
		await render();
		const tabs = () =>
			[ ...container.querySelectorAll( '.wml-tabs button' ) ].map(
				( tab ) => tab.textContent
			);
		expect( tabs() ).toEqual( [ 'All', 'Logged', 'Failed' ] );

		fetchMock.mockResolvedValue( { ...page(), old_available: true } );
		await click( button( 'Failed' ) );
		expect( tabs() ).toEqual( [ 'All', 'Logged', 'Failed', 'Old table' ] );
	} );

	it( 'searches after a pause in typing and shows a removable chip', async () => {
		fetchMock.mockResolvedValue( page() );
		await render();
		const box = container.querySelector< HTMLInputElement >(
			'.wml-search input'
		) as HTMLInputElement;
		await type( box, 'order' );
		await act( async () => {
			await new Promise( ( done ) => setTimeout( done, 450 ) );
		} );
		expect( lastPath() ).toBe(
			'/wml/v2/logs?page=1&per_page=20&search=order'
		);
		expect(
			container.querySelector( '.wml-chips' )?.textContent
		).toContain( 'Search: “order”' );
		await click( labelled( 'Remove filter: Search: “order”' ) );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=1&per_page=20' );
		expect( box.value ).toBe( '' );
	} );

	it( 'applies a date preset in site time and counts it on the Filters button', async () => {
		( window.wmlAdmin as NonNullable< typeof window.wmlAdmin > ).today =
			'2026-12-21';
		fetchMock.mockResolvedValue( page() );
		await render();
		await click( button( 'Filters' ) );
		const range = container.querySelector< HTMLSelectElement >(
			'.wml-filters select'
		) as HTMLSelectElement;
		await act( async () => {
			range.value = 'last7';
			range.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		await click( button( 'Apply filters' ) );

		expect( lastPath() ).toBe(
			'/wml/v2/logs?page=1&per_page=20&start_date=2026-12-15&end_date=2026-12-21'
		);
		expect( container.querySelector( '.wml-filters' ) ).toBeNull();
		expect(
			container.querySelector( '.wml-filters-toggle' )?.textContent
		).toContain( '1' );
		expect(
			container.querySelector( '.wml-chips' )?.textContent
		).toContain( 'Last 7 days' );
	} );

	it( 'reads its filters from the page address', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=wp-mail-log&wml_status=logged&wml_cond=subject%7CLIKE%7CInvoice'
		);
		fetchMock.mockResolvedValue( page() );
		await render();
		expect( decodeURIComponent( lastPath() ) ).toBe(
			'/wml/v2/logs?page=1&per_page=20&status=logged&filter[0][key]=subject&filter[0][operator]=LIKE&filter[0][value]=Invoice&relation=AND'
		);
		expect( window.location.search ).toContain( 'page=wp-mail-log' );
	} );

	it( 'resends several emails only to the ticked recipients (D45)', async () => {
		const first = summary( {
			id: 1,
			subject: 'First',
			recipients: [ 'a@example.test', 'b@example.test' ],
		} );
		const second = summary( { id: 2, subject: 'Second', embed_count: 1 } );
		const third = summary( {
			id: 3,
			subject: 'Third',
			recipients: [ 'c@example.test' ],
		} );
		const details: Record< string, unknown > = {
			'/wml/v2/logs/1': detail( first, {
				headers: [ 'Cc: hidden@example.test' ],
			} ),
			'/wml/v2/logs/2': detail( second, {
				embeds: [ { cid: 'logo', name: 'logo.png' } ],
			} ),
			'/wml/v2/logs/3': detail( third ),
		};
		const sent: unknown[] = [];
		fetchMock.mockImplementation(
			( options: { path: string; method?: string; data?: unknown } ) => {
				if ( options.method === 'POST' ) {
					sent.push( [ options.path, options.data ] );
					return Promise.resolve( { type: 'resend', sent: true } );
				}
				return Promise.resolve(
					details[ options.path ] ?? page( [ first, second, third ] )
				);
			}
		);
		await render();
		const select = container.querySelector< HTMLSelectElement >(
			'.wml-toolbar select'
		) as HTMLSelectElement;
		await act( async () => {
			select.value = 'resend';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		for ( const box of container.querySelectorAll< HTMLInputElement >(
			'tbody input[type=checkbox]'
		) ) {
			await click( box );
		}
		await click( bulkApply() );

		const dialog = document.querySelector(
			'.wml-bulk-resend'
		) as HTMLElement;
		expect( dialog.textContent ).toContain(
			'Skipped: This email had inline images'
		);
		expect( dialog.textContent ).not.toContain( 'hidden@example.test' );
		const boxes = [
			...dialog.querySelectorAll< HTMLInputElement >(
				'.wml-bulk-list input[type=checkbox]'
			),
		];
		expect( boxes ).toHaveLength( 3 );
		expect( boxes.every( ( box ) => ! box.checked ) ).toBe( true );
		expect( button( 'Send 0 emails' ).disabled ).toBe( true );

		// Tick all, then untick one address again.
		await click(
			dialog.querySelector< HTMLInputElement >(
				'.wml-bulk-all input'
			) as HTMLInputElement
		);
		await click( boxes[ 1 ] as HTMLInputElement );
		await click( button( 'Send 2 emails' ) );

		expect( sent ).toEqual( [
			[ '/wml/v2/logs/1/resend', { recipients: [ 'a@example.test' ] } ],
			[ '/wml/v2/logs/3/resend', { recipients: [ 'c@example.test' ] } ],
		] );
		expect( dialog.textContent ).toContain(
			'WordPress accepted 2 of 2 emails for sending.'
		);
		const before = fetchMock.mock.calls.length;
		await click( button( 'Close' ) );
		expect( fetchMock.mock.calls.length ).toBe( before + 1 );
		expect( document.querySelector( '.wml-bulk-resend' ) ).toBeNull();
	} );

	it( 'reports each email that could not be resent', async () => {
		const item = summary( { recipients: [ 'a@example.test' ] } );
		fetchMock.mockImplementation(
			( options: { path: string; method?: string } ) => {
				if ( options.method === 'POST' ) {
					return Promise.resolve( { type: 'resend', sent: false } );
				}
				return Promise.resolve(
					options.path === '/wml/v2/logs/1'
						? detail( item )
						: page( [ item ] )
				);
			}
		);
		await render();
		const select = container.querySelector< HTMLSelectElement >(
			'.wml-toolbar select'
		) as HTMLSelectElement;
		await act( async () => {
			select.value = 'resend';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		await click(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			) as HTMLInputElement
		);
		await click( bulkApply() );
		await click(
			document.querySelector< HTMLInputElement >(
				'.wml-bulk-all input'
			) as HTMLInputElement
		);
		await click( button( 'Send 1 email' ) );
		const dialog = document.querySelector(
			'.wml-bulk-resend'
		) as HTMLElement;
		expect( dialog.textContent ).toContain(
			'WordPress accepted 0 of 1 emails'
		);
		expect( dialog.textContent ).toContain( 'WordPress could not send it' );
	} );

	it( 'a lost response is reported as unconfirmed, a refusal as not sent (F1)', async () => {
		const make = ( id: number, subject: string ) =>
			summary( { id, subject, recipients: [ `${ id }@example.test` ] } );
		const rows = [ make( 1, 'One' ), make( 2, 'Two' ), make( 3, 'Three' ) ];
		const posts: string[] = [];
		fetchMock.mockImplementation(
			( options: { path: string; method?: string } ) => {
				if ( options.method === 'POST' ) {
					posts.push( options.path );
					if ( options.path === '/wml/v2/logs/1/resend' ) {
						return Promise.reject( {
							code: 'fetch_error',
							message: 'You are probably offline.',
						} );
					}
					if ( options.path === '/wml/v2/logs/2/resend' ) {
						return Promise.reject( {
							code: 'wml_replay_incomplete',
							message: 'This email cannot be resent.',
						} );
					}
					return Promise.resolve( { type: 'resend', sent: true } );
				}
				const match = /\/wml\/v2\/logs\/(\d)$/.exec( options.path );
				return Promise.resolve(
					match
						? detail( rows[ Number( match[ 1 ] ) - 1 ] as Summary )
						: page( rows )
				);
			}
		);
		await render();
		const select = container.querySelector< HTMLSelectElement >(
			'.wml-toolbar select'
		) as HTMLSelectElement;
		await act( async () => {
			select.value = 'resend';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		for ( const box of container.querySelectorAll< HTMLInputElement >(
			'tbody input[type=checkbox]'
		) ) {
			await click( box );
		}
		await click( bulkApply() );
		await click(
			document.querySelector< HTMLInputElement >(
				'.wml-bulk-all input'
			) as HTMLInputElement
		);
		await click( button( 'Send 3 emails' ) );

		// One attempt each, in order, no retry after the lost response.
		expect( posts ).toEqual( [
			'/wml/v2/logs/1/resend',
			'/wml/v2/logs/2/resend',
			'/wml/v2/logs/3/resend',
		] );
		const dialog = document.querySelector(
			'.wml-bulk-resend'
		) as HTMLElement;
		const lines = [ ...dialog.querySelectorAll( '.wml-bulk-list li' ) ].map(
			( line ) => line.textContent
		);
		expect( lines ).toEqual( [
			'One: Could not confirm the result; this email may have been sent',
			'Two: Refused, not sent',
			'Three: Accepted for sending',
		] );
		expect( dialog.textContent ).toContain(
			'WordPress accepted 1 of 3 emails for sending.'
		);
		expect( dialog.textContent ).toContain(
			'1 result could not be confirmed'
		);
	} );

	it( 'shows a load error', async () => {
		fetchMock.mockRejectedValueOnce( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to view email logs.',
		} );
		await render();
		expect( container.textContent ).toContain(
			'Sorry, you are not allowed to view email logs.'
		);
	} );
} );

import apiFetch from '@wordpress/api-fetch';
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { App } from '../App';
import { detail, oldRow, summary } from '../testing/fixtures';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const fetchMock = apiFetch as unknown as jest.Mock;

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

function button( name: string ): HTMLButtonElement {
	const found = [ ...document.querySelectorAll( 'button' ) ].find(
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
	window.wmlAdmin = {
		restRoot: 'https://site.example.test/wp-json/wml/v2/',
		nonce: 'n1',
	};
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
	it( 'lists new and old emails with their status and the delivery note', async () => {
		fetchMock.mockResolvedValueOnce( page() );
		await render();

		expect( paths() ).toEqual( [ '/wml/v2/logs?page=1&per_page=20' ] );
		expect( container.textContent ).toContain(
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
		expect( rows[ 1 ]?.textContent ).toContain( 'Old log' );
		expect( rows[ 1 ]?.querySelector( 'input[type=checkbox]' ) ).toBeNull();
		expect( container.textContent ).toContain( '1–2 of 2' );
	} );

	it( 'steps to older and newer pages one at a time', async () => {
		const many = Array.from( { length: 20 }, ( _, index ) =>
			summary( { id: 100 - index } )
		);
		fetchMock.mockResolvedValue( page( many, 45 ) );
		await render();
		expect( button( 'Newer' ).disabled ).toBe( true );

		await click( button( 'Older' ) );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=2&per_page=20' );
		expect( container.textContent ).toContain( '21–40 of 45' );

		await click( button( 'Newer' ) );
		expect( lastPath() ).toBe( '/wml/v2/logs?page=1&per_page=20' );
	} );

	it( 'disables Older on the last page', async () => {
		fetchMock.mockResolvedValueOnce( page() );
		await render();
		expect( button( 'Older' ).disabled ).toBe( true );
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
		expect( document.body.textContent ).toContain(
			'Content-Type: text/html'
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
			'the old log, which is read-only'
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

		const boxes = container.querySelectorAll< HTMLInputElement >(
			'tbody input[type=checkbox]'
		);
		expect( boxes ).toHaveLength( 2 );
		await click( boxes[ 0 ] as HTMLInputElement );
		await click( boxes[ 1 ] as HTMLInputElement );
		await click( button( 'Delete selected (2)' ) );
		expect( document.body.textContent ).toContain(
			'2 emails will be permanently deleted'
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

	it( 'reports deletes that fail', async () => {
		fetchMock.mockResolvedValueOnce( page( [ summary() ] ) );
		await render();
		await click(
			container.querySelector< HTMLInputElement >(
				'tbody input[type=checkbox]'
			) as HTMLInputElement
		);
		await click( button( 'Delete selected (1)' ) );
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

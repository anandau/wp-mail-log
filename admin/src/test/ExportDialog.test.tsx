import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import type { ListQuery } from '../api';
import { ExportDialog } from '../components/ExportDialog';

declare global {
	// eslint-disable-next-line no-var
	var IS_REACT_ACT_ENVIRONMENT: boolean | undefined;
}

const BASE =
	'https://site.example.test/wp-admin/admin-post.php?action=wml_log_csv&_wpnonce=abc';

const QUERY: ListQuery = {
	page: 3,
	perPage: 50,
	startDate: '2026-12-01',
	endDate: '',
	conditions: [
		{ key: 'subject', operator: 'LIKE', value: 'order' },
		{ key: 'to_email', operator: 'LIKE', value: '' },
	],
	relation: 'AND',
	withFailure: false,
	requestId: '',
	search: 'shop',
	status: 'failed',
};

let container: HTMLDivElement;
let root: Root;

beforeAll( () => {
	globalThis.IS_REACT_ACT_ENVIRONMENT = true;
} );

beforeEach( () => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

async function render( total: number, onClose = jest.fn() ) {
	await act( async () => {
		root.render(
			<ExportDialog
				base={ BASE }
				query={ QUERY }
				total={ total }
				onClose={ onClose }
			/>
		);
	} );
	return onClose;
}

function download(): HTMLAnchorElement {
	const link = [ ...document.querySelectorAll( 'a' ) ].find(
		( element ) => element.textContent === 'Download CSV'
	);
	if ( ! link ) {
		throw new Error( 'No download link' );
	}
	return link;
}

function params(): URLSearchParams {
	return new URL( download().href ).searchParams;
}

describe( 'ExportDialog (Phase 2, 2C)', () => {
	it( 'exports the current search, tab and filters, without paging or content', async () => {
		await render( 12 );

		expect( document.body.textContent ).toContain(
			'Downloads a CSV file of the 12 emails that match the current search, tab and filters.'
		);
		const args = params();
		expect( args.get( 'action' ) ).toBe( 'wml_log_csv' );
		expect( args.get( '_wpnonce' ) ).toBe( 'abc' );
		expect( args.get( 'search' ) ).toBe( 'shop' );
		expect( args.get( 'status' ) ).toBe( 'failed' );
		expect( args.get( 'start_date' ) ).toBe( '2026-12-01' );
		expect( args.get( 'filter[0][key]' ) ).toBe( 'subject' );
		expect( args.get( 'filter[0][value]' ) ).toBe( 'order' );
		expect( args.has( 'filter[1][key]' ) ).toBe( false );
		expect( args.has( 'page' ) ).toBe( false );
		expect( args.has( 'per_page' ) ).toBe( false );
		expect( args.has( 'content' ) ).toBe( false );
	} );

	it( 'adds the message content only when ticked', async () => {
		await render( 1 );
		const box = document.querySelector< HTMLInputElement >(
			'input[type="checkbox"]'
		) as HTMLInputElement;
		expect( box.checked ).toBe( false );

		await act( async () => {
			box.click();
		} );

		expect( params().get( 'content' ) ).toBe( '1' );
		expect( document.body.textContent ).toContain(
			'These often contain personal data'
		);
	} );

	it( 'says when the file will be cut short', async () => {
		await render( 150000 );
		expect( document.body.textContent ).toContain(
			'One file holds at most'
		);
	} );

	it( 'closes once the download starts', async () => {
		const onClose = await render( 3 );
		const link = download();
		link.addEventListener( 'click', ( event ) => event.preventDefault() );
		await act( async () => {
			link.click();
		} );
		expect( onClose ).toHaveBeenCalled();
	} );
} );

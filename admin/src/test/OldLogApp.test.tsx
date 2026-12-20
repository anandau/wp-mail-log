import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import type { Migration, OldLogState } from '../oldLog/api';
import { OldLogApp } from '../oldLog/OldLogApp';

const mockApi = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: ( options: unknown ) => mockApi( options ),
} ) );

declare global {
	// eslint-disable-next-line no-var
	var IS_REACT_ACT_ENVIRONMENT: boolean | undefined;
}

let container: HTMLDivElement;
let root: Root;

function numbers(
	changes: Partial< NonNullable< OldLogState[ 'old_log' ] > > = {}
) {
	return {
		as_of_gmt: '2026-12-20 12:00:00',
		total: 120,
		last_7: 5,
		last_30: 40,
		oldest: '2024-01-02 13:30:00',
		size_bytes: 2097152,
		not_copied: 120,
		...changes,
	};
}

function migration( changes: Partial< Migration > = {} ): Migration {
	return {
		status: 'running',
		requested: null,
		scope: 'all',
		cutoff: null,
		copied: 0,
		already_copied: 0,
		skipped: { copy_failed: 0, unreadable_date: 0 },
		handled: 0,
		in_scope: null,
		complete: false,
		started_gmt: '2026-12-20 12:00:00',
		finished_gmt: null,
		...changes,
	};
}

function state( changes: Partial< OldLogState > = {} ): OldLogState {
	return {
		old_log: numbers(),
		csv_url:
			'https://site.example.test/wp-admin/admin-post.php?action=wml_old_log_csv&_wpnonce=abc',
		migration: null,
		cleanup_pending: false,
		old_log_absent: false,
		...changes,
	};
}

async function render() {
	await act( async () => {
		root.render( <OldLogApp /> );
	} );
}

function button( name: string ): HTMLButtonElement | HTMLAnchorElement {
	const found = [
		...document.querySelectorAll< HTMLButtonElement | HTMLAnchorElement >(
			'button, a'
		),
	].find( ( element ) => element.textContent?.trim() === name );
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

function calls(): unknown[] {
	return mockApi.mock.calls.map( ( [ options ] ) => options );
}

beforeAll( () => {
	globalThis.IS_REACT_ACT_ENVIRONMENT = true;
} );

beforeEach( () => {
	jest.useFakeTimers();
	mockApi.mockReset();
	window.wmlAdmin = {
		restRoot: 'https://site.example.test/wp-json/wml/v2/',
		nonce: 'n1',
		logUrl: 'https://site.example.test/wp-admin/admin.php?page=wp-mail-log',
	};
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
	delete window.wmlAdmin;
	jest.useRealTimers();
} );

describe( 'OldLogApp', () => {
	it( 'shows the numbers, the three choices, the CSV link and Decide later', async () => {
		mockApi.mockResolvedValueOnce( state() );
		await render();

		expect( calls() ).toEqual( [ { path: '/wml/v2/old-log/overview' } ] );
		const text = container.textContent ?? '';
		expect( text ).toContain( 'Old emails120' );
		expect( text ).toContain( 'From the last 30 days40' );
		expect( text ).toContain( 'From the last 7 days5' );
		expect( text ).toContain( 'Oldest email2024-01-02 13:30:00' );
		expect( text ).toContain( 'Approximate size2.0 MB' );
		expect( text ).toContain( 'Not in the new log yet120' );
		expect( text ).toContain( 'Counted 2026-12-20 12:00:00 UTC.' );
		const labels = [
			...container.querySelectorAll( 'input[type=radio]' ),
		].map( ( input ) => input.parentElement?.textContent );
		expect( labels ).toEqual( [
			'All old emails (120)',
			'The last 30 days (40)',
			'The last 7 days (5)',
		] );
		expect(
			button( 'Download the old log as CSV' ).getAttribute( 'href' )
		).toContain( 'action=wml_old_log_csv' );
		expect( button( 'Decide later' ).getAttribute( 'href' ) ).toBe(
			'https://site.example.test/wp-admin/admin.php?page=wp-mail-log'
		);
		expect( text ).not.toContain( 'may take a while' );
	} );

	it( 'says when every old email is already in the new log', async () => {
		mockApi.mockResolvedValueOnce(
			state( {
				old_log: numbers( { not_copied: 0 } ),
				migration: migration( {
					status: 'done',
					copied: 120,
					handled: 120,
					in_scope: 120,
					complete: true,
				} ),
			} )
		);
		await render();

		const text = container.textContent ?? '';
		expect( text ).toContain(
			'All 120 old emails are now in the new log, so you no longer need the old log.'
		);
		expect( text ).not.toContain(
			'Nothing changes until you choose below'
		);
		expect( text ).toContain( 'Nothing is left to copy.' );
		expect( text ).toContain( 'Copy finished' );
		expect( container.querySelector( 'input[type=radio]' ) ).toBeNull();
		expect( () => button( 'Copy to the new log' ) ).toThrow();
		expect( () => button( "I don't need the old log" ) ).toThrow();
		expect( button( 'Go to the email log' ).getAttribute( 'href' ) ).toBe(
			'https://site.example.test/wp-admin/admin.php?page=wp-mail-log'
		);
		expect(
			button( 'Download the old log as CSV' ).getAttribute( 'href' )
		).toContain( 'action=wml_old_log_csv' );
		expect( button( 'Delete old log' ) ).not.toBeNull();
	} );

	it( 'keeps the copy controls while a copy is paused, even at zero', async () => {
		mockApi.mockResolvedValueOnce(
			state( {
				old_log: numbers( { not_copied: 0 } ),
				migration: migration( { status: 'paused', handled: 120 } ),
			} )
		);
		await render();

		expect( container.textContent ).not.toContain(
			'now in the new log, so you no longer need the old log'
		);
		expect( button( 'Resume' ) ).not.toBeNull();
		expect( button( 'Cancel copy' ) ).not.toBeNull();
	} );

	it( 'says when the old log is empty', async () => {
		mockApi.mockResolvedValueOnce(
			state( {
				old_log: numbers( {
					total: 0,
					last_7: 0,
					last_30: 0,
					not_copied: 0,
				} ),
			} )
		);
		await render();

		expect( container.textContent ).toContain(
			'The old log is empty, so you no longer need it.'
		);
		expect( container.querySelector( 'input[type=radio]' ) ).toBeNull();
	} );

	it( 'warns before a large copy', async () => {
		mockApi.mockResolvedValueOnce(
			state( { old_log: numbers( { total: 25000, last_30: 900 } ) } )
		);
		await render();

		expect( container.textContent ).toContain(
			'25,000 emails is a large copy and may take a while.'
		);
		const thirty =
			container.querySelectorAll< HTMLInputElement >(
				'input[type=radio]'
			)[ 1 ];
		await click( thirty as HTMLInputElement );
		expect( container.textContent ).not.toContain( 'may take a while' );
	} );

	it( 'starts a copy of the chosen scope and steps until it is done', async () => {
		mockApi
			.mockResolvedValueOnce( state() )
			.mockResolvedValueOnce(
				state( { migration: migration( { scope: '30' } ) } )
			)
			.mockResolvedValueOnce(
				state( {
					migration: migration( {
						scope: '30',
						copied: 20,
						handled: 20,
					} ),
				} )
			)
			.mockResolvedValueOnce(
				state( {
					old_log: numbers( { not_copied: 80 } ),
					migration: migration( {
						scope: '30',
						status: 'done',
						copied: 39,
						already_copied: 0,
						skipped: { copy_failed: 0, unreadable_date: 1 },
						handled: 40,
						in_scope: 40,
						complete: true,
					} ),
				} )
			);
		await render();
		await click(
			container.querySelectorAll< HTMLInputElement >(
				'input[type=radio]'
			)[ 1 ] as HTMLInputElement
		);

		await click( button( 'Copy to the new log' ) );
		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/migration',
			method: 'POST',
			data: { scope: '30' },
		} );
		expect( container.textContent ).toContain( 'Copying…' );
		expect( container.querySelector( 'progress' ) ).not.toBeNull();

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/step',
			method: 'POST',
		} );
		expect( container.textContent ).toContain(
			'20 of 40 emails dealt with'
		);

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( container.textContent ).toContain( 'Copy finished' );
		expect( container.textContent ).toContain(
			'39 copied, 0 already in the new log, 1 skipped.'
		);
		expect( container.textContent ).toContain(
			'0 could not be written, 1 have no readable date'
		);
		expect( container.textContent ).toContain(
			'All 40 emails in the chosen range are accounted for.'
		);
		await act( async () => {
			jest.advanceTimersByTime( 1000 );
		} );
		expect( calls() ).toHaveLength( 4 );
	} );

	it( 'pauses, resumes and cancels', async () => {
		mockApi
			.mockResolvedValueOnce(
				state( {
					migration: migration( {
						status: 'paused',
						handled: 3,
						copied: 3,
					} ),
				} )
			)
			.mockResolvedValueOnce(
				state( { migration: migration( { status: 'running' } ) } )
			)
			.mockResolvedValueOnce(
				state( { migration: migration( { status: 'paused' } ) } )
			)
			.mockResolvedValueOnce(
				state( {
					migration: migration( {
						status: 'cancelled',
						copied: 3,
						handled: 3,
					} ),
				} )
			);
		await render();
		expect( container.textContent ).toContain( 'Paused' );
		expect(
			( button( 'Delete old log' ) as HTMLButtonElement ).getAttribute(
				'aria-disabled'
			)
		).not.toBe( 'true' );

		await click( button( 'Resume' ) );
		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/migration/resume',
			method: 'POST',
		} );
		expect(
			( button( 'Delete old log' ) as HTMLButtonElement ).getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );
		expect( container.textContent ).toContain(
			'Pause or cancel the copy before deleting the old log.'
		);

		await click( button( 'Pause' ) );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/pause',
			method: 'POST',
		} );

		await click( button( 'Cancel copy' ) );
		expect( calls()[ 3 ] ).toEqual( {
			path: '/wml/v2/migration/cancel',
			method: 'POST',
		} );
		expect( container.textContent ).toContain( 'Copy cancelled' );
		expect( container.textContent ).toContain(
			'The copy was cancelled. Emails already copied stay in the new log.'
		);
		expect( button( 'Copy to the new log' ) ).toBeTruthy();
	} );

	it( 'deletes the old log only after the warning is confirmed', async () => {
		mockApi.mockResolvedValueOnce( state() ).mockResolvedValueOnce( {
			old_log: null,
			csv_url: null,
			migration: null,
			cleanup_pending: false,
			old_log_absent: true,
		} );
		await render();

		await click( button( "I don't need the old log" ) );
		const dialog = document.querySelector( '[role=dialog]' );
		expect( dialog?.textContent ).toContain(
			'This permanently deletes 120 old emails from version 1.1.6. You will not be able to go back to version 1.1.6 with this old log. Emails already copied stay in the new log. Take a backup first if you are unsure.'
		);
		const confirm = [
			...( dialog?.querySelectorAll( 'button' ) ?? [] ),
		].find( ( element ) => element.textContent === 'Delete old log' );
		expect( confirm?.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		await click( confirm as HTMLButtonElement );
		expect( calls() ).toHaveLength( 1 );

		await click(
			dialog?.querySelector( 'input[type=checkbox]' ) as HTMLInputElement
		);
		expect( confirm?.getAttribute( 'aria-disabled' ) ).not.toBe( 'true' );
		await click( confirm as HTMLButtonElement );

		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/old-log',
			method: 'DELETE',
			data: { confirm: true },
		} );
		expect( container.textContent ).toContain(
			'The old email log was deleted.'
		);
		expect( container.textContent ).toContain(
			'There is no old email log on this site.'
		);
	} );

	it( 'shows a refusal and keeps the old log', async () => {
		mockApi.mockResolvedValueOnce( state() ).mockRejectedValueOnce( {
			code: 'wml_drop_failed',
			message:
				'The old log could not be deleted. The database user may not be allowed to drop tables. Nothing was changed.',
		} );
		await render();
		await click( button( 'Delete old log' ) );
		await click(
			document.querySelector(
				'[role=dialog] input[type=checkbox]'
			) as HTMLInputElement
		);
		await click(
			[ ...document.querySelectorAll( '[role=dialog] button' ) ].find(
				( element ) => element.textContent === 'Delete old log'
			) as HTMLButtonElement
		);

		expect( container.textContent ).toContain( 'Nothing was changed.' );
		expect( container.textContent ).toContain( 'Old emails120' );
	} );

	it( 'offers to finish an unfinished delete', async () => {
		mockApi
			.mockResolvedValueOnce( {
				old_log: null,
				csv_url: null,
				migration: null,
				cleanup_pending: true,
				old_log_absent: true,
			} )
			.mockResolvedValueOnce( {
				old_log: null,
				csv_url: null,
				migration: null,
				cleanup_pending: false,
				old_log_absent: true,
			} );
		await render();

		expect( container.textContent ).toContain(
			'could not finish cleaning up'
		);
		await click( button( 'Finish deleting' ) );

		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/old-log',
			method: 'DELETE',
			data: { confirm: true },
		} );
		expect( container.textContent ).toContain(
			'The old email log was deleted.'
		);
		expect( container.textContent ).toContain(
			'There is no old email log on this site.'
		);
	} );

	it( 'says when there is no old log', async () => {
		mockApi.mockResolvedValueOnce( {
			old_log: null,
			csv_url: null,
			migration: null,
			cleanup_pending: false,
			old_log_absent: true,
		} );
		await render();

		expect( container.textContent ).toContain(
			'There is no old email log on this site.'
		);
		expect(
			button( 'Go to the email log' ).getAttribute( 'href' )
		).toContain( 'page=wp-mail-log' );
		expect( container.querySelector( 'input[type=radio]' ) ).toBeNull();
	} );

	it( 'says when the old log cannot be read, and retries', async () => {
		mockApi
			.mockResolvedValueOnce( {
				old_log: null,
				csv_url: null,
				migration: null,
				cleanup_pending: false,
				old_log_absent: false,
			} )
			.mockResolvedValueOnce( state() );
		await render();

		expect( container.textContent ).toContain(
			'The old log could not be read. Nothing was changed.'
		);
		expect( container.textContent ).not.toContain( 'There is no old' );
		await click( button( 'Try again' ) );

		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/old-log/overview?fresh=1',
		} );
		expect( container.textContent ).toContain(
			'Not in the new log yet120'
		);
	} );

	it( 'keeps checking a resume that waits to be applied', async () => {
		mockApi
			.mockResolvedValueOnce(
				state( { migration: migration( { status: 'paused' } ) } )
			)
			.mockResolvedValueOnce(
				state( {
					migration: migration( {
						status: 'paused',
						requested: 'running',
					} ),
				} )
			)
			.mockResolvedValueOnce(
				state( { migration: migration( { copied: 1, handled: 1 } ) } )
			)
			.mockResolvedValue( state( { migration: migration() } ) );
		await render();

		await click( button( 'Resume' ) );
		expect( container.textContent ).toContain( 'Paused (resuming…)' );

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( calls() ).toHaveLength( 2 ); // Not the fast copy loop.

		await act( async () => {
			jest.advanceTimersByTime( 1700 );
		} );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/step',
			method: 'POST',
		} );
		expect( container.textContent ).toContain( 'Copying…' );
		expect( container.textContent ).not.toContain( 'resuming' );
	} );

	it( 'announces a cancel only once it is applied', async () => {
		mockApi
			.mockResolvedValueOnce( state( { migration: migration() } ) )
			.mockResolvedValueOnce(
				state( { migration: migration( { requested: 'cancelled' } ) } )
			)
			.mockResolvedValueOnce(
				state( { migration: migration( { status: 'cancelled' } ) } )
			);
		await render();

		await click( button( 'Cancel copy' ) );
		expect( container.textContent ).toContain( 'Copying… (cancelling…)' );
		expect( container.textContent ).not.toContain(
			'The copy was cancelled'
		);

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/step',
			method: 'POST',
		} );
		expect( container.textContent ).toContain( 'Copy cancelled' );
	} );
} );

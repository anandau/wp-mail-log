import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import type { Migration, OldLogState } from '../oldLog/api';
import { OldLogApp, wizardStep } from '../oldLog/OldLogApp';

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

const ABSENT: OldLogState = {
	old_log: null,
	csv_url: null,
	migration: null,
	cleanup_pending: false,
	old_log_absent: true,
};

function current(): string {
	return container.querySelector( '[aria-current=step]' )?.textContent ?? '';
}

function heading(): string {
	return container.querySelector( 'h2' )?.textContent ?? '';
}

describe( 'wizardStep (D48)', () => {
	it( 'comes from the site state first', () => {
		expect( wizardStep( state(), null, false ) ).toBe( 1 );
		const running = state( { migration: migration() } );
		expect( wizardStep( running, 'review', false ) ).toBe( 2 );
		expect(
			wizardStep(
				state( { migration: migration( { status: 'paused' } ) } ),
				'cleanup',
				false
			)
		).toBe( 2 );
		expect(
			wizardStep(
				state( { migration: migration( { status: 'done' } ) } ),
				null,
				false
			)
		).toBe( 3 );
		expect(
			wizardStep(
				state( { migration: migration( { status: 'cancelled' } ) } ),
				null,
				false
			)
		).toBe( 3 );
		expect(
			wizardStep(
				state( { old_log: numbers( { not_copied: 0 } ) } ),
				null,
				false
			)
		).toBe( 3 );
		// Nothing left to migrate: "migrate" cannot open the choices.
		expect(
			wizardStep(
				state( { old_log: numbers( { not_copied: 0 } ) } ),
				'migrate',
				false
			)
		).toBe( 3 );
		expect(
			wizardStep( { ...ABSENT, cleanup_pending: true }, null, false )
		).toBe( 3 );
		// An unfinished delete wins over a paused migration (review F1).
		expect(
			wizardStep(
				{
					...ABSENT,
					cleanup_pending: true,
					migration: migration( { status: 'paused' } ),
				},
				null,
				false
			)
		).toBe( 3 );
		expect( wizardStep( ABSENT, null, false ) ).toBe( 4 );
		expect(
			wizardStep( { ...ABSENT, old_log_absent: false }, null, false )
		).toBe( 1 );
	} );

	it( 'lets the administrator choose only where the state allows', () => {
		expect( wizardStep( state(), 'migrate', false ) ).toBe( 2 );
		expect( wizardStep( state(), 'cleanup', false ) ).toBe( 3 );
		const done = state( { migration: migration( { status: 'done' } ) } );
		expect( wizardStep( done, 'migrate', false ) ).toBe( 2 );
		expect( wizardStep( done, 'review', false ) ).toBe( 1 );
	} );
} );

describe( 'OldLogApp', () => {
	it( 'opens on Review with the numbers, the choices and the CSV link', async () => {
		mockApi.mockResolvedValueOnce( state() );
		await render();

		expect( calls() ).toEqual( [ { path: '/wml/v2/old-log/overview' } ] );
		expect( container.querySelector( 'h1' )?.textContent ).toBe(
			'Migrate the old table'
		);
		expect( current() ).toContain( 'Review' );
		expect( heading() ).toBe( 'Step 1 of 4: Review the old table' );
		const text = container.textContent ?? '';
		expect( text ).toContain( 'Emails in the old table120' );
		expect( text ).toContain( 'From the last 30 days40' );
		expect( text ).toContain( 'From the last 7 days5' );
		expect( text ).toContain( 'Oldest email2024-01-02 13:30:00' );
		expect( text ).toContain( 'Approximate size2.0 MB' );
		expect( text ).toContain( 'Not in the new table yet120' );
		expect( text ).toContain( 'Counted 2026-12-20 12:00:00 UTC.' );
		expect(
			button( 'Download the old table as CSV' ).getAttribute( 'href' )
		).toContain( 'action=wml_old_log_csv' );
		expect( button( 'Migrate to the new table' ) ).toBeTruthy();
		expect( button( "I don't need them" ) ).toBeTruthy();
		expect( container.querySelector( 'input[type=radio]' ) ).toBeNull();
		expect( text ).not.toContain( 'large old table' );
		expect( text ).not.toContain( 'old log' );
	} );

	it( 'warns on Review and on Migrate when the old table is large', async () => {
		mockApi.mockResolvedValueOnce(
			state( {
				old_log: numbers( {
					total: 25000,
					last_30: 900,
					not_copied: 25000,
				} ),
			} )
		);
		await render();
		expect( container.textContent ).toContain(
			'This is a large old table.'
		);

		await click( button( 'Migrate to the new table' ) );
		expect( heading() ).toBe(
			'Step 2 of 4: Migrate emails to the new table'
		);
		const labels = [
			...container.querySelectorAll( 'input[type=radio]' ),
		].map( ( input ) => input.parentElement?.textContent );
		expect( labels ).toEqual( [
			'All emails (25,000)',
			'The last 30 days (900)',
			'The last 7 days (5)',
		] );
		expect( container.textContent ).toContain(
			'25,000 emails is a large migration and may take a while.'
		);
		await click(
			container.querySelectorAll< HTMLInputElement >(
				'input[type=radio]'
			)[ 1 ] as HTMLInputElement
		);
		expect( container.textContent ).not.toContain( 'may take a while' );

		await click( button( 'Back' ) );
		expect( heading() ).toBe( 'Step 1 of 4: Review the old table' );
	} );

	it( 'migrates the chosen scope, steps until done, and reports only migrated and skipped', async () => {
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
						copied: 37,
						already_copied: 2,
						skipped: { copy_failed: 0, unreadable_date: 1 },
						handled: 40,
						in_scope: 40,
						complete: true,
					} ),
				} )
			);
		await render();
		await click( button( 'Migrate to the new table' ) );
		await click(
			container.querySelectorAll< HTMLInputElement >(
				'input[type=radio]'
			)[ 1 ] as HTMLInputElement
		);

		await click( button( 'Start migration' ) );
		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/migration',
			method: 'POST',
			data: { scope: '30' },
		} );
		expect( current() ).toContain( 'Migrate' );
		expect( container.textContent ).toContain( 'Migrating…' );
		expect( container.querySelector( 'progress' ) ).not.toBeNull();

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/step',
			method: 'POST',
		} );
		expect( container.textContent ).toContain(
			'20 of 40 emails dealt with. 20 migrated.'
		);

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( current() ).toContain( 'Clean up' );
		expect( heading() ).toBe( 'Step 3 of 4: Migration finished' );
		const text = container.textContent ?? '';
		// Emails the new table already had count as migrated (D48).
		expect( text ).toContain( '39 emails migrated, 1 skipped.' );
		expect( text ).not.toContain( 'already in the new' );
		expect( text ).toContain(
			'0 could not be written, 1 have no readable date'
		);
		expect( text ).toContain( '80 emails are only in the old table.' );
		expect( button( 'Migrate more' ) ).toBeTruthy();
		expect( button( 'Delete old table' ) ).toBeTruthy();
		expect( button( 'Keep it for now' ).getAttribute( 'href' ) ).toBe(
			'https://site.example.test/wp-admin/admin.php?page=wp-mail-log'
		);
		await act( async () => {
			jest.advanceTimersByTime( 1000 );
		} );
		expect( calls() ).toHaveLength( 4 );

		await click( button( 'Migrate more' ) );
		expect( heading() ).toBe(
			'Step 2 of 4: Migrate emails to the new table'
		);
		expect( container.querySelector( 'input[type=radio]' ) ).not.toBeNull();
	} );

	it( 'a clean finish says only how many were migrated', async () => {
		mockApi.mockResolvedValueOnce(
			state( {
				old_log: numbers( { not_copied: 0 } ),
				migration: migration( {
					status: 'done',
					copied: 410,
					handled: 410,
					in_scope: 410,
					complete: true,
				} ),
			} )
		);
		await render();

		expect( heading() ).toBe( 'Step 3 of 4: Migration finished' );
		expect( container.textContent ).toContain( '410 emails migrated.' );
		expect( container.textContent ).not.toContain( 'skipped' );
		expect( () => button( 'Migrate more' ) ).toThrow();
	} );

	it( 'opens on Clean up when everything is already in the new table', async () => {
		mockApi.mockResolvedValueOnce(
			state( { old_log: numbers( { not_copied: 0 } ) } )
		);
		await render();

		expect( heading() ).toBe(
			'Step 3 of 4: Everything is already in the new table'
		);
		expect( container.textContent ).toContain(
			'All 120 emails from the old table are in the new table, so you no longer need the old table.'
		);
		expect( container.querySelector( 'input[type=radio]' ) ).toBeNull();
		expect( () => button( 'Migrate to the new table' ) ).toThrow();
	} );

	it( 'says when the old table is empty', async () => {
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
			'The old table is empty, so you no longer need it.'
		);
	} );

	it( 'reopens a paused migration on Migrate, and pauses, resumes and cancels', async () => {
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
					old_log: numbers( { not_copied: 117 } ),
					migration: migration( {
						status: 'cancelled',
						copied: 3,
						handled: 3,
					} ),
				} )
			);
		await render();
		expect( current() ).toContain( 'Migrate' );
		expect( container.textContent ).toContain( 'Paused.' );
		// Delete is offered on Clean up, after the migration stops.
		expect( () => button( 'Delete old table' ) ).toThrow();

		await click( button( 'Resume' ) );
		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/migration/resume',
			method: 'POST',
		} );
		await click( button( 'Pause' ) );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/pause',
			method: 'POST',
		} );
		await click( button( 'Cancel migration' ) );
		expect( calls()[ 3 ] ).toEqual( {
			path: '/wml/v2/migration/cancel',
			method: 'POST',
		} );
		expect( heading() ).toBe( 'Step 3 of 4: Migration cancelled' );
		expect( container.textContent ).toContain(
			'The migration was cancelled. Emails already migrated stay in the new table. 3 emails migrated.'
		);
		expect( button( 'Migrate more' ) ).toBeTruthy();
	} );

	it( '"I don\'t need them" goes to Clean up, and deletes only after the warning is confirmed', async () => {
		mockApi
			.mockResolvedValueOnce( state() )
			.mockResolvedValueOnce( ABSENT );
		await render();

		await click( button( "I don't need them" ) );
		expect( heading() ).toBe( 'Step 3 of 4: Clean up' );
		expect( container.textContent ).toContain(
			'You chose not to migrate.'
		);
		expect( button( 'Back to migration' ) ).toBeTruthy();

		await click( button( 'Delete old table' ) );
		const dialog = document.querySelector( '[role=dialog]' );
		expect( dialog?.textContent ).toContain( 'Delete the old table?' );
		expect( dialog?.textContent ).toContain(
			'This permanently deletes the old table and its 120 emails from version 1.1.6. You will not be able to go back to version 1.1.6 with them. Emails already migrated stay in the new table. Take a backup first if you are unsure.'
		);
		const confirm = [
			...( dialog?.querySelectorAll( 'button' ) ?? [] ),
		].find( ( element ) => element.textContent === 'Delete old table' );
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
		expect( heading() ).toBe( 'Step 4 of 4: Done' );
		expect( container.textContent ).toContain(
			'The old table was deleted. Every email is logged in the new table.'
		);
		expect( button( 'Go to Email Logs' ).getAttribute( 'href' ) ).toContain(
			'page=wp-mail-log'
		);
	} );

	it( 'shows a refusal and stays on Clean up', async () => {
		mockApi
			.mockResolvedValueOnce(
				state( { old_log: numbers( { not_copied: 0 } ) } )
			)
			.mockRejectedValueOnce( {
				code: 'wml_drop_failed',
				message:
					'The old table could not be deleted. The database user may not be allowed to drop tables. Nothing was changed.',
			} );
		await render();
		await click( button( 'Delete old table' ) );
		await click(
			document.querySelector(
				'[role=dialog] input[type=checkbox]'
			) as HTMLInputElement
		);
		await click(
			[ ...document.querySelectorAll( '[role=dialog] button' ) ].find(
				( element ) => element.textContent === 'Delete old table'
			) as HTMLButtonElement
		);

		expect( container.textContent ).toContain( 'Nothing was changed.' );
		expect( current() ).toContain( 'Clean up' );
	} );

	it( 'offers to finish an unfinished delete', async () => {
		mockApi
			.mockResolvedValueOnce( { ...ABSENT, cleanup_pending: true } )
			.mockResolvedValueOnce( ABSENT );
		await render();

		expect( current() ).toContain( 'Clean up' );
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
			'The old table was deleted.'
		);
	} );

	it( 'offers to finish a delete left unfinished with a paused migration', async () => {
		mockApi
			.mockResolvedValueOnce( {
				...ABSENT,
				cleanup_pending: true,
				migration: migration( { status: 'paused' } ),
			} )
			.mockResolvedValueOnce( ABSENT );
		await render();

		expect( current() ).toContain( 'Clean up' );
		expect( () => button( 'Resume' ) ).toThrow();
		await click( button( 'Finish deleting' ) );

		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/old-log',
			method: 'DELETE',
			data: { confirm: true },
		} );
		expect( heading() ).toBe( 'Step 4 of 4: Done' );
		expect( container.textContent ).toContain(
			'The old table was deleted. Every email is logged in the new table.'
		);
	} );

	it( 'shows Done when there is no old table', async () => {
		mockApi.mockResolvedValueOnce( ABSENT );
		await render();

		expect( heading() ).toBe( 'Step 4 of 4: Done' );
		expect( container.textContent ).toContain(
			'There is no old table on this site.'
		);
		expect( container.querySelector( 'input[type=radio]' ) ).toBeNull();
	} );

	it( 'says when the old table cannot be read, and retries', async () => {
		mockApi
			.mockResolvedValueOnce( { ...ABSENT, old_log_absent: false } )
			.mockResolvedValueOnce( state() );
		await render();

		expect( container.textContent ).toContain(
			'The old table could not be read. Nothing was changed.'
		);
		expect( container.textContent ).not.toContain( 'There is no old' );
		await click( button( 'Try again' ) );

		expect( calls()[ 1 ] ).toEqual( {
			path: '/wml/v2/old-log/overview?fresh=1',
		} );
		expect( container.textContent ).toContain(
			'Not in the new table yet120'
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
		expect( container.textContent ).toContain( 'Paused. (resuming…)' );

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( calls() ).toHaveLength( 2 ); // Not the fast migration loop.

		await act( async () => {
			jest.advanceTimersByTime( 1700 );
		} );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/step',
			method: 'POST',
		} );
		expect( container.textContent ).toContain( 'Migrating…' );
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

		await click( button( 'Cancel migration' ) );
		expect( container.textContent ).toContain( 'Migrating… (cancelling…)' );
		expect( heading() ).toBe(
			'Step 2 of 4: Migrate emails to the new table'
		);

		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( calls()[ 2 ] ).toEqual( {
			path: '/wml/v2/migration/step',
			method: 'POST',
		} );
		expect( heading() ).toBe( 'Step 3 of 4: Migration cancelled' );
	} );
} );

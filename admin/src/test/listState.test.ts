import {
	EMPTY_FILTERS,
	chips,
	fromUrl,
	panelOf,
	rangeDates,
	toUrl,
	withoutChip,
	type ListFilters,
	type RangeKey,
} from '../listState';

const range = ( key: RangeKey, today: string ) =>
	rangeDates( { range: key, startDate: '', endDate: '' }, today );

afterEach( () => {
	delete window.wmlAdmin;
} );

describe( 'date presets (D45)', () => {
	it( 'resolves every 1.1.6 preset from the site date', () => {
		window.wmlAdmin = { restRoot: '', nonce: '', weekStart: 1 };
		const today = '2026-12-21'; // A Monday.
		expect( range( 'any', today ) ).toEqual( { start: '', end: '' } );
		expect( range( 'today', today ) ).toEqual( {
			start: '2026-12-21',
			end: '2026-12-21',
		} );
		expect( range( 'yesterday', today ) ).toEqual( {
			start: '2026-12-20',
			end: '2026-12-20',
		} );
		expect( range( 'last7', today ).start ).toBe( '2026-12-15' );
		expect( range( 'this_week', today ).start ).toBe( '2026-12-21' );
		expect( range( 'last_week', today ) ).toEqual( {
			start: '2026-12-14',
			end: '2026-12-20',
		} );
		expect( range( 'last30', today ).start ).toBe( '2026-11-22' );
		expect( range( 'this_month', today ).start ).toBe( '2026-12-01' );
		expect( range( 'last_month', today ) ).toEqual( {
			start: '2026-11-01',
			end: '2026-11-30',
		} );
		expect( range( 'this_quarter', today ).start ).toBe( '2026-10-01' );
		expect( range( 'last_quarter', today ) ).toEqual( {
			start: '2026-07-01',
			end: '2026-09-30',
		} );
		expect( range( 'this_year', today ).start ).toBe( '2026-01-01' );
		expect( range( 'last_year', today ) ).toEqual( {
			start: '2025-01-01',
			end: '2025-12-31',
		} );
	} );

	it( 'follows the site week start and crosses year and leap boundaries', () => {
		window.wmlAdmin = { restRoot: '', nonce: '', weekStart: 0 };
		expect( range( 'this_week', '2026-12-21' ).start ).toBe( '2026-12-20' );
		expect( range( 'last_month', '2027-01-15' ) ).toEqual( {
			start: '2026-12-01',
			end: '2026-12-31',
		} );
		expect( range( 'last_quarter', '2027-02-10' ) ).toEqual( {
			start: '2026-10-01',
			end: '2026-12-31',
		} );
		expect( range( 'last_month', '2028-03-05' ).end ).toBe( '2028-02-29' );
	} );
} );

describe( 'chips and the page address (D45)', () => {
	const filters: ListFilters = {
		...EMPTY_FILTERS,
		search: 'order',
		status: 'failed',
		range: 'custom',
		startDate: '2026-12-01',
		endDate: '',
		conditions: [
			{ key: 'subject', operator: 'LIKE', value: 'Invoice' },
			{ key: 'to_email', operator: 'NOT LIKE', value: 'a|b' },
		],
		relation: 'OR',
		withFailure: true,
	};

	it( 'lists one chip per filter and removes each on its own', () => {
		expect( chips( filters ).map( ( chip ) => chip.label ) ).toEqual( [
			'Search: “order”',
			'Dates: 2026-12-01 – …',
			'Subject contains “Invoice”',
			'OR To does not contain “a|b”',
			'From requests with a mail failure',
		] );
		const left = withoutChip( filters, 'condition-0' );
		expect( left.conditions ).toEqual( [ filters.conditions[ 1 ] ] );
		expect( withoutChip( filters, 'range' ).range ).toBe( 'any' );
	} );

	it( 'round-trips through the page address and keeps other arguments', () => {
		const url = toUrl(
			'https://site.example.test/wp-admin/admin.php?page=wp-mail-log&wml_status=old',
			filters
		);
		const parsed = new URL( url );
		expect( parsed.searchParams.get( 'page' ) ).toBe( 'wp-mail-log' );
		expect( fromUrl( parsed.search ) ).toEqual( filters );
	} );

	it( 'ignores invalid values in the address', () => {
		expect(
			fromUrl(
				'?wml_status=bounced&wml_range=forever&wml_from=21-12-2026&wml_cond=body%7CLIKE%7Cx&wml_cond=subject%7CREGEXP%7Cx'
			)
		).toEqual( EMPTY_FILTERS );
	} );

	it( 'panelOf keeps only the panel fields (F1)', () => {
		const full: ListFilters = {
			...EMPTY_FILTERS,
			search: 'order',
			status: 'failed',
			requestId: 'abc',
			range: 'last7',
		};
		expect( panelOf( full ) ).toEqual( {
			range: 'last7',
			startDate: '',
			endDate: '',
			conditions: [],
			relation: 'AND',
			withFailure: false,
		} );
	} );
} );

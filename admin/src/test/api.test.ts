import { listArgs, previewUrl, type ListQuery } from '../api';

const base: ListQuery = {
	page: 2,
	perPage: 50,
	startDate: '',
	endDate: '',
	conditions: [],
	relation: 'AND',
};

describe( 'listArgs', () => {
	it( 'sends only paging when nothing is filtered', () => {
		expect( listArgs( base ) ).toEqual( { page: 2, per_page: 50 } );
	} );

	it( 'sends dates and non-blank conditions with their relation', () => {
		expect(
			listArgs( {
				...base,
				startDate: '2026-12-01',
				endDate: '2026-12-19',
				relation: 'OR',
				conditions: [
					{ key: 'subject', operator: 'LIKE', value: 'Invoice' },
					{ key: 'to_email', operator: '=', value: '   ' },
					{ key: 'message', operator: 'NOT LIKE', value: 'x' },
				],
			} )
		).toEqual( {
			page: 2,
			per_page: 50,
			start_date: '2026-12-01',
			end_date: '2026-12-19',
			relation: 'OR',
			filter: [
				{ key: 'subject', operator: 'LIKE', value: 'Invoice' },
				{ key: 'message', operator: 'NOT LIKE', value: 'x' },
			],
		} );
	} );
} );

describe( 'previewUrl', () => {
	const config = {
		restRoot: 'https://site.example.test/wp-json/wml/v2/',
		nonce: 'abc123',
	};

	it( 'points new emails and old entries at their preview routes with the nonce', () => {
		expect( previewUrl( { type: 'email', id: 7 }, config ) ).toBe(
			'https://site.example.test/wp-json/wml/v2/logs/7/preview?_wpnonce=abc123'
		);
		expect( previewUrl( { type: 'old', id: 3 }, config ) ).toBe(
			'https://site.example.test/wp-json/wml/v2/old-log/3/preview?_wpnonce=abc123'
		);
	} );

	it( 'works without pretty permalinks', () => {
		expect(
			previewUrl(
				{ type: 'email', id: 7 },
				{
					restRoot: 'https://site.example.test/?rest_route=/wml/v2/',
					nonce: 'n',
				}
			)
		).toBe(
			'https://site.example.test/?rest_route=%2Fwml%2Fv2%2Flogs%2F7%2Fpreview&_wpnonce=n'
		);
	} );

	it( 'is null without the admin config', () => {
		expect( previewUrl( { type: 'email', id: 7 }, undefined ) ).toBeNull();
	} );
} );

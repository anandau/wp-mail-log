import {
	failureLabel,
	omissionLabel,
	rowContext,
	rowSource,
	rowStatus,
} from '../status';
import { oldRow, summary } from '../testing/fixtures';

describe( 'rowStatus', () => {
	it( 'never claims delivery for a logged email', () => {
		const status = rowStatus( summary() );
		expect( status.label ).toBe( 'Logged' );
		expect( status.detail ).toContain( 'Delivery is not confirmed' );
	} );

	it( 'labels an email Failed only from the server’s failed mark (D38)', () => {
		const status = rowStatus(
			summary( {
				failed: {
					code: 'phpmailer_0',
					date_gmt: '2026-12-19 10:00:01',
				},
			} )
		);
		expect( status.label ).toBe( 'Failed' );
		expect( status.tone ).toBe( 'error' );
		expect( status.detail ).toContain( 'phpmailer_0' );
	} );

	it( 'marks a request failure without blaming the email', () => {
		const status = rowStatus(
			summary( { request_failures: { failures: 1, emails: 3 } } )
		);
		expect( status.label ).toBe( 'Failure in request' );
		expect( status.detail ).toContain( 'cannot be tied to this email' );
	} );

	it( 'shows old-log rows as Not tracked (D35)', () => {
		expect( rowStatus( oldRow() ).label ).toBe( 'Not tracked' );
	} );
} );

describe( 'rowSource and rowContext', () => {
	it( 'describes the captured source and context', () => {
		expect( rowSource( summary() ) ).toBe( 'Plugin: shop' );
		expect(
			rowSource(
				summary( {
					source: {
						type: 'theme',
						slug: 'twenty',
						confidence: 'high',
					},
				} )
			)
		).toBe( 'Theme: twenty' );
		expect(
			rowSource(
				summary( {
					source: {
						type: 'mu-plugin',
						slug: 'loader.php',
						confidence: 'high',
					},
				} )
			)
		).toBe( 'Must-use plugin: loader.php' );
		expect(
			rowSource(
				summary( {
					source: { type: 'core', slug: null, confidence: 'low' },
				} )
			)
		).toBe( 'WordPress core' );
		expect(
			rowSource(
				summary( {
					source: { type: 'unknown', slug: null, confidence: 'none' },
				} )
			)
		).toBe( 'Unknown' );
		expect( rowContext( summary( { context: 'cron' } ) ) ).toBe(
			'Scheduled task (cron)'
		);
	} );

	it( 'shows Not tracked for old-log rows', () => {
		expect( rowSource( oldRow() ) ).toBe( 'Not tracked' );
		expect( rowContext( oldRow() ) ).toBe( 'Not tracked' );
	} );
} );

describe( 'failureLabel and omissionLabel', () => {
	it( 'names every stored code and falls back for unknown ones', () => {
		expect( failureLabel( 'phpmailer_2' ) ).toBe(
			'Critical mail library error'
		);
		expect( failureLabel( 'wp_mail_failed' ) ).toBe(
			'WordPress mail failure'
		);
		expect( failureLabel( 'something_new' ) ).toBe(
			'Mail failure reported by another plugin'
		);
		expect( omissionLabel( 'insert_failed' ) ).toBe(
			'the database refused the record'
		);
		expect( omissionLabel( 'unknown' ) ).toBe(
			'an unexpected error while recording'
		);
	} );
} );

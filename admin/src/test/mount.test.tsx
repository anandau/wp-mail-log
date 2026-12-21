import { act } from 'react';

import apiFetch from '@wordpress/api-fetch';

import {
	mount,
	OLD_LOG_ROOT_ID,
	ROOT_ELEMENT_ID,
	SETTINGS_ROOT_ID,
} from '../index';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => new Promise( () => undefined ) ),
} ) );

declare global {
	// eslint-disable-next-line no-var
	var IS_REACT_ACT_ENVIRONMENT: boolean | undefined;
}

describe( 'mount', () => {
	beforeAll( () => {
		globalThis.IS_REACT_ACT_ENVIRONMENT = true;
	} );

	afterEach( () => {
		document.getElementById( ROOT_ELEMENT_ID )?.remove();
		document.getElementById( OLD_LOG_ROOT_ID )?.remove();
		document.getElementById( SETTINGS_ROOT_ID )?.remove();
	} );

	it( 'does nothing when the admin root element is absent', () => {
		expect( mount( document ) ).toBe( false );
		expect( document.querySelector( '.wml-admin' ) ).toBeNull();
	} );

	it( 'renders the app into the admin root element', async () => {
		const container = document.createElement( 'div' );
		container.id = ROOT_ELEMENT_ID;
		document.body.appendChild( container );

		let mounted = false;
		await act( async () => {
			mounted = mount( document );
		} );

		expect( mounted ).toBe( true );
		expect( container.querySelector( 'h1' )?.textContent ).toBe(
			'Email Logs'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wml/v2/logs?page=1&per_page=20',
		} );
	} );

	it( 'renders the old-log screen into its root element', async () => {
		const container = document.createElement( 'div' );
		container.id = OLD_LOG_ROOT_ID;
		document.body.appendChild( container );

		let mounted = false;
		await act( async () => {
			mounted = mount( document );
		} );

		expect( mounted ).toBe( true );
		expect( container.querySelector( 'h1' )?.textContent ).toBe(
			'Migrate the old table'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wml/v2/old-log/overview',
		} );
	} );

	it( 'renders Settings into its root element', async () => {
		const container = document.createElement( 'div' );
		container.id = SETTINGS_ROOT_ID;
		document.body.appendChild( container );

		let mounted = false;
		await act( async () => {
			mounted = mount( document );
		} );

		expect( mounted ).toBe( true );
		expect( container.querySelector( 'h1' )?.textContent ).toBe(
			'Settings'
		);
	} );
} );

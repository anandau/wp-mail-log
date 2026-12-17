import { act } from 'react';

import { mount, ROOT_ELEMENT_ID } from '../index';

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
			'WP Mail Log'
		);
		expect( container.textContent ).toContain( 'not active yet' );
	} );
} );

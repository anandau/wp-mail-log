import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { SettingsApp } from '../settings/SettingsApp';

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

async function render() {
	await act( async () => {
		root.render( <SettingsApp /> );
	} );
}

function field( label: string ): HTMLInputElement | HTMLTextAreaElement {
	const found = [ ...container.querySelectorAll( 'label' ) ].find(
		( element ) => element.textContent === label
	);
	const input = found
		? container.querySelector< HTMLInputElement | HTMLTextAreaElement >(
				`#${ found.htmlFor }`
		  )
		: null;
	if ( ! input ) {
		throw new Error( `No field "${ label }"` );
	}
	return input;
}

async function type(
	input: HTMLInputElement | HTMLTextAreaElement,
	text: string
) {
	await act( async () => {
		const proto =
			input instanceof HTMLTextAreaElement
				? HTMLTextAreaElement.prototype
				: HTMLInputElement.prototype;
		Object.getOwnPropertyDescriptor( proto, 'value' )?.set?.call(
			input,
			text
		);
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
}

function sendButton(): HTMLButtonElement {
	const found = [ ...container.querySelectorAll( 'button' ) ].find(
		( element ) => element.textContent === 'Send test email'
	);
	if ( ! found ) {
		throw new Error( 'No send button' );
	}
	return found;
}

async function send() {
	await act( async () => {
		sendButton().click();
	} );
}

beforeAll( () => {
	globalThis.IS_REACT_ACT_ENVIRONMENT = true;
} );

beforeEach( () => {
	mockApi.mockReset();
	window.wmlAdmin = {
		restRoot: 'https://site.example.test/wp-json/wml/v2/',
		nonce: 'n1',
		logUrl: 'https://site.example.test/wp-admin/admin.php?page=wp-mail-log',
		userEmail: 'admin@example.test',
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

describe( 'SettingsApp: test email (Phase 2, D57)', () => {
	it( 'starts with the administrator’s address and sends the form', async () => {
		mockApi.mockResolvedValueOnce( {
			sent: true,
			email_id: 42,
			error: null,
		} );
		await render();

		expect( container.querySelector( 'h1' )?.textContent ).toBe(
			'Settings'
		);
		expect( field( 'Send to' ).value ).toBe( 'admin@example.test' );

		await type( field( 'Send to' ), ' desk@example.test ' );
		await type( field( 'Subject (optional)' ), 'Hello' );
		await type( field( 'Message (optional)' ), 'Line one' );
		await send();

		expect( mockApi ).toHaveBeenCalledWith( {
			path: '/wml/v2/test-email',
			method: 'POST',
			data: {
				to: 'desk@example.test',
				subject: 'Hello',
				message: 'Line one',
			},
		} );
		const notice = container.querySelector( '.components-notice' );
		expect( notice?.classList.contains( 'is-success' ) ).toBe( true );
		expect( notice?.textContent ).toContain(
			'WordPress handed the test email to the mail system for desk@example.test.'
		);
		expect( notice?.textContent ).toContain(
			'this does not confirm delivery'
		);
		expect( notice?.querySelector( 'a' )?.getAttribute( 'href' ) ).toBe(
			'https://site.example.test/wp-admin/admin.php?page=wp-mail-log&wml_email=42'
		);
		expect( notice?.querySelector( 'a' )?.textContent ).toBe(
			'View this email in Email Logs'
		);
	} );

	it( 'shows the error WordPress reported', async () => {
		mockApi.mockResolvedValueOnce( {
			sent: false,
			email_id: 43,
			error: {
				code: 'wp_mail_failed',
				message: 'SMTP Error: Could not connect to SMTP host.',
			},
		} );
		await render();
		await send();

		const notice = container.querySelector( '.components-notice' );
		expect( notice?.classList.contains( 'is-error' ) ).toBe( true );
		expect( notice?.textContent ).toContain(
			'WordPress could not send the test email.'
		);
		expect( notice?.textContent ).toContain(
			'Reported error (wp_mail_failed): SMTP Error: Could not connect to SMTP host.'
		);
	} );

	it( 'says so when the test was not logged as one', async () => {
		mockApi.mockResolvedValueOnce( {
			sent: true,
			email_id: null,
			error: null,
		} );
		await render();
		await send();

		const notice = container.querySelector( '.components-notice' );
		expect( notice?.querySelector( 'a' ) ).toBeNull();
		expect( notice?.textContent ).toContain(
			'This test was not logged as a test email, so it has no Test mark in Email Logs.'
		);
	} );

	it( 'shows a refusal, such as the rate limit', async () => {
		mockApi.mockRejectedValueOnce( {
			code: 'wml_test_rate_limited',
			message: 'Too many test emails. Wait a minute and try again.',
		} );
		await render();
		await send();

		expect( container.textContent ).toContain(
			'Too many test emails. Wait a minute and try again.'
		);
	} );

	it( 'cannot send without an address', async () => {
		await render();
		await type( field( 'Send to' ), '  ' );

		expect( sendButton().getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		await send();
		expect( mockApi ).not.toHaveBeenCalled();
	} );
} );

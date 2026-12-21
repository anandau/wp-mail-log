import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { SettingsApp } from '../settings/SettingsApp';

const mockApi = jest.fn();
// The clean-up section's routes, kept apart so test-email tests see only their own calls.
const mockSettings = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: ( options: { path: string } ) =>
		options.path.startsWith( '/wml/v2/settings' )
			? mockSettings( options )
			: mockApi( options ),
} ) );

const OFF = {
	retention_days: 0,
	retention_choices: [ 7, 14, 30, 60, 90, 180, 365 ],
	retention_max: 3650,
	last_run: null,
	next_run: null,
	log_content: true,
	privacy_rules: [],
	privacy_limits: { rules: 50, value: 200 },
};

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
	mockSettings.mockReset();
	mockSettings.mockResolvedValue( OFF );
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

describe( 'SettingsApp: automatic clean-up (Phase 2, D52)', () => {
	function button( label: string ): HTMLButtonElement {
		const found = [ ...document.querySelectorAll( 'button' ) ].find(
			( element ) => element.textContent === label
		);
		if ( ! found ) {
			throw new Error( `No button "${ label }"` );
		}
		return found;
	}

	function retention(): HTMLSelectElement {
		const found = container.querySelector< HTMLSelectElement >(
			'.wml-retention-form select'
		);
		if ( ! found ) {
			throw new Error( 'No retention select' );
		}
		return found;
	}

	async function choose( value: string ) {
		const select = retention();
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				HTMLSelectElement.prototype,
				'value'
			)?.set?.call( select, value );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	async function click( element: HTMLElement ) {
		await act( async () => {
			element.click();
		} );
	}

	it( 'is off until an administrator turns it on', async () => {
		await render();

		expect( retention().value ).toBe( '0' );
		expect( container.textContent ).toContain(
			'Automatic clean-up is off. Emails are kept until you delete them.'
		);
		expect( button( 'Save' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
	} );

	it( 'shows how many emails would go and saves only after confirmation', async () => {
		await render();
		mockSettings.mockResolvedValueOnce( { count: 1234 } );
		await choose( '30' );
		await click( button( 'Save' ) );

		expect( mockSettings ).toHaveBeenLastCalledWith( {
			path: '/wml/v2/settings/retention-preview?days=30',
		} );
		const dialog = document.querySelector( '[role="dialog"]' );
		expect( dialog?.textContent ).toContain(
			'1,234 emails are older than 30 days and will be deleted at the next clean-up.'
		);
		expect( dialog?.textContent ).toContain(
			'Deleted emails cannot be recovered.'
		);

		mockSettings.mockResolvedValueOnce( {
			...OFF,
			retention_days: 30,
			next_run: 'December 23, 2026 9:00 am',
		} );
		await click( button( 'Turn on clean-up' ) );

		expect( mockSettings ).toHaveBeenLastCalledWith( {
			path: '/wml/v2/settings',
			method: 'POST',
			data: { retention_days: 30 },
		} );
		expect( document.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( container.textContent ).toContain( 'Saved.' );
		expect( container.textContent ).toContain(
			'Next clean-up: December 23, 2026 9:00 am.'
		);
	} );

	it( 'saves nothing when the confirmation is cancelled', async () => {
		await render();
		mockSettings.mockResolvedValueOnce( { count: 0 } );
		await choose( '7' );
		await click( button( 'Save' ) );

		expect(
			document.querySelector( '[role="dialog"]' )?.textContent
		).toContain( 'No emails are older than 7 days yet.' );
		await click( button( 'Cancel' ) );

		expect( document.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect(
			mockSettings.mock.calls.some(
				( [ options ] ) => 'POST' === options.method
			)
		).toBe( false );
	} );

	it( 'turns off, or keeps emails longer, without asking', async () => {
		mockSettings.mockResolvedValueOnce( {
			...OFF,
			retention_days: 30,
			last_run: {
				at: 'December 22, 2026 9:00 am',
				deleted: 12,
				complete: true,
				error: false,
			},
			next_run: 'December 23, 2026 9:00 am',
		} );
		await render();
		expect( container.textContent ).toContain(
			'Last clean-up: December 22, 2026 9:00 am, 12 emails deleted.'
		);

		mockSettings.mockResolvedValueOnce( { ...OFF, retention_days: 90 } );
		await choose( '90' );
		await click( button( 'Save' ) );
		expect( mockSettings ).toHaveBeenLastCalledWith( {
			path: '/wml/v2/settings',
			method: 'POST',
			data: { retention_days: 90 },
		} );

		mockSettings.mockResolvedValueOnce( OFF );
		await choose( '0' );
		await click( button( 'Save' ) );
		expect( mockSettings ).toHaveBeenLastCalledWith( {
			path: '/wml/v2/settings',
			method: 'POST',
			data: { retention_days: 0 },
		} );
		expect( document.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'Automatic clean-up is off.'
		);
	} );

	it( 'accepts a custom number of days within the limit', async () => {
		await render();
		await choose( 'custom' );
		await type( field( 'Number of days' ), '4000' );
		expect( button( 'Save' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);

		await type( field( 'Number of days' ), '400' );
		mockSettings.mockResolvedValueOnce( { count: 5 } );
		await click( button( 'Save' ) );
		expect( mockSettings ).toHaveBeenLastCalledWith( {
			path: '/wml/v2/settings/retention-preview?days=400',
		} );
	} );

	it( 'shows a load error with a retry', async () => {
		mockSettings.mockReset();
		mockSettings.mockResolvedValue( OFF ); // Privacy section.
		mockSettings.mockRejectedValueOnce( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to do that.',
		} );
		await render();
		expect( container.textContent ).toContain(
			'Sorry, you are not allowed to do that.'
		);

		mockSettings.mockResolvedValueOnce( OFF );
		await click( button( 'Try again' ) );
		expect( retention().value ).toBe( '0' );
	} );
} );

describe( 'SettingsApp: privacy rules (Phase 2, D53)', () => {
	function section(): HTMLElement {
		const found = container.querySelector< HTMLElement >( '.wml-privacy' );
		if ( ! found ) {
			throw new Error( 'No privacy section' );
		}
		return found;
	}

	function button( label: string ): HTMLButtonElement {
		const found = [ ...section().querySelectorAll( 'button' ) ].find(
			( element ) => element.textContent === label
		);
		if ( ! found ) {
			throw new Error( `No button "${ label }"` );
		}
		return found;
	}

	function control< T extends HTMLElement >( label: string ): T {
		const found = [ ...section().querySelectorAll( 'label' ) ].find(
			( element ) => element.textContent === label
		);
		const input = found
			? section().querySelector< T >( `#${ found.htmlFor }` )
			: null;
		if ( ! input ) {
			throw new Error( `No control "${ label }"` );
		}
		return input;
	}

	async function pick( label: string, value: string ) {
		const select = control< HTMLSelectElement >( label );
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				HTMLSelectElement.prototype,
				'value'
			)?.set?.call( select, value );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	async function click( element: HTMLElement ) {
		await act( async () => {
			element.click();
		} );
	}

	it( 'logs content and has no rules by default', async () => {
		await render();

		expect(
			control< HTMLInputElement >( 'Log message content' ).checked
		).toBe( true );
		expect( section().textContent ).toContain( 'No rules.' );
		expect(
			button( 'Save privacy settings' ).getAttribute( 'aria-disabled' )
		).toBe( 'true' );
	} );

	it( 'adds rules and saves them with the switch', async () => {
		await render();
		await pick( 'When', 'subject' );
		await type( control< HTMLInputElement >( 'Text' ), ' Password ' );
		await pick( 'Then', 'skip' );
		await click( button( 'Add rule' ) );
		expect( section().textContent ).toContain(
			'Subject contains “Password”'
		);
		await click( control< HTMLInputElement >( 'Log message content' ) );

		mockSettings.mockResolvedValueOnce( {
			...OFF,
			log_content: false,
			privacy_rules: [
				{
					id: 'abc123',
					field: 'subject',
					value: 'Password',
					action: 'skip',
					skipped: 0,
					last_skipped: null,
				},
			],
		} );
		await click( button( 'Save privacy settings' ) );

		expect( mockSettings ).toHaveBeenLastCalledWith( {
			path: '/wml/v2/settings/privacy',
			method: 'POST',
			data: {
				log_content: false,
				rules: [
					{
						id: undefined,
						field: 'subject',
						value: 'Password',
						action: 'skip',
					},
				],
			},
		} );
		expect( section().textContent ).toContain(
			'Saved. The settings apply to emails sent from now on'
		);
		expect( section().textContent ).toContain( 'None' );
	} );

	it( 'shows how many emails a rule kept out, and removes rules', async () => {
		mockSettings.mockResolvedValueOnce( OFF ); // Clean-up section.
		mockSettings.mockResolvedValueOnce( {
			...OFF,
			privacy_rules: [
				{
					id: 'r1',
					field: 'source',
					value: 'shop',
					action: 'skip',
					skipped: 3,
					last_skipped: '2026-12-22 10:00',
				},
				{
					id: 'r2',
					field: 'recipient',
					value: '@example.test',
					action: 'no_content',
					skipped: 0,
					last_skipped: null,
				},
			],
		} );
		await render();
		expect( section().textContent ).toContain( 'Sent by “shop”' );
		expect( section().textContent ).toContain(
			'At least 3 emails; last recorded on 2026-12-22 10:00'
		);
		expect( section().textContent ).toContain( 'Log without content' );

		await click(
			section().querySelector< HTMLButtonElement >(
				'button[aria-label="Remove rule: Sent by “shop”"]'
			) as HTMLButtonElement
		);
		expect( section().textContent ).not.toContain( 'Sent by “shop”' );
		expect(
			button( 'Save privacy settings' ).getAttribute( 'aria-disabled' )
		).toBeNull();
	} );

	it( 'cannot add an empty rule', async () => {
		await render();
		await type(
			control< HTMLInputElement >( 'Plugin or theme folder name' ),
			'   '
		);
		expect( button( 'Add rule' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
	} );
} );

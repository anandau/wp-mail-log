/**
 * The wml/v2 routes of the Settings screen (Phase 2).
 *
 * Every route checks `manage_options` on the server; api-fetch adds the
 * REST nonce.
 */
import apiFetch from '@wordpress/api-fetch';

export const MAX_SUBJECT = 200;
export const MAX_MESSAGE = 2000;

export interface TestEmailResult {
	/** What wp_mail() returned: handed to the mail system, not delivered. */
	sent: boolean;
	/** The logged copy, when capture logged it. */
	email_id: number | null;
	/** The first wp_mail_failed error of the call, when it was not sent. */
	error: { code: string; message: string } | null;
}

export function sendTestEmail( fields: {
	to: string;
	subject: string;
	message: string;
} ): Promise< TestEmailResult > {
	return apiFetch< TestEmailResult >( {
		path: '/wml/v2/test-email',
		method: 'POST',
		data: fields,
	} );
}

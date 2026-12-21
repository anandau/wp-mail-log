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

export interface RetentionRun {
	/** When it ran, in the site's date and time format. */
	at: string;
	deleted: number;
	/** No emails older than the limit remained. */
	complete: boolean;
	/** The email log could not be read or written. */
	error: boolean;
}

export interface Settings {
	/** 0 when automatic clean-up is off. */
	retention_days: number;
	retention_choices: number[];
	retention_max: number;
	last_run: RetentionRun | null;
	/** When the next clean-up is due, in the site's format, or null. */
	next_run: string | null;
}

export function getSettings(): Promise< Settings > {
	return apiFetch< Settings >( { path: '/wml/v2/settings' } );
}

export function saveRetention( days: number ): Promise< Settings > {
	return apiFetch< Settings >( {
		path: '/wml/v2/settings',
		method: 'POST',
		data: { retention_days: days },
	} );
}

/**
 * How many emails a retention would delete now.
 *
 * @param days Number of days.
 */
export function retentionPreview( days: number ): Promise< number > {
	return apiFetch< { count: number } >( {
		path: `/wml/v2/settings/retention-preview?days=${ days }`,
	} ).then( ( result ) => result.count );
}

export type PrivacyField = 'source' | 'recipient' | 'subject';
export type PrivacyAction = 'skip' | 'no_content';

export interface PrivacyRule {
	/** Assigned by the server; absent for a rule not saved yet. */
	id?: string;
	field: PrivacyField;
	value: string;
	action: PrivacyAction;
	/** Emails this rule kept out of the log ("Don't log" only). */
	skipped?: number;
	/** When it last did, in site time, or null. */
	last_skipped?: string | null;
}

export interface PrivacySettings {
	log_content: boolean;
	privacy_rules: PrivacyRule[];
	privacy_limits: { rules: number; value: number };
}

export function savePrivacy(
	logContent: boolean,
	rules: PrivacyRule[]
): Promise< Settings & PrivacySettings > {
	return apiFetch< Settings & PrivacySettings >( {
		path: '/wml/v2/settings/privacy',
		method: 'POST',
		data: {
			log_content: logContent,
			rules: rules.map( ( { id, field, value, action } ) => ( {
				id,
				field,
				value,
				action,
			} ) ),
		},
	} );
}

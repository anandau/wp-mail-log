/**
 * The wml/v2 read API as the admin uses it (checkpoints 1D and 1E).
 *
 * Requests go through the WordPress-provided api-fetch, which adds the REST
 * nonce; every route checks `manage_options` on the server.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

export type FilterKey =
	| 'to_email'
	| 'subject'
	| 'message'
	| 'source'
	| 'status';

/** Values of a Status condition (D65): the badges the list shows. */
export type StatusValue = 'logged' | 'failed' | 'request' | 'old';

/** A source as stored: `core`/`wordpress`, `plugin`/`<folder>`, `unknown`/``. */
export interface Source {
	type: string;
	slug: string;
}
export type FilterOperator = 'LIKE' | 'NOT LIKE' | '=' | '!=';

export interface Condition {
	key: FilterKey;
	operator: FilterOperator;
	value: string;
}

export type ListStatus = 'all' | 'logged' | 'failed' | 'old';

export interface ListQuery {
	page: number;
	perPage: number;
	startDate: string;
	endDate: string;
	conditions: Condition[];
	relation: 'AND' | 'OR';
	withFailure: boolean;
	requestId: string | null;
	search?: string;
	status?: ListStatus;
}

export interface Summary {
	type: 'email' | 'old';
	id: number;
	date_gmt: string | null;
	date: string | null;
	origin: string | null;
	legacy_id: number | null;
	recipients: string[];
	subject: string;
	attachment_count: number;
	/** Attachments deleted from the site or outside uploads (2G); absent from older servers. */
	attachments_unavailable?: number;
	embed_count: number;
	source: {
		type: string | null;
		slug: string | null;
		confidence: string | null;
	} | null;
	context: string | null;
	request_id: string | null;
	intact: boolean;
	/** Why the content was not logged (`privacy`: a privacy rule, 2E), or null. */
	content_not_logged: string | null;
	read_only: boolean;
	failed: { code: string; date_gmt: string } | null;
	request_failures: { failures: number; emails: number } | null;
}

export interface Attachment {
	name: string;
	reference: string | null;
	exists: boolean;
	outside_uploads: boolean;
}

/** One resend or forward, or where an email came from (2F). */
export interface HistoryEntry {
	kind: 'resend' | 'forward' | string;
	user: string;
	date: string;
	/** linked: the other email is in the log; deleted: it was deleted; not_logged: the new email was not logged. */
	state: 'linked' | 'deleted' | 'not_logged';
	id: number | null;
}

export interface Detail extends Summary {
	message: string;
	headers: string[];
	attachments: Attachment[];
	embeds: { cid: string; name: string }[];
	/** Absent from old-table emails and older servers. */
	history?: { replays: HistoryEntry[]; origin: HistoryEntry | null };
}

export interface ListPage {
	items: Summary[];
	total: number;
	total_new: number;
	total_old: number;
	page: number;
	per_page: number;
	/** Whether the old table exists; absent from older servers. */
	old_available?: boolean;
}

export interface AdminConfig {
	restRoot: string;
	nonce: string;
	logUrl?: string;
	oldLogUrl?: string;
	/** Whether the old table existed when the page loaded. */
	hasOldTable?: boolean;
	/** The CSV export address with its nonce (Phase 2, 2C). */
	exportUrl?: string;
	/** The current administrator's address, the test email's default. */
	userEmail?: string;
	today?: string;
	weekStart?: number;
}

declare global {
	interface Window {
		wmlAdmin?: AdminConfig;
	}
}

export const PAGE_SIZES = [ 20, 50, 100 ] as const;
export const MAX_CONDITIONS = 20;

/**
 * The query arguments of a list request. Empty dates and blank conditions
 * are left out, so the server applies no bound for them.
 *
 * @param query The list state.
 */
export function listArgs( query: ListQuery ): Record< string, unknown > {
	const args: Record< string, unknown > = {
		page: query.page,
		per_page: query.perPage,
	};
	if ( query.startDate ) {
		args.start_date = query.startDate;
	}
	if ( query.endDate ) {
		args.end_date = query.endDate;
	}
	const conditions = query.conditions.filter(
		( condition ) => condition.value.trim() !== ''
	);
	if ( query.withFailure ) {
		args.with_failure = true;
	}
	if ( query.requestId ) {
		args.request = query.requestId;
	}
	if ( query.search ) {
		args.search = query.search;
	}
	if ( query.status && query.status !== 'all' ) {
		args.status = query.status;
	}
	if ( conditions.length > 0 ) {
		args.filter = conditions.map( ( condition ) => ( {
			key: condition.key,
			operator: condition.operator,
			value: condition.value,
		} ) );
		args.relation = query.relation;
	}
	return args;
}

/**
 * The CSV export address for the list's current query (Phase 2, 2C): the
 * same search, status and filters, without paging.
 *
 * @param base    The export address with its nonce.
 * @param query   The list's query.
 * @param content Whether to include the message and headers.
 */
export function exportUrl(
	base: string,
	query: ListQuery,
	content: boolean
): string {
	const args = listArgs( query );
	delete args.page;
	delete args.per_page;
	if ( content ) {
		args.content = 1;
	}
	return addQueryArgs( base, args );
}

export function fetchList( query: ListQuery ): Promise< ListPage > {
	return apiFetch< ListPage >( {
		path: addQueryArgs( '/wml/v2/logs', listArgs( query ) ),
	} );
}

function itemPath( item: Pick< Summary, 'type' | 'id' > ): string {
	return item.type === 'old'
		? `/wml/v2/old-log/${ item.id }`
		: `/wml/v2/logs/${ item.id }`;
}

export function fetchDetail(
	item: Pick< Summary, 'type' | 'id' >
): Promise< Detail > {
	return apiFetch< Detail >( { path: itemPath( item ) } );
}

export interface ReplayResult {
	type: 'resend' | 'forward';
	sent: boolean;
}

/**
 * Resends to recipients the administrator confirmed; the server accepts only
 * the email's own recipients, exactly as stored.
 *
 * @param id         Email ID.
 * @param recipients Confirmed recipients.
 */
export function resendEmail(
	id: number,
	recipients: string[]
): Promise< ReplayResult > {
	return apiFetch< ReplayResult >( {
		path: `/wml/v2/logs/${ id }/resend`,
		method: 'POST',
		data: { recipients },
	} );
}

/**
 * Forwards to one address with the chosen attachments of the email's own.
 *
 * @param id          Email ID.
 * @param to          The address.
 * @param attachments Attachment references.
 */
/** Most files one forward can add (D64). */
export const MAX_FORWARD_FILES = 10;

export function forwardEmail(
	id: number,
	to: string,
	attachments: string[],
	files: File[] = []
): Promise< ReplayResult > {
	if ( files.length === 0 ) {
		return apiFetch< ReplayResult >( {
			path: `/wml/v2/logs/${ id }/forward`,
			method: 'POST',
			data: { to, attachments },
		} );
	}
	// Files go as multipart form data; the server keeps them with the log (D64).
	const body = new FormData();
	body.append( 'to', to );
	attachments.forEach( ( reference ) =>
		body.append( 'attachments[]', reference )
	);
	files.forEach( ( file ) => body.append( 'files[]', file, file.name ) );
	return apiFetch< ReplayResult >( {
		path: `/wml/v2/logs/${ id }/forward`,
		method: 'POST',
		body,
	} );
}

/**
 * The address that opens an attachment's file in a new tab (D64): shown when
 * the browser can display it safely, downloaded otherwise.
 *
 * @param email The email, new or from the old table.
 * @param index The attachment's position in the email's list.
 */
export function attachmentUrl(
	email: Pick< Detail, 'id' | 'read_only' >,
	index: number
): string {
	const config = window.wmlAdmin;
	const root = config?.restRoot ?? '/wp-json/wml/v2/';
	return addQueryArgs(
		`${ root }${ email.read_only ? 'old-log' : 'logs' }/${
			email.id
		}/attachments/${ index }`,
		{ _wpnonce: config?.nonce ?? '' }
	);
}

export interface Failure {
	id: number;
	code: string;
	date_gmt: string;
	date: string;
	request_id: string;
	emails: number;
	labelled_id: number | null;
	while_sending: boolean;
}

export interface FailureReport {
	failures: Failure[];
	omissions: Record<
		string,
		{ count: number; last_date_gmt: string | null }
	>;
}

/**
 * The Source filter's choices: installed plugins, must-use plugins and
 * themes, WordPress core, Unknown, and sources of recent emails (D65).
 */
export function fetchSources(): Promise< { sources: Source[] } > {
	return apiFetch< { sources: Source[] } >( {
		path: '/wml/v2/logs/sources',
	} );
}

export function fetchFailures(): Promise< FailureReport > {
	return apiFetch< FailureReport >( { path: '/wml/v2/failures' } );
}

/**
 * Why an email cannot be resent or forwarded, or null when it can. The
 * server checks the same rules again (D27, D34, D35).
 *
 * @param detail The loaded email.
 */
export function replayBlocker( detail: Detail ): string | null {
	if ( detail.read_only ) {
		return 'read_only';
	}
	if ( detail.content_not_logged ) {
		return 'privacy';
	}
	if ( ! detail.intact ) {
		return 'incomplete';
	}
	if ( detail.embeds.length > 0 || detail.embed_count > 0 ) {
		return 'embeds';
	}
	if (
		detail.attachments.some(
			( attachment ) => attachment.outside_uploads || ! attachment.exists
		)
	) {
		return 'attachments';
	}
	return null;
}

export function deleteEmail( id: number ): Promise< unknown > {
	return apiFetch( { path: `/wml/v2/logs/${ id }`, method: 'DELETE' } );
}

/**
 * The URL of the isolated preview document, or null without the admin
 * config. The frame cannot send the nonce header, so it goes in the query.
 *
 * @param item   The email or old entry.
 * @param config REST root and nonce the admin page provides.
 */
export function previewUrl(
	item: Pick< Summary, 'type' | 'id' >,
	config: AdminConfig | undefined = window.wmlAdmin
): string | null {
	if ( ! config ) {
		return null;
	}
	const route =
		item.type === 'old'
			? `old-log/${ item.id }/preview`
			: `logs/${ item.id }/preview`;
	return addQueryArgs( config.restRoot + route, {
		_wpnonce: config.nonce,
	} );
}

/**
 * A readable message from an api-fetch rejection.
 *
 * @param error    The rejection.
 * @param fallback Text when the rejection has no message.
 */
export function errorMessage( error: unknown, fallback: string ): string {
	if (
		error &&
		typeof error === 'object' &&
		'message' in error &&
		typeof ( error as { message: unknown } ).message === 'string'
	) {
		return ( error as { message: string } ).message;
	}
	return fallback;
}

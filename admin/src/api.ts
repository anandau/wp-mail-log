/**
 * The wml/v2 read API as the admin uses it (checkpoints 1D and 1E).
 *
 * Requests go through the WordPress-provided api-fetch, which adds the REST
 * nonce; every route checks `manage_options` on the server.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

export type FilterKey = 'to_email' | 'subject' | 'message';
export type FilterOperator = 'LIKE' | 'NOT LIKE' | '=' | '!=';

export interface Condition {
	key: FilterKey;
	operator: FilterOperator;
	value: string;
}

export interface ListQuery {
	page: number;
	perPage: number;
	startDate: string;
	endDate: string;
	conditions: Condition[];
	relation: 'AND' | 'OR';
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
	embed_count: number;
	source: {
		type: string | null;
		slug: string | null;
		confidence: string | null;
	} | null;
	context: string | null;
	request_id: string | null;
	intact: boolean;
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

export interface Detail extends Summary {
	message: string;
	headers: string[];
	attachments: Attachment[];
	embeds: { cid: string; name: string }[];
}

export interface ListPage {
	items: Summary[];
	total: number;
	total_new: number;
	total_old: number;
	page: number;
	per_page: number;
}

export interface AdminConfig {
	restRoot: string;
	nonce: string;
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

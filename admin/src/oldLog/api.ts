/**
 * The wml/v2 routes of the old-log screen (checkpoint 1G, D36).
 *
 * Every route checks `manage_options` on the server; api-fetch adds the
 * REST nonce.
 */
import apiFetch from '@wordpress/api-fetch';

export type Scope = 'all' | '30' | '7';

export interface OldLogNumbers {
	as_of_gmt: string;
	total: number;
	last_7: number;
	last_30: number;
	oldest: string | null;
	size_bytes: number | null;
	not_copied: number;
}

export interface Migration {
	status: 'running' | 'paused' | 'done' | 'cancelled';
	requested: 'running' | 'paused' | 'cancelled' | null;
	scope: Scope;
	cutoff: string | null;
	copied: number;
	already_copied: number;
	skipped: { copy_failed: number; unreadable_date: number };
	handled: number;
	in_scope: number | null;
	complete: boolean;
	started_gmt: string;
	finished_gmt: string | null;
}

export interface OldLogState {
	old_log: OldLogNumbers | null;
	csv_url: string | null;
	migration: Migration | null;
	/** A confirmed delete dropped the table but did not finish its clean-up. */
	cleanup_pending: boolean;
	/** True when there is no old table; false when it could not be read. */
	old_log_absent: boolean;
}

/**
 * A scope at or above this many emails shows the "may take a while" warning.
 * At a few hundred emails a second that is a minute or more.
 */
export const LARGE_LOG = 10000;

export function fetchOldLog( fresh = false ): Promise< OldLogState > {
	return apiFetch< OldLogState >( {
		path: fresh
			? '/wml/v2/old-log/overview?fresh=1'
			: '/wml/v2/old-log/overview',
	} );
}

export function startCopy( scope: Scope ): Promise< OldLogState > {
	return apiFetch< OldLogState >( {
		path: '/wml/v2/migration',
		method: 'POST',
		data: { scope },
	} );
}

export function migrationAction(
	action: 'step' | 'pause' | 'resume' | 'cancel'
): Promise< OldLogState > {
	return apiFetch< OldLogState >( {
		path: `/wml/v2/migration/${ action }`,
		method: 'POST',
	} );
}

export function deleteOldLog(): Promise< OldLogState > {
	return apiFetch< OldLogState >( {
		path: '/wml/v2/old-log',
		method: 'DELETE',
		data: { confirm: true },
	} );
}

/**
 * Emails a scope covers, from the counted numbers.
 *
 * @param numbers The old-log numbers.
 * @param scope   The scope.
 */
export function scopeCount( numbers: OldLogNumbers, scope: Scope ): number {
	if ( scope === '7' ) {
		return numbers.last_7;
	}
	return scope === '30' ? numbers.last_30 : numbers.total;
}

/**
 * A size in bytes for people: KB, MB or GB with one decimal.
 *
 * @param bytes Size in bytes.
 */
export function readableSize( bytes: number ): string {
	const units = [ 'KB', 'MB', 'GB' ];
	let value = bytes / 1024;
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) {
		value /= 1024;
		unit++;
	}
	return `${ value.toFixed( 1 ) } ${ units[ unit ] }`;
}

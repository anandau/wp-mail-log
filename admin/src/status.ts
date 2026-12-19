/**
 * Status and source text of a log row (D35, D38).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

import type { Summary } from './api';

export type Tone = 'neutral' | 'error' | 'warning' | 'muted';

export interface StatusText {
	label: string;
	detail: string;
	tone: Tone;
}

/**
 * What the log knows about a row's outcome. "Logged" never claims delivery:
 * the plugin sees only the hand-off to the mail system.
 *
 * @param item The row.
 */
export function rowStatus( item: Summary ): StatusText {
	if ( item.read_only ) {
		return {
			label: __( 'Not tracked', 'wpv-wml' ),
			detail: __(
				'Logged by an earlier version, which did not record failures.',
				'wpv-wml'
			),
			tone: 'muted',
		};
	}
	if ( item.failed ) {
		return {
			label: __( 'Failed', 'wpv-wml' ),
			detail: sprintf(
				/* translators: %s: failure code, such as phpmailer_0. */
				__(
					'WordPress reported a mail failure (%s) while this email was being sent.',
					'wpv-wml'
				),
				item.failed.code
			),
			tone: 'error',
		};
	}
	if ( item.request_failures ) {
		return {
			label: __( 'Failure in request', 'wpv-wml' ),
			detail: sprintf(
				/* translators: 1: number of failures, 2: number of emails. */
				_n(
					'%1$d mail failure among the %2$d emails logged in the same request. It cannot be tied to this email.',
					'%1$d mail failures among the %2$d emails logged in the same request. They cannot be tied to this email.',
					item.request_failures.failures,
					'wpv-wml'
				),
				item.request_failures.failures,
				item.request_failures.emails
			),
			tone: 'warning',
		};
	}
	return {
		label: __( 'Logged', 'wpv-wml' ),
		detail: __(
			'Handed to the mail system with no failure reported. Delivery is not confirmed.',
			'wpv-wml'
		),
		tone: 'neutral',
	};
}

/**
 * The plugin, theme or core part that sent the email, as captured.
 *
 * @param item The row.
 */
export function rowSource( item: Summary ): string {
	if ( item.read_only || ! item.source ) {
		return __( 'Not tracked', 'wpv-wml' );
	}
	const { type, slug } = item.source;
	if ( type === 'core' ) {
		return __( 'WordPress core', 'wpv-wml' );
	}
	if ( ! slug ) {
		return __( 'Unknown', 'wpv-wml' );
	}
	if ( type === 'plugin' ) {
		/* translators: %s: plugin folder name. */
		return sprintf( __( 'Plugin: %s', 'wpv-wml' ), slug );
	}
	if ( type === 'mu-plugin' ) {
		/* translators: %s: must-use plugin file or folder name. */
		return sprintf( __( 'Must-use plugin: %s', 'wpv-wml' ), slug );
	}
	if ( type === 'theme' ) {
		/* translators: %s: theme folder name. */
		return sprintf( __( 'Theme: %s', 'wpv-wml' ), slug );
	}
	return slug;
}

/**
 * Where the sending request ran.
 *
 * @param item The row.
 */
export function rowContext( item: Summary ): string {
	if ( item.read_only || ! item.context ) {
		return __( 'Not tracked', 'wpv-wml' );
	}
	const labels: Record< string, string > = {
		cli: __( 'WP-CLI', 'wpv-wml' ),
		cron: __( 'Scheduled task (cron)', 'wpv-wml' ),
		rest: __( 'REST API', 'wpv-wml' ),
		ajax: __( 'Ajax', 'wpv-wml' ),
		admin: __( 'Admin screen', 'wpv-wml' ),
		frontend: __( 'Site front end', 'wpv-wml' ),
	};
	return labels[ item.context ] ?? item.context;
}

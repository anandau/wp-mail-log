import type { Detail, Summary } from '../api';

export function summary( overrides: Partial< Summary > = {} ): Summary {
	return {
		type: 'email',
		id: 1,
		date_gmt: '2026-12-19 10:00:00',
		date: '2026-12-19 10:00:00',
		origin: 'capture',
		legacy_id: null,
		recipients: [ 'one@example.test' ],
		subject: 'Welcome',
		attachment_count: 0,
		attachments_unavailable: 0,
		embed_count: 0,
		source: { type: 'plugin', slug: 'shop', confidence: 'high' },
		context: 'frontend',
		request_id: 'a'.repeat( 32 ),
		intact: true,
		content_not_logged: null,
		read_only: false,
		failed: null,
		request_failures: null,
		...overrides,
	};
}

export function oldRow( overrides: Partial< Summary > = {} ): Summary {
	return summary( {
		type: 'old',
		id: 5,
		origin: 'old_log',
		legacy_id: 5,
		subject: 'Old notice',
		source: null,
		context: null,
		request_id: null,
		read_only: true,
		...overrides,
	} );
}

export function detail(
	item: Summary,
	overrides: Partial< Detail > = {}
): Detail {
	return {
		...item,
		message: '<p>Body</p>',
		headers: [ 'Content-Type: text/html' ],
		attachments: [],
		embeds: [],
		...overrides,
	};
}

/**
 * Admin entry point for the clean-slate WP Mail Log interface.
 *
 * Not enqueued by the plugin runtime yet: the legacy Vue admin stays active
 * until the parity gates in docs/UPGRADE_TEST_PLAN.md pass.
 */
import { createRoot } from '@wordpress/element';

import { App } from './App';

export const ROOT_ELEMENT_ID = 'wml-admin-root';

export function mount( doc: Document = document ): boolean {
	const container = doc.getElementById( ROOT_ELEMENT_ID );
	if ( ! container ) {
		return false;
	}
	createRoot( container ).render( <App /> );
	return true;
}

mount();

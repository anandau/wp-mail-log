/**
 * Admin entry point for the WP Mail Log screen (checkpoint 1E).
 *
 * Enqueued by src/Admin/AdminPage, which wp-mail-log.php loads only from
 * checkpoint 1F (cutover); until then the legacy Vue admin stays active.
 */
import { createRoot } from '@wordpress/element';

import { App } from './App';
import './style.css';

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

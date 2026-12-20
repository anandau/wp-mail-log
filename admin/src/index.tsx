/**
 * Admin entry point for the WP Mail Log screen (checkpoint 1E).
 *
 * Enqueued by src/Admin/AdminPage, which wp-mail-log.php loads only from
 * checkpoint 1F (cutover); until then the legacy Vue admin stays active.
 */
import { createRoot } from '@wordpress/element';

import { App } from './App';
import { OldLogApp } from './oldLog/OldLogApp';
import './style.css';

export const ROOT_ELEMENT_ID = 'wml-admin-root';
export const OLD_LOG_ROOT_ID = 'wml-old-log-root';

/**
 * Renders the email log or the old-log screen (D36), whichever root the page has.
 *
 * @param doc The document.
 */
export function mount( doc: Document = document ): boolean {
	const log = doc.getElementById( ROOT_ELEMENT_ID );
	if ( log ) {
		createRoot( log ).render( <App /> );
		return true;
	}
	const oldLog = doc.getElementById( OLD_LOG_ROOT_ID );
	if ( oldLog ) {
		createRoot( oldLog ).render( <OldLogApp /> );
		return true;
	}
	return false;
}

mount();

import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export function App() {
	return (
		<div className="wml-admin">
			<h1>{ __( 'WP Mail Log', 'wpv-wml' ) }</h1>
			<Notice status="info" isDismissible={ false }>
				{ __(
					'The new WP Mail Log interface is in development and is not active yet.',
					'wpv-wml'
				) }
			</Notice>
		</div>
	);
}

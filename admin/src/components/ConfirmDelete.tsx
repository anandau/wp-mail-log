import { Button, Flex, Modal } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

import type { Summary } from '../api';

interface Props {
	rows: Summary[];
	busy: boolean;
	onConfirm: () => void;
	onCancel: () => void;
}

/*
 * Confirms a delete, naming every email it removes so nothing off screen is
 * deleted unseen.
 */
export function ConfirmDelete( { rows, busy, onConfirm, onCancel }: Props ) {
	return (
		<Modal
			title={ __( 'Delete emails?', 'wpv-wml' ) }
			onRequestClose={ busy ? () => undefined : onCancel }
			size="medium"
		>
			<p>
				{ sprintf(
					/* translators: %d: number of emails. */
					_n(
						'%d email will be permanently deleted from the log. This cannot be undone.',
						'These %d emails will be permanently deleted from the log. This cannot be undone.',
						rows.length,
						'wpv-wml'
					),
					rows.length
				) }
			</p>
			<ul className="wml-delete-list">
				{ rows.map( ( row ) => (
					<li key={ row.id }>
						{ sprintf(
							/* translators: 1: date, 2: subject, 3: recipients. */
							__( '%1$s · %2$s · to %3$s', 'wpv-wml' ),
							row.date ?? __( 'Unknown date', 'wpv-wml' ),
							row.subject === ''
								? __( '(no subject)', 'wpv-wml' )
								: row.subject,
							row.recipients.join( ', ' )
						) }
					</li>
				) ) }
			</ul>
			<Flex justify="flex-end" gap={ 2 }>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onCancel }
					disabled={ busy }
				>
					{ __( 'Cancel', 'wpv-wml' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy || rows.length === 0 }
					onClick={ onConfirm }
				>
					{ __( 'Delete', 'wpv-wml' ) }
				</Button>
			</Flex>
		</Modal>
	);
}

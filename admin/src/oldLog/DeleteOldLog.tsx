import { Button, CheckboxControl, Flex, Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

interface Props {
	total: number;
	busy: boolean;
	onConfirm: () => void;
	onCancel: () => void;
}

/*
 * The D36 confirmation (worded for the old table, D48): the warning, and a
 * box to tick before Delete works.
 */
export function DeleteOldLog( { total, busy, onConfirm, onCancel }: Props ) {
	const [ understood, setUnderstood ] = useState( false );

	return (
		<Modal
			title={ __( 'Delete the old table?', 'wpv-wml' ) }
			onRequestClose={ busy ? () => undefined : onCancel }
			size="medium"
		>
			<p className="wml-old-log-warning">
				{ sprintf(
					/* translators: %s: number of emails. */
					_n(
						'This permanently deletes the old table and its %s email from version 1.1.6. You will not be able to go back to version 1.1.6 with it. Emails already migrated stay in the new table. Take a backup first if you are unsure.',
						'This permanently deletes the old table and its %s emails from version 1.1.6. You will not be able to go back to version 1.1.6 with them. Emails already migrated stay in the new table. Take a backup first if you are unsure.',
						total,
						'wpv-wml'
					),
					total.toLocaleString()
				) }
			</p>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I understand that the old table will be permanently deleted.',
					'wpv-wml'
				) }
				checked={ understood }
				onChange={ setUnderstood }
				disabled={ busy }
			/>
			<Flex justify="flex-end" gap={ 2 } className="wml-modal-actions">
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
					disabled={ busy || ! understood }
					accessibleWhenDisabled
					onClick={ onConfirm }
				>
					{ __( 'Delete old table', 'wpv-wml' ) }
				</Button>
			</Flex>
		</Modal>
	);
}

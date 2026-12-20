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
 * The D36 confirmation: the warning, and a box to tick before Delete works.
 */
export function DeleteOldLog( { total, busy, onConfirm, onCancel }: Props ) {
	const [ understood, setUnderstood ] = useState( false );

	return (
		<Modal
			title={ __( 'Delete the old email log?', 'wpv-wml' ) }
			onRequestClose={ busy ? () => undefined : onCancel }
			size="medium"
		>
			<p className="wml-old-log-warning">
				{ sprintf(
					/* translators: %s: number of emails. */
					_n(
						'This permanently deletes %s old email from version 1.1.6. You will not be able to go back to version 1.1.6 with this old log. Emails already copied stay in the new log. Take a backup first if you are unsure.',
						'This permanently deletes %s old emails from version 1.1.6. You will not be able to go back to version 1.1.6 with this old log. Emails already copied stay in the new log. Take a backup first if you are unsure.',
						total,
						'wpv-wml'
					),
					total.toLocaleString()
				) }
			</p>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I understand that the old log will be permanently deleted.',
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
					{ __( 'Delete old log', 'wpv-wml' ) }
				</Button>
			</Flex>
		</Modal>
	);
}

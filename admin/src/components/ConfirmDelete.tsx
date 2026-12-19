import { Button, Flex, Modal } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

interface Props {
	count: number;
	busy: boolean;
	onConfirm: () => void;
	onCancel: () => void;
}

export function ConfirmDelete( { count, busy, onConfirm, onCancel }: Props ) {
	return (
		<Modal
			title={ __( 'Delete emails?', 'wpv-wml' ) }
			onRequestClose={ busy ? () => undefined : onCancel }
			size="small"
		>
			<p>
				{ sprintf(
					/* translators: %d: number of emails. */
					_n(
						'%d email will be permanently deleted from the log. This cannot be undone.',
						'%d emails will be permanently deleted from the log. This cannot be undone.',
						count,
						'wpv-wml'
					),
					count
				) }
			</p>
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
					disabled={ busy }
					onClick={ onConfirm }
				>
					{ __( 'Delete', 'wpv-wml' ) }
				</Button>
			</Flex>
		</Modal>
	);
}

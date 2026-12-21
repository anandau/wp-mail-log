import { Button, CheckboxControl, Flex, Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { exportUrl, type ListQuery } from '../api';

interface Props {
	base: string;
	query: ListQuery;
	total: number;
	onClose: () => void;
}

const LIMIT = 100000;

/*
 * Exports what the list shows (Phase 2, 2C, D54): the same search, tab and
 * filters. Details only, unless the administrator adds the message content.
 */
export function ExportDialog( { base, query, total, onClose }: Props ) {
	const [ content, setContent ] = useState( false );

	return (
		<Modal
			title={ __( 'Export emails', 'wpv-wml' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<p>
				{ sprintf(
					/* translators: %s: number of emails. */
					_n(
						'Downloads a CSV file of the %s email that matches the current search, tab and filters.',
						'Downloads a CSV file of the %s emails that match the current search, tab and filters.',
						total,
						'wpv-wml'
					),
					total.toLocaleString()
				) }{ ' ' }
				{ __(
					'It lists the date, recipients, subject, status, source, context and any failure.',
					'wpv-wml'
				) }
			</p>
			{ total > LIMIT && (
				<p>
					{ sprintf(
						/* translators: %s: maximum number of emails in one file. */
						__(
							'One file holds at most %s emails, the newest first. Narrow the filters to export the rest.',
							'wpv-wml'
						),
						LIMIT.toLocaleString()
					) }
				</p>
			) }
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Include message content', 'wpv-wml' ) }
				help={ __(
					'Adds each email’s message and headers; a message or header block over 16 MB is replaced by a note with its size. These often contain personal data: store and share the file with care.',
					'wpv-wml'
				) }
				checked={ content }
				onChange={ setContent }
			/>
			<Flex justify="flex-end" gap={ 2 }>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Cancel', 'wpv-wml' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					href={ exportUrl( base, query, content ) }
					onClick={ onClose }
				>
					{ __( 'Download CSV', 'wpv-wml' ) }
				</Button>
			</Flex>
		</Modal>
	);
}

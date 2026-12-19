import {
	Button,
	CheckboxControl,
	Flex,
	Modal,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	errorMessage,
	forwardEmail,
	resendEmail,
	type Detail,
	type ReplayResult,
} from '../api';

interface Props {
	mode: 'resend' | 'forward';
	email: Detail;
	onDone: ( result: ReplayResult ) => void;
	onCancel: () => void;
}

/*
 * Resend shows every stored recipient, each unticked until the administrator
 * confirms it, and goes only to the ticked ones. Forward goes to one typed
 * address with only the attachments ticked. Either way the stored To, Cc and
 * Bcc header lines are dropped, so nobody else receives it (D27).
 */
export function ReplayDialog( { mode, email, onDone, onCancel }: Props ) {
	const [ confirmed, setConfirmed ] = useState< string[] >( [] );
	const [ to, setTo ] = useState( '' );
	const [ attachments, setAttachments ] = useState< string[] >( [] );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const routing = email.headers.filter( ( line ) =>
		/^\s*(cc|bcc|to)\s*:/i.test( line )
	);
	const ready =
		mode === 'resend' ? confirmed.length > 0 : to.trim() !== '' && ! busy;

	const toggle = (
		list: string[],
		value: string,
		checked: boolean
	): string[] =>
		checked
			? [ ...list.filter( ( item ) => item !== value ), value ]
			: list.filter( ( item ) => item !== value );

	const send = async () => {
		setBusy( true );
		setError( null );
		try {
			const result =
				mode === 'resend'
					? await resendEmail(
							email.id,
							email.recipients.filter( ( recipient ) =>
								confirmed.includes( recipient )
							)
					  )
					: await forwardEmail( email.id, to.trim(), attachments );
			onDone( result );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The email could not be sent.', 'wpv-wml' )
				)
			);
			setBusy( false );
		}
	};

	return (
		<Modal
			title={
				mode === 'resend'
					? __( 'Resend email', 'wpv-wml' )
					: __( 'Forward email', 'wpv-wml' )
			}
			onRequestClose={ busy ? () => undefined : onCancel }
			size="medium"
		>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					if ( ready && ! busy ) {
						send();
					}
				} }
			>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<p>
					{ sprintf(
						/* translators: %s: email subject. */
						__( 'Subject: %s', 'wpv-wml' ),
						email.subject === ''
							? __( '(no subject)', 'wpv-wml' )
							: email.subject
					) }
				</p>

				{ mode === 'resend' && (
					<fieldset className="wml-replay-recipients">
						<legend>
							{ __(
								'Tick each recipient to send the email to again:',
								'wpv-wml'
							) }
						</legend>
						{ email.recipients.map( ( recipient ) => (
							<CheckboxControl
								__nextHasNoMarginBottom
								key={ recipient }
								label={ recipient }
								checked={ confirmed.includes( recipient ) }
								onChange={ ( checked ) =>
									setConfirmed( ( current ) =>
										toggle( current, recipient, checked )
									)
								}
							/>
						) ) }
					</fieldset>
				) }

				{ mode === 'forward' && (
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="email"
						label={ __( 'Forward to', 'wpv-wml' ) }
						help={ __( 'One email address.', 'wpv-wml' ) }
						value={ to }
						onChange={ setTo }
						required
					/>
				) }

				{ routing.length > 0 && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'The original email also had To, Cc or Bcc header lines. They are left out, so only the addresses above receive it.',
							'wpv-wml'
						) }
					</Notice>
				) }

				{ email.attachments.length > 0 && mode === 'resend' && (
					<p>
						{ sprintf(
							/* translators: %s: attachment file names. */
							__( 'Attachments sent again: %s', 'wpv-wml' ),
							email.attachments
								.map( ( attachment ) => attachment.name )
								.join( ', ' )
						) }
					</p>
				) }
				{ email.attachments.length > 0 && mode === 'forward' && (
					<fieldset className="wml-replay-attachments">
						<legend>
							{ __( 'Include attachments:', 'wpv-wml' ) }
						</legend>
						{ email.attachments.map( ( attachment, index ) =>
							attachment.reference === null ? null : (
								<CheckboxControl
									__nextHasNoMarginBottom
									key={ `${ index }-${ attachment.reference }` }
									label={ attachment.name }
									checked={ attachments.includes(
										attachment.reference
									) }
									onChange={ ( checked ) =>
										setAttachments( ( current ) =>
											toggle(
												current,
												attachment.reference ?? '',
												checked
											)
										)
									}
								/>
							)
						) }
					</fieldset>
				) }

				<p className="description">
					{ __(
						'The sent copy is logged as a new email.',
						'wpv-wml'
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
						type="submit"
						isBusy={ busy }
						disabled={ ! ready || busy }
					>
						{ mode === 'resend'
							? sprintf(
									/* translators: %d: number of recipients. */
									__( 'Resend to %d', 'wpv-wml' ),
									confirmed.length
							  )
							: __( 'Forward', 'wpv-wml' ) }
					</Button>
				</Flex>
			</form>
		</Modal>
	);
}

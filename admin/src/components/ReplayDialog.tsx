import {
	Button,
	CheckboxControl,
	Flex,
	FormFileUpload,
	Modal,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	MAX_FORWARD_FILES,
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
 * address with only the attachments ticked, plus any files added from the
 * administrator's computer (D64, as 1.1.6 allowed), which the site keeps
 * with the forwarded email. Either way the stored To, Cc and Bcc header lines
 * are dropped, so nobody else receives it (D27).
 */
export function ReplayDialog( { mode, email, onDone, onCancel }: Props ) {
	const [ confirmed, setConfirmed ] = useState< string[] >( [] );
	const [ to, setTo ] = useState( '' );
	const [ attachments, setAttachments ] = useState< string[] >( [] );
	const [ files, setFiles ] = useState< File[] >( [] );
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
					: await forwardEmail(
							email.id,
							to.trim(),
							attachments,
							files
					  );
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

				{ mode === 'forward' && (
					<div className="wml-replay-upload">
						<FormFileUpload
							multiple
							onChange={ ( event ) => {
								const picked = [
									...( event.currentTarget.files ?? [] ),
								];
								setFiles( ( current ) =>
									[ ...current, ...picked ]
										.filter(
											( file, at, all ) =>
												all.findIndex(
													( other ) =>
														other.name === file.name
												) === at
										)
										.slice( 0, MAX_FORWARD_FILES )
								);
								event.currentTarget.value = '';
							} }
							render={ ( { openFileDialog } ) => (
								<Button
									__next40pxDefaultSize
									variant="secondary"
									disabled={
										busy ||
										files.length >= MAX_FORWARD_FILES
									}
									onClick={ openFileDialog }
								>
									{ __(
										'Add files from your computer',
										'wpv-wml'
									) }
								</Button>
							) }
						/>
						{ files.length > 0 && (
							<ul className="wml-replay-files">
								{ files.map( ( file ) => (
									<li key={ file.name }>
										<span>{ file.name }</span>
										<Button
											variant="link"
											isDestructive
											disabled={ busy }
											label={ sprintf(
												/* translators: %s: file name. */
												__( 'Remove %s', 'wpv-wml' ),
												file.name
											) }
											onClick={ () =>
												setFiles( ( current ) =>
													current.filter(
														( kept ) =>
															kept !== file
													)
												)
											}
										>
											{ __( 'Remove', 'wpv-wml' ) }
										</Button>
									</li>
								) ) }
							</ul>
						) }
						<p className="description">
							{ sprintf(
								/* translators: %d: most files. */
								__(
									'Up to %d files. Added files are kept on this site with the forwarded email, so it can be resent with them, and are deleted when that email is deleted.',
									'wpv-wml'
								),
								MAX_FORWARD_FILES
							) }
						</p>
					</div>
				) }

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

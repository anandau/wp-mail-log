import {
	Button,
	CheckboxControl,
	Flex,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
	errorMessage,
	fetchDetail,
	replayBlocker,
	resendEmail,
	type Detail,
	type Summary,
} from '../api';
import { blockerText } from './EmailDetail';

/** Most emails resent in one go, so a slow mail server cannot stall the screen for long. */
export const BULK_RESEND_LIMIT = 50;

interface Props {
	rows: Summary[];
	onDone: () => void;
	onCancel: () => void;
}

interface Entry {
	row: Summary;
	email: Detail | null;
	skip: string | null;
}

type Outcome = 'sent' | 'not_sent' | 'refused' | 'unknown';

/*
 * Errors the server returns before it calls wp_mail() (route checks, REST
 * permission and argument checks, ReplayService refusals): nothing was sent.
 * Any other failure (a dropped connection, a gateway or fatal error page, an
 * unexpected code) may have come after WordPress sent the email, so the
 * dialog says it could not confirm the result instead of calling it failed.
 */
const REFUSED_BEFORE_SENDING = new Set( [
	'wml_not_found',
	'wml_replay_incomplete',
	'wml_no_recipients',
	'wml_unknown_recipient',
	'wml_unknown_attachment',
	'invalid_email',
	'invalid_type',
	'rest_forbidden',
	'rest_cookie_invalid_nonce',
	'rest_invalid_param',
	'rest_missing_callback_param',
] );

function refusedBeforeSending( failure: unknown ): boolean {
	const code =
		failure && typeof failure === 'object' && 'code' in failure
			? ( failure as { code: unknown } ).code
			: null;
	return typeof code === 'string' && REFUSED_BEFORE_SENDING.has( code );
}

/*
 * Resends several emails (D45). Every recipient starts unticked and only
 * ticked addresses receive a copy, exactly as for one email (D27): "Send to
 * all original recipients" ticks them all in one step, and any address can
 * be unticked again. Emails that cannot be resent (old log, inline images,
 * missing attachments, unreadable records) are listed as skipped with the
 * reason. Emails are sent one at a time, each through the same route as a
 * single resend, and the dialog ends with what happened to each.
 */
export function BulkResendDialog( { rows, onDone, onCancel }: Props ) {
	const [ entries, setEntries ] = useState< Entry[] | null >( null );
	const [ ticked, setTicked ] = useState< Record< number, string[] > >( {} );
	const [ busy, setBusy ] = useState( false );
	const [ progress, setProgress ] = useState( 0 );
	const [ outcomes, setOutcomes ] = useState< Record<
		number,
		Outcome
	> | null >( null );

	useEffect( () => {
		let current = true;
		Promise.all(
			rows.map( async ( row ): Promise< Entry > => {
				if ( row.read_only ) {
					return {
						row,
						email: null,
						skip: __(
							'Emails in the old table are read-only.',
							'wpv-wml'
						),
					};
				}
				try {
					const email = await fetchDetail( row );
					const blocker = replayBlocker( email );
					return {
						row,
						email,
						skip: blocker ? blockerText( blocker ) : null,
					};
				} catch ( failure ) {
					return {
						row,
						email: null,
						skip: errorMessage(
							failure,
							__( 'The email could not be loaded.', 'wpv-wml' )
						),
					};
				}
			} )
		).then( ( loaded ) => current && setEntries( loaded ) );
		return () => {
			current = false;
		};
	}, [ rows ] );

	const sendable = ( entries ?? [] ).filter(
		( entry ) => entry.email && ! entry.skip
	);
	const chosen = sendable.filter(
		( entry ) => ( ticked[ entry.row.id ] ?? [] ).length > 0
	);
	const every = sendable.flatMap( ( entry ) =>
		( entry.email as Detail ).recipients.map( ( recipient ) => ( {
			id: entry.row.id,
			recipient,
		} ) )
	);
	const allTicked =
		every.length > 0 &&
		every.every( ( { id, recipient } ) =>
			( ticked[ id ] ?? [] ).includes( recipient )
		);

	const tickAll = ( checked: boolean ) =>
		setTicked(
			checked
				? Object.fromEntries(
						sendable.map( ( entry ) => [
							entry.row.id,
							[ ...( entry.email as Detail ).recipients ],
						] )
				  )
				: {}
		);

	const tick = ( id: number, recipient: string, checked: boolean ) =>
		setTicked( ( current ) => {
			const list = ( current[ id ] ?? [] ).filter(
				( item ) => item !== recipient
			);
			return {
				...current,
				[ id ]: checked ? [ ...list, recipient ] : list,
			};
		} );

	const send = async () => {
		setBusy( true );
		const done: Record< number, Outcome > = {};
		let count = 0;
		for ( const entry of chosen ) {
			const email = entry.email as Detail;
			const confirmed = ticked[ entry.row.id ] ?? [];
			try {
				const result = await resendEmail(
					email.id,
					email.recipients.filter( ( recipient ) =>
						confirmed.includes( recipient )
					)
				);
				done[ entry.row.id ] = result.sent ? 'sent' : 'not_sent';
			} catch ( failure ) {
				done[ entry.row.id ] = refusedBeforeSending( failure )
					? 'refused'
					: 'unknown';
			}
			count++;
			setProgress( count );
		}
		setOutcomes( done );
		setBusy( false );
	};

	const outcomeText = ( outcome: Outcome | undefined ): string => {
		switch ( outcome ) {
			case 'sent':
				return __( 'Accepted for sending', 'wpv-wml' );
			case 'not_sent':
				return __( 'WordPress could not send it', 'wpv-wml' );
			case 'refused':
				return __( 'Refused, not sent', 'wpv-wml' );
			case 'unknown':
				return __(
					'Could not confirm the result; this email may have been sent',
					'wpv-wml'
				);
			default:
				return __( 'Not sent: no recipient ticked', 'wpv-wml' );
		}
	};

	const count = ( wanted: Outcome ) =>
		outcomes
			? Object.values( outcomes ).filter(
					( outcome ) => outcome === wanted
			  ).length
			: 0;
	const sentCount = count( 'sent' );
	const unknownCount = count( 'unknown' );

	return (
		<Modal
			title={ __( 'Resend emails', 'wpv-wml' ) }
			onRequestClose={ () => {
				if ( busy ) {
					return;
				}
				if ( outcomes ) {
					onDone();
				} else {
					onCancel();
				}
			} }
			size="medium"
			className="wml-bulk-resend"
		>
			{ ! entries && <Spinner /> }

			{ entries && ! outcomes && (
				<form
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( chosen.length > 0 && ! busy ) {
							send();
						}
					} }
				>
					{ sendable.length > 0 && (
						<CheckboxControl
							__nextHasNoMarginBottom
							className="wml-bulk-all"
							label={ __(
								'Send to all original recipients',
								'wpv-wml'
							) }
							checked={ allTicked }
							disabled={ busy }
							onChange={ tickAll }
						/>
					) }
					<ul className="wml-bulk-list">
						{ entries.map( ( entry ) => (
							<li
								key={ `${ entry.row.type }-${ entry.row.id }` }
								className={ entry.skip ? 'is-skipped' : '' }
							>
								<strong>
									{ entry.row.subject === ''
										? __( '(no subject)', 'wpv-wml' )
										: entry.row.subject }
								</strong>
								{ entry.skip ? (
									<p>
										{ sprintf(
											/* translators: %s: why the email is skipped. */
											__( 'Skipped: %s', 'wpv-wml' ),
											entry.skip
										) }
									</p>
								) : (
									<fieldset>
										<legend className="screen-reader-text">
											{ sprintf(
												/* translators: %s: email subject. */
												__(
													'Recipients of “%s”',
													'wpv-wml'
												),
												entry.row.subject
											) }
										</legend>
										{ (
											entry.email as Detail
										 ).recipients.map( ( recipient ) => (
											<CheckboxControl
												__nextHasNoMarginBottom
												key={ recipient }
												label={ recipient }
												disabled={ busy }
												checked={ (
													ticked[ entry.row.id ] ?? []
												).includes( recipient ) }
												onChange={ ( checked ) =>
													tick(
														entry.row.id,
														recipient,
														checked
													)
												}
											/>
										) ) }
									</fieldset>
								) }
							</li>
						) ) }
					</ul>
					<p className="description">
						{ __(
							'Each email goes only to the addresses ticked under it. To, Cc and Bcc header lines of the original are left out.',
							'wpv-wml'
						) }
					</p>
					{ busy && (
						<p aria-live="polite">
							{ sprintf(
								/* translators: 1: emails sent so far, 2: emails to send. */
								__( 'Sending %1$d of %2$d…', 'wpv-wml' ),
								progress + 1 > chosen.length
									? chosen.length
									: progress + 1,
								chosen.length
							) }
						</p>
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
							disabled={ chosen.length === 0 || busy }
						>
							{ sprintf(
								/* translators: %d: number of emails. */
								_n(
									'Send %d email',
									'Send %d emails',
									chosen.length,
									'wpv-wml'
								),
								chosen.length
							) }
						</Button>
					</Flex>
				</form>
			) }

			{ entries && outcomes && (
				<>
					<Notice
						status={
							sentCount === chosen.length ? 'success' : 'warning'
						}
						isDismissible={ false }
					>
						{ sprintf(
							/* translators: 1: emails accepted, 2: emails attempted. */
							__(
								'WordPress accepted %1$d of %2$d emails for sending. This does not confirm delivery.',
								'wpv-wml'
							),
							sentCount,
							chosen.length
						) }
						{ unknownCount > 0 &&
							' ' +
								sprintf(
									/* translators: %d: emails with an unconfirmed result. */
									_n(
										'%d result could not be confirmed: that email may have been sent, so check before resending it.',
										'%d results could not be confirmed: those emails may have been sent, so check before resending them.',
										unknownCount,
										'wpv-wml'
									),
									unknownCount
								) }
					</Notice>
					<ul className="wml-bulk-list">
						{ entries.map( ( entry ) => (
							<li key={ `${ entry.row.type }-${ entry.row.id }` }>
								<strong>
									{ entry.row.subject === ''
										? __( '(no subject)', 'wpv-wml' )
										: entry.row.subject }
								</strong>
								{ ': ' }
								{ entry.skip
									? sprintf(
											/* translators: %s: why the email is skipped. */
											__( 'Skipped: %s', 'wpv-wml' ),
											entry.skip
									  )
									: outcomeText( outcomes[ entry.row.id ] ) }
							</li>
						) ) }
					</ul>
					<Flex justify="flex-end">
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ onDone }
						>
							{ __( 'Close', 'wpv-wml' ) }
						</Button>
					</Flex>
				</>
			) }
		</Modal>
	);
}

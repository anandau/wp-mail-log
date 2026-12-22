import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	errorMessage,
	fetchDetail,
	previewUrl,
	replayBlocker,
	type Attachment,
	type Detail,
	type HistoryEntry,
	type Summary,
} from '../api';
import { rowContext, rowSource, rowStatus } from '../status';
import { StatusBadge } from './StatusBadge';

interface Props {
	item: Summary;
	onClose: () => void;
	onDelete: ( item: Summary ) => void;
	onReplay: ( mode: 'resend' | 'forward', email: Detail ) => void;
	/** Opens the row above or below in the list; absent at either end. */
	onPrevious?: () => void;
	onNext?: () => void;
	/** Opens another email of the new log by its ID (resend history). */
	onOpenEmail?: ( id: number ) => void;
}

export function blockerText( blocker: string ): string {
	switch ( blocker ) {
		case 'privacy':
			return __(
				'The content of this email was not logged because of a privacy rule, so it cannot be resent or forwarded.',
				'wpv-wml'
			);
		case 'embeds':
			return __(
				'This email had inline images, which cannot be sent again exactly as before, so it cannot be resent or forwarded.',
				'wpv-wml'
			);
		case 'attachments':
			return __(
				'An attachment is missing or outside the uploads folder, so this email cannot be resent or forwarded.',
				'wpv-wml'
			);
		default:
			return __(
				'Part of this record could not be read, so it cannot be resent or forwarded.',
				'wpv-wml'
			);
	}
}

function attachmentNote( attachment: Attachment ): string {
	if ( attachment.outside_uploads ) {
		return __(
			'outside the uploads folder, so it cannot be attached again',
			'wpv-wml'
		);
	}
	return attachment.exists
		? __( 'file present', 'wpv-wml' )
		: __(
				'missing or unreadable on the site, so it cannot be attached again',
				'wpv-wml'
		  );
}

/*
 * One email. The body is never put into this page: it is shown by the
 * server's preview document in a sandboxed frame with no scripts, forms or
 * remote loading (1D-2).
 */
export function EmailDetail( {
	item,
	onClose,
	onDelete,
	onReplay,
	onPrevious,
	onNext,
	onOpenEmail,
}: Props ) {
	const [ detail, setDetail ] = useState< Detail | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		let current = true;
		setDetail( null );
		setError( null );
		fetchDetail( item ).then(
			( loaded ) => current && setDetail( loaded ),
			( failure: unknown ) =>
				current &&
				setError(
					errorMessage(
						failure,
						__( 'The email could not be loaded.', 'wpv-wml' )
					)
				)
		);
		return () => {
			current = false;
		};
	}, [ item ] );

	const preview = previewUrl( item );
	const title =
		item.subject === '' ? __( '(no subject)', 'wpv-wml' ) : item.subject;

	return (
		// A side panel (D45): the list stays visible beside it, and Previous
		// and Next move through the rows without closing it.
		<Modal
			title={ title }
			onRequestClose={ onClose }
			className="wml-detail wml-detail-panel"
			overlayClassName="wml-detail-overlay"
			headerActions={
				<>
					<Button
						size="compact"
						icon="arrow-up-alt2"
						label={ __( 'Previous email', 'wpv-wml' ) }
						disabled={ ! onPrevious }
						accessibleWhenDisabled
						onClick={ () => onPrevious?.() }
					/>
					<Button
						size="compact"
						icon="arrow-down-alt2"
						label={ __( 'Next email', 'wpv-wml' ) }
						disabled={ ! onNext }
						accessibleWhenDisabled
						onClick={ () => onNext?.() }
					/>
				</>
			}
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ! error && ! detail && <Spinner /> }
			{ detail && (
				<>
					{ detail.read_only && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'This email is in the old table, which is read-only. It was logged by an earlier version that did not record its source or failures.',
								'wpv-wml'
							) }
						</Notice>
					) }
					{ ! detail.read_only && replayBlocker( detail ) && (
						<Notice status="warning" isDismissible={ false }>
							{ blockerText( replayBlocker( detail ) ?? '' ) }
						</Notice>
					) }
					<dl className="wml-fields">
						<dt>{ __( 'Date', 'wpv-wml' ) }</dt>
						<dd>{ detail.date ?? __( 'Unknown', 'wpv-wml' ) }</dd>
						<dt>{ __( 'To', 'wpv-wml' ) }</dt>
						<dd>{ detail.recipients.join( ', ' ) }</dd>
						<dt>{ __( 'Status', 'wpv-wml' ) }</dt>
						<dd>
							<StatusBadge status={ rowStatus( detail ) } />
							<p className="description">
								{ rowStatus( detail ).detail }
							</p>
						</dd>
						<dt>{ __( 'Source', 'wpv-wml' ) }</dt>
						<dd>{ rowSource( detail ) }</dd>
						<dt>{ __( 'Sent from', 'wpv-wml' ) }</dt>
						<dd>{ rowContext( detail ) }</dd>
					</dl>

					{ detail.content_not_logged ? (
						<>
							<h2>{ __( 'Message', 'wpv-wml' ) }</h2>
							<p className="wml-not-logged">
								{ __(
									'Content not logged (privacy rule): the message, headers and attachments of this email were not stored.',
									'wpv-wml'
								) }
							</p>
						</>
					) : (
						<DetailContent detail={ detail } preview={ preview } />
					) }

					{ detail.history && (
						<ReplayHistory
							history={ detail.history }
							onOpenEmail={ onOpenEmail }
						/>
					) }

					{ ! detail.read_only && (
						<div className="wml-detail-actions">
							<Button
								__next40pxDefaultSize
								variant="secondary"
								disabled={ replayBlocker( detail ) !== null }
								onClick={ () => onReplay( 'resend', detail ) }
							>
								{ __( 'Resend', 'wpv-wml' ) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								disabled={ replayBlocker( detail ) !== null }
								onClick={ () => onReplay( 'forward', detail ) }
							>
								{ __( 'Forward', 'wpv-wml' ) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								isDestructive
								onClick={ () => onDelete( detail ) }
							>
								{ __( 'Delete', 'wpv-wml' ) }
							</Button>
						</div>
					) }
				</>
			) }
		</Modal>
	);
}

/*
 * Where this email came from, and its resends and forwards (2F). A link
 * whose other email was deleted says so instead of pointing anywhere.
 */
function ReplayHistory( {
	history,
	onOpenEmail,
}: {
	history: NonNullable< Detail[ 'history' ] >;
	onOpenEmail?: ( id: number ) => void;
} ) {
	if ( ! history.origin && history.replays.length === 0 ) {
		return null;
	}
	const link = ( entry: HistoryEntry, text: string ) =>
		entry.state === 'linked' && entry.id !== null && onOpenEmail ? (
			<Button
				variant="link"
				onClick={ () => entry.id !== null && onOpenEmail( entry.id ) }
			>
				{ text }
			</Button>
		) : null;

	return (
		<>
			<h2>{ __( 'Resend history', 'wpv-wml' ) }</h2>
			{ history.origin && (
				<p className="wml-history-origin">
					{ sprintf(
						/* translators: 1: "Resent" or "Forwarded", 2: user name, 3: date. */
						__(
							'%1$s by %2$s on %3$s from another email.',
							'wpv-wml'
						),
						kindText( history.origin.kind ),
						history.origin.user,
						history.origin.date
					) }{ ' ' }
					{ history.origin.state === 'deleted'
						? __( 'The original email was deleted.', 'wpv-wml' )
						: link(
								history.origin,
								__( 'View the original', 'wpv-wml' )
						  ) }
				</p>
			) }
			{ history.replays.length > 0 && (
				<ul className="wml-history">
					{ history.replays.map( ( entry, index ) => (
						<li key={ `r${ index }` }>
							{ sprintf(
								/* translators: 1: "Resent" or "Forwarded", 2: user name, 3: date. */
								__( '%1$s by %2$s on %3$s.', 'wpv-wml' ),
								kindText( entry.kind ),
								entry.user,
								entry.date
							) }{ ' ' }
							{ entry.state === 'not_logged' &&
								__(
									'The new email was not logged.',
									'wpv-wml'
								) }
							{ entry.state === 'deleted' &&
								__( 'The new email was deleted.', 'wpv-wml' ) }
							{ link( entry, __( 'View', 'wpv-wml' ) ) }
						</li>
					) ) }
				</ul>
			) }
		</>
	);
}

function kindText( kind: string ): string {
	return kind === 'forward'
		? __( 'Forwarded', 'wpv-wml' )
		: __( 'Resent', 'wpv-wml' );
}

/*
 * The message preview, headers and attachments of an email whose content was logged.
 */
function DetailContent( {
	detail,
	preview,
}: {
	detail: Detail;
	preview: string | null;
} ) {
	return (
		<>
			<h2>{ __( 'Message', 'wpv-wml' ) }</h2>
			{ preview ? (
				<iframe
					className="wml-preview"
					title={ __( 'Email body preview', 'wpv-wml' ) }
					src={ preview }
					sandbox=""
					referrerPolicy="no-referrer"
				/>
			) : (
				<Notice status="warning" isDismissible={ false }>
					{ __( 'The preview is not available.', 'wpv-wml' ) }
				</Notice>
			) }

			<h2>{ __( 'Headers', 'wpv-wml' ) }</h2>
			{ detail.headers.length === 0 ? (
				<p>{ __( 'None', 'wpv-wml' ) }</p>
			) : (
				<pre className="wml-headers">
					{ detail.headers.join( '\n' ) }
				</pre>
			) }

			<h2>{ __( 'Attachments', 'wpv-wml' ) }</h2>
			{ detail.attachments.length === 0 && detail.embeds.length === 0 ? (
				<p>{ __( 'None', 'wpv-wml' ) }</p>
			) : (
				<ul className="wml-attachments">
					{ detail.attachments.map( ( attachment, index ) => (
						<li key={ `a${ index }` }>
							{ sprintf(
								/* translators: 1: file name, 2: file state. */
								__( '%1$s (%2$s)', 'wpv-wml' ),
								attachment.name,
								attachmentNote( attachment )
							) }
						</li>
					) ) }
					{ detail.embeds.map( ( embed, index ) => (
						<li key={ `e${ index }` }>
							{ sprintf(
								/* translators: %s: file name. */
								__( '%s (inline image)', 'wpv-wml' ),
								embed.name
							) }
						</li>
					) ) }
				</ul>
			) }
			{ detail.attachments.length > 0 && (
				<p className="description">
					{ __(
						'Attachments are not copied into the log: it keeps a link to each file in the uploads folder. If a file is deleted from the site, this email can no longer be resent or forwarded.',
						'wpv-wml'
					) }
				</p>
			) }
		</>
	);
}

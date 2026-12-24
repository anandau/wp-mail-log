import {
	Button,
	Modal,
	Notice,
	Spinner,
	TabPanel,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	attachmentUrl,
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
	/** Where the email is in the list on screen, for "3 of 20". */
	position?: { index: number; count: number };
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
	position,
}: Props ) {
	const [ detail, setDetail ] = useState< Detail | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	// The chosen tab stays when Previous, Next or a history link opens
	// another email, so headers can be compared one email after another.
	const [ tab, setTab ] = useState( 'message' );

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
		// A side panel (D45, layout D63): a fixed footer holds Previous, Next
		// and the actions; above it the summary and tabs scroll, and the
		// message preview takes the rest of the height.
		<Modal
			title={ title }
			onRequestClose={ onClose }
			className="wml-detail wml-detail-panel"
			overlayClassName="wml-detail-overlay"
		>
			<div className="wml-detail-layout">
				<div className="wml-detail-body">
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					{ ! error && ! detail && <Spinner /> }
					{ detail && (
						<DetailBody
							detail={ detail }
							preview={ preview }
							onOpenEmail={ onOpenEmail }
							tab={ tab }
							onTab={ setTab }
						/>
					) }
				</div>
				<div className="wml-detail-footer">
					<div className="wml-detail-nav">
						<Button
							__next40pxDefaultSize
							variant="secondary"
							disabled={ ! onPrevious }
							accessibleWhenDisabled
							onClick={ () => onPrevious?.() }
						>
							{ __( '‹ Previous', 'wpv-wml' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							disabled={ ! onNext }
							accessibleWhenDisabled
							onClick={ () => onNext?.() }
						>
							{ __( 'Next ›', 'wpv-wml' ) }
						</Button>
						{ position && (
							<span className="wml-detail-position">
								{ sprintf(
									/* translators: 1: this email's place on the page, 2: emails on the page. */
									__( '%1$d of %2$d', 'wpv-wml' ),
									position.index,
									position.count
								) }
							</span>
						) }
					</div>
					{ detail && ! detail.read_only && (
						<div className="wml-detail-actions">
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								isDestructive
								onClick={ () => onDelete( detail ) }
							>
								{ __( 'Delete', 'wpv-wml' ) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								disabled={ replayBlocker( detail ) !== null }
								accessibleWhenDisabled
								onClick={ () => onReplay( 'forward', detail ) }
							>
								{ __( 'Forward', 'wpv-wml' ) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="primary"
								disabled={ replayBlocker( detail ) !== null }
								accessibleWhenDisabled
								onClick={ () => onReplay( 'resend', detail ) }
							>
								{ __( 'Resend', 'wpv-wml' ) }
							</Button>
						</div>
					) }
				</div>
			</div>
		</Modal>
	);
}

/*
 * The scrolling part: a summary line, any notice that must not be missed
 * (a failure, the old table, why it cannot be resent), then the tabs.
 */
function DetailBody( {
	detail,
	preview,
	onOpenEmail,
	tab,
	onTab,
}: {
	detail: Detail;
	preview: string | null;
	onOpenEmail?: ( id: number ) => void;
	tab: string;
	onTab: ( name: string ) => void;
} ) {
	const status = rowStatus( detail );
	const history = detail.history;
	const historyCount = history
		? history.replays.length + ( history.origin ? 1 : 0 )
		: 0;
	const attachmentCount = detail.attachments.length + detail.embeds.length;

	const tabs = [
		{ name: 'message', title: __( 'Message', 'wpv-wml' ) },
		{ name: 'details', title: __( 'Details', 'wpv-wml' ) },
		{
			name: 'headers',
			title: sprintf(
				/* translators: %d: number of headers. */
				__( 'Headers (%d)', 'wpv-wml' ),
				detail.headers.length
			),
		},
		{
			name: 'attachments',
			title: sprintf(
				/* translators: %d: number of attachments. */
				__( 'Attachments (%d)', 'wpv-wml' ),
				attachmentCount
			),
		},
		{
			name: 'history',
			title: sprintf(
				/* translators: %d: number of resends and forwards. */
				__( 'History (%d)', 'wpv-wml' ),
				historyCount
			),
		},
	];

	return (
		<>
			<p className="wml-detail-summary">
				<span>{ detail.recipients.join( ', ' ) }</span>
				<span>{ detail.date ?? __( 'Unknown', 'wpv-wml' ) }</span>
				<StatusBadge status={ status } />
			</p>
			{ detail.read_only && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This email is in the old table, which is read-only. It was logged by an earlier version that did not record its source or failures.',
						'wpv-wml'
					) }
				</Notice>
			) }
			{ ( status.tone === 'error' || status.tone === 'warning' ) && (
				<Notice
					status={ status.tone === 'error' ? 'error' : 'warning' }
					isDismissible={ false }
				>
					{ status.detail }
				</Notice>
			) }
			{ ! detail.read_only && replayBlocker( detail ) && (
				<Notice status="warning" isDismissible={ false }>
					{ blockerText( replayBlocker( detail ) ?? '' ) }
				</Notice>
			) }
			<TabPanel
				className="wml-detail-tabs"
				tabs={ tabs }
				initialTabName={ tab }
				onSelect={ onTab }
			>
				{ ( shown ) => (
					<DetailTab
						name={ shown.name }
						detail={ detail }
						preview={ preview }
						onOpenEmail={ onOpenEmail }
					/>
				) }
			</TabPanel>
		</>
	);
}

function DetailTab( {
	name,
	detail,
	preview,
	onOpenEmail,
}: {
	name: string;
	detail: Detail;
	preview: string | null;
	onOpenEmail?: ( id: number ) => void;
} ) {
	const notLogged = (
		<p className="wml-not-logged">
			{ __(
				'Content not logged (privacy rule): the message, headers and attachments of this email were not stored.',
				'wpv-wml'
			) }
		</p>
	);
	switch ( name ) {
		case 'details':
			return (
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
			);
		case 'headers':
			if ( detail.content_not_logged ) {
				return notLogged;
			}
			return detail.headers.length === 0 ? (
				<p>{ __( 'None', 'wpv-wml' ) }</p>
			) : (
				<pre className="wml-headers">
					{ detail.headers.join( '\n' ) }
				</pre>
			);
		case 'attachments':
			return detail.content_not_logged ? (
				notLogged
			) : (
				<Attachments detail={ detail } />
			);
		case 'history':
			return detail.history ? (
				<ReplayHistory
					history={ detail.history }
					onOpenEmail={ onOpenEmail }
				/>
			) : (
				<p>{ __( 'No resends or forwards.', 'wpv-wml' ) }</p>
			);
		default:
			if ( detail.content_not_logged ) {
				return notLogged;
			}
			return preview ? (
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
			);
	}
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
		return <p>{ __( 'No resends or forwards.', 'wpv-wml' ) }</p>;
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
 * The attachments and inline images of an email whose content was logged.
 */
function Attachments( { detail }: { detail: Detail } ) {
	return (
		<>
			{ detail.attachments.length === 0 && detail.embeds.length === 0 ? (
				<p>{ __( 'None', 'wpv-wml' ) }</p>
			) : (
				<ul className="wml-attachments">
					{ detail.attachments.map( ( attachment, index ) => (
						<li key={ `a${ index }` }>
							{ attachment.exists ? (
								<>
									<a
										href={ attachmentUrl( detail, index ) }
										target="_blank"
										rel="noopener noreferrer"
									>
										{ attachment.name }
										<span className="screen-reader-text">
											{ __(
												'(opens in a new tab)',
												'wpv-wml'
											) }
										</span>
									</a>{ ' ' }
									{ sprintf(
										/* translators: %s: file state. */
										__( '(%s)', 'wpv-wml' ),
										attachmentNote( attachment )
									) }
								</>
							) : (
								sprintf(
									/* translators: 1: file name, 2: file state. */
									__( '%1$s (%2$s)', 'wpv-wml' ),
									attachment.name,
									attachmentNote( attachment )
								)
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
						'Attachments are not copied into the log: it keeps a link to each file in the uploads folder. If a file is deleted from the site, this email can no longer be resent or forwarded. Files added when forwarding are kept by WP Mail Log until the email is deleted.',
						'wpv-wml'
					) }
				</p>
			) }
		</>
	);
}

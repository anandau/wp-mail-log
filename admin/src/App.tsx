import {
	Button,
	Flex,
	FlexItem,
	Notice,
	SearchControl,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
	PAGE_SIZES,
	deleteEmail,
	errorMessage,
	fetchDetail,
	fetchList,
	replayBlocker,
	type Detail,
	type ListPage,
	type ListStatus,
	type ReplayResult,
	type Summary,
} from './api';
import {
	BULK_RESEND_LIMIT,
	BulkResendDialog,
} from './components/BulkResendDialog';
import { ConfirmDelete } from './components/ConfirmDelete';
import { EmailDetail, blockerText } from './components/EmailDetail';
import { ExportDialog } from './components/ExportDialog';
import { FailurePanel } from './components/FailurePanel';
import { Filters } from './components/Filters';
import { LogTable, rowKey } from './components/LogTable';
import { Pager } from './components/Pager';
import { ReplayDialog } from './components/ReplayDialog';
import {
	EMPTY_FILTERS,
	chips,
	fromUrl,
	panelCount,
	panelOf,
	toQuery,
	toUrl,
	withoutChip,
	type ListFilters,
	type PanelFilters,
} from './listState';

interface Message {
	status: 'success' | 'error';
	text: string;
}

const SEARCH_DELAY = 400;

function statusLabel( status: ListStatus ): string {
	switch ( status ) {
		case 'logged':
			return __( 'Logged', 'wpv-wml' );
		case 'failed':
			return __( 'Failed', 'wpv-wml' );
		case 'old':
			return __( 'Old table', 'wpv-wml' );
		default:
			return __( 'All', 'wpv-wml' );
	}
}

const TABS: ListStatus[] = [ 'all', 'logged', 'failed', 'old' ];

type BulkAction = '' | 'resend' | 'delete';

function initialFilters(): ListFilters {
	return typeof window === 'undefined'
		? EMPTY_FILTERS
		: fromUrl( window.location.search );
}

/*
 * The email log screen (checkpoint 1E, layout D45). Quick search and status
 * tabs are always shown; the full filter builder is folded behind the
 * Filters button, and whatever is applied shows as removable chips. Filters
 * are kept in the page address. Each row carries its own actions.
 *
 * Pages use WordPress's own pagination above and below the list (D62):
 * first, previous, a page number to type, next, last. The total can briefly
 * undercount new emails (LogList caches it), so it is never taken as proof
 * that no later page exists: a full page always offers "Next page". Selections only ever hold rows
 * of the page last loaded, and rows cannot be selected or deleted while
 * another page is loading.
 */
export function App() {
	const [ filters, setFilters ] = useState< ListFilters >( initialFilters );
	const [ searchText, setSearchText ] = useState( filters.search );
	const [ panelOpen, setPanelOpen ] = useState( false );
	const [ replay, setReplay ] = useState< {
		mode: 'resend' | 'forward';
		email: Detail;
		token: number;
	} | null >( null );
	// Every replay entry point takes a new token; a detail load that finishes
	// after a newer one started (or after Cancel) is dropped, and the dialog is
	// keyed by the token so no confirmation state carries over between emails.
	const replayToken = useRef( 0 );
	const openReplay = (
		next: { mode: 'resend' | 'forward'; email: Detail } | null
	) => {
		replayToken.current++;
		setReplay( next ? { ...next, token: replayToken.current } : null );
	};
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState< number >( PAGE_SIZES[ 0 ] );
	const [ reload, setReload ] = useState( 0 );
	const [ list, setList ] = useState< ListPage | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ selected, setSelected ] = useState< Set< number > >( new Set() );
	const [ bulk, setBulk ] = useState< BulkAction >( '' );
	const [ open, setOpen ] = useState< Summary | null >( null );
	const [ pendingDelete, setPendingDelete ] = useState< Summary[] | null >(
		null
	);
	const [ deleting, setDeleting ] = useState( false );
	const [ bulkResend, setBulkResend ] = useState< Summary[] | null >( null );
	const [ exporting, setExporting ] = useState( false );
	const exportBase = window.wmlAdmin?.exportUrl ?? '';
	const [ message, setMessage ] = useState< Message | null >( null );
	const request = useRef( 0 );

	useEffect( () => {
		const id = ++request.current;
		setLoading( true );
		setLoadError( null );
		fetchList( toQuery( filters, page, perPage ) ).then(
			( loaded ) => {
				if ( id !== request.current ) {
					return;
				}
				const shown = new Set(
					loaded.items
						.filter( ( item ) => ! item.read_only )
						.map( ( item ) => item.id )
				);
				setSelected( ( current ) => {
					const kept = [ ...current ].filter( ( key ) =>
						shown.has( key )
					);
					return kept.length === current.size
						? current
						: new Set( kept );
				} );
				setList( loaded );
				setLoading( false );
			},
			( failure: unknown ) => {
				if ( id !== request.current ) {
					return;
				}
				setLoadError(
					errorMessage(
						failure,
						__( 'The email log could not be loaded.', 'wpv-wml' )
					)
				);
				setLoading( false );
			}
		);
	}, [ filters, page, perPage, reload ] );

	// A link such as the test email's (Phase 2, 2B) opens one email by its ID.
	useEffect( () => {
		const url = new URL( window.location.href );
		const linked = url.searchParams.get( 'wml_email' ) ?? '';
		if ( ! /^[1-9][0-9]*$/.test( linked ) ) {
			return;
		}
		url.searchParams.delete( 'wml_email' );
		window.history.replaceState( window.history.state, '', url.toString() );
		fetchDetail( { type: 'email', id: Number( linked ) } ).then(
			( loaded ) => setOpen( loaded ),
			( failure: unknown ) =>
				setMessage( {
					status: 'error',
					text: errorMessage(
						failure,
						__( 'The email could not be loaded.', 'wpv-wml' )
					),
				} )
		);
	}, [] );

	// Keep the applied filters in the page address (D45).
	useEffect( () => {
		const next = toUrl( window.location.href, filters );
		if ( next !== window.location.href ) {
			window.history.replaceState( window.history.state, '', next );
		}
	}, [ filters ] );

	const applyFilters = useCallback( ( next: ListFilters ) => {
		setFilters( next );
		setPage( 1 );
		setSelected( new Set() );
	}, [] );

	// The search box applies after a short pause in typing.
	useEffect( () => {
		if ( searchText.trim() === filters.search.trim() ) {
			return;
		}
		const timer = window.setTimeout(
			() => applyFilters( { ...filters, search: searchText } ),
			SEARCH_DELAY
		);
		return () => window.clearTimeout( timer );
	}, [ searchText, filters, applyFilters ] );

	const items = list?.items ?? [];
	const last = ( page - 1 ) * perPage + items.length;
	const total = Math.max( list?.total ?? 0, last );
	const hasOlder =
		items.length > 0 && ( items.length === perPage || last < total );
	const picked = items.filter(
		( item ) => ! item.read_only && selected.has( item.id )
	);
	const applied = chips( filters );
	const openIndex = open
		? items.findIndex( ( item ) => rowKey( item ) === rowKey( open ) )
		: -1;
	const narrowed =
		applied.length > 0 || filters.status !== 'all' || !! filters.requestId;

	const applyPanel = ( panel: PanelFilters ) => {
		applyFilters( { ...filters, ...panelOf( panel ) } );
		setPanelOpen( false );
	};

	const toggle = ( id: number, checked: boolean ) =>
		setSelected( ( current ) => {
			const next = new Set( current );
			if ( checked ) {
				next.add( id );
			} else {
				next.delete( id );
			}
			return next;
		} );

	const toggleAll = ( checked: boolean ) =>
		setSelected(
			checked
				? new Set(
						items
							.filter( ( item ) => ! item.read_only )
							.map( ( item ) => item.id )
				  )
				: new Set()
		);

	const showRequest = ( id: string | null ) => {
		applyFilters( { ...filters, requestId: id } );
		setOpen( null );
	};

	const showStatus = ( status: ListStatus ) =>
		applyFilters( { ...filters, status } );

	// "Old table" only while the old table exists (beta test bug 1); the latest
	// list response wins over the value from page load. Kept while selected.
	const oldAvailable =
		list?.old_available ?? window.wmlAdmin?.hasOldTable ?? true;
	const tabs = TABS.filter(
		( status ) =>
			status !== 'old' || oldAvailable || filters.status === 'old'
	);

	const clearAll = ( status: ListStatus = filters.status ) => {
		setSearchText( '' );
		applyFilters( { ...EMPTY_FILTERS, status } );
	};

	// Resend or forward straight from a row: the email is loaded first, and
	// one that cannot be replayed says why instead of opening the dialog.
	const replayRow = async ( item: Summary, mode: 'resend' | 'forward' ) => {
		const token = ++replayToken.current;
		setReplay( null );
		try {
			const email = await fetchDetail( item );
			if ( token !== replayToken.current ) {
				return;
			}
			const blocker = replayBlocker( email );
			if ( blocker ) {
				setMessage( {
					status: 'error',
					text:
						blocker === 'read_only'
							? __(
									'Emails in the old table are read-only.',
									'wpv-wml'
							  )
							: blockerText( blocker ),
				} );
				return;
			}
			setReplay( { mode, email, token } );
		} catch ( failure ) {
			if ( token !== replayToken.current ) {
				return;
			}
			setMessage( {
				status: 'error',
				text: errorMessage(
					failure,
					__( 'The email could not be loaded.', 'wpv-wml' )
				),
			} );
		}
	};

	const replayDone = ( result: ReplayResult ) => {
		const mode = result.type;
		openReplay( null );
		setOpen( null );
		if ( result.sent ) {
			setMessage( {
				status: 'success',
				text:
					mode === 'resend'
						? __(
								'WordPress accepted the resent email for sending. This does not confirm delivery.',
								'wpv-wml'
						  )
						: __(
								'WordPress accepted the forwarded email for sending. This does not confirm delivery.',
								'wpv-wml'
						  ),
			} );
		} else {
			setMessage( {
				status: 'error',
				text: __(
					'WordPress reported that the email could not be sent.',
					'wpv-wml'
				),
			} );
		}
		setReload( ( current ) => current + 1 );
	};

	const go = ( to: number ) => {
		setPage( to );
		setSelected( new Set() );
	};

	const runBulk = () => {
		if ( picked.length === 0 ) {
			return;
		}
		if ( bulk === 'delete' ) {
			setPendingDelete( picked );
		}
		if ( bulk === 'resend' ) {
			if ( picked.length > BULK_RESEND_LIMIT ) {
				setMessage( {
					status: 'error',
					text: sprintf(
						/* translators: %d: most emails resent at once. */
						__(
							'Select at most %d emails to resend at once.',
							'wpv-wml'
						),
						BULK_RESEND_LIMIT
					),
				} );
				return;
			}
			setBulkResend( picked );
		}
	};

	const runDelete = async ( rows: Summary[] ) => {
		const ids = rows
			.filter( ( row ) => ! row.read_only )
			.map( ( row ) => row.id );
		setDeleting( true );
		let failed = 0;
		for ( const id of ids ) {
			try {
				await deleteEmail( id );
			} catch {
				failed++;
			}
		}
		const deleted = ids.length - failed;
		setDeleting( false );
		setPendingDelete( null );
		setSelected( new Set() );
		setBulk( '' );
		if ( open && ids.includes( open.id ) && ! open.read_only ) {
			setOpen( null );
		}
		setMessage(
			failed === 0
				? {
						status: 'success',
						text: sprintf(
							/* translators: %d: number of emails. */
							_n(
								'%d email deleted.',
								'%d emails deleted.',
								deleted,
								'wpv-wml'
							),
							deleted
						),
				  }
				: {
						status: 'error',
						text: sprintf(
							/* translators: 1: emails deleted, 2: emails not deleted. */
							__(
								'%1$d deleted, %2$d could not be deleted. Reload the list and try again.',
								'wpv-wml'
							),
							deleted,
							failed
						),
				  }
		);
		setReload( ( current ) => current + 1 );
	};

	const count = panelCount( filters );

	return (
		<div className="wml-admin">
			<div className="wml-header">
				<h1 className="wp-heading-inline">
					{ __( 'Email Logs', 'wpv-wml' ) }
				</h1>
				<div className="wml-search">
					<SearchControl
						__nextHasNoMarginBottom
						label={ __( 'Search To or Subject', 'wpv-wml' ) }
						placeholder={ __( 'Search To or Subject', 'wpv-wml' ) }
						value={ searchText }
						onChange={ ( value ) => setSearchText( value ?? '' ) }
					/>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						className="wml-filters-toggle"
						aria-expanded={ panelOpen }
						aria-controls="wml-filters"
						onClick={ () => setPanelOpen( ! panelOpen ) }
					>
						{ __( 'Filters', 'wpv-wml' ) }
						{ count > 0 && (
							<span className="wml-count">
								<span aria-hidden="true">{ count }</span>
								<span className="screen-reader-text">
									{ sprintf(
										/* translators: %d: number of filters. */
										_n(
											'(%d filter on)',
											'(%d filters on)',
											count,
											'wpv-wml'
										),
										count
									) }
								</span>
							</span>
						) }
					</Button>
					{ exportBase && (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							className="wml-export"
							onClick={ () => setExporting( true ) }
						>
							{ __( 'Export', 'wpv-wml' ) }
						</Button>
					) }
				</div>
			</div>

			<FailurePanel
				reload={ reload }
				onShowRequest={ showRequest }
				onShowFailed={ () => showStatus( 'failed' ) }
			/>

			<ul
				className="subsubsub wml-tabs"
				aria-label={ __( 'Status', 'wpv-wml' ) }
			>
				{ tabs.map( ( status, index ) => (
					<li key={ status }>
						<Button
							variant="link"
							className={
								status === 'failed' ? 'wml-tab-failed' : ''
							}
							aria-current={
								filters.status === status ? 'true' : undefined
							}
							onClick={ () => showStatus( status ) }
						>
							{ statusLabel( status ) }
						</Button>
						{ index < tabs.length - 1 && (
							<span className="wml-tab-sep" aria-hidden="true">
								|
							</span>
						) }
					</li>
				) ) }
			</ul>

			{ panelOpen && (
				<Filters
					oldTable={ oldAvailable }
					applied={ filters }
					onApply={ applyPanel }
					onClose={ () => setPanelOpen( false ) }
				/>
			) }

			{ applied.length > 0 && (
				<ul
					className="wml-chips"
					aria-label={ __( 'Filters on', 'wpv-wml' ) }
				>
					{ applied.map( ( chip ) => (
						<li key={ chip.key } className="wml-chip">
							<span>{ chip.label }</span>
							<Button
								size="small"
								icon="no-alt"
								label={ sprintf(
									/* translators: %s: a filter. */
									__( 'Remove filter: %s', 'wpv-wml' ),
									chip.label
								) }
								onClick={ () => {
									if ( chip.key === 'search' ) {
										setSearchText( '' );
									}
									applyFilters(
										withoutChip( filters, chip.key )
									);
								} }
							/>
						</li>
					) ) }
					{ applied.length > 1 && (
						<li>
							<Button variant="link" onClick={ () => clearAll() }>
								{ __( 'Clear all', 'wpv-wml' ) }
							</Button>
						</li>
					) }
				</ul>
			) }

			{ filters.requestId && (
				<Notice
					status="info"
					isDismissible={ false }
					className="wml-request-filter"
					actions={ [
						{
							label: __( 'Show all emails', 'wpv-wml' ),
							onClick: () => showRequest( null ),
						},
					] }
				>
					{ __(
						'Showing only the emails logged in the request where the failure happened.',
						'wpv-wml'
					) }
				</Notice>
			) }

			{ message && (
				<Notice
					status={ message.status }
					onRemove={ () => setMessage( null ) }
				>
					{ message.text }
				</Notice>
			) }

			<Flex className="wml-toolbar" justify="space-between" wrap>
				<FlexItem>
					<Flex gap={ 2 } align="center" wrap>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Bulk actions', 'wpv-wml' ) }
							hideLabelFromVision
							value={ bulk }
							options={
								[
									{
										label: __( 'Bulk actions', 'wpv-wml' ),
										value: '',
									},
									{
										label: __( 'Resend', 'wpv-wml' ),
										value: 'resend',
									},
									{
										label: __( 'Delete', 'wpv-wml' ),
										value: 'delete',
									},
								] as { label: string; value: string }[]
							}
							onChange={ ( value: string ) =>
								setBulk( value as BulkAction )
							}
						/>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							disabled={
								loading || bulk === '' || picked.length === 0
							}
							onClick={ runBulk }
						>
							{ __( 'Apply', 'wpv-wml' ) }
						</Button>
						{ picked.length > 0 && (
							<span className="wml-selected">
								{ sprintf(
									/* translators: %d: number of selected emails. */
									_n(
										'%d selected',
										'%d selected',
										picked.length,
										'wpv-wml'
									),
									picked.length
								) }{ ' ' }
								<Button
									variant="link"
									onClick={ () => setSelected( new Set() ) }
								>
									{ __( 'Clear selection', 'wpv-wml' ) }
								</Button>
							</span>
						) }
					</Flex>
				</FlexItem>
				<FlexItem>
					<Flex gap={ 2 } align="center" wrap>
						{ loading && <Spinner /> }
						{ list && (
							<Pager
								position="top"
								page={ page }
								perPage={ perPage }
								total={ total }
								hasNext={ hasOlder }
								disabled={ loading }
								onGo={ go }
							/>
						) }
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Per page', 'wpv-wml' ) }
							hideLabelFromVision
							value={ String( perPage ) }
							options={ PAGE_SIZES.map( ( size ) => ( {
								label: sprintf(
									/* translators: %d: emails per page. */
									__( '%d per page', 'wpv-wml' ),
									size
								),
								value: String( size ),
							} ) ) }
							onChange={ ( size ) => {
								setPerPage( Number( size ) );
								go( 1 );
							} }
						/>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							icon="update"
							label={ __( 'Refresh', 'wpv-wml' ) }
							showTooltip
							disabled={ loading }
							onClick={ () =>
								setReload( ( current ) => current + 1 )
							}
						/>
					</Flex>
				</FlexItem>
			</Flex>

			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }

			{ ! loadError && list && (
				<LogTable
					items={ items }
					selected={ selected }
					onToggle={ toggle }
					onToggleAll={ toggleAll }
					disabled={ loading }
					onOpen={ setOpen }
					openKey={ open ? rowKey( open ) : null }
					onReplay={ replayRow }
					empty={
						loading ? null : (
							<span className="wml-empty">
								{ page > 1 && (
									<>
										{ __(
											'There are no emails on this page.',
											'wpv-wml'
										) }{ ' ' }
										<Button
											variant="link"
											onClick={ () => go( 1 ) }
										>
											{ __(
												'Go to the first page',
												'wpv-wml'
											) }
										</Button>
									</>
								) }
								{ page === 1 &&
									( narrowed ? (
										<>
											{ __(
												'No emails found.',
												'wpv-wml'
											) }{ ' ' }
											<Button
												variant="link"
												onClick={ () =>
													clearAll( 'all' )
												}
											>
												{ __(
													'Show all emails',
													'wpv-wml'
												) }
											</Button>
										</>
									) : (
										__(
											'No emails have been logged yet.',
											'wpv-wml'
										)
									) ) }
							</span>
						)
					}
					onDelete={ ( item ) => setPendingDelete( [ item ] ) }
				/>
			) }

			{ /* Always shown once loaded, as in core, so a focused control is never removed (PR #63 F1). */ }
			{ list && (
				<div className="wml-pager-bottom">
					<Pager
						position="bottom"
						page={ page }
						perPage={ perPage }
						total={ total }
						hasNext={ hasOlder }
						disabled={ loading }
						onGo={ go }
					/>
				</div>
			) }

			{ open && (
				<EmailDetail
					item={ open }
					position={
						openIndex >= 0
							? { index: openIndex + 1, count: items.length }
							: undefined
					}
					onClose={ () => setOpen( null ) }
					onPrevious={
						openIndex > 0
							? () => setOpen( items[ openIndex - 1 ] ?? null )
							: undefined
					}
					onNext={
						openIndex >= 0 && openIndex < items.length - 1
							? () => setOpen( items[ openIndex + 1 ] ?? null )
							: undefined
					}
					onDelete={ ( item ) => setPendingDelete( [ item ] ) }
					onOpenEmail={ ( id ) =>
						fetchDetail( { type: 'email', id } ).then(
							( loaded ) => setOpen( loaded ),
							( failure: unknown ) =>
								setMessage( {
									status: 'error',
									text: errorMessage(
										failure,
										__(
											'The email could not be loaded.',
											'wpv-wml'
										)
									),
								} )
						)
					}
					onReplay={ ( mode, email ) =>
						openReplay( { mode, email } )
					}
				/>
			) }

			{ replay && (
				<ReplayDialog
					key={ replay.token }
					mode={ replay.mode }
					email={ replay.email }
					onDone={ replayDone }
					onCancel={ () => openReplay( null ) }
				/>
			) }

			{ exporting && (
				<ExportDialog
					base={ exportBase }
					query={ toQuery( filters, 1, perPage ) }
					total={ total }
					onClose={ () => setExporting( false ) }
				/>
			) }
			{ bulkResend && (
				<BulkResendDialog
					rows={ bulkResend }
					onCancel={ () => setBulkResend( null ) }
					onDone={ () => {
						setBulkResend( null );
						setSelected( new Set() );
						setBulk( '' );
						setReload( ( current ) => current + 1 );
					} }
				/>
			) }

			{ pendingDelete && (
				<ConfirmDelete
					rows={ pendingDelete }
					busy={ deleting }
					onCancel={ () => setPendingDelete( null ) }
					onConfirm={ () => runDelete( pendingDelete ) }
				/>
			) }
		</div>
	);
}

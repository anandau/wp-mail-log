import {
	Button,
	Flex,
	FlexItem,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
	PAGE_SIZES,
	deleteEmail,
	errorMessage,
	fetchList,
	type Detail,
	type ListPage,
	type ReplayResult,
	type Summary,
} from './api';
import { ConfirmDelete } from './components/ConfirmDelete';
import { EmailDetail } from './components/EmailDetail';
import { FailurePanel } from './components/FailurePanel';
import {
	EMPTY_FILTERS,
	Filters,
	type FilterValues,
} from './components/Filters';
import { LogTable } from './components/LogTable';
import { ReplayDialog } from './components/ReplayDialog';

interface Message {
	status: 'success' | 'error';
	text: string;
}

/*
 * The email log screen (checkpoint 1E). Pages are reached one step at a
 * time ("Newer" and "Older"), so no request jumps deep into a large log.
 *
 * The total can briefly undercount new emails (LogList caches it), so it is
 * never taken as proof that no older page exists: a full page always offers
 * "Older". Selections only ever hold rows of the page last loaded, and rows
 * cannot be selected or deleted while another page is loading.
 */
export function App() {
	const [ filters, setFilters ] = useState< FilterValues >( EMPTY_FILTERS );
	const [ requestId, setRequestId ] = useState< string | null >( null );
	const [ replay, setReplay ] = useState< {
		mode: 'resend' | 'forward';
		email: Detail;
	} | null >( null );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState< number >( PAGE_SIZES[ 0 ] );
	const [ reload, setReload ] = useState( 0 );
	const [ list, setList ] = useState< ListPage | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ selected, setSelected ] = useState< Set< number > >( new Set() );
	const [ open, setOpen ] = useState< Summary | null >( null );
	const [ pendingDelete, setPendingDelete ] = useState< Summary[] | null >(
		null
	);
	const [ deleting, setDeleting ] = useState( false );
	const [ message, setMessage ] = useState< Message | null >( null );
	const request = useRef( 0 );

	useEffect( () => {
		const id = ++request.current;
		setLoading( true );
		setLoadError( null );
		fetchList( { ...filters, requestId, page, perPage } ).then(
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
	}, [ filters, requestId, page, perPage, reload ] );

	const items = list?.items ?? [];
	const first = items.length === 0 ? 0 : ( page - 1 ) * perPage + 1;
	const last = ( page - 1 ) * perPage + items.length;
	const total = Math.max( list?.total ?? 0, last );
	const hasOlder =
		items.length > 0 && ( items.length === perPage || last < total );
	const toDelete = items.filter(
		( item ) => ! item.read_only && selected.has( item.id )
	);

	const applyFilters = useCallback( ( values: FilterValues ) => {
		setFilters( values );
		setPage( 1 );
		setSelected( new Set() );
	}, [] );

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
		setRequestId( id );
		setPage( 1 );
		setSelected( new Set() );
		setOpen( null );
	};

	const replayDone = ( result: ReplayResult ) => {
		const mode = result.type;
		setReplay( null );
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

	return (
		<div className="wml-admin">
			<h1 className="wp-heading-inline">
				{ __( 'Email Logs', 'wpv-wml' ) }
			</h1>
			<Notice
				status="info"
				isDismissible={ false }
				className="wml-delivery-note"
			>
				{ __(
					'“Logged” means WordPress handed the email to your site’s mail system. It does not confirm the email reached the inbox: the mail server or the recipient’s provider can still reject it or mark it as spam.',
					'wpv-wml'
				) }
			</Notice>

			<FailurePanel reload={ reload } onShowRequest={ showRequest } />

			<Filters applied={ filters } onApply={ applyFilters } />

			{ requestId && (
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
					<Button
						__next40pxDefaultSize
						variant="secondary"
						isDestructive
						disabled={ loading || toDelete.length === 0 }
						onClick={ () => setPendingDelete( toDelete ) }
					>
						{ sprintf(
							/* translators: %d: number of selected emails. */
							__( 'Delete selected (%d)', 'wpv-wml' ),
							toDelete.length
						) }
					</Button>
				</FlexItem>
				<FlexItem>
					<Flex gap={ 2 } align="center">
						<span aria-live="polite">
							{ loading && <Spinner /> }
							{ ! loading &&
								sprintf(
									/* translators: 1: first row, 2: last row, 3: total emails. */
									__( '%1$d–%2$d of %3$d', 'wpv-wml' ),
									first,
									last,
									total
								) }
						</span>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							disabled={ loading || page <= 1 }
							onClick={ () => go( page - 1 ) }
						>
							{ __( 'Newer', 'wpv-wml' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							disabled={ loading || ! hasOlder }
							onClick={ () => go( page + 1 ) }
						>
							{ __( 'Older', 'wpv-wml' ) }
						</Button>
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
							disabled={ loading }
							onClick={ () =>
								setReload( ( current ) => current + 1 )
							}
						>
							{ __( 'Refresh', 'wpv-wml' ) }
						</Button>
					</Flex>
				</FlexItem>
			</Flex>

			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }

			{ ! loadError && list && items.length === 0 && ! loading && (
				<p className="wml-empty">
					{ page > 1 &&
						__(
							'There are no older emails. Use “Newer” to go back.',
							'wpv-wml'
						) }
					{ page === 1 &&
						( filters === EMPTY_FILTERS && ! requestId
							? __( 'No emails have been logged yet.', 'wpv-wml' )
							: __(
									'No emails match these filters.',
									'wpv-wml'
							  ) ) }
				</p>
			) }

			{ items.length > 0 && (
				<LogTable
					items={ items }
					selected={ selected }
					onToggle={ toggle }
					onToggleAll={ toggleAll }
					disabled={ loading }
					onOpen={ setOpen }
				/>
			) }

			{ open && (
				<EmailDetail
					item={ open }
					onClose={ () => setOpen( null ) }
					onDelete={ ( item ) => setPendingDelete( [ item ] ) }
					onReplay={ ( mode, email ) => setReplay( { mode, email } ) }
				/>
			) }

			{ replay && (
				<ReplayDialog
					mode={ replay.mode }
					email={ replay.email }
					onDone={ replayDone }
					onCancel={ () => setReplay( null ) }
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

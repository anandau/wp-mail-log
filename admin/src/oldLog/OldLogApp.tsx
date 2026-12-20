import {
	Button,
	Flex,
	Notice,
	RadioControl,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { errorMessage } from '../api';
import {
	LARGE_LOG,
	deleteOldLog,
	fetchOldLog,
	migrationAction,
	readableSize,
	scopeCount,
	startCopy,
	type Migration,
	type OldLogState,
	type Scope,
} from './api';
import { DeleteOldLog } from './DeleteOldLog';

interface Message {
	status: 'success' | 'error' | 'warning';
	text: string;
}

/**
 * Pause between screen steps, so other requests are not starved.
 */
const STEP_PAUSE_MS = 300;

/**
 * Pause between checks while a pause, resume or cancel waits to be applied
 * (by a step here, or by the background run that holds the lock).
 */
const PENDING_PAUSE_MS = 2000;

/*
 * The old-log screen (D36). The old table stays read-only until the
 * administrator chooses: copy all, the last 30 or the last 7 days into the
 * new log, download it as CSV, delete it, or decide later. While a copy runs
 * and this screen is open, it asks the server for short steps; WP-Cron
 * continues without it.
 */
export function OldLogApp() {
	const [ state, setState ] = useState< OldLogState | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ message, setMessage ] = useState< Message | null >( null );
	const [ scope, setScope ] = useState< Scope >( 'all' );
	const [ busy, setBusy ] = useState( false );
	const [ stepError, setStepError ] = useState< string | null >( null );
	const [ confirming, setConfirming ] = useState( false );
	const mounted = useRef( true );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const load = useCallback( ( fresh = false ) => {
		setLoadError( null );
		fetchOldLog( fresh )
			.then( ( next ) => mounted.current && setState( next ) )
			.catch(
				( error ) =>
					mounted.current &&
					setLoadError(
						errorMessage(
							error,
							__( 'The old log could not be loaded.', 'wpv-wml' )
						)
					)
			);
	}, [] );

	useEffect( () => load(), [ load ] );

	const running = state?.migration?.status === 'running';
	const pending =
		( state?.migration?.status === 'running' ||
			state?.migration?.status === 'paused' ) &&
		!! state.migration.requested;

	// While a copy runs, or a request waits to be applied, keep stepping: a
	// step applies pending requests and copies the next rows.
	useEffect( () => {
		if ( ( ! running && ! pending ) || stepError ) {
			return undefined;
		}
		const timer = window.setTimeout(
			() => {
				migrationAction( 'step' )
					.then( ( next ) => mounted.current && setState( next ) )
					.catch(
						( error ) =>
							mounted.current &&
							setStepError(
								errorMessage(
									error,
									__(
										'The copy could not continue.',
										'wpv-wml'
									)
								)
							)
					);
			},
			running ? STEP_PAUSE_MS : PENDING_PAUSE_MS
		);
		return () => window.clearTimeout( timer );
	}, [ running, pending, stepError, state ] );

	const act = ( request: () => Promise< OldLogState >, done?: string ) => {
		setBusy( true );
		setMessage( null );
		request()
			.then( ( next ) => {
				if ( ! mounted.current ) {
					return;
				}
				setState( next );
				setStepError( null );
				// A request still waiting is shown in the progress, not as done.
				if ( done && ! next.migration?.requested ) {
					setMessage( { status: 'success', text: done } );
				}
			} )
			.catch(
				( error ) =>
					mounted.current &&
					setMessage( {
						status: 'error',
						text: errorMessage(
							error,
							__( 'The request failed. Try again.', 'wpv-wml' )
						),
					} )
			)
			.finally( () => mounted.current && setBusy( false ) );
	};

	const logUrl = window.wmlAdmin?.logUrl ?? '';

	if ( loadError ) {
		return (
			<div className="wml-admin wml-old-log">
				<h1>{ __( 'Old email log', 'wpv-wml' ) }</h1>
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
				<Button variant="secondary" onClick={ () => load() }>
					{ __( 'Try again', 'wpv-wml' ) }
				</Button>
			</div>
		);
	}
	if ( ! state ) {
		return (
			<div className="wml-admin wml-old-log">
				<h1>{ __( 'Old email log', 'wpv-wml' ) }</h1>
				<Spinner />
			</div>
		);
	}

	const numbers = state.old_log;
	const migration = state.migration;
	const active =
		migration?.status === 'running' || migration?.status === 'paused';
	const chosen = numbers ? scopeCount( numbers, scope ) : 0;
	const unfinished = ! numbers && state.cleanup_pending;
	// Every old email is already in the new log: nothing is left to copy.
	const allCopied = !! numbers && numbers.not_copied === 0 && ! active;

	return (
		<div className="wml-admin wml-old-log">
			<h1>{ __( 'Old email log', 'wpv-wml' ) }</h1>
			{ message && (
				<Notice
					status={ message.status }
					onRemove={ () => setMessage( null ) }
				>
					{ message.text }
				</Notice>
			) }
			{ unfinished && (
				<section className="wml-old-log-section">
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'The old log was deleted, but the plugin could not finish cleaning up after it. Until this is finished, going back to version 1.1.6 would not log emails.',
							'wpv-wml'
						) }
					</Notice>
					<Button
						__next40pxDefaultSize
						variant="primary"
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () =>
							act(
								deleteOldLog,
								__(
									'The old email log was deleted.',
									'wpv-wml'
								)
							)
						}
					>
						{ __( 'Finish deleting', 'wpv-wml' ) }
					</Button>
				</section>
			) }
			{ ! numbers && ! unfinished && ! state.old_log_absent && (
				<section className="wml-old-log-section">
					<Notice status="error" isDismissible={ false }>
						{ __(
							'The old log could not be read. Nothing was changed. Try again in a moment.',
							'wpv-wml'
						) }
					</Notice>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => load( true ) }
					>
						{ __( 'Try again', 'wpv-wml' ) }
					</Button>
				</section>
			) }
			{ ! numbers && ! unfinished && state.old_log_absent && (
				<section className="wml-old-log-section">
					<p>
						{ __(
							'There is no old email log on this site.',
							'wpv-wml'
						) }
					</p>
					{ logUrl && (
						<a href={ logUrl }>
							{ __( 'Go to the email log', 'wpv-wml' ) }
						</a>
					) }
				</section>
			) }
			{ numbers && (
				<>
					{ allCopied ? (
						<Notice status="success" isDismissible={ false }>
							{ numbers.total > 0
								? sprintf(
										/* translators: %s: number of emails. */
										_n(
											'The %s old email is now in the new log, so you no longer need the old log. You can download it as CSV for your records, then delete it.',
											'All %s old emails are now in the new log, so you no longer need the old log. You can download it as CSV for your records, then delete it.',
											numbers.total,
											'wpv-wml'
										),
										numbers.total.toLocaleString()
								  )
								: __(
										'The old log is empty, so you no longer need it. You can delete it.',
										'wpv-wml'
								  ) }
						</Notice>
					) : (
						<p>
							{ __(
								'WP Mail Log now keeps new emails in a new log. The log from version 1.1.6 is kept unchanged and read-only: its emails still show in the email log, marked "old log". Nothing changes until you choose below.',
								'wpv-wml'
							) }
						</p>
					) }
					<section
						className="wml-old-log-section"
						aria-labelledby="wml-old-log-numbers"
					>
						<h2 id="wml-old-log-numbers">
							{ __( 'What the old log holds', 'wpv-wml' ) }
						</h2>
						<dl className="wml-old-log-numbers">
							<dt>{ __( 'Old emails', 'wpv-wml' ) }</dt>
							<dd>{ numbers.total.toLocaleString() }</dd>
							<dt>
								{ __( 'From the last 30 days', 'wpv-wml' ) }
							</dt>
							<dd>{ numbers.last_30.toLocaleString() }</dd>
							<dt>{ __( 'From the last 7 days', 'wpv-wml' ) }</dt>
							<dd>{ numbers.last_7.toLocaleString() }</dd>
							<dt>{ __( 'Oldest email', 'wpv-wml' ) }</dt>
							<dd>
								{ numbers.oldest ?? __( 'Unknown', 'wpv-wml' ) }
							</dd>
							<dt>{ __( 'Approximate size', 'wpv-wml' ) }</dt>
							<dd>
								{ numbers.size_bytes === null
									? __( 'Unknown', 'wpv-wml' )
									: readableSize( numbers.size_bytes ) }
							</dd>
							<dt>
								{ __( 'Not in the new log yet', 'wpv-wml' ) }
							</dt>
							<dd>{ numbers.not_copied.toLocaleString() }</dd>
						</dl>
						<p className="description">
							{ sprintf(
								/* translators: %s: date and time, UTC. */
								__( 'Counted %s UTC.', 'wpv-wml' ),
								numbers.as_of_gmt
							) }{ ' ' }
							<Button
								variant="link"
								onClick={ () => load( true ) }
								disabled={ busy }
							>
								{ __( 'Count again', 'wpv-wml' ) }
							</Button>
						</p>
					</section>

					<section
						className="wml-old-log-section"
						aria-labelledby="wml-old-log-copy"
					>
						<h2 id="wml-old-log-copy">
							{ __( 'Copy into the new log', 'wpv-wml' ) }
						</h2>
						{ migration && (
							<Progress
								migration={ migration }
								expected={ scopeCount(
									numbers,
									migration.scope
								) }
							/>
						) }
						{ stepError && (
							<Notice status="error" isDismissible={ false }>
								{ stepError }{ ' ' }
								{ __(
									'The copy continues in the background; you can also retry here.',
									'wpv-wml'
								) }
							</Notice>
						) }
						{ allCopied && (
							<Flex justify="flex-start" gap={ 2 } wrap>
								<p>
									{ __(
										'Nothing is left to copy.',
										'wpv-wml'
									) }
								</p>
								{ logUrl && (
									<Button
										__next40pxDefaultSize
										variant="tertiary"
										href={ logUrl }
									>
										{ __(
											'Go to the email log',
											'wpv-wml'
										) }
									</Button>
								) }
							</Flex>
						) }
						{ ! allCopied && active && (
							<Flex justify="flex-start" gap={ 2 }>
								{ migration?.status === 'running' ? (
									<Button
										__next40pxDefaultSize
										variant="secondary"
										disabled={ busy }
										onClick={ () =>
											act( () =>
												migrationAction( 'pause' )
											)
										}
									>
										{ __( 'Pause', 'wpv-wml' ) }
									</Button>
								) : (
									<Button
										__next40pxDefaultSize
										variant="primary"
										disabled={ busy }
										onClick={ () =>
											act( () =>
												migrationAction( 'resume' )
											)
										}
									>
										{ __( 'Resume', 'wpv-wml' ) }
									</Button>
								) }
								{ stepError && (
									<Button
										__next40pxDefaultSize
										variant="secondary"
										onClick={ () => setStepError( null ) }
									>
										{ __( 'Retry', 'wpv-wml' ) }
									</Button>
								) }
								<Button
									__next40pxDefaultSize
									variant="tertiary"
									isDestructive
									disabled={ busy }
									onClick={ () =>
										act(
											() => migrationAction( 'cancel' ),
											__(
												'The copy was cancelled. Emails already copied stay in the new log.',
												'wpv-wml'
											)
										)
									}
								>
									{ __( 'Cancel copy', 'wpv-wml' ) }
								</Button>
							</Flex>
						) }
						{ ! allCopied && ! active && (
							<>
								<RadioControl
									label={ __(
										'Which emails to copy',
										'wpv-wml'
									) }
									selected={ scope }
									onChange={ ( value ) =>
										setScope( value as Scope )
									}
									options={ [
										{
											value: 'all',
											label: sprintf(
												/* translators: %s: number of emails. */
												__(
													'All old emails (%s)',
													'wpv-wml'
												),
												numbers.total.toLocaleString()
											),
										},
										{
											value: '30',
											label: sprintf(
												/* translators: %s: number of emails. */
												__(
													'The last 30 days (%s)',
													'wpv-wml'
												),
												numbers.last_30.toLocaleString()
											),
										},
										{
											value: '7',
											label: sprintf(
												/* translators: %s: number of emails. */
												__(
													'The last 7 days (%s)',
													'wpv-wml'
												),
												numbers.last_7.toLocaleString()
											),
										},
									] }
								/>
								{ chosen >= LARGE_LOG && (
									<Notice
										status="warning"
										isDismissible={ false }
									>
										{ sprintf(
											/* translators: %s: number of emails. */
											__(
												'%s emails is a large copy and may take a while. It continues in the background, and you can pause or cancel it at any time.',
												'wpv-wml'
											),
											chosen.toLocaleString()
										) }
									</Notice>
								) }
								<p className="description">
									{ __(
										'Emails already in the new log are not copied again. Copying does not change the old log.',
										'wpv-wml'
									) }
								</p>
								<Flex justify="flex-start" gap={ 2 } wrap>
									<Button
										__next40pxDefaultSize
										variant="primary"
										disabled={ busy }
										onClick={ () =>
											act( () => startCopy( scope ) )
										}
									>
										{ __(
											'Copy to the new log',
											'wpv-wml'
										) }
									</Button>
									<Button
										__next40pxDefaultSize
										variant="secondary"
										disabled={ busy }
										onClick={ () => setConfirming( true ) }
									>
										{ __(
											"I don't need the old log",
											'wpv-wml'
										) }
									</Button>
									{ logUrl && (
										<Button
											__next40pxDefaultSize
											variant="tertiary"
											href={ logUrl }
										>
											{ __( 'Decide later', 'wpv-wml' ) }
										</Button>
									) }
								</Flex>
							</>
						) }
					</section>

					<section
						className="wml-old-log-section"
						aria-labelledby="wml-old-log-download"
					>
						<h2 id="wml-old-log-download">
							{ __( 'Download or delete', 'wpv-wml' ) }
						</h2>
						<p>
							{ __(
								'The CSV file holds every old email as stored, including recipients and message text: keep it safe. It is a readable copy, not a backup that can be restored.',
								'wpv-wml'
							) }
						</p>
						<Flex justify="flex-start" gap={ 2 } wrap>
							{ state.csv_url && (
								<Button
									__next40pxDefaultSize
									variant="secondary"
									href={ state.csv_url }
								>
									{ __(
										'Download the old log as CSV',
										'wpv-wml'
									) }
								</Button>
							) }
							<Button
								__next40pxDefaultSize
								variant="secondary"
								isDestructive
								disabled={
									busy || migration?.status === 'running'
								}
								accessibleWhenDisabled
								onClick={ () => setConfirming( true ) }
							>
								{ __( 'Delete old log', 'wpv-wml' ) }
							</Button>
						</Flex>
						{ migration?.status === 'running' && (
							<p className="description">
								{ __(
									'Pause or cancel the copy before deleting the old log.',
									'wpv-wml'
								) }
							</p>
						) }
					</section>
				</>
			) }
			{ confirming && numbers && (
				<DeleteOldLog
					total={ numbers.total }
					busy={ busy }
					onCancel={ () => setConfirming( false ) }
					onConfirm={ () => {
						setConfirming( false );
						act(
							deleteOldLog,
							__( 'The old email log was deleted.', 'wpv-wml' )
						);
					} }
				/>
			) }
		</div>
	);
}

interface ProgressProps {
	migration: Migration;
	expected: number;
}

/*
 * Copy progress. Until the copy ends, the counted number for the scope is
 * the expected total (rows written later are left for another copy).
 */
function Progress( { migration, expected }: ProgressProps ) {
	const skipped =
		migration.skipped.copy_failed + migration.skipped.unreadable_date;
	const total = migration.in_scope ?? Math.max( expected, migration.handled );
	const status: Record< Migration[ 'status' ], string > = {
		running: __( 'Copying…', 'wpv-wml' ),
		paused: __( 'Paused', 'wpv-wml' ),
		done: __( 'Copy finished', 'wpv-wml' ),
		cancelled: __( 'Copy cancelled', 'wpv-wml' ),
	};

	const waiting: Record< NonNullable< Migration[ 'requested' ] >, string > = {
		paused: __( '(pausing…)', 'wpv-wml' ),
		running: __( '(resuming…)', 'wpv-wml' ),
		cancelled: __( '(cancelling…)', 'wpv-wml' ),
	};

	return (
		<div className="wml-old-log-progress">
			<p>
				<strong>{ status[ migration.status ] }</strong>
				{ migration.requested &&
					migration.requested !== migration.status &&
					' ' + waiting[ migration.requested ] }
			</p>
			{ ( migration.status === 'running' ||
				migration.status === 'paused' ) && (
				<progress
					className="wml-progress"
					max={ Math.max( total, 1 ) }
					value={ migration.handled }
					aria-label={ __( 'Copy progress', 'wpv-wml' ) }
				/>
			) }
			<p>
				{ sprintf(
					/* translators: 1: emails dealt with, 2: emails in scope. */
					__( '%1$s of %2$s emails dealt with:', 'wpv-wml' ),
					migration.handled.toLocaleString(),
					total.toLocaleString()
				) }{ ' ' }
				{ sprintf(
					/* translators: 1: copied, 2: already in the new log, 3: skipped. */
					__(
						'%1$s copied, %2$s already in the new log, %3$s skipped.',
						'wpv-wml'
					),
					migration.copied.toLocaleString(),
					migration.already_copied.toLocaleString(),
					skipped.toLocaleString()
				) }
			</p>
			{ skipped > 0 && (
				<p className="description">
					{ sprintf(
						/* translators: 1: emails that could not be copied, 2: emails without a readable date. */
						__(
							'Skipped emails stay in the old log and in the email list: %1$s could not be written, %2$s have no readable date.',
							'wpv-wml'
						),
						migration.skipped.copy_failed.toLocaleString(),
						migration.skipped.unreadable_date.toLocaleString()
					) }
				</p>
			) }
			{ migration.status === 'done' && (
				<p>
					{ migration.complete
						? sprintf(
								/* translators: %s: number of emails. */
								_n(
									'The %s email in the chosen range is accounted for.',
									'All %s emails in the chosen range are accounted for.',
									migration.in_scope ?? 0,
									'wpv-wml'
								),
								( migration.in_scope ?? 0 ).toLocaleString()
						  )
						: __(
								'The counts do not add up to the emails in the chosen range. Start the copy again to pick up the rest.',
								'wpv-wml'
						  ) }
				</p>
			) }
		</div>
	);
}

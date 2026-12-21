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
	type OldLogNumbers,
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

/** The wizard's steps (D48). */
export type WizardStep = 1 | 2 | 3 | 4;

/**
 * Where the administrator chose to go, for the steps the site's state allows
 * more than one of: back to Review, to the migration choices, or on to Clean
 * up without migrating.
 */
type Choice = 'review' | 'migrate' | 'cleanup' | null;

/**
 * The step the screen shows. It comes from the site's state first, so a
 * reload or another browser opens on the same step; the administrator's own
 * choice only picks between steps the state allows.
 *
 * @param state   The server's old-table state.
 * @param choice  What the administrator chose on this page, if anything.
 * @param deleted Whether the old table was deleted on this page.
 */
export function wizardStep(
	state: OldLogState,
	choice: Choice,
	deleted: boolean
): WizardStep {
	// An unfinished delete comes first: a delete accepted while a migration
	// was paused can drop the table yet leave the paused migration behind,
	// and only Clean up offers "Finish deleting".
	if ( state.cleanup_pending ) {
		return 3;
	}
	const status = state.migration?.status;
	if ( status === 'running' || status === 'paused' ) {
		return 2;
	}
	if ( ! state.old_log ) {
		return deleted || state.old_log_absent ? 4 : 1;
	}
	if ( choice === 'review' ) {
		return 1;
	}
	if ( choice === 'migrate' ) {
		return allMigrated( state.old_log ) ? 3 : 2;
	}
	if ( choice === 'cleanup' ) {
		return 3;
	}
	// A finished or cancelled migration, or nothing left to migrate: Clean up.
	if ( status === 'done' || status === 'cancelled' ) {
		return 3;
	}
	return allMigrated( state.old_log ) ? 3 : 1;
}

function allMigrated( numbers: OldLogNumbers ): boolean {
	return numbers.not_copied === 0;
}

/*
 * The old-table migration wizard (D48, on the D36 actions): Review the old
 * table, Migrate its emails into the new table, Clean up (delete the old
 * table or keep it), Done. While a migration runs and this screen is open, it
 * asks the server for short steps; WP-Cron continues without it.
 */
export function OldLogApp() {
	const [ state, setState ] = useState< OldLogState | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ message, setMessage ] = useState< Message | null >( null );
	const [ scope, setScope ] = useState< Scope >( 'all' );
	const [ busy, setBusy ] = useState( false );
	const [ stepError, setStepError ] = useState< string | null >( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ choice, setChoice ] = useState< Choice >( null );
	const [ skipped, setSkipped ] = useState( false );
	const [ deleted, setDeleted ] = useState( false );
	const mounted = useRef( true );
	const heading = useRef< HTMLHeadingElement >( null );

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
							__(
								'The old table could not be loaded.',
								'wpv-wml'
							)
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

	// While a migration runs, or a request waits to be applied, keep stepping:
	// a step applies pending requests and migrates the next rows.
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
										'The migration could not continue.',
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

	const step = state ? wizardStep( state, choice, deleted ) : null;

	// Move focus to the step heading when the step changes, so keyboard and
	// screen reader users land on the new step.
	const shown = useRef< WizardStep | null >( null );
	useEffect( () => {
		if (
			step !== null &&
			shown.current !== null &&
			shown.current !== step
		) {
			heading.current?.focus();
		}
		shown.current = step;
	}, [ step ] );

	const act = (
		request: () => Promise< OldLogState >,
		after?: ( next: OldLogState ) => void
	) => {
		setBusy( true );
		setMessage( null );
		request()
			.then( ( next ) => {
				if ( ! mounted.current ) {
					return;
				}
				setState( next );
				setStepError( null );
				after?.( next );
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

	const go = ( next: Choice ) => {
		setMessage( null );
		setChoice( next );
	};

	const logUrl = window.wmlAdmin?.logUrl ?? '';
	const title = __( 'Migrate the old table', 'wpv-wml' );

	if ( loadError ) {
		return (
			<div className="wml-admin wml-old-log">
				<h1>{ title }</h1>
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
				<Button variant="secondary" onClick={ () => load() }>
					{ __( 'Try again', 'wpv-wml' ) }
				</Button>
			</div>
		);
	}
	if ( ! state || step === null ) {
		return (
			<div className="wml-admin wml-old-log">
				<h1>{ title }</h1>
				<Spinner />
			</div>
		);
	}

	const numbers = state.old_log;
	const migration = state.migration;
	const unreadable =
		! numbers && ! state.cleanup_pending && ! state.old_log_absent;

	const remove = () => {
		setConfirming( false );
		act( deleteOldLog, ( next ) => {
			if ( ! next.old_log && ! next.cleanup_pending ) {
				setDeleted( true );
			}
		} );
	};

	return (
		<div className="wml-admin wml-old-log">
			<h1>{ title }</h1>
			<Steps current={ step } />
			{ message && (
				<Notice
					status={ message.status }
					onRemove={ () => setMessage( null ) }
				>
					{ message.text }
				</Notice>
			) }
			<section
				className="wml-old-log-section wml-wizard-step"
				aria-labelledby="wml-wizard-heading"
			>
				<h2 id="wml-wizard-heading" ref={ heading } tabIndex={ -1 }>
					{ stepTitle( step, state, skipped ) }
				</h2>

				{ unreadable && (
					<>
						<Notice status="error" isDismissible={ false }>
							{ __(
								'The old table could not be read. Nothing was changed. Try again in a moment.',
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
					</>
				) }

				{ step === 1 && numbers && (
					<Review
						numbers={ numbers }
						csvUrl={ state.csv_url }
						busy={ busy }
						onCount={ () => load( true ) }
						onMigrate={ () => go( 'migrate' ) }
						onSkip={ () => {
							setSkipped( true );
							go( 'cleanup' );
						} }
					/>
				) }

				{ step === 2 &&
					numbers &&
					( migration?.status === 'running' ||
					migration?.status === 'paused' ? (
						<>
							<Progress
								migration={ migration }
								expected={ scopeCount(
									numbers,
									migration.scope
								) }
							/>
							{ stepError && (
								<Notice status="error" isDismissible={ false }>
									{ stepError }{ ' ' }
									{ __(
										'The migration continues in the background; you can also retry here.',
										'wpv-wml'
									) }
								</Notice>
							) }
							<Flex justify="flex-start" gap={ 2 }>
								{ migration.status === 'running' ? (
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
											() => go( null )
										)
									}
								>
									{ __( 'Cancel migration', 'wpv-wml' ) }
								</Button>
							</Flex>
						</>
					) : (
						<Choose
							numbers={ numbers }
							scope={ scope }
							busy={ busy }
							onScope={ setScope }
							onStart={ () =>
								act(
									() => startCopy( scope ),
									() => {
										setSkipped( false );
										go( null );
									}
								)
							}
							onBack={ () => go( 'review' ) }
						/>
					) ) }

				{ step === 3 && state.cleanup_pending && (
					<>
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The old table was deleted, but the plugin could not finish cleaning up after it. Until this is finished, going back to version 1.1.6 would not log emails.',
								'wpv-wml'
							) }
						</Notice>
						<Button
							__next40pxDefaultSize
							variant="primary"
							isBusy={ busy }
							disabled={ busy }
							accessibleWhenDisabled
							onClick={ remove }
						>
							{ __( 'Finish deleting', 'wpv-wml' ) }
						</Button>
					</>
				) }

				{ step === 3 && numbers && (
					<CleanUp
						numbers={ numbers }
						migration={ migration }
						skipped={ skipped }
						csvUrl={ state.csv_url }
						logUrl={ logUrl }
						busy={ busy }
						onDelete={ () => setConfirming( true ) }
						onMigrate={ () => {
							setSkipped( false );
							go( 'migrate' );
						} }
					/>
				) }

				{ step === 4 && (
					<>
						{ deleted ? (
							<Notice status="success" isDismissible={ false }>
								{ __(
									'The old table was deleted. Every email is logged in the new table.',
									'wpv-wml'
								) }
							</Notice>
						) : (
							<p>
								{ __(
									'There is no old table on this site. Every email is logged in the new table.',
									'wpv-wml'
								) }
							</p>
						) }
						{ logUrl && (
							<Button
								__next40pxDefaultSize
								variant="primary"
								href={ logUrl }
							>
								{ __( 'Go to Email Logs', 'wpv-wml' ) }
							</Button>
						) }
					</>
				) }
			</section>
			{ confirming && numbers && (
				<DeleteOldLog
					total={ numbers.total }
					busy={ busy }
					onCancel={ () => setConfirming( false ) }
					onConfirm={ remove }
				/>
			) }
		</div>
	);
}

function stepTitle(
	step: WizardStep,
	state: OldLogState,
	skipped: boolean
): string {
	switch ( step ) {
		case 1:
			return __( 'Step 1 of 4: Review the old table', 'wpv-wml' );
		case 2:
			return __(
				'Step 2 of 4: Migrate emails to the new table',
				'wpv-wml'
			);
		case 3: {
			const status = state.migration?.status;
			if ( state.cleanup_pending || skipped || ! state.old_log ) {
				return __( 'Step 3 of 4: Clean up', 'wpv-wml' );
			}
			if ( status === 'cancelled' ) {
				return __( 'Step 3 of 4: Migration cancelled', 'wpv-wml' );
			}
			if ( status === 'done' ) {
				return __( 'Step 3 of 4: Migration finished', 'wpv-wml' );
			}
			return allMigrated( state.old_log )
				? __(
						'Step 3 of 4: Everything is already in the new table',
						'wpv-wml'
				  )
				: __( 'Step 3 of 4: Clean up', 'wpv-wml' );
		}
		default:
			return __( 'Step 4 of 4: Done', 'wpv-wml' );
	}
}

/* The step bar: Review, Migrate, Clean up, Done. */
function Steps( { current }: { current: WizardStep } ) {
	const labels = [
		__( 'Review', 'wpv-wml' ),
		__( 'Migrate', 'wpv-wml' ),
		__( 'Clean up', 'wpv-wml' ),
		__( 'Done', 'wpv-wml' ),
	];
	return (
		<ol
			className="wml-wizard-steps"
			aria-label={ __( 'Progress', 'wpv-wml' ) }
		>
			{ labels.map( ( label, index ) => {
				const number = ( index + 1 ) as WizardStep;
				let state = '';
				if ( number < current || ( current === 4 && number === 4 ) ) {
					state = 'is-done';
				} else if ( number === current ) {
					state = 'is-current';
				}
				return (
					<li
						key={ label }
						className={ state || undefined }
						aria-current={ number === current ? 'step' : undefined }
					>
						<span className="wml-wizard-dot" aria-hidden="true">
							{ number }
						</span>
						<span className="wml-wizard-label">{ label }</span>
					</li>
				);
			} ) }
		</ol>
	);
}

interface ReviewProps {
	numbers: OldLogNumbers;
	csvUrl: string | null;
	busy: boolean;
	onCount: () => void;
	onMigrate: () => void;
	onSkip: () => void;
}

/* Step 1: what the old table holds, and the first choice. */
function Review( {
	numbers,
	csvUrl,
	busy,
	onCount,
	onMigrate,
	onSkip,
}: ReviewProps ) {
	return (
		<>
			<p>
				{ __(
					'WP Mail Log 2.0 stores emails in a new database table. The emails logged by version 1.1.6 are still in the old table, unchanged and read-only; they show in Email Logs marked "Old table". Migrate them to the new table, or delete the old table if you don\'t need them. Nothing changes until you choose below.',
					'wpv-wml'
				) }
			</p>
			<dl className="wml-old-log-numbers">
				<dt>{ __( 'Emails in the old table', 'wpv-wml' ) }</dt>
				<dd>{ numbers.total.toLocaleString() }</dd>
				<dt>{ __( 'From the last 30 days', 'wpv-wml' ) }</dt>
				<dd>{ numbers.last_30.toLocaleString() }</dd>
				<dt>{ __( 'From the last 7 days', 'wpv-wml' ) }</dt>
				<dd>{ numbers.last_7.toLocaleString() }</dd>
				<dt>{ __( 'Oldest email', 'wpv-wml' ) }</dt>
				<dd>{ numbers.oldest ?? __( 'Unknown', 'wpv-wml' ) }</dd>
				<dt>{ __( 'Approximate size', 'wpv-wml' ) }</dt>
				<dd>
					{ numbers.size_bytes === null
						? __( 'Unknown', 'wpv-wml' )
						: readableSize( numbers.size_bytes ) }
				</dd>
				<dt>{ __( 'Not in the new table yet', 'wpv-wml' ) }</dt>
				<dd>{ numbers.not_copied.toLocaleString() }</dd>
			</dl>
			<p className="description">
				{ sprintf(
					/* translators: %s: date and time, UTC. */
					__( 'Counted %s UTC.', 'wpv-wml' ),
					numbers.as_of_gmt
				) }{ ' ' }
				<Button variant="link" onClick={ onCount } disabled={ busy }>
					{ __( 'Count again', 'wpv-wml' ) }
				</Button>
			</p>
			{ numbers.not_copied >= LARGE_LOG && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This is a large old table. Migrating everything can take a long time; most sites only need recent emails.',
						'wpv-wml'
					) }
				</Notice>
			) }
			<CsvNote />
			<Flex justify="flex-start" gap={ 2 } wrap>
				<Button
					__next40pxDefaultSize
					variant="primary"
					disabled={ busy }
					onClick={ onMigrate }
				>
					{ __( 'Migrate to the new table', 'wpv-wml' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ busy }
					onClick={ onSkip }
				>
					{ __( "I don't need them", 'wpv-wml' ) }
				</Button>
				<CsvButton url={ csvUrl } />
			</Flex>
		</>
	);
}

interface ChooseProps {
	numbers: OldLogNumbers;
	scope: Scope;
	busy: boolean;
	onScope: ( scope: Scope ) => void;
	onStart: () => void;
	onBack: () => void;
}

/* Step 2, before a migration runs: which emails to migrate. */
function Choose( {
	numbers,
	scope,
	busy,
	onScope,
	onStart,
	onBack,
}: ChooseProps ) {
	const chosen = scopeCount( numbers, scope );
	return (
		<>
			<p>
				{ __(
					'Emails the new table already has are not added twice. Migrating does not change the old table.',
					'wpv-wml'
				) }
			</p>
			<RadioControl
				label={ __( 'Which emails to migrate', 'wpv-wml' ) }
				selected={ scope }
				onChange={ ( value ) => onScope( value as Scope ) }
				options={ [
					{
						value: 'all',
						label: sprintf(
							/* translators: %s: number of emails. */
							__( 'All emails (%s)', 'wpv-wml' ),
							numbers.total.toLocaleString()
						),
					},
					{
						value: '30',
						label: sprintf(
							/* translators: %s: number of emails. */
							__( 'The last 30 days (%s)', 'wpv-wml' ),
							numbers.last_30.toLocaleString()
						),
					},
					{
						value: '7',
						label: sprintf(
							/* translators: %s: number of emails. */
							__( 'The last 7 days (%s)', 'wpv-wml' ),
							numbers.last_7.toLocaleString()
						),
					},
				] }
			/>
			{ chosen >= LARGE_LOG && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: number of emails. */
						__(
							'%s emails is a large migration and may take a while. It continues in the background, and you can pause or cancel it at any time.',
							'wpv-wml'
						),
						chosen.toLocaleString()
					) }
				</Notice>
			) }
			<Flex justify="flex-start" gap={ 2 } wrap>
				<Button
					__next40pxDefaultSize
					variant="primary"
					disabled={ busy }
					isBusy={ busy }
					onClick={ onStart }
				>
					{ __( 'Start migration', 'wpv-wml' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					disabled={ busy }
					onClick={ onBack }
				>
					{ __( 'Back', 'wpv-wml' ) }
				</Button>
			</Flex>
		</>
	);
}

interface CleanUpProps {
	numbers: OldLogNumbers;
	migration: Migration | null;
	skipped: boolean;
	csvUrl: string | null;
	logUrl: string;
	busy: boolean;
	onDelete: () => void;
	onMigrate: () => void;
}

/* Step 3: what happened, then delete the old table or keep it. */
function CleanUp( {
	numbers,
	migration,
	skipped,
	csvUrl,
	logUrl,
	busy,
	onDelete,
	onMigrate,
}: CleanUpProps ) {
	const left = numbers.not_copied;
	const ended =
		! skipped &&
		( migration?.status === 'done' || migration?.status === 'cancelled' );
	return (
		<>
			{ skipped && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'You chose not to migrate. The emails in the old table stay visible in Email Logs, marked "Old table", until you delete it.',
						'wpv-wml'
					) }
				</Notice>
			) }
			{ ended && migration && <Summary migration={ migration } /> }
			{ ! skipped && ! ended && left === 0 && (
				<Notice status="success" isDismissible={ false }>
					{ numbers.total > 0
						? sprintf(
								/* translators: %s: number of emails. */
								_n(
									'The %s email from the old table is in the new table, so you no longer need the old table.',
									'All %s emails from the old table are in the new table, so you no longer need the old table.',
									numbers.total,
									'wpv-wml'
								),
								numbers.total.toLocaleString()
						  )
						: __(
								'The old table is empty, so you no longer need it.',
								'wpv-wml'
						  ) }
				</Notice>
			) }
			{ ! skipped && left > 0 && (
				<p className="description">
					{ sprintf(
						/* translators: %s: number of emails. */
						_n(
							'%s email is only in the old table.',
							'%s emails are only in the old table.',
							left,
							'wpv-wml'
						),
						left.toLocaleString()
					) }{ ' ' }
					<Button
						variant="link"
						disabled={ busy }
						onClick={ onMigrate }
					>
						{ __( 'Migrate more', 'wpv-wml' ) }
					</Button>
				</p>
			) }
			<p>
				{ __(
					'You can delete the old table now, or keep it and decide later. Download it as CSV first if you want a record.',
					'wpv-wml'
				) }
			</p>
			<CsvNote />
			<Flex justify="flex-start" gap={ 2 } wrap>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					disabled={ busy }
					onClick={ onDelete }
				>
					{ __( 'Delete old table', 'wpv-wml' ) }
				</Button>
				{ logUrl && (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						href={ logUrl }
					>
						{ __( 'Keep it for now', 'wpv-wml' ) }
					</Button>
				) }
				<CsvButton url={ csvUrl } />
				{ skipped && left > 0 && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						disabled={ busy }
						onClick={ onMigrate }
					>
						{ __( 'Back to migration', 'wpv-wml' ) }
					</Button>
				) }
			</Flex>
		</>
	);
}

function CsvNote() {
	return (
		<p className="description">
			{ __(
				'The CSV file holds every email in the old table as stored, including recipients and message text: keep it safe. It is a readable copy, not a backup that can be restored.',
				'wpv-wml'
			) }
		</p>
	);
}

function CsvButton( { url }: { url: string | null } ) {
	if ( ! url ) {
		return null;
	}
	return (
		<Button __next40pxDefaultSize variant="secondary" href={ url }>
			{ __( 'Download the old table as CSV', 'wpv-wml' ) }
		</Button>
	);
}

/**
 * Emails a migration put in the new table: the ones it wrote, and the ones
 * the new table already had (counted together, D48).
 *
 * @param migration The migration.
 */
function migratedCount( migration: Migration ): number {
	return migration.copied + migration.already_copied;
}

function skippedCount( migration: Migration ): number {
	return migration.skipped.copy_failed + migration.skipped.unreadable_date;
}

/* The result of a finished or cancelled migration: migrated, and skipped if any. */
function Summary( { migration }: { migration: Migration } ) {
	const migrated = migratedCount( migration );
	const skipped = skippedCount( migration );
	const text =
		skipped > 0
			? sprintf(
					/* translators: 1: emails migrated, 2: emails skipped. */
					__( '%1$s emails migrated, %2$s skipped.', 'wpv-wml' ),
					migrated.toLocaleString(),
					skipped.toLocaleString()
			  )
			: sprintf(
					/* translators: %s: emails migrated. */
					_n(
						'%s email migrated.',
						'%s emails migrated.',
						migrated,
						'wpv-wml'
					),
					migrated.toLocaleString()
			  );
	return (
		<>
			<Notice
				status={
					migration.status === 'cancelled' || skipped > 0
						? 'warning'
						: 'success'
				}
				isDismissible={ false }
			>
				{ migration.status === 'cancelled'
					? __(
							'The migration was cancelled. Emails already migrated stay in the new table.',
							'wpv-wml'
					  ) + ' '
					: '' }
				{ text }
			</Notice>
			{ skipped > 0 && (
				<p className="description">
					{ sprintf(
						/* translators: 1: emails that could not be written, 2: emails without a readable date. */
						__(
							'Skipped emails stay in the old table and in Email Logs: %1$s could not be written, %2$s have no readable date.',
							'wpv-wml'
						),
						migration.skipped.copy_failed.toLocaleString(),
						migration.skipped.unreadable_date.toLocaleString()
					) }
				</p>
			) }
			{ migration.status === 'done' && ! migration.complete && (
				<p className="description">
					{ __(
						'The counts do not add up to the emails in the chosen range. Migrate again to pick up the rest.',
						'wpv-wml'
					) }
				</p>
			) }
		</>
	);
}

interface ProgressProps {
	migration: Migration;
	expected: number;
}

/*
 * Migration progress. Until it ends, the counted number for the scope is the
 * expected total (rows written later are left for another migration).
 */
function Progress( { migration, expected }: ProgressProps ) {
	const skipped = skippedCount( migration );
	const total = migration.in_scope ?? Math.max( expected, migration.handled );
	const waiting: Record< NonNullable< Migration[ 'requested' ] >, string > = {
		paused: __( '(pausing…)', 'wpv-wml' ),
		running: __( '(resuming…)', 'wpv-wml' ),
		cancelled: __( '(cancelling…)', 'wpv-wml' ),
	};

	return (
		<div className="wml-old-log-progress">
			<p>
				<strong>
					{ migration.status === 'paused'
						? __( 'Paused.', 'wpv-wml' )
						: __( 'Migrating…', 'wpv-wml' ) }
				</strong>
				{ migration.requested &&
					migration.requested !== migration.status &&
					' ' + waiting[ migration.requested ] }{ ' ' }
				{ __(
					'You can leave this page: the migration continues in the background and this step shows its progress when you come back.',
					'wpv-wml'
				) }
			</p>
			<progress
				className="wml-progress"
				max={ Math.max( total, 1 ) }
				value={ migration.handled }
				aria-label={ __( 'Migration progress', 'wpv-wml' ) }
			/>
			<p>
				{ sprintf(
					/* translators: 1: emails dealt with, 2: emails in scope. */
					__( '%1$s of %2$s emails dealt with.', 'wpv-wml' ),
					migration.handled.toLocaleString(),
					total.toLocaleString()
				) }{ ' ' }
				{ skipped > 0
					? sprintf(
							/* translators: 1: emails migrated, 2: emails skipped. */
							__( '%1$s migrated, %2$s skipped.', 'wpv-wml' ),
							migratedCount( migration ).toLocaleString(),
							skipped.toLocaleString()
					  )
					: sprintf(
							/* translators: %s: emails migrated. */
							__( '%s migrated.', 'wpv-wml' ),
							migratedCount( migration ).toLocaleString()
					  ) }
			</p>
		</div>
	);
}

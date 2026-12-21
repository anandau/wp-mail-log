/**
 * Automatic clean-up (Phase 2, 2D, D52 A): delete emails older than a
 * number of days. Off until an administrator chooses a number; turning it on,
 * or shortening it, first shows how many emails would be deleted now and
 * asks for confirmation.
 */
import {
	Button,
	Flex,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';

import { errorMessage } from '../api';
import {
	getSettings,
	retentionPreview,
	saveRetention,
	type Settings,
} from './api';

const CUSTOM = 'custom';

interface Confirm {
	days: number;
	count: number;
}

export function RetentionSection() {
	const [ settings, setSettings ] = useState< Settings | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ choice, setChoice ] = useState( '0' );
	const [ custom, setCustom ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ confirm, setConfirm ] = useState< Confirm | null >( null );
	const [ saved, setSaved ] = useState( false );
	const [ saveError, setSaveError ] = useState< string | null >( null );

	const apply = ( next: Settings ) => {
		setSettings( next );
		const days = next.retention_days;
		if ( 0 === days || next.retention_choices.includes( days ) ) {
			setChoice( String( days ) );
			setCustom( '' );
		} else {
			setChoice( CUSTOM );
			setCustom( String( days ) );
		}
	};

	const load = () => {
		setLoadError( null );
		getSettings()
			.then( apply )
			.catch( ( error ) =>
				setLoadError(
					errorMessage(
						error,
						__( 'The settings could not be loaded.', 'wpv-wml' )
					)
				)
			);
	};

	useEffect( load, [] );

	if ( null === settings ) {
		return (
			<RetentionFrame>
				{ loadError ? (
					<Notice status="error" isDismissible={ false }>
						<p>{ loadError }</p>
						<p>
							<Button variant="secondary" onClick={ load }>
								{ __( 'Try again', 'wpv-wml' ) }
							</Button>
						</p>
					</Notice>
				) : (
					<Spinner />
				) }
			</RetentionFrame>
		);
	}

	const max = settings.retention_max;
	const days = CUSTOM === choice ? Number( custom ) : Number( choice );
	const valid = Number.isInteger( days ) && days >= 0 && days <= max;
	const customInvalid = CUSTOM === choice && ( ! valid || 0 === days );
	const unchanged = valid && days === settings.retention_days;

	const store = async ( value: number ) => {
		setBusy( true );
		setSaveError( null );
		setSaved( false );
		try {
			apply( await saveRetention( value ) );
			setSaved( true );
		} catch ( error ) {
			setSaveError(
				errorMessage(
					error,
					__( 'The setting could not be saved.', 'wpv-wml' )
				)
			);
		} finally {
			setBusy( false );
			setConfirm( null );
		}
	};

	const save = async () => {
		const current = settings.retention_days;
		// Off, or keeping emails longer, deletes nothing more: save at once.
		if ( 0 === days || ( 0 !== current && days >= current ) ) {
			await store( days );
			return;
		}
		setBusy( true );
		setSaveError( null );
		setSaved( false );
		try {
			setConfirm( { days, count: await retentionPreview( days ) } );
		} catch ( error ) {
			setSaveError(
				errorMessage(
					error,
					__( 'The email log could not be read.', 'wpv-wml' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	const options = [
		{ value: '0', label: __( 'Off: keep all emails', 'wpv-wml' ) },
		...settings.retention_choices.map( ( value ) => ( {
			value: String( value ),
			label: sprintf(
				/* translators: %d: number of days. */
				_n( '%d day', '%d days', value, 'wpv-wml' ),
				value
			),
		} ) ),
		{ value: CUSTOM, label: __( 'Custom number of days', 'wpv-wml' ) },
	];

	return (
		<RetentionFrame>
			<form
				className="wml-retention-form"
				onSubmit={ ( event ) => {
					event.preventDefault();
					if ( ! busy && valid && ! customInvalid && ! unchanged ) {
						save();
					}
				} }
			>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Delete emails older than', 'wpv-wml' ) }
					value={ choice }
					options={ options }
					onChange={ ( value ) => {
						setChoice( value );
						setSaved( false );
					} }
				/>
				{ CUSTOM === choice && (
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="number"
						min={ 1 }
						max={ max }
						label={ __( 'Number of days', 'wpv-wml' ) }
						help={ sprintf(
							/* translators: %d: largest number of days. */
							__( 'From 1 to %d.', 'wpv-wml' ),
							max
						) }
						value={ custom }
						onChange={ ( value ) => {
							setCustom( value );
							setSaved( false );
						} }
					/>
				) }
				<div>
					<Button
						__next40pxDefaultSize
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={
							busy || ! valid || customInvalid || unchanged
						}
						accessibleWhenDisabled
					>
						{ __( 'Save', 'wpv-wml' ) }
					</Button>
				</div>
			</form>

			<div aria-live="polite">
				{ saveError && (
					<Notice status="error" isDismissible={ false }>
						{ saveError }
					</Notice>
				) }
				{ saved && (
					<Notice status="success" isDismissible={ false }>
						{ __( 'Saved.', 'wpv-wml' ) }
					</Notice>
				) }
			</div>

			<RetentionStatus settings={ settings } />

			{ confirm && (
				<Modal
					title={ __(
						'Delete old emails automatically?',
						'wpv-wml'
					) }
					onRequestClose={ () => ! busy && setConfirm( null ) }
					size="medium"
				>
					<p>
						{ 0 === confirm.count
							? sprintf(
									/* translators: %d: number of days. */
									__(
										'No emails are older than %d days yet.',
										'wpv-wml'
									),
									confirm.days
							  )
							: sprintf(
									/* translators: 1: number of emails, 2: number of days. */
									_n(
										'%1$s email is older than %2$d days and will be deleted at the next clean-up.',
										'%1$s emails are older than %2$d days and will be deleted at the next clean-up.',
										confirm.count,
										'wpv-wml'
									),
									confirm.count.toLocaleString(),
									confirm.days
							  ) }
					</p>
					<p>
						{ sprintf(
							/* translators: %d: number of days. */
							__(
								'After that, once a day, emails are deleted when they are older than %d days. The old table from version 1.1.6 is not affected.',
								'wpv-wml'
							),
							confirm.days
						) }
					</p>
					<p>
						<strong>
							{ __(
								'Deleted emails cannot be recovered.',
								'wpv-wml'
							) }
						</strong>
					</p>
					<Flex justify="flex-end" gap={ 2 }>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ () => setConfirm( null ) }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Cancel', 'wpv-wml' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							isDestructive
							isBusy={ busy }
							disabled={ busy }
							accessibleWhenDisabled
							onClick={ () => store( confirm.days ) }
						>
							{ __( 'Turn on clean-up', 'wpv-wml' ) }
						</Button>
					</Flex>
				</Modal>
			) }
		</RetentionFrame>
	);
}

function RetentionFrame( { children }: { children: ReactNode } ) {
	return (
		<section
			className="wml-settings-section"
			aria-labelledby="wml-retention-heading"
		>
			<h2 id="wml-retention-heading">
				{ __( 'Automatic clean-up', 'wpv-wml' ) }
			</h2>
			<p>
				{ __(
					'Deletes emails from Email Logs once a day when they are older than the number of days you choose. Emails still in the old table from version 1.1.6 are not affected.',
					'wpv-wml'
				) }
			</p>
			{ children }
		</section>
	);
}

function RetentionStatus( { settings }: { settings: Settings } ) {
	const { last_run: last, next_run: next } = settings;
	if ( 0 === settings.retention_days ) {
		return (
			<p className="wml-retention-status">
				{ __(
					'Automatic clean-up is off. Emails are kept until you delete them.',
					'wpv-wml'
				) }
			</p>
		);
	}

	return (
		<div className="wml-retention-status">
			{ next && (
				<p>
					{ sprintf(
						/* translators: %s: date and time. */
						__( 'Next clean-up: %s.', 'wpv-wml' ),
						next
					) }
				</p>
			) }
			{ last && (
				<p>
					{ sprintf(
						/* translators: 1: date and time, 2: number of emails. */
						_n(
							'Last clean-up: %1$s, %2$s email deleted.',
							'Last clean-up: %1$s, %2$s emails deleted.',
							last.deleted,
							'wpv-wml'
						),
						last.at,
						last.deleted.toLocaleString()
					) }
					{ last.error &&
						' ' +
							__(
								'It stopped early because the email log could not be read or changed; the next clean-up tries again.',
								'wpv-wml'
							) }
					{ ! last.error &&
						! last.complete &&
						' ' +
							__(
								'More old emails remain; the clean-up continues shortly.',
								'wpv-wml'
							) }
				</p>
			) }
			{ ! last && (
				<p>
					{ __(
						'No clean-up has run yet. WordPress runs it when the site has visitors, so the time can vary.',
						'wpv-wml'
					) }
				</p>
			) }
		</div>
	);
}

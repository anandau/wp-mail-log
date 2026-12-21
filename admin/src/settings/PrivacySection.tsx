/**
 * Privacy rules for future emails (Phase 2, 2E, D53 A): the "Log message
 * content" switch and rules that keep matching emails out of the log, or
 * log them without content. Rules apply only to emails sent after saving;
 * existing emails are never changed.
 */
import {
	Button,
	CheckboxControl,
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
	savePrivacy,
	type PrivacyAction,
	type PrivacyField,
	type PrivacyRule,
	type PrivacySettings,
} from './api';

export function conditionText( rule: PrivacyRule ): string {
	switch ( rule.field ) {
		case 'source':
			return sprintf(
				/* translators: %s: plugin or theme folder name. */
				__( 'Sent by “%s”', 'wpv-wml' ),
				rule.value
			);
		case 'recipient':
			return sprintf(
				/* translators: %s: text to look for. */
				__( 'Recipient contains “%s”', 'wpv-wml' ),
				rule.value
			);
		default:
			return sprintf(
				/* translators: %s: text to look for. */
				__( 'Subject contains “%s”', 'wpv-wml' ),
				rule.value
			);
	}
}

function actionText( action: PrivacyAction ): string {
	return 'skip' === action
		? __( 'Don’t log', 'wpv-wml' )
		: __( 'Log without content', 'wpv-wml' );
}

export function PrivacySection() {
	const [ loaded, setLoaded ] = useState< PrivacySettings | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ logContent, setLogContent ] = useState( true );
	const [ rules, setRules ] = useState< PrivacyRule[] >( [] );
	const [ field, setField ] = useState< PrivacyField >( 'source' );
	const [ value, setValue ] = useState( '' );
	const [ action, setAction ] = useState< PrivacyAction >( 'no_content' );
	const [ dirty, setDirty ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ saved, setSaved ] = useState( false );
	const [ saveError, setSaveError ] = useState< string | null >( null );

	const apply = ( next: Partial< PrivacySettings > ) => {
		setLoaded( {
			log_content: next.log_content ?? true,
			privacy_rules: next.privacy_rules ?? [],
			privacy_limits: next.privacy_limits ?? { rules: 50, value: 200 },
		} );
		setLogContent( next.log_content ?? true );
		setRules( next.privacy_rules ?? [] );
		setDirty( false );
	};

	const load = () => {
		setLoadError( null );
		getSettings()
			.then( ( next ) => apply( next as Partial< PrivacySettings > ) )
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

	if ( null === loaded ) {
		return (
			<PrivacyFrame>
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
			</PrivacyFrame>
		);
	}

	const limits = loaded.privacy_limits;
	const trimmed = value.trim();
	const canAdd =
		'' !== trimmed &&
		trimmed.length <= limits.value &&
		rules.length < limits.rules;

	const change = () => {
		setDirty( true );
		setSaved( false );
	};

	const add = () => {
		setRules( [ ...rules, { field, value: trimmed, action } ] );
		setValue( '' );
		change();
	};

	const save = async () => {
		setBusy( true );
		setSaved( false );
		setSaveError( null );
		try {
			apply( await savePrivacy( logContent, rules ) );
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
		}
	};

	return (
		<PrivacyFrame>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Log message content', 'wpv-wml' ) }
				help={ __(
					'When unticked, new emails are logged with their date, recipients, subject, source and status only: the message, headers and attachment names are not stored, and such emails cannot be resent or forwarded.',
					'wpv-wml'
				) }
				checked={ logContent }
				onChange={ ( checked ) => {
					setLogContent( checked );
					change();
				} }
			/>

			<h3>{ __( 'Rules', 'wpv-wml' ) }</h3>
			{ 0 === rules.length ? (
				<p>{ __( 'No rules.', 'wpv-wml' ) }</p>
			) : (
				<table className="widefat striped wml-privacy-rules">
					<thead>
						<tr>
							<th scope="col">{ __( 'When', 'wpv-wml' ) }</th>
							<th scope="col">{ __( 'Then', 'wpv-wml' ) }</th>
							<th scope="col">
								{ __( 'Not logged so far', 'wpv-wml' ) }
							</th>
							<th scope="col">
								<span className="screen-reader-text">
									{ __( 'Actions', 'wpv-wml' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ rules.map( ( rule, index ) => (
							<tr key={ rule.id ?? `new-${ index }` }>
								<td>{ conditionText( rule ) }</td>
								<td>{ actionText( rule.action ) }</td>
								<td>{ skippedText( rule ) }</td>
								<td>
									<Button
										variant="link"
										isDestructive
										label={ sprintf(
											/* translators: %s: rule condition. */
											__( 'Remove rule: %s', 'wpv-wml' ),
											conditionText( rule )
										) }
										onClick={ () => {
											setRules(
												rules.filter(
													( _rule, at ) =>
														at !== index
												)
											);
											change();
										} }
									>
										{ __( 'Remove', 'wpv-wml' ) }
									</Button>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }

			<fieldset className="wml-privacy-add">
				<legend>{ __( 'Add a rule', 'wpv-wml' ) }</legend>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'When', 'wpv-wml' ) }
					value={ field }
					options={ [
						{
							value: 'source',
							label: __( 'Sent by plugin or theme', 'wpv-wml' ),
						},
						{
							value: 'recipient',
							label: __( 'Recipient contains', 'wpv-wml' ),
						},
						{
							value: 'subject',
							label: __( 'Subject contains', 'wpv-wml' ),
						},
					] }
					onChange={ ( next ) => setField( next as PrivacyField ) }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={
						'source' === field
							? __( 'Plugin or theme folder name', 'wpv-wml' )
							: __( 'Text', 'wpv-wml' )
					}
					help={
						'source' === field
							? __(
									'As shown under Source in Email Logs, such as woocommerce.',
									'wpv-wml'
							  )
							: __(
									'Upper and lower case are treated alike.',
									'wpv-wml'
							  )
					}
					value={ value }
					maxLength={ limits.value }
					onChange={ setValue }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Then', 'wpv-wml' ) }
					value={ action }
					options={ [
						{
							value: 'no_content',
							label: __( 'Log without content', 'wpv-wml' ),
						},
						{
							value: 'skip',
							label: __(
								'Don’t log (the email is still sent)',
								'wpv-wml'
							),
						},
					] }
					onChange={ ( next ) => setAction( next as PrivacyAction ) }
				/>
				<div>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ ! canAdd }
						accessibleWhenDisabled
						onClick={ add }
					>
						{ __( 'Add rule', 'wpv-wml' ) }
					</Button>
				</div>
				{ rules.length >= limits.rules && (
					<p className="description">
						{ sprintf(
							/* translators: %d: most rules. */
							__(
								'A site can have at most %d rules.',
								'wpv-wml'
							),
							limits.rules
						) }
					</p>
				) }
			</fieldset>

			<div>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isBusy={ busy }
					disabled={ busy || ! dirty }
					accessibleWhenDisabled
					onClick={ save }
				>
					{ __( 'Save privacy settings', 'wpv-wml' ) }
				</Button>
			</div>

			<div aria-live="polite">
				{ saveError && (
					<Notice status="error" isDismissible={ false }>
						{ saveError }
					</Notice>
				) }
				{ saved && (
					<Notice status="success" isDismissible={ false }>
						{ __(
							'Saved. The settings apply to emails sent from now on; emails already logged are not changed.',
							'wpv-wml'
						) }
					</Notice>
				) }
			</div>
		</PrivacyFrame>
	);
}

function skippedText( rule: PrivacyRule ): string {
	if ( 'skip' !== rule.action ) {
		return '—';
	}
	if ( ! rule.id ) {
		return __( 'Not saved yet', 'wpv-wml' );
	}
	const count = rule.skipped ?? 0;
	if ( 0 === count || ! rule.last_skipped ) {
		return __( 'None', 'wpv-wml' );
	}
	return sprintf(
		/* translators: 1: number of emails, 2: date and time. */
		_n(
			'At least %1$s email; last recorded on %2$s',
			'At least %1$s emails; last recorded on %2$s',
			count,
			'wpv-wml'
		),
		count.toLocaleString(),
		rule.last_skipped
	);
}

function PrivacyFrame( { children }: { children: ReactNode } ) {
	return (
		<section
			className="wml-settings-section wml-privacy"
			aria-labelledby="wml-privacy-heading"
		>
			<h2 id="wml-privacy-heading">{ __( 'Privacy', 'wpv-wml' ) }</h2>
			<p>
				{ __(
					'Choose what is logged for emails sent from now on. Emails already logged are not changed. Emails are always sent, whatever these settings say.',
					'wpv-wml'
				) }
			</p>
			{ children }
		</section>
	);
}

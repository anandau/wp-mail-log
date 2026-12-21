/**
 * The Settings screen (Phase 2): the test email (2B, D57 A), automatic
 * clean-up (2D, D52 A) and privacy rules (2E, D53 A).
 */
import {
	Button,
	Notice,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { errorMessage } from '../api';
import { PrivacySection } from './PrivacySection';
import { RetentionSection } from './RetentionSection';
import {
	MAX_MESSAGE,
	MAX_SUBJECT,
	sendTestEmail,
	type TestEmailResult,
} from './api';

interface Sent {
	to: string;
	result: TestEmailResult;
}

export function SettingsApp() {
	const [ to, setTo ] = useState( window.wmlAdmin?.userEmail ?? '' );
	const [ subject, setSubject ] = useState( '' );
	const [ message, setMessage ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ sent, setSent ] = useState< Sent | null >( null );
	const [ refused, setRefused ] = useState< string | null >( null );
	const logUrl = window.wmlAdmin?.logUrl ?? '';

	const send = async () => {
		setBusy( true );
		setSent( null );
		setRefused( null );
		try {
			const result = await sendTestEmail( {
				to: to.trim(),
				subject,
				message,
			} );
			setSent( { to: to.trim(), result } );
		} catch ( error ) {
			setRefused(
				errorMessage(
					error,
					__( 'The test email could not be sent.', 'wpv-wml' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="wml-admin wml-settings">
			<h1>{ __( 'Settings', 'wpv-wml' ) }</h1>

			<section
				className="wml-settings-section"
				aria-labelledby="wml-test-email-heading"
			>
				<h2 id="wml-test-email-heading">
					{ __( 'Send a test email', 'wpv-wml' ) }
				</h2>
				<p>
					{ __(
						'Sends an email through your site’s mail setup, the same way WordPress sends any other email, and shows what WordPress reported. The email is logged and marked “Test” in Email Logs.',
						'wpv-wml'
					) }
				</p>
				<form
					className="wml-test-email-form"
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( ! busy && '' !== to.trim() ) {
							send();
						}
					} }
				>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="email"
						label={ __( 'Send to', 'wpv-wml' ) }
						value={ to }
						onChange={ setTo }
						required
					/>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Subject (optional)', 'wpv-wml' ) }
						placeholder={ __(
							'Test email from WP Mail Log',
							'wpv-wml'
						) }
						value={ subject }
						onChange={ setSubject }
						maxLength={ MAX_SUBJECT }
					/>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Message (optional)', 'wpv-wml' ) }
						help={ __(
							'Plain text. Leave empty for a short standard message.',
							'wpv-wml'
						) }
						value={ message }
						onChange={ setMessage }
						maxLength={ MAX_MESSAGE }
						rows={ 4 }
					/>
					<div>
						<Button
							__next40pxDefaultSize
							variant="primary"
							type="submit"
							isBusy={ busy }
							disabled={ busy || '' === to.trim() }
							accessibleWhenDisabled
						>
							{ __( 'Send test email', 'wpv-wml' ) }
						</Button>
					</div>
				</form>

				<div aria-live="polite">
					{ refused && (
						<Notice status="error" isDismissible={ false }>
							{ refused }
						</Notice>
					) }
					{ sent && <Result sent={ sent } logUrl={ logUrl } /> }
				</div>
			</section>

			<RetentionSection />

			<PrivacySection />
		</div>
	);
}

/*
 * A link that opens the logged test email in Email Logs. When the test was
 * not logged as one (capture unavailable, or its copy could not be told apart
 * from another email), the notice says so instead of pointing at the log.
 */
function emailLink( logUrl: string, id: number | null ) {
	if ( null === id ) {
		return (
			<span className="wml-test-unlogged">
				{ __(
					'This test was not logged as a test email, so it has no Test mark in Email Logs.',
					'wpv-wml'
				) }
			</span>
		);
	}
	if ( ! logUrl ) {
		return null;
	}
	const url = new URL( logUrl, window.location.href );
	url.searchParams.set( 'wml_email', String( id ) );
	return (
		<a href={ url.toString() }>
			{ __( 'View this email in Email Logs', 'wpv-wml' ) }
		</a>
	);
}

function Result( { sent, logUrl }: { sent: Sent; logUrl: string } ) {
	const { result } = sent;
	const logLink = emailLink( logUrl, result.email_id );

	if ( result.sent ) {
		return (
			<Notice status="success" isDismissible={ false }>
				<p>
					{ sprintf(
						/* translators: %s: recipient email address. */
						__(
							'WordPress handed the test email to the mail system for %s. Check that inbox, including the spam folder: this does not confirm delivery.',
							'wpv-wml'
						),
						sent.to
					) }
				</p>
				{ logLink && <p>{ logLink }</p> }
			</Notice>
		);
	}

	return (
		<Notice status="error" isDismissible={ false }>
			<p>
				{ __( 'WordPress could not send the test email.', 'wpv-wml' ) }
			</p>
			{ result.error && (
				<p>
					<strong>
						{ sprintf(
							/* translators: %s: error code reported by WordPress, such as wp_mail_failed. */
							__( 'Reported error (%s):', 'wpv-wml' ),
							result.error.code
						) }
					</strong>{ ' ' }
					<span className="wml-test-error">
						{ result.error.message }
					</span>
				</p>
			) }
			<p>
				{ __(
					'Check the site’s mail settings or SMTP plugin, then send another test.',
					'wpv-wml'
				) }
			</p>
			{ logLink && <p>{ logLink }</p> }
		</Notice>
	);
}

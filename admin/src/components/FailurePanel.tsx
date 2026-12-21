import { Button, Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { errorMessage, fetchFailures, type FailureReport } from '../api';
import { failureLabel, omissionLabel } from '../status';

interface Props {
	reload: number;
	onShowRequest: ( requestId: string ) => void;
	onShowFailed: () => void;
}

/*
 * Site-level mail failures (D26, D32) and emails that could not be logged
 * (D31). Failures come with the request they happened in; the emails of that
 * request can be listed, but a failure is tied to one email only by the
 * server's "Failed" mark (D38). With failures recorded, a one-line banner
 * links to the Failed tab and to the failure details (D45); without any,
 * nothing is shown.
 */
export function FailurePanel( { reload, onShowRequest, onShowFailed }: Props ) {
	const [ report, setReport ] = useState< FailureReport | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ open, setOpen ] = useState( false );

	useEffect( () => {
		let current = true;
		fetchFailures().then(
			( loaded ) => {
				if ( current ) {
					setReport( loaded );
					setError( null );
				}
			},
			( failure: unknown ) =>
				current &&
				setError(
					errorMessage(
						failure,
						__( 'Mail failures could not be loaded.', 'wpv-wml' )
					)
				)
		);
		return () => {
			current = false;
		};
	}, [ reload ] );

	if ( error ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ error }
			</Notice>
		);
	}
	if ( ! report ) {
		return null;
	}

	const omissions = Object.entries( report.omissions ).filter(
		( [ , entry ] ) => entry.count > 0
	);
	const failures = report.failures;
	if ( omissions.length === 0 && failures.length === 0 ) {
		return null;
	}

	return (
		<section
			className="wml-failures"
			aria-label={ __( 'Mail problems', 'wpv-wml' ) }
		>
			{ omissions.map( ( [ reason, entry ] ) => (
				<Notice key={ reason } status="error" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: number of emails, 2: reason, 3: date and time (UTC). */
						_n(
							'At least %1$d email could not be logged because %2$s. Last time: %3$s UTC.',
							'At least %1$d emails could not be logged because %2$s. Last time: %3$s UTC.',
							entry.count,
							'wpv-wml'
						),
						entry.count,
						omissionLabel( reason ),
						entry.last_date_gmt ?? __( 'unknown', 'wpv-wml' )
					) }
				</Notice>
			) ) }

			{ failures.length > 0 && (
				<div className="wml-failures-summary">
					<strong>
						{ sprintf(
							/* translators: %d: number of failures. */
							_n(
								'%d recent mail failure recorded.',
								'%d recent mail failures recorded.',
								failures.length,
								'wpv-wml'
							),
							failures.length
						) }
					</strong>
					<Button variant="link" onClick={ onShowFailed }>
						{ __( 'Show failed emails', 'wpv-wml' ) }
					</Button>
					<Button
						variant="link"
						aria-expanded={ open }
						onClick={ () => setOpen( ! open ) }
					>
						{ open
							? __( 'Hide failure details', 'wpv-wml' )
							: __( 'Show failure details', 'wpv-wml' ) }
					</Button>
				</div>
			) }

			{ open && failures.length > 0 && (
				<table className="widefat striped wml-failure-table">
					<caption className="screen-reader-text">
						{ __(
							'Recent mail failures, newest first',
							'wpv-wml'
						) }
					</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Date', 'wpv-wml' ) }</th>
							<th scope="col">{ __( 'Failure', 'wpv-wml' ) }</th>
							<th scope="col">{ __( 'When', 'wpv-wml' ) }</th>
							<th scope="col">{ __( 'Emails', 'wpv-wml' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ failures.map( ( failure ) => (
							<tr key={ failure.id }>
								<td>{ failure.date }</td>
								<td>
									{ failureLabel( failure.code ) }{ ' ' }
									<code>{ failure.code }</code>
								</td>
								<td>
									{ failure.while_sending
										? __(
												'While an email was being sent',
												'wpv-wml'
										  )
										: __(
												'No active send identified',
												'wpv-wml'
										  ) }
								</td>
								<td>
									{ failure.emails === 0 ? (
										__(
											'No email logged in this request',
											'wpv-wml'
										)
									) : (
										<Button
											variant="link"
											onClick={ () =>
												onShowRequest(
													failure.request_id
												)
											}
										>
											{ sprintf(
												/* translators: %d: number of emails. */
												_n(
													'Show %d email from this request',
													'Show %d emails from this request',
													failure.emails,
													'wpv-wml'
												),
												failure.emails
											) }
										</Button>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</section>
	);
}

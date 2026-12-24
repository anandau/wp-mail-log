import { Button } from '@wordpress/components';
import type { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';

import type { Summary } from '../api';
import { rowSource, rowStatus } from '../status';
import { StatusBadge } from './StatusBadge';

interface Props {
	items: Summary[];
	selected: ReadonlySet< number >;
	onToggle: ( id: number, checked: boolean ) => void;
	onToggleAll: ( checked: boolean ) => void;
	onOpen: ( item: Summary ) => void;
	/** The row shown in the side panel, highlighted in the list. */
	openKey?: string | null;
	onReplay: ( item: Summary, mode: 'resend' | 'forward' ) => void;
	onDelete: ( item: Summary ) => void;
	disabled: boolean;
	/** Shown in one row under the headings when there are no items, as core does. */
	empty?: ReactNode;
}

export function rowKey( item: Pick< Summary, 'type' | 'id' > ): string {
	return `${ item.type }-${ item.id }`;
}

/*
 * The email list (D45). Each row carries its actions under the subject, as
 * WordPress lists do: View, Resend, Forward, Delete; shown on hover and
 * keyboard focus, and always on touch screens. Old-log rows are read-only
 * (D35): they can only be viewed and cannot be selected.
 */
export function LogTable( {
	items,
	selected,
	onToggle,
	onToggleAll,
	onOpen,
	openKey = null,
	onReplay,
	onDelete,
	disabled,
	empty = null,
}: Props ) {
	const deletable = items.filter( ( item ) => ! item.read_only );
	const allSelected =
		deletable.length > 0 &&
		deletable.every( ( item ) => selected.has( item.id ) );

	return (
		<table
			className="wp-list-table widefat striped wml-log-table"
			aria-busy={ disabled }
		>
			<caption className="screen-reader-text">
				{ __( 'Logged emails, newest first', 'wpv-wml' ) }
			</caption>
			<thead>
				<tr>
					<td className="check-column">
						<input
							type="checkbox"
							aria-label={ __(
								'Select all emails on this page',
								'wpv-wml'
							) }
							checked={ allSelected }
							disabled={ disabled || deletable.length === 0 }
							onChange={ ( event ) =>
								onToggleAll( event.target.checked )
							}
						/>
					</td>
					<th scope="col">{ __( 'Subject', 'wpv-wml' ) }</th>
					<th scope="col" className="wml-col-to">
						{ __( 'To', 'wpv-wml' ) }
					</th>
					<th scope="col" className="wml-col-source">
						{ __( 'Source', 'wpv-wml' ) }
					</th>
					<th scope="col" className="wml-col-status">
						{ __( 'Status', 'wpv-wml' ) }
					</th>
					<th scope="col" className="wml-col-date">
						{ __( 'Date', 'wpv-wml' ) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ items.length === 0 && (
					<tr className="no-items">
						<td className="colspanchange" colSpan={ 6 }>
							{ empty }
						</td>
					</tr>
				) }
				{ items.map( ( item ) => {
					const subject =
						item.subject === ''
							? __( '(no subject)', 'wpv-wml' )
							: item.subject;
					const action = ( verb: string ) =>
						sprintf(
							/* translators: 1: action such as Resend, 2: email subject. */
							__( '%1$s “%2$s”', 'wpv-wml' ),
							verb,
							subject
						);
					return (
						<tr
							key={ rowKey( item ) }
							className={
								[
									selected.has( item.id ) && ! item.read_only
										? 'wml-picked'
										: '',
									openKey === rowKey( item )
										? 'wml-open'
										: '',
								]
									.filter( Boolean )
									.join( ' ' ) || undefined
							}
							aria-current={
								openKey === rowKey( item ) ? 'true' : undefined
							}
						>
							<th scope="row" className="check-column">
								{ item.read_only ? (
									<span className="screen-reader-text">
										{ __(
											'Read-only email from the old table',
											'wpv-wml'
										) }
									</span>
								) : (
									<input
										type="checkbox"
										aria-label={ sprintf(
											/* translators: %s: email subject. */
											__( 'Select “%s”', 'wpv-wml' ),
											subject
										) }
										checked={ selected.has( item.id ) }
										disabled={ disabled }
										onChange={ ( event ) =>
											onToggle(
												item.id,
												event.target.checked
											)
										}
									/>
								) }
							</th>
							<td className="wml-col-subject">
								<Button
									variant="link"
									className="wml-open"
									onClick={ () => onOpen( item ) }
								>
									{ subject }
								</Button>
								{ item.read_only && (
									<span className="wml-old-tag">
										{ __( 'Old table', 'wpv-wml' ) }
									</span>
								) }
								{ 'test' === item.origin && (
									<span className="wml-old-tag wml-test-tag">
										{ __( 'Test', 'wpv-wml' ) }
									</span>
								) }
								{ item.content_not_logged && (
									<span
										className="wml-old-tag wml-test-tag"
										title={ __(
											'The message, headers and attachments were not stored because of a privacy rule.',
											'wpv-wml'
										) }
									>
										{ __(
											'Content not logged',
											'wpv-wml'
										) }
									</span>
								) }
								{ ( item.attachments_unavailable ?? 0 ) > 0 && (
									<span
										className="wml-old-tag wml-missing-tag"
										title={ __(
											'An attachment is missing or unreadable on the site, or outside the uploads folder, so this email cannot be resent or forwarded.',
											'wpv-wml'
										) }
									>
										{ _n(
											'Attachment missing',
											'Attachments missing',
											item.attachments_unavailable ?? 0,
											'wpv-wml'
										) }
									</span>
								) }
								<div className="wml-row-actions">
									<Button
										variant="link"
										aria-label={ action(
											__( 'View', 'wpv-wml' )
										) }
										onClick={ () => onOpen( item ) }
									>
										{ __( 'View', 'wpv-wml' ) }
									</Button>
									{ ! item.read_only && (
										<>
											<span aria-hidden="true">
												{ ' | ' }
											</span>
											<Button
												variant="link"
												aria-label={ action(
													__( 'Resend', 'wpv-wml' )
												) }
												disabled={ disabled }
												onClick={ () =>
													onReplay( item, 'resend' )
												}
											>
												{ __( 'Resend', 'wpv-wml' ) }
											</Button>
											<span aria-hidden="true">
												{ ' | ' }
											</span>
											<Button
												variant="link"
												aria-label={ action(
													__( 'Forward', 'wpv-wml' )
												) }
												disabled={ disabled }
												onClick={ () =>
													onReplay( item, 'forward' )
												}
											>
												{ __( 'Forward', 'wpv-wml' ) }
											</Button>
											<span aria-hidden="true">
												{ ' | ' }
											</span>
											<Button
												variant="link"
												isDestructive
												aria-label={ action(
													__( 'Delete', 'wpv-wml' )
												) }
												disabled={ disabled }
												onClick={ () =>
													onDelete( item )
												}
											>
												{ __( 'Delete', 'wpv-wml' ) }
											</Button>
										</>
									) }
								</div>
							</td>
							<td
								className="wml-recipients wml-col-to"
								data-colname={ __( 'To', 'wpv-wml' ) }
							>
								<span className="wml-recipients-list">
									{ item.recipients.join( ', ' ) }
								</span>
							</td>
							<td className="wml-col-source">
								{ rowSource( item ) }
							</td>
							<td
								className="wml-col-status"
								data-colname={ __( 'Status', 'wpv-wml' ) }
							>
								<StatusBadge status={ rowStatus( item ) } />
							</td>
							<td
								className="wml-col-date"
								data-colname={ __( 'Date', 'wpv-wml' ) }
							>
								{ item.date ?? __( 'Unknown', 'wpv-wml' ) }
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}

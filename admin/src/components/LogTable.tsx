import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import type { Summary } from '../api';
import { rowSource, rowStatus } from '../status';
import { StatusBadge } from './StatusBadge';

interface Props {
	items: Summary[];
	selected: ReadonlySet< number >;
	onToggle: ( id: number, checked: boolean ) => void;
	onToggleAll: ( checked: boolean ) => void;
	onOpen: ( item: Summary ) => void;
	disabled: boolean;
}

export function rowKey( item: Pick< Summary, 'type' | 'id' > ): string {
	return `${ item.type }-${ item.id }`;
}

/*
 * The email list. Only new emails can be selected for deletion: the old log
 * is read-only (D35).
 */
export function LogTable( {
	items,
	selected,
	onToggle,
	onToggleAll,
	onOpen,
	disabled,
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
								'Select all deletable emails',
								'wpv-wml'
							) }
							checked={ allSelected }
							disabled={ disabled || deletable.length === 0 }
							onChange={ ( event ) =>
								onToggleAll( event.target.checked )
							}
						/>
					</td>
					<th scope="col">{ __( 'Date', 'wpv-wml' ) }</th>
					<th scope="col">{ __( 'To', 'wpv-wml' ) }</th>
					<th scope="col">{ __( 'Subject', 'wpv-wml' ) }</th>
					<th scope="col">{ __( 'Source', 'wpv-wml' ) }</th>
					<th scope="col">{ __( 'Status', 'wpv-wml' ) }</th>
				</tr>
			</thead>
			<tbody>
				{ items.map( ( item ) => {
					const subject =
						item.subject === ''
							? __( '(no subject)', 'wpv-wml' )
							: item.subject;
					return (
						<tr key={ rowKey( item ) }>
							<th scope="row" className="check-column">
								{ item.read_only ? (
									<span className="screen-reader-text">
										{ __(
											'Read-only entry from the old log',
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
							<td>{ item.date ?? __( 'Unknown', 'wpv-wml' ) }</td>
							<td className="wml-recipients">
								{ item.recipients.join( ', ' ) }
							</td>
							<td>
								<Button
									variant="link"
									className="wml-open"
									onClick={ () => onOpen( item ) }
								>
									{ subject }
								</Button>
								{ item.read_only && (
									<span className="wml-old-tag">
										{ __( 'Old log', 'wpv-wml' ) }
									</span>
								) }
							</td>
							<td>{ rowSource( item ) }</td>
							<td>
								<StatusBadge status={ rowStatus( item ) } />
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}

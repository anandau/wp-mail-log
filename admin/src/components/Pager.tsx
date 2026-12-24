import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/*
 * WordPress's own list-table pagination (D62): the email count, then
 * « ‹ [page] of N › », using core's .tablenav-pages markup and classes so it
 * looks like every other list in wp-admin. Shown above and below the list.
 *
 * The total can briefly undercount new emails (LogList caches it), so the
 * last page is never less than the page after a full one (`hasNext`).
 */
export function Pager( {
	page,
	perPage,
	total,
	hasNext,
	disabled,
	position,
	onGo,
}: {
	page: number;
	perPage: number;
	total: number;
	hasNext: boolean;
	disabled: boolean;
	position: 'top' | 'bottom';
	onGo: ( page: number ) => void;
} ) {
	const pages = Math.max(
		1,
		Math.ceil( total / perPage ),
		page + ( hasNext ? 1 : 0 ),
		page
	);
	const [ typed, setTyped ] = useState( String( page ) );
	useEffect( () => setTyped( String( page ) ), [ page ] );

	const jump = () => {
		const wanted = Number.parseInt( typed, 10 );
		if ( Number.isNaN( wanted ) ) {
			setTyped( String( page ) );
			return;
		}
		const to = Math.min( Math.max( wanted, 1 ), pages );
		setTyped( String( to ) );
		if ( to !== page ) {
			onGo( to );
		}
	};

	const step = (
		label: string,
		symbol: string,
		className: string,
		to: number,
		enabled: boolean
	) =>
		enabled && ! disabled ? (
			<button
				type="button"
				className={ `button ${ className }` }
				aria-label={ label }
				onClick={ () => onGo( to ) }
			>
				<span aria-hidden="true">{ symbol }</span>
			</button>
		) : (
			<span
				className="tablenav-pages-navspan button disabled"
				aria-hidden="true"
			>
				{ symbol }
			</span>
		);

	const inputId = `wml-current-page-${ position }`;
	// Core styles pagination only inside .tablenav.
	return (
		<div className={ `tablenav ${ position } wml-tablenav` }>
			<div
				className={ `tablenav-pages${
					pages === 1 ? ' one-page' : ''
				}` }
			>
				<span className="displaying-num">
					{ sprintf(
						/* translators: %s: number of emails. */
						_n( '%s email', '%s emails', total, 'wpv-wml' ),
						total.toLocaleString()
					) }
				</span>
				<span className="pagination-links">
					{ step(
						__( 'First page', 'wpv-wml' ),
						'«',
						'first-page',
						1,
						page > 1
					) }{ ' ' }
					{ step(
						__( 'Previous page', 'wpv-wml' ),
						'‹',
						'prev-page',
						page - 1,
						page > 1
					) }{ ' ' }
					<span className="paging-input">
						<label
							htmlFor={ inputId }
							className="screen-reader-text"
						>
							{ __( 'Current page', 'wpv-wml' ) }
						</label>
						<input
							className="current-page"
							id={ inputId }
							type="text"
							inputMode="numeric"
							size={ Math.max( 1, String( pages ).length ) }
							value={ typed }
							disabled={ disabled }
							aria-describedby={ `${ inputId }-of` }
							onChange={ ( event ) =>
								setTyped( event.target.value )
							}
							onKeyDown={ ( event ) => {
								if ( event.key === 'Enter' ) {
									event.preventDefault();
									jump();
								}
							} }
							onBlur={ () => setTyped( String( page ) ) }
						/>
						<span
							className="tablenav-paging-text"
							id={ `${ inputId }-of` }
						>
							{ ' ' }
							{ sprintf(
								/* translators: %s: number of pages. */
								__( 'of %s', 'wpv-wml' ),
								pages.toLocaleString()
							) }
						</span>
					</span>{ ' ' }
					{ step(
						__( 'Next page', 'wpv-wml' ),
						'›',
						'next-page',
						page + 1,
						page < pages
					) }{ ' ' }
					{ step(
						__( 'Last page', 'wpv-wml' ),
						'»',
						'last-page',
						pages,
						page < pages
					) }
				</span>
			</div>
		</div>
	);
}

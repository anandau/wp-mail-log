/**
 * The email list's filters (D45): quick search, status tab, date preset or
 * custom range, conditions and the request filters. Kept in the page address
 * so a filtered view can be bookmarked and survives a reload.
 */
import { __, sprintf } from '@wordpress/i18n';

import {
	MAX_CONDITIONS,
	type Condition,
	type FilterKey,
	type FilterOperator,
	type ListQuery,
	type ListStatus,
	type StatusValue,
} from './api';
import { sourceLabel } from './status';

export type RangeKey =
	| 'any'
	| 'today'
	| 'yesterday'
	| 'last7'
	| 'this_week'
	| 'last_week'
	| 'last30'
	| 'this_month'
	| 'last_month'
	| 'this_quarter'
	| 'last_quarter'
	| 'this_year'
	| 'last_year'
	| 'custom';

export const RANGE_KEYS: RangeKey[] = [
	'any',
	'today',
	'yesterday',
	'last7',
	'this_week',
	'last_week',
	'last30',
	'this_month',
	'last_month',
	'this_quarter',
	'last_quarter',
	'this_year',
	'last_year',
	'custom',
];

export const STATUSES: ListStatus[] = [ 'all', 'logged', 'failed', 'old' ];

/** What the filter panel edits; applied together with "Apply filters". */
export interface PanelFilters {
	range: RangeKey;
	startDate: string;
	endDate: string;
	conditions: Condition[];
	relation: 'AND' | 'OR';
	withFailure: boolean;
}

export interface ListFilters extends PanelFilters {
	search: string;
	status: ListStatus;
	requestId: string | null;
}

export const EMPTY_PANEL: PanelFilters = {
	range: 'any',
	startDate: '',
	endDate: '',
	conditions: [],
	relation: 'AND',
	withFailure: false,
};

/**
 * Only the fields the filter panel owns. A ListFilters object also carries
 * search, status and request, which the panel must never hand back: they may
 * have changed while it was open.
 *
 * @param filters Panel or full list filters.
 */
export function panelOf( filters: PanelFilters ): PanelFilters {
	return {
		range: filters.range,
		startDate: filters.startDate,
		endDate: filters.endDate,
		conditions: filters.conditions,
		relation: filters.relation,
		withFailure: filters.withFailure,
	};
}

export const EMPTY_FILTERS: ListFilters = {
	...EMPTY_PANEL,
	search: '',
	status: 'all',
	requestId: null,
};

export const KEYS: FilterKey[] = [
	'to_email',
	'subject',
	'message',
	'source',
	'status',
];
const OPERATORS: FilterOperator[] = [ 'LIKE', 'NOT LIKE', '=', '!=' ];
export const STATUS_VALUES: StatusValue[] = [
	'logged',
	'failed',
	'request',
	'old',
];
const SOURCE_VALUE =
	/^(?:old|unknown:|(?:core|plugin|mu-plugin|theme):[a-z0-9_-]{1,100})$/;

/**
 * Whether a field's value is picked from a list (Source, Status) rather
 * than typed (D65).
 *
 * @param key The field.
 */
export function isChoiceKey( key: FilterKey ): boolean {
	return key === 'source' || key === 'status';
}

/**
 * The rules a field offers: is and is not for Source and Status.
 *
 * @param key The field.
 */
export function operatorsFor( key: FilterKey ): FilterOperator[] {
	return isChoiceKey( key ) ? [ '=', '!=' ] : OPERATORS;
}

/**
 * Whether a value can be one of a Source or Status condition's choices.
 *
 * @param key   `source` or `status`.
 * @param value The value.
 */
export function validChoice( key: FilterKey, value: string ): boolean {
	return key === 'status'
		? STATUS_VALUES.includes( value as StatusValue )
		: SOURCE_VALUE.test( value );
}

/**
 * A Status condition's value as the list's badge reads.
 *
 * @param value The value.
 */
export function statusValueLabel( value: string ): string {
	switch ( value ) {
		case 'logged':
			return __( 'Logged', 'wpv-wml' );
		case 'failed':
			return __( 'Failed', 'wpv-wml' );
		case 'request':
			return __( 'Failure in request', 'wpv-wml' );
		default:
			return __( 'Not tracked (old table)', 'wpv-wml' );
	}
}

/**
 * A Source condition's value, `type:slug` or `old`, as the list shows it.
 *
 * @param value The value.
 */
export function sourceValueLabel( value: string ): string {
	if ( value === 'old' ) {
		return __( 'Not tracked (old table)', 'wpv-wml' );
	}
	const at = value.indexOf( ':' );
	return sourceLabel( value.slice( 0, at ), value.slice( at + 1 ) );
}

/**
 * A condition's value as a person reads it.
 *
 * @param condition The condition.
 */
export function valueLabel( condition: Condition ): string {
	if ( condition.key === 'status' ) {
		return statusValueLabel( condition.value );
	}
	return condition.key === 'source'
		? sourceValueLabel( condition.value )
		: condition.value;
}
const DATE = /^\d{4}-\d{2}-\d{2}$/;

export function rangeLabel( key: RangeKey ): string {
	switch ( key ) {
		case 'any':
			return __( 'Any time', 'wpv-wml' );
		case 'today':
			return __( 'Today', 'wpv-wml' );
		case 'yesterday':
			return __( 'Yesterday', 'wpv-wml' );
		case 'last7':
			return __( 'Last 7 days', 'wpv-wml' );
		case 'this_week':
			return __( 'This week', 'wpv-wml' );
		case 'last_week':
			return __( 'Last week', 'wpv-wml' );
		case 'last30':
			return __( 'Last 30 days', 'wpv-wml' );
		case 'this_month':
			return __( 'This month', 'wpv-wml' );
		case 'last_month':
			return __( 'Last month', 'wpv-wml' );
		case 'this_quarter':
			return __( 'This quarter', 'wpv-wml' );
		case 'last_quarter':
			return __( 'Last quarter', 'wpv-wml' );
		case 'this_year':
			return __( 'This year', 'wpv-wml' );
		case 'last_year':
			return __( 'Last year', 'wpv-wml' );
		default:
			return __( 'Custom range', 'wpv-wml' );
	}
}

export function keyLabel( key: FilterKey ): string {
	if ( key === 'to_email' ) {
		return __( 'To', 'wpv-wml' );
	}
	switch ( key ) {
		case 'subject':
			return __( 'Subject', 'wpv-wml' );
		case 'source':
			return __( 'Source', 'wpv-wml' );
		case 'status':
			return __( 'Status', 'wpv-wml' );
		default:
			return __( 'Message', 'wpv-wml' );
	}
}

export function operatorLabel( operator: FilterOperator ): string {
	switch ( operator ) {
		case 'LIKE':
			return __( 'contains', 'wpv-wml' );
		case 'NOT LIKE':
			return __( 'does not contain', 'wpv-wml' );
		case '=':
			return __( 'is', 'wpv-wml' );
		default:
			return __( 'is not', 'wpv-wml' );
	}
}

/*
 * Calendar arithmetic on Y-m-d strings, in UTC so no local time zone or
 * daylight-saving change shifts a day. "Today" is the site's date (the server
 * compares dates in site time), falling back to the browser's.
 */
function parse( ymd: string ): Date {
	const [ year, month, day ] = ymd.split( '-' ).map( Number );
	return new Date( Date.UTC( year ?? 1970, ( month ?? 1 ) - 1, day ?? 1 ) );
}

function format( date: Date ): string {
	return date.toISOString().slice( 0, 10 );
}

function addDays( date: Date, days: number ): Date {
	const next = new Date( date );
	next.setUTCDate( next.getUTCDate() + days );
	return next;
}

function monthStart( date: Date, monthsBack = 0 ): Date {
	return new Date(
		Date.UTC( date.getUTCFullYear(), date.getUTCMonth() - monthsBack, 1 )
	);
}

export function siteToday(): string {
	const today = window.wmlAdmin?.today;
	if ( today && DATE.test( today ) ) {
		return today;
	}
	const now = new Date();
	return format(
		new Date( Date.UTC( now.getFullYear(), now.getMonth(), now.getDate() ) )
	);
}

function weekStart(): number {
	const start = Number( window.wmlAdmin?.weekStart ?? 1 );
	return start >= 0 && start <= 6 ? start : 1;
}

/**
 * The inclusive Y-m-d bounds of a date filter; empty strings mean no bound.
 *
 * @param filters The range and custom dates.
 * @param today   The site's date, Y-m-d.
 */
export function rangeDates(
	filters: Pick< PanelFilters, 'range' | 'startDate' | 'endDate' >,
	today: string = siteToday()
): { start: string; end: string } {
	const now = parse( today );
	const span = ( from: Date, to: Date = now ) => ( {
		start: format( from ),
		end: format( to ),
	} );
	const quarter = () => monthStart( now, now.getUTCMonth() % 3 );
	const week = () =>
		addDays( now, -( ( now.getUTCDay() - weekStart() + 7 ) % 7 ) );
	switch ( filters.range ) {
		case 'today':
			return span( now );
		case 'yesterday':
			return span( addDays( now, -1 ), addDays( now, -1 ) );
		case 'last7':
			return span( addDays( now, -6 ) );
		case 'this_week':
			return span( week() );
		case 'last_week':
			return span( addDays( week(), -7 ), addDays( week(), -1 ) );
		case 'last30':
			return span( addDays( now, -29 ) );
		case 'this_month':
			return span( monthStart( now ) );
		case 'last_month':
			return span(
				monthStart( now, 1 ),
				addDays( monthStart( now ), -1 )
			);
		case 'this_quarter':
			return span( quarter() );
		case 'last_quarter':
			return span( monthStart( quarter(), 3 ), addDays( quarter(), -1 ) );
		case 'this_year':
			return span( new Date( Date.UTC( now.getUTCFullYear(), 0, 1 ) ) );
		case 'last_year':
			return span(
				new Date( Date.UTC( now.getUTCFullYear() - 1, 0, 1 ) ),
				new Date( Date.UTC( now.getUTCFullYear() - 1, 11, 31 ) )
			);
		case 'custom':
			return { start: filters.startDate, end: filters.endDate };
		default:
			return { start: '', end: '' };
	}
}

/**
 * The list request for the filters and a page.
 *
 * @param filters The applied filters.
 * @param page    Page number.
 * @param perPage Page size.
 */
export function toQuery(
	filters: ListFilters,
	page: number,
	perPage: number
): ListQuery {
	const { start, end } = rangeDates( filters );
	return {
		page,
		perPage,
		startDate: start,
		endDate: end,
		conditions: filters.conditions,
		relation: filters.relation,
		withFailure: filters.withFailure,
		requestId: filters.requestId,
		search: filters.search.trim(),
		status: filters.status,
	};
}

/**
 * Number of filters set in the panel, shown on the Filters button.
 *
 * @param filters The applied filters.
 */
export function panelCount( filters: PanelFilters ): number {
	return (
		( filters.range === 'any' ? 0 : 1 ) +
		filters.conditions.filter( ( condition ) => condition.value !== '' )
			.length +
		( filters.withFailure ? 1 : 0 )
	);
}

export type ChipKey = 'search' | 'range' | 'failure' | `condition-${ number }`;

export interface Chip {
	key: ChipKey;
	label: string;
}

/**
 * One removable chip per applied filter, in the order they apply.
 *
 * @param filters The applied filters.
 */
export function chips( filters: ListFilters ): Chip[] {
	const out: Chip[] = [];
	if ( filters.search.trim() !== '' ) {
		out.push( {
			key: 'search',
			label: sprintf(
				/* translators: %s: search text. */
				__( 'Search: “%s”', 'wpv-wml' ),
				filters.search.trim()
			),
		} );
	}
	if ( filters.range === 'custom' ) {
		const { start, end } = rangeDates( filters );
		if ( start || end ) {
			out.push( {
				key: 'range',
				label: sprintf(
					/* translators: 1: first date, 2: last date (either may be "…"). */
					__( 'Dates: %1$s – %2$s', 'wpv-wml' ),
					start || '…',
					end || '…'
				),
			} );
		}
	} else if ( filters.range !== 'any' ) {
		out.push( { key: 'range', label: rangeLabel( filters.range ) } );
	}
	let first = true;
	filters.conditions.forEach( ( condition, index ) => {
		if ( condition.value === '' ) {
			return;
		}
		const text = sprintf(
			/* translators: 1: field, 2: rule, 3: value. */
			__( '%1$s %2$s “%3$s”', 'wpv-wml' ),
			keyLabel( condition.key ),
			operatorLabel( condition.operator ),
			valueLabel( condition )
		);
		out.push( {
			key: `condition-${ index }`,
			label: first
				? text
				: sprintf(
						/* translators: 1: AND or OR, 2: a condition. */
						__( '%1$s %2$s', 'wpv-wml' ),
						filters.relation === 'OR'
							? __( 'OR', 'wpv-wml' )
							: __( 'AND', 'wpv-wml' ),
						text
				  ),
		} );
		first = false;
	} );
	if ( filters.withFailure ) {
		out.push( {
			key: 'failure',
			label: __( 'From requests with a mail failure', 'wpv-wml' ),
		} );
	}
	return out;
}

/**
 * The filters without one chip's filter.
 *
 * @param filters The applied filters.
 * @param key     The chip removed.
 */
export function withoutChip( filters: ListFilters, key: ChipKey ): ListFilters {
	if ( key === 'search' ) {
		return { ...filters, search: '' };
	}
	if ( key === 'range' ) {
		return { ...filters, range: 'any', startDate: '', endDate: '' };
	}
	if ( key === 'failure' ) {
		return { ...filters, withFailure: false };
	}
	const index = Number( key.slice( 'condition-'.length ) );
	return {
		...filters,
		conditions: filters.conditions.filter( ( _, at ) => at !== index ),
	};
}

/*
 * Page-address form. `page` (the admin screen slug) and any other argument
 * are kept as they are.
 */
const ARGS = [
	'wml_search',
	'wml_status',
	'wml_range',
	'wml_from',
	'wml_to',
	'wml_match',
	'wml_cond',
	'wml_failure',
] as const;

/**
 * Filters read from a page address; anything invalid is left at its default.
 *
 * @param search The address's query string.
 */
export function fromUrl( search: string ): ListFilters {
	const params = new URLSearchParams( search );
	const status = params.get( 'wml_status' ) as ListStatus | null;
	const range = params.get( 'wml_range' ) as RangeKey | null;
	const from = params.get( 'wml_from' ) ?? '';
	const to = params.get( 'wml_to' ) ?? '';
	const conditions: Condition[] = [];
	for ( const raw of params.getAll( 'wml_cond' ) ) {
		const [ key, operator, ...rest ] = raw.split( '|' );
		const value = rest.join( '|' );
		if (
			KEYS.includes( key as FilterKey ) &&
			operatorsFor( key as FilterKey ).includes(
				operator as FilterOperator
			) &&
			( ! isChoiceKey( key as FilterKey ) ||
				validChoice( key as FilterKey, value ) ) &&
			conditions.length < MAX_CONDITIONS
		) {
			conditions.push( {
				key: key as FilterKey,
				operator: operator as FilterOperator,
				value,
			} );
		}
	}
	return {
		search: ( params.get( 'wml_search' ) ?? '' ).slice( 0, 200 ),
		status: status && STATUSES.includes( status ) ? status : 'all',
		range: range && RANGE_KEYS.includes( range ) ? range : 'any',
		startDate: DATE.test( from ) ? from : '',
		endDate: DATE.test( to ) ? to : '',
		conditions,
		relation: params.get( 'wml_match' ) === 'OR' ? 'OR' : 'AND',
		withFailure: params.get( 'wml_failure' ) === '1',
		requestId: null,
	};
}

/**
 * The page address with the filters; defaults are left out.
 *
 * @param href    The current address.
 * @param filters The applied filters.
 */
export function toUrl( href: string, filters: ListFilters ): string {
	const url = new URL( href );
	ARGS.forEach( ( arg ) => url.searchParams.delete( arg ) );
	const set = ( arg: ( typeof ARGS )[ number ], value: string ) =>
		url.searchParams.append( arg, value );
	if ( filters.search.trim() !== '' ) {
		set( 'wml_search', filters.search.trim() );
	}
	if ( filters.status !== 'all' ) {
		set( 'wml_status', filters.status );
	}
	if ( filters.range !== 'any' ) {
		set( 'wml_range', filters.range );
	}
	if ( filters.range === 'custom' && filters.startDate ) {
		set( 'wml_from', filters.startDate );
	}
	if ( filters.range === 'custom' && filters.endDate ) {
		set( 'wml_to', filters.endDate );
	}
	const conditions = filters.conditions.filter(
		( condition ) => condition.value !== ''
	);
	conditions.forEach( ( condition ) =>
		set(
			'wml_cond',
			`${ condition.key }|${ condition.operator }|${ condition.value }`
		)
	);
	if ( conditions.length > 1 && filters.relation === 'OR' ) {
		set( 'wml_match', 'OR' );
	}
	if ( filters.withFailure ) {
		set( 'wml_failure', '1' );
	}
	return url.toString();
}

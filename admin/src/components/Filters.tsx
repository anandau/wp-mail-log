import {
	Button,
	CheckboxControl,
	Flex,
	FlexItem,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	MAX_CONDITIONS,
	fetchSources,
	type Condition,
	type FilterKey,
	type FilterOperator,
	type Source,
} from '../api';
import {
	EMPTY_PANEL,
	KEYS,
	RANGE_KEYS,
	STATUS_VALUES,
	isChoiceKey,
	keyLabel,
	operatorLabel,
	operatorsFor,
	panelOf,
	rangeLabel,
	sourceValueLabel,
	statusValueLabel,
	type PanelFilters,
	type RangeKey,
} from '../listState';

interface Props {
	applied: PanelFilters;
	onApply: ( values: PanelFilters ) => void;
	onClose: () => void;
	/** Whether old-table rows can be listed, so "Not tracked (old table)" is offered. */
	oldTable?: boolean;
}

/**
 * A condition moved to another field: the rule and value carry over only
 * when the new field accepts them. Source starts at WordPress core and
 * Status at Failed, the usual reasons to filter by them.
 *
 * @param condition The condition.
 * @param key       The new field.
 */
function withKey( condition: Condition, key: FilterKey ): Condition {
	if ( isChoiceKey( key ) ) {
		return {
			key,
			operator: condition.operator === '!=' ? '!=' : '=',
			value: key === 'status' ? 'failed' : 'core:wordpress',
		};
	}
	return isChoiceKey( condition.key )
		? { key, operator: 'LIKE', value: '' }
		: { ...condition, key };
}

/*
 * The full filter builder (D45), opened from the Filters button: a date
 * preset or custom range, any number of conditions matched with AND or OR,
 * and the "requests with a mail failure" filter. Changes apply only on
 * submit, so typing does not query the log on every key.
 */
export function Filters( {
	applied,
	onApply,
	onClose,
	oldTable = false,
}: Props ) {
	const [ values, setValues ] = useState< PanelFilters >( () => ( {
		...panelOf( applied ),
		conditions:
			applied.conditions.length > 0
				? applied.conditions
				: [ { key: 'subject', operator: 'LIKE', value: '' } ],
	} ) );

	// The Source choices load the first time a Source condition is shown.
	const [ sources, setSources ] = useState< Source[] | null >( null );
	const wantsSources = values.conditions.some(
		( condition ) => condition.key === 'source'
	);
	useEffect( () => {
		if ( ! wantsSources || sources !== null ) {
			return;
		}
		let live = true;
		fetchSources()
			.then( ( response ) => {
				if ( live ) {
					setSources( response.sources );
				}
			} )
			.catch( () => {
				if ( live ) {
					setSources( [] );
				}
			} );
		return () => {
			live = false;
		};
	}, [ wantsSources, sources ] );

	const choices = ( condition: Condition ) => {
		const list: string[] =
			condition.key === 'status'
				? STATUS_VALUES.filter( ( value ) => value !== 'old' )
				: ( sources ?? [] ).map(
						( source ) => `${ source.type }:${ source.slug }`
				  );
		if ( oldTable ) {
			list.push( 'old' );
		}
		// A value from the page address that is not listed stays choosable.
		if ( ! list.includes( condition.value ) ) {
			list.push( condition.value );
		}
		return list.map( ( value ) => ( {
			label:
				condition.key === 'status'
					? statusValueLabel( value )
					: sourceValueLabel( value ),
			value,
		} ) );
	};

	const setCondition = ( index: number, change: Partial< Condition > ) =>
		setValues( ( current ) => ( {
			...current,
			conditions: current.conditions.map( ( condition, at ) =>
				at === index ? { ...condition, ...change } : condition
			),
		} ) );

	const relationWord =
		values.relation === 'OR'
			? __( 'OR', 'wpv-wml' )
			: __( 'AND', 'wpv-wml' );

	return (
		<form
			className="wml-filters"
			id="wml-filters"
			aria-label={ __( 'Filter emails', 'wpv-wml' ) }
			onSubmit={ ( event ) => {
				event.preventDefault();
				onApply( {
					...panelOf( values ),
					conditions: values.conditions
						.map( ( condition ) => ( {
							...condition,
							value: condition.value.trim(),
						} ) )
						.filter( ( condition ) => condition.value !== '' ),
				} );
			} }
		>
			<Flex align="flex-end" justify="flex-start" wrap gap={ 3 }>
				<FlexItem>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Date', 'wpv-wml' ) }
						value={ values.range }
						options={ RANGE_KEYS.map( ( key ) => ( {
							label: rangeLabel( key ),
							value: key,
						} ) ) }
						onChange={ ( range ) =>
							setValues( ( current ) => ( {
								...current,
								range: range as RangeKey,
							} ) )
						}
					/>
				</FlexItem>
				{ values.range === 'custom' && (
					<>
						<FlexItem>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								type="date"
								label={ __( 'From', 'wpv-wml' ) }
								value={ values.startDate }
								max={ values.endDate || undefined }
								onChange={ ( startDate ) =>
									setValues( ( current ) => ( {
										...current,
										startDate,
									} ) )
								}
							/>
						</FlexItem>
						<FlexItem>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								type="date"
								label={ __( 'To date', 'wpv-wml' ) }
								value={ values.endDate }
								min={ values.startDate || undefined }
								onChange={ ( endDate ) =>
									setValues( ( current ) => ( {
										...current,
										endDate,
									} ) )
								}
							/>
						</FlexItem>
					</>
				) }
				{ values.conditions.length > 1 && (
					<FlexItem>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Match', 'wpv-wml' ) }
							value={ values.relation }
							options={ [
								{
									label: __(
										'All conditions (AND)',
										'wpv-wml'
									),
									value: 'AND',
								},
								{
									label: __(
										'Any condition (OR)',
										'wpv-wml'
									),
									value: 'OR',
								},
							] }
							onChange={ ( relation ) =>
								setValues( ( current ) => ( {
									...current,
									relation: relation === 'OR' ? 'OR' : 'AND',
								} ) )
							}
						/>
					</FlexItem>
				) }
			</Flex>

			{ values.conditions.map( ( condition, index ) => (
				<fieldset className="wml-condition" key={ index }>
					<legend className="screen-reader-text">
						{ sprintf(
							/* translators: %d: condition number. */
							__( 'Condition %d', 'wpv-wml' ),
							index + 1
						) }
					</legend>
					<Flex align="flex-end" justify="flex-start" wrap gap={ 3 }>
						<FlexItem className="wml-condition-join">
							{ index === 0
								? __( 'Where', 'wpv-wml' )
								: relationWord }
						</FlexItem>
						<FlexItem>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Field', 'wpv-wml' ) }
								value={ condition.key }
								options={ KEYS.map( ( key ) => ( {
									label: keyLabel( key ),
									value: key,
								} ) ) }
								onChange={ ( key ) =>
									setCondition(
										index,
										withKey( condition, key as FilterKey )
									)
								}
							/>
						</FlexItem>
						<FlexItem>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Rule', 'wpv-wml' ) }
								value={ condition.operator }
								options={ operatorsFor( condition.key ).map(
									( operator ) => ( {
										label: operatorLabel( operator ),
										value: operator,
									} )
								) }
								onChange={ ( operator ) =>
									setCondition( index, {
										operator: operator as FilterOperator,
									} )
								}
							/>
						</FlexItem>
						<FlexItem isBlock>
							{ isChoiceKey( condition.key ) ? (
								<SelectControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									label={ __( 'Value', 'wpv-wml' ) }
									value={ condition.value }
									options={ choices( condition ) }
									help={
										condition.key === 'source' &&
										sources === null
											? __(
													'Loading sources…',
													'wpv-wml'
											  )
											: undefined
									}
									onChange={ ( value ) =>
										setCondition( index, { value } )
									}
								/>
							) : (
								<TextControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									label={ __( 'Value', 'wpv-wml' ) }
									value={ condition.value }
									onChange={ ( value ) =>
										setCondition( index, { value } )
									}
								/>
							) }
						</FlexItem>
						<FlexItem>
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								isDestructive
								label={ sprintf(
									/* translators: %d: condition number. */
									__( 'Remove condition %d', 'wpv-wml' ),
									index + 1
								) }
								onClick={ () =>
									setValues( ( current ) => ( {
										...current,
										conditions: current.conditions.filter(
											( _, at ) => at !== index
										),
									} ) )
								}
							>
								{ __( 'Remove', 'wpv-wml' ) }
							</Button>
						</FlexItem>
					</Flex>
				</fieldset>
			) ) }

			<div className="wml-filter-failure">
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Only emails from requests with a mail failure',
						'wpv-wml'
					) }
					checked={ values.withFailure }
					onChange={ ( withFailure ) =>
						setValues( ( current ) => ( {
							...current,
							withFailure,
						} ) )
					}
				/>
			</div>

			<Flex
				justify="flex-start"
				gap={ 2 }
				wrap
				className="wml-filter-actions"
			>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ values.conditions.length >= MAX_CONDITIONS }
					onClick={ () =>
						setValues( ( current ) => ( {
							...current,
							conditions: [
								...current.conditions,
								{ key: 'subject', operator: 'LIKE', value: '' },
							],
						} ) )
					}
				>
					{ __( 'Add condition', 'wpv-wml' ) }
				</Button>
				<Button __next40pxDefaultSize variant="primary" type="submit">
					{ __( 'Apply filters', 'wpv-wml' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ () => {
						setValues( {
							...EMPTY_PANEL,
							conditions: [
								{ key: 'subject', operator: 'LIKE', value: '' },
							],
						} );
						onApply( EMPTY_PANEL );
					} }
				>
					{ __( 'Clear', 'wpv-wml' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Close', 'wpv-wml' ) }
				</Button>
			</Flex>
		</form>
	);
}

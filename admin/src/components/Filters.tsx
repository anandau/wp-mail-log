import {
	Button,
	CheckboxControl,
	Flex,
	FlexItem,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	MAX_CONDITIONS,
	type Condition,
	type FilterKey,
	type FilterOperator,
	type ListQuery,
} from '../api';

export type FilterValues = Pick<
	ListQuery,
	'startDate' | 'endDate' | 'conditions' | 'relation' | 'withFailure'
>;

export const EMPTY_FILTERS: FilterValues = {
	startDate: '',
	endDate: '',
	conditions: [],
	relation: 'AND',
	withFailure: false,
};

interface Props {
	applied: FilterValues;
	onApply: ( values: FilterValues ) => void;
}

/*
 * Date range and search conditions. Changes apply only on submit, so typing
 * does not query the log on every key.
 */
export function Filters( { applied, onApply }: Props ) {
	const [ values, setValues ] = useState< FilterValues >( applied );

	const keys: { label: string; value: FilterKey }[] = [
		{ label: __( 'To', 'wpv-wml' ), value: 'to_email' },
		{ label: __( 'Subject', 'wpv-wml' ), value: 'subject' },
		{ label: __( 'Message', 'wpv-wml' ), value: 'message' },
	];
	const operators: { label: string; value: FilterOperator }[] = [
		{ label: __( 'contains', 'wpv-wml' ), value: 'LIKE' },
		{ label: __( 'does not contain', 'wpv-wml' ), value: 'NOT LIKE' },
		{ label: __( 'is', 'wpv-wml' ), value: '=' },
		{ label: __( 'is not', 'wpv-wml' ), value: '!=' },
	];

	const setCondition = ( index: number, change: Partial< Condition > ) =>
		setValues( ( current ) => ( {
			...current,
			conditions: current.conditions.map( ( condition, at ) =>
				at === index ? { ...condition, ...change } : condition
			),
		} ) );

	return (
		<form
			className="wml-filters"
			aria-label={ __( 'Filter emails', 'wpv-wml' ) }
			onSubmit={ ( event ) => {
				event.preventDefault();
				onApply( values );
			} }
		>
			<Flex align="flex-end" justify="flex-start" wrap gap={ 3 }>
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
				{ values.conditions.length > 1 && (
					<FlexItem>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Match', 'wpv-wml' ) }
							value={ values.relation }
							options={ [
								{
									label: __( 'All conditions', 'wpv-wml' ),
									value: 'AND',
								},
								{
									label: __( 'Any condition', 'wpv-wml' ),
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
						<FlexItem>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Field', 'wpv-wml' ) }
								value={ condition.key }
								options={ keys }
								onChange={ ( key ) =>
									setCondition( index, {
										key: key as FilterKey,
									} )
								}
							/>
						</FlexItem>
						<FlexItem>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Rule', 'wpv-wml' ) }
								value={ condition.operator }
								options={ operators }
								onChange={ ( operator ) =>
									setCondition( index, {
										operator: operator as FilterOperator,
									} )
								}
							/>
						</FlexItem>
						<FlexItem isBlock>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Value', 'wpv-wml' ) }
								value={ condition.value }
								onChange={ ( value ) =>
									setCondition( index, { value } )
								}
							/>
						</FlexItem>
						<FlexItem>
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								isDestructive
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

			<Flex justify="flex-start" gap={ 2 } className="wml-filter-actions">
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
						setValues( EMPTY_FILTERS );
						onApply( EMPTY_FILTERS );
					} }
				>
					{ __( 'Clear', 'wpv-wml' ) }
				</Button>
			</Flex>
		</form>
	);
}

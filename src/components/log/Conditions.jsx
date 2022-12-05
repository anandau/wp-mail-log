/* eslint-disable jsx-a11y/no-noninteractive-element-interactions */
/* eslint-disable jsx-a11y/no-static-element-interactions */
/* eslint-disable jsx-a11y/click-events-have-key-events */
/* eslint-disable react/prop-types */
import React, { useEffect, useState } from 'react';
import { HiOutlineMinusCircle } from '@react-icons/all-files/hi/HiOutlineMinusCircle';
import { GrPowerReset } from '@react-icons/all-files/gr/GrPowerReset';
import { AiOutlinePlus } from '@react-icons/all-files/ai/AiOutlinePlus';
import Button from '../shared/Buttons';
import DropDown from '../shared/DropDown';
import Input from '../shared/Input';

function Conditions({
	submissionsCount,
	isPrimaryButton,
	loading,
	setFilters,
	filterRelation,
	setFilterRelation,
	filters,
	applyFilters,
	clearFilters,
	disabled,
}) {
	const addNewFilter = () => {
		setFilters((prevFilters) => [
			...prevFilters,
			{
				filter: '',
				key: 'contain',
				operator: 'LIKE',
				value: '',
			},
		]);
	};

	return (
		<div className="wml-sf-conditions wml-space-y-4">
			<Relation
				loading={loading}
				filterRelation={filterRelation}
				setFilterRelation={setFilterRelation}
			/>
			{filters.map((filter, index) => (
				<>
					<Condition
						loading={loading}
						filter={filter}
						setFilters={setFilters}
						index={index}
						isDelete={filters.length > 1}
					/>
				</>
			))}
			<p
				onClick={addNewFilter}
				className="wml-underline wml-cursor-pointer wml-inline-flex wml-items-center wml-space-x-2 "
			>
				<AiOutlinePlus />
				<span>Add New Condition</span>
			</p>

			<div className="wml-flex wml-gap-2 wml-items-center">
				{isPrimaryButton && (
					<Button
						loading={loading}
						disabled={
							disabled &&
							(loading || !filters.every((filter) => filter.filter !== ''))
						}
						onClick={applyFilters}
					>
						Apply Filter
					</Button>
				)}

				{/* <IconButton
					onClick={clearFilters}
					loading={loading}
					disabled={loading}
					icon={GrPowerReset}
					title="Clear filters"
				/> */}
                <Button title='Clear Filter' variant='' className='wml-border-0 wml-bg-white wml-cursor-pointer' onClick={clearFilters}><GrPowerReset /></Button>
				{/* <Button
					icon={GrPowerReset}
					variant="secondary"
					onClick={clearFilters}
				/> */}
				{/* {submissionsCount > 0 && (
					<span className="wml-number-circle hover:wml-bg-indigo-700 wml-rounded-full wml-shadow-sm wml-text-white wml-bg-indigo-600 ">
						<span>{submissionsCount}</span>
					</span>
				)} */}
			</div>
		</div>
	);
}

const Condition = ({ filter: f, setFilters, index, loading, isDelete }) => {
    const conditionalOperator = [
        {
            key: 'equal', value: 'Equal', operator: '='
        },
        {
            key: 'not_equal', value: 'Not Equal', operator: '!='
        },
        {
            key: 'contain', value: 'Contain', operator: 'LIKE'
        },
        {
            key: 'not_contain', value: 'Not Contain', operator: 'NOT LIKE'
        }
    ];
    const conditionColumns = [
        {
            key: 'to_email', value: 'To', icon: ''
        },
        {
            key: 'subject', value: 'Subject', icon: ''
        },
        {
            key: 'message', value: 'Message', icon: ''
        },
    ];

	// const { columns } = useRecoilValue(generalStates);
	const [options, setOptions] = useState(conditionColumns);
	const [columnTitle, setColumnTitle] = useState(
		conditionColumns?.filter((col) => col.key === f.filter)[0]
			?.value || 'Select Column'
	);
	const [operatorTitle, setOperatorTitle] = useState(
		conditionalOperator?.filter((col) => col.key === f.key)[0]?.value ||
        conditionalOperator[0].value
	);

	useEffect(() => {
		setColumnTitle(
			conditionColumns?.filter((col) => col.key === f.filter)[0]
				?.value || 'Select Column'
		);
		setOperatorTitle(
			conditionalOperator?.filter((col) => col.key === f.key)[0]?.value ||
				conditionalOperator[0].value
		);
	}, [columns, f]);

	// useEffect(() => {
	// 	setOptions(conditionColumns);
	// }, [columns]);

   
	return (
		<div className="wml-form-row wml-gap-1">
			<DropDown
				disabled={loading}
				options={options}
				onChange={(key, value) => {
					setColumnTitle(value);
					setFilters((prevFilters) => {
						const filters = [...prevFilters];
						const filter = { ...filters[index] };
						filter.filter = key;
						filters[index] = filter;
						return filters;
					});
				}}
				title={columnTitle}
				// popupClassName="wml-w-32"
			/>

			<DropDown
				disabled={loading}
				options={conditionalOperator}
				onChange={(key, value, rest) => {
					setOperatorTitle(value);
					setFilters((prevFilters) => {
						const filters = [...prevFilters];
						const filter = { ...filters[index] };
						filter.operator = rest.operator;
						filter.key = key;
						filters[index] = filter;
						return filters;
					});
				}}
				title={operatorTitle}
				// popupClassName="wml-w-32"
			/>

			<Input
				disabled={loading}
				value={f.value}
				onChange={(e) => {
					setFilters((prevFilters) => {
						const filters = [...prevFilters];
						const filter = { ...filters[index] };
						filter.value = e.target.value;
						filters[index] = filter;
						return filters;
					});
				}}
				className="wml-input-padding-y"
			/>

			{isDelete && <DeleteFilter setFilters={setFilters} index={index} />}
		</div>
	);
};

const Relation = ({ filterRelation, setFilterRelation, loading }) => {
	const operators = [{
		key: 'OR',
		value: 'OR',
		icon: '',
	},
	{
		key: 'AND',
		value: 'AND',
		icon: '',
	}];

	return (
		<div className="wml-grid wml-grid-cols-3 wml-items-center ">
			<div className="wml-form-row-label wml-font-medium">
				{filterRelation === 'OR'
					? 'Any of the condition must be met'
					: 'Every condition must be met'}
			</div>
			<div className="wml-form-row-value">
				<DropDown
					disabled={loading}
					options={operators}
					onChange={(key) => {
						setFilterRelation(key);
					}}
					title={filterRelation}
					// popupClassName="wml-w-32"
				/>
			</div>
		</div>
	);
};

const DeleteFilter = ({ setFilters, index }) => {
	const onDelete = () => {
		setFilters((prevFilters) => prevFilters.filter((_, i) => i !== index));
	};

	return (
		<HiOutlineMinusCircle
			onClick={onDelete}
			className="wml-w-5 wml-h-5 wml-cursor-pointer wml-mr-3 wml-text-gray-400 group-hover:wml-text-gray-500"
		/>
	);
};
export default Conditions;

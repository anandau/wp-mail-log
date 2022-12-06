/* eslint-disable react/prop-types */
import React, { useEffect, useState } from 'react';
import { HiOutlineX } from '@react-icons/all-files/hi/HiOutlineX';
import Button from '../shared/Buttons';
import Conditions from './Conditions';

function SubmissionsFilters({
	submissionsCount,
	setShowFilters,
	isCloseBtn = true,
	isPrimaryButton = true,
	applyFilter,
	filters,
	setFilters
}) {
	
	const [filterRelation, setFilterRelation] = useState();

	const applyFilters = () => {
		const checker = filters.every((filter) => filter.filter !== '');

		if (!checker) return;

		applyFilter(filters, filterRelation);
	};

	const clearFilters = () => {
		setFilters([
			{
				filter: '',
				operator: 'LIKE',
				key: 'contain',
				value: '',
			},
		]);

		setFilterRelation('OR');
		applyFilter([], filterRelation);
	};

	return (
		<div className="wml-submissions-filter-wrapper wml-relative">
			<div
				style={{
					width: isPrimaryButton ? '70%' : '',
				}}
				className="wml-space-y-4"
			>
				<Conditions
					isPrimaryButton={isPrimaryButton}
					submissionsCount={submissionsCount}
					loading={false}
					setFilters={setFilters}
					filterRelation={filterRelation}
					setFilterRelation={setFilterRelation}
					filters={filters}
					applyFilters={applyFilters}
					clearFilters={clearFilters}
					disabled={true}
				/>
			</div>
			{isCloseBtn && (
				<div className="wml-absolute wml-top-0 wml-right-0 wml-mt-4 wml-mr-4 wml-cursor-pointer">
					<Button
						onClick={() => setShowFilters(false)}
						title={"Close Filter"}
						size="medium"
						variant="primary"
						className="wml-button wml-m-1 wml-py-3 wml-px-2 wml-h-8 wml-border-rounded wml-text-xl"
						>
						<HiOutlineX />
					</Button>
				</div>
			)}
		</div>
	);
}

export default SubmissionsFilters;

/* eslint-disable no-shadow */
/* eslint-disable import/no-extraneous-dependencies */
/* eslint-disable react/prop-types */
/* eslint-disable react/jsx-props-no-spreading */
import React, { useState } from 'react';
import 'react-dates/initialize';
import 'react-dates/lib/css/_datepicker.css';
// import { DateRangePicker } from 'react-dates';
import DateRangePicker from 'react-dates/lib/components/DateRangePicker';
import './index.scss';

function DatePickerCustom({
	presets,
	date,
	preset,
	onChange,
	isOutsideRange,
	disabled,
	className = 'wml-pr-3',
}) {
	const [focusedInput, setFocusedInput] = useState();

	const renderDatePresets = () => (
		<div className="wml-shadow-md wml-date-picker-presets wml-max-h-72 wml-overflow-y-scroll wml-flex wml-flex-col wml-p-1 wml-gap-1">
			{presets.map(({ text, start, end, key, active }, index) => (
				<button
					className={` ${active ? 'wml-bg-gray-50' : 'wml-bg-gray-200'}`}
					key={key}
					type="button"
					onClick={() => {
						onChange({
							startDate: start,
							endDate: end,
							preset: key,
							closePopup: setFocusedInput,
							index,
						});
					}}
				>
					{text}
				</button>
			))}
		</div>
	);

	return (
		<div
			className={`wml-date-picker-wrapper  wml-border-0 wml-border-gray-300 ${className}`}
		>
			<DateRangePicker
				isOutsideRange={isOutsideRange}
				displayFormat="DD/MM/YYYY"
				calendarInfoPosition="before"
				renderCalendarInfo={renderDatePresets}
				startDate={date?.start}
				startDateId="start-date"
				endDate={date?.end}
				endDateId="end-date"
				onDatesChange={({ startDate, endDate }) => {
					onChange({
						startDate,
						endDate,
						preset: 'Custom',
						closePopup: startDate && endDate ? setFocusedInput : null,
					});
				}}
				focusedInput={focusedInput}
				onFocusChange={(fi) => {
					setFocusedInput(fi);
				}}
				// input box
				disabled={false}
				keepOpenOnDateSelect={disabled}
				noBorder
				minimumNights={0}
			/>
		</div>
	);
}

export default DatePickerCustom;

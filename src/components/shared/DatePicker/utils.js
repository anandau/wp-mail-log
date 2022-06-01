/* eslint-disable import/no-extraneous-dependencies */
import moment from 'moment';

export const getPresets = () => [
	{
		text: 'Today',
		key: 'Today',
		start: moment(),
		end: moment(),
		active: false,
	},
	{
		text: 'Yesterday',
		key: 'Yesterday',
		start: moment().subtract(1, 'day'),
		end: moment().subtract(1, 'day'),
		active: false,
	},
	{
		text: 'This Week',
		key: 'This_Week',
		start: moment().startOf('isoWeek'),
		end: moment().endOf('isoWeek'),
		active: false,
	},
	{
		text: 'Last Week',
		key: 'Last_Week',
		start: moment().subtract(1, 'week').startOf('isoWeek'),
		end: moment().subtract(1, 'week').endOf('isoWeek'),
		active: false,
	},
	{
		text: 'Last 30 Days',
		key: 'Last_30_Days',
		start: moment().subtract(29, 'days'),
		end: moment(),
		active: false,
	},
	{
		text: 'This Month',
		key: 'This_Month',
		start: moment().startOf('month'),
		end: moment().endOf('month'),
		active: false,
	},
	{
		text: 'Last Month',
		key: 'Last_Month',
		start: moment().subtract(1, 'month').startOf('month'),
		end: moment().subtract(1, 'month').endOf('month'),
		active: false,
	},
	{
		text: 'This Quarter',
		key: 'This_Quarter',
		start: moment().startOf('quarter'),
		end: moment().endOf('quarter'),
		active: false,
	},
	{
		text: 'Last Quarter',
		key: 'Last_Quarter',
		start: moment().quarter(moment().quarter() - 1).startOf('quarter'),
		end: moment().quarter(moment().quarter() - 1).endOf('quarter'),
		active: false,
	},
	{
		text: 'This Year',
		key: 'This_Year',
		start: moment().startOf('year'),
		end: moment().endOf('year'),
		active: true,
	},
	{
		text: 'Last Year',
		key: 'Last_Year',
		start: moment().startOf('year').subtract(1, 'year'),
		end: moment().endOf('year').subtract(1, 'year'),
		active: false,
	},
	{
		text: 'All Time',
		key: 'All_Time',
		start: moment('2021-01-01'),
		end: moment(),
		active: false,
	},
];

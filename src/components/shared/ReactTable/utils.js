export const onRowClick = (page, currentRow, toggleRowExpanded) => {
	page.forEach((row) => {
		if (currentRow.id === row.id) {
			toggleRowExpanded(row.id);
		} else {
			toggleRowExpanded(row.id, false);
		}
	});
};

export const getPageSizes = () => 5;

// export const getPageSizes = () => [
// 	{
// 		key: '5',
// 		value: 5,
// 	},
// 	{
// 		key: '10',
// 		value: 10,
// 	},
// 	{
// 		key: '20',
// 		value: 20,
// 	},
// 	{
// 		key: '30',
// 		value: 30,
// 	},
// 	{
// 		key: '40',
// 		value: 40,
// 	},
// 	{
// 		key: '50',
// 		value: 50,
// 	},
// 	{
// 		key: '100',
// 		value: 100,
// 	},
// ];

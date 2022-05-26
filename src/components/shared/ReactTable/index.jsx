import React, {
	forwardRef,
	useCallback,
	useEffect,
	useRef,
	useState,
} from 'react';
import {
	useExpanded,
	usePagination,
	useRowSelect,
	useTable,
} from 'react-table';
import './index.scss';
import {onRowClick} from './utils';
import SidePanel from '../SidePanel';
import ExpandedData from './expandedData';
import ReactTablePagination from './react-table-pagination';
import LoadingTable from '../Loader/table'
import NoDataFound from '../NoDataFound'

function ReactTable({
	data,
	onRowSelected,
	columns: cols,
	totalPageCount,
	onFetch,
	loading,
	checkboxes = true,
	resetError,
	type = 'submission',
	quickActions,
}) {
    const [columns, setColumns] = useState(cols);
    const [skipPageReset, setSkipPageReset] = useState(false);

    console.log('cols ', cols);
	console.log('data ', data);
	
    const fetchData = useCallback(
		({ pageSize, pageIndex }) => {
			onFetch(pageIndex, pageSize);
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
    );
	
    useEffect(() => {
		setColumns(cols);
	}, [cols]);

    useEffect(() => {
		setSkipPageReset(false);
	}, [data]);
	
    const IndeterminateCheckbox = forwardRef(
		({ indeterminate, isAll, ...rest }, ref) => {
			const defaultRef = useRef();
			const resolvedRef = ref || defaultRef;

			useEffect(() => {
				resolvedRef.current.indeterminate = indeterminate;
			}, [resolvedRef, indeterminate]);

			return (
				<>
					<input
						onClick={() => {
							if (isAll) {
								toggleAllRowsExpanded(false);
							} else {
								toggleAllRowsExpanded();
							}
						}}
						type="checkbox"
						ref={resolvedRef}
						{...rest}
					/>
				</>
			);
		}
    );
    
    const tableInstance = useTable(
		{
			columns,
			data,
			// defaultColumn,
			// autoResetPage: !skipPageReset,
			initialState: {
				pageIndex: 0,
				pageSize: 5,
			},
			manualPagination: true,
			pageCount: totalPageCount,
		},
		useExpanded,
		usePagination,
		useRowSelect,
		(hooks) => {
			!checkboxes
				? hooks.visibleColumns.push((columns) => [...columns])
				: hooks.visibleColumns.push((columns) => [
						{
							id: 'wml-rt-selection',
							Header: ({ getToggleAllRowsSelectedProps }) => (
								<div>
									<IndeterminateCheckbox
										isAll
										{...getToggleAllRowsSelectedProps()}
										t
									/>
								</div>
							),
							Cell: ({ row }) => (
								<div>
									<IndeterminateCheckbox
										isAll={false}
										{...row.getToggleRowSelectedProps()}
									/>
								</div>
							),
						},
						...columns,
				  ]);
		}
    );
    
    const {
		getTableProps,
		getTableBodyProps,
		headerGroups,
		prepareRow,
		visibleColumns,
		page,
		canPreviousPage,
		canNextPage,
		pageOptions,
		pageCount,
		gotoPage,
		nextPage,
		previousPage,
		setPageSize,
		toggleRowExpanded,
		selectedFlatRows,
		toggleAllRowsExpanded,
		state: { pageIndex, pageSize, selectedRowIds },
	} = tableInstance;
	console.log('table instance ', tableInstance);
	// Create a function that will render our row sub components
	const renderRowSubComponent = React.useCallback(
		({ row, columns }) => (
			<>
				<SidePanel
					onClose={() => {
						toggleAllRowsExpanded(false);
					}}
				>
					<ExpandedData row={row} cols={columns} />
				</SidePanel>
				{/* <SubComponent row={row} subComponentMargin={subComponentMargin} /> */}
			</>
		),
		[]
	);

	useEffect(() => {
		console.log('page index r ', pageIndex);
		fetchData({
			pageIndex,
			pageSize,
		});
	}, [fetchData, pageIndex, pageSize]);

	useEffect(() => {
		onRowSelected &&
			onRowSelected(selectedFlatRows.map((row) => row.original.id));
	}, [selectedFlatRows]);

    return (
		<>
			{loading ? (
				<LoadingTable />
			) : totalPageCount <= 0 ? (
				<NoDataFound />
			) : (
				<>
					<div
						// onScroll={(e) => {
						// 	const { scrollLeft } = e.target;
						// 	debounce(() => {
						// 		console.log({ scrollLeft });
						// 		if (scrollLeft >= 14) {
						// 			setMinimizeStatus(true);
						// 		} else {
						// 			setMinimizeStatus(false);
						// 		}
						// 	}, 1000);
						// }}
						// className="wml-relative wml-rt-wrapper wml-rounded-sm wml-overflow-x-scroll"
						className=" wml-rt-wrapper wml-rounded-sm wml-overflow-x-scroll"
					>
						<table
							className='wml-min-w-full wml-divide-y wml-divide-gray-200 wml-border-collapse'
							{...getTableProps()}
						>
							<thead className="wml-bg-gray-50 wml-border-0 wml-border-solid wml-border-b wml-border-gray-200">
								{headerGroups.map((headerGroup) => (
									<tr {...headerGroup.getHeaderGroupProps()}>
										{headerGroup.headers.map((column) => (
											<th
												className={` ${column?.id} wml-rt-head-th `}
												{...column.getHeaderProps()}
											>
												{column.render('Header')}
											</th>
										))}
									</tr>
								))}
							</thead>
							<tbody
								className="wml-bg-white wml-divide-y wml-divide-gray-200"
								{...getTableBodyProps()}
							>
								{page.map((row, i) => {
									prepareRow(row);

									return (
										<>
											<tr
												className="wml-group wml-border-solid wml-cursor-pointer wml-border-0"
												{...row.getRowProps()}
												// {...row.getToggleRowExpandedProps()}
												onClick={() => {
													onRowClick(page, row, toggleRowExpanded);
												}}
											>
												{row.cells.map((cell) => (
													<td
														className={`wml-data-row group-hover:wml-bg-gray-100 ${
															cell?.column?.id
														} ${row?.isExpanded ? 'wml-bg-light-gray' : ''}`}
														{...cell.getCellProps()}
													>
														<div
															className="wml-overflow-hidden "
															style={{
																maxWidth: '15rem',
																textOverflow: 'ellipsis',
																whiteSpace: 'nowrap',
																display: 'inherit',
															}}
														>
															{cell.render('Cell')}
														</div>
													</td>
												))}
											</tr>

											{/* {row.isExpanded && (
												<tr className="wml-bg-gray-100">
													<td
														colSpan={visibleColumns.length}
														className="wml-rt-sc-wrapper"
													>
														{renderRowSubComponent({
															row,
														})}
													</td>
												</tr>
											)} */}
											{row.isExpanded &&
												renderRowSubComponent({
													row,
													columns
												})
												// <div>row expanded</div>
											}
										</>
									);
								})}
							</tbody>
						</table>
					</div>

					<ReactTablePagination
						gotoPage={gotoPage}
						canPreviousPage={canPreviousPage}
						previousPage={previousPage}
						nextPage={nextPage}
						canNextPage={canNextPage}
						pageCount={pageCount}
						pageIndex={pageIndex}
						pageOptions={pageOptions}
						pageSize={pageSize}
						setPageSize={setPageSize}
					/>
				</>
			)}
		</>
	);
}

export default ReactTable;
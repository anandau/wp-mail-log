/* eslint-disable jsx-a11y/no-static-element-interactions */
/* eslint-disable jsx-a11y/click-events-have-key-events */
/* eslint-disable react/prop-types */
import React from 'react';
import { AiOutlineLeft } from '@react-icons/all-files/ai/AiOutlineLeft';
import { AiOutlineRight } from '@react-icons/all-files/ai/AiOutlineRight';
import { AiOutlineDoubleLeft } from '@react-icons/all-files/ai/AiOutlineDoubleLeft';
import { AiOutlineDoubleRight } from '@react-icons/all-files/ai/AiOutlineDoubleRight';

import DropDown from '../DropDown';
import { getPageSizes } from './utils';

function ReactTablePagination({
	gotoPage,
	canPreviousPage,
	previousPage,
	nextPage,
	canNextPage,
	pageCount,
	pageIndex,
	pageOptions,
	pageSize,
	setPageSize,
}) {
	return (
		<div className="wml-react-table-pagination wml-py-3 wml-flex wml-justify-between wml-border-0 wml-border-t wml-border-gray-500">
			<div className="wml-flex wml-gap-2 wml-align-middle">
				<DropDown
					title={`Show ${pageSize}`}
					// popupClassName="wml-w-24"
					options={getPageSizes()}
					onChange={(_, value) => setPageSize(Number(value))}
				/>
			</div>
			<div className="wml-flex wml-gap-2 wml-align-middle wml-items-center wml-bg-gray-200 wml-px-3 wml-py-2 wml-rounded-md">
				<a
					className={`wml-pager ${canPreviousPage ? 'wml-pager-active' : ''}`}
					onClick={() => gotoPage(0)}
					disabled={!canPreviousPage}
				>
					<AiOutlineDoubleLeft className="wml-h-5 wml-w-5" aria-hidden="true" />
				</a>
				<a
					onClick={() => previousPage()}
					disabled={!canPreviousPage}
					className={`wml-pager ${canPreviousPage ? 'wml-pager-active' : ''}`}
				>
					<AiOutlineLeft className="wml-h-5 wml-w-5" aria-hidden="true" />
				</a>

				<input
					type="number"
					value={pageIndex + 1}
					onChange={(e) => {
						// eslint-disable-next-line no-shadow
						const page = e.target.value ? Number(e.target.value) - 1 : 0;
						gotoPage(page);
					}}
					className="wml-rt-page wml-block wml-w-14 wml-border wml-border-gray-300 wml-rounded-md wml-shadow-md wml-py-2 wml-px-3 focus:wml-outline-none focus:wml-ring-indigo-500 focus:wml-border-indigo-500 wml-text-sm"
				/>

				<span>
					<strong>of {pageOptions.length}</strong>{' '}
				</span>

				<a
					onClick={() => nextPage()}
					disabled={!canNextPage}
					className={`wml-pager ${canNextPage ? 'wml-pager-active' : ''}`}
				>
					<AiOutlineRight className="wml-h-5 wml-w-5" aria-hidden="true" />
				</a>

				<a
					onClick={() => gotoPage(pageCount - 1)}
					disabled={!canNextPage}
					className={`wml-pager ${canNextPage ? 'wml-pager-active' : ''}`}
				>
					<AiOutlineDoubleRight className="wml-h-5 wml-w-5" aria-hidden="true" />
				</a>
			</div>
		</div>
	);
}

export default ReactTablePagination;

/* eslint-disable react/prop-types */
import React from 'react';
import Skeleton from 'react-loading-skeleton';

function LoadingTable({ columns = 6, rows = 10 }) {
	return (
		<div className="wml-rt-wrapper wml-rounded-lg wml-overflow-x-scroll">
			<table className="wml-min-w-full wml-divide-y wml-divide-gray-200 wml-border-collapse">
				<thead className="wml-bg-gray-200">
					<tr>
						{Array(columns)
							.fill()
							.map(() => (
								<th className="wml-px-6 wml-py-3 wml-text-left wml-text-xs wml-font-medium wml-text-gray-600 wml-tracking-wider">
									<Skeleton />
								</th>
							))}
					</tr>
				</thead>
				<tbody className="wml-bg-white wml-divide-y wml-divide-gray-200">
					{Array(rows)
						.fill()
						.map(() => (
							<tr className="wml-border-solid wml-border-0">
								{Array(columns)
									.fill()
									.map(() => (
										<td className="wml-px-6 wml-py-4 wml-whitespace-nowrap wml-text-sm wml-font-medium wml-text-gray-500">
											<Skeleton />
										</td>
									))}
							</tr>
						))}
				</tbody>
			</table>
		</div>
	);
}

export default LoadingTable;

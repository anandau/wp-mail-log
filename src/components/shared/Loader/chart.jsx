/* eslint-disable react/prop-types */
import React from 'react';
import Skeleton from 'react-loading-skeleton';
import { generateRandomNumber } from '../utils';

function ChartLoader({ limit = 21 }) {
	return (
		<div className="wml-skeleton-wrapper wml-flex wml-items-end">
			{Array(limit)
				.fill()
				.map(() => (
					<div className="wml-mx-2">
						<Skeleton
							height={`${generateRandomNumber(2, 35)}rem`}
							width="2.5rem"
						/>
					</div>
				))}
		</div>
	);
}

export default ChartLoader;

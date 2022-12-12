import React, { useEffect, useState } from 'react';

function ExpandedData({ row, cols, showRawHtml }) {
	const [values, setValues] = useState([]);
	const { columns, setColumns } = useState(cols);

	useEffect(() => {
		const keyAlias = {};
		cols.forEach((c) => {
			keyAlias[c.accessor] = c.Header;
		});

		const data = cols?.map((col) => {
			const key = col.accessor;
			const alias = col.Header;
			const { original } = row;
			return {
				key,
				value: original[key],
				label: alias,
			};
		});
		
		Object.entries(row.original)
			?.filter(
				([key, value]) =>
					key && value && key !== 'expander' && key !== 'dataFile'
			)
			?.forEach(([key, value]) => {
				if (!data.map((a) => a.key).includes(key)) {
					data.push({
						key,
						label: key,
						value,
					});
				}
			});
		
		setValues(data);
	}, [row, columns]);
	
	return (
		<div className="wml-h-full wml-bg-gray-100 wml-p-5 ">
			<div
				className={`
					wml-mt-8 wml-bg-white wml-shadow-sm wml-border-t wml-border-gray-200 wml-overflow-scroll wml-rounded`}
				style={{ maxHeight: '85%' }}
			>
				<dl className="wml-divide-y wml-divide-gray-200 ">
					{values?.map(({ key, value, label }) => (
						<div
							key={key}
							className="wml-border-solid wml-border-0 wml-py-4 wml-px-3 wml-grid wml-grid-cols-4 wml-gap-4"
						>
							<dt className="wml-text-sm wml-flex wml-font-medium wml-text-gray-500 wml-items-baseline">
								{label}
							</dt>
							<dd className="wml-flex wml-text-sm wml-text-gray-900 wml-m-0 wml-col-span-3">
								{
									!showRawHtml && (
										<span className="wml-flex-grow" dangerouslySetInnerHTML={{ __html: value }}></span>
									)
								}
								{
									showRawHtml && (
										<span className="wml-flex-grow raw-html">
											<pre className="wml-m-0">{value}</pre>
										</span>
									)
								}
							</dd>
						</div>
					))}
				</dl>
			</div>
		</div>
	);
}

export default ExpandedData;

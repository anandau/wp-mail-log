/* eslint-disable react/prop-types */
import React, { useEffect } from 'react';
import { HiXCircle } from '@react-icons/all-files/hi/HiXCircle';
import { HiX } from '@react-icons/all-files/hi/HiX';

function Error({ message = 'error', onClose }) {
	useEffect(() => {
		const timeoutID = window.setTimeout(() => {
			onClose();
		}, 15000);

		return () => window.clearTimeout(timeoutID);
	}, []);

	return (
		<div className="wml-px-4 wml-m-4 wml-rounded-md wml-bg-red-50">
			<div className="wml-flex wml-items-center">
				<div className="wml-flex wml-items-center">
					<HiXCircle
						className="wml-w-5 wml-h-5 wml-text-red-400"
						aria-hidden="true"
					/>
				</div>
				<div className="wml-ml-3">
					<p className="wml-text-sm wml-font-medium wml-text-red-800">{message}</p>
				</div>
				<div className="wml-pl-3 wml-ml-auto">
					<div className="wml--mx-1.5 wml--my-1.5">
						<button
							type="button"
							onClick={onClose}
							className="wml-cursor-pointer wml-border-0 wml-inline-flex wml-bg-red-50 wml-rounded-md wml-p-1.5 wml-text-red-500 hover:wml-bg-red-100 focus:wml-outline-none focus:wml-ring-2 focus:wml-ring-offset-2 focus:wml-ring-offset-red-50 focus:wml-ring-red-600"
						>
							<span className="wml-sr-only">Dismiss</span>
							<HiX className="w-5 h-5" aria-hidden="true" />
						</button>
					</div>
				</div>
			</div>
		</div>
	);
}

export default Error;

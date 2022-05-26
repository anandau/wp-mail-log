/* eslint-disable react/prop-types */
import React, { useEffect } from 'react';
import { HiOutlineExclamationCircle } from '@react-icons/all-files/hi/HiOutlineExclamationCircle';
import './index.scss';

function NoDataFound({
	learnMoreLink = '',
	title = 'No Data Found!',
	className = 'wml-py-48',
}) {
	return (
		<div
			className={`wml-w-full wml-h-full wml-bg-white wml-flex wml-items-center wml-justify-items-center wml-flex-col ${className}`}
		>
			<HiOutlineExclamationCircle className="wml-w-24 wml-h-24 wml-text-yellow-400" />
			<span className="wml-text-lg wml-font-normal">
				{title}
			</span>
			{
				learnMoreLink && (
				<a
					href={learnMoreLink}
					target="_blank"
					className="wml-text-indigo-500 wml-text-base wml-font-medium wml-italic wml-animation-scale wml-inline-block"
					rel="noreferrer"
				>
					Learn More
				</a>
				)
			}
			
		</div>
	);
}

export default NoDataFound;

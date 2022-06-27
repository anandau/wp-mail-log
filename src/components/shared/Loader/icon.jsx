/* eslint-disable react/prop-types */
import React from 'react';
import { AiOutlineLoading3Quarters } from '@react-icons/all-files/ai/AiOutlineLoading3Quarters';

const LoaderIcon = ({ className }) => (
	<AiOutlineLoading3Quarters
		className={`wml-animate-spin wml-h-5 wml-w-5 ${className}`}
	/>
);

export default LoaderIcon;

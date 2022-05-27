/* eslint-disable react/button-has-type */
/* eslint-disable react/jsx-props-no-spreading */
/* eslint-disable react/prop-types */
import React from 'react';
import { AiOutlineLoading3Quarters } from '@react-icons/all-files/ai/AiOutlineLoading3Quarters';
import "./style.scss";

function IconButton({
	onClick,
	className = '',
	iconClassName = '',
	loading,
	type = 'button',
	icon: Icon,
	...rest
}) {
	if (Icon) {
		return (
			<button
				className={`wml-bg-transparent wml-border-0 wml-bg-white wml-cursor-pointer ${className}`}
				onClick={onClick}
				type={type}
				{...rest}
			>
				{loading ? (
					<Loader iconClassName={iconClassName} />
				) : (
					<Icon className={`wml-h-5 wml-w-5 ${iconClassName}`} />
				)}
			</button>
		);
	}

	return <Loader iconClassName={iconClassName} />;
}

const Loader = ({ iconClassName }) => (
	<AiOutlineLoading3Quarters
		className={`wml-animate-spin wml-h-5 wml-w-5 ${iconClassName}`}
	/>
);

export default IconButton;

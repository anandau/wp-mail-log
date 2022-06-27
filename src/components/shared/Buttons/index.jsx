/* eslint-disable react/prop-types */
/* eslint-disable react/jsx-props-no-spreading */
import React, { useEffect, useState } from 'react';
import LoaderIcon from '../Loader/icon';
import "./style.scss";

function Button({
	children,
	loading = false,
	onClick,
	variant = 'primary',
	icon: Icon,
	className: cn = '',
	iconClassName = 'wml-w-6 wml-h-6 wml-mr-1',
	disabled = false,
	title = "",
	...rest
}) {
	const [className, setClassName] = useState('');

	useEffect(() => {
		if (variant === 'danger') {
			setClassName('wml-btn-danger');
		} else if (variant === 'primary') {
			setClassName('wml-btn-primary wml-bg-indigo-600 ');
		} else if (variant === 'secondary') {
			setClassName(
				'wml-cursor-pointer wml-inline-flex wml-justify-center wml-w-full wml-px-4 wml-py-2 wml-mt-3 wml-text-base wml-font-medium wml-text-gray-700 wml-bg-white wml-border wml-border-gray-300 wml-rounded-md wml-shadow-sm hover:wml-text-gray-500 focus:wml-outline-none focus:wml-ring-2 focus:wml-ring-offset-2 focus:wml-ring-indigo-500 sm:wml-mt-0 sm:wml-w-auto sm:wml-text-sm'
			);
		}
	}, [variant]);

	return (
		<button
			type="button"
			title={title}
			className={`${cn} ${className}`}
			onClick={onClick}
			disabled={disabled || loading}
			{...rest}
		>
			{loading ? (
				<LoaderIcon className="wml-mr-2" />
			) : (
				Icon && <Icon className={iconClassName} />
			)}
			{children}
		</button>
	);
}

export default Button;

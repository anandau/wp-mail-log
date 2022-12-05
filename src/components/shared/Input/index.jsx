/* eslint-disable react/prop-types */
/* eslint-disable react/jsx-props-no-spreading */
import React from 'react';
// import './index.scss';

function Input({
	type = 'text',
	placeholder = 'Type a value...',
	className= '',
	value='',
	...rest
}) {
	return (
		<input
			type={type}
			className={`wml-input ${className}`}
			placeholder={placeholder}
			value={value}
			{...rest}
		/>
	);
}

export default Input;

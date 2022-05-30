/* eslint-disable no-unused-expressions */
/* eslint-disable react/prop-types */
import React, { useState } from 'react';
import { Switch as Switcher } from '@headlessui/react';

function classNames(...classes) {
	return classes.filter(Boolean).join(' ');
}

export default function Toggle({
	setting,
	onChange: onToggleChange,
	defaultEnabled = false,
	disabled = false,
}) {
	const [enabled, setEnabled] = useState(defaultEnabled);

	const onChange = (isEnabled) => {
		setEnabled(isEnabled);
		onToggleChange &&
			onToggleChange({
				setting,
				value: isEnabled,
			});
	};

	return (
		<Switcher.Group as="div" className="wml-flex wml-items-center">
			<Switcher
				disabled={disabled}
				checked={enabled}
				onChange={onChange}
				className={`wml-p-0 wml-m-0 ${classNames(
					enabled ? 'wml-bg-indigo-600' : 'wml-bg-gray-200',
					'wml-relative wml-inline-flex fwml-lex-shrink-0 wml-h-6 wml-w-11 wml-border-2 wml-border-transparent wml-rounded-full wml-cursor-pointer wml-transition-colors wml-ease-in-out wml-duration-200 focus:wml-outline-none focus:wml-ring-2 focus:wml-ring-offset-2 focus:wml-ring-indigo-500'
				)}`}
			>
				<span className="wml-sr-only">Use setting</span>
				<span
					aria-hidden="true"
					className={classNames(
						enabled ? 'wml-translate-x-5' : 'wml-translate-x-0',
						'wml-pointer-events-none wml-inline-block wml-h-5 wml-w-5 wml-rounded-full wml-bg-white wml-shadow wml-transform wml-ring-0 wml-transition wml-ease-in-out wml-duration-200'
					)}
				>
					<span
						className={classNames(
							enabled
								? 'wml-opacity-0 wml-ease-out wml-duration-100'
								: 'wml-opacity-100 wml-ease-in duration-200',
							'wml-absolute wml-inset-0 wml-h-full wml-w-full wml-flex wml-items-center wml-justify-center wml-transition-opacity'
						)}
						aria-hidden="true"
					>
						<svg
							className="wml-w-3 wml-h-3 wml-text-gray-400"
							fill="none"
							viewBox="0 0 12 12"
						>
							<path
								d="M4 8l2-2m0 0l2-2M6 6L4 4m2 2l2 2"
								stroke="currentColor"
								strokeWidth={2}
								strokeLinecap="round"
								strokeLinejoin="round"
							/>
						</svg>
					</span>
					<span
						className={classNames(
							enabled
								? 'wml-opacity-100 wml-ease-in wml-duration-200'
								: 'wml-opacity-0 wml-ease-out wml-duration-100',
							'wml-absolute wml-inset-0 wml-h-full wml-w-full wml-flex wml-items-center wml-justify-center wml-transition-opacity'
						)}
						aria-hidden="true"
					>
						<svg
							className="wml-w-3 wml-h-3 wml-text-indigo-600"
							fill="currentColor"
							viewBox="0 0 12 12"
						>
							<path d="M3.707 5.293a1 1 0 00-1.414 1.414l1.414-1.414zM5 8l-.707.707a1 1 0 001.414 0L5 8zm4.707-3.293a1 1 0 00-1.414-1.414l1.414 1.414zm-7.414 2l2 2 1.414-1.414-2-2-1.414 1.414zm3.414 2l4-4-1.414-1.414-4 4 1.414 1.414z" />
						</svg>
					</span>
				</span>
			</Switcher>
		</Switcher.Group>
	);
}

/* eslint-disable jsx-a11y/no-static-element-interactions */
/* eslint-disable jsx-a11y/click-events-have-key-events */
/* eslint-disable react/prop-types */
/* eslint-disable jsx-a11y/anchor-is-valid */
import React, { Fragment } from 'react';
import { Menu, Transition } from '@headlessui/react';
import { HiChevronDown } from '@react-icons/all-files/hi/HiChevronDown';

function classNames(...classes) {
	return classes.filter(Boolean).join(' ');
}

export default function DropDown({
	options,
	onChange,
	title = 'Select Action',
	popupClassName = '',
	listClassName = '',
	disabled,
}) {
	return (
		<Menu as="div" className="wml-relative wml-inline-block wml-text-left">
			{({ open }) => (
				<>
					<div
						style={{
							minWidth: '7rem',
						}}
					>
						<Menu.Button
							disabled={false}
							className="wml-inline-flex wml-justify-between wml-w-full wml-rounded-md wml-border wml-border-solid wml-border-gray-300 wml-shadow-sm wml-px-2 wml-py-2 wml-bg-white wml-text-sm wml-font-medium wml-text-gray-700 hover:wml-bg-gray-50 focus:wml-outline-none focus:wml-ring-2 focus:wml-ring-offset-2 focus:wml-ring-offset-gray-100 focus:wml-ring-indigo-500"
						>
							{title}
							<HiChevronDown
								className="wml-w-5 wml-h-5 wml-ml-2"
								aria-hidden="true"
							/>
						</Menu.Button>
					</div>

					<Transition
						show={open}
						as={Fragment}
						enter="wml-transition wml-ease-out wml-duration-100"
						enterFrom="wml-transform wml-opacity-0 wml-scale-95"
						enterTo="wml-transform wml-opacity-100 wml-scale-100"
						leave="wml-transition wml-ease-in wml-duration-75"
						leaveFrom="wml-transform wml-opacity-100 wml-scale-100"
						leaveTo="wml-transform wml-opacity-0 wml-scale-95"
					>
						<Menu.Items
							static
							className={`${popupClassName} wml-w-full  wml-absolute  wml-right-0 wml-mt-2 wml-origin-top-right wml-bg-white wml-divide-y wml-divide-gray-100 wml-rounded-md wml-shadow-lg wml-ring-1 wml-ring-black wml-ring-opacity-5 focus:wml-outline-none wml-z-10 wml-max-h-56 wml-overflow-y-scroll`}
						>
							{options?.map(({ value, icon, key, ...rest }) => (
								<div className="wml-py-1" key={key}>
									<Menu.Item>
										{({ active }) => (
											<a
												onClick={() => onChange(key, value, rest)}
												className={`wml-no-underline wml-cursor-pointer ${listClassName} ${classNames(
													active
														? 'wml-bg-gray-100 wml-text-gray-900'
														: 'wml-text-gray-700',
													'wml-group wml-flex wml-items-center wml-px-2 wml-py-2 wml-text-sm'
												)}`}
											>
												{icon || ''}
												{value}
											</a>
										)}
									</Menu.Item>
								</div>
							))}
						</Menu.Items>
					</Transition>
				</>
			)}
		</Menu>
	);
}

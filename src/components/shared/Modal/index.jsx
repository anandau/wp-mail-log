/* eslint-disable no-unused-expressions */
/* eslint-disable jsx-a11y/control-has-associated-label */
/* eslint-disable react/prop-types */
import React, { Fragment, useEffect, useState } from 'react';
import { Dialog, Transition } from '@headlessui/react';
import { HiExclamation } from '@react-icons/all-files/hi/HiExclamation';
import { HiX } from '@react-icons/all-files/hi/HiX';
import Button from '../Buttons';
import IconButton from '../Buttons/icon-button';

export default function Modal({
	className = 'sm:wml-w-full',
	children,
	title,
	description,
	onOkClick,
	modalType,
	okBtnText = 'OK',
	cancelBtnText = 'Cancel',
	disabledOkButton = false,
	isFooter = true,
	isLoading = false,
	loadingDescription = 'please wait...',
	open,
	setOpen,
	footerClassName,
	onCancel,
	error,
	isButtonLoading = false,
}) {
	const [btnVariant, setBtnVariant] = useState('primary');
	
	useEffect(() => {
		if (modalType === 'danger') {
			setBtnVariant('danger');
		}
	}, [modalType]);

	return (
		<Transition.Root show={open} as={Fragment}>
			<Dialog
				as="div"
				static
				className="wml-fixed wml-inset-0 wml-z-10 wml-overflow-y-auto"
				open={open}
				onClose={(isOpen) => {
					if (!isLoading) {
						setOpen(isOpen);
					}
				}}
				style={{ zIndex: '99999' }}
			>
				<div className="wml-flex wml-items-end wml-justify-center wml-min-h-screen wml-px-4 wml-pt-4 wml-pb-20 wml-text-center sm:wml-block sm:wml-p-0">
					<Transition.Child
						as={Fragment}
						enter="wml-ease-out wml-duration-300"
						enterFrom="wml-opacity-0"
						enterTo="wml-opacity-100"
						leave="wml-ease-in wml-duration-200"
						leaveFrom="wml-opacity-100"
						leaveTo="wml-opacity-0"
					>
						<Dialog.Overlay className="wml-fixed wml-inset-0 wml-transition-opacity wml-bg-gray-500 wml-bg-opacity-75" />
					</Transition.Child>

					{/* This element is to trick the browser into centering the modal contents. */}
					<span
						className="wml-hidden sm:wml-inline-block sm:wml-align-middle sm:wml-h-screen"
						aria-hidden="true"
					>
						&#8203;
					</span>
					<Transition.Child
						as={Fragment}
						enter="wml-ease-out wml-duration-300"
						enterFrom="wml-opacity-0 wml-translate-y-4 sm:wml-translate-y-0 sm:wml-scale-95"
						enterTo="wml-opacity-100 wml-translate-y-0 sm:wml-scale-100"
						leave="wml-ease-in wml-duration-200"
						leaveFrom="wml-opacity-100 wml-translate-y-0 sm:wml-scale-100"
						leaveTo="wml-opacity-0 wml-translate-y-4 sm:wml-translate-y-0 sm:wml-scale-95"
					>
						<div
							className={`wml-inline-block wml-px-4 wml-pt-5 wml-pb-4  wml-text-left wml-align-bottom wml-transition-all wml-transform wml-bg-white wml-rounded-sm wml-shadow-xl sm:wml-my-8 sm:wml-align-middle sm:wml-max-w-lg sm:wml-p-6 ${className}`}
						>
							{!isLoading && (
								<div className="wml-flex wml-font-bold wml-justify-between wml-text-lg wml-font-bold wml-mb-4 wml-border-b-2">
									<div className=''>
										<h3 className='wml-m-0'>{title} </h3>
									</div>
									<div className="">
										<button
											type="button"
											className="wml-cursor-pointer wml-border-none wml-text-gray-400 wml-bg-white wml-rounded-md hover:wml-text-gray-500"
											onClick={() => {
												setOpen(false);
												onCancel && onCancel();
											}}
										>
											<span className="wml-sr-only">Close</span>
											<HiX className="wml-w-6 wml-h-6" aria-hidden="true" />
										</button>
									</div>
								</div>
							)}

							{isLoading ? (
								<div className="wml-text-center">
									<IconButton
										iconClassName="wml-h-16 wml-w-16"
										loading
										disabled
									/>
									<p className="wml-m-0 wml-p-0">{loadingDescription}</p>
									<button
										className="wml-block wml-border-0 wml-h-0 wml-w-0"
										type="button"
									/>
								</div>
							) : children
							}
							{isFooter && !isLoading && (
								<div
									className={`wml-mt-5 sm:wml-mt-4 sm:wml-flex sm:wml-flex-row-reverse wml-gap-2 ${footerClassName}`}
								>
									<Button
										disabled={disabledOkButton}
										variant={btnVariant}
										onClick={onOkClick}
										loading={isButtonLoading}
									>
										{okBtnText}
									</Button>
									<Button
										variant="secondary"
										onClick={() => {
											setOpen(false);
											onCancel && onCancel();
										}}
									>
										{cancelBtnText}
									</Button>
								</div>
							)}
						</div>
					</Transition.Child>
				</div>
			</Dialog>
		</Transition.Root>
	);
}

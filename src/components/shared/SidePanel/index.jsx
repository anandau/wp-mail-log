/* eslint-disable react/prop-types */
import React, { useEffect, useState } from 'react';
import { HiX } from '@react-icons/all-files/hi/HiX';
import { HiOutlineMenuAlt4 } from '@react-icons/all-files/hi/HiOutlineMenuAlt4';
import { Rnd } from 'react-rnd';
import OutsideAlerter from '../OutsideAlerter';

function SidePanel({ children, isOpen = true, onClose, t = true }) {
	const [open, setOpen] = useState(isOpen);
	const [size, setSize] = useState({
		width: JSON.parse(localStorage.getItem('wml-sidebar'))?.width || '50%',
		height: JSON.parse(localStorage.getItem('wml-sidebar'))?.height || '50%',
	});
	console.log('size ', size, localStorage.getItem('wml-sidebar'));
	useEffect(() => {
		setOpen(isOpen);
	}, [isOpen]);

	useEffect(() => {
		document.addEventListener('keydown', onEscape, false);
		return () => {
			document.removeEventListener('keydown', onEscape, false);
		};
	}, []);

	const onEscape = (e) => {
		if (e.keyCode === 27) {
			onClose();
		}
	};

	if (t) {
		return (
			<OutsideAlerter
				// onOutsideClick={onClose}
				onOutsideClick={() => {}}
			>
				<div className="wml-transition-all wml-duration-500 wml-ease-linear">
					<Rnd
						default={{
							// x: 150,
							// y: 205,
							width: '50%',
							height: '100%',
						}}
						// minWidth={500}
						minHeight="100%"
						bounds="body"
						style={{
							position: 'fixed',
							left: 'unset',
							right: '0',
							zIndex: '99999',
							cursor: 'unset',
						}}
						disableDragging
						allowAnyClick={false}
						size={size}
						onResize={(e, direction, ref, delta, position) => {
							if (Number(ref.offsetWidth) <= 400) {
								setSize({
									width: 400,
									height: ref.offsetHeight,
									...position,
								});
								return;
							}
							setSize({
								width: ref.offsetWidth,
								height: ref.offsetHeight,
								...position,
							});
						}}
						onResizeStop={(e, direction, ref) => {
							if (Number(ref.offsetWidth) <= 400) {
								window.localStorage.setItem('wml-sidebar', JSON.stringify({
									width: ref.offsetWidth,
									height: ref.offsetHeight,
								}));
								return;
							}
							window.localStorage.setItem('wml-sidebar', JSON.stringify({
								width: ref.offsetWidth,
								height: ref.offsetHeight,
							}));
						}}
						enableResizing={{
							top: false,
							bottom: false,
							left: true,
							topRight: false,
							bottomRight: false,
							bottomLeft: false,
							topLeft: false,
							right: false,
						}}
					>
						<HiX
							onClick={onClose}
							className="wml-text-gray-400 wml-cursor-pointer wml-mt-4 wml-ml-4 wml-fixed hover:wml-text-gray-500 wml-text-2xl"
						/>
						<div className="wml-h-full wml-absolute wml-bg-gray-50 wml--left-4 wml-flex wml-items-center">
							<HiOutlineMenuAlt4 className=" wml-transform-gpu wml-rotate-90 wml-text-gray-500 wml-top-2/4 wml-text-xl" />
						</div>
						{children}
					</Rnd>
				</div>
			</OutsideAlerter>
		);
	}

	return (
		<div
			style={{ zIndex: '99999' }}
			className={`wml-fixed wml-top-0 wml-right-0 wml-h-full  wml-transition-all wml-bg-white ${
				open ? 'wml-visible wml-w-2/4 ' : 'wml-invisible wml-w-0'
			}`}
		>
			<HiX
				onClick={onClose}
				className="wml-text-gray-400 wml-cursor-pointer wml-mt-4 wml-ml-4 wml-fixed hover:wml-text-gray-500 wml-text-2xl"
			/>
			{children}
		</div>
	);
}

export default SidePanel;

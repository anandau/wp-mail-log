/* eslint-disable no-unused-expressions */
/* eslint-disable react/prop-types */
import React, { useRef, useEffect } from 'react';

/**
 * Hook that alerts clicks outside of the passed ref
 */
function useOutsideAlerter(ref, onOutsideClick) {
	useEffect(() => {
		/**
		 * Alert if clicked on outside of element
		 */
		function handleClickOutside(event) {
			if (ref.current && !ref.current.contains(event.target)) {
				onOutsideClick && onOutsideClick();
			}
		}
		// Bind the event listener
		document.addEventListener('mousedown', handleClickOutside);
		return () => {
			// Unbind the event listener on clean up
			document.removeEventListener('mousedown', handleClickOutside);
		};
	}, [ref]);
}

/**
 * Component that alerts if you click outside of it
 */
function OutsideAlerter({ children, onOutsideClick }) {
	const wrapperRef = useRef(null);
	useOutsideAlerter(wrapperRef, onOutsideClick);

	return <div ref={wrapperRef}>{children}</div>;
}

export default OutsideAlerter;

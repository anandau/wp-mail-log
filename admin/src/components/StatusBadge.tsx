import type { StatusText } from '../status';

/*
 * A status label with its explanation available to every user: visible on
 * hover and read by screen readers.
 */
export function StatusBadge( { status }: { status: StatusText } ) {
	return (
		<span
			className={ `wml-status wml-status--${ status.tone }` }
			title={ status.detail }
		>
			{ status.label }
			<span className="screen-reader-text">{ `: ${ status.detail }` }</span>
		</span>
	);
}

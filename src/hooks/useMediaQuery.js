/**
 * useMediaQuery — whether a CSS media query matches, kept up to date.
 *
 * Most of the hub's phone layout is CSS alone. This is for the few places
 * where the markup itself has to differ, so that what a screen reader is told
 * matches what is on screen: the Enquiries page's "Search and filter" panel is
 * a collapsible drop-down on a phone (a button with `aria-expanded`) and a
 * plain, always-open heading on a wider screen.
 *
 * Without `window.matchMedia` (an old browser, the test DOM) it reports
 * `false`, the wide layout, which shows everything.
 *
 * @param {string} query A media query, e.g. `(max-width: 782px)`.
 * @return {boolean} Whether it matches now.
 */
import { useState, useEffect } from '@wordpress/element';

/**
 * The phone breakpoint, the same as the stylesheet's.
 */
export const NARROW = '(max-width: 782px)';

function matches( query ) {
	return (
		typeof window !== 'undefined' &&
		typeof window.matchMedia === 'function' &&
		window.matchMedia( query ).matches
	);
}

export default function useMediaQuery( query ) {
	const [ match, setMatch ] = useState( () => matches( query ) );

	useEffect( () => {
		if (
			typeof window === 'undefined' ||
			typeof window.matchMedia !== 'function'
		) {
			return undefined;
		}

		const list = window.matchMedia( query );
		const onChange = () => setMatch( list.matches );

		onChange();

		if ( list.addEventListener ) {
			list.addEventListener( 'change', onChange );
			return () => list.removeEventListener( 'change', onChange );
		}

		// Safari before 14.
		list.addListener( onChange );
		return () => list.removeListener( onChange );
	}, [ query ] );

	return match;
}

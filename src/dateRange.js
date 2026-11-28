/**
 * Rules for a start and an end date entered as a pair (Requirement 3.20).
 *
 * Every form in the hub that takes a start and an end date uses these, so the
 * enquiry form, the convert panel and the list filters all agree: an end date
 * can be the same day as the start or later, an empty end date is allowed (it
 * means one day, or no upper bound in a filter), and an end date before the
 * start is never kept.
 *
 * Dates are `YYYY-MM-DD` strings, the value a date input holds, so comparing
 * them as text is comparing them as dates.
 */
import { __ } from '@wordpress/i18n';

const ISO = /^\d{4}-\d{2}-\d{2}$/;

/**
 * Whether a value is a whole `YYYY-MM-DD` date.
 *
 * @param {string} value Date input value.
 * @return {boolean} True for a complete date.
 */
export function isIsoDate( value ) {
	return 'string' === typeof value && ISO.test( value );
}

/**
 * Whether the end date is before the start date.
 *
 * False when either is empty or incomplete: an empty end date is allowed, and
 * a half-typed one is not yet a date to compare.
 *
 * @param {string} start Start date.
 * @param {string} end   End date.
 * @return {boolean} True when the pair is the wrong way round.
 */
export function isReversed( start, end ) {
	return isIsoDate( start ) && isIsoDate( end ) && end < start;
}

/**
 * A new start date for a pair, moving the end date up to it when the new start
 * has passed it, so the pair is never left the wrong way round.
 *
 * @param {Object} range `{ start, end }`.
 * @param {string} start The new start date.
 * @return {{range: Object, moved: boolean}} The pair, and whether the end moved.
 */
export function withStart( range, start ) {
	const end = range && range.end ? range.end : '';

	if ( isReversed( start, end ) ) {
		return { range: { start, end: start }, moved: true };
	}

	return { range: { start, end }, moved: false };
}

/**
 * Whether any pair in a list is the wrong way round.
 *
 * @param {Array} ranges `{ start, end }[]`.
 * @return {boolean} True when one or more is reversed.
 */
export function anyReversed( ranges ) {
	return ( Array.isArray( ranges ) ? ranges : [] ).some( ( range ) =>
		isReversed( range && range.start, range && range.end )
	);
}

/**
 * What the user is told when the end date followed the start date.
 */
export const END_MOVED = __(
	'End date moved to match your new start date.',
	'marthrown-enquiry-hub'
);

/**
 * What the user is told when the end date is before the start date.
 */
export const END_BEFORE_START = __(
	'The end date is before the start date. Choose the same day or a later one.',
	'marthrown-enquiry-hub'
);

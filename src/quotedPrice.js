/**
 * The quoted price, as the hub's screens read, check and show it
 * (Requirement 25).
 *
 * Mirrors `QuotedPrice::parse()` and `QuotedPrice::format()` on the server, so
 * the form can say what is wrong before anything is sent. The server checks
 * again and is the authority; these rules only save a round trip.
 *
 * Amounts are whole pence throughout. Nothing here uses floating-point
 * arithmetic on money: the pounds and pence are read as digits.
 */

/** The highest quote accepted, in pence: £999,999.99. */
export const MAX_PENCE = 99999999;

/**
 * Read a typed price.
 *
 * Accepts `1250`, `1250.5`, `1250.50`, `£1,250.00` and spaces. Empty means no
 * quote. Refuses anything else with the same codes the server uses.
 *
 * @param {*} value Typed value.
 * @return {{ok: boolean, pence: (number|null), error: string}} Result.
 */
export function parsePrice( value ) {
	if ( null === value || undefined === value ) {
		return accepted( null );
	}

	if ( 'number' !== typeof value && 'string' !== typeof value ) {
		return refused( 'quoted_price_format' );
	}

	let text = String( value ).replace( /[\s ]/g, '' );

	if ( '' === text ) {
		return accepted( null );
	}

	let negative = false;

	if ( text.startsWith( '-' ) ) {
		negative = true;
		text = text.slice( 1 );
	}

	if ( text.startsWith( '£' ) ) {
		text = text.slice( 1 );
	}

	if ( text.includes( ',' ) ) {
		if ( ! /^\d{1,3}(,\d{3})+(\.\d*)?$/.test( text ) ) {
			return refused( 'quoted_price_format' );
		}

		text = text.replace( /,/g, '' );
	}

	const parts = /^(\d*)(?:\.(\d*))?$/.exec( text );

	if ( ! parts || '' === text.replace( '.', '' ) ) {
		return refused( 'quoted_price_format' );
	}

	if ( negative ) {
		return refused( 'quoted_price_negative' );
	}

	const pounds = parts[ 1 ].replace( /^0+/, '' );
	const fraction = parts[ 2 ] || '';

	if ( fraction.length > 2 ) {
		return refused( 'quoted_price_decimals' );
	}

	if ( pounds.length > 6 ) {
		return refused( 'quoted_price_too_large' );
	}

	const pence =
		Number( pounds || '0' ) * 100 + Number( ( fraction + '00' ).slice( 0, 2 ) );

	if ( pence > MAX_PENCE ) {
		return refused( 'quoted_price_too_large' );
	}

	if ( 0 === pence ) {
		return refused( 'quoted_price_zero' );
	}

	return accepted( pence );
}

/**
 * A price as people read it: `£1,250.00`, or `''` when there is none.
 *
 * Never `£0.00` for a missing quote.
 *
 * @param {*} pence Amount in pence.
 * @return {string} Formatted price.
 */
export function formatPrice( pence ) {
	const amount = Number( pence );

	if ( null === pence || '' === pence || ! Number.isInteger( amount ) || amount <= 0 ) {
		return '';
	}

	const pounds = String( Math.floor( amount / 100 ) ).replace(
		/\B(?=(\d{3})+(?!\d))/g,
		','
	);

	return `£${ pounds }.${ String( amount % 100 ).padStart( 2, '0' ) }`;
}

/**
 * A stored price as the text an input starts with: `1250.00`, or `''`.
 *
 * @param {*} pence Amount in pence.
 * @return {string} Input text.
 */
export function priceInputValue( pence ) {
	const amount = Number( pence );

	if ( null === pence || '' === pence || ! Number.isInteger( amount ) || amount <= 0 ) {
		return '';
	}

	return `${ Math.floor( amount / 100 ) }.${ String( amount % 100 ).padStart( 2, '0' ) }`;
}

function accepted( pence ) {
	return { ok: true, pence, error: '' };
}

function refused( error ) {
	return { ok: false, pence: null, error };
}

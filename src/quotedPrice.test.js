/**
 * The quoted price helpers (Requirement 25.3): the same reading and showing
 * rules as `QuotedPrice` on the server, so the form's own check agrees with
 * the server's.
 *
 * Property-style: a seeded run over amounts from 1p to £999,999.99, each typed
 * the ways staff might type it, plus the refusals.
 */
import { parsePrice, formatPrice, priceInputValue, MAX_PENCE } from './quotedPrice';

/**
 * A small seeded generator, so a failure reproduces.
 *
 * @param {number} seed Seed.
 * @return {Function} Returns an integer in [0, n).
 */
function seeded( seed ) {
	let state = seed;

	return ( n ) => {
		state = ( state * 1103515245 + 12345 ) % 2147483648;
		return state % n;
	};
}

const grouped = ( pounds ) =>
	String( pounds ).replace( /\B(?=(\d{3})+(?!\d))/g, ',' );

describe( 'parsePrice and formatPrice', () => {
	it( 'reads every way of typing an amount as exactly the same pence', () => {
		const rand = seeded( 25 );

		for ( let run = 0; run < 500; run++ ) {
			const pence = 1 + rand( MAX_PENCE );
			const pounds = Math.floor( pence / 100 );
			const fraction = String( pence % 100 ).padStart( 2, '0' );
			const styles = [
				`${ pounds }.${ fraction }`,
				`£${ pounds }.${ fraction }`,
				`${ grouped( pounds ) }.${ fraction }`,
				`£${ grouped( pounds ) }.${ fraction }`,
				` ${ pounds }.${ fraction } `,
				'00' === fraction ? String( pounds ) : `${ pounds }.${ fraction.replace( /0$/, '' ) }`,
			];

			styles.forEach( ( typed ) => {
				expect( parsePrice( typed ) ).toEqual( { ok: true, pence, error: '' } );
			} );

			expect( formatPrice( pence ) ).toBe( `£${ grouped( pounds ) }.${ fraction }` );
			expect( parsePrice( formatPrice( pence ) ).pence ).toBe( pence );
			expect( parsePrice( priceInputValue( pence ) ).pence ).toBe( pence );
		}
	} );

	it( 'refuses negative, too many decimals, huge, zero and non-numbers with their reason', () => {
		expect( parsePrice( '-5' ).error ).toBe( 'quoted_price_negative' );
		expect( parsePrice( '-£1,250.00' ).error ).toBe( 'quoted_price_negative' );
		expect( parsePrice( '12.345' ).error ).toBe( 'quoted_price_decimals' );
		expect( parsePrice( '1000000' ).error ).toBe( 'quoted_price_too_large' );
		expect( parsePrice( '9'.repeat( 40 ) ).error ).toBe( 'quoted_price_too_large' );
		expect( parsePrice( '0' ).error ).toBe( 'quoted_price_zero' );
		expect( parsePrice( '0.00' ).error ).toBe( 'quoted_price_zero' );

		[ 'abc', '12,50', '1e3', '£', '.', '1.2.3', '12p' ].forEach( ( bad ) => {
			expect( parsePrice( bad ).error ).toBe( 'quoted_price_format' );
		} );

		[ '12.345', 'abc', '-5' ].forEach( ( bad ) => {
			expect( parsePrice( bad ).pence ).toBeNull();
		} );
	} );

	it( 'reads empty as no quote, and shows a missing quote as nothing, never £0.00', () => {
		[ null, undefined, '', '   ' ].forEach( ( empty ) => {
			expect( parsePrice( empty ) ).toEqual( { ok: true, pence: null, error: '' } );
		} );

		[ null, undefined, '', 0, -1, 'abc', 1.5 ].forEach( ( none ) => {
			expect( formatPrice( none ) ).toBe( '' );
			expect( priceInputValue( none ) ).toBe( '' );
		} );

		expect( formatPrice( 1 ) ).toBe( '£0.01' );
		expect( formatPrice( 125000 ) ).toBe( '£1,250.00' );
		expect( formatPrice( MAX_PENCE ) ).toBe( '£999,999.99' );
		expect( priceInputValue( 125050 ) ).toBe( '1250.50' );
	} );
} );

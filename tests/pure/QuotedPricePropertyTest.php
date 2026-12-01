<?php
/**
 * Property 54: a quoted price is read exactly, in whole pence, or refused with
 * a reason, and shown as £1,250.00 or not at all.
 *
 * Pure: `QuotedPrice::parse()`, `format()` and `describe()` touch no WordPress
 * function, so every rule is exercised here without a database. The REST
 * routes, the store and the history trail are covered by the wordpress suite.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\QuotedPrice;
use MarthrownEnquiryHub\Tests\Iterations;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__, 2 ) . '/includes/class-quoted-price.php';

class QuotedPricePropertyTest extends TestCase {

	use TestTrait;

	/**
	 * Feature: enquiry-data-layer, Property 54: A quoted price is read exactly.
	 * For any amount from 1p to £999,999.99, written as staff might type it —
	 * with or without a pound sign, thousands commas, spaces, trailing zeros
	 * dropped from the pence, or as a JSON number — `parse()` returns exactly
	 * that many pence with no rounding, and `format()` shows it as `£` then
	 * the pounds grouped in thousands, a point and two pence digits.
	 *
	 * **Validates: Requirements 25.3, 25.4**
	 */
	public function test_every_way_of_typing_a_price_reads_as_the_same_pence() {
		$this->limitTo( Iterations::count( 200 ) )
			->forAll(
				Gen::choose( 1, QuotedPrice::MAX_PENCE ),
				Gen::elements( array( 'plain', 'pound', 'commas', 'pound_commas', 'spaces', 'short_pence', 'int', 'float' ) )
			)
			->then( function ( $pence, $style ) {
				$pounds   = intdiv( $pence, 100 );
				$fraction = sprintf( '%02d', $pence % 100 );

				switch ( $style ) {
					case 'pound':
						$typed = '£' . $pounds . '.' . $fraction;
						break;
					case 'commas':
						$typed = number_format( $pounds ) . '.' . $fraction;
						break;
					case 'pound_commas':
						$typed = '£' . number_format( $pounds ) . '.' . $fraction;
						break;
					case 'spaces':
						$typed = '  ' . $pounds . '.' . $fraction . ' ';
						break;
					case 'short_pence':
						// "1250.5" and "1250" are the same amounts as "1250.50" and
						// "1250.00": trailing zeros dropped.
						$typed = $pounds . ( '00' === $fraction ? '' : '.' . rtrim( $fraction, '0' ) );
						break;
					case 'int':
						$typed = 0 === $pence % 100 ? $pounds : $pounds . '.' . $fraction;
						$typed = 0 === $pence % 100 ? (int) $typed : $typed;
						break;
					case 'float':
						// A JSON number arrives as a float; read by its digits, not
						// by binary arithmetic.
						$typed = (float) ( $pounds . '.' . $fraction );
						break;
					default:
						$typed = $pounds . '.' . $fraction;
				}

				$parsed = QuotedPrice::parse( $typed );

				$this->assertTrue( $parsed['ok'], sprintf( '%s should be accepted.', var_export( $typed, true ) ) );
				$this->assertSame( $pence, $parsed['pence'], sprintf( '%s should read as %d pence.', var_export( $typed, true ), $pence ) );
				$this->assertSame( '£' . number_format( $pounds ) . '.' . $fraction, QuotedPrice::format( $pence ) );

				// Reading the formatted price back gives the same amount.
				$this->assertSame( $pence, QuotedPrice::parse( QuotedPrice::format( $pence ) )['pence'] );
			} );
	}

	/**
	 * Feature: enquiry-data-layer, Property 54 (refusals): A negative amount,
	 * more than two decimal places, an amount above £999,999.99 (however many
	 * digits), zero and anything that is not a number of pounds are each
	 * refused with their own code; and nothing typed is ever rounded into a
	 * price.
	 *
	 * **Validates: Requirement 25.3**
	 */
	public function test_bad_prices_are_refused_with_their_reason() {
		$this->limitTo( Iterations::count( 200 ) )
			->forAll(
				Gen::choose( 1, QuotedPrice::MAX_PENCE ),
				Gen::choose( 1, 9 ),
				Gen::choose( 1, 30 )
			)
			->then( function ( $pence, $digit, $length ) {
				$typed = intdiv( $pence, 100 ) . '.' . sprintf( '%02d', $pence % 100 );

				// Negative.
				$this->assertSame( QuotedPrice::ERROR_NEGATIVE, QuotedPrice::parse( '-' . $typed )['error'] );
				$this->assertSame( QuotedPrice::ERROR_NEGATIVE, QuotedPrice::parse( '-£' . $typed )['error'] );

				// Too many decimals: a third (non-zero) digit is refused, not rounded.
				$three = QuotedPrice::parse( $typed . $digit );
				$this->assertFalse( $three['ok'] );
				$this->assertSame( QuotedPrice::ERROR_DECIMALS, $three['error'] );
				$this->assertNull( $three['pence'] );

				// Huge: above the limit by any amount, and a long run of digits
				// is refused rather than overflowing into a small number.
				$this->assertSame( QuotedPrice::ERROR_TOO_LARGE, QuotedPrice::parse( (string) ( QuotedPrice::MAX_PENCE / 100 + $digit ) )['error'] );
				$this->assertSame( QuotedPrice::ERROR_TOO_LARGE, QuotedPrice::parse( str_repeat( (string) $digit, $length + 6 ) )['error'] );

				// Not a number of pounds.
				foreach ( array( 'abc', $typed . 'p', '1e3', '12,50', '£', '.', '1.2.3', '£-5' ) as $bad ) {
					$this->assertSame( QuotedPrice::ERROR_FORMAT, QuotedPrice::parse( $bad )['error'], $bad );
				}
			} );
	}

	/**
	 * Empty means "no quote": null, the empty string and spaces all read as no
	 * price, which clears a stored one. Zero is not a quote and is refused, so
	 * "no quote" and "£0.00" can never be confused. A missing quote formats as
	 * nothing, never £0.00 (Requirement 25.3).
	 *
	 * @return void
	 */
	public function test_empty_clears_and_zero_is_refused() {
		foreach ( array( null, '', '   ', "\xc2\xa0" ) as $empty ) {
			$parsed = QuotedPrice::parse( $empty );

			$this->assertTrue( $parsed['ok'], var_export( $empty, true ) );
			$this->assertNull( $parsed['pence'] );
		}

		foreach ( array( '0', '0.00', '£0', 0, 0.0, '.00' ) as $zero ) {
			$this->assertSame( QuotedPrice::ERROR_ZERO, QuotedPrice::parse( $zero )['error'], var_export( $zero, true ) );
		}

		foreach ( array( true, false, array( 1250 ), new \stdClass() ) as $wrong ) {
			$this->assertSame( QuotedPrice::ERROR_FORMAT, QuotedPrice::parse( $wrong )['error'] );
		}

		foreach ( array( null, '', 0, -5, 'abc' ) as $none ) {
			$this->assertSame( '', QuotedPrice::format( $none ) );
		}

		$this->assertSame( '£0.01', QuotedPrice::format( 1 ) );
		$this->assertSame( '£1,250.00', QuotedPrice::format( 125000 ) );
		$this->assertSame( '£999,999.99', QuotedPrice::format( QuotedPrice::MAX_PENCE ) );
	}

	/**
	 * Every refusal has a plain-English message, and an unknown code still
	 * says something useful.
	 *
	 * @return void
	 */
	public function test_every_code_has_a_plain_message() {
		foreach ( array( QuotedPrice::ERROR_FORMAT, QuotedPrice::ERROR_NEGATIVE, QuotedPrice::ERROR_DECIMALS, QuotedPrice::ERROR_TOO_LARGE, QuotedPrice::ERROR_ZERO ) as $code ) {
			$this->assertNotSame( '', QuotedPrice::message( $code ) );
			$this->assertStringNotContainsString( '_', QuotedPrice::message( $code ), 'A message is words, not a code.' );
		}

		$this->assertSame( QuotedPrice::message( QuotedPrice::ERROR_FORMAT ), QuotedPrice::message( 'something_else' ) );
	}

	/**
	 * The history line says what happened in words (Requirement 25.5).
	 *
	 * @return void
	 */
	public function test_history_lines_read_in_plain_english() {
		$this->assertSame( 'Quoted price set to £1,250.00.', QuotedPrice::describe( null, 125000 ) );
		$this->assertSame( 'Quoted price changed from £1,250.00 to £1,400.00.', QuotedPrice::describe( 125000, 140000 ) );
		$this->assertSame( 'Quoted price removed (it was £1,250.00).', QuotedPrice::describe( 125000, null ) );
		$this->assertSame(
			'Quoted price changed from £1,250.00 to £1,400.00 after the booking was made.',
			QuotedPrice::describe( 125000, 140000, true )
		);
	}
}

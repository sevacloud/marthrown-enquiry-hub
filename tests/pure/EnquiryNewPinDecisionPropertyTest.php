<?php
/**
 * Property 45: the `new` pin applies exactly in the unsorted "all" view.
 *
 * `EnquiryQuery` touches no `$wpdb`, so which argument sets carry the pin, and
 * what `ORDER BY` they produce, is checked here without a database. The
 * `wordpress` suite's NewEnquiryPinPropertyTest checks Property 44: that the
 * order this produces really puts every `new` row first and pages cleanly.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\EnquiryQuery;
use MarthrownEnquiryHub\Tests\Iterations;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__, 2 ) . '/includes/class-enquiry-query.php';

class EnquiryNewPinDecisionPropertyTest extends TestCase {

	use TestTrait;

	/**
	 * Feature: enquiry-data-layer, Property 45: The new-enquiry pin applies
	 * exactly in the unsorted "all" view. For any argument set, the list order leads with the
	 * `new` pin exactly when the status is `all` and no sort was chosen, and the
	 * decision survives normalising again.
	 *
	 * **Validates: Requirements 12.16, 12.17**
	 */
	public function test_the_pin_applies_exactly_in_the_unsorted_all_view() {
		$this->limitTo( Iterations::count( 200 ) )
			->forAll(
				Gen::elements( array( null, 'all', 'new', 'contacted', 'quoted', 'converted', 'lost', 'closed', 'nonsense' ) ),
				Gen::elements( array( null, '', 'created_at', 'updated_at', 'id', 'status_changed_at', 'bogus' ) ),
				Gen::elements( array( null, '', 'asc', 'desc', 'ASC', 'sideways' ) ),
				Gen::elements( array( null, true, false, '1', '0' ) )
			)
			->then( function ( $status, $orderby, $order, $pin_new ) {
				$args = array();

				foreach ( array( 'status' => $status, 'orderby' => $orderby, 'order' => $order, 'pin_new' => $pin_new ) as $key => $value ) {
					if ( null !== $value ) {
						$args[ $key ] = $value;
					}
				}

				$all    = null === $status || 'all' === $status || 'nonsense' === $status;
				$sorted = ( null !== $orderby && '' !== $orderby ) || ( null !== $order && '' !== $order );

				if ( null === $pin_new ) {
					$expected = $all && ! $sorted;
				} else {
					$expected = $all && in_array( $pin_new, array( true, '1' ), true );
				}

				$context = ' Args: ' . json_encode( $args );

				$this->assertSame( $expected, EnquiryQuery::pins_new( $args ), 'pins_new().' . $context );

				$order_sql = EnquiryQuery::order( $args );
				$pin_sql   = "ORDER BY CASE WHEN e.status = 'new' THEN 0 ELSE 1 END ASC, ";

				$this->assertSame(
					$expected,
					0 === strpos( $order_sql, $pin_sql ),
					'The ORDER BY leads with the pin exactly when it applies: ' . $order_sql . $context
				);

				// The rest of the ordering is the usual one, tie-break included,
				// so the pin only ever adds a leading key.
				$rest = $expected ? 'ORDER BY ' . substr( $order_sql, strlen( $pin_sql ) ) : $order_sql;
				$this->assertSame(
					EnquiryQuery::order( array_merge( $args, array( 'pin_new' => false ) ) ),
					$rest,
					'The pin is one extra leading key and nothing else.' . $context
				);

				$this->assertMatchesRegularExpression( '/\be\.id (ASC|DESC)$/', $order_sql, 'The id tie-break is always last.' . $context );

				// Idempotence: the decision is carried in the normalised set.
				$normalised = EnquiryQuery::normalise( $args );
				$this->assertSame( $normalised, EnquiryQuery::normalise( $normalised ), 'normalise() stays idempotent.' . $context );
				$this->assertSame( $expected, EnquiryQuery::pins_new( $normalised ), 'The decision survives normalising.' . $context );
			} );
	}

	/**
	 * The default argument set — what the hub's list sends — is pinned.
	 */
	public function test_the_default_list_is_pinned() {
		$this->assertTrue( EnquiryQuery::pins_new( array() ) );
		$this->assertTrue( EnquiryQuery::pins_new( array( 'status' => 'all', 'page' => 3, 's' => 'smith' ) ) );
		$this->assertSame(
			"ORDER BY CASE WHEN e.status = 'new' THEN 0 ELSE 1 END ASC, e.created_at DESC, e.id DESC",
			EnquiryQuery::order( array() )
		);
	}
}

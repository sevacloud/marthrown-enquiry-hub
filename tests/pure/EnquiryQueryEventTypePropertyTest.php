<?php
/**
 * Property 52: the event type filter and search are bound, not
 * interpolated, and appear exactly when asked for.
 *
 * Pure: `EnquiryQuery` touches no database. The wordpress suite's
 * EventTypeListPropertyTest checks the rows the SQL returns.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\EnquiryQuery;
use MarthrownEnquiryHub\Tests\Generators;
use MarthrownEnquiryHub\Tests\Iterations;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__, 2 ) . '/includes/class-enquiry-query.php';

class EnquiryQueryEventTypePropertyTest extends TestCase {

	use TestTrait;

	/**
	 * Feature: enquiry-data-layer, Property 52: The event type filter and search
	 * are bound and appear exactly when asked for. For any event type value
	 * (adversarial ones included), search term and status, `build()` adds one
	 * EXISTS on the terms table for a non-empty `event_type` and one more inside
	 * the search for a non-empty `s`; every placeholder has exactly one binding;
	 * and no submitted value appears in the SQL text.
	 *
	 * **Validates: Requirements 12.4, 12.19, 3.10**
	 */
	public function test_event_type_filter_and_search_are_bound() {
		$this->limitTo( Iterations::count( 200 ) )
			->forAll(
				Gen::oneOf( Gen::constant( '' ), Gen::elements( array( 'Wedding', 'Mini Festival', 'Woodland picnic' ) ), Generators::adversarial_string() ),
				Gen::oneOf( Gen::constant( '' ), Gen::elements( array( 'wed', 'Smith' ) ), Generators::adversarial_string() ),
				Gen::elements( array( 'all', 'new', 'quoted' ) )
			)
			->then( function ( $event_type, $search, $status ) {
				$args  = array(
					'event_type' => $event_type,
					's'          => $search,
					'status'     => $status,
				);
				$built = EnquiryQuery::build( $args, array( 'dates' => 'wp_meh_enquiry_dates', 'terms' => 'wp_meh_enquiry_terms' ) );
				$norm  = EnquiryQuery::normalise( $args );

				$context = ' Args: ' . json_encode( $args );

				$this->assertSame( substr_count( $built['where'], '%s' ), count( $built['bindings'] ), 'One binding per placeholder.' . $context );

				$exists = substr_count( $built['where'], 'FROM wp_meh_enquiry_terms t' );
				$want   = ( '' !== $norm['event_type'] ? 1 : 0 ) + ( '' !== $norm['s'] ? 1 : 0 );
				$this->assertSame( $want, $exists, 'One terms EXISTS per use.' . $context );

				if ( '' !== $norm['event_type'] ) {
					$this->assertContains( $norm['event_type'], $built['bindings'], 'The event type is bound.' . $context );
					$this->assertStringContainsString( "t.taxonomy = 'event_type' AND t.term = %s", $built['where'], $context );
				}

				if ( '' !== $norm['s'] ) {
					$this->assertStringContainsString( "t.taxonomy = 'event_type' AND t.term LIKE %s", $built['where'], 'Search covers the event type.' . $context );
				}

				foreach ( array( $norm['event_type'], $norm['s'] ) as $value ) {
					if ( '' !== $value && strlen( $value ) > 2 && ! in_array( $value, array( 'all', 'new' ), true ) ) {
						$this->assertStringNotContainsString( $value, str_replace( array( "'event_type'" ), '', $built['where'] ), 'No submitted value in the SQL.' . $context );
					}
				}

				// The token stays a token when no table is supplied.
				$tokens = EnquiryQuery::build( $args );
				if ( $want > 0 ) {
					$this->assertStringContainsString( EnquiryQuery::TERMS_TABLE, $tokens['where'], $context );
				}
			} );
	}
}

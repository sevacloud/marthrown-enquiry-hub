<?php
/**
 * Property 48: date clashes are exactly the inclusive overlaps that count.
 *
 * `ClashDetector::match()` reads no database and calls no WordPress function,
 * so the whole rule is checked here against a reference that shares no code
 * with it: dates are expanded to day lists and intersected, which is what
 * "overlap, counting both end days" means.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\ClashDetector;
use MarthrownEnquiryHub\Tests\Iterations;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__, 2 ) . '/includes/class-clash-detector.php';

class ClashMatchPropertyTest extends TestCase {

	use TestTrait;

	const BASE = '2026-08-01';

	/**
	 * Feature: enquiry-data-layer, Property 48: Date clashes are exactly the
	 * inclusive overlaps that count. For any enquiry, bookings and other
	 * enquiries, `match()` reports a booking exactly when it is pending or
	 * accepted, on a checked calendar, not the enquiry's own booking, and shares
	 * at least one day with a candidate range; and another enquiry exactly when
	 * it is not the enquiry itself, holds `new`, `contacted` or `quoted`, and
	 * shares at least one day with a candidate range.
	 *
	 * **Validates: Requirements 21.2, 21.3, 21.4**
	 */
	public function test_clashes_are_exactly_the_inclusive_overlaps_that_count() {
		$this->limitTo( Iterations::count( 200 ) )
			->forAll(
				Gen::vector( 3, self::span() ),
				Gen::choose( 1, 3 ),
				Gen::vector( 6, Gen::tuple( self::span(), Gen::elements( array( 1, 2, 3 ) ), Gen::elements( array( 'pending', 'accepted', 'trash' ) ) ) ),
				Gen::vector( 5, Gen::tuple( self::span(), Gen::elements( array( 'new', 'contacted', 'quoted', 'converted', 'lost', 'closed' ) ) ) ),
				Gen::elements( array( array( 1 ), array( 2, 3 ), array(), array( 1, 2, 3 ) ) ),
				Gen::elements( array( 0, 1, 2 ) )
			)
			// Shrinking this many nested vectors exhausts memory before it
			// reports; a failure is reported as generated instead.
			->disableShrinking()
			->then( function ( $spans, $range_count, $booking_specs, $enquiry_specs, $checked, $own_index ) {
				$ranges = array();

				foreach ( array_slice( $spans, 0, $range_count ) as $span ) {
					$ranges[] = array( 'start' => $span[0], 'end' => $span[1] );
				}

				$bookings = array();

				foreach ( $booking_specs as $i => $spec ) {
					$bookings[] = array(
						'id'          => 7000 + $i,
						'calendar_id' => $spec[1],
						'calendar'    => 'Calendar ' . $spec[1],
						'status'      => $spec[2],
						'start_date'  => $spec[0][0],
						'end_date'    => $spec[0][1],
					);
				}

				$others = array();

				foreach ( $enquiry_specs as $i => $spec ) {
					$others[] = array(
						'id'          => 0 === $i ? 50 : 60 + $i, // The first is the enquiry itself.
						'status'      => $spec[1],
						'first_name'  => 'TEST_Other',
						'last_name'   => (string) $i,
						'date_ranges' => array( array( 'start' => $spec[0][0], 'end' => $spec[0][1] ) ),
					);
				}

				$enquiry = array(
					'id'          => 50,
					'booking_id'  => $own_index > 0 ? 7000 + $own_index : 0,
					'date_ranges' => $ranges,
				);

				$clashes = ClashDetector::match( $enquiry, $bookings, $others, $checked );

				$expected = array();

				foreach ( $ranges as $rank => $range ) {
					foreach ( $bookings as $booking ) {
						if ( in_array( $booking['calendar_id'], $checked, true )
							&& 'trash' !== $booking['status']
							&& $booking['id'] !== $enquiry['booking_id']
							&& self::share_a_day( $range['start'], $range['end'], $booking['start_date'], $booking['end_date'] ) ) {
							$expected[] = 'booking:' . $booking['id'] . ':' . $rank;
						}
					}
				}

				foreach ( $ranges as $rank => $range ) {
					foreach ( $others as $other ) {
						if ( 50 !== $other['id']
							&& in_array( $other['status'], array( 'new', 'contacted', 'quoted' ), true )
							&& self::share_a_day( $range['start'], $range['end'], $other['date_ranges'][0]['start'], $other['date_ranges'][0]['end'] ) ) {
							$expected[] = 'enquiry:' . $other['id'] . ':' . $rank;
						}
					}
				}

				$actual = array();

				foreach ( $clashes as $clash ) {
					$actual[] = $clash['type'] . ':' . $clash['id'] . ':' . $clash['rank'];
				}

				$this->assertSame( $expected, $actual, 'Clashes for ' . json_encode( compact( 'ranges', 'checked' ) ) );
			} );
	}

	/**
	 * Overlap is symmetric, counts the end day, and a single day is a range
	 * whose ends are equal.
	 */
	public function test_overlap_counts_both_end_days() {
		$this->assertTrue( ClashDetector::overlaps( '2026-08-01', '2026-08-03', '2026-08-03', '2026-08-05' ), 'Starting on the day another ends is a clash.' );
		$this->assertTrue( ClashDetector::overlaps( '2026-08-03', '2026-08-05', '2026-08-01', '2026-08-03' ) );
		$this->assertFalse( ClashDetector::overlaps( '2026-08-01', '2026-08-02', '2026-08-03', '2026-08-05' ), 'Back to back with a gap day is not.' );
		$this->assertTrue( ClashDetector::overlaps( '2026-08-04', '', '2026-08-03', '2026-08-05' ), 'A single day inside a range.' );
		$this->assertFalse( ClashDetector::overlaps( '', '', '2026-08-03', '2026-08-05' ), 'No dates, no clash.' );
	}

	/**
	 * The default calendars are the ones named Full Site or Top Site.
	 */
	public function test_default_calendars_are_full_site_and_top_site() {
		$this->assertSame(
			array( 3, 4 ),
			ClashDetector::default_calendar_ids(
				array(
					1 => 'Main House',
					3 => 'Full Site',
					4 => '  top site (Festival)',
					5 => 'Yurt by the Full Site',
				)
			)
		);
		$this->assertSame( array(), ClashDetector::default_calendar_ids( array( 1 => 'Cottage' ) ) );
	}

	/**
	 * A date span within a fortnight of the base date.
	 *
	 * @return \Eris\Generator
	 */
	private static function span() {
		return Gen::map(
			function ( $pair ) {
				$start = gmdate( 'Y-m-d', strtotime( self::BASE . ' +' . $pair[0] . ' days' ) );
				$end   = gmdate( 'Y-m-d', strtotime( $start . ' +' . $pair[1] . ' days' ) );

				return array( $start, $end );
			},
			Gen::tuple( Gen::choose( 0, 14 ), Gen::choose( 0, 4 ) )
		);
	}

	/**
	 * Whether two inclusive spans share a day, by listing the days.
	 *
	 * @return bool
	 */
	private static function share_a_day( $a_start, $a_end, $b_start, $b_end ) {
		return (bool) array_intersect( self::days( $a_start, $a_end ), self::days( $b_start, $b_end ) );
	}

	private static function days( $start, $end ) {
		$days = array();

		for ( $t = strtotime( $start ); $t <= strtotime( $end ); $t += 86400 ) {
			$days[] = gmdate( 'Y-m-d', $t );
		}

		return $days;
	}
}

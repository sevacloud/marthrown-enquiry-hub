<?php
/**
 * Property 53: the enquiry calendar shows exactly the enquiry dates in the
 * month asked for.
 *
 * Feature: enquiry-data-layer, Property 53: For any stored enquiries with any
 * candidate ranges and any month, `GET /enquiries/calendar` returns each
 * enquiry that has a range sharing a day with that month exactly once, with
 * exactly those ranges (rank kept), its status, and nothing else; ordered by
 * the earliest shown start date, then id; leaving out test enquiries when
 * asked; and an unreadable month falls back to the current one.
 *
 * **Validates: Requirements 24.1, 24.2**
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\Auth;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\RestEnquiries;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class EnquiryCalendarPropertyTest
 */
class EnquiryCalendarPropertyTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehcal_';
	const ROUTE          = '/marthrown-enquiry-hub/v1/enquiries/calendar';

	/**
	 * @var int
	 */
	private static $user_id = 0;

	/**
	 * @var string
	 */
	private $original_prefix = '';

	/**
	 * @var \WP_REST_Server|null
	 */
	private $original_server = null;

	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		foreach ( array( 'class-log.php', 'class-clock.php', 'class-auth.php', 'class-schema.php', 'class-enquiry-query.php', 'class-enquiry-store.php', 'class-history-recorder.php', 'class-note-service.php', 'class-lifecycle.php', 'class-rest-enquiries.php' ) as $file ) {
			require_once MEH_INCLUDES_DIR . $file;
		}

		self::$user_id = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function set_up() {
		parent::set_up();

		global $wpdb, $wp_rest_server;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->original_prefix = $wpdb->prefix;
		$wpdb->prefix          = $this->original_prefix . self::PREFIX_SEGMENT;

		$this->drop_tables();
		$this->assertTrue( Schema::install() );

		Clock::freeze( '2026-08-10 12:00:00' );
		wp_set_current_user( self::$user_id );

		$this->original_server = $wp_rest_server;
		$wp_rest_server        = new WP_REST_Server();

		RestEnquiries::init();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->assertTrue( Auth::rest_permission() );
	}

	public function tear_down() {
		global $wpdb, $wp_rest_server;

		$wp_rest_server = $this->original_server;

		wp_set_current_user( 0 );
		Clock::unfreeze();
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 53: The enquiry calendar shows
	 * exactly the enquiry dates in the month asked for.
	 *
	 * **Validates: Requirements 24.1, 24.2**
	 */
	public function test_the_calendar_shows_exactly_the_dates_in_the_month() {
		$this->limitTo( Iterations::count( 100 ) )
			->forAll(
				Gen::vector(
					6,
					Gen::tuple(
						Gen::vector( 3, Gen::tuple( Gen::choose( -20, 50 ), Gen::choose( 0, 12 ) ) ),
						Gen::choose( 1, 3 ),
						Gen::elements( array( 'new', 'contacted', 'quoted', 'converted', 'lost', 'closed' ) ),
						Gen::elements( array( 0, 1 ) )
					)
				),
				Gen::choose( 0, 6 ),
				Gen::elements( array( '2026-07', '2026-08', '2026-09', '2026-02' ) ),
				Gen::elements( array( false, true ) )
			)
			->disableShrinking()
			->then(
				function ( array $specs, $count, $month, $hide_test ) {
					global $wpdb;

					foreach ( array( 'enquiries', 'dates', 'terms' ) as $key ) {
						$wpdb->query( 'DELETE FROM ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
					}

					$first = $month . '-01';
					$last  = gmdate( 'Y-m-t', strtotime( $first ) );
					$want  = array();

					foreach ( array_slice( $specs, 0, $count ) as $i => $spec ) {
						$ranges = array();

						foreach ( array_slice( $spec[0], 0, $spec[1] ) as $span ) {
							$start    = gmdate( 'Y-m-d', strtotime( '2026-08-01 +' . $span[0] . ' days' ) );
							$end      = gmdate( 'Y-m-d', strtotime( $start . ' +' . $span[1] . ' days' ) );
							$ranges[] = array( 'start' => $start, 'end' => $end );
						}

						$id = EnquiryStore::create(
							array(
								'first_name' => 'TEST_Cal' . $i,
								'last_name'  => 'Q',
								'email'      => 'c' . $i . '@example.com',
								'status'     => $spec[2],
								'is_test'    => $spec[3],
								'source'     => 'manual:1',
							),
							$ranges
						);
						$this->assertIsInt( $id );

						if ( $hide_test && $spec[3] ) {
							continue;
						}

						$stored = EnquiryStore::find( $id )['date_ranges'];
						$shown  = array();

						foreach ( $stored as $rank => $range ) {
							if ( $range['end'] >= $first && $range['start'] <= $last ) {
								$shown[] = array( 'start' => $range['start'], 'end' => $range['end'], 'rank' => $rank );
							}
						}

						if ( $shown ) {
							$want[] = array( 'id' => (int) $id, 'status' => $spec[2], 'ranges' => $shown );
						}
					}

					usort(
						$want,
						function ( $a, $b ) {
							$x = strcmp( min( array_column( $a['ranges'], 'start' ) ), min( array_column( $b['ranges'], 'start' ) ) );

							return 0 !== $x ? $x : $a['id'] - $b['id'];
						}
					);

					$request = new WP_REST_Request( 'GET', self::ROUTE );
					$request->set_param( 'month', $month );
					$request->set_param( 'hide_test', $hide_test ? '1' : '0' );

					$response = rest_do_request( $request );
					$data     = $response->get_data();
					$context  = ' Case: ' . wp_json_encode( compact( 'month', 'hide_test' ) );

					$this->assertSame( 200, $response->get_status() );
					$this->assertSame( $month, $data['month'] );
					$this->assertSame( (int) gmdate( 't', strtotime( $first ) ), $data['days'] );

					$got = array();
					foreach ( $data['items'] as $item ) {
						$got[] = array( 'id' => $item['id'], 'status' => $item['status'], 'ranges' => $item['ranges'] );
					}

					$this->assertSame( $want, $got, 'The calendar holds exactly the enquiry dates in the month.' . $context );
				}
			);
	}

	/**
	 * An unreadable month means this month; a logged-out caller is refused.
	 */
	public function test_a_bad_month_is_this_month_and_logged_out_callers_are_refused() {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'month', '2026-13' );
		$this->assertSame( '2026-08', rest_do_request( $request )->get_data()['month'] );

		wp_set_current_user( 0 );
		$this->assertContains( rest_do_request( new WP_REST_Request( 'GET', self::ROUTE ) )->get_status(), array( 401, 403 ) );
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

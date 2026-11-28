<?php
/**
 * Property 46: unacknowledged bookings lead the list, and acknowledging is
 * idempotent and writes nothing to WPBS.
 *
 * Feature: enquiry-data-layer, Property 46: For any set of WPBS bookings, any
 * baseline and any subset acknowledged through the real route, `GET /bookings`
 * marks a booking unacknowledged exactly when it has no acknowledgement row, is
 * not in the trash and was created after the baseline; lists every
 * unacknowledged booking first, newest created first (ties by descending id),
 * then the rest in the order WPBS returned them; reports that number as
 * `counts.unacknowledged`; and every acknowledge request — first or repeated —
 * answers 200 with the first acknowledgement's time and user, while no WPBS
 * write function is ever called.
 *
 * **Validates: Requirements 20.4, 20.5, 20.6, 20.7**
 *
 * Works against real tables at its own prefix, because `Schema::install()`
 * verifies each table through `SHOW TABLES`, which cannot see the test case's
 * temporary tables.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\BookingAck;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\RestBookings;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeWpbs;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class BookingAckListPropertyTest
 */
class BookingAckListPropertyTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehack_';
	const ROUTE          = '/marthrown-enquiry-hub/v1/bookings';
	const BOOKINGS_MAX   = 8;

	/**
	 * Creation moments: few, so ties are common. The baseline is drawn from the
	 * same list, so "created on the baseline" is a case too.
	 */
	const MOMENTS = array( '2026-01-01 09:00:00', '2026-02-01 09:00:00', '2026-02-01 18:30:00', '2026-03-01 09:00:00' );

	/**
	 * WPBS functions that write. None may be called by acknowledging.
	 */
	const WPBS_WRITES = array( 'wpbs_insert_booking', 'wpbs_insert_event', 'wpbs_add_booking_meta', 'wpbs_update_booking', 'wpbs_delete_booking' );

	/**
	 * @var int[]
	 */
	private static $users = array();

	/**
	 * @var string
	 */
	private $original_prefix = '';

	/**
	 * @var \WP_REST_Server|null
	 */
	private $original_server = null;

	/**
	 * @var FakeWpbs
	 */
	private $wpbs;

	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		require_once MEH_INCLUDES_DIR . 'class-log.php';
		require_once MEH_INCLUDES_DIR . 'class-clock.php';
		require_once MEH_INCLUDES_DIR . 'class-schema.php';
		require_once MEH_INCLUDES_DIR . 'class-auth.php';
		require_once MEH_INCLUDES_DIR . 'class-booking-ack.php';
		require_once MEH_INCLUDES_DIR . 'class-source-wpbs.php';
		require_once MEH_INCLUDES_DIR . 'class-rest-bookings.php';

		self::$users = array(
			(int) self::factory()->user->create( array( 'role' => 'administrator' ) ),
			(int) self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);
	}

	public function set_up() {
		parent::set_up();

		global $wpdb, $wp_rest_server;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->original_prefix = $wpdb->prefix;
		$wpdb->prefix          = $this->original_prefix . self::PREFIX_SEGMENT;

		$this->drop_tables();
		$this->assertTrue( Schema::install(), 'The fixture install should succeed.' );

		$this->wpbs = FakeWpbs::install();
		Clock::freeze( '2026-04-01 12:00:00' );

		$this->original_server = $wp_rest_server;
		$wp_rest_server        = new WP_REST_Server();

		RestBookings::init();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wpdb, $wp_rest_server;

		$wp_rest_server = $this->original_server;

		wp_set_current_user( 0 );
		FakeWpbs::uninstall();
		Clock::unfreeze();
		delete_option( BookingAck::BASELINE_OPTION );
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 46: Unacknowledged bookings lead the
	 * list, and acknowledging is idempotent and writes nothing to WPBS.
	 *
	 * **Validates: Requirements 20.4, 20.5, 20.6, 20.7**
	 */
	public function test_unacknowledged_bookings_lead_and_acknowledging_is_idempotent() {
		$this->limitTo( Iterations::count( 100 ) )
			->forAll(
				Gen::choose( 0, self::BOOKINGS_MAX ),
				Gen::vector(
					self::BOOKINGS_MAX,
					Gen::associative(
						array(
							'created' => Gen::elements( self::MOMENTS ),
							'status'  => Gen::elements( array( 'accepted', 'accepted', 'pending', 'trash' ) ),
							'ack'     => Gen::elements( array( 'none', 'none', 'once', 'twice' ) ),
							'user'    => Gen::elements( array( 0, 1 ) ),
						)
					)
				),
				Gen::elements( array_merge( array( '' ), self::MOMENTS ) )
			)
			->disableShrinking()
			->then(
				function ( $size, array $specs, $baseline ) {
					$specs = array_slice( $specs, 0, (int) $size );
					$this->reset_state( $baseline );

					$bookings = array();

					foreach ( $specs as $spec ) {
						$id = $this->wpbs->insert_booking(
							array(
								'calendar_id'  => 1,
								'start_date'   => '2026-05-01 00:00:00',
								'end_date'     => '2026-05-02 00:00:00',
								'status'       => $spec['status'],
								'fields'       => array(),
								'date_created' => $spec['created'],
							)
						);

						$bookings[] = array_merge( $spec, array( 'id' => $id ) );
					}

					$writes_before = $this->write_calls();
					$first         = array();

					foreach ( $bookings as $booking ) {
						$times = array( 'none' => 0, 'once' => 1, 'twice' => 2 )[ $booking['ack'] ];

						for ( $i = 0; $i < $times; $i++ ) {
							wp_set_current_user( self::$users[ 0 === $i ? $booking['user'] : 1 - $booking['user'] ] );

							$response = $this->post_ack( $booking['id'] );
							$data     = $response->get_data();

							$this->assertSame( 200, $response->get_status(), 'Acknowledging answers 200 every time.' );
							$this->assertTrue( $data['acknowledged'] );

							if ( 0 === $i ) {
								$first[ $booking['id'] ] = array( $data['acknowledged_at'], $data['acknowledged_by'] );
							}

							// A repeat keeps the first time and the first user.
							$this->assertSame( $first[ $booking['id'] ], array( $data['acknowledged_at'], $data['acknowledged_by'] ), 'A repeat acknowledgement changes nothing.' );
						}
					}

					$this->assertSame( $writes_before, $this->write_calls(), 'Acknowledging calls no WPBS write function.' );

					wp_set_current_user( self::$users[0] );

					$response = $this->get_list();
					$this->assertSame( 200, $response->get_status() );

					$items    = $response->get_data()['items'];
					$counts   = $response->get_data()['counts'];
					$expected = self::reference( $bookings, $baseline );
					$context  = ' Case: ' . wp_json_encode( array( 'baseline' => $baseline, 'bookings' => $bookings ) );

					$this->assertSame( $expected['order'], array_map( 'intval', array_column( $items, 'id' ) ), 'The list order.' . $context );
					$this->assertSame( count( $expected['waiting'] ), (int) $counts['unacknowledged'], 'counts.unacknowledged.' . $context );

					foreach ( $items as $item ) {
						$waiting = in_array( (int) $item['id'], $expected['waiting'], true );

						$this->assertSame( ! $waiting, $item['acknowledged'], 'acknowledged for #' . $item['id'] . '.' . $context );

						if ( isset( $first[ $item['id'] ] ) ) {
							$this->assertSame( $first[ $item['id'] ][0], $item['acknowledged_at'], 'acknowledged_at for #' . $item['id'] . '.' . $context );
						}

						if ( 'trash' === $item['status'] ) {
							$this->assertTrue( $item['acknowledged'], 'A trashed booking is never new.' . $context );
						}
					}
				}
			);
	}

	/**
	 * An unknown booking is a 404 and writes no row; a logged-out caller is
	 * refused.
	 */
	public function test_unknown_bookings_and_logged_out_callers_are_refused() {
		global $wpdb;

		wp_set_current_user( self::$users[0] );
		$this->assertSame( 404, $this->post_ack( 999999 )->get_status() );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . BookingAck::table() ) ); // phpcs:ignore WordPress.DB

		$id = $this->wpbs->insert_booking( array( 'calendar_id' => 1, 'status' => 'accepted', 'date_created' => '2026-03-01 09:00:00' ) );

		wp_set_current_user( 0 );
		$this->assertContains( $this->post_ack( $id )->get_status(), array( 401, 403 ) );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . BookingAck::table() ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The expected list: waiting ids and the full order.
	 *
	 * @param array  $bookings Seeded bookings, in WPBS order.
	 * @param string $baseline Baseline, or '' for none.
	 * @return array{waiting:int[],order:int[]}
	 */
	private static function reference( array $bookings, $baseline ) {
		$waiting = array();
		$seen    = array();

		foreach ( $bookings as $booking ) {
			$acked = 'none' !== $booking['ack']
				|| 'trash' === $booking['status']
				|| ( '' !== $baseline && $booking['created'] <= $baseline );

			if ( $acked ) {
				$seen[] = $booking;
			} else {
				$waiting[] = $booking;
			}
		}

		usort(
			$waiting,
			function ( $a, $b ) {
				return $a['created'] === $b['created'] ? $b['id'] - $a['id'] : strcmp( $b['created'], $a['created'] );
			}
		);

		return array(
			'waiting' => array_map( 'intval', array_column( $waiting, 'id' ) ),
			'order'   => array_map( 'intval', array_merge( array_column( $waiting, 'id' ), array_column( $seen, 'id' ) ) ),
		);
	}

	/**
	 * Fresh fake, empty acknowledgement table, and the given baseline.
	 *
	 * @param string $baseline Baseline, or '' for none.
	 */
	private function reset_state( $baseline ) {
		global $wpdb;

		$this->wpbs = FakeWpbs::install();
		$wpdb->query( 'DELETE FROM ' . BookingAck::table() ); // phpcs:ignore WordPress.DB

		if ( '' === $baseline ) {
			delete_option( BookingAck::BASELINE_OPTION );
		} else {
			update_option( BookingAck::BASELINE_OPTION, $baseline, false );
		}
	}

	/**
	 * @return int Number of recorded WPBS write calls.
	 */
	private function write_calls() {
		$total = 0;

		foreach ( self::WPBS_WRITES as $method ) {
			$total += $this->wpbs->call_count( $method );
		}

		return $total;
	}

	private function post_ack( $id ) {
		return rest_do_request( new WP_REST_Request( 'POST', self::ROUTE . '/' . (int) $id . '/acknowledge' ) );
	}

	private function get_list() {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'per_page', 200 );

		return rest_do_request( $request );
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

<?php
/**
 * Property 49: the enquiry routes report clashes from real data and never block.
 *
 * Feature: enquiry-data-layer, Property 49: For any stored enquiries, WPBS
 * bookings and clash-calendar setting (saved, or the Full Site / Top Site
 * default), `GET /enquiries/{id}` returns as `clashes` exactly the bookings and
 * active enquiries whose dates share a day with one of the enquiry's candidate
 * ranges under Property 48's rule, `GET /enquiries` flags that row `has_clash`
 * exactly when `clashes` is non-empty, and a clash never stops a status change.
 *
 * **Validates: Requirements 21.1, 21.2, 21.4, 21.5, 21.6**
 *
 * The expected clashes are computed by listing days, sharing no code with
 * `ClashDetector`. Works against real tables at its own prefix, because
 * `Schema::install()` verifies tables through `SHOW TABLES`.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\Auth;
use MarthrownEnquiryHub\ClashDetector;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\RestEnquiries;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeWpbs;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class ClashWarningPropertyTest
 */
class ClashWarningPropertyTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehclash_';
	const ROUTE          = '/marthrown-enquiry-hub/v1/enquiries';
	const BASE           = '2026-08-01';
	const NOW            = '2026-04-01 12:00:00';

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

	/**
	 * @var FakeWpbs
	 */
	private $wpbs;

	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		foreach ( array( 'class-log.php', 'class-clock.php', 'class-auth.php', 'class-schema.php', 'class-enquiry-query.php', 'class-enquiry-store.php', 'class-history-recorder.php', 'class-note-service.php', 'class-lifecycle.php', 'class-source-wpbs.php', 'class-clash-detector.php', 'class-rest-enquiries.php' ) as $file ) {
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
		$this->assertTrue( Schema::install(), 'The fixture install should succeed.' );

		Clock::freeze( self::NOW );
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
		FakeWpbs::uninstall();
		Clock::unfreeze();
		delete_option( ClashDetector::OPTION );
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 49: The enquiry routes report
	 * clashes from real data and never block.
	 *
	 * **Validates: Requirements 21.1, 21.2, 21.4, 21.5, 21.6**
	 */
	public function test_routes_report_exactly_the_clashes_and_never_block() {
		$this->limitTo( Iterations::count( 100 ) )
			->forAll(
				Gen::vector( 2, self::span() ),
				Gen::choose( 1, 2 ),
				Gen::elements( array( 'new', 'contacted', 'quoted', 'converted' ) ),
				Gen::vector( 5, Gen::tuple( self::span(), Gen::elements( array( 1, 2, 3, 4 ) ), Gen::elements( array( 'pending', 'accepted', 'trash' ) ) ) ),
				Gen::choose( 0, 5 ),
				Gen::vector( 4, Gen::tuple( self::span(), Gen::elements( array( 'new', 'contacted', 'quoted', 'converted', 'lost', 'closed' ) ) ) ),
				Gen::choose( 0, 4 ),
				Gen::elements( array( 'default', 'saved-1', 'saved-none' ) ),
				Gen::elements( array( 0, 1 ) )
			)
			->disableShrinking()
			->then(
				function ( $spans, $range_count, $status, $booking_specs, $booking_count, $other_specs, $other_count, $setting, $own ) {
					$this->reset_state( $setting );

					$bookings = array();

					foreach ( array_slice( $booking_specs, 0, $booking_count ) as $spec ) {
						$id = $this->wpbs->insert_booking(
							array(
								'calendar_id'  => $spec[1],
								'start_date'   => $spec[0][0] . ' 00:00:00',
								'end_date'     => $spec[0][1] . ' 00:00:00',
								'status'       => $spec[2],
								'fields'       => array(),
								'date_created' => '2026-03-01 10:00:00',
							)
						);

						$bookings[] = array( 'id' => (int) $id, 'calendar_id' => $spec[1], 'status' => $spec[2], 'start' => $spec[0][0], 'end' => $spec[0][1] );
					}

					$ranges = array();

					foreach ( array_slice( $spans, 0, $range_count ) as $span ) {
						$ranges[] = array( 'start' => $span[0], 'end' => $span[1] );
					}

					$own_booking = ( $own && $bookings ) ? $bookings[0]['id'] : 0;
					$self_id     = $this->seed( 'TEST_Self', $status, $ranges, $own_booking );

					// The ranges as stored: the store folds identical ranges into
					// one, and the ranks are those of the stored list.
					$ranges = EnquiryStore::find( $self_id )['date_ranges'];

					$others = array();

					foreach ( array_slice( $other_specs, 0, $other_count ) as $i => $spec ) {
						$range    = array( 'start' => $spec[0][0], 'end' => $spec[0][1] );
						$others[] = array( 'id' => $this->seed( 'TEST_Other' . $i, $spec[1], array( $range ), 0 ), 'status' => $spec[1], 'start' => $range['start'], 'end' => $range['end'] );
					}

					$checked  = array( 'default' => array( 3, 4 ), 'saved-1' => array( 1 ), 'saved-none' => array() )[ $setting ];
					$expected = array();

					foreach ( $ranges as $rank => $range ) {
						foreach ( $bookings as $booking ) {
							if ( in_array( $booking['calendar_id'], $checked, true ) && 'trash' !== $booking['status'] && $booking['id'] !== $own_booking && self::share_a_day( $range, $booking ) ) {
								$expected[] = 'booking:' . $booking['id'] . ':' . $rank;
							}
						}
					}

					foreach ( $ranges as $rank => $range ) {
						foreach ( $others as $other ) {
							if ( in_array( $other['status'], array( 'new', 'contacted', 'quoted' ), true ) && self::share_a_day( $range, $other ) ) {
								$expected[] = 'enquiry:' . $other['id'] . ':' . $rank;
							}
						}
					}

					$context  = ' Case: ' . wp_json_encode( compact( 'ranges', 'bookings', 'others', 'setting', 'own_booking' ) );
					$response = rest_do_request( new WP_REST_Request( 'GET', self::ROUTE . '/' . $self_id ) );

					$this->assertSame( 200, $response->get_status(), 'The single route answers.' . $context );

					$actual = array();

					foreach ( $response->get_data()['clashes'] as $clash ) {
						$actual[] = $clash['type'] . ':' . $clash['id'] . ':' . $clash['rank'];
					}

					$this->assertSame( $expected, $actual, 'clashes.' . $context );

					$list = new WP_REST_Request( 'GET', self::ROUTE );
					$list->set_param( 'per_page', 200 );
					$rows = array_column( rest_do_request( $list )->get_data()['items'], null, 'id' );

					$this->assertSame( array() !== $expected, $rows[ $self_id ]['has_clash'], 'has_clash matches clashes.' . $context );

					// A clash is a warning, never a block.
					if ( in_array( $status, array( 'new', 'contacted' ), true ) ) {
						$move = new WP_REST_Request( 'POST', self::ROUTE . '/' . $self_id . '/status' );
						$move->set_param( 'status', 'quoted' );
						$this->assertSame( 200, rest_do_request( $move )->get_status(), 'A status change goes through whatever the clashes.' . $context );
					}
				}
			);
	}

	/**
	 * Fresh fake with the clash calendars, empty enquiry tables, the setting.
	 *
	 * @param string $setting Which clash-calendar setting to use.
	 */
	private function reset_state( $setting ) {
		global $wpdb;

		$this->wpbs = FakeWpbs::install();
		$this->wpbs->add_calendar( 3, 'Full Site' );
		$this->wpbs->add_calendar( 4, 'Top Site (Festival)' );

		foreach ( array( 'enquiries', 'dates', 'terms', 'history', 'notes' ) as $key ) {
			$wpdb->query( 'DELETE FROM ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}

		if ( 'default' === $setting ) {
			delete_option( ClashDetector::OPTION );
		} else {
			update_option( ClashDetector::OPTION, 'saved-1' === $setting ? array( 1 ) : array() );
		}
	}

	/**
	 * @return int New enquiry id.
	 */
	private function seed( $name, $status, array $ranges, $booking_id ) {
		$fields = array(
			'first_name'        => $name,
			'last_name'         => 'Lovelace',
			'email'             => strtolower( $name ) . '@example.com',
			'status'            => $status,
			'created_at'        => self::NOW,
			'updated_at'        => self::NOW,
			'status_changed_at' => self::NOW,
			'source'            => 'webhook:fixture',
		);

		if ( $booking_id > 0 ) {
			$fields['booking_id'] = $booking_id;
		}

		$id = EnquiryStore::create( $fields, $ranges );

		$this->assertIsInt( $id, 'Seeding an enquiry should succeed.' );

		return (int) $id;
	}

	private static function span() {
		return Gen::map(
			function ( $pair ) {
				$start = gmdate( 'Y-m-d', strtotime( self::BASE . ' +' . $pair[0] . ' days' ) );

				return array( $start, gmdate( 'Y-m-d', strtotime( $start . ' +' . $pair[1] . ' days' ) ) );
			},
			Gen::tuple( Gen::choose( 0, 10 ), Gen::choose( 0, 3 ) )
		);
	}

	private static function share_a_day( array $a, array $b ) {
		return (bool) array_intersect( self::days( $a['start'], $a['end'] ), self::days( $b['start'], $b['end'] ) );
	}

	private static function days( $start, $end ) {
		$days = array();

		for ( $t = strtotime( $start . ' 00:00:00 UTC' ); $t <= strtotime( $end . ' 00:00:00 UTC' ); $t += 86400 ) {
			$days[] = gmdate( 'Y-m-d', $t );
		}

		return $days;
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

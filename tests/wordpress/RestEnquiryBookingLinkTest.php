<?php
/**
 * The single-enquiry route offers the WPBS edit link of a converted enquiry's
 * booking (Requirement 14.18).
 *
 * The enquiry stores only `booking_id`; the WPBS edit screen also needs the
 * calendar, which the route reads back through `wpbs_get_booking()`. Worked
 * examples against real tables and the recording WPBS fake.
 *
 * @package MarthrownEnquiryHub
 */

use MarthrownEnquiryHub\Auth;
use MarthrownEnquiryHub\BookingCreator;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\RestEnquiries;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeWpbs;

/**
 * Class RestEnquiryBookingLinkTest
 */
class RestEnquiryBookingLinkTest extends WP_UnitTestCase {

	const PREFIX_SEGMENT = 'mehlink_';
	const ROUTE          = '/marthrown-enquiry-hub/v1/enquiries';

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

		foreach ( array( 'class-log.php', 'class-clock.php', 'class-auth.php', 'class-schema.php', 'class-enquiry-query.php', 'class-enquiry-store.php', 'class-history-recorder.php', 'class-note-service.php', 'class-lifecycle.php', 'class-staging-marker.php', 'class-source-wpbs.php', 'class-booking-creator.php', 'class-rest-enquiries.php' ) as $file ) {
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

		$this->wpbs = FakeWpbs::install();
		Clock::freeze( '2026-04-01 12:00:00' );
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
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * After converting, both the convert response and a later read of the
	 * enquiry carry the same WPBS edit link, and the read names the calendar.
	 */
	public function test_a_converted_enquiry_carries_its_booking_link() {
		$id = $this->seed();

		$convert = new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/convert' );
		$convert->set_param( 'calendar_id', 2 );
		$convert->set_param( 'date', '2026-08-16' );
		$convert->set_param( 'end_date', '2026-08-17' );

		$response = rest_do_request( $convert );
		$this->assertContains( $response->get_status(), array( 200, 201 ), 'The conversion succeeds.' );

		$booking = $response->get_data()['booking'];
		$this->assertSame( BookingCreator::edit_url( 2, $booking['booking_id'] ), $booking['edit_url'] );

		$read = rest_do_request( new WP_REST_Request( 'GET', self::ROUTE . '/' . $id ) )->get_data();

		$this->assertSame( $booking['edit_url'], $read['booking_url'], 'The same link as the conversion reported.' );
		$this->assertStringContainsString( 'calendar_id=2', $read['booking_url'] );
		$this->assertStringContainsString( 'booking_id=' . $booking['booking_id'], $read['booking_url'] );
		$this->assertSame( 'The Barn', $read['booking_calendar'] );
	}

	/**
	 * An enquiry with no booking, or whose booking WPBS cannot find, gets empty
	 * strings rather than a broken link.
	 */
	public function test_no_booking_means_no_link() {
		$plain = rest_do_request( new WP_REST_Request( 'GET', self::ROUTE . '/' . $this->seed() ) )->get_data();

		$this->assertSame( '', $plain['booking_url'] );
		$this->assertSame( '', $plain['booking_calendar'] );

		$missing = rest_do_request( new WP_REST_Request( 'GET', self::ROUTE . '/' . $this->seed( 999999 ) ) )->get_data();

		$this->assertSame( '', $missing['booking_url'] );
	}

	private function seed( $booking_id = 0 ) {
		$fields = array(
			'first_name'        => 'TEST_Ada',
			'last_name'         => 'Lovelace',
			'email'             => 'ada@example.com',
			'status'            => 'quoted',
			'created_at'        => '2026-03-01 09:00:00',
			'updated_at'        => '2026-03-01 09:00:00',
			'status_changed_at' => '2026-03-01 09:00:00',
			'source'            => 'webhook:fixture',
		);

		if ( $booking_id ) {
			$fields['booking_id'] = $booking_id;
		}

		$id = EnquiryStore::create( $fields, array( array( 'start' => '2026-08-16', 'end' => '2026-08-17' ) ) );
		$this->assertIsInt( $id );

		return (int) $id;
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

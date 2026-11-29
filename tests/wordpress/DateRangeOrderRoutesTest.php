<?php
/**
 * An end date before its start date is refused on every write path, with a
 * plain-English message, and an older enquiry already holding one can still be
 * opened and fixed (Requirement 3.19).
 *
 * Worked examples through the real routes: manual creation, the edit route and
 * the website webhook. `BookingCreator`'s own refusal is covered in
 * BookingCreatorTest and RestEnquiryWriteTest; Property 50 quantifies the
 * Validator rule itself.
 *
 * @package MarthrownEnquiryHub
 */

use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\DuplicateDetector;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\FieldMapper;
use MarthrownEnquiryHub\IntakeEndpoint;
use MarthrownEnquiryHub\RestEnquiries;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeCrm;

/**
 * Class DateRangeOrderRoutesTest
 */
class DateRangeOrderRoutesTest extends WP_UnitTestCase {

	const PREFIX_SEGMENT = 'mehorder_';
	const NOW            = '2026-04-01 12:00:00';
	const SECRET         = 'Qx7vLm2Pr9sTk4Wb8nZd';

	/**
	 * @var string
	 */
	private $original_prefix = '';

	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		foreach ( array( 'class-log.php', 'class-clock.php', 'class-auth.php', 'class-schema.php', 'class-enquiry-query.php', 'class-enquiry-store.php', 'class-history-recorder.php', 'class-note-service.php', 'class-lifecycle.php', 'class-staging-marker.php', 'class-enquiry-validator.php', 'class-field-mapper.php', 'class-duplicate-detector.php', 'class-contact-linker.php', 'class-enquiry-creator.php', 'class-enquiry-editor.php', 'class-intake-handler.php', 'class-intake-endpoint.php', 'class-rest-enquiries.php' ) as $file ) {
			require_once MEH_INCLUDES_DIR . $file;
		}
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

		FakeCrm::install();
		Clock::freeze( self::NOW );

		update_option( IntakeEndpoint::SECRET_OPTION, self::SECRET );
		update_option( IntakeEndpoint::START_DATE_FIELD_OPTION, 'Start Date' );
		update_option( IntakeEndpoint::END_DATE_FIELD_OPTION, 'End Date' );
		update_option( 'meh_intake_start_date_field_2', 'Alternative Start' );
		update_option( 'meh_intake_end_date_field_2', 'Alternative End' );
		delete_option( FieldMapper::OPTION );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$wp_rest_server = null;
		add_action( 'rest_api_init', array( RestEnquiries::class, 'register_routes' ) );
		IntakeEndpoint::init();
		rest_get_server();
	}

	public function tear_down() {
		global $wpdb, $wp_rest_server;

		DuplicateDetector::reset( 'grace@example.com' );
		FakeCrm::uninstall();
		wp_set_current_user( 0 );
		$wp_rest_server = null;
		Clock::unfreeze();
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Manual creation: a reversed alternative is refused and named; one-day
	 * ranges are accepted.
	 */
	public function test_manual_creation_refuses_a_reversed_range_and_says_which() {
		$response = $this->request(
			'POST',
			'/marthrown-enquiry-hub/v1/enquiries',
			$this->manual_body(
				array(
					array( 'start' => '2026-06-01', 'end' => '2026-06-01' ),
					array( 'start' => '2026-07-10', 'end' => '2026-07-02' ),
				)
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data()['data'];

		$this->assertSame( 'ends_before_start', $data['errors']['date_ranges'] );
		$this->assertSame(
			'The end date of the alternative dates 1 is before its start date. The end date must be the same as the start date or later.',
			$data['messages']['date_ranges']
		);
		$this->assertSame( 0, EnquiryStore::query( array() )['total'], 'Nothing was stored.' );

		$ok = $this->request(
			'POST',
			'/marthrown-enquiry-hub/v1/enquiries',
			$this->manual_body(
				array(
					array( 'start' => '2026-06-01', 'end' => '2026-06-01' ),
					array( 'start' => '2026-07-10', 'end' => '2026-07-12' ),
				)
			)
		);

		$this->assertSame( 201, $ok->get_status(), 'A one-day range and a forward range are fine.' );
	}

	/**
	 * Edit: a reversed range is refused with the message; an older enquiry that
	 * already holds one opens, takes an edit that leaves its dates alone, and
	 * takes the fix.
	 */
	public function test_an_older_reversed_range_opens_and_can_be_fixed_but_not_reintroduced() {
		global $wpdb;

		$id = (int) EnquiryStore::create(
			array(
				'first_name' => 'TEST_Grace',
				'last_name'  => 'Hopper',
				'email'      => 'grace@example.com',
				'status'     => 'new',
				'source'     => 'manual:1',
			),
			array( array( 'start' => '2026-06-01', 'end' => '2026-06-03' ) )
		);

		// Data stored before the rule: written straight to the table, since the
		// store refuses it now.
		$wpdb->insert(
			Schema::table( 'dates' ),
			array(
				'enquiry_id' => $id,
				'start_date' => '2026-07-10',
				'end_date'   => '2026-07-02',
				'position'   => 1,
			)
		);

		$read = $this->request( 'GET', '/marthrown-enquiry-hub/v1/enquiries/' . $id );
		$this->assertSame( 200, $read->get_status(), 'It still opens.' );
		$this->assertSame( '2026-07-02', $read->get_data()['date_ranges'][1]['end'] );

		$name_only = $this->request( 'PATCH', '/marthrown-enquiry-hub/v1/enquiries/' . $id, array( 'phone' => '0114 496 0000' ) );
		$this->assertSame( 200, $name_only->get_status(), 'An edit that leaves the dates alone goes through.' );

		$still_bad = $this->request(
			'PATCH',
			'/marthrown-enquiry-hub/v1/enquiries/' . $id,
			array(
				'date_ranges' => array(
					array( 'start' => '2026-06-05', 'end' => '2026-06-01' ),
				),
			)
		);
		$this->assertSame( 400, $still_bad->get_status() );
		$this->assertStringContainsString( 'The end date of the ideal dates is before its start date.', $still_bad->get_data()['data']['messages']['date_ranges'] );

		$fixed = $this->request(
			'PATCH',
			'/marthrown-enquiry-hub/v1/enquiries/' . $id,
			array(
				'date_ranges' => array(
					array( 'start' => '2026-06-01', 'end' => '2026-06-03' ),
					array( 'start' => '2026-07-02', 'end' => '2026-07-10' ),
				),
			)
		);
		$this->assertSame( 200, $fixed->get_status(), 'The fix is accepted.' );
		$this->assertSame( '2026-07-10', EnquiryStore::find( $id )['date_ranges'][1]['end'] );
	}

	/**
	 * The website webhook: a reversed range creates nothing, records the
	 * rejection, and the response says why in words.
	 */
	public function test_the_webhook_refuses_a_reversed_range_with_a_message() {
		$request = new WP_REST_Request( 'POST', '/marthrown-enquiry-hub/v1/intake' );
		$request->set_header( IntakeEndpoint::SECRET_HEADER, self::SECRET );

		foreach ( array(
			'First Name'        => 'TEST_Grace',
			'Last Name'         => 'Hopper',
			'Email'             => 'grace@example.com',
			'Phone'             => '0114 496 0000',
			'Total Guests'      => '40',
			'Start Date'        => '2026-09-07',
			'End Date'          => '2026-09-06',
			'Alternative Start' => '2026-09-13',
			'Alternative End'   => '2026-09-13',
			'Event Type'        => array( 'wedding' ),
			'Site Exclusivity'  => array( 'full site' ),
			'Message'           => 'September wedding.',
		) as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertFalse( $data['created'] );
		$this->assertSame( 'ends_before_start', $data['errors']['date_ranges'] );
		$this->assertStringContainsString( 'The end date of the ideal dates is before its start date.', $data['messages']['date_ranges'] );
		$this->assertSame( 0, EnquiryStore::query( array() )['total'] );
	}

	private function manual_body( array $ranges ) {
		return array(
			'first_name'  => 'TEST_Grace',
			'last_name'   => 'Hopper',
			'email'       => 'grace@example.com',
			'date_ranges' => $ranges,
		);
	}

	private function request( $method, $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, $route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			$error = $response->as_error();
			return new WP_REST_Response(
				array(
					'code' => $error->get_error_code(),
					'data' => (array) $error->get_error_data(),
				),
				$response->get_status()
			);
		}

		return $response;
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

<?php
/**
 * The quoted price through the staff routes, the history trail and the
 * bookings list (Requirement 25).
 *
 * Property 55 is the write path: for any run of set, change and clear through
 * `PATCH /enquiries/{id}`, the stored amount is the last accepted one, in whole
 * pence, and the trail holds one `quoted_price` entry per actual change and
 * none for a repeat. Property 57 is the booking side: a booking shows its
 * enquiry's price as it is now, with the "changed after booking" flag, and a
 * booking with no enquiry shows nothing.
 *
 * The examples cover what a property would only blur: creating with a price,
 * the 400 for each refused price (and that nothing else in the same request is
 * written), the 409 for a closed enquiry, the response shape and the export.
 *
 * @package MarthrownEnquiryHub
 */

use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\HistoryRecorder;
use MarthrownEnquiryHub\QuotedPrice;
use MarthrownEnquiryHub\RestEnquiries;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeCrm;
use MarthrownEnquiryHub\Tests\Fakes\FakeWpbs;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class QuotedPriceRoutesTest
 */
class QuotedPriceRoutesTest extends WP_UnitTestCase {

	use \Eris\TestTrait;

	/**
	 * Table prefix segment unique to this test.
	 */
	const PREFIX_SEGMENT = 'mehqp_';

	/**
	 * The frozen receipt time.
	 */
	const NOW = '2026-12-01 10:00:00';

	/**
	 * @var string
	 */
	private $original_prefix = '';

	/**
	 * @var int
	 */
	private $actor = 0;

	/**
	 * The WPBS fake, which records every call made to it.
	 *
	 * @var FakeWpbs|null
	 */
	private $wpbs = null;

	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		require_once MEH_INCLUDES_DIR . 'class-quoted-price.php';
		require_once MEH_INCLUDES_DIR . 'class-rest-enquiries.php';
		require_once MEH_INCLUDES_DIR . 'class-export-enquiries.php';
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

		FakeCrm::install();
		$this->wpbs = FakeWpbs::install();

		Clock::freeze( self::NOW );

		$this->actor = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->actor );

		$wp_rest_server = null;
		add_action( 'rest_api_init', array( RestEnquiries::class, 'register_routes' ) );
		rest_get_server();
	}

	public function tear_down() {
		global $wpdb, $wp_rest_server;

		FakeWpbs::uninstall();
		FakeCrm::uninstall();

		$wp_rest_server = null;

		wp_set_current_user( 0 );
		Clock::unfreeze();
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 55: Staff set, change and clear a
	 * quoted price, and every change is in the trail. For any sequence of up to
	 * six submissions, each an amount, a repeat of the current amount, an
	 * empty value (clear) or a refused value, sent through
	 * `PATCH /enquiries/{id}`: an accepted value is stored as whole pence and
	 * returned formatted, a refused value answers 400 naming `quoted_price`
	 * and changes nothing, and the trail gains exactly one `quoted_price` entry
	 * for each submission that changed the stored amount, in order, attributed
	 * to the acting user.
	 *
	 * **Validates: Requirements 25.1, 25.3, 25.4, 25.5**
	 */
	public function test_set_change_and_clear_are_each_recorded_once() {
		$this->limitTo( Iterations::count( 40 ) )
			->forAll(
				\Eris\Generators::vector(
					6,
					\Eris\Generators::oneOf(
						\Eris\Generators::tuple( \Eris\Generators::constant( 'amount' ), \Eris\Generators::choose( 1, QuotedPrice::MAX_PENCE ) ),
						\Eris\Generators::tuple( \Eris\Generators::constant( 'repeat' ), \Eris\Generators::constant( 0 ) ),
						\Eris\Generators::tuple( \Eris\Generators::constant( 'clear' ), \Eris\Generators::constant( 0 ) ),
						\Eris\Generators::tuple( \Eris\Generators::constant( 'bad' ), \Eris\Generators::elements( array( '-5', '12.345', '10000000', 'abc', '0' ) ) )
					)
				)
			)
			->disableShrinking()
			->then( function ( array $steps ) {
				$id       = $this->seed_enquiry();
				$stored   = null;
				$expected = array();

				foreach ( $steps as $step ) {
					list( $kind, $value ) = $step;

					if ( 'amount' === $kind ) {
						$typed = intdiv( $value, 100 ) . '.' . sprintf( '%02d', $value % 100 );
						$next  = $value;
					} elseif ( 'repeat' === $kind ) {
						$typed = null === $stored ? '' : QuotedPrice::format( $stored );
						$next  = $stored;
					} elseif ( 'clear' === $kind ) {
						$typed = '';
						$next  = null;
					} else {
						$response = $this->patch( $id, array( 'quoted_price' => $value ) );

						$this->assertSame( 400, $response->get_status(), 'A refused price is a 400: ' . $value );
						$this->assertArrayHasKey( 'quoted_price', $response->get_data()['data']['errors'] );
						$this->assertSame( $stored, EnquiryStore::find( $id )['quoted_price_pence'], 'A refused price changes nothing.' );

						continue;
					}

					$response = $this->patch( $id, array( 'quoted_price' => $typed ) );
					$data     = $response->get_data();

					$this->assertSame( 200, $response->get_status() );
					$this->assertSame( $next, EnquiryStore::find( $id )['quoted_price_pence'] );
					$this->assertSame( QuotedPrice::format( $next ), $data['enquiry']['quoted_price'] );

					if ( $next !== $stored ) {
						$expected[] = QuotedPrice::describe( $stored, $next );
						$this->assertArrayHasKey( 'quoted_price', $data['changed'] );
					} else {
						$this->assertArrayNotHasKey( 'quoted_price', $data['changed'], 'A repeat changes nothing.' );
					}

					$stored = $next;
				}

				$entries = $this->price_entries( $id );

				$this->assertSame( $expected, array_column( $entries, 'description' ) );

				foreach ( $entries as $entry ) {
					$this->assertSame( $this->actor, (int) $entry['actor_id'] );
				}
			} );
	}

	/**
	 * The New enquiry form's price is stored after the enquiry is created, and
	 * the trail reads "created" then "Quoted price set to …"
	 * (Requirements 25.1, 25.5).
	 *
	 * @return void
	 */
	public function test_creating_with_a_price_stores_it_after_the_enquiry() {
		$response = $this->create( array( 'quoted_price' => '£1,250.00' ) );

		$this->assertSame( 201, $response->get_status() );

		$data = $response->get_data();

		$this->assertSame( 125000, $data['quoted_price_pence'] );
		$this->assertSame( '£1,250.00', $data['quoted_price'] );
		$this->assertArrayNotHasKey( 'quoted_price_set_by', $data, 'Who set it is in the trail, not the payload.' );

		$types = array_column( HistoryRecorder::for_enquiry( (int) $data['id'] ), 'entry_type' );

		$this->assertSame( array( 'created', 'quoted_price' ), array_values( array_intersect( $types, array( 'created', 'quoted_price' ) ) ) );
	}

	/**
	 * Creating with no price, or an empty one, stores no price and records no
	 * price entry; the list shows nothing rather than £0.00.
	 *
	 * @return void
	 */
	public function test_creating_without_a_price_shows_nothing() {
		foreach ( array( array(), array( 'quoted_price' => '' ) ) as $extra ) {
			$data = $this->create( $extra )->get_data();

			$this->assertNull( $data['quoted_price_pence'] );
			$this->assertSame( '', $data['quoted_price'] );
			$this->assertSame( array(), $this->price_entries( (int) $data['id'] ) );
		}
	}

	/**
	 * A refused price on create is a 400 naming it, alongside any other field
	 * that is wrong, and creates nothing (Requirement 25.3).
	 *
	 * @return void
	 */
	public function test_a_refused_price_on_create_creates_nothing() {
		$before = $this->enquiry_count();

		$response = $this->create(
			array(
				'quoted_price' => '12.345',
				'email'        => 'not an address',
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( QuotedPrice::ERROR_DECIMALS, $data['data']['errors']['quoted_price'] );
		$this->assertArrayHasKey( 'email', $data['data']['errors'], 'Every failing field is named in one answer.' );
		$this->assertSame( QuotedPrice::message( QuotedPrice::ERROR_DECIMALS ), $data['data']['messages']['quoted_price'] );
		$this->assertSame( $before, $this->enquiry_count() );
	}

	/**
	 * A refused price in an edit writes nothing, not even the other fields in
	 * the same request (Requirements 25.3, 19.5).
	 *
	 * @return void
	 */
	public function test_a_refused_price_in_an_edit_writes_nothing() {
		$id = $this->seed_enquiry();

		$response = $this->patch(
			$id,
			array(
				'quoted_price' => '-20',
				'first_name'   => 'Grace',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( QuotedPrice::ERROR_NEGATIVE, $response->get_data()['data']['errors']['quoted_price'] );
		$this->assertSame( 'Ada', EnquiryStore::find( $id )['first_name'] );
		$this->assertNull( EnquiryStore::find( $id )['quoted_price_pence'] );
	}

	/**
	 * A closed enquiry's price cannot be set, changed or cleared: 409, as for
	 * every other edit, even when the price itself is also invalid
	 * (Requirement 25.2).
	 *
	 * @return void
	 */
	public function test_a_closed_enquiry_keeps_its_price() {
		$id = $this->seed_enquiry( array( 'status' => 'closed' ) );
		EnquiryStore::update_fields( $id, array( 'quoted_price_pence' => 50000 ) );

		foreach ( array( '600', '', 'abc' ) as $value ) {
			$response = $this->patch( $id, array( 'quoted_price' => $value ) );

			$this->assertSame( 409, $response->get_status(), var_export( $value, true ) );
			$this->assertSame( 50000, EnquiryStore::find( $id )['quoted_price_pence'] );
		}

		$this->assertSame( array(), $this->price_entries( $id ) );
	}

	/**
	 * Feature: enquiry-data-layer, Property 57: A booking shows its enquiry's
	 * quoted price as it is now. For any price set before conversion and any
	 * later change, the booking's row carries the enquiry's current price and
	 * its enquiry identifier; `quote_changed_after_booking` is false until the
	 * price changes while the enquiry has a booking and true from then on, and
	 * that change's trail entry says it came after the booking; a booking with
	 * no enquiry carries no price and enquiry 0.
	 *
	 * **Validates: Requirements 25.8, 25.9**
	 */
	public function test_a_booking_reads_the_enquirys_price_now() {
		$this->limitTo( Iterations::count( 40 ) )
			->forAll(
				\Eris\Generators::choose( 1, QuotedPrice::MAX_PENCE ),
				\Eris\Generators::choose( 1, QuotedPrice::MAX_PENCE )
			)
			->then( function ( $before, $after ) {
				static $booking = 9000;
				++$booking;

				$id = $this->seed_enquiry();

				$this->assertTrue( QuotedPrice::set( $id, $before, $this->actor )['changed'] );

				// What BookingCreator records on conversion.
				EnquiryStore::update_fields(
					$id,
					array(
						'booking_id' => $booking,
						'status'     => 'converted',
					)
				);

				$rows = QuotedPrice::for_bookings( array( array( 'id' => $booking ), array( 'id' => $booking + 100000 ) ) );

				$this->assertSame( $id, $rows[0]['enquiry_id'] );
				$this->assertSame( QuotedPrice::format( $before ), $rows[0]['quoted_price'] );
				$this->assertFalse( $rows[0]['quote_changed_after_booking'] );

				// A booking made straight in WPBS: nothing, never £0.00.
				$this->assertSame( 0, $rows[1]['enquiry_id'] );
				$this->assertSame( '', $rows[1]['quoted_price'] );
				$this->assertNull( $rows[1]['quoted_price_pence'] );
				$this->assertFalse( $rows[1]['quote_changed_after_booking'] );

				$changed = QuotedPrice::set( $id, $after, $this->actor );
				$rows    = QuotedPrice::for_bookings( array( array( 'id' => $booking ) ) );

				$this->assertSame( QuotedPrice::format( $after ), $rows[0]['quoted_price'], 'Read now, not copied.' );
				$this->assertSame( $before !== $after, $rows[0]['quote_changed_after_booking'] );

				if ( $before !== $after ) {
					$this->assertTrue( $changed['changed'] );

					$entries = $this->price_entries( $id );
					$last    = end( $entries );
					$this->assertStringEndsWith( 'after the booking was made.', $last['description'] );
				}
			} );
	}

	/**
	 * The single-enquiry route reports the flag, so the open enquiry and the
	 * Open in WPBS panel can say the quote changed (Requirement 25.9).
	 *
	 * @return void
	 */
	public function test_the_single_route_reports_a_change_after_booking() {
		$id = $this->seed_enquiry();

		$this->patch( $id, array( 'quoted_price' => '1250' ) );
		EnquiryStore::update_fields( $id, array( 'booking_id' => 777 ) );

		$data = $this->get( $id )->get_data();
		$this->assertSame( '£1,250.00', $data['quoted_price'] );
		$this->assertFalse( $data['quote_changed_after_booking'] );

		$this->patch( $id, array( 'quoted_price' => '1400' ) );

		$data = $this->get( $id )->get_data();
		$this->assertSame( '£1,400.00', $data['quoted_price'] );
		$this->assertTrue( $data['quote_changed_after_booking'] );
	}

	/**
	 * Saving a quoted price writes nothing to WP Booking System
	 * (Requirement 25.10).
	 *
	 * @return void
	 */
	public function test_saving_a_price_writes_nothing_to_wpbs() {
		$id = $this->seed_enquiry();
		EnquiryStore::update_fields( $id, array( 'booking_id' => 555 ) );

		$writes = static function ( $wpbs ) {
			return array_values(
				array_filter(
					array_column( $wpbs->calls(), 'method' ),
					static function ( $method ) {
						return ! preg_match( '/^wpbs_get_|^get_/', $method );
					}
				)
			);
		};

		$before = $writes( $this->wpbs );

		$this->patch( $id, array( 'quoted_price' => '1250' ) );
		$this->patch( $id, array( 'quoted_price' => '' ) );

		// Reads are allowed (the enquiry's response looks up its booking);
		// nothing is written.
		$this->assertSame( $before, $writes( $this->wpbs ), 'No WPBS write function is called.' );
		$this->assertSame( array(), $this->wpbs->bookings(), 'No booking is created or changed.' );
	}

	/**
	 * The list route carries the price on every row, and the export writes it
	 * as a plain number (Requirements 25.6, 25.7).
	 *
	 * @return void
	 */
	public function test_the_list_and_the_export_carry_the_price() {
		$priced = $this->seed_enquiry( array( 'email' => 'priced@example.com' ) );
		$none   = $this->seed_enquiry( array( 'email' => 'none@example.com' ) );

		QuotedPrice::set( $priced, 140050, $this->actor );

		$request = new WP_REST_Request( 'GET', '/' . RestEnquiries::NAMESPACE . '/enquiries' );
		$items   = array_column( rest_do_request( $request )->get_data()['items'], null, 'id' );

		$this->assertSame( '£1,400.50', $items[ $priced ]['quoted_price'] );
		$this->assertSame( '', $items[ $none ]['quoted_price'] );

		$this->assertSame( '1400.50', \MarthrownEnquiryHub\ExportEnquiries::quoted_price( EnquiryStore::find( $priced ) ) );
		$this->assertSame( '', \MarthrownEnquiryHub\ExportEnquiries::quoted_price( EnquiryStore::find( $none ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private function patch( $id, array $body ) {
		$request = new WP_REST_Request( 'PATCH', '/' . RestEnquiries::NAMESPACE . '/enquiries/' . (int) $id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return $this->with_error_data( rest_do_request( $request ) );
	}

	private function get( $id ) {
		return rest_do_request( new WP_REST_Request( 'GET', '/' . RestEnquiries::NAMESPACE . '/enquiries/' . (int) $id ) );
	}

	private function create( array $extra ) {
		static $n = 0;
		++$n;

		$request = new WP_REST_Request( 'POST', '/' . RestEnquiries::NAMESPACE . '/enquiries' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array_merge(
					array(
						'first_name'  => 'TEST_Ada',
						'last_name'   => 'Lovelace',
						'email'       => 'ada' . $n . '@example.com',
						'date_ranges' => array(
							array(
								'start' => '2027-06-12',
								'end'   => '2027-06-13',
							),
						),
					),
					$extra
				)
			)
		);

		return $this->with_error_data( rest_do_request( $request ) );
	}

	/**
	 * Make an error response's `data` readable the same way in every test.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return WP_REST_Response
	 */
	private function with_error_data( $response ) {
		$data = $response->get_data();

		if ( is_array( $data ) && isset( $data['code'] ) && ! isset( $data['data'] ) ) {
			$data['data'] = array();
			$response->set_data( $data );
		}

		return $response;
	}

	private function seed_enquiry( array $fields = array() ) {
		static $n = 0;
		++$n;

		$id = EnquiryStore::create(
			array_merge(
				array(
					'first_name'        => 'Ada',
					'last_name'         => 'Lovelace',
					'email'             => 'seed' . $n . '@example.com',
					'status'            => 'new',
					'created_at'        => self::NOW,
					'updated_at'        => self::NOW,
					'status_changed_at' => self::NOW,
					'source'            => 'webhook:fixture',
				),
				$fields
			),
			array( '2027-06-12' )
		);

		$this->assertIsInt( $id );

		return (int) $id;
	}

	private function price_entries( $id ) {
		return array_values(
			array_filter(
				HistoryRecorder::for_enquiry( (int) $id ),
				static function ( $entry ) {
					return QuotedPrice::HISTORY_TYPE === $entry['entry_type'];
				}
			)
		);
	}

	private function enquiry_count() {
		global $wpdb;

		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'enquiries' ) ); // phpcs:ignore WordPress.DB
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

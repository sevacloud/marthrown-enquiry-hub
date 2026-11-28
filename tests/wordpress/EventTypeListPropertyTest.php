<?php
/**
 * Property 51: the enquiry list shows, filters and searches by event type.
 *
 * Feature: enquiry-data-layer, Property 51: For any enquiries holding any event
 * types (none included), the list route returns each row's `event_type` as
 * stored; filtering by a type returns exactly the enquiries holding it,
 * ignoring case, with `new` enquiries still first; searching for a type's text
 * finds every enquiry holding it; and `event_types` lists the distinct stored
 * types A to Z.
 *
 * **Validates: Requirements 12.4, 12.16, 12.19**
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
 * Class EventTypeListPropertyTest
 */
class EventTypeListPropertyTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehtype_';
	const ROUTE          = '/marthrown-enquiry-hub/v1/enquiries';
	const TYPES          = array( 'Wedding', 'Mini Festival', 'Party', 'Woodland picnic' );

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
		Clock::unfreeze();
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 51: The enquiry list shows, filters
	 * and searches by event type.
	 *
	 * **Validates: Requirements 12.4, 12.16, 12.19**
	 */
	public function test_the_list_shows_filters_and_searches_by_event_type() {
		$this->limitTo( Iterations::count( 100 ) )
			->forAll(
				Gen::vector(
					8,
					Gen::tuple(
						Gen::subset( self::TYPES ),
						Gen::elements( array( 'new', 'contacted', 'quoted' ) ),
						Gen::choose( 0, 5 )
					)
				),
				Gen::choose( 0, 8 ),
				Gen::elements( self::TYPES ),
				Gen::elements( array( 'exact', 'lower' ) )
			)
			->disableShrinking()
			->then(
				function ( array $specs, $count, $pick, $case ) {
					global $wpdb;

					foreach ( array( 'enquiries', 'dates', 'terms' ) as $key ) {
						$wpdb->query( 'DELETE FROM ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
					}

					$seeded = array();

					foreach ( array_slice( $specs, 0, $count ) as $i => $spec ) {
						$created = '2026-03-0' . ( 1 + $spec[2] ) . ' 10:00:00';
						$id      = EnquiryStore::create(
							array(
								// Names and emails that contain no type text,
								// so a search hit can only come from the type.
								'first_name'        => 'TEST_Person' . $i,
								'last_name'         => 'Q' . $i,
								'email'             => 'p' . $i . '@example.com',
								'status'            => $spec[1],
								'created_at'        => $created,
								'updated_at'        => $created,
								'status_changed_at' => $created,
								'source'            => 'manual:1',
							),
							array( array( 'start' => '2026-06-01', 'end' => '2026-06-01' ) ),
							array( 'event_type' => array_values( $spec[0] ) )
						);

						$this->assertIsInt( $id );
						$seeded[ $id ] = array(
							'types'  => array_values( $spec[0] ),
							'status' => $spec[1],
						);
					}

					$all = $this->list( array() );

					foreach ( $all['items'] as $item ) {
						$this->assertSame( $seeded[ $item['id'] ]['types'], array_values( $item['event_type'] ), 'Each row carries its types as stored.' );
					}

					$in_use = array();
					foreach ( $seeded as $row ) {
						$in_use = array_merge( $in_use, $row['types'] );
					}
					$in_use = array_values( array_unique( $in_use ) );
					sort( $in_use );
					$this->assertSame( $in_use, $all['event_types'], 'event_types is the distinct stored types, A to Z.' );

					$asked    = 'lower' === $case ? strtolower( $pick ) : $pick;
					$expected = array();
					foreach ( $seeded as $id => $row ) {
						if ( in_array( $pick, $row['types'], true ) ) {
							$expected[] = $id;
						}
					}
					sort( $expected );

					$filtered = $this->list( array( 'event_type' => $asked ) );
					$ids      = array_map( 'intval', array_column( $filtered['items'], 'id' ) );
					$sorted   = $ids;
					sort( $sorted );

					$this->assertSame( $expected, $sorted, 'The filter returns exactly the enquiries holding ' . $asked );

					$seen_old = false;
					foreach ( $filtered['items'] as $item ) {
						if ( 'new' === $item['status'] ) {
							$this->assertFalse( $seen_old, 'New enquiries stay first under the filter.' );
						} else {
							$seen_old = true;
						}
					}

					$searched = array_map( 'intval', array_column( $this->list( array( 's' => substr( $asked, 0, 4 ) ) )['items'], 'id' ) );

					foreach ( $expected as $id ) {
						$this->assertContains( $id, $searched, 'Search finds an enquiry by its type.' );
					}
				}
			);
	}

	private function list( array $params ) {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'per_page', 200 );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

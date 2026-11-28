<?php
/**
 * Property 44: new enquiries sit at the top of the "all" view.
 *
 * Feature: enquiry-data-layer, Property 44: For any population of enquiries and
 * any page size, walking every page of the "all" view through the real list
 * route returns each enquiry exactly once, every `new` enquiry before every
 * other, the `new` ones newest first; a single-status view and an explicitly
 * sorted view keep the plain `created_at` order; and `new_total` equals the
 * number of `new` enquiries stored.
 *
 * **Validates: Requirements 12.16, 12.17, 12.18**
 *
 * The expected order is computed by a plain `usort()` over the seeded
 * population, sharing no code with `EnquiryQuery`. Creation times are drawn from
 * a handful of values so ties are routine, which is what the `id` tie-break has
 * to settle for paging to stay stable.
 *
 * Works against real tables at its own prefix, like the other store tests,
 * because `Schema::install()` verifies each table through `SHOW TABLES`, which
 * cannot see the test case's temporary tables.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\Auth;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\Lifecycle;
use MarthrownEnquiryHub\RestEnquiries;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Generators;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class NewEnquiryPinPropertyTest
 */
class NewEnquiryPinPropertyTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehpin_';
	const ROUTE          = '/marthrown-enquiry-hub/v1/enquiries';
	const AT             = '2025-07-04 14:30:00';
	const POPULATION_MAX = 10;

	/**
	 * Creation days and times: few, so ties are common.
	 */
	const CREATED_OFFSETS = array( 0, 1, 2 );
	const CREATED_TIMES   = array( '09:30:00', '17:00:00' );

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

		require_once MEH_INCLUDES_DIR . 'class-log.php';
		require_once MEH_INCLUDES_DIR . 'class-clock.php';
		require_once MEH_INCLUDES_DIR . 'class-schema.php';
		require_once MEH_INCLUDES_DIR . 'class-enquiry-query.php';
		require_once MEH_INCLUDES_DIR . 'class-enquiry-store.php';
		require_once MEH_INCLUDES_DIR . 'class-history-recorder.php';
		require_once MEH_INCLUDES_DIR . 'class-lifecycle.php';
		require_once MEH_INCLUDES_DIR . 'class-auth.php';
		require_once MEH_INCLUDES_DIR . 'class-rest-enquiries.php';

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

		Clock::freeze( self::AT );
		wp_set_current_user( self::$user_id );

		$this->original_server = $wp_rest_server;
		$wp_rest_server        = new WP_REST_Server();

		RestEnquiries::init();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->assertTrue( Auth::rest_permission(), 'The calling user should be admitted by the route.' );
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
	 * Feature: enquiry-data-layer, Property 44: New enquiries are pinned to the
	 * top of the "all" view.
	 *
	 * **Validates: Requirements 12.16, 12.17, 12.18**
	 */
	public function test_new_enquiries_lead_the_all_view_and_page_cleanly() {
		// Shrinking off: shrinking a ten-row vector takes the cartesian product
		// of every row's alternatives and runs out of memory before it reports,
		// so a failure is reported exactly as generated instead.
		$this->limitTo( Iterations::count( 100 ) )
			->forAll(
				Gen::choose( 0, self::POPULATION_MAX ),
				Gen::vector( self::POPULATION_MAX, self::row() ),
				Gen::elements( array( 1, 2, 3, 4, 25 ) ),
				Gen::elements( array( 'unsorted', 'single-status', 'sorted' ) )
			)
			->disableShrinking()
			->then(
				function ( $size, array $rows, $per_page, $mode ) {
					$population = $this->seed( array_slice( $rows, 0, (int) $size ) );

					$query = array();

					if ( 'single-status' === $mode ) {
						$query['status'] = $population ? $population[0]['status'] : 'new';
					} elseif ( 'sorted' === $mode ) {
						$query['orderby'] = 'created_at';
						$query['order']   = 'desc';
					}

					$expected = self::reference_ids( $population, $query, 'unsorted' === $mode );
					$pages    = max( 1, (int) ceil( count( $expected ) / $per_page ) );
					$walked   = array();
					$context  = ' Case: ' . wp_json_encode( array( 'mode' => $mode, 'per_page' => $per_page, 'seeded' => count( $population ) ) );

					for ( $page = 1; $page <= $pages; $page++ ) {
						$response = $this->dispatch( $query, $per_page, $page );
						$this->assertSame( 200, $response->get_status(), 'The list route should answer 200.' . $context );
						$walked = array_merge( $walked, self::ids( $response ) );

						$this->assertSame(
							self::count_new( $population ),
							(int) $response->get_data()['new_total'],
							'`new_total` counts every stored `new` enquiry.' . $context
						);
					}

					$this->assertSame( $expected, $walked, 'Every page concatenated is the expected order.' . $context );
					$this->assertSame( count( $walked ), count( array_unique( $walked ) ), 'No enquiry appears on two pages.' . $context );

					if ( 'unsorted' === $mode ) {
						$by_id    = array_column( $population, 'status', 'id' );
						$seen_old = false;

						foreach ( $walked as $id ) {
							if ( 'new' === $by_id[ $id ] ) {
								$this->assertFalse( $seen_old, 'Every new enquiry precedes every other.' . $context );
							} else {
								$seen_old = true;
							}
						}
					}
				}
			);
	}

	/**
	 * One enquiry: when it was created and what status it holds.
	 *
	 * @return \Eris\Generator
	 */
	protected static function row() {
		return Gen::associative(
			array(
				'created_offset' => Gen::elements( self::CREATED_OFFSETS ),
				'created_time'   => Gen::elements( self::CREATED_TIMES ),
				// `new` listed twice so a population usually holds some of each.
				'status'         => Gen::elements( array_merge( array( 'new' ), array_values( Lifecycle::STATUSES ) ) ),
			)
		);
	}

	/**
	 * The expected order: `new` first when pinned, then `created_at`
	 * descending, ties by descending id.
	 *
	 * @param array $population Seeded rows.
	 * @param array $query      Supplied parameters.
	 * @param bool  $pinned     Whether the pin applies.
	 * @return int[]
	 */
	private static function reference_ids( array $population, array $query, $pinned ) {
		$matching = array();

		foreach ( $population as $row ) {
			if ( isset( $query['status'] ) && $row['status'] !== $query['status'] ) {
				continue;
			}

			$matching[] = $row;
		}

		usort(
			$matching,
			function ( array $left, array $right ) use ( $pinned ) {
				if ( $pinned && ( 'new' === $left['status'] ) !== ( 'new' === $right['status'] ) ) {
					return 'new' === $left['status'] ? -1 : 1;
				}

				if ( $left['created_at'] === $right['created_at'] ) {
					return $right['id'] - $left['id'];
				}

				return strcmp( $right['created_at'], $left['created_at'] );
			}
		);

		return array_map( 'intval', array_column( $matching, 'id' ) );
	}

	/**
	 * @param array $population Seeded rows.
	 * @return int
	 */
	private static function count_new( array $population ) {
		return count(
			array_filter(
				$population,
				function ( $row ) {
					return 'new' === $row['status'];
				}
			)
		);
	}

	/**
	 * @param array $query    Parameters.
	 * @param int   $per_page Page size.
	 * @param int   $page     Page number.
	 * @return \WP_REST_Response
	 */
	private function dispatch( array $query, $per_page, $page ) {
		$request = new WP_REST_Request( 'GET', self::ROUTE );

		foreach ( $query as $key => $value ) {
			$request->set_param( $key, (string) $value );
		}

		$request->set_param( 'per_page', (string) $per_page );
		$request->set_param( 'page', (string) $page );

		return rest_do_request( $request );
	}

	/**
	 * @param \WP_REST_Response $response Response.
	 * @return int[]
	 */
	private static function ids( $response ) {
		$ids = array();

		foreach ( (array) $response->get_data()['items'] as $item ) {
			$ids[] = (int) $item['id'];
		}

		return $ids;
	}

	/**
	 * Write the population and return it with each row's id.
	 *
	 * @param array $rows Generated rows.
	 * @return array
	 */
	private function seed( array $rows ) {
		global $wpdb;

		$wpdb->query( 'DELETE FROM ' . Schema::table( 'enquiries' ) ); // phpcs:ignore WordPress.DB

		$seeded = array();

		foreach ( $rows as $row ) {
			$created = Generators::date_at( $row['created_offset'] ) . ' ' . $row['created_time'];

			$inserted = $wpdb->insert(
				Schema::table( 'enquiries' ),
				array(
					'first_name'        => 'TEST_Ada',
					'last_name'         => 'Lovelace',
					'email'             => 'ada@example.com',
					'phone'             => '',
					'message'           => '',
					'status'            => $row['status'],
					'crm_sync_state'    => 'pending',
					'created_at'        => $created,
					'updated_at'        => $created,
					'status_changed_at' => $created,
					'source'            => 'webhook:fixture',
					'is_test'           => 1,
				)
			);

			$this->assertNotFalse( $inserted, 'Seeding an enquiry should succeed: ' . $wpdb->last_error );

			$row['id']         = (int) $wpdb->insert_id;
			$row['created_at'] = $created;
			$seeded[]          = $row;
		}

		return $seeded;
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

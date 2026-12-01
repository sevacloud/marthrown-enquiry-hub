<?php
/**
 * Property 58: the version 4 step adds the quoted price columns and nothing
 * else — every enquiry keeps every value it had.
 *
 * Each case builds a version 3 enquiries table (the four columns removed, as a
 * site upgrading from the previous release holds it), seeds enquiries into it,
 * runs the real `Schema::maybe_upgrade()`, and compares every row, column by
 * column, before and after. Then it runs the step again, which must change
 * nothing (Requirement 1.12).
 *
 * @package MarthrownEnquiryHub
 */

use Eris\TestTrait;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\QuotedPrice;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class QuotedPriceMigrationTest
 */
class QuotedPriceMigrationTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehqpm_';

	/**
	 * @var string
	 */
	private $original_prefix = '';

	public function set_up() {
		parent::set_up();

		global $wpdb;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->original_prefix = $wpdb->prefix;
		$wpdb->prefix          = $this->original_prefix . self::PREFIX_SEGMENT;

		Clock::freeze( '2026-11-30 09:00:00' );
	}

	public function tear_down() {
		global $wpdb;

		$this->drop_tables();
		delete_option( Schema::VERSION_OPTION );
		Clock::unfreeze();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 58: The quoted price migration
	 * drops nothing. For any number of enquiries (0 to 6) stored at schema
	 * version 3, upgrading records version 4, adds the four quoted price
	 * columns, leaves every existing column of every row exactly as it was,
	 * gives every enquiry no price and no "changed after booking" flag, and a
	 * second run of the step succeeds and changes nothing.
	 *
	 * **Validates: Requirements 25.4, 1.12**
	 */
	public function test_the_upgrade_adds_the_columns_and_keeps_every_value() {
		$this->limitTo( Iterations::count( 20 ) )
			->forAll( \Eris\Generators::choose( 0, 6 ) )
			->then( function ( $count ) {
				global $wpdb;

				$this->build_version_3( $count );

				$table  = Schema::table( 'enquiries' );
				$before = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB

				$this->assertTrue( Schema::maybe_upgrade(), 'The upgrade succeeds.' );
				$this->assertSame( 4, Schema::stored_version() );

				$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB

				foreach ( array_keys( QuotedPrice::COLUMNS ) as $column ) {
					$this->assertContains( $column, $columns );
				}

				$after = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB

				$this->assertCount( $count, $after, 'No enquiry is lost.' );

				foreach ( $before as $index => $row ) {
					foreach ( $row as $column => $value ) {
						$this->assertSame( $value, $after[ $index ][ $column ], sprintf( 'Row %d, %s is unchanged.', $index, $column ) );
					}

					$this->assertNull( $after[ $index ]['quoted_price_pence'] );
					$this->assertSame( '0', (string) $after[ $index ]['quote_changed_after_booking'] );
				}

				// Idempotent: the columns are there, so nothing more is done.
				$this->assertTrue( QuotedPrice::migrate() );
				$this->assertSame( $after, $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) ); // phpcs:ignore WordPress.DB
			} );
	}

	/**
	 * A site with no enquiries table yet is not a failure: the install pass
	 * after the steps creates it with the columns.
	 *
	 * @return void
	 */
	public function test_a_missing_table_is_nothing_to_migrate() {
		$this->drop_tables();

		$this->assertTrue( QuotedPrice::migrate() );
	}

	/**
	 * A version 3 schema holding `$count` enquiries.
	 *
	 * @param int $count Enquiries to seed.
	 * @return void
	 */
	private function build_version_3( $count ) {
		global $wpdb;

		$this->drop_tables();
		$this->assertTrue( Schema::install() );

		$table = Schema::table( 'enquiries' );

		foreach ( array_keys( QuotedPrice::COLUMNS ) as $column ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN {$column}" ); // phpcs:ignore WordPress.DB
		}

		for ( $i = 1; $i <= $count; $i++ ) {
			$id = EnquiryStore::create(
				array(
					'first_name'        => 'TEST_Guest' . $i,
					'last_name'         => 'Number ' . $i,
					'email'             => 'guest' . $i . '@example.com',
					'phone'             => 0 === $i % 2 ? '0114 496 000' . $i : '',
					'total_guests'      => 0 === $i % 3 ? null : 10 * $i,
					'message'           => 'Enquiry ' . $i,
					'status'            => 1 === $i % 2 ? 'new' : 'converted',
					'booking_id'        => 1 === $i % 2 ? null : 500 + $i,
					'created_at'        => '2026-11-0' . $i . ' 10:00:00',
					'updated_at'        => '2026-11-0' . $i . ' 11:00:00',
					'status_changed_at' => '2026-11-0' . $i . ' 12:00:00',
					'source'            => 'webhook:fixture',
				),
				array( '2027-06-1' . $i ),
				array(),
				array( 'raw' => $i )
			);

			$this->assertIsInt( $id );
		}

		update_option( Schema::VERSION_OPTION, 3, false );
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

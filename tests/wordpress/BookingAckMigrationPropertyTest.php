<?php
/**
 * Property 47: the acknowledgement migration marks existing bookings, is
 * idempotent and drops nothing.
 *
 * Feature: enquiry-data-layer, Property 47: For any set of existing WPBS
 * bookings and any existing enquiry data, upgrading from schema version 2
 * records version 3, creates `meh_booking_ack` holding exactly one system
 * acknowledgement per existing booking, and leaves every other table and every
 * row in it unchanged; running the step again — directly, or through a second
 * upgrade — changes nothing; and a booking made afterwards is unacknowledged.
 *
 * **Validates: Requirements 20.1, 20.2**
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\BookingAck;
use MarthrownEnquiryHub\Clock;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeWpbs;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class BookingAckMigrationPropertyTest
 */
class BookingAckMigrationPropertyTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehackm_';

	/**
	 * @var string
	 */
	private $original_prefix = '';

	/**
	 * @var FakeWpbs
	 */
	private $wpbs;

	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		require_once MEH_INCLUDES_DIR . 'class-log.php';
		require_once MEH_INCLUDES_DIR . 'class-clock.php';
		require_once MEH_INCLUDES_DIR . 'class-schema.php';
		require_once MEH_INCLUDES_DIR . 'class-booking-ack.php';
		require_once MEH_INCLUDES_DIR . 'class-source-wpbs.php';
	}

	public function set_up() {
		parent::set_up();

		global $wpdb;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->original_prefix = $wpdb->prefix;
		$wpdb->prefix          = $this->original_prefix . self::PREFIX_SEGMENT;

		$this->drop_tables();
	}

	public function tear_down() {
		global $wpdb;

		FakeWpbs::uninstall();
		Clock::unfreeze();
		delete_option( BookingAck::BASELINE_OPTION );
		delete_option( Schema::VERSION_OPTION );
		$this->drop_tables();

		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 47: The acknowledgement migration
	 * marks existing bookings, is idempotent and drops nothing.
	 *
	 * **Validates: Requirements 20.1, 20.2**
	 */
	public function test_upgrade_marks_existing_bookings_once_and_drops_nothing() {
		$this->limitTo( Iterations::count( 100 ) )
			->forAll(
				Gen::choose( 0, 12 ),
				Gen::choose( 0, 5 ),
				Gen::elements( array( 'upgrade', 'fresh' ) )
			)
			->then(
				function ( $booking_count, $enquiry_count, $path ) {
					global $wpdb;

					$this->drop_tables();
					delete_option( BookingAck::BASELINE_OPTION );
					Clock::freeze( '2026-04-01 12:00:00' );

					$this->wpbs = FakeWpbs::install();
					$ids        = array();

					for ( $i = 0; $i < $booking_count; $i++ ) {
						$ids[] = (int) $this->wpbs->insert_booking(
							array(
								'calendar_id'  => 1 + ( $i % 2 ),
								'status'       => 0 === $i % 3 ? 'trash' : 'accepted',
								'date_created' => '2026-03-0' . ( 1 + ( $i % 9 ) ) . ' 10:00:00',
							)
						);
					}

					if ( 'upgrade' === $path ) {
						// The version 2 schema: every table but the new one.
						$this->assertTrue( Schema::install() );
						$wpdb->query( 'DROP TABLE IF EXISTS ' . BookingAck::table() ); // phpcs:ignore WordPress.DB
						update_option( Schema::VERSION_OPTION, 2 );
						$this->seed_enquiries( $enquiry_count );
					} else {
						delete_option( Schema::VERSION_OPTION );
					}

					$before = $this->snapshot_other_tables();

					$this->assertTrue( Schema::maybe_upgrade(), 'The upgrade succeeds.' );
					$this->assertSame( Schema::CURRENT_VERSION, Schema::stored_version(), 'The current version (3 or later) is recorded.' );

					$rows = $this->ack_rows();
					sort( $ids );

					$this->assertSame( $ids, array_map( 'intval', array_column( $rows, 'booking_id' ) ), 'One acknowledgement per existing booking.' );

					foreach ( $rows as $row ) {
						$this->assertSame( 0, (int) $row['acknowledged_by'], 'Marked by the system.' );
					}

					if ( 'upgrade' === $path ) {
						$this->assertSame( $before, $this->snapshot_other_tables(), 'No other table or row changed.' );
					}

					// From here both paths hold the full schema; a rerun must
					// leave it exactly as it is now.
					$before = $this->snapshot_other_tables();

					$this->assertSame( '2026-04-01 12:00:00', BookingAck::baseline(), 'The baseline is the upgrade moment.' );

					// Idempotent: run the step again later, and the upgrade again.
					Clock::freeze( '2026-04-02 08:00:00' );
					$this->assertTrue( BookingAck::migrate() );
					update_option( Schema::VERSION_OPTION, 2 );
					$this->assertTrue( Schema::maybe_upgrade() );

					$this->assertSame( $rows, $this->ack_rows(), 'A second run changes no acknowledgement.' );
					$this->assertSame( $before, $this->snapshot_other_tables(), 'A second run changes no other row.' );
					$this->assertSame( '2026-04-01 12:00:00', BookingAck::baseline(), 'The baseline is kept.' );

					foreach ( Schema::tables() as $table ) {
						$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), 'Every table still exists: ' . $table );
					}

					// A booking made after the upgrade is new.
					$later = (int) $this->wpbs->insert_booking( array( 'calendar_id' => 1, 'status' => 'accepted', 'date_created' => '2026-04-03 09:00:00' ) );
					$found = BookingAck::find_many( array( $later ) );
					$this->assertArrayNotHasKey( $later, $found, 'A later booking has no acknowledgement.' );

					$annotated = BookingAck::annotate( array( array( 'id' => $later, 'status' => 'accepted', 'created_at' => '2026-04-03 09:00:00' ) ) );
					$this->assertFalse( $annotated[0]['acknowledged'], 'A later booking shows as new.' );
				}
			);
	}

	/**
	 * WPBS absent during the upgrade: the step still succeeds, and the baseline
	 * keeps every older booking from showing as new.
	 */
	public function test_upgrade_without_wpbs_relies_on_the_baseline() {
		Clock::freeze( '2026-04-01 12:00:00' );

		$this->assertTrue( Schema::install() );
		update_option( Schema::VERSION_OPTION, 2 );

		FakeWpbs::uninstall();

		$this->assertTrue( Schema::maybe_upgrade() );
		$this->assertSame( Schema::CURRENT_VERSION, Schema::stored_version() );
		$this->assertSame( array(), $this->ack_rows() );

		$rows = BookingAck::annotate(
			array(
				array( 'id' => 1, 'status' => 'accepted', 'created_at' => '2026-03-31 23:59:59' ),
				array( 'id' => 2, 'status' => 'accepted', 'created_at' => '2026-04-01 12:00:01' ),
			)
		);

		$this->assertTrue( $rows[0]['acknowledged'], 'Made before the upgrade: not new.' );
		$this->assertFalse( $rows[1]['acknowledged'], 'Made after the upgrade: new.' );
	}

	/**
	 * @return array[]
	 */
	private function ack_rows() {
		global $wpdb;

		return (array) $wpdb->get_results( 'SELECT booking_id, acknowledged_at, acknowledged_by FROM ' . BookingAck::table() . ' ORDER BY booking_id', ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Every row of every table except the acknowledgement one.
	 *
	 * @return array
	 */
	private function snapshot_other_tables() {
		global $wpdb;

		$snapshot = array();

		foreach ( Schema::tables() as $key => $table ) {
			if ( BookingAck::TABLE_KEY === $key ) {
				continue;
			}

			$exists           = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			$snapshot[ $key ] = $exists ? $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) : 'absent'; // phpcs:ignore WordPress.DB
		}

		return $snapshot;
	}

	/**
	 * @param int $count Enquiries to write.
	 */
	private function seed_enquiries( $count ) {
		global $wpdb;

		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				Schema::table( 'enquiries' ),
				array(
					'first_name' => 'TEST_Enquirer' . $i,
					'email'      => 'e' . $i . '@example.com',
					'status'     => 'new',
					'created_at' => '2026-02-01 10:00:00',
				)
			);
			$wpdb->insert(
				Schema::table( 'dates' ),
				array(
					'enquiry_id' => (int) $wpdb->insert_id,
					'start_date' => '2026-06-01',
					'end_date'   => '2026-06-02',
				)
			);
		}
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

<?php
/**
 * Booking acknowledgement: which WPBS bookings a staff member has looked at.
 *
 * WP Booking System auto-accepts accommodation bookings, so its own Pending
 * status cannot tell the team what is new. This class keeps that one extra fact
 * — "someone has seen this booking" — in the plugin's own table,
 * `{prefix}meh_booking_ack`, one row per acknowledged booking
 * (Requirement 20).
 *
 * Rules this class keeps:
 *
 * - **Nothing is written to WPBS.** Bookings are only ever read, through
 *   `wpbs_get_bookings()`. The acknowledgement lives here alone.
 * - **Only new bookings show as new.** The schema step that creates the table
 *   marks every booking that already exists as acknowledged, and records the
 *   moment it did so as a baseline. A booking created before that baseline counts
 *   as acknowledged even without a row — the safety net for a site where WPBS was
 *   not loaded when the step ran (Requirement 20.2).
 * - **Trashed bookings are never new** (Requirement 20.6).
 * - **Acknowledging is idempotent.** The booking id is unique, the insert is
 *   `INSERT IGNORE`, and a repeat answers with the first acknowledgement's time
 *   and user rather than overwriting them (Requirement 20.4).
 *
 * @package MarthrownEnquiryHub
 */

namespace MarthrownEnquiryHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class BookingAck
 */
class BookingAck {

	/**
	 * Schema table key.
	 */
	const TABLE_KEY = 'booking_ack';

	/**
	 * Option holding the moment existing bookings were marked acknowledged.
	 */
	const BASELINE_OPTION = 'meh_booking_ack_baseline';

	/**
	 * How many bookings one seeding read asks WPBS for.
	 */
	const SEED_PAGE = 500;

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( self::TABLE_KEY );
	}

	/**
	 * Schema step for version 3: create the table and mark every existing
	 * booking acknowledged.
	 *
	 * Runs inside `Schema::maybe_upgrade()`, before that method's own install
	 * pass, so it installs the tables itself first; `install()` is `dbDelta()`
	 * and leaves every existing table and row alone. Also called on a fresh
	 * install, where a site may already hold bookings made before the plugin
	 * arrived.
	 *
	 * Idempotent: the baseline is only recorded once, and seeding is
	 * `INSERT IGNORE`, so a second run changes nothing that the first wrote. It
	 * drops nothing and alters no existing table.
	 *
	 * @return bool
	 */
	public static function migrate() {
		if ( ! Schema::install() ) {
			return false;
		}

		if ( '' === self::baseline() ) {
			update_option( self::BASELINE_OPTION, self::now(), false );
		}

		return self::seed_existing();
	}

	/**
	 * The baseline moment, or an empty string before the table was set up.
	 *
	 * @return string MySQL datetime in the site timezone.
	 */
	public static function baseline() {
		return (string) get_option( self::BASELINE_OPTION, '' );
	}

	/**
	 * Mark every booking WPBS holds as acknowledged by the system (user 0).
	 *
	 * Reads page by page through `wpbs_get_bookings()` and stops on an empty page
	 * or on a page that adds no id not already seen, so a WPBS that ignores the
	 * offset cannot loop it forever. WPBS being absent is not a failure: the
	 * baseline already covers every booking made before now.
	 *
	 * @return bool False only when a database write failed.
	 */
	public static function seed_existing() {
		if ( ! function_exists( 'wpbs_get_bookings' ) ) {
			return true;
		}

		$seen   = array();
		$offset = 0;

		while ( true ) {
			$page = wpbs_get_bookings(
				array(
					'number'  => self::SEED_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);

			$added = 0;

			foreach ( (array) $page as $booking ) {
				$id = is_object( $booking ) && method_exists( $booking, 'get' ) ? (int) $booking->get( 'id' ) : 0;

				if ( $id <= 0 || isset( $seen[ $id ] ) ) {
					continue;
				}

				$seen[ $id ] = true;
				++$added;

				if ( false === self::insert( $id, 0 ) ) {
					return false;
				}
			}

			if ( 0 === $added || count( (array) $page ) < self::SEED_PAGE ) {
				break;
			}

			$offset += self::SEED_PAGE;
		}

		return true;
	}

	/**
	 * Acknowledge one booking. Idempotent.
	 *
	 * @param int $booking_id WPBS booking id.
	 * @param int $user_id    Acknowledging user, 0 for the system.
	 * @return array{booking_id:int,acknowledged_at:string,acknowledged_by:int}|false
	 */
	public static function acknowledge( $booking_id, $user_id ) {
		$booking_id = (int) $booking_id;

		if ( $booking_id <= 0 ) {
			return false;
		}

		if ( false === self::insert( $booking_id, (int) $user_id ) ) {
			return false;
		}

		$found = self::find_many( array( $booking_id ) );

		return isset( $found[ $booking_id ] ) ? $found[ $booking_id ] : false;
	}

	/**
	 * Acknowledgement rows for a set of bookings, keyed by booking id.
	 *
	 * One query however many ids, so annotating a list costs one read.
	 *
	 * @param int[] $booking_ids Booking ids.
	 * @return array<int,array{booking_id:int,acknowledged_at:string,acknowledged_by:int}>
	 */
	public static function find_many( array $booking_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $booking_ids ) ) ) );

		if ( ! $ids ) {
			return array();
		}

		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT booking_id, acknowledged_at, acknowledged_by FROM {$table} WHERE booking_id IN ({$placeholders})", $ids ), ARRAY_A );

		$found = array();

		foreach ( (array) $rows as $row ) {
			$id = (int) $row['booking_id'];

			$found[ $id ] = array(
				'booking_id'      => $id,
				'acknowledged_at' => (string) $row['acknowledged_at'],
				'acknowledged_by' => (int) $row['acknowledged_by'],
			);
		}

		return $found;
	}

	/**
	 * Add `acknowledged` and `acknowledged_at` to normalised booking rows.
	 *
	 * A row is acknowledged when it has an acknowledgement row, when it is in
	 * the trash, or when it was created on or before the baseline. Only the
	 * first carries an `acknowledged_at`.
	 *
	 * @param array[] $rows Rows from `SourceWpbs::normalize()`.
	 * @return array[]
	 */
	public static function annotate( array $rows ) {
		$found    = self::find_many( array_column( $rows, 'id' ) );
		$baseline = self::baseline();

		foreach ( $rows as $index => $row ) {
			$id      = isset( $row['id'] ) ? (int) $row['id'] : 0;
			$created = isset( $row['created_at'] ) ? (string) $row['created_at'] : '';

			$acknowledged = isset( $found[ $id ] )
				|| ( isset( $row['status'] ) && 'trash' === $row['status'] )
				|| ( '' !== $baseline && '' !== $created && $created <= $baseline );

			$rows[ $index ]['acknowledged']    = $acknowledged;
			$rows[ $index ]['acknowledged_at'] = isset( $found[ $id ] ) ? $found[ $id ]['acknowledged_at'] : null;
		}

		return $rows;
	}

	/**
	 * Put unacknowledged rows first, newest created first, and leave the rest
	 * in the order they came in (Requirement 20.5).
	 *
	 * A partition rather than one `usort()`, because `usort()` is not stable
	 * before PHP 8 and "the existing order" for acknowledged rows has to survive
	 * exactly on PHP 7.4.
	 *
	 * @param array[] $rows Annotated rows.
	 * @return array[]
	 */
	public static function order( array $rows ) {
		$waiting = array();
		$seen    = array();

		foreach ( $rows as $row ) {
			if ( empty( $row['acknowledged'] ) ) {
				$waiting[] = $row;
			} else {
				$seen[] = $row;
			}
		}

		usort(
			$waiting,
			function ( $left, $right ) {
				$by_created = strcmp( (string) $right['created_at'], (string) $left['created_at'] );

				return 0 !== $by_created ? $by_created : ( (int) $right['id'] - (int) $left['id'] );
			}
		);

		return array_merge( $waiting, $seen );
	}

	/**
	 * Write one acknowledgement row unless the booking already has one.
	 *
	 * @param int $booking_id Booking id.
	 * @param int $user_id    User id, 0 for the system.
	 * @return int|false Rows inserted (0 or 1), or false on a database error.
	 */
	protected static function insert( $booking_id, $user_id ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (booking_id, acknowledged_at, acknowledged_by) VALUES (%d, %s, %d)", (int) $booking_id, self::now(), max( 0, (int) $user_id ) ) );
	}

	/**
	 * The current moment as a MySQL datetime in the site timezone.
	 *
	 * Through `Clock` when it is loaded, so tests can freeze it; a schema step
	 * can run from an entry point that has not loaded it, hence the fallback.
	 *
	 * @return string
	 */
	protected static function now() {
		return class_exists( __NAMESPACE__ . '\\Clock' ) ? Clock::mysql() : current_time( 'mysql' );
	}
}

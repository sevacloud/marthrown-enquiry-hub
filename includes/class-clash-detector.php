<?php
/**
 * Date clash warnings for event enquiries (Requirement 21).
 *
 * When staff look at an enquiry they should see straight away whether its dates
 * clash with something else: a WPBS booking on one of the calendars an event
 * would take over, or another enquiry still being worked on. This class only
 * *warns*. It never blocks an action, and it writes nothing anywhere — WPBS is
 * read through `wpbs_get_bookings()`, enquiries through the Enquiry Store's own
 * tables.
 *
 * The decision itself lives in `match()`, which reads no database and calls no
 * WordPress function, so the whole rule — inclusive overlap, which statuses
 * count, what is left out — is checked in the `pure` suite. `for_enquiries()`
 * only gathers its inputs: one bookings read and one enquiry query per call,
 * however many enquiries it is asked about, so the list route can afford a
 * `has_clash` flag on every row.
 *
 * Known limit: a calendar's synced "unavailable" days (iCal imports, say) are
 * stored by WPBS as bookings or events too, and any that come back from
 * `wpbs_get_bookings()` with a pending or accepted status on a checked calendar
 * show here as clashes. That is the safe direction for a warning to err in.
 *
 * @package MarthrownEnquiryHub
 */

namespace MarthrownEnquiryHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ClashDetector
 */
class ClashDetector {

	/**
	 * Option holding the calendar ids checked for clashes.
	 */
	const OPTION = 'meh_clash_calendars';

	/**
	 * Booking statuses that clash. Trash never does.
	 */
	const BOOKING_STATUSES = array( 'pending', 'accepted' );

	/**
	 * Enquiry statuses that clash: the ones still being worked on.
	 */
	const ENQUIRY_STATUSES = array( 'new', 'contacted', 'quoted' );

	/**
	 * Calendar names checked by default, matched case-insensitively from the
	 * start of the name, so "Top Site (Festival)" still counts.
	 */
	const DEFAULT_NAMES = array( 'full site', 'top site' );

	/**
	 * Most bookings one read asks WPBS for.
	 */
	const FETCH_CAP = 500;

	/**
	 * Whether two day ranges overlap, counting both end days.
	 *
	 * A booking that starts on the day another ends is a clash: on a site hire
	 * the last day is a day the site is in use (Requirement 21.3).
	 *
	 * @param string $a_start `Y-m-d`.
	 * @param string $a_end   `Y-m-d`, or '' for a single day.
	 * @param string $b_start `Y-m-d`.
	 * @param string $b_end   `Y-m-d`, or '' for a single day.
	 * @return bool
	 */
	public static function overlaps( $a_start, $a_end, $b_start, $b_end ) {
		$a_start = (string) $a_start;
		$b_start = (string) $b_start;
		$a_end   = '' !== (string) $a_end ? (string) $a_end : $a_start;
		$b_end   = '' !== (string) $b_end ? (string) $b_end : $b_start;

		if ( '' === $a_start || '' === $b_start ) {
			return false;
		}

		return $a_start <= $b_end && $b_start <= $a_end;
	}

	/**
	 * Every clash for one enquiry. Pure.
	 *
	 * @param array $enquiry      `id`, `booking_id`, `date_ranges` (`start`, `end`).
	 * @param array $bookings     Rows with `id`, `calendar_id`, `calendar`, `status`,
	 *                            `start_date`, `end_date` and optionally `view_url`.
	 * @param array $others       Enquiries with `id`, `status`, `first_name`,
	 *                            `last_name`, `date_ranges`.
	 * @param int[] $calendar_ids Calendars checked for clashes.
	 * @return array[] Clashes, bookings first, each once per candidate range it hits.
	 */
	public static function match( array $enquiry, array $bookings, array $others, array $calendar_ids ) {
		$self_id    = isset( $enquiry['id'] ) ? (int) $enquiry['id'] : 0;
		$own_book   = isset( $enquiry['booking_id'] ) ? (int) $enquiry['booking_id'] : 0;
		$ranges     = isset( $enquiry['date_ranges'] ) && is_array( $enquiry['date_ranges'] ) ? array_values( $enquiry['date_ranges'] ) : array();
		$calendars  = array_map( 'intval', $calendar_ids );
		$clashes    = array();

		foreach ( $ranges as $rank => $range ) {
			$start = isset( $range['start'] ) ? (string) $range['start'] : '';
			$end   = isset( $range['end'] ) ? (string) $range['end'] : '';

			foreach ( $bookings as $booking ) {
				$booking_id = isset( $booking['id'] ) ? (int) $booking['id'] : 0;

				if ( $own_book > 0 && $booking_id === $own_book ) {
					continue;
				}

				if ( ! in_array( (int) ( isset( $booking['calendar_id'] ) ? $booking['calendar_id'] : 0 ), $calendars, true ) ) {
					continue;
				}

				if ( ! in_array( isset( $booking['status'] ) ? (string) $booking['status'] : '', self::BOOKING_STATUSES, true ) ) {
					continue;
				}

				if ( ! self::overlaps( $start, $end, (string) $booking['start_date'], (string) $booking['end_date'] ) ) {
					continue;
				}

				$clashes[] = array(
					'type'       => 'booking',
					'id'         => $booking_id,
					'rank'       => (int) $rank,
					'start_date' => (string) $booking['start_date'],
					'end_date'   => (string) $booking['end_date'],
					'status'     => (string) $booking['status'],
					'calendar'   => isset( $booking['calendar'] ) ? (string) $booking['calendar'] : '',
					'name'       => isset( $booking['guest'] ) ? (string) $booking['guest'] : '',
					'url'        => isset( $booking['view_url'] ) ? (string) $booking['view_url'] : '',
				);
			}
		}

		foreach ( $ranges as $rank => $range ) {
			$start = isset( $range['start'] ) ? (string) $range['start'] : '';
			$end   = isset( $range['end'] ) ? (string) $range['end'] : '';

			foreach ( $others as $other ) {
				$other_id = isset( $other['id'] ) ? (int) $other['id'] : 0;

				if ( $other_id === $self_id ) {
					continue;
				}

				if ( ! in_array( isset( $other['status'] ) ? (string) $other['status'] : '', self::ENQUIRY_STATUSES, true ) ) {
					continue;
				}

				$other_ranges = isset( $other['date_ranges'] ) && is_array( $other['date_ranges'] ) ? $other['date_ranges'] : array();

				foreach ( $other_ranges as $other_range ) {
					$o_start = isset( $other_range['start'] ) ? (string) $other_range['start'] : '';
					$o_end   = isset( $other_range['end'] ) ? (string) $other_range['end'] : '';

					if ( ! self::overlaps( $start, $end, $o_start, $o_end ) ) {
						continue;
					}

					$clashes[] = array(
						'type'       => 'enquiry',
						'id'         => $other_id,
						'rank'       => (int) $rank,
						'start_date' => $o_start,
						'end_date'   => '' !== $o_end ? $o_end : $o_start,
						'status'     => (string) $other['status'],
						'calendar'   => '',
						'name'       => trim( ( isset( $other['first_name'] ) ? $other['first_name'] : '' ) . ' ' . ( isset( $other['last_name'] ) ? $other['last_name'] : '' ) ),
						'url'        => '',
					);

					// One entry per other enquiry per candidate range is
					// enough to say "this clashes"; its other ranges would
					// repeat the same warning.
					break;
				}
			}
		}

		return $clashes;
	}

	/**
	 * Clashes for a set of hydrated enquiries, keyed by enquiry id.
	 *
	 * One WPBS read and one enquiry query in all.
	 *
	 * @param array[] $enquiries Hydrated enquiries.
	 * @return array<int,array[]>
	 */
	public static function for_enquiries( array $enquiries ) {
		$result = array();
		$window = self::window( $enquiries );

		foreach ( $enquiries as $enquiry ) {
			$result[ isset( $enquiry['id'] ) ? (int) $enquiry['id'] : 0 ] = array();
		}

		if ( null === $window ) {
			return $result;
		}

		$calendar_ids = self::calendar_ids();
		$bookings     = self::bookings( $calendar_ids );
		$others       = self::active_enquiries( $window[0], $window[1] );

		foreach ( $enquiries as $enquiry ) {
			$id            = isset( $enquiry['id'] ) ? (int) $enquiry['id'] : 0;
			$result[ $id ] = self::match( $enquiry, $bookings, $others, $calendar_ids );
		}

		return $result;
	}

	/**
	 * The calendars checked for clashes.
	 *
	 * The saved setting when there is one; otherwise every calendar whose name
	 * starts with "Full Site" or "Top Site" (Requirement 21.1).
	 *
	 * @return int[]
	 */
	public static function calendar_ids() {
		$saved = get_option( self::OPTION, false );

		if ( is_array( $saved ) ) {
			return array_values( array_filter( array_map( 'intval', $saved ) ) );
		}

		return self::default_calendar_ids( self::calendar_names() );
	}

	/**
	 * The default calendars from a name map. Pure.
	 *
	 * @param array<int,string> $names Calendar id => name.
	 * @return int[]
	 */
	public static function default_calendar_ids( array $names ) {
		$ids = array();

		foreach ( $names as $id => $name ) {
			$normalised = strtolower( trim( preg_replace( '/\s+/', ' ', (string) $name ) ) );

			foreach ( self::DEFAULT_NAMES as $prefix ) {
				if ( 0 === strpos( $normalised, $prefix ) ) {
					$ids[] = (int) $id;
					break;
				}
			}
		}

		return $ids;
	}

	/**
	 * Calendar id => name, or nothing when WPBS is absent.
	 *
	 * @return array<int,string>
	 */
	public static function calendar_names() {
		if ( ! class_exists( __NAMESPACE__ . '\\SourceWpbs' ) || ! SourceWpbs::available() ) {
			return array();
		}

		return SourceWpbs::calendar_names();
	}

	/**
	 * Sanitise the setting: a list of calendar ids.
	 *
	 * @param mixed $value Submitted value.
	 * @return int[]
	 */
	public static function sanitize( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) );
	}

	/**
	 * Bookings on the checked calendars, normalised.
	 *
	 * @param int[] $calendar_ids Calendars checked.
	 * @return array[]
	 */
	protected static function bookings( array $calendar_ids ) {
		if ( ! $calendar_ids || ! function_exists( 'wpbs_get_bookings' ) || ! class_exists( __NAMESPACE__ . '\\SourceWpbs' ) ) {
			return array();
		}

		$raw = wpbs_get_bookings(
			array(
				'number'       => self::FETCH_CAP,
				'offset'       => 0,
				'orderby'      => 'start_date',
				'order'        => 'DESC',
				'custom_query' => ' AND calendar_id IN (' . implode( ',', array_map( 'intval', $calendar_ids ) ) . ')',
			)
		);

		$names = self::calendar_names();
		$rows  = array();

		foreach ( (array) $raw as $booking ) {
			if ( is_object( $booking ) && method_exists( $booking, 'get' ) ) {
				$rows[] = SourceWpbs::normalize( $booking, $names );
			}
		}

		return $rows;
	}

	/**
	 * Enquiries still being worked on with a candidate range touching a window.
	 *
	 * @param string $from `Y-m-d`.
	 * @param string $to   `Y-m-d`.
	 * @return array[] `id`, `status`, `first_name`, `last_name`, `date_ranges`.
	 */
	protected static function active_enquiries( $from, $to ) {
		global $wpdb;

		$enquiries = Schema::table( 'enquiries' );
		$dates     = Schema::table( 'dates' );
		$statuses  = self::ENQUIRY_STATUSES;
		$holders   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.status, e.first_name, e.last_name, d.start_date, d.end_date FROM {$enquiries} e INNER JOIN {$dates} d ON d.enquiry_id = e.id WHERE e.status IN ({$holders}) AND d.end_date >= %s AND d.start_date <= %s ORDER BY e.id ASC, d.position ASC, d.id ASC", array_merge( $statuses, array( $from, $to ) ) ), ARRAY_A );

		$found = array();

		foreach ( (array) $rows as $row ) {
			$id = (int) $row['id'];

			if ( ! isset( $found[ $id ] ) ) {
				$found[ $id ] = array(
					'id'          => $id,
					'status'      => (string) $row['status'],
					'first_name'  => (string) $row['first_name'],
					'last_name'   => (string) $row['last_name'],
					'date_ranges' => array(),
				);
			}

			$found[ $id ]['date_ranges'][] = array(
				'start' => (string) $row['start_date'],
				'end'   => (string) $row['end_date'],
			);
		}

		return array_values( $found );
	}

	/**
	 * The span covering every candidate range of a set of enquiries.
	 *
	 * @param array[] $enquiries Hydrated enquiries.
	 * @return string[]|null `[ from, to ]`, or null when there are no ranges.
	 */
	protected static function window( array $enquiries ) {
		$from = '';
		$to   = '';

		foreach ( $enquiries as $enquiry ) {
			foreach ( isset( $enquiry['date_ranges'] ) ? (array) $enquiry['date_ranges'] : array() as $range ) {
				$start = isset( $range['start'] ) ? (string) $range['start'] : '';
				$end   = isset( $range['end'] ) && '' !== (string) $range['end'] ? (string) $range['end'] : $start;

				if ( '' === $start ) {
					continue;
				}

				$from = '' === $from || $start < $from ? $start : $from;
				$to   = '' === $to || $end > $to ? $end : $to;
			}
		}

		return '' === $from ? null : array( $from, $to );
	}
}

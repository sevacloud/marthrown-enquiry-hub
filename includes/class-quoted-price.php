<?php
/**
 * Quoted Price: the price staff quoted for an enquiry, kept as a note.
 *
 * The plan said, on 28 Nov 2026, that the hub stores no price or payment data.
 * On 1 Dec that changed in one small way (Requirement 25): staff may record the
 * price they quoted, so that whoever finishes the booking in WP Booking System
 * does not have to dig back through emails to find what was agreed. It is a
 * note, not a payment record. Taking payment, deposits and refunds stay in
 * WPBS, done by hand.
 *
 * What this class guarantees, and how:
 *
 * - **Staff only.** Nothing on the intake path can reach it. The webhook and
 *   the manual creation route share `EnquiryCreator`, and the store's create
 *   writes only the columns it lists, none of them a price. The price is set
 *   here, by `RestEnquiries`, after a staff member's create or edit has
 *   succeeded (Requirements 25.1, 25.2).
 * - **Whole pence.** The amount is an integer number of pence, so £1,250.00 is
 *   125000 and no floating-point value is ever stored or compared
 *   (Requirement 25.4).
 * - **One parser, no WordPress.** `parse()` and `format()` are pure, so the
 *   rules are property-tested without a database (Requirement 25.3).
 * - **Every change in the trail.** `set()` appends one `quoted_price` history
 *   entry for every change, and none for a submission that changes nothing
 *   (Requirement 25.5).
 * - **Read, not copied, onto the booking.** A converted enquiry's booking shows
 *   the enquiry's current price, looked up by `booking_id` on every read, and
 *   says when it changed after the booking was made (Requirements 25.8, 25.9).
 *   Nothing is ever written to WPBS.
 *
 * @package MarthrownEnquiryHub
 */

namespace MarthrownEnquiryHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class QuotedPrice
 */
class QuotedPrice {

	/**
	 * The request and response field holding the price in pounds.
	 */
	const FIELD = 'quoted_price';

	/**
	 * The highest quote accepted, in pence: £999,999.99.
	 *
	 * Far above any event the site hosts, and low enough that a slip of the
	 * keyboard (an extra two zeros) is caught rather than stored.
	 */
	const MAX_PENCE = 99999999;

	/**
	 * The history entry type every change appends (Requirement 25.5).
	 */
	const HISTORY_TYPE = 'quoted_price';

	/**
	 * Error codes, one per rule, each with a plain-English message.
	 */
	const ERROR_FORMAT    = 'quoted_price_format';
	const ERROR_NEGATIVE  = 'quoted_price_negative';
	const ERROR_DECIMALS  = 'quoted_price_decimals';
	const ERROR_TOO_LARGE = 'quoted_price_too_large';
	const ERROR_ZERO      = 'quoted_price_zero';

	/**
	 * What each error code tells the person who typed the price.
	 *
	 * @var array<string,string>
	 */
	const MESSAGES = array(
		self::ERROR_FORMAT    => 'Enter the quoted price in pounds, using numbers only, such as 1250 or 1250.50.',
		self::ERROR_NEGATIVE  => 'The quoted price can\'t be less than zero.',
		self::ERROR_DECIMALS  => 'The quoted price can have no more than two numbers after the decimal point.',
		self::ERROR_TOO_LARGE => 'The quoted price must be £999,999.99 or less.',
		self::ERROR_ZERO      => 'Enter a price above £0, or leave the box empty if there is no quote yet.',
	);

	/**
	 * The enquiry columns this class owns (Requirement 25.4).
	 *
	 * `quote_changed_after_booking` is set once the price changes while the
	 * enquiry has a booking, and is never cleared: it records that the booking
	 * was made at one price and the quote has moved since.
	 *
	 * @var array<string,string> Column => definition, for the version 4 step.
	 */
	const COLUMNS = array(
		'quoted_price_pence'          => 'int(10) unsigned DEFAULT NULL',
		'quoted_price_set_by'         => 'bigint(20) unsigned DEFAULT NULL',
		'quoted_price_set_at'         => "datetime NOT NULL DEFAULT '0000-00-00 00:00:00'",
		'quote_changed_after_booking' => "tinyint(1) NOT NULL DEFAULT '0'",
	);

	/**
	 * Read a submitted price.
	 *
	 * Accepts pounds, as a person types them: `1250`, `1250.5`, `1250.50`,
	 * `£1,250.00`, or a JSON number. Empty (null, `''`, spaces) means "no
	 * quote" and clears it. Refused: anything that is not a number of pounds,
	 * a negative amount, more than two decimal places, zero, and anything above
	 * self::MAX_PENCE. Nothing is rounded: `12.5` is 1250 pence exactly, and
	 * `12.505` is refused rather than turned into a price nobody typed.
	 *
	 * Pure: no WordPress function is called, so the pure suite tests it.
	 *
	 * @param mixed $value Submitted value.
	 * @return array{ok:bool, pence:int|null, error:string}
	 */
	public static function parse( $value ) {
		if ( null === $value ) {
			return self::accepted( null );
		}

		if ( is_bool( $value ) || is_array( $value ) || is_object( $value ) ) {
			return self::refused( self::ERROR_FORMAT );
		}

		if ( is_int( $value ) ) {
			$text = (string) $value;
		} elseif ( is_float( $value ) ) {
			return self::from_float( $value );
		} else {
			$text = (string) $value;
		}

		// Spaces, including the no-break kind a pasted figure can carry.
		$text = trim( str_replace( array( "\xc2\xa0", ' ' ), '', $text ) );

		if ( '' === $text ) {
			return self::accepted( null );
		}

		$negative = false;

		if ( '-' === substr( $text, 0, 1 ) ) {
			$negative = true;
			$text     = substr( $text, 1 );
		}

		// An optional pound sign, as it is written on the form.
		if ( 0 === strpos( $text, '£' ) ) {
			$text = substr( $text, strlen( '£' ) );
		}

		// Thousands commas are allowed only where they belong: 1,250.00 yes,
		// 12,50 no (that is how a decimal comma is written, and guessing which
		// was meant would store a price a hundred times wrong).
		if ( false !== strpos( $text, ',' ) ) {
			if ( ! preg_match( '/^\d{1,3}(,\d{3})+(\.\d*)?$/', $text ) ) {
				return self::refused( self::ERROR_FORMAT );
			}

			$text = str_replace( ',', '', $text );
		}

		if ( ! preg_match( '/^(\d*)(?:\.(\d*))?$/', $text, $parts ) || '' === str_replace( '.', '', $text ) ) {
			return self::refused( self::ERROR_FORMAT );
		}

		if ( $negative ) {
			return self::refused( self::ERROR_NEGATIVE );
		}

		$pounds   = ltrim( $parts[1], '0' );
		$fraction = isset( $parts[2] ) ? $parts[2] : '';

		if ( strlen( $fraction ) > 2 ) {
			return self::refused( self::ERROR_DECIMALS );
		}

		// Checked on the digits before any arithmetic, so a 40-digit figure is
		// refused as too large rather than overflowing into a small one.
		if ( strlen( $pounds ) > 6 ) {
			return self::refused( self::ERROR_TOO_LARGE );
		}

		$pence = ( (int) ( '' === $pounds ? '0' : $pounds ) ) * 100 + (int) str_pad( $fraction, 2, '0' );

		if ( $pence > self::MAX_PENCE ) {
			return self::refused( self::ERROR_TOO_LARGE );
		}

		if ( 0 === $pence ) {
			return self::refused( self::ERROR_ZERO );
		}

		return self::accepted( $pence );
	}

	/**
	 * A price as people read it: `£1,250.00`, or `''` when there is none.
	 *
	 * Never `£0.00` for a missing quote (Requirement 25.3). Integer arithmetic
	 * only, so no amount is ever off by a penny. Pure.
	 *
	 * @param int|null $pence Amount in pence.
	 * @return string
	 */
	public static function format( $pence ) {
		if ( null === $pence || '' === $pence || ! is_numeric( $pence ) || (int) $pence <= 0 ) {
			return '';
		}

		$pence = (int) $pence;

		return '£' . number_format( intdiv( $pence, 100 ) ) . '.' . sprintf( '%02d', $pence % 100 );
	}

	/**
	 * The plain-English message for an error code.
	 *
	 * @param string $code Error code from `parse()`.
	 * @return string
	 */
	public static function message( $code ) {
		return isset( self::MESSAGES[ $code ] ) ? self::MESSAGES[ $code ] : self::MESSAGES[ self::ERROR_FORMAT ];
	}

	/**
	 * Set, change or clear the quoted price of one enquiry.
	 *
	 * A closed enquiry is refused (409) and an unknown one is 404, through the
	 * same guard every other write uses (Requirement 25.2). A value equal to the
	 * stored one writes nothing and records nothing. Otherwise the amount, who
	 * set it and when are stored, `updated_at` moves, one history entry is
	 * appended, and, when the enquiry already has a booking, the enquiry is
	 * marked as having its quote changed after the booking was made
	 * (Requirement 25.9).
	 *
	 * @param int      $enquiry_id Enquiry.
	 * @param int|null $pence      New amount in pence, or null to clear it.
	 * @param int      $actor      Acting WordPress user.
	 * @return array{changed:bool, from:int|null, to:int|null}|\WP_Error
	 */
	public static function set( $enquiry_id, $pence, $actor ) {
		$enquiry_id = (int) $enquiry_id;
		$actor      = (int) $actor > 0 ? (int) $actor : HistoryRecorder::SYSTEM_ACTOR;
		$pence      = null === $pence ? null : (int) $pence;

		if ( null !== $pence && ( $pence <= 0 || $pence > self::MAX_PENCE ) ) {
			return new \WP_Error(
				'meh_quoted_price_invalid',
				self::message( $pence <= 0 ? self::ERROR_ZERO : self::ERROR_TOO_LARGE ),
				array( 'status' => 400 )
			);
		}

		$enquiry = RestEnquiries::guard_writable( $enquiry_id );

		if ( is_wp_error( $enquiry ) ) {
			return $enquiry;
		}

		$from = isset( $enquiry['quoted_price_pence'] ) && null !== $enquiry['quoted_price_pence']
			? (int) $enquiry['quoted_price_pence']
			: null;

		if ( $from === $pence ) {
			return array(
				'changed' => false,
				'from'    => $from,
				'to'      => $pence,
			);
		}

		$at            = Clock::mysql();
		$after_booking = ! empty( $enquiry['booking_id'] );

		$fields = array(
			'quoted_price_pence'  => $pence,
			'quoted_price_set_by' => $actor > 0 ? $actor : null,
			'quoted_price_set_at' => $at,
			'updated_at'          => $at,
		);

		if ( $after_booking ) {
			$fields['quote_changed_after_booking'] = 1;
		}

		$written = EnquiryStore::update_fields( $enquiry_id, $fields );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		HistoryRecorder::record(
			$enquiry_id,
			self::HISTORY_TYPE,
			self::describe( $from, $pence, $after_booking ),
			array(
				'quoted_price' => array(
					'from' => self::format( $from ),
					'to'   => self::format( $pence ),
				),
				'from_pence'    => $from,
				'to_pence'      => $pence,
				'after_booking' => $after_booking,
			),
			$actor
		);

		return array(
			'changed' => true,
			'from'    => $from,
			'to'      => $pence,
		);
	}

	/**
	 * The history line for one change (Requirement 25.5). Pure.
	 *
	 * @param int|null $from          Previous amount in pence.
	 * @param int|null $to            New amount in pence.
	 * @param bool     $after_booking Whether the enquiry already had a booking.
	 * @return string
	 */
	public static function describe( $from, $to, $after_booking = false ) {
		if ( null === $from ) {
			$line = sprintf( 'Quoted price set to %s', self::format( $to ) );
		} elseif ( null === $to ) {
			$line = sprintf( 'Quoted price removed (it was %s)', self::format( $from ) );
		} else {
			$line = sprintf( 'Quoted price changed from %s to %s', self::format( $from ), self::format( $to ) );
		}

		return $line . ( $after_booking ? ' after the booking was made.' : '.' );
	}

	/**
	 * Add the display fields to one enquiry as the API represents it.
	 *
	 * `quoted_price` is the formatted amount or `''`; `quoted_price_pence` the
	 * stored integer or null. Who set it is not sent: the history trail names
	 * them, with the time.
	 *
	 * @param array $enquiry Hydrated enquiry.
	 * @return array
	 */
	public static function present( array $enquiry ) {
		$pence = isset( $enquiry['quoted_price_pence'] ) ? $enquiry['quoted_price_pence'] : null;

		$enquiry[ self::FIELD ]                  = self::format( $pence );
		$enquiry['quote_changed_after_booking'] = ! empty( $enquiry['quote_changed_after_booking'] );

		unset( $enquiry['quoted_price_set_by'] );

		return $enquiry;
	}

	/**
	 * Add each booking's quoted price, read from its enquiry (Requirement 25.8).
	 *
	 * One query for the page. A booking with no enquiry behind it (anything
	 * entered straight into WPBS) carries `enquiry_id` 0 and an empty price, so
	 * it shows nothing rather than £0.00. Nothing is copied: the next read shows
	 * the enquiry's price as it is then.
	 *
	 * @param array $items Bookings as `SourceWpbs` lists them, each with `id`.
	 * @return array The same bookings with `enquiry_id`, `quoted_price`,
	 *               `quoted_price_pence` and `quote_changed_after_booking`.
	 */
	public static function for_bookings( array $items ) {
		$ids = array();

		foreach ( $items as $item ) {
			if ( is_array( $item ) && ! empty( $item['id'] ) ) {
				$ids[] = (int) $item['id'];
			}
		}

		$quotes = $ids ? EnquiryStore::quotes_by_booking( $ids ) : array();

		foreach ( $items as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$id    = isset( $item['id'] ) ? (int) $item['id'] : 0;
			$quote = isset( $quotes[ $id ] ) ? $quotes[ $id ] : null;

			$items[ $key ]['enquiry_id']                  = $quote ? (int) $quote['enquiry_id'] : 0;
			$items[ $key ]['quoted_price_pence']          = $quote ? $quote['pence'] : null;
			$items[ $key ]['quoted_price']                = $quote ? self::format( $quote['pence'] ) : '';
			$items[ $key ]['quote_changed_after_booking'] = $quote ? (bool) $quote['changed_after_booking'] : false;
		}

		return $items;
	}

	/**
	 * The version 4 step: add the quoted price columns to the enquiries table.
	 *
	 * Adds only what is missing, so it is safe to run twice, and never drops or
	 * changes a column, so every stored enquiry keeps every value it had
	 * (Requirement 1.12). A table that is not there yet is nothing to do: the
	 * install pass after the steps creates it with these columns.
	 *
	 * @return bool
	 */
	public static function migrate() {
		global $wpdb;

		$table = Schema::table( 'enquiries' );

		if ( '' === $table ) {
			return false;
		}

		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		if ( $exists !== $table ) {
			return true;
		}

		$present = array();

		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) as $column ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( isset( $column['Field'] ) ) {
				$present[] = (string) $column['Field'];
			}
		}

		foreach ( self::COLUMNS as $name => $definition ) {
			if ( in_array( $name, $present, true ) ) {
				continue;
			}

			$wpdb->last_error = '';

			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$name} {$definition}" ); // phpcs:ignore WordPress.DB

			if ( '' !== (string) $wpdb->last_error ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Read a JSON number.
	 *
	 * A float such as 784393.06 is held in binary as a hair under that value,
	 * so reading its digits would find a third decimal place that nobody typed.
	 * Instead it is accepted when it sits on a whole number of pence (to well
	 * within a millionth of a penny), and refused as having too many decimals
	 * when it does not, as 12.505 does. The same limits as typed text apply.
	 *
	 * @param float $value Submitted number.
	 * @return array{ok:bool, pence:int|null, error:string}
	 */
	protected static function from_float( $value ) {
		if ( ! is_finite( $value ) ) {
			return self::refused( self::ERROR_FORMAT );
		}

		if ( $value < 0 ) {
			return self::refused( self::ERROR_NEGATIVE );
		}

		if ( $value >= ( self::MAX_PENCE + 1 ) / 100 ) {
			return self::refused( self::ERROR_TOO_LARGE );
		}

		$hundredths = $value * 100;
		$pence      = (int) round( $hundredths );

		if ( abs( $hundredths - $pence ) > 0.000001 ) {
			return self::refused( self::ERROR_DECIMALS );
		}

		if ( 0 === $pence ) {
			return self::refused( self::ERROR_ZERO );
		}

		return self::accepted( $pence );
	}

	/**
	 * An accepted parse.
	 *
	 * @param int|null $pence Amount, or null for none.
	 * @return array{ok:bool, pence:int|null, error:string}
	 */
	protected static function accepted( $pence ) {
		return array(
			'ok'    => true,
			'pence' => $pence,
			'error' => '',
		);
	}

	/**
	 * A refused parse.
	 *
	 * @param string $code Error code.
	 * @return array{ok:bool, pence:int|null, error:string}
	 */
	protected static function refused( $code ) {
		return array(
			'ok'    => false,
			'pence' => null,
			'error' => (string) $code,
		);
	}
}

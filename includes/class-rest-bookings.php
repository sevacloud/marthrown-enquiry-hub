<?php
/**
 * REST: Bookings.
 *
 * Mirrors the WP Booking System "Booking Manager" list view.
 *
 *   GET /marthrown-enquiry-hub/v1/bookings
 *       ?status=all|pending|accepted|trash & s= & from= & to= & hide_past=
 *       & orderby= & order= & page= & per_page=
 *
 *   POST /marthrown-enquiry-hub/v1/bookings/{id}/acknowledge
 *
 * Bookings are read live from WPBS (see SourceWpbs). Response includes status
 * counts (for the All/Pending/Accepted/Trash tabs), the `unacknowledged` count,
 * `acknowledged` / `acknowledged_at` on each row, and pagination headers.
 * Acknowledgement is stored in the plugin's own table (see BookingAck).
 *
 * @package MarthrownEnquiryHub
 */

namespace MarthrownEnquiryHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class RestBookings
 */
class RestBookings {

	const NAMESPACE = 'marthrown-enquiry-hub/v1';

	/**
	 * Register routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/bookings',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_bookings' ),
				'permission_callback' => array( Auth::class, 'rest_permission' ),
				'args'                => array(
					'status'    => array(
						'default'           => 'all',
						'sanitize_callback' => 'sanitize_key',
					),
					'period'    => array(
						'default'           => 'all',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => function ( $value ) {
							return in_array( $value, array( 'all', 'current', 'upcoming', 'past' ), true );
						},
					),
					's'         => array( 'sanitize_callback' => 'sanitize_text_field' ),
					'from'      => array( 'sanitize_callback' => 'sanitize_text_field' ),
					'to'        => array( 'sanitize_callback' => 'sanitize_text_field' ),
					'hide_past' => array( 'sanitize_callback' => 'rest_sanitize_boolean' ),
					'orderby'   => array( 'sanitize_callback' => 'sanitize_key' ),
					'order'     => array( 'sanitize_callback' => 'sanitize_key' ),
					'page'      => array(
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page'  => array(
						'default'           => 50,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/bookings/(?P<id>\\d+)/acknowledge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'acknowledge' ),
				// Same rule as every hub route. Cookie-authenticated REST calls
				// carry the `X-WP-Nonce`; without it core treats the caller as
				// logged out, so this check refuses it (Requirement 20.4).
				'permission_callback' => array( Auth::class, 'rest_permission' ),
				'args'                => array(
					'id' => array(
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/calendars',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_calendars' ),
				'permission_callback' => array( Auth::class, 'rest_permission' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/bookings/calendar',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_calendar' ),
				'permission_callback' => array( Auth::class, 'rest_permission' ),
				'args'                => array(
					'month' => array(
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $value ) {
							return '' === $value || (bool) preg_match( '/^\d{4}-\d{2}$/', $value );
						},
					),
				),
			)
		);
	}

	/**
	 * POST /bookings/{id}/acknowledge — mark one booking as seen.
	 *
	 * Idempotent: acknowledging an acknowledged booking answers 200 with the
	 * first acknowledgement's time and user. Writes only the plugin's own
	 * `meh_booking_ack` table; nothing in WPBS changes (Requirement 20.4).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function acknowledge( $request ) {
		$id = (int) $request->get_param( 'id' );

		if ( $id <= 0 ) {
			return new \WP_Error( 'meh_booking_not_found', 'That booking does not exist.', array( 'status' => 404 ) );
		}

		// Checked against WPBS when it can answer, so a mistyped id is a 404
		// rather than a row for a booking that never existed.
		if ( function_exists( 'wpbs_get_booking' ) && ! wpbs_get_booking( $id ) ) {
			return new \WP_Error( 'meh_booking_not_found', 'That booking does not exist.', array( 'status' => 404 ) );
		}

		$ack = BookingAck::acknowledge( $id, get_current_user_id() );

		if ( false === $ack ) {
			return new \WP_Error( 'meh_booking_ack_failed', 'The booking could not be marked as seen. Please try again.', array( 'status' => 500 ) );
		}

		return new \WP_REST_Response(
			array(
				'id'              => $id,
				'acknowledged'    => true,
				'acknowledged_at' => $ack['acknowledged_at'],
				'acknowledged_by' => $ack['acknowledged_by'],
			),
			200
		);
	}

	/**
	 * GET /calendars handler — list calendars for pickers.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_calendars() {
		return new \WP_REST_Response(
			array(
				'available'  => SourceWpbs::available(),
				'enquiry_id' => SourceWpbs::enquiry_calendar_id(),
				'calendars'  => SourceWpbs::list_calendars(),
			),
			200
		);
	}

	/**
	 * GET /bookings/calendar handler — site-wide month overview.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function get_calendar( $request ) {
		$month = (string) $request->get_param( 'month' );

		if ( ! SourceWpbs::available() ) {
			return new \WP_REST_Response(
				array(
					'available' => false,
					'month'     => $month,
					'days'      => 0,
					'calendars' => array(),
				),
				200
			);
		}

		$data              = CalendarReader::get_month( $month );
		$data['available'] = true;
		return new \WP_REST_Response( $data, 200 );
	}

	/**
	 * GET /bookings handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function get_bookings( $request ) {
		if ( ! SourceWpbs::available() ) {
			$response = new \WP_REST_Response(
				array(
					'items'     => array(),
					'counts'    => array(),
					'available' => false,
				),
				200
			);
			$response->header( 'X-WP-Total', 0 );
			return $response;
		}

		$result = SourceWpbs::get_bookings(
			array(
				'status'    => $request->get_param( 'status' ),
				'period'    => $request->get_param( 'period' ),
				'search'    => (string) $request->get_param( 's' ),
				'from'      => (string) $request->get_param( 'from' ),
				'to'        => (string) $request->get_param( 'to' ),
				'hide_past' => (bool) $request->get_param( 'hide_past' ),
				'orderby'   => (string) $request->get_param( 'orderby' ),
				'order'     => (string) $request->get_param( 'order' ),
				'page'      => (int) $request->get_param( 'page' ),
				'per_page'  => (int) $request->get_param( 'per_page' ),
			)
		);

		$per_page = min( 200, max( 1, (int) $request->get_param( 'per_page' ) ) );

		$response = new \WP_REST_Response(
			array(
				// Each booking made from an enquiry carries that enquiry's quoted
				// price, read now rather than copied (Requirement 25.8).
				'items'     => QuotedPrice::for_bookings( (array) $result['items'] ),
				'counts'    => $result['counts'],
				'available' => true,
			),
			200
		);
		$response->header( 'X-WP-Total', (int) $result['total'] );
		$response->header( 'X-WP-TotalPages', (int) ceil( $result['total'] / $per_page ) );
		return $response;
	}
}

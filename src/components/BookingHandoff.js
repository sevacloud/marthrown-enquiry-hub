/**
 * BookingHandoff — the step after an enquiry becomes a booking
 * (Requirement 14.18).
 *
 * The hub stores no price or payment data: staff finish both by hand in WP
 * Booking System. So once a booking exists, this panel says what was made —
 * the booking number, the calendar and the dates — and gives one primary button
 * that opens that booking in WPBS, with a line saying what to do there. Any
 * warning the conversion reported is listed in plain English.
 *
 * Two uses:
 * - `fresh`: straight after "Create booking" — headed "Booking created".
 * - not fresh: on an enquiry converted earlier, so the same link is always one
 *   click away.
 *
 * When the enquiry carries a quoted price (Requirement 25.8), the panel adds
 * "Quoted price £1,250.00. Add this in WPBS." — the hub records the quote but
 * writes nothing to WPBS, so it is typed in there by hand. If the quote changed
 * after the booking was made, it says so.
 *
 * Colours: dark text on a pale green, 14:1, with a solid green bar; the button
 * is white on `#05554a`, 8.7:1 — AAA throughout.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Plain-English text for the warnings `POST /enquiries/{id}/convert` reports.
 */
const WARNINGS = {
	meh_booking_date_not_blocked: __(
		'The dates could not be blocked on the calendar. Please block them in WPBS.',
		'marthrown-enquiry-hub'
	),
	meh_booking_id_not_recorded: __(
		'The booking was made, but the hub could not link it to this enquiry. Please tell your web person.',
		'marthrown-enquiry-hub'
	),
	meh_booking_status_not_changed: __(
		'The booking was made, but this enquiry could not be marked as Converted.',
		'marthrown-enquiry-hub'
	),
	meh_booking_not_acknowledged: __(
		'The booking was made, but it may show as new in the bookings list.',
		'marthrown-enquiry-hub'
	),
};

/**
 * @param {Object}  props
 * @param {Object}  props.booking  `booking_id`, `edit_url`, `start_date`,
 *                                 `end_date`, `warnings`.
 * @param {string}  props.calendar Calendar name, when known.
 * @param {boolean} props.fresh    True straight after the conversion.
 * @param {string}  props.quotedPrice  The enquiry's quoted price, formatted
 *                                     (`£1,250.00`), or '' when there is none.
 * @param {boolean} props.quoteChanged True when the quote changed after the
 *                                     booking was made.
 * @return {JSX.Element|null} The panel.
 */
export default function BookingHandoff( {
	booking,
	calendar = '',
	fresh = false,
	quotedPrice = '',
	quoteChanged = false,
} ) {
	const id = booking ? Number( booking.booking_id ) || 0 : 0;

	if ( ! id ) {
		return null;
	}

	const url = booking.edit_url ? String( booking.edit_url ) : '';
	const warnings = Array.isArray( booking.warnings ) ? booking.warnings : [];
	const dates = datesText( booking.start_date, booking.end_date );

	return (
		<div className="meh-handoff" role={ fresh ? 'status' : undefined }>
			<p className="meh-handoff__title">
				<strong>
					{ fresh
						? __( 'Booking created', 'marthrown-enquiry-hub' )
						: __( 'Booking', 'marthrown-enquiry-hub' ) }
				</strong>
			</p>
			<ul className="meh-handoff__facts">
				<li>
					{ sprintf(
						/* translators: %d: booking number. */
						__( 'Booking number: #%d', 'marthrown-enquiry-hub' ),
						id
					) }
				</li>
				{ calendar && (
					<li>
						{ sprintf(
							/* translators: %s: calendar name. */
							__( 'Calendar: %s', 'marthrown-enquiry-hub' ),
							calendar
						) }
					</li>
				) }
				{ dates && (
					<li>
						{ sprintf(
							/* translators: %s: booking dates. */
							__( 'Dates: %s', 'marthrown-enquiry-hub' ),
							dates
						) }
					</li>
				) }
			</ul>

			{ warnings.length > 0 && (
				<ul className="meh-handoff__warnings">
					{ warnings.map( ( code ) => (
						<li key={ code }>{ WARNINGS[ code ] || code }</li>
					) ) }
				</ul>
			) }

			{ quotedPrice && (
				<p className="meh-handoff__price">
					<strong>
						{ sprintf(
							/* translators: %s: quoted price, such as £1,250.00. */
							__( 'Quoted price %s.', 'marthrown-enquiry-hub' ),
							quotedPrice
						) }
					</strong>{ ' ' }
					{ __( 'Add this in WPBS.', 'marthrown-enquiry-hub' ) }
					{ quoteChanged && (
						<span className="meh-quote-changed">
							{ __(
								'Quote changed after booking was made',
								'marthrown-enquiry-hub'
							) }
						</span>
					) }
				</p>
			) }

			<p>
				{ __(
					'Add the price and payment details in WPBS.',
					'marthrown-enquiry-hub'
				) }
			</p>

			{ url ? (
				<a
					className="button button-primary meh-handoff__open"
					href={ url }
					target="_blank"
					rel="noopener noreferrer"
				>
					{ __( 'Open booking in WPBS', 'marthrown-enquiry-hub' ) }
				</a>
			) : (
				<p className="meh-handoff__nolink">
					{ __(
						'Find this booking in WPBS by its number.',
						'marthrown-enquiry-hub'
					) }
				</p>
			) }
		</div>
	);
}

/**
 * Booking dates as text; one day reads as that day alone.
 *
 * @param {string} start `Y-m-d`.
 * @param {string} end   `Y-m-d`.
 * @return {string} Text, or '' when there are no dates.
 */
function datesText( start, end ) {
	if ( ! start ) {
		return '';
	}

	if ( ! end || start === end ) {
		return String( start );
	}

	return sprintf(
		/* translators: 1: start date, 2: end date. */
		__( '%1$s to %2$s', 'marthrown-enquiry-hub' ),
		start,
		end
	);
}

/**
 * ClashWarning — says when an enquiry's dates overlap something else
 * (Requirement 21).
 *
 * The single-enquiry route returns `clashes`: bookings on the calendars checked
 * for clashes, and other enquiries still being worked on, whose dates overlap
 * one of this enquiry's candidate ranges. This banner names each one. It is a
 * warning and nothing more: no control is disabled because of it, and it says
 * so, so nobody reads it as a block.
 *
 * Colours: dark brown on cream, 8.8:1 (AAA), with a solid left bar so the
 * banner does not rely on its tint alone.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * @param {Object} props
 * @param {Array}  props.clashes The `clashes` list from the API.
 * @return {JSX.Element|null} The banner, or nothing when there is no clash.
 */
export default function ClashWarning( { clashes } ) {
	const list = Array.isArray( clashes ) ? clashes : [];

	if ( 0 === list.length ) {
		return null;
	}

	return (
		<div className="meh-clash-warning" role="status">
			<p className="meh-clash-warning__title">
				<strong>
					{ __(
						'These dates clash with something else.',
						'marthrown-enquiry-hub'
					) }
				</strong>
			</p>
			<ul>
				{ list.map( ( clash, index ) => (
					<li key={ `${ clash.type }-${ clash.id }-${ clash.rank }-${ index }` }>
						{ clashText( clash ) }
						{ clash.url && (
							<>
								{ ' ' }
								<a
									href={ clash.url }
									target="_blank"
									rel="noopener noreferrer"
								>
									{ __(
										'View booking',
										'marthrown-enquiry-hub'
									) }
								</a>
							</>
						) }
					</li>
				) ) }
			</ul>
			<p className="meh-clash-warning__note">
				{ __(
					'This is a warning only. You can still move this enquiry on or turn it into a booking.',
					'marthrown-enquiry-hub'
				) }
			</p>
		</div>
	);
}

/**
 * One clash as a plain-English sentence.
 *
 * @param {Object} clash One entry of `clashes`.
 * @return {string} Sentence.
 */
export function clashText( clash ) {
	const dates = datesText( clash.start_date, clash.end_date );
	const which = whichDates( Number( clash.rank ) || 0 );

	if ( 'booking' === clash.type ) {
		return sprintf(
			/* translators: 1: booking number, 2: calendar name, 3: dates, 4: which of the enquiry's date choices it overlaps. */
			__(
				'Booking #%1$d on %2$s, %3$s. Overlaps your %4$s.',
				'marthrown-enquiry-hub'
			),
			Number( clash.id ) || 0,
			clash.calendar || __( 'a calendar', 'marthrown-enquiry-hub' ),
			dates,
			which
		);
	}

	return sprintf(
		/* translators: 1: enquirer's name, 2: enquiry number, 3: dates, 4: status, 5: which of this enquiry's date choices it overlaps. */
		__(
			'Enquiry from %1$s (#%2$d), %3$s, status %4$s. Overlaps your %5$s.',
			'marthrown-enquiry-hub'
		),
		clash.name || __( 'someone', 'marthrown-enquiry-hub' ),
		Number( clash.id ) || 0,
		dates,
		clash.status || '',
		which
	);
}

/**
 * A date span as text; a single day reads as that day alone.
 *
 * @param {string} start `Y-m-d`.
 * @param {string} end   `Y-m-d`.
 * @return {string} Text.
 */
function datesText( start, end ) {
	if ( ! end || start === end ) {
		return String( start || '' );
	}

	return sprintf(
		/* translators: 1: start date, 2: end date. */
		__( '%1$s to %2$s', 'marthrown-enquiry-hub' ),
		start,
		end
	);
}

/**
 * Which of the enquiry's own date choices a clash hits.
 *
 * @param {number} rank 0 for the ideal dates, then the alternatives.
 * @return {string} Text.
 */
function whichDates( rank ) {
	if ( 0 === rank ) {
		return __( 'ideal dates', 'marthrown-enquiry-hub' );
	}

	return sprintf(
		/* translators: %d: which alternative, counting from one. */
		__( 'alternative dates %d', 'marthrown-enquiry-hub' ),
		rank
	);
}

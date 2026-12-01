/**
 * BookingsManager — recreates the WP Booking System "Booking Manager" list
 * view: one tab strip (period and status together) with counts, a search +
 * date range + "hide past" toolbar with an Export CSV link, and the bookings
 * table — laid out through `HubTable`, the same list shape `EnquiryManager`
 * uses. Data is read live from WPBS via the REST API.
 *
 * The calendar view and per-booking editing remain in the WP Booking System
 * plugin; the "View" link opens the booking there.
 *
 * Bookings nobody has acknowledged yet come first (the server orders them),
 * are highlighted, say "New", and carry an Acknowledge button. A click updates
 * the row at once and the 60-second poll confirms it; the row stays where it is
 * until that next read puts it in its normal place (Requirement 20). WPBS
 * auto-accepts accommodation bookings, which is why its own Pending status
 * cannot do this job.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useCallback, useMemo } from '@wordpress/element';
import { Notice, CheckboxControl } from '@wordpress/components';
import usePolling from '../hooks/usePolling';
import {
	getBookings,
	getCalendars,
	bookingsExportUrl,
	acknowledgeBooking,
} from '../api';
import HubTable from './HubTable';
import DateRangeInputs from './DateRangeInputs';

/**
 * One tab strip, not two. WPBS's native statuses and the date-based periods
 * were rendered as separate rows reading the same `counts` object — a status
 * count and a period count side by side, each labelled "(n)" its own way. That
 * duplicated the same information rather than offering two independent
 * filters, so they are one list here: whichever tab is active sets `status`
 * when it is a WPBS status and `period` otherwise, and the two still combine
 * server-side exactly as `SourceWpbs::get_bookings()` already allows.
 */
const TABS = [
	{ key: 'all', label: __( 'All', 'marthrown-enquiry-hub' ), filter: 'period' },
	{
		key: 'current',
		label: __( 'Current', 'marthrown-enquiry-hub' ),
		filter: 'period',
	},
	{
		key: 'upcoming',
		label: __( 'Upcoming', 'marthrown-enquiry-hub' ),
		filter: 'period',
	},
	{
		key: 'past',
		label: __( 'Past', 'marthrown-enquiry-hub' ),
		filter: 'period',
	},
	{
		key: 'pending',
		label: __( 'Pending', 'marthrown-enquiry-hub' ),
		filter: 'status',
	},
	{
		key: 'accepted',
		label: __( 'Accepted', 'marthrown-enquiry-hub' ),
		filter: 'status',
	},
	{
		key: 'trash',
		label: __( 'Trash', 'marthrown-enquiry-hub' ),
		filter: 'status',
	},
];

/**
 * The list table's columns, in display order.
 */
const COLUMNS = [
	{ key: 'id', label: __( 'ID', 'marthrown-enquiry-hub' ) },
	{ key: 'calendar', label: __( 'Calendar', 'marthrown-enquiry-hub' ) },
	{ key: 'guest', label: __( 'Guest', 'marthrown-enquiry-hub' ) },
	{ key: 'start_date', label: __( 'Start date', 'marthrown-enquiry-hub' ) },
	{ key: 'end_date', label: __( 'End date', 'marthrown-enquiry-hub' ) },
	{
		key: 'stay_length',
		label: __( 'Stay length', 'marthrown-enquiry-hub' ),
	},
	{ key: 'status', label: __( 'Status', 'marthrown-enquiry-hub' ) },
	// From the enquiry the booking was made from, read on every load rather
	// than copied (Requirement 25.8). Empty for a booking made in WPBS.
	{
		key: 'quoted_price',
		label: __( 'Quoted price', 'marthrown-enquiry-hub' ),
	},
	{ key: 'actions', label: '' },
];

function StatusPill( { status } ) {
	const icons = {
		pending: 'marker',
		accepted: 'yes-alt',
		trash: 'dismiss',
	};
	return (
		<span className={ `wpbs-bm-status wpbs-bm-status-${ status }` }>
			<span className={ `dashicons dashicons-${ icons[ status ] || 'marker' }` }></span>
			{ status }
		</span>
	);
}

export default function BookingsManager( { onUnacknowledged } = {} ) {
	// Two server-side filters behind one tab strip: the active tab is either a
	// status or a period, and the other stays at "all" until its own tab is
	// clicked. `activeTab` is derived from the pair rather than stored
	// separately, so the two can never disagree about which button is lit.
	const [ status, setStatus ] = useState( 'all' );
	const [ period, setPeriod ] = useState( 'all' );
	const activeTab = 'all' !== status ? status : period;

	const selectTab = ( tab ) => {
		const chosen = TABS.find( ( t ) => t.key === tab );

		if ( chosen && 'status' === chosen.filter ) {
			setStatus( tab );
			setPeriod( 'all' );
		} else {
			setStatus( 'all' );
			setPeriod( tab );
		}
	};

	const [ search, setSearch ] = useState( '' );
	const [ from, setFrom ] = useState( '' );
	const [ to, setTo ] = useState( '' );
	const [ hidePast, setHidePast ] = useState( false );
	const [ calendars, setCalendars ] = useState( [] );
	const [ newBookingCal, setNewBookingCal ] = useState( '' );

	// Load calendars once for the new-booking picker.
	useEffect( () => {
		getCalendars()
			.then( ( r ) => {
				const list = r.calendars || [];
				setCalendars( list );
				// Default the new-booking picker to the first calendar so the
				// button always has a target to open.
				if ( list.length ) {
					setNewBookingCal( String( list[ 0 ].id ) );
				}
			} )
			.catch( () => setCalendars( [] ) );
	}, [] );

	const openAddBooking = () => {
		const target = calendars.find(
			( c ) => String( c.id ) === newBookingCal
		);
		if ( target && target.add_url ) {
			window.open( target.add_url, '_blank', 'noopener' );
		}
	};

	const fetcher = useCallback(
		() =>
			getBookings( {
				status,
				period,
				s: search,
				from,
				to,
				hide_past: hidePast ? 1 : 0,
				per_page: 100,
			} ),
		[ status, period, search, from, to, hidePast ]
	);

	const { data, loading, error, refetch } = usePolling( fetcher, 60000, [
		status,
		period,
		search,
		from,
		to,
		hidePast,
	] );

	const items = data && data.items ? data.items : [];
	const counts = data && data.counts ? data.counts : {};
	const available = ! data || data.available !== false;

	// Bookings acknowledged on this screen since the last read, so the row
	// changes the moment the button is pressed rather than a minute later.
	const [ acked, setAcked ] = useState( {} );
	const [ ackError, setAckError ] = useState( '' );

	const isNew = useCallback(
		( row ) => false === row.acknowledged && ! acked[ row.id ],
		[ acked ]
	);

	// The server's count, less the ones acknowledged here that it has not
	// caught up with yet.
	const waiting = Math.max(
		0,
		( Number( counts.unacknowledged ) || 0 ) -
			items.filter( ( row ) => false === row.acknowledged && acked[ row.id ] )
				.length
	);

	useEffect( () => {
		if ( onUnacknowledged && data ) {
			onUnacknowledged( waiting );
		}
	}, [ waiting, data, onUnacknowledged ] );

	const acknowledge = ( id ) => {
		setAckError( '' );
		setAcked( ( current ) => ( { ...current, [ id ]: true } ) );

		acknowledgeBooking( id ).catch( () => {
			// Put the row back the way it was, and say so.
			setAcked( ( current ) => {
				const next = { ...current };
				delete next[ id ];
				return next;
			} );
			setAckError(
				__(
					'That booking could not be marked as seen. Please try again.',
					'marthrown-enquiry-hub'
				)
			);
		} );
	};

	// Every calendar's `color` is its *default* legend colour, and WPBS ships the
	// same default legend for each new calendar — so reading `c.color` gave every
	// swatch (and every id pill) the identical blue and the key said nothing. The
	// colour instead comes from the calendar's position in the `GET /calendars`
	// list, mapped onto WPBS's own ten `wpbs-booking-color-*` classes so adjacent
	// calendars are visibly distinct. The map is keyed by calendar id so the id
	// pills in the table pick the same class as the legend above them; past ten
	// calendars the palette repeats.
	const calendarColorClass = useMemo(
		() =>
			Object.fromEntries(
				calendars.map( ( c, i ) => [
					c.id,
					`wpbs-booking-color-${ i % 10 }`,
				] )
			),
		[ calendars ]
	);

	return (
		<section className="wpbs-bm">
			<div className="wpbs-plugin-sticky-header">
				{ /* Its own page now, so its title is the page's one h1. */ }
				<h1 className="wpbs-page-heading">
					{ __( 'Bookings', 'marthrown-enquiry-hub' ) }
					{ waiting > 0 && (
						<span className="meh-waiting-badge">
							{ sprintf(
								/* translators: %d: number of bookings not yet acknowledged */
								_n(
									'%d to acknowledge',
									'%d to acknowledge',
									waiting,
									'marthrown-enquiry-hub'
								),
								waiting
							) }
						</span>
					) }
				</h1>
				<div className="meh-header-actions">
					{ calendars.length > 0 && (
						<span className="meh-newbooking">
							<select
								value={ newBookingCal }
								onChange={ ( e ) =>
									setNewBookingCal( e.target.value )
								}
							>
								<option value="">
									{ __(
										'Calendar…',
										'marthrown-enquiry-hub'
									) }
								</option>
								{ calendars.map( ( c ) => (
									<option key={ c.id } value={ c.id }>
										{ c.name }
									</option>
								) ) }
							</select>
							<button
								type="button"
								className="button"
								disabled={ ! newBookingCal }
								onClick={ openAddBooking }
							>
								{ __(
									'Add booking',
									'marthrown-enquiry-hub'
								) }
							</button>
						</span>
					) }
					<button className="button" onClick={ refetch }>
						{ __( 'Refresh', 'marthrown-enquiry-hub' ) }
					</button>
				</div>
			</div>

			{ ackError && (
				<Notice status="error" isDismissible={ false }>
					{ ackError }
				</Notice>
			) }

			{ ! available && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'WP Booking System was not detected on this site, so no bookings can be shown.',
						'marthrown-enquiry-hub'
					) }
				</Notice>
			) }

			{ /* The ID column's colour groups by calendar; this is the key to
			     that grouping, using the same calendar list already fetched for
			     the new-booking picker above. */ }
			{ calendars.length > 0 && (
				<ul className="wpbs-calendar-legend">
					{ calendars.map( ( c ) => (
						<li key={ c.id }>
							<span
								className={ `wpbs-calendar-legend__swatch ${
									calendarColorClass[ c.id ]
								}` }
							></span>
							{ c.name }
						</li>
					) ) }
				</ul>
			) }

			<HubTable
				tabs={ TABS.map( ( tab ) => ( {
					...tab,
					count: counts[ tab.key ] || 0,
				} ) ) }
				activeTab={ activeTab }
				onTabChange={ selectTab }
				toolbar={
					<>
						<input
							type="search"
							placeholder={ __(
								'Search bookings',
								'marthrown-enquiry-hub'
							) }
							value={ search }
							onChange={ ( e ) => setSearch( e.target.value ) }
						/>
						<DateRangeInputs
							start={ from }
							end={ to }
							startLabel={ __( 'From', 'marthrown-enquiry-hub' ) }
							endLabel={ __( 'To', 'marthrown-enquiry-hub' ) }
							onChange={ ( range ) => {
								setFrom( range.start );
								setTo( range.end );
							} }
						/>
						<CheckboxControl
							label={ __(
								'Hide past bookings',
								'marthrown-enquiry-hub'
							) }
							checked={ hidePast }
							onChange={ setHidePast }
							__nextHasNoMarginBottom
						/>
					</>
				}
				exportUrl={ bookingsExportUrl( {
					status,
					period,
					s: search,
					from,
					to,
					hide_past: hidePast ? 1 : 0,
				} ) }
				columns={ COLUMNS }
				rows={ items }
				rowKey={ ( row ) => row.id }
				renderCell={ ( row, column ) =>
					renderBookingCell(
						row,
						column,
						calendarColorClass,
						isNew( row ),
						acknowledge
					)
				}
				rowClassName={ ( row ) => ( isNew( row ) ? 'is-new' : '' ) }
				loading={ loading && ! data }
				error={ error }
				errorText={ __(
					'Could not load bookings.',
					'marthrown-enquiry-hub'
				) }
				emptyText={ __(
					'No bookings found.',
					'marthrown-enquiry-hub'
				) }
			/>
		</section>
	);
}

/**
 * A booking's quoted price, from the enquiry it was made from
 * (Requirement 25.8): the price, a note when the quote changed after the
 * booking was made, or a dash with a spoken "No quoted price" — a booking made
 * straight in WPBS has none, and never shows £0.00.
 *
 * @param {Object} props
 * @param {Object} props.row Listed booking.
 * @return {JSX.Element} Cell content.
 */
export function BookingQuote( { row } ) {
	const price = row && row.quoted_price ? String( row.quoted_price ) : '';

	if ( '' === price ) {
		return (
			<>
				<span aria-hidden="true">—</span>
				<span className="meh-sr-only">
					{ __( 'No quoted price', 'marthrown-enquiry-hub' ) }
				</span>
			</>
		);
	}

	return (
		<>
			<span className="meh-booking-price">{ price }</span>
			{ !! row.quote_changed_after_booking && (
				<span className="meh-quote-changed">
					{ __(
						'Quote changed after booking was made',
						'marthrown-enquiry-hub'
					) }
				</span>
			) }
		</>
	);
}

/**
 * One cell of the bookings list, by column key.
 *
 * @param {Object} row         Listed booking.
 * @param {Object} column      `{ key, label }` from COLUMNS.
 * @param {Object} colorClasses Calendar id => `wpbs-booking-color-*` class.
 * @param {boolean} isNewRow   Whether nobody has acknowledged it yet.
 * @param {Function} onAcknowledge Called with the booking id.
 * @return {*} Cell content.
 */
function renderBookingCell(
	row,
	column,
	colorClasses,
	isNewRow,
	onAcknowledge
) {
	switch ( column.key ) {
		case 'id':
			// Coloured by calendar, not by id: the class comes from the calendar's
			// slot in `colorClasses`, so the pill matches its swatch in the legend
			// above the table. An id-based hash colour (`id % 10`) carried no
			// information — a booking's colour changed depending on which id it
			// happened to get, unrelated to which calendar it was on. Grouping by
			// calendar is what makes the colour mean something at a glance.
			return (
				<>
					<span
						className={ `wpbs-list-table-id ${
							colorClasses[ row.calendar_id ] || ''
						}` }
					>
						#{ row.id }
					</span>
					{ /* Said in words as well as by the row's tint. */ }
					{ isNewRow && (
						<span className="meh-new-flag">
							{ __( 'New', 'marthrown-enquiry-hub' ) }
						</span>
					) }
				</>
			);

		case 'status':
			return <StatusPill status={ row.status } />;

		case 'quoted_price':
			return <BookingQuote row={ row } />;

		case 'actions':
			return (
				<span className="meh-row-actions">
					{ isNewRow && (
						<button
							type="button"
							className="button button-primary"
							onClick={ () => onAcknowledge( row.id ) }
						>
							{ __( 'Acknowledge', 'marthrown-enquiry-hub' ) }
						</button>
					) }
					<a
						className="button"
						href={ row.view_url }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'View', 'marthrown-enquiry-hub' ) }
					</a>
				</span>
			);

		default:
			return row[ column.key ] || '—';
	}
}

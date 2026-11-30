/**
 * EnquiryCalendar — every enquiry's dates on a month calendar, coloured by
 * where the enquiry has got to (Requirement 24).
 *
 * This is the plugin's own calendar, not a WP Booking System one: it is drawn
 * from the candidate date ranges the Enquiry Store already holds, so a new
 * enquiry is on it straight away, a corrected date moves, and nothing is
 * written to WPBS. Bookings have their own calendar.
 *
 * One row per enquiry. The ideal dates are a solid bar; alternative dates are
 * an outlined bar labelled "Alt 1", "Alt 2" and can be hidden. Every bar says
 * its status in words as well as colour. Choosing a row or a bar opens the
 * enquiry.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useCallback } from '@wordpress/element';
import { Spinner, Notice, CheckboxControl } from '@wordpress/components';
import { getEnquiryCalendar } from '../api';
import MonthNav from './MonthNav';
import { DayGrid, clampDay, currentMonth, todayInMonth, todayColumnStyle } from './CalendarView';

/**
 * The statuses, in lifecycle order, with their labels. Lost and Closed start
 * hidden: the calendar is for what is still in play, and both are one tick
 * away.
 */
export const STATUSES = [
	{ value: 'new', label: __( 'New', 'marthrown-enquiry-hub' ), shown: true },
	{ value: 'contacted', label: __( 'Contacted', 'marthrown-enquiry-hub' ), shown: true },
	{ value: 'quoted', label: __( 'Quoted', 'marthrown-enquiry-hub' ), shown: true },
	{ value: 'converted', label: __( 'Converted', 'marthrown-enquiry-hub' ), shown: true },
	{ value: 'lost', label: __( 'Lost', 'marthrown-enquiry-hub' ), shown: false },
	{ value: 'closed', label: __( 'Closed', 'marthrown-enquiry-hub' ), shown: false },
];

const LABEL = Object.fromEntries( STATUSES.map( ( s ) => [ s.value, s.label ] ) );

/**
 * What a range's rank is called on a bar.
 *
 * @param {number} rank 0 for the ideal dates.
 * @return {string} Short label.
 */
export function rankLabel( rank ) {
	return 0 === Number( rank )
		? __( 'Ideal', 'marthrown-enquiry-hub' )
		: sprintf(
				/* translators: %d: which alternative, counting from one. */
				__( 'Alt %d', 'marthrown-enquiry-hub' ),
				Number( rank )
		  );
}

/**
 * The bars for one enquiry, in as few lanes as stop them overlapping (an
 * alternative can share days with the ideal dates).
 *
 * @param {Array}   ranges           `{ start, end, rank }[]`.
 * @param {string}  month            `YYYY-MM`.
 * @param {number}  days             Days in the month.
 * @param {boolean} showAlternatives Whether alternatives are drawn.
 * @return {Array[]} Lanes of `{ range, startDay, endDay }`.
 */
export function laneRanges( ranges, month, days, showAlternatives ) {
	const placed = ( Array.isArray( ranges ) ? ranges : [] )
		.filter( ( r ) => showAlternatives || 0 === Number( r.rank ) )
		.map( ( range ) => ( {
			range,
			startDay: clampDay( range.start, month, days, 1 ),
			endDay: clampDay( range.end || range.start, month, days, days ),
		} ) )
		.sort( ( a, b ) => a.startDay - b.startDay || a.range.rank - b.range.rank );

	const lanes = [];

	placed.forEach( ( item ) => {
		let lane = lanes.find( ( l ) => l[ l.length - 1 ].endDay < item.startDay );

		if ( ! lane ) {
			lane = [];
			lanes.push( lane );
		}

		lane.push( item );
	} );

	return lanes;
}

/**
 * An enquirer's name, or a fallback.
 *
 * @param {Object} item Calendar item.
 * @return {string} Name.
 */
function nameOf( item ) {
	const name = `${ item.first_name || '' } ${ item.last_name || '' }`.trim();

	return name || sprintf( /* translators: %d: enquiry number */ __( 'Enquiry #%d', 'marthrown-enquiry-hub' ), item.id );
}

/**
 * @param {Object}   props
 * @param {Function} props.onOpen Called with an enquiry id to open it.
 * @return {JSX.Element} The calendar.
 */
export default function EnquiryCalendar( { onOpen } ) {
	const [ month, setMonth ] = useState( currentMonth() );
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ shown, setShown ] = useState( () =>
		Object.fromEntries( STATUSES.map( ( s ) => [ s.value, s.shown ] ) )
	);
	const [ showAlternatives, setShowAlternatives ] = useState( true );
	const [ hideTest, setHideTest ] = useState( false );

	const load = useCallback( async ( ym, hide ) => {
		setLoading( true );

		try {
			setData( await getEnquiryCalendar( ym, hide ) );
			setError( null );
		} catch ( e ) {
			setError( e );
		} finally {
			setLoading( false );
		}
	}, [] );

	useEffect( () => {
		load( month, hideTest );
	}, [ month, hideTest, load ] );

	const days = data ? Number( data.days ) || 0 : 0;
	// Bars are placed against the month the server answered for, which is the
	// month the rows belong to.
	const drawn = data && data.month ? String( data.month ) : month;
	const items = data && Array.isArray( data.items ) ? data.items : [];
	const visible = items.filter( ( item ) => shown[ item.status ] !== false );
	const today = todayInMonth( drawn );
	const todayStyle = todayColumnStyle( today, days );

	const counts = items.reduce( ( acc, item ) => {
		acc[ item.status ] = ( acc[ item.status ] || 0 ) + 1;
		return acc;
	}, {} );

	const open = ( id ) => {
		if ( onOpen ) {
			onOpen( Number( id ) );
		}
	};

	return (
		<section className="meh-calendar meh-enquiry-calendar">
			<div className="wpbs-plugin-sticky-header">
				<h1 className="wpbs-page-heading">
					{ __( 'Enquiry timeline', 'marthrown-enquiry-hub' ) }
				</h1>
				<MonthNav
					month={ month }
					onChange={ setMonth }
					onRefresh={ () => load( month, hideTest ) }
				/>
			</div>

			{ /* The key and the filter in one: each status is a tick box
			     wearing its own colour, with how many enquiries this month
			     hold it. */ }
			<fieldset className="meh-enquiry-calendar__filters">
				<legend className="meh-sr-only">
					{ __( 'Show enquiries by status', 'marthrown-enquiry-hub' ) }
				</legend>
				{ STATUSES.map( ( status ) => (
					<label
						key={ status.value }
						className={ `meh-enquiry-calendar__status meh-enq-bar--${ status.value }` }
					>
						<input
							type="checkbox"
							checked={ shown[ status.value ] !== false }
							onChange={ ( e ) =>
								setShown( ( current ) => ( {
									...current,
									[ status.value ]: e.target.checked,
								} ) )
							}
						/>
						{ status.label }
						<span className="count">{ counts[ status.value ] || 0 }</span>
					</label>
				) ) }
			</fieldset>
			<div className="meh-enquiry-calendar__options">
				<CheckboxControl
					label={ __( 'Show alternative dates', 'marthrown-enquiry-hub' ) }
					checked={ showAlternatives }
					onChange={ setShowAlternatives }
					__nextHasNoMarginBottom
				/>
				<CheckboxControl
					label={ __( 'Hide test enquiries', 'marthrown-enquiry-hub' ) }
					checked={ hideTest }
					onChange={ setHideTest }
					__nextHasNoMarginBottom
				/>
			</div>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ __( 'Could not load the enquiry calendar.', 'marthrown-enquiry-hub' ) }
				</Notice>
			) }

			{ loading && (
				<div className="meh-calendar-loading">
					<Spinner />
					{ __( 'Loading calendar…', 'marthrown-enquiry-hub' ) }
				</div>
			) }

			{ ! loading && ! error && (
				<>
					<p className="meh-calendar-swipe-hint">
						{ __( 'Swipe sideways to see the whole month.', 'marthrown-enquiry-hub' ) }
					</p>
					<div className="meh-calendar-grid-wrap meh-scroll-x">
						{ 0 === visible.length ? (
							<p className="meh-enquiry-calendar__empty">
								{ 0 === items.length
									? __( 'No enquiries have dates in this month.', 'marthrown-enquiry-hub' )
									: __( 'No enquiries match the statuses you have ticked.', 'marthrown-enquiry-hub' ) }
							</p>
						) : (
							<>
								<div className="meh-calendar-row meh-calendar-headrow">
									<div className="meh-calendar-rowhead" />
									<div className="meh-calendar-lanes" style={ todayStyle }>
										<DayGrid days={ days } month={ drawn } today={ today } weekdays />
									</div>
								</div>
								{ visible.map( ( item ) => {
									const name = nameOf( item );
									const lanes = laneRanges( item.ranges, drawn, days, showAlternatives );

									return (
										<div key={ item.id } className="meh-calendar-row" data-enquiry={ item.id }>
											<div className="meh-calendar-rowhead">
												<button
													type="button"
													className="meh-row-open meh-enquiry-calendar__name"
													onClick={ () => open( item.id ) }
												>
													{ name }
												</button>
												<span className={ `meh-badge meh-badge--${ item.status }` }>
													{ LABEL[ item.status ] || item.status }
												</span>
												{ item.is_test && (
													<span className="meh-badge meh-badge--test">
														{ __( 'Test', 'marthrown-enquiry-hub' ) }
													</span>
												) }
												{ Array.isArray( item.event_type ) && item.event_type.length > 0 && (
													<span className="meh-enquiry-calendar__type">
														{ item.event_type.join( ', ' ) }
													</span>
												) }
											</div>
											<div className="meh-calendar-lanes" style={ todayStyle }>
												{ 0 === lanes.length && (
													<div className="meh-calendar-empty">
														{ __( 'Only alternative dates this month (hidden).', 'marthrown-enquiry-hub' ) }
													</div>
												) }
												{ lanes.map( ( lane, li ) => (
													<div
														key={ li }
														className="meh-calendar-lane"
														style={ { gridTemplateColumns: `repeat(${ days }, 1fr)` } }
													>
														{ lane.map( ( placed ) => {
															const { range } = placed;
															const alternative = 0 !== Number( range.rank );
															const span = range.start === range.end
																? range.start
																: sprintf( /* translators: 1: start date, 2: end date */ __( '%1$s to %2$s', 'marthrown-enquiry-hub' ), range.start, range.end );
															const label = sprintf(
																/* translators: 1: enquirer, 2: Ideal / Alt 1, 3: dates, 4: status */
																__( '%1$s, %2$s dates %3$s, %4$s. Open the enquiry.', 'marthrown-enquiry-hub' ),
																name,
																rankLabel( range.rank ),
																span,
																LABEL[ item.status ] || item.status
															);

															return (
																<button
																	key={ `${ range.rank }-${ range.start }` }
																	type="button"
																	className={ `meh-enq-bar meh-enq-bar--${ item.status }${ alternative ? ' is-alternative' : '' }` }
																	style={ { gridColumn: `${ placed.startDay } / ${ placed.endDay + 1 }` } }
																	aria-label={ label }
																	title={ label }
																	onClick={ () => open( item.id ) }
																>
																	{ /* Short, so a one-day bar still
																	     reads; the status is the bar's
																	     colour, the row's badge and
																	     the full label. */ }
																	{ rankLabel( range.rank ) }
																</button>
															);
														} ) }
													</div>
												) ) }
											</div>
										</div>
									);
								} ) }
							</>
						) }
					</div>
				</>
			) }
		</section>
	);
}

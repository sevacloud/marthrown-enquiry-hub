/**
 * EnquiryMonthCalendar — the month calendar in the Enquiries page's sidebar
 * (Requirement 24.5), laid out like WP Booking System's own edit-calendar
 * screen: one month, weeks starting Monday, beside the list.
 *
 * Each enquiry's dates are drawn as a band across the day squares, filled in
 * its status's colour and joined from one day to the next, so a run of days
 * reads as one stay. The first day has a thick edge and rounded corner on the
 * left, the last day the same on the right, so you can see where each
 * enquiry starts and ends. Ideal dates are solid; alternative dates are
 * striped. Overlapping enquiries share the square in lanes, one above the
 * other, each keeping its lane for the whole week.
 * Choosing a day narrows the enquiry list to those enquiries; choosing it
 * again shows every date. The calendar follows the list's status tab and its
 * "Hide test enquiries" setting, so the two always describe the same set.
 *
 * Read from `GET /enquiries/calendar` — the plugin's own enquiry data, not a
 * WPBS calendar.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useCallback, useMemo } from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import usePolling from '../hooks/usePolling';
import { getEnquiryCalendar } from '../api';
import MonthNav from './MonthNav';
import { STATUSES } from './EnquiryCalendar';

/* Monday first, as WP Booking System shows it on this site. */
const WEEKDAYS = [
	__( 'Mon', 'marthrown-enquiry-hub' ),
	__( 'Tue', 'marthrown-enquiry-hub' ),
	__( 'Wed', 'marthrown-enquiry-hub' ),
	__( 'Thu', 'marthrown-enquiry-hub' ),
	__( 'Fri', 'marthrown-enquiry-hub' ),
	__( 'Sat', 'marthrown-enquiry-hub' ),
	__( 'Sun', 'marthrown-enquiry-hub' ),
];

const LABEL = Object.fromEntries( STATUSES.map( ( s ) => [ s.value, s.label ] ) );

/**
 * `YYYY-MM-DD` for a day of a month.
 *
 * @param {string} month `YYYY-MM`.
 * @param {number} day   Day of the month.
 * @return {string} Date.
 */
export function dayDate( month, day ) {
	return `${ month }-${ String( day ).padStart( 2, '0' ) }`;
}

/**
 * Which enquiries have dates on each day of the month, by status.
 *
 * A day counts an enquiry once however many of its ranges cover it, so the
 * number matches what the list shows when the day is chosen (that filter
 * matches any candidate range).
 *
 * @param {Array}  items  Calendar items (`id`, `status`, `ranges`).
 * @param {string} month  `YYYY-MM`.
 * @param {number} days   Days in the month.
 * @param {string} status `all`, or the one status the list shows.
 * @return {Object} Day number => `{ total, byStatus }`.
 */
export function enquiriesByDay( items, month, days, status = 'all' ) {
	const map = {};

	( Array.isArray( items ) ? items : [] ).forEach( ( item ) => {
		if ( 'all' !== status && item.status !== status ) {
			return;
		}

		for ( let day = 1; day <= days; day++ ) {
			const date = dayDate( month, day );
			const covered = ( item.ranges || [] ).some(
				( r ) => r.start <= date && date <= ( r.end || r.start )
			);

			if ( ! covered ) {
				continue;
			}

			if ( ! map[ day ] ) {
				map[ day ] = { total: 0, byStatus: {} };
			}

			map[ day ].total += 1;
			map[ day ].byStatus[ item.status ] = ( map[ day ].byStatus[ item.status ] || 0 ) + 1;
		}
	} );

	return map;
}

/**
 * Blank cells before day 1, for a Monday-first week.
 *
 * @param {string} month `YYYY-MM`.
 * @return {number} 0 to 6.
 */
export function leadingBlanks( month ) {
	const [ y, m ] = month.split( '-' ).map( Number );

	return ( new Date( y, m - 1, 1 ).getDay() + 6 ) % 7;
}

/**
 * The bands to draw: each candidate range clipped to the month, put in a
 * lane so that ranges sharing a day sit one above the other.
 *
 * A range keeps one lane for every day it covers (the lowest lane free on
 * its first day), so its band runs in a straight line. Each week row then
 * draws only the lanes it uses, the same in every square of that week, so
 * the bands line up across the row and a lone enquiry fills the square.
 *
 * @param {Array}  items  Calendar items (`id`, names, `status`, `ranges`).
 * @param {string} month  `YYYY-MM`.
 * @param {number} days   Days in the month.
 * @param {string} status `all`, or the one status the list shows.
 * @return {{cells:Object, weekLanes:Array}} `cells` maps a day number to its
 *         lanes (`null` where a lane is empty that day); each band is
 *         `{ id, name, status, rank, isStart, isEnd }`, `isStart`/`isEnd`
 *         true only on the range's real first/last day (not where the month
 *         cuts it off). `weekLanes[w]` is the lane count of week row `w`.
 */
export function monthLanes( items, month, days, status = 'all' ) {
	const cells = {};
	const weekLanes = [];

	if ( ! days ) {
		return { cells, weekLanes };
	}

	const first = dayDate( month, 1 );
	const last = dayDate( month, days );
	const ranges = [];

	( Array.isArray( items ) ? items : [] ).forEach( ( item ) => {
		if ( 'all' !== status && item.status !== status ) {
			return;
		}

		( item.ranges || [] ).forEach( ( r ) => {
			const start = r.start;
			const end = r.end || r.start;

			if ( ! start || end < first || start > last ) {
				return;
			}

			ranges.push( {
				item,
				rank: Number( r.rank ) || 0,
				from: start < first ? 1 : Number( start.slice( 8, 10 ) ),
				to: end > last ? days : Number( end.slice( 8, 10 ) ),
				starts: start >= first,
				ends: end <= last,
			} );
		} );
	} );

	ranges.sort(
		( a, b ) =>
			a.from - b.from ||
			b.to - a.to ||
			Number( a.item.id ) - Number( b.item.id ) ||
			a.rank - b.rank
	);

	const laneEnds = [];

	ranges.forEach( ( r ) => {
		let lane = laneEnds.findIndex( ( end ) => end < r.from );

		if ( lane < 0 ) {
			lane = laneEnds.length;
		}

		laneEnds[ lane ] = r.to;

		for ( let day = r.from; day <= r.to; day++ ) {
			if ( ! cells[ day ] ) {
				cells[ day ] = [];
			}

			cells[ day ][ lane ] = {
				id: r.item.id,
				name: enquirerName( r.item ),
				status: r.item.status,
				rank: r.rank,
				isStart: r.starts && day === r.from,
				isEnd: r.ends && day === r.to,
			};
		}
	} );

	const blanks = leadingBlanks( month );
	const weekOf = ( day ) => Math.floor( ( blanks + day - 1 ) / 7 );
	const used = [];

	// Which lanes each week row actually uses.
	Object.keys( cells ).forEach( ( key ) => {
		const week = weekOf( Number( key ) );
		used[ week ] = used[ week ] || new Set();
		cells[ key ].forEach( ( band, lane ) => band && used[ week ].add( lane ) );
	} );

	// Close up each week's unused lanes, keeping their order, so a band
	// never sits under an empty strip that only another week needed.
	Object.keys( cells ).forEach( ( key ) => {
		const week = weekOf( Number( key ) );
		const order = [ ...used[ week ] ].sort( ( a, b ) => a - b );
		const compact = order.map( ( lane ) => cells[ key ][ lane ] || null );

		while ( compact.length && ! compact[ compact.length - 1 ] ) {
			compact.pop();
		}

		cells[ key ] = compact;
		weekLanes[ week ] = order.length;
	} );

	for ( let w = 0; w <= weekOf( days ); w++ ) {
		weekLanes[ w ] = weekLanes[ w ] || 0;
	}

	return { cells, weekLanes };
}

/**
 * An enquirer's name for the calendar's spoken summary.
 *
 * @param {Object} item Calendar item.
 * @return {string} Name, or "Enquiry #id".
 */
function enquirerName( item ) {
	const name = [ item.first_name, item.last_name ]
		.map( ( part ) => ( part ? String( part ).trim() : '' ) )
		.filter( Boolean )
		.join( ' ' );

	return (
		name ||
		sprintf(
			/* translators: %d: enquiry number */
			__( 'Enquiry #%d', 'marthrown-enquiry-hub' ),
			Number( item.id ) || 0
		)
	);
}

/**
 * Who starts and who ends on a day, for that day's spoken summary.
 *
 * @param {Array} lanes The day's lanes from `monthLanes()`.
 * @return {string} e.g. "Starts: Ann Lee. Ends: Bob Roy." or ''.
 */
export function startEndSummary( lanes ) {
	const unique = ( list ) => [ ...new Set( list ) ];
	const bands = ( lanes || [] ).filter( Boolean );
	const starts = unique( bands.filter( ( b ) => b.isStart ).map( ( b ) => b.name ) );
	const ends = unique( bands.filter( ( b ) => b.isEnd ).map( ( b ) => b.name ) );
	const parts = [];

	if ( starts.length ) {
		parts.push(
			sprintf(
				/* translators: %s: names */
				__( 'Starts: %s.', 'marthrown-enquiry-hub' ),
				starts.join( ', ' )
			)
		);
	}

	if ( ends.length ) {
		parts.push(
			sprintf(
				/* translators: %s: names */
				__( 'Ends: %s.', 'marthrown-enquiry-hub' ),
				ends.join( ', ' )
			)
		);
	}

	return parts.join( ' ' );
}

/**
 * @param {Object}   props
 * @param {string}   props.month         `YYYY-MM`.
 * @param {Function} props.onMonthChange Called with a new `YYYY-MM`.
 * @param {string}   props.selected      The chosen day `YYYY-MM-DD`, or ''.
 * @param {Function} props.onSelect      Called with a day, or '' to clear.
 * @param {string}   props.status        The list's status tab.
 * @param {boolean}  props.hideTest      The list's hide-test setting.
 * @param {number}   props.refreshKey    Changes when the list re-reads.
 * @return {JSX.Element} The calendar.
 */
export default function EnquiryMonthCalendar( {
	month,
	onMonthChange,
	selected = '',
	onSelect,
	status = 'all',
	hideTest = false,
	refreshKey = 0,
} ) {
	const fetcher = useCallback(
		() => getEnquiryCalendar( month, hideTest ),
		[ month, hideTest ]
	);
	const { data, loading, error } = usePolling( fetcher, 60000, [
		month,
		hideTest,
		refreshKey,
	] );

	const drawn = data && data.month ? String( data.month ) : month;
	const days = data ? Number( data.days ) || 0 : 0;
	const byDay = useMemo(
		() => enquiriesByDay( data && data.items, drawn, days, status ),
		[ data, drawn, days, status ]
	);
	const lanes = useMemo(
		() => monthLanes( data && data.items, drawn, days, status ),
		[ data, drawn, days, status ]
	);
	const blanks = leadingBlanks( drawn );
	const now = new Date();
	const today = dayDate(
		`${ now.getFullYear() }-${ String( now.getMonth() + 1 ).padStart( 2, '0' ) }`,
		now.getDate()
	);

	return (
		<div className="meh-month">
			<div className="meh-month__head">
				<MonthNav month={ month } onChange={ onMonthChange } />
			</div>

			{ error && (
				<p className="meh-month__error">
					{ __( 'The calendar could not be loaded.', 'marthrown-enquiry-hub' ) }
				</p>
			) }

			<div className="meh-month__grid">
				<div className="meh-month__row" aria-hidden="true">
					{ WEEKDAYS.map( ( name ) => (
						<span key={ name } className="meh-month__dow">
							{ name }
						</span>
					) ) }
				</div>
				<div className="meh-month__days">
					{ Array.from( { length: blanks } ).map( ( _, i ) => (
						<span key={ `b${ i }` } className="meh-month__blank" aria-hidden="true" />
					) ) }
					{ Array.from( { length: days } ).map( ( _, i ) => {
						const day = i + 1;
						const date = dayDate( drawn, day );
						const info = byDay[ day ];
						const dayLanes = lanes.cells[ day ] || [];
						const laneCount = lanes.weekLanes[ Math.floor( ( blanks + day - 1 ) / 7 ) ] || 0;
						const edges = startEndSummary( dayLanes );
						const isSelected = selected === date;
						const parts = info
							? STATUSES.filter( ( s ) => info.byStatus[ s.value ] ).map(
									( s ) => `${ info.byStatus[ s.value ] } ${ s.label }`
							  )
							: [];
						const action = isSelected
							? __( 'Shown below. Choose again to show every date.', 'marthrown-enquiry-hub' )
							: __( 'Choose to show these enquiries.', 'marthrown-enquiry-hub' );
						const label = info
							? [
									sprintf(
										/* translators: 1: date, 2: number of enquiries, 3: by status */
										_n( '%1$s: %2$d enquiry (%3$s).', '%1$s: %2$d enquiries (%3$s).', info.total, 'marthrown-enquiry-hub' ),
										date,
										info.total,
										parts.join( ', ' )
									),
									edges,
									action,
							  ]
									.filter( Boolean )
									.join( ' ' )
							: sprintf(
									/* translators: %s: date */
									__( '%s: no enquiries.', 'marthrown-enquiry-hub' ),
									date
							  );

						return (
							<button
								key={ day }
								type="button"
								className={ `meh-month__day${ info ? ' has-enquiries' : '' }${ isSelected ? ' is-selected' : '' }${ date === today ? ' is-today' : '' }` }
								aria-label={ label }
								aria-pressed={ isSelected }
								title={ label }
								style={ laneCount ? { '--meh-lanes': laneCount } : undefined }
								onClick={ () => onSelect && onSelect( isSelected ? '' : date ) }
							>
								<span className="meh-month__num">{ day }</span>
								{ /* One band per lane, the same number in every square of
								     the week so they line up. Decoration only: the
								     button's label says it all in words. */ }
								{ laneCount > 0 && (
									<span className="meh-month__bands" aria-hidden="true">
										{ Array.from( { length: laneCount } ).map( ( _, lane ) => {
											const band = dayLanes[ lane ];

											if ( ! band ) {
												return <span key={ lane } className="meh-month__band is-empty" />;
											}

											return (
												<span
													key={ lane }
													className={ [
														'meh-month__band',
														`meh-month__band--${ band.status }`,
														band.rank > 0 ? 'is-alternative' : '',
														band.isStart ? 'is-start' : '',
														band.isEnd ? 'is-end' : '',
													]
														.filter( Boolean )
														.join( ' ' ) }
													data-enquiry={ band.id }
												/>
											);
										} ) }
									</span>
								) }
							</button>
						);
					} ) }
				</div>
			</div>

			{ loading && ! data && (
				<div className="meh-month__loading">
					<Spinner />
				</div>
			) }

			{ /* The key: the same colours as the counts, with the words. */ }
			<ul className="meh-month__legend">
				{ STATUSES.map( ( s ) => (
					<li key={ s.value }>
						<span className={ `meh-month__swatch meh-enq-bar--${ s.value }` } aria-hidden="true" />
						{ LABEL[ s.value ] }
					</li>
				) ) }
			</ul>
			<ul className="meh-month__legend meh-month__legend--shapes">
				<li>
					<span className="meh-month__swatch meh-month__swatch--solid" aria-hidden="true" />
					{ __( 'Ideal dates', 'marthrown-enquiry-hub' ) }
				</li>
				<li>
					<span className="meh-month__swatch meh-month__swatch--striped" aria-hidden="true" />
					{ __( 'Alternative dates', 'marthrown-enquiry-hub' ) }
				</li>
				<li>
					<span className="meh-month__swatch meh-month__swatch--edges" aria-hidden="true" />
					{ __( 'Thick edge: first and last day', 'marthrown-enquiry-hub' ) }
				</li>
			</ul>

			{ selected && (
				<p className="meh-month__chosen">
					{ sprintf(
						/* translators: %s: date */
						__( 'Showing enquiries with dates on %s.', 'marthrown-enquiry-hub' ),
						selected
					) }{ ' ' }
					<button type="button" className="button" onClick={ () => onSelect && onSelect( '' ) }>
						{ __( 'Show every date', 'marthrown-enquiry-hub' ) }
					</button>
				</p>
			) }
		</div>
	);
}

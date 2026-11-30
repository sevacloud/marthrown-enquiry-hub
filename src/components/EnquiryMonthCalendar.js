/**
 * EnquiryMonthCalendar — the month calendar in the Enquiries page's sidebar
 * (Requirement 24.5), laid out like WP Booking System's own edit-calendar
 * screen: one month, weeks starting Monday, beside the list.
 *
 * Each day shows how many enquiries have candidate dates on it (ideal or
 * alternative), with one small count per status in that status's colour.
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
						const isSelected = selected === date;
						const parts = info
							? STATUSES.filter( ( s ) => info.byStatus[ s.value ] ).map(
									( s ) => `${ info.byStatus[ s.value ] } ${ s.label }`
							  )
							: [];
						const label = info
							? sprintf(
									/* translators: 1: date, 2: number of enquiries, 3: by status, 4: what choosing does */
									_n( '%1$s: %2$d enquiry (%3$s). %4$s', '%1$s: %2$d enquiries (%3$s). %4$s', info.total, 'marthrown-enquiry-hub' ),
									date,
									info.total,
									parts.join( ', ' ),
									isSelected
										? __( 'Shown below. Choose again to show every date.', 'marthrown-enquiry-hub' )
										: __( 'Choose to show these enquiries.', 'marthrown-enquiry-hub' )
							  )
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
								onClick={ () => onSelect && onSelect( isSelected ? '' : date ) }
							>
								<span className="meh-month__num">{ day }</span>
								{ info && (
									<span className="meh-month__counts" aria-hidden="true">
										{ STATUSES.filter( ( s ) => info.byStatus[ s.value ] ).map( ( s ) => (
											<span key={ s.value } className={ `meh-month__count meh-enq-bar--${ s.value }` }>
												{ info.byStatus[ s.value ] }
											</span>
										) ) }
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

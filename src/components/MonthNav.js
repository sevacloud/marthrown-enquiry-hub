/**
 * MonthNav — previous / month / year / next / Refresh, for a calendar's
 * green header bar. Shared by the booking calendar and the enquiry calendar,
 * so the two move through months the same way.
 */
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { MONTH_NAMES, shiftMonth, yearOptions } from './CalendarView';

/**
 * @param {Object}   props
 * @param {string}   props.month     `YYYY-MM`.
 * @param {Function} props.onChange  Called with the new `YYYY-MM`.
 * @param {Function} props.onRefresh Re-reads the month; no Refresh button when omitted.
 * @return {JSX.Element} The controls.
 */
export default function MonthNav( { month, onChange, onRefresh } ) {
	const [ shownYear, shownMonth ] = month.split( '-' ).map( Number );

	return (
		<div className="meh-calendar-nav">
			<Button
				className="meh-calendar-nav__arrow"
				label={ __( 'Previous month', 'marthrown-enquiry-hub' ) }
				onClick={ () => onChange( shiftMonth( month, -1 ) ) }
			>
				‹
			</Button>
			<span className="meh-calendar-month">
				<select
					aria-label={ __( 'Month', 'marthrown-enquiry-hub' ) }
					value={ shownMonth }
					onChange={ ( e ) =>
						onChange(
							`${ shownYear }-${ String( e.target.value ).padStart( 2, '0' ) }`
						)
					}
				>
					{ MONTH_NAMES.map( ( name, i ) => (
						<option key={ i } value={ i + 1 }>
							{ name }
						</option>
					) ) }
				</select>
				<select
					aria-label={ __( 'Year', 'marthrown-enquiry-hub' ) }
					value={ shownYear }
					onChange={ ( e ) =>
						onChange(
							`${ e.target.value }-${ String( shownMonth ).padStart( 2, '0' ) }`
						)
					}
				>
					{ yearOptions( shownYear ).map( ( y ) => (
						<option key={ y } value={ y }>
							{ y }
						</option>
					) ) }
				</select>
			</span>
			<Button
				className="meh-calendar-nav__arrow"
				label={ __( 'Next month', 'marthrown-enquiry-hub' ) }
				onClick={ () => onChange( shiftMonth( month, 1 ) ) }
			>
				›
			</Button>
			{ onRefresh && (
				<Button
					variant="secondary"
					className="meh-calendar-refresh"
					onClick={ onRefresh }
				>
					{ __( 'Refresh', 'marthrown-enquiry-hub' ) }
				</Button>
			) }
		</div>
	);
}

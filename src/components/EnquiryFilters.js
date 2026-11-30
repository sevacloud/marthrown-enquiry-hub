/**
 * EnquiryFilters — search / date range / test-record controls for event enquiries.
 *
 * Renders bare, as a run of inline controls: `HubTable`'s toolbar row is what
 * lays them out and adds the Export CSV link, matching the search section
 * `BookingsManager` renders through the same slot.
 *
 * Status is chosen via the tabs in EnquiryManager, so it isn't duplicated here.
 *
 * Two independent date ranges live side by side: `from`/`to` bound when the
 * enquiry was received (Requirements 12.5, 12.6), while `date_from`/`date_to`
 * bound the candidate dates the enquirer asked for (Requirement 12.7). The
 * candidate-date filter applies only when both ends are supplied — the API
 * ignores a half-open range and returns a warning naming the missing end
 * (Requirement 12.8), so nothing here has to guess at the other end.
 *
 * The hide-test checkbox starts unticked, leaving `hide_test` falsy so test
 * enquiries are listed until the user asks for them to be hidden (Requirement
 * 17.6). A checkbox rather than a toggle switch, matching "Hide past bookings"
 * on the bookings list — the two are the same kind of control and read
 * oddly as two different ones.
 */
import { __ } from '@wordpress/i18n';
import { CheckboxControl } from '@wordpress/components';
import DateRangeInputs from './DateRangeInputs';

export default function EnquiryFilters( { filters, onChange, eventTypes = [] } ) {
	const update = ( key ) => ( value ) =>
		onChange( { ...filters, [ key ]: value, page: 1 } );

	return (
		<>
			<input
				type="search"
				placeholder={ __(
					'Name, email, phone, note, event type',
					'marthrown-enquiry-hub'
				) }
				value={ filters.s || '' }
				onChange={ ( e ) => update( 's' )( e.target.value ) }
			/>
			{ /* The event types stored on any enquiry, A to Z, so a type
			     since removed from Settings can still be found
			     (Requirement 12.19). */ }
			<label className="meh-date-label">
				{ __( 'Filter by event type', 'marthrown-enquiry-hub' ) }
				<select
					value={ filters.event_type || '' }
					onChange={ ( e ) => update( 'event_type' )( e.target.value ) }
				>
					<option value="">
						{ __( 'All event types', 'marthrown-enquiry-hub' ) }
					</option>
					{ eventTypes.map( ( type ) => (
						<option key={ type } value={ type }>
							{ type }
						</option>
					) ) }
				</select>
			</label>
			{ /* Each pair keeps its end on or after its start, and says
			     so if it is not (Requirement 3.20). */ }
			<DateRangeInputs
				start={ filters.from || '' }
				end={ filters.to || '' }
				startLabel={ __( 'From', 'marthrown-enquiry-hub' ) }
				endLabel={ __( 'To', 'marthrown-enquiry-hub' ) }
				onChange={ ( range ) =>
					onChange( {
						...filters,
						from: range.start,
						to: range.end,
						page: 1,
					} )
				}
			/>
			<DateRangeInputs
				start={ filters.date_from || '' }
				end={ filters.date_to || '' }
				startLabel={ __(
					'Candidate dates from',
					'marthrown-enquiry-hub'
				) }
				endLabel={ __( 'Candidate dates to', 'marthrown-enquiry-hub' ) }
				onChange={ ( range ) =>
					onChange( {
						...filters,
						date_from: range.start,
						date_to: range.end,
						page: 1,
					} )
				}
			/>
			<CheckboxControl
				label={ __( 'Hide test enquiries', 'marthrown-enquiry-hub' ) }
				checked={ !! filters.hide_test }
				onChange={ ( value ) => update( 'hide_test' )( !! value ) }
				__nextHasNoMarginBottom
			/>
		</>
	);
}

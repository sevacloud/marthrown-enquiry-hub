/**
 * BookingHandoff component tests.
 *
 * **Validates: Requirement 14.18**
 */
import { render, screen } from '@testing-library/react';
import BookingHandoff from './BookingHandoff';

const BOOKING = {
	booking_id: 5012,
	calendar_id: 3,
	start_date: '2026-08-16',
	end_date: '2026-08-17',
	edit_url:
		'https://example.test/wp-admin/admin.php?page=wpbs-calendars&subpage=edit-calendar&calendar_id=3&booking_id=5012',
	warnings: [],
};

describe( 'BookingHandoff', () => {
	it( 'shows the booking number, calendar and dates, the payment line and the WPBS button', () => {
		render( <BookingHandoff booking={ BOOKING } calendar="Full Site" fresh /> );

		expect( screen.getByText( 'Booking created' ) ).toBeTruthy();
		expect( screen.getByText( 'Booking number: #5012' ) ).toBeTruthy();
		expect( screen.getByText( 'Calendar: Full Site' ) ).toBeTruthy();
		expect( screen.getByText( 'Dates: 2026-08-16 to 2026-08-17' ) ).toBeTruthy();
		expect(
			screen.getByText( 'Add the price and payment details in WPBS.' )
		).toBeTruthy();

		const open = screen.getByRole( 'link', { name: 'Open booking in WPBS' } );

		expect( open.getAttribute( 'href' ) ).toBe( BOOKING.edit_url );
		expect( open.className ).toContain( 'button-primary' );
		expect( open.getAttribute( 'target' ) ).toBe( '_blank' );
	} );

	it( 'lists conversion warnings in plain English', () => {
		render(
			<BookingHandoff
				booking={ {
					...BOOKING,
					warnings: [ 'meh_booking_date_not_blocked', 'something_new' ],
				} }
				fresh
			/>
		);

		expect(
			screen.getByText(
				'The dates could not be blocked on the calendar. Please block them in WPBS.'
			)
		).toBeTruthy();
		// An unknown code is still shown rather than hidden.
		expect( screen.getByText( 'something_new' ) ).toBeTruthy();
	} );

	it( 'on an enquiry converted earlier, keeps the link and leaves out what it does not know', () => {
		render(
			<BookingHandoff
				booking={ { booking_id: 5012, edit_url: BOOKING.edit_url } }
			/>
		);

		expect( screen.getByText( 'Booking' ) ).toBeTruthy();
		expect( screen.queryByText( 'Booking created' ) ).toBeNull();
		expect( screen.queryByText( /^Calendar:/ ) ).toBeNull();
		expect( screen.queryByText( /^Dates:/ ) ).toBeNull();
		expect(
			screen.getByRole( 'link', { name: 'Open booking in WPBS' } ).getAttribute( 'href' )
		).toBe( BOOKING.edit_url );
	} );

	it( 'says how to find the booking when no link is known, and renders nothing without a booking', () => {
		render( <BookingHandoff booking={ { booking_id: 5012 } } /> );

		expect( screen.queryByRole( 'link' ) ).toBeNull();
		expect(
			screen.getByText( 'Find this booking in WPBS by its number.' )
		).toBeTruthy();

		const empty = render( <BookingHandoff booking={ { booking_id: 0 } } /> );
		expect( empty.container.innerHTML ).toBe( '' );
	} );
} );

describe( 'BookingHandoff quoted price (Requirement 25.8)', () => {
	it( 'says the quoted price and to add it in WPBS', () => {
		const { container } = render(
			<BookingHandoff booking={ BOOKING } quotedPrice="£1,250.00" fresh />
		);

		expect( container.querySelector( '.meh-handoff__price' ).textContent ).toBe(
			'Quoted price £1,250.00. Add this in WPBS.'
		);
		expect( screen.queryByText( 'Quote changed after booking was made' ) ).toBeNull();
		// The payment line is still there: the price is typed into WPBS by hand.
		expect( screen.getByText( 'Add the price and payment details in WPBS.' ) ).toBeTruthy();
	} );

	it( 'says when the quote changed after the booking was made', () => {
		render( <BookingHandoff booking={ BOOKING } quotedPrice="£1,400.00" quoteChanged /> );

		expect( screen.getByText( 'Quote changed after booking was made' ) ).toBeTruthy();
	} );

	it( 'shows no price line when there is no quote, never £0.00', () => {
		const { container } = render( <BookingHandoff booking={ BOOKING } fresh /> );

		expect( container.querySelector( '.meh-handoff__price' ) ).toBeNull();
		expect( container.textContent ).not.toContain( '£' );
	} );
} );


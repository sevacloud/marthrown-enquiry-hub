/**
 * BookingsManager component test.
 *
 * Converting an enquiry into a booking is initiated from the enquiry, not from
 * the bookings list, so the list carries no convert control. Asserted as an
 * absence over the whole rendered screen rather than over one region, since a
 * convert control reappearing anywhere on it would be the regression.
 *
 * **Validates: Requirement 14.12**
 */
import { act, render, screen, waitFor, fireEvent } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { respondWith } from '../testing/apiFetchMock';
import BookingsManager, { BookingQuote } from './BookingsManager';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const BOOKINGS = {
	items: [
		{
			id: 41,
			calendar: 'Bunkhouse',
			guest: 'Ada Lovelace',
			start_date: '2026-05-01',
			end_date: '2026-05-03',
			stay_length: '2 nights',
			status: 'accepted',
			view_url: 'https://example.test/wp-admin/booking=41',
		},
	],
	counts: { all: 1, accepted: 1 },
	available: true,
	total: 1,
	total_pages: 1,
};

beforeEach( () => {
	apiFetch.mockReset();

	// The export link is built from the values the admin page localises.
	window.mehData = {
		exportBase: 'https://example.test/wp-admin/admin-post.php',
		exportAction: 'meh_export_bookings',
		exportNonce: 'nonce',
	};
} );

describe( 'BookingsManager', () => {
	it( 'renders no convert control', async () => {
		apiFetch.mockImplementation(
			respondWith( {
				'GET bookings': () => BOOKINGS,
				'GET calendars': () => ( { available: true, calendars: [] } ),
			} )
		);

		const { container } = render( <BookingsManager /> );

		await waitFor( () =>
			expect( screen.getByText( 'Ada Lovelace' ) ).toBeTruthy()
		);

		const controls = [
			...container.querySelectorAll( 'button, a, select, input' ),
		].map( ( control ) => control.textContent + ' ' + control.className );

		expect(
			controls.filter( ( label ) => /convert/i.test( label ) )
		).toEqual( [] );

		expect( screen.queryByText( /convert/i ) ).toBeNull();
	} );
} );

/**
 * Two bookings: one nobody has acknowledged, one already seen.
 */
const WITH_NEW = {
	items: [
		{
			id: 52,
			calendar_id: 3,
			calendar: 'Yurt',
			guest: 'Grace Hopper',
			start_date: '2026-06-01',
			end_date: '2026-06-03',
			stay_length: '2 nights',
			status: 'accepted',
			acknowledged: false,
			acknowledged_at: null,
			view_url: 'https://example.test/wp-admin/booking=52',
		},
		{
			...BOOKINGS.items[ 0 ],
			acknowledged: true,
			acknowledged_at: '2026-01-01 09:00:00',
		},
	],
	counts: { all: 2, accepted: 2, unacknowledged: 1 },
	available: true,
};

describe( 'BookingsManager acknowledgement (Requirement 20)', () => {
	it( 'highlights an unacknowledged booking, says New, and offers Acknowledge on it alone', async () => {
		apiFetch.mockImplementation(
			respondWith( {
				'GET bookings': () => WITH_NEW,
				'GET calendars': () => ( { available: true, calendars: [] } ),
			} )
		);

		const { container } = render( <BookingsManager /> );

		await waitFor( () =>
			expect( screen.getByText( 'Grace Hopper' ) ).toBeTruthy()
		);

		const highlighted = [ ...container.querySelectorAll( 'tr.is-new' ) ];
		expect( highlighted ).toHaveLength( 1 );
		expect( highlighted[ 0 ].textContent ).toContain( 'Grace Hopper' );
		expect( highlighted[ 0 ].textContent ).toContain( 'New' );

		expect(
			screen.getAllByRole( 'button', { name: 'Acknowledge' } )
		).toHaveLength( 1 );
		expect( screen.getByText( '1 to acknowledge' ) ).toBeTruthy();
	} );

	it( 'updates the row at once on Acknowledge, keeps it on screen, and POSTs to the acknowledge route', async () => {
		const onUnacknowledged = jest.fn();
		const posted = jest.fn( () => ( {
			id: 52,
			acknowledged: true,
			acknowledged_at: '2026-06-01 10:00:00',
			acknowledged_by: 1,
		} ) );

		apiFetch.mockImplementation(
			respondWith( {
				'GET bookings': () => WITH_NEW,
				'GET calendars': () => ( { available: true, calendars: [] } ),
				'POST bookings/52/acknowledge': posted,
			} )
		);

		const { container } = render(
			<BookingsManager onUnacknowledged={ onUnacknowledged } />
		);

		await waitFor( () =>
			expect( onUnacknowledged ).toHaveBeenLastCalledWith( 1 )
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'Acknowledge' } ) );

		// Straight away, before any reread of the list.
		expect( container.querySelectorAll( 'tr.is-new' ) ).toHaveLength( 0 );
		expect( screen.queryByRole( 'button', { name: 'Acknowledge' } ) ).toBeNull();
		expect( screen.getByText( 'Grace Hopper' ) ).toBeTruthy();
		expect( screen.queryByText( '1 to acknowledge' ) ).toBeNull();

		await waitFor( () => expect( posted ).toHaveBeenCalledTimes( 1 ) );
		await waitFor( () =>
			expect( onUnacknowledged ).toHaveBeenLastCalledWith( 0 )
		);
	} );

	it( 'puts the row back and says so when acknowledging fails', async () => {
		apiFetch.mockImplementation(
			respondWith( {
				'GET bookings': () => WITH_NEW,
				'GET calendars': () => ( { available: true, calendars: [] } ),
				'POST bookings/52/acknowledge': () => {
					throw new Error( 'nope' );
				},
			} )
		);

		const { container } = render( <BookingsManager /> );

		await waitFor( () =>
			expect( screen.getByText( 'Grace Hopper' ) ).toBeTruthy()
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'Acknowledge' } ) );

		// Shown in the notice and announced to screen readers, hence "all".
		await waitFor( () =>
			expect(
				screen.getAllByText(
					'That booking could not be marked as seen. Please try again.'
				).length
			).toBeGreaterThan( 0 )
		);
		expect( container.querySelectorAll( 'tr.is-new' ) ).toHaveLength( 1 );
	} );
} );

describe( 'BookingsManager date filter (Requirement 3.20)', () => {
	it( 'keeps the To date on or after the From date', async () => {
		apiFetch.mockImplementation(
			respondWith( {
				'GET bookings': () => BOOKINGS,
				'GET calendars': () => ( { available: true, calendars: [] } ),
			} )
		);

		render( <BookingsManager /> );

		await waitFor( () =>
			expect( screen.getByText( 'Ada Lovelace' ) ).toBeTruthy()
		);

		fireEvent.change( screen.getByLabelText( 'From' ), {
			target: { value: '2026-05-10' },
		} );
		expect( screen.getByLabelText( 'To' ).getAttribute( 'min' ) ).toBe( '2026-05-10' );

		fireEvent.change( screen.getByLabelText( 'To' ), {
			target: { value: '2026-05-01' },
		} );
		expect( screen.getByLabelText( 'To' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		// Let the reads the filter changes started settle inside the test.
		await act( async () => {} );
	} );
} );

describe( 'BookingsManager quoted price (Requirement 25.8)', () => {
	it( 'shows the price from the booking\'s enquiry, and nothing for a booking made in WPBS', async () => {
		apiFetch.mockImplementation(
			respondWith( {
				'GET bookings': () => ( {
					...BOOKINGS,
					items: [
						{ ...BOOKINGS.items[ 0 ], enquiry_id: 9, quoted_price: '£1,250.00', quoted_price_pence: 125000 },
						{ ...BOOKINGS.items[ 0 ], id: 42, guest: 'Walk In', enquiry_id: 0, quoted_price: '', quoted_price_pence: null },
					],
				} ),
				'GET calendars': () => ( { available: true, calendars: [] } ),
			} )
		);

		const { container } = render( <BookingsManager /> );

		await waitFor( () => expect( screen.getByText( 'Walk In' ) ).toBeTruthy() );

		const cells = [ ...container.querySelectorAll( 'td.meh-cell--quoted_price' ) ];

		expect( cells[ 0 ].getAttribute( 'data-label' ) ).toBe( 'Quoted price' );
		expect( cells[ 0 ].textContent ).toBe( '£1,250.00' );
		expect( cells[ 1 ].textContent ).toBe( '—No quoted price' );
	} );

	it( 'says when the quote changed after the booking was made', () => {
		render(
			<BookingQuote
				row={ { quoted_price: '£1,400.00', quote_changed_after_booking: true } }
			/>
		);

		expect( screen.getByText( '£1,400.00' ) ).toBeTruthy();
		expect( screen.getByText( 'Quote changed after booking was made' ) ).toBeTruthy();
	} );
} );


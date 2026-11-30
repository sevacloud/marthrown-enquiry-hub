/**
 * EnquiryCalendar component tests (Requirement 24).
 */
import { act, render, screen, fireEvent, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { respondWith } from '../testing/apiFetchMock';
import EnquiryCalendar, { laneRanges, rankLabel } from './EnquiryCalendar';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const MONTH = {
	month: '2026-08',
	days: 31,
	items: [
		{
			id: 41,
			first_name: 'TEST_Ada',
			last_name: 'Lovelace',
			status: 'new',
			is_test: true,
			booking_id: 0,
			event_type: [ 'Wedding' ],
			ranges: [
				{ start: '2026-08-14', end: '2026-08-16', rank: 0 },
				{ start: '2026-08-15', end: '2026-08-17', rank: 1 },
			],
		},
		{
			id: 35,
			first_name: 'TEST_Katherine',
			last_name: 'Johnson',
			status: 'quoted',
			is_test: true,
			booking_id: 0,
			event_type: [],
			ranges: [ { start: '2026-07-30', end: '2026-08-02', rank: 0 } ],
		},
		{
			id: 30,
			first_name: 'TEST_Hedy',
			last_name: 'Lamarr',
			status: 'lost',
			is_test: true,
			booking_id: 0,
			event_type: [ 'Party' ],
			ranges: [ { start: '2026-08-20', end: '2026-08-20', rank: 0 } ],
		},
	],
};

let requested = [];

async function renderCalendar( props = {}, body = MONTH ) {
	requested = [];
	apiFetch.mockImplementation(
		respondWith( {
			'GET enquiries/calendar': ( options ) => {
				requested.push( String( options.path ) );
				return body;
			},
		} )
	);

	const rendered = render( <EnquiryCalendar { ...props } /> );

	await act( async () => {} );

	return rendered;
}

beforeEach( () => apiFetch.mockReset() );

describe( 'EnquiryCalendar', () => {
	it( 'shows one row per enquiry with its status in words, and hides Lost and Closed to begin with', async () => {
		const { container } = await renderCalendar();

		const rows = [ ...container.querySelectorAll( '.meh-calendar-row[data-enquiry]' ) ].map(
			( row ) => row.getAttribute( 'data-enquiry' )
		);

		expect( rows ).toEqual( [ '41', '35' ] );
		expect( screen.getByText( 'TEST_Ada Lovelace' ) ).toBeTruthy();
		expect( screen.getByText( 'Wedding' ) ).toBeTruthy();
		expect( screen.queryByText( 'TEST_Hedy Lamarr' ) ).toBeNull();

		// Lost is one tick away.
		fireEvent.click( screen.getByLabelText( /^Lost/ ) );
		expect( screen.getByText( 'TEST_Hedy Lamarr' ) ).toBeTruthy();
	} );

	it( 'draws the ideal dates solid and the alternatives outlined, each labelled, and can hide alternatives', async () => {
		const { container } = await renderCalendar();

		const ada = container.querySelector( '[data-enquiry="41"]' );
		const bars = [ ...ada.querySelectorAll( '.meh-enq-bar' ) ];

		expect( bars.map( ( b ) => b.textContent ) ).toEqual( [ 'Ideal', 'Alt 1' ] );
		expect( bars[ 0 ].classList.contains( 'is-alternative' ) ).toBe( false );
		expect( bars[ 1 ].classList.contains( 'is-alternative' ) ).toBe( true );
		expect( bars[ 0 ].getAttribute( 'aria-label' ) ).toBe(
			'TEST_Ada Lovelace, Ideal dates 2026-08-14 to 2026-08-16, New. Open the enquiry.'
		);
		// Day 14 to day 16 of the month.
		expect( bars[ 0 ].style.gridColumn ).toBe( '14 / 17' );

		fireEvent.click( screen.getByLabelText( 'Show alternative dates' ) );

		expect( container.querySelectorAll( '[data-enquiry="41"] .meh-enq-bar' ) ).toHaveLength( 1 );
	} );

	it( 'opens the enquiry from its bar or its name', async () => {
		const onOpen = jest.fn();
		const { container } = await renderCalendar( { onOpen } );

		fireEvent.click( container.querySelector( '[data-enquiry="35"] .meh-enq-bar' ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'TEST_Ada Lovelace' } ) );

		expect( onOpen.mock.calls ).toEqual( [ [ 35 ], [ 41 ] ] );
	} );

	it( 'asks for another month, and for test enquiries to be left out', async () => {
		await renderCalendar();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Next month' } ) );
		} );
		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Hide test enquiries' ) );
		} );

		expect( requested.some( ( path ) => /hide_test=1/.test( path ) ) ).toBe( true );
		expect( new Set( requested.map( ( path ) => ( path.match( /month=([0-9-]+)/ ) || [] )[ 1 ] ) ).size ).toBeGreaterThan( 1 );
	} );

	it( 'says so when a month has no enquiry dates', async () => {
		await renderCalendar( {}, { month: '2026-08', days: 31, items: [] } );

		expect( screen.getByText( 'No enquiries have dates in this month.' ) ).toBeTruthy();
	} );
} );

describe( 'laneRanges and rankLabel', () => {
	it( 'clips ranges to the month and puts overlapping ones in separate lanes', () => {
		const lanes = laneRanges(
			[
				{ start: '2026-07-30', end: '2026-08-02', rank: 0 },
				{ start: '2026-08-01', end: '2026-08-03', rank: 1 },
				{ start: '2026-08-10', end: '2026-09-04', rank: 2 },
			],
			'2026-08',
			31,
			true
		);

		expect( lanes.map( ( lane ) => lane.map( ( p ) => [ p.startDay, p.endDay ] ) ) ).toEqual( [
			[ [ 1, 2 ], [ 10, 31 ] ],
			[ [ 1, 3 ] ],
		] );
		expect( laneRanges( [ { start: '2026-08-01', end: '2026-08-01', rank: 1 } ], '2026-08', 31, false ) ).toEqual( [] );
		expect( rankLabel( 0 ) ).toBe( 'Ideal' );
		expect( rankLabel( 2 ) ).toBe( 'Alt 2' );
	} );
} );

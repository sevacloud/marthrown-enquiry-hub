/**
 * EnquiryMonthCalendar tests (Requirement 24.5).
 */
import { act, render, screen, fireEvent } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { respondWith } from '../testing/apiFetchMock';
import EnquiryMonthCalendar, { enquiriesByDay, leadingBlanks, dayDate } from './EnquiryMonthCalendar';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const ITEMS = [
	{ id: 1, status: 'new', ranges: [ { start: '2026-08-14', end: '2026-08-16', rank: 0 }, { start: '2026-08-16', end: '2026-08-17', rank: 1 } ] },
	{ id: 2, status: 'quoted', ranges: [ { start: '2026-07-30', end: '2026-08-02', rank: 0 } ] },
	{ id: 3, status: 'new', ranges: [ { start: '2026-08-16', end: '2026-08-16', rank: 0 } ] },
];

describe( 'enquiriesByDay', () => {
	it( 'counts each enquiry once per day it has any range on, by status', () => {
		const map = enquiriesByDay( ITEMS, '2026-08', 31 );

		expect( map[ 1 ] ).toEqual( { total: 1, byStatus: { quoted: 1 } } );
		expect( map[ 16 ] ).toEqual( { total: 2, byStatus: { new: 2 } } ); // id 1 twice over, counted once
		expect( map[ 17 ] ).toEqual( { total: 1, byStatus: { new: 1 } } );
		expect( map[ 3 ] ).toBeUndefined();
	} );

	it( 'follows the list\'s single-status tab', () => {
		const map = enquiriesByDay( ITEMS, '2026-08', 31, 'quoted' );

		expect( Object.keys( map ) ).toEqual( [ '1', '2' ] );
	} );

	it( 'starts weeks on Monday', () => {
		expect( leadingBlanks( '2026-08' ) ).toBe( 5 ); // 1 August 2026 is a Saturday
		expect( leadingBlanks( '2026-06' ) ).toBe( 0 ); // 1 June 2026 is a Monday
		expect( dayDate( '2026-08', 3 ) ).toBe( '2026-08-03' );
	} );
} );

describe( 'EnquiryMonthCalendar', () => {
	async function renderMonth( props = {} ) {
		apiFetch.mockImplementation(
			respondWith( {
				'GET enquiries/calendar': () => ( { month: '2026-08', days: 31, items: ITEMS } ),
			} )
		);

		const rendered = render(
			<EnquiryMonthCalendar month="2026-08" onMonthChange={ () => {} } { ...props } />
		);

		await act( async () => {} );

		return rendered;
	}

	it( 'shows the counts per status on each day, with a spoken summary', async () => {
		const { container } = await renderMonth();

		const day16 = screen.getByRole( 'button', { name: /^2026-08-16: 2 enquiries \(2 New\)/ } );
		expect( day16.querySelector( '.meh-month__count.meh-enq-bar--new' ).textContent ).toBe( '2' );
		expect( container.querySelectorAll( '.meh-month__blank' ) ).toHaveLength( 5 );
		expect( screen.getByRole( 'button', { name: '2026-08-05: no enquiries.' } ) ).toBeTruthy();
	} );

	it( 'chooses a day, and choosing it again clears it', async () => {
		const onSelect = jest.fn();
		const { rerender } = await renderMonth( { onSelect } );

		fireEvent.click( screen.getByRole( 'button', { name: /^2026-08-14:/ } ) );
		expect( onSelect ).toHaveBeenLastCalledWith( '2026-08-14' );

		rerender( <EnquiryMonthCalendar month="2026-08" onMonthChange={ () => {} } onSelect={ onSelect } selected="2026-08-14" /> );

		const chosen = screen.getByRole( 'button', { name: /^2026-08-14:/ } );
		expect( chosen.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( screen.getByText( /Showing enquiries with dates on 2026-08-14/ ) ).toBeTruthy();

		fireEvent.click( chosen );
		expect( onSelect ).toHaveBeenLastCalledWith( '' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Show every date' } ) );
		expect( onSelect ).toHaveBeenLastCalledWith( '' );
	} );
} );

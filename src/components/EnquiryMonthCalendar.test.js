/**
 * EnquiryMonthCalendar tests (Requirement 24.5).
 */
import { act, render, screen, fireEvent } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { respondWith } from '../testing/apiFetchMock';
import EnquiryMonthCalendar, { enquiriesByDay, leadingBlanks, dayDate, monthLanes, startEndSummary } from './EnquiryMonthCalendar';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const ITEMS = [
	{ id: 1, first_name: 'Ann', last_name: 'Lee', status: 'new', ranges: [ { start: '2026-08-14', end: '2026-08-16', rank: 0 }, { start: '2026-08-16', end: '2026-08-17', rank: 1 } ] },
	{ id: 2, status: 'quoted', ranges: [ { start: '2026-07-30', end: '2026-08-02', rank: 0 } ] },
	{ id: 3, first_name: 'Bob', status: 'new', ranges: [ { start: '2026-08-16', end: '2026-08-16', rank: 0 } ] },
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

describe( 'monthLanes', () => {
	it( 'joins each range into one lane, marking only its real first and last day', () => {
		const { cells, weekLanes } = monthLanes( ITEMS, '2026-08', 31 );

		// id 2 runs from July: no start edge on 1 August, an end edge on the 2nd.
		expect( cells[ 1 ][ 0 ] ).toMatchObject( { id: 2, status: 'quoted', isStart: false, isEnd: false } );
		expect( cells[ 2 ][ 0 ] ).toMatchObject( { id: 2, isStart: false, isEnd: true } );

		// id 1's ideal range: 14 (start) - 15 - 16 (end), the same lane throughout.
		const lane = cells[ 14 ].findIndex( ( b ) => b && 1 === b.id );
		expect( cells[ 14 ][ lane ] ).toMatchObject( { isStart: true, isEnd: false, rank: 0, name: 'Ann Lee' } );
		expect( cells[ 15 ][ lane ] ).toMatchObject( { id: 1, isStart: false, isEnd: false } );
		expect( cells[ 16 ][ lane ] ).toMatchObject( { id: 1, rank: 0, isEnd: true } );

		// The 16th is shared three ways, so its week draws three lanes.
		expect( cells[ 16 ].filter( Boolean ) ).toHaveLength( 3 );
		expect( weekLanes[ Math.floor( ( 5 + 16 - 1 ) / 7 ) ] ).toBe( 3 );
		expect( cells[ 5 ] ).toBeUndefined();

		// The quoted stay is alone in its week, so it takes the whole square.
		expect( weekLanes[ 0 ] ).toBe( 1 );
		expect( weekLanes[ 4 ] ).toBe( 0 );
	} );

	it( 'follows the list\'s single-status tab', () => {
		const { cells } = monthLanes( ITEMS, '2026-08', 31, 'quoted' );

		expect( Object.keys( cells ) ).toEqual( [ '1', '2' ] );
	} );

	it( 'never puts two bands in one lane on one day, and keeps each range in one unbroken lane within a week', () => {
		let seed = 7;
		const rand = ( n ) => {
			seed = ( seed * 1103515245 + 12345 ) % 2147483648;
			return seed % n;
		};

		for ( let run = 0; run < 200; run++ ) {
			const items = Array.from( { length: 1 + rand( 8 ) } ).map( ( _, i ) => ( {
				id: i + 1,
				status: [ 'new', 'contacted', 'quoted' ][ rand( 3 ) ],
				ranges: Array.from( { length: 1 + rand( 3 ) } ).map( ( __, rank ) => {
					const from = rand( 40 ) - 5; // some start in July
					const to = from + rand( 10 );
					const date = ( d ) => ( d < 1 ? `2026-07-${ 31 + d }` : d > 30 ? `2026-10-${ String( d - 30 ).padStart( 2, '0' ) }` : dayDate( '2026-09', d ) );
					return { start: date( from ), end: date( to ), rank };
				} ),
			} ) );

			const { cells, weekLanes } = monthLanes( items, '2026-09', 30 );
			const seen = {};

			Object.entries( cells ).forEach( ( [ day, lanes ] ) => {
				const week = Math.floor( ( leadingBlanks( '2026-09' ) + Number( day ) - 1 ) / 7 );
				expect( lanes.length ).toBeLessThanOrEqual( weekLanes[ week ] );

				lanes.forEach( ( band, lane ) => {
					if ( ! band ) {
						return;
					}
					const key = `${ band.id }:${ band.rank }:${ week }`;
					seen[ key ] = seen[ key ] || { lane, days: [] };
					expect( seen[ key ].lane ).toBe( lane );
					seen[ key ].days.push( Number( day ) );
				} );
			} );

			// Each range's days run on without a gap.
			Object.values( seen ).forEach( ( { days } ) => {
				days.sort( ( a, b ) => a - b );
				expect( days[ days.length - 1 ] - days[ 0 ] + 1 ).toBe( days.length );
			} );
		}
	} );

	it( 'says who starts and who ends on a day', () => {
		const { cells } = monthLanes( ITEMS, '2026-08', 31 );

		expect( startEndSummary( cells[ 16 ] ) ).toBe( 'Starts: Ann Lee, Bob. Ends: Ann Lee, Bob.' );
		expect( startEndSummary( cells[ 15 ] ) ).toBe( '' );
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

	it( 'fills each day with joined bands per enquiry, with a spoken summary', async () => {
		const { container } = await renderMonth();

		const day16 = screen.getByRole( 'button', {
			name: '2026-08-16: 2 enquiries (2 New). Starts: Ann Lee, Bob. Ends: Ann Lee, Bob. Choose to show these enquiries.',
		} );
		const bands = day16.querySelectorAll( '.meh-month__band:not(.is-empty)' );
		expect( bands ).toHaveLength( 3 );
		expect( day16.querySelectorAll( '.meh-month__band--new.is-alternative.is-start' ) ).toHaveLength( 1 );
		expect( day16.style.getPropertyValue( '--meh-lanes' ) ).toBe( '3' );

		// Days between the start and end are filled with no edge.
		const day15 = screen.getByRole( 'button', { name: /^2026-08-15:/ } );
		expect( day15.querySelector( '.meh-month__band--new' ).className ).toBe( 'meh-month__band meh-month__band--new' );

		// Every square in a week draws the same lanes, so the bands line up.
		expect( screen.getByRole( 'button', { name: /^2026-08-10:/ } ).querySelectorAll( '.meh-month__band.is-empty' ) ).toHaveLength( 3 );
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

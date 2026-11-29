/**
 * Start/end date pair rules (Requirement 3.20).
 */
import { isIsoDate, isReversed, withStart, anyReversed } from './dateRange';

describe( 'dateRange', () => {
	it( 'treats only a complete end date earlier than a complete start as reversed', () => {
		expect( isReversed( '2026-05-02', '2026-05-01' ) ).toBe( true );
		expect( isReversed( '2026-05-01', '2026-05-01' ) ).toBe( false ); // one day
		expect( isReversed( '2026-05-01', '2026-05-03' ) ).toBe( false );
		expect( isReversed( '2026-05-01', '' ) ).toBe( false ); // empty end allowed
		expect( isReversed( '', '2026-05-01' ) ).toBe( false );
		expect( isReversed( '2026-05-01', '2026-0' ) ).toBe( false ); // half typed
		expect( isIsoDate( '2026-05-01' ) ).toBe( true );
		expect( isIsoDate( '1/5/2026' ) ).toBe( false );
	} );

	it( 'moves the end date up to a new start that passes it, and only then', () => {
		expect( withStart( { start: '2026-05-01', end: '2026-05-03' }, '2026-05-05' ) ).toEqual( {
			range: { start: '2026-05-05', end: '2026-05-05' },
			moved: true,
		} );
		expect( withStart( { start: '2026-05-01', end: '2026-05-03' }, '2026-05-02' ) ).toEqual( {
			range: { start: '2026-05-02', end: '2026-05-03' },
			moved: false,
		} );
		expect( withStart( { start: '2026-05-01', end: '' }, '2026-06-01' ) ).toEqual( {
			range: { start: '2026-06-01', end: '' },
			moved: false,
		} );
	} );

	it( 'never leaves a pair reversed after a start date change, whatever the dates', () => {
		// A small exhaustive sweep stands in for a property test: every
		// combination of start, end and new start over ten days.
		const day = ( n ) => `2026-05-${ String( n ).padStart( 2, '0' ) }`;

		for ( let s = 1; s <= 10; s++ ) {
			for ( let e = 0; e <= 10; e++ ) {
				for ( let n = 1; n <= 10; n++ ) {
					const end = 0 === e ? '' : day( e );
					const next = withStart( { start: day( s ), end }, day( n ) ).range;

					expect( isReversed( next.start, next.end ) ).toBe( false );
					expect( next.start ).toBe( day( n ) );
				}
			}
		}
	} );

	it( 'spots a reversed pair anywhere in a list of ranges', () => {
		expect(
			anyReversed( [
				{ start: '2026-05-01', end: '2026-05-02' },
				{ start: '2026-06-03', end: '2026-06-01' },
			] )
		).toBe( true );
		expect( anyReversed( [ { start: '2026-05-01', end: '' } ] ) ).toBe( false );
		expect( anyReversed( undefined ) ).toBe( false );
	} );
} );

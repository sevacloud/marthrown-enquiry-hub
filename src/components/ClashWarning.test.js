/**
 * ClashWarning component tests.
 *
 * **Validates: Requirements 21.5, 21.6**
 */
import { render, screen } from '@testing-library/react';
import ClashWarning, { clashText } from './ClashWarning';

const CLASHES = [
	{
		type: 'booking',
		id: 5012,
		rank: 0,
		start_date: '2026-08-16',
		end_date: '2026-08-17',
		status: 'accepted',
		calendar: 'Full Site',
		name: '',
		url: 'https://example.test/wp-admin/booking=5012',
	},
	{
		type: 'enquiry',
		id: 88,
		rank: 1,
		start_date: '2026-08-20',
		end_date: '2026-08-20',
		status: 'contacted',
		calendar: '',
		name: 'Grace Hopper',
		url: '',
	},
];

describe( 'ClashWarning', () => {
	it( 'renders nothing when there is no clash', () => {
		const { container } = render( <ClashWarning clashes={ [] } /> );
		expect( container.innerHTML ).toBe( '' );

		const missing = render( <ClashWarning /> );
		expect( missing.container.innerHTML ).toBe( '' );
	} );

	it( 'names every clash, links the booking, and says it is only a warning', () => {
		const { container } = render( <ClashWarning clashes={ CLASHES } /> );

		expect( container.querySelectorAll( 'li' ) ).toHaveLength( 2 );
		expect(
			screen.getByText( /Booking #5012 on Full Site, 2026-08-16 to 2026-08-17/ )
		).toBeTruthy();
		expect(
			screen.getByText( /Enquiry from Grace Hopper \(#88\), 2026-08-20, status contacted/ )
		).toBeTruthy();
		expect(
			screen.getByRole( 'link', { name: 'View booking' } ).getAttribute( 'href' )
		).toBe( 'https://example.test/wp-admin/booking=5012' );
		expect( screen.getByText( /This is a warning only/ ) ).toBeTruthy();
		expect( container.querySelector( 'button[disabled]' ) ).toBeNull();
	} );

	it( 'says which of the enquiry’s own dates are hit', () => {
		expect( clashText( CLASHES[ 0 ] ) ).toContain( 'Overlaps your ideal dates.' );
		expect( clashText( CLASHES[ 1 ] ) ).toContain(
			'Overlaps your alternative dates 1.'
		);
	} );
} );

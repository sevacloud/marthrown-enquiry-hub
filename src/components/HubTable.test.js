/**
 * HubTable: the markup the phone card layout reads.
 *
 * The switch from table to cards is pure CSS at the 782px breakpoint, so what
 * can break in JavaScript is the hooks it relies on: the card class on the
 * table, each cell's `data-label` and `meh-cell--<key>` class, the row class
 * that highlights new rows, and the message rows.
 */
import { render } from '@testing-library/react';
import HubTable from './HubTable';

const COLUMNS = [
	{ key: 'name', label: 'Name' },
	{ key: 'event_type', label: 'Event type' },
	{ key: 'actions', label: '' },
];

describe( 'HubTable card markup', () => {
	it( 'labels every cell with its column for the card layout', () => {
		const { container } = render(
			<HubTable
				columns={ COLUMNS }
				rows={ [ { id: 1, name: 'Ada', event_type: 'Wedding', is_new: true }, { id: 2, name: 'Grace', event_type: '' } ] }
				rowKey={ ( row ) => row.id }
				renderCell={ ( row, column ) => row[ column.key ] || 'x' }
				rowClassName={ ( row ) => ( row.is_new ? 'is-new' : '' ) }
			/>
		);

		expect( container.querySelector( 'table' ).classList.contains( 'meh-table--cards' ) ).toBe( true );

		const first = container.querySelectorAll( 'tbody tr' )[ 0 ];
		const cells = [ ...first.querySelectorAll( 'td' ) ];

		expect( cells.map( ( td ) => td.getAttribute( 'data-label' ) ) ).toEqual( [ 'Name', 'Event type', null ] );
		expect( cells.map( ( td ) => td.className ) ).toEqual( [
			'meh-cell meh-cell--name',
			'meh-cell meh-cell--event_type',
			'meh-cell meh-cell--actions',
		] );

		// The new-row highlight survives into the card.
		expect( first.className ).toBe( 'is-new' );
		expect( container.querySelectorAll( 'tbody tr' )[ 1 ].getAttribute( 'class' ) ).toBeNull();
	} );

	it( 'marks the empty message row so the card layout can style it', () => {
		const { container } = render(
			<HubTable columns={ COLUMNS } rows={ [] } rowKey={ ( r ) => r.id } renderCell={ () => '' } emptyText="No enquiries found." />
		);

		const row = container.querySelector( 'tbody tr' );

		expect( row.className ).toBe( 'meh-row--message' );
		expect( row.textContent ).toBe( 'No enquiries found.' );
	} );
} );

/**
 * HubTable — the list layout `EnquiryManager` and `BookingsManager` share:
 * tabs with counts, a search/filter row with an Export CSV link, and the
 * results table itself.
 *
 * Extracted rather than duplicated because the two lists had drifted apart on
 * details that were never meant to differ — a pill-shaped tab strip here, a
 * square one there, an export link on one list and none on the other. One
 * component makes future list screens (Requirement 4.8's rejections view is
 * the obvious next one) start from the same shape instead of a fresh copy.
 *
 * `columns` and `rows` are the only booking- or enquiry-specific things this
 * file knows about; everything else — tabs, the toolbar, the empty and
 * loading states — is generic over them.
 */
import { __ } from '@wordpress/i18n';
import { Spinner, Notice } from '@wordpress/components';

/**
 * @param {Object}   props
 * @param {Array}    props.tabs       `{ key, label, count }[]`, rendered as the
 *                                    status/period strip.
 * @param {string}   props.activeTab  The `key` of the selected tab.
 * @param {Function} props.onTabChange Called with the clicked tab's `key`.
 * @param {*}        props.toolbar    Filter controls rendered above the table
 *                                    (search, date ranges, hide-test/hide-past).
 * @param {string}   props.exportUrl  Export CSV link target. Omitted entirely
 *                                    when empty, rather than rendered disabled.
 * @param {Array}    props.columns    `{ key, label }[]`, in display order.
 * @param {Array}    props.rows       Row data; `renderCell` reads from it by
 *                                    the column's `key`.
 * @param {Function} props.rowKey     `( row ) => key`, for React's list key.
 * @param {Function} props.renderCell `( row, column ) => node`.
 * @param {Function} props.rowClassName Optional `( row ) => string`, for a
 *                                    row that needs to stand out (a new
 *                                    enquiry, an unacknowledged booking).
 * @param {Function} props.onRowClick Optional `( row ) => void`. When given,
 *                                    a click anywhere on a row (other than
 *                                    on a link, button or form control in
 *                                    it) calls it, and the row is marked
 *                                    `is-clickable` for its hover highlight.
 *                                    Keyboard users still reach the same
 *                                    action through the row's own button.
 * @param {boolean}  props.loading    True while the first page is in flight.
 * @param {*}        props.error      Truthy to show the load-error notice.
 * @param {string}   props.errorText  Notice text for `error`.
 * @param {string}   props.emptyText  Row text shown when `rows` is empty.
 * @return {JSX.Element}
 */
export default function HubTable( {
	tabs = [],
	activeTab = '',
	onTabChange,
	toolbar = null,
	exportUrl = '',
	columns = [],
	rows = [],
	rowKey,
	renderCell,
	rowClassName,
	onRowClick,
	loading = false,
	error = null,
	errorText = '',
	emptyText = '',
} ) {
	return (
		<>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ errorText }
				</Notice>
			) }

			{ tabs.length > 0 && (
				<div className="meh-period-tabs">
					{ tabs.map( ( tab ) => (
						<button
							key={ tab.key }
							type="button"
							className={ `meh-period-tab${
								activeTab === tab.key ? ' is-active' : ''
							}` }
							aria-pressed={ activeTab === tab.key }
							onClick={ () => onTabChange( tab.key ) }
						>
							{ tab.label }
							{ /* A tab flagged `attention` holds work still to do,
							     so its count is filled rather than grey while it
							     is above zero. The words say so too, for anyone
							     who cannot see the colour. */ }
							<span
								className={ `count${
									tab.attention && tab.count > 0
										? ' is-attention'
										: ''
								}` }
							>
								{ tab.count || 0 }
							</span>
						</button>
					) ) }
				</div>
			) }

			{ ( toolbar || exportUrl ) && (
				<div className="meh-list-toolbar">
					{ toolbar }
					{ exportUrl && (
						<a className="button meh-export-button" href={ exportUrl }>
							{ __( 'Export CSV', 'marthrown-enquiry-hub' ) }
						</a>
					) }
				</div>
			) }

			{ /* On a phone the same table reads as a stack of cards (see
			     `.meh-table--cards` in index.scss): each cell carries its
			     column's name in `data-label`, which the stylesheet shows
			     beside the value once the header row is hidden. One markup
			     for every width, so nothing measures the screen in JS. */ }
			<table className="widefat striped meh-table meh-table--cards">
				<thead>
					<tr>
						{ columns.map( ( column ) => (
							<th key={ column.key }>{ column.label }</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ loading && 0 === rows.length && (
						<tr className="meh-row--message">
							<td colSpan={ columns.length }>
								<Spinner />
							</td>
						</tr>
					) }
					{ ! loading && 0 === rows.length && (
						<tr className="meh-row--message">
							<td colSpan={ columns.length }>{ emptyText }</td>
						</tr>
					) }
					{ rows.map( ( row ) => (
						<tr
							key={ rowKey( row ) }
							className={
								[
									rowClassName && rowClassName( row ),
									onRowClick && 'is-clickable',
								]
									.filter( Boolean )
									.join( ' ' ) || undefined
							}
							onClick={
								onRowClick
									? ( event ) => rowClick( event, row, onRowClick )
									: undefined
							}
						>
							{ columns.map( ( column ) => (
								<td
									key={ column.key }
									data-label={ column.label || undefined }
									className={ `meh-cell meh-cell--${ column.key }` }
								>
									{ renderCell( row, column ) }
								</td>
							) ) }
						</tr>
					) ) }
				</tbody>
			</table>
		</>
	);
}

/**
 * A click on a row, unless it landed on something that already does its own
 * thing (a link, a button, a form control) or ended a text selection — so
 * copying an email address out of the row does not open the enquiry.
 *
 * @param {Event}    event      The click.
 * @param {Object}   row        The row's data.
 * @param {Function} onRowClick Called with `row`.
 */
export function rowClick( event, row, onRowClick ) {
	const target = event.target;

	if (
		target &&
		target.closest &&
		target.closest( 'a, button, input, select, textarea, label' )
	) {
		return;
	}

	const selection =
		typeof window !== 'undefined' && window.getSelection
			? String( window.getSelection() )
			: '';

	if ( '' !== selection ) {
		return;
	}

	onRowClick( row );
}

/**
 * DateRangeInputs — a start date and an end date that cannot be left the wrong
 * way round (Requirement 3.20).
 *
 * - The end date's picker starts at the start date (`min`), so earlier days
 *   cannot be chosen.
 * - Moving the start date past the end date moves the end date with it, and
 *   says so in a polite live message.
 * - If a reversed pair still gets in — a typed or pasted date, or an enquiry
 *   stored before this rule — the end date is marked invalid and a message in
 *   words is shown under it and tied to it with `aria-describedby`.
 *
 * The caller decides what a reversed pair blocks (Save, Convert) by calling
 * `isReversed()` itself; this component only shows the state.
 *
 * Renders a fragment, so it fits a flex row (a filter bar) or a block layout
 * (a form) without an extra wrapper deciding the layout for it.
 */
import { useRef, useState } from '@wordpress/element';
import { isReversed, withStart, END_MOVED, END_BEFORE_START } from '../dateRange';

let nextId = 0;

/**
 * @param {Object}   props
 * @param {string}   props.start       Start date, `YYYY-MM-DD` or ''.
 * @param {string}   props.end         End date, `YYYY-MM-DD` or ''.
 * @param {Function} props.onChange    Called with `{ start, end }`.
 * @param {string}   props.startLabel  Label for the start date.
 * @param {string}   props.endLabel    Label for the end date.
 * @param {boolean}  props.required    Whether the start date is required.
 * @param {string}   props.labelClass  Class for each label.
 * @return {JSX.Element} The two inputs and their messages.
 */
export default function DateRangeInputs( {
	start = '',
	end = '',
	onChange,
	startLabel,
	endLabel,
	required = false,
	labelClass = 'meh-date-label',
} ) {
	const idRef = useRef( null );

	if ( null === idRef.current ) {
		nextId += 1;
		idRef.current = `meh-range-${ nextId }`;
	}

	const id = idRef.current;
	const [ moved, setMoved ] = useState( false );
	const reversed = isReversed( start, end );

	const changeStart = ( value ) => {
		const next = withStart( { start, end }, value );
		setMoved( next.moved );
		onChange( next.range );
	};

	const changeEnd = ( value ) => {
		setMoved( false );
		onChange( { start, end: value } );
	};

	return (
		<>
			<label className={ labelClass }>
				{ startLabel }
				<input
					type="date"
					value={ start }
					required={ required }
					onChange={ ( event ) => changeStart( event.target.value ) }
				/>
			</label>
			<label className={ labelClass }>
				{ endLabel }
				<input
					type="date"
					value={ end }
					min={ start || undefined }
					aria-invalid={ reversed ? 'true' : undefined }
					aria-describedby={ reversed ? `${ id }-error` : undefined }
					onChange={ ( event ) => changeEnd( event.target.value ) }
				/>
			</label>
			{ reversed && (
				<p id={ `${ id }-error` } className="meh-date-error" role="alert">
					{ END_BEFORE_START }
				</p>
			) }
			{ /* Always in the page, so screen readers announce it when it fills. */ }
			<p className="meh-date-note" aria-live="polite">
				{ moved && ! reversed ? END_MOVED : '' }
			</p>
		</>
	);
}

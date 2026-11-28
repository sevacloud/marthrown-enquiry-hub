<?php
/**
 * Property 50: an end date before its start date is refused, wherever it sits,
 * and the refusal says which range in plain English.
 *
 * Pure: the Validator touches no WordPress function. The webhook, manual
 * creation and edit paths all validate through it, and `BookingCreator` has its
 * own check covered by the wordpress suite.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\Generators as Gen;
use Eris\TestTrait;
use MarthrownEnquiryHub\Tests\Fakes\FakeFilters;
use MarthrownEnquiryHub\Tests\Generators;
use MarthrownEnquiryHub\Tests\Iterations;
use MarthrownEnquiryHub\Validator;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__ ) . '/fakes/FakeFilters.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-enquiry-validator.php';

class ValidatorRangeOrderPropertyTest extends TestCase {

	use TestTrait;

	protected function setUp(): void {
		parent::setUp();

		FakeFilters::install();

		foreach ( Generators::VOCABULARIES as $taxonomy => $vocabulary ) {
			FakeFilters::set( 'meh_enquiry_terms_' . $taxonomy, $vocabulary );
		}
	}

	protected function tearDown(): void {
		FakeFilters::uninstall();

		parent::tearDown();
	}

	/**
	 * Feature: enquiry-data-layer, Property 50: An end date before its start
	 * date is refused, wherever it sits. For any one to three candidate ranges,
	 * under either profile and either mode, validation fails with
	 * `ends_before_start` on `date_ranges` exactly when some range has an end
	 * date earlier than its start date; a range whose end equals its start (one
	 * day) passes; and `Validator::messages()` names the first reversed range —
	 * "ideal dates" or "alternative dates N" — in a plain sentence.
	 *
	 * **Validates: Requirements 3.6, 3.19**
	 */
	public function test_reversed_ranges_are_refused_and_named() {
		$this->limitTo( Iterations::count( 200 ) )
			->forAll(
				Generators::enquiry(),
				Gen::vector( 3, Gen::tuple( Gen::choose( 0, 30 ), Gen::choose( -5, 5 ) ) ),
				Gen::choose( 1, 3 ),
				Gen::elements( array( Validator::PROFILE_WEBHOOK, Validator::PROFILE_MANUAL ) ),
				Gen::elements( array( Validator::MODE_FULL, Validator::MODE_PARTIAL ) )
			)
			->then( function ( array $fields, array $spans, $count, $profile, $mode ) {
				$ranges   = array();
				$reversed = -1;

				foreach ( array_slice( $spans, 0, $count ) as $index => $span ) {
					// Offset by 5 so the end never falls before the generators'
					// base date, which date_at() cannot go below.
					$start = Generators::date_at( $span[0] + 5 );
					$end   = Generators::date_at( $span[0] + 5 + $span[1] );

					$ranges[] = array(
						'start' => $start,
						'end'   => $end,
					);

					if ( -1 === $reversed && $span[1] < 0 ) {
						$reversed = $index;
					}
				}

				$fields['date_ranges'] = $ranges;

				$result  = Validator::validate( $fields, $profile, $mode );
				$context = ' Ranges: ' . json_encode( $ranges ) . " under {$profile}/{$mode}";

				if ( -1 === $reversed ) {
					$this->assertArrayNotHasKey( 'date_ranges', $result['errors'], 'Ranges the right way round (one-day ones included) pass.' . $context );
					return;
				}

				$this->assertFalse( $result['ok'], 'A reversed range fails validation.' . $context );
				$this->assertSame( 'ends_before_start', $result['errors']['date_ranges'], $context );
				$this->assertSame( $reversed, Validator::reversed_range_index( $ranges ), 'The first reversed range is found.' . $context );

				$messages = Validator::messages( $result['errors'], $fields );
				$expected = 0 === $reversed ? 'ideal dates' : 'alternative dates ' . $reversed;

				$this->assertStringContainsString( 'The end date of the ' . $expected . ' is before its start date.', $messages['date_ranges'], $context );
			} );
	}

	/**
	 * Every code the Validator can return has a sentence, and an empty end date
	 * keeps today's meaning: a bare date is one day, and a range object with an
	 * empty end is refused as unreadable.
	 */
	public function test_every_code_has_a_message_and_empty_ends_keep_their_meaning() {
		foreach ( array( 'required', 'empty', 'invalid_email', 'no_digits', 'not_whole_number', 'out_of_range', 'too_few_ranges', 'too_many_ranges', 'incomplete_range', 'unparseable_date', 'ends_before_start', 'not_allowed' ) as $code ) {
			$message = Validator::messages( array( 'x' => $code ) )['x'];

			$this->assertNotSame( 'This value could not be accepted.', $message, 'A sentence for ' . $code );
			$this->assertStringNotContainsString( '_', $message, 'No code names in the sentence for ' . $code );
		}

		$this->assertSame( 'This value could not be accepted.', Validator::messages( array( 'x' => 'something_new' ) )['x'] );

		$bare = Validator::validate( array( 'date_ranges' => array( '2026-06-01' ) ), Validator::PROFILE_MANUAL, Validator::MODE_PARTIAL );
		$this->assertArrayNotHasKey( 'date_ranges', $bare['errors'], 'A bare date is a one-day range.' );

		$empty_end = Validator::validate( array( 'date_ranges' => array( array( 'start' => '2026-06-01', 'end' => '' ) ) ), Validator::PROFILE_MANUAL, Validator::MODE_PARTIAL );
		$this->assertSame( 'unparseable_date', $empty_end['errors']['date_ranges'], 'Unchanged: an object with an empty end is refused, as before.' );
	}
}

<?php
/**
 * Property 56: the website form and its webhook can never set a quoted price.
 *
 * The price is staff-only (Requirement 25.1). This dispatches real,
 * authenticated intake requests through the REST server, each a valid
 * enquiry carrying a price under one of the names a form might use, and
 * asserts the enquiry is created exactly as it would be without it: no price,
 * no "changed after booking" flag, no one recorded as having set it, and no
 * quoted price entry in the trail. Ignored, not refused: a form that happens
 * to send a price field still delivers its enquiry.
 *
 * @package MarthrownEnquiryHub
 */

use Eris\TestTrait;
use MarthrownEnquiryHub\DuplicateDetector;
use MarthrownEnquiryHub\EnquiryStore;
use MarthrownEnquiryHub\FieldMapper;
use MarthrownEnquiryHub\HistoryRecorder;
use MarthrownEnquiryHub\IntakeEndpoint;
use MarthrownEnquiryHub\QuotedPrice;
use MarthrownEnquiryHub\Schema;
use MarthrownEnquiryHub\Tests\Fakes\FakeCrm;
use MarthrownEnquiryHub\Tests\Generators;
use MarthrownEnquiryHub\Tests\Iterations;

/**
 * Class QuotedPriceWebhookTest
 */
class QuotedPriceWebhookTest extends WP_UnitTestCase {

	use TestTrait;

	const PREFIX_SEGMENT = 'mehqpw_';

	const SECRET = 'sk-quoted-price-webhook-0001';

	/**
	 * Names a form might give a price field, including the hub's own.
	 */
	const PRICE_KEYS = array(
		'quoted_price',
		'quoted_price_pence',
		'Quoted price',
		'price',
		'quote',
		'Price (£)',
	);

	/**
	 * @var string
	 */
	private $original_prefix = '';

	/**
	 * @var mixed
	 */
	private $original_server = null;

	/**
	 * @var string[]
	 */
	private $counted = array();

	public function set_up() {
		parent::set_up();

		global $wpdb, $wp_rest_server;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->original_prefix = $wpdb->prefix;
		$wpdb->prefix          = $this->original_prefix . self::PREFIX_SEGMENT;

		$this->drop_tables();
		$this->assertTrue( Schema::install() );

		update_option( IntakeEndpoint::SECRET_OPTION, self::SECRET );
		delete_option( FieldMapper::OPTION );

		foreach ( array_keys( Generators::VOCABULARIES ) as $taxonomy ) {
			add_filter(
				'meh_enquiry_terms_' . $taxonomy,
				static function () use ( $taxonomy ) {
					return Generators::vocabulary( $taxonomy );
				}
			);
		}

		FakeCrm::install();

		$this->original_server = $wp_rest_server;
		$wp_rest_server        = new WP_REST_Server();

		IntakeEndpoint::init();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wpdb, $wp_rest_server;

		foreach ( $this->counted as $email ) {
			DuplicateDetector::reset( $email );
		}

		FakeCrm::uninstall();
		delete_option( IntakeEndpoint::SECRET_OPTION );

		$wp_rest_server = $this->original_server;

		$this->drop_tables();
		$wpdb->prefix = $this->original_prefix;

		parent::tear_down();
	}

	/**
	 * Feature: enquiry-data-layer, Property 56: The webhook ignores a quoted
	 * price. For any valid webhook enquiry carrying a price under any of the
	 * names a form might use, with any amount (valid or not), the enquiry is
	 * created (201) with `quoted_price_pence` null, nobody recorded as having
	 * set it, `quote_changed_after_booking` false, and no `quoted_price`
	 * entry in its trail.
	 *
	 * **Validates: Requirement 25.1**
	 */
	public function test_a_price_in_a_webhook_is_ignored() {
		$this->limitTo( Iterations::count( 50 ) )
			->forAll(
				Generators::enquiry(),
				\Eris\Generators::elements( self::PRICE_KEYS ),
				\Eris\Generators::elements( array( '1250', '1250.00', '£1,250.00', 1250, 125000, '-5', 'abc' ) )
			)
			->disableShrinking()
			->then( function ( array $fields, $key, $amount ) {
				static $n = 0;
				++$n;

				$fields['email'] = 'price-' . $n . '@example.com';
				$this->counted[] = $fields['email'];

				$fields[ $key ] = $amount;

				$response = $this->dispatch( $fields );
				$data     = (array) $response->get_data();

				$this->assertSame( 201, $response->get_status(), 'The enquiry still arrives: ' . $key );

				$enquiry = EnquiryStore::find( (int) $data['enquiry_id'] );

				$this->assertNull( $enquiry['quoted_price_pence'], 'No price is stored from the webhook: ' . $key );
				$this->assertNull( $enquiry['quoted_price_set_by'] );
				$this->assertSame( '', $enquiry['quoted_price_set_at'] );
				$this->assertFalse( $enquiry['quote_changed_after_booking'] );

				$types = array_column( HistoryRecorder::for_enquiry( (int) $enquiry['id'] ), 'entry_type' );

				$this->assertNotContains( QuotedPrice::HISTORY_TYPE, $types, 'No price entry in the trail.' );
			} );
	}

	/**
	 * Dispatch one authenticated intake request.
	 *
	 * @param array $payload Body.
	 * @return WP_REST_Response
	 */
	private function dispatch( array $payload ) {
		$request = new WP_REST_Request( 'POST', '/' . IntakeEndpoint::NAMESPACE . IntakeEndpoint::ROUTE );

		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( IntakeEndpoint::SECRET_HEADER, self::SECRET );
		$request->set_body( (string) wp_json_encode( $payload ) );

		return rest_do_request( $request );
	}

	private function drop_tables() {
		global $wpdb;

		foreach ( array_keys( Schema::TABLES ) as $key ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $key ) ); // phpcs:ignore WordPress.DB
		}
	}
}

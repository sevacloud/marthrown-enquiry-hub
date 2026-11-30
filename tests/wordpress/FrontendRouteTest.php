<?php
/**
 * The /bookings route: that it can be reached, and that only staff reach it.
 *
 * Two things are asserted, and they failed for different reasons.
 *
 * The route stopped answering because a registered rewrite rule is not a
 * working URL. `add_rewrite_rule()` runs on every request, but the rule only
 * answers anything once it has been written into the `rewrite_rules` option,
 * and only a flush writes it. The flush lived on activation alone, while
 * deployment is an SFTP file mirror that never re-activates the plugin — so
 * every environment the files were mirrored into held a rule set with no
 * /bookings in it, and the URL 404ed. `maybe_flush()` is what fixes that, and
 * what is asserted here is the whole of its contract: it flushes once for a
 * version, not again; it repairs a rule that has gone missing since, but only
 * once; and it does nothing at all under plain permalinks, where there are no
 * stored rules to repair and a rule check would ask for a flush forever.
 *
 * The gate is asserted through `gate()` rather than `maybe_render()`, because
 * that method ends in `exit` on every branch. A visitor who is not signed in is
 * sent to the login screen with the hub as the return URL; one who is signed in
 * without an allowed role is refused rather than redirected, since sending them
 * to a login screen they are already past would loop.
 *
 * @package MarthrownEnquiryHub
 */

use MarthrownEnquiryHub\Auth;
use MarthrownEnquiryHub\FrontendBookings;

/**
 * Class FrontendRouteTest
 */
class FrontendRouteTest extends WP_UnitTestCase {

	/**
	 * A permalink structure, so the stored rule set is non-empty.
	 */
	const PERMALINKS = '/%postname%/';

	/**
	 * The permalink structure in force outside this test.
	 *
	 * @var string
	 */
	private $original_structure = '';

	/**
	 * Load the classes under test.
	 *
	 * @param mixed $factory WordPress fixture factory (unused).
	 * @return void
	 */
	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		require_once MEH_INCLUDES_DIR . 'class-auth.php';
		require_once MEH_INCLUDES_DIR . 'class-admin-page.php';
		require_once MEH_INCLUDES_DIR . 'class-frontend-bookings.php';
	}

	public function set_up() {
		parent::set_up();

		global $wp_rewrite;

		$this->original_structure = get_option( 'permalink_structure' );

		$wp_rewrite->set_permalink_structure( self::PERMALINKS );

		delete_option( FrontendBookings::FLUSH_OPTION );

		FrontendBookings::add_rewrite();

		// What `init()` registers, registered here too: without it the view var is
		// stripped from the query and `go_to()` could never see one. Hooks are
		// backed up and restored around every test, so this does not leak.
		add_filter( 'query_vars', array( FrontendBookings::class, 'add_query_var' ) );
	}

	public function tear_down() {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( $this->original_structure );

		delete_option( FrontendBookings::FLUSH_OPTION );

		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/* ---------------------------------------------------------------------
	 * Reachability
	 * ------------------------------------------------------------------ */

	/**
	 * The registered rule is the one the flush check looks for. If these two
	 * ever drifted apart, the check would ask for a flush on every request and
	 * find the rule missing every time.
	 *
	 * @return void
	 */
	public function test_the_registered_rule_is_the_rule_that_is_looked_for() {
		global $wp_rewrite;

		$this->assertArrayHasKey(
			FrontendBookings::pattern(),
			$wp_rewrite->extra_rules_top,
			'The rule should be registered at the top of the rule set.'
		);

		FrontendBookings::maybe_flush();

		$this->assertTrue(
			FrontendBookings::rule_is_stored(),
			'A flush should leave the rule where a request can find it.'
		);
	}

	/**
	 * Every rule the hub registers is a rule the flush check knows to look for.
	 *
	 * The check is what turns a deploy that adds a URL into one repair flush, so a
	 * rule registered but never looked for would be a URL that 404s until
	 * something unrelated flushed — and a pattern looked for but never registered
	 * would ask for a flush on every request and never find it.
	 *
	 * @return void
	 */
	public function test_the_registered_rules_are_the_rules_that_are_looked_for() {
		global $wp_rewrite;

		// Ours among other people's: the sitemap and REST rules are registered at
		// the top of the set as well, so the comparison is over the rules for our
		// own route rather than over everything there.
		$ours = array_values(
			array_filter(
				array_keys( $wp_rewrite->extra_rules_top ),
				static function ( $pattern ) {
					return 0 === strpos( $pattern, '^' . FrontendBookings::ROUTE );
				}
			)
		);

		$this->assertSame(
			FrontendBookings::patterns(),
			$ours,
			'The registered set and the checked set should be the same set.'
		);
	}

	/**
	 * A view has a URL of its own, and it reaches the hub with the view named.
	 *
	 * @return void
	 */
	public function test_a_view_url_reaches_the_hub_carrying_the_view() {
		FrontendBookings::maybe_flush();

		$this->go_to( FrontendBookings::url( 'calendar' ) );

		$this->assertNotEmpty(
			get_query_var( FrontendBookings::QUERY_VAR ),
			'/bookings/calendar should be the hub.'
		);
		$this->assertSame( 'calendar', FrontendBookings::current_view() );
	}

	/**
	 * The hub's root is the Overview, which is the view nothing names.
	 *
	 * @return void
	 */
	public function test_the_hub_root_is_the_overview() {
		FrontendBookings::maybe_flush();

		$this->go_to( FrontendBookings::url() );

		$this->assertNotEmpty( get_query_var( FrontendBookings::QUERY_VAR ) );
		$this->assertSame( FrontendBookings::DEFAULT_VIEW, FrontendBookings::current_view() );
	}

	/**
	 * A segment that is not a view is not the hub either.
	 *
	 * The rule is built from the view names rather than from `([^/]+)`, so an
	 * invented URL 404s as it should instead of quietly rendering the Overview
	 * under an address that means nothing.
	 *
	 * @return void
	 */
	public function test_an_unknown_segment_is_not_the_hub() {
		FrontendBookings::maybe_flush();

		$this->go_to( home_url( '/' . FrontendBookings::ROUTE . '/nonsense/' ) );

		$this->assertEmpty(
			get_query_var( FrontendBookings::QUERY_VAR ),
			'Only the hub root and its named views should route to the hub.'
		);
	}

	/**
	 * A view var holding something that is not a view reads as the Overview.
	 *
	 * The rewrite cannot produce one, but a hand-written `/?meh_view=` can, and
	 * the app is handed a view name it has to be able to trust.
	 *
	 * @return void
	 */
	public function test_a_view_var_that_names_nothing_reads_as_the_overview() {
		set_query_var( FrontendBookings::VIEW_QUERY_VAR, 'nonsense' );

		$this->assertSame( FrontendBookings::DEFAULT_VIEW, FrontendBookings::current_view() );
	}

	/**
	 * `url()` links to a view, and refuses to invent one.
	 *
	 * @return void
	 */
	public function test_url_links_to_a_view_and_only_to_a_real_one() {
		$this->assertSame(
			home_url( '/' . FrontendBookings::ROUTE . '/calendar/' ),
			FrontendBookings::url( 'calendar' )
		);

		// A URL nothing routes would be a link to a 404, so the hub root is what a
		// name the hub does not have is worth.
		$this->assertSame( FrontendBookings::url(), FrontendBookings::url( 'nonsense' ) );
	}

	/**
	 * A rule set stored before a view existed is repaired, root and all.
	 *
	 * This is the state every environment is in on the first request after a
	 * deploy that adds a view: the root routes perfectly well, and the new URL
	 * 404s until the rules are flushed again.
	 *
	 * @return void
	 */
	public function test_a_rule_set_stored_before_a_view_existed_is_repaired() {
		global $wp_rewrite;

		$wp_rewrite->extra_rules_top = array(
			FrontendBookings::pattern() => 'index.php?' . FrontendBookings::QUERY_VAR . '=1',
		);
		flush_rewrite_rules( false );

		$this->assertFalse(
			FrontendBookings::rule_is_stored(),
			'A set holding only the root should not count as routable.'
		);

		FrontendBookings::add_rewrite();

		$this->assertTrue( FrontendBookings::maybe_flush(), 'The missing view rule should be flushed for.' );
		$this->assertTrue( FrontendBookings::rule_is_stored(), 'Every hub URL should route again.' );
	}

	/**
	 * The bug itself: a rule set flushed without this plugin registered — which
	 * is the state an SFTP mirror leaves behind — cannot route /bookings, and
	 * the bootstrap flush is what repairs it.
	 *
	 * @return void
	 */
	public function test_a_rule_set_flushed_without_the_plugin_is_repaired() {
		global $wp_rewrite;

		// Flush with the rule un-registered: exactly what happens when anything
		// else on the site flushes while this plugin is inactive.
		$wp_rewrite->extra_rules_top = array();
		flush_rewrite_rules( false );

		$this->assertFalse(
			FrontendBookings::rule_is_stored(),
			'The fixture should start from the broken state.'
		);

		FrontendBookings::add_rewrite();

		$this->assertTrue( FrontendBookings::maybe_flush(), 'The missing rule should be flushed for.' );
		$this->assertTrue( FrontendBookings::rule_is_stored(), '/bookings should route again.' );
	}

	/**
	 * The flush waits until every rewrite on the site has been registered.
	 *
	 * A flush stores the whole rule set, not our rule alone, and it can only
	 * store what has been registered by the time it runs. Flushing part-way
	 * through `init` would therefore persist a set missing every rewrite, post
	 * type and taxonomy registered after us — repairing our URL by breaking
	 * other people's, and silently, until something flushed again. `wp_loaded`
	 * is the first hook where the set is complete.
	 *
	 * @return void
	 */
	public function test_the_flush_waits_until_every_rewrite_is_registered() {
		FrontendBookings::init();

		$flush = array( FrontendBookings::class, 'maybe_flush' );

		$this->assertNotFalse(
			has_action( 'wp_loaded', $flush ),
			'The flush should run on wp_loaded, once every init callback has had its say.'
		);

		$this->assertFalse(
			has_action( 'init', $flush ),
			'Flushing during init would store a rule set missing what is registered after us.'
		);
	}

	/**
	 * A flush is expensive — it regenerates every rule on the site and writes an
	 * option — so a working route must not pay for one on every request.
	 *
	 * @return void
	 */
	public function test_a_working_route_is_flushed_for_once_and_not_again() {
		$this->assertTrue( FrontendBookings::maybe_flush(), 'The first request of a version flushes.' );

		$this->assertSame(
			MEH_VERSION,
			get_option( FrontendBookings::FLUSH_OPTION ),
			'The version flushed for should be recorded.'
		);

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertFalse(
				FrontendBookings::maybe_flush(),
				'A route that already works should not be flushed for again.'
			);
		}
	}

	/**
	 * A rule that can never be stored — something else filtering it out of the
	 * rule set for good — must cost a bounded number of flushes rather than one
	 * per request. Two: one for the version, one repair.
	 *
	 * @return void
	 */
	public function test_a_rule_that_will_not_store_stops_being_flushed_for() {
		$drop = static function ( $rules ) {
			unset( $rules[ FrontendBookings::pattern() ] );

			return $rules;
		};

		add_filter( 'rewrite_rules_array', $drop );

		$flushes = 0;

		for ( $i = 0; $i < 6; $i++ ) {
			if ( FrontendBookings::maybe_flush() ) {
				$flushes++;
			}
		}

		remove_filter( 'rewrite_rules_array', $drop );

		$this->assertFalse( FrontendBookings::rule_is_stored(), 'The filter should have kept the rule out.' );
		$this->assertSame( 2, $flushes, 'One flush for the version and one repair, then no more.' );
	}

	/**
	 * Under plain permalinks there are no stored rules to hold the rule, so
	 * there is nothing to repair and a rule check would ask for a flush on
	 * every request forever.
	 *
	 * @return void
	 */
	public function test_plain_permalinks_are_left_alone() {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '' );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertFalse(
				FrontendBookings::maybe_flush(),
				'A site without pretty permalinks should never be flushed for.'
			);
		}

		$this->assertFalse(
			(bool) get_option( FrontendBookings::FLUSH_OPTION, false ),
			'Nothing should be stamped when nothing was done.'
		);
	}

	/* ---------------------------------------------------------------------
	 * The gate
	 * ------------------------------------------------------------------ */

	/**
	 * A visitor who is not signed in is sent to the login screen, and comes back
	 * to the hub once they are.
	 *
	 * @return void
	 */
	public function test_a_logged_out_visitor_is_sent_to_the_login_screen() {
		wp_set_current_user( 0 );

		$gate = FrontendBookings::gate();

		$this->assertSame( 'redirect', $gate['action'] );
		$this->assertSame( Auth::login_url( FrontendBookings::url() ), $gate['url'] );

		// The return URL is the hub, so signing in lands where they were going.
		$this->assertStringContainsString(
			rawurlencode( FrontendBookings::url() ),
			$gate['url'],
			'The login URL should carry the hub as its return URL.'
		);

		// And it is a URL a redirect will actually follow: `wp_safe_redirect()`
		// drops anything off-host, which would leave a blank page.
		$this->assertSame(
			$gate['url'],
			wp_validate_redirect( $gate['url'], '' ),
			'The login URL must survive the safe-redirect host check.'
		);
	}

	/**
	 * The hub is for staff, so a subscriber who is signed in is refused rather
	 * than sent to a login screen they are already past.
	 *
	 * @return void
	 */
	public function test_a_signed_in_visitor_without_a_role_is_refused() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 'deny', FrontendBookings::gate()['action'] );
	}

	/**
	 * An administrator gets the hub.
	 *
	 * @return void
	 */
	public function test_an_allowed_user_gets_the_hub() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 'render', FrontendBookings::gate()['action'] );
	}

	/**
	 * Nothing is intercepted on a request that is not for the hub, whoever is
	 * making it: `maybe_render()` returns before the gate is consulted.
	 *
	 * @return void
	 */
	public function test_other_requests_are_not_intercepted() {
		wp_set_current_user( 0 );

		set_query_var( FrontendBookings::QUERY_VAR, '' );

		$this->assertNull(
			FrontendBookings::maybe_render(),
			'A request without the query var should be left alone.'
		);
	}

	/* ---------------------------------------------------------------------
	 * Signing in and coming back
	 * ------------------------------------------------------------------ */

	/**
	 * A login-hiding security plugin's own address wins over the hand-built
	 * slug, because a URL in any other form is what such a plugin refuses with
	 * a "forbidden for security reasons" page.
	 *
	 * @return void
	 */
	public function test_a_security_plugins_login_address_is_used_when_it_offers_one() {
		$masked = static function ( $url, $redirect ) {
			$out = home_url( '/hidden-door/' );

			return $redirect ? add_query_arg( 'redirect_to', rawurlencode( $redirect ), $out ) : $out;
		};

		add_filter( 'login_url', $masked, 10, 2 );

		$url = Auth::login_url( FrontendBookings::url() );

		remove_filter( 'login_url', $masked, 10 );

		$this->assertStringStartsWith( home_url( '/hidden-door/' ), $url );
		$this->assertStringContainsString( rawurlencode( FrontendBookings::url() ), $url );
	}

	/**
	 * With no plugin moving it, the site's login slug is used, as before.
	 *
	 * @return void
	 */
	public function test_without_a_security_plugin_the_login_slug_is_used() {
		$this->assertStringStartsWith( home_url( '/' . MEH_LOGIN_SLUG . '/' ), Auth::login_url( FrontendBookings::url() ) );
	}

	/**
	 * Signing in returns to the exact hub page asked for — a view and an open
	 * enquiry — and never to anywhere off the hub.
	 *
	 * @return void
	 */
	public function test_signing_in_returns_to_the_page_asked_for_and_only_to_the_hub() {
		wp_set_current_user( 0 );

		$asked = home_url( '/bookings/calendar/?enquiry=12' );
		$gate  = FrontendBookings::gate( $asked );

		$this->assertSame( 'redirect', $gate['action'] );
		$this->assertStringContainsString( rawurlencode( $asked ), $gate['url'] );

		foreach ( array(
			'https://evil.example/bookings/',
			home_url( '/wp-admin/' ),
			home_url( '/bookingsx/' ),
			'//evil.example/bookings/',
			'',
		) as $bad ) {
			$this->assertSame( FrontendBookings::url(), FrontendBookings::return_url( $bad ), 'Falls back to the hub for ' . $bad );
		}

		$this->assertSame( home_url( '/bookings' ), FrontendBookings::return_url( '/bookings' ) );
		$this->assertSame( home_url( '/bookings/?enquiry=3' ), FrontendBookings::return_url( '/bookings/?enquiry=3' ) );
	}

	/**
	 * When a security plugin drops `redirect_to`, WordPress falls back to the
	 * dashboard; the return cookie sends a hub user back to the hub instead.
	 * Ordinary logins, and users without hub access, are left alone.
	 *
	 * @return void
	 */
	public function test_the_return_cookie_brings_a_hub_user_back_when_redirect_to_was_dropped() {
		$staff      = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$subscriber = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );

		$_COOKIE[ FrontendBookings::RETURN_COOKIE ] = '/bookings/calendar/';

		$this->assertSame(
			home_url( '/bookings/calendar/' ),
			FrontendBookings::login_redirect( admin_url(), admin_url(), $staff ),
			'Dropped redirect_to: back to the hub page.'
		);
		$this->assertArrayNotHasKey( FrontendBookings::RETURN_COOKIE, $_COOKIE, 'The cookie is used once.' );

		$_COOKIE[ FrontendBookings::RETURN_COOKIE ] = '/bookings/';
		$this->assertSame( admin_url(), FrontendBookings::login_redirect( admin_url(), admin_url(), $subscriber ), 'No hub access: unchanged.' );

		$_COOKIE[ FrontendBookings::RETURN_COOKIE ] = '/bookings/';
		$this->assertSame( home_url( '/shop/' ), FrontendBookings::login_redirect( home_url( '/shop/' ), home_url( '/shop/' ), $staff ), 'Another page was asked for: unchanged.' );

		$_COOKIE[ FrontendBookings::RETURN_COOKIE ] = 'https://evil.example/';
		$this->assertSame( FrontendBookings::url(), FrontendBookings::login_redirect( admin_url(), '', $staff ), 'An off-site cookie goes to the hub root.' );

		unset( $_COOKIE[ FrontendBookings::RETURN_COOKIE ] );
		$this->assertSame( admin_url(), FrontendBookings::login_redirect( admin_url(), admin_url(), $staff ), 'No cookie: unchanged.' );
	}

	/**
	 * Requirement 22.7: the page header carries the empty slot the app puts
	 * its Menu button in on a phone, after the signed-in line, so it lands in
	 * the header's top-right corner.
	 *
	 * @return void
	 */
	public function test_the_header_has_a_slot_for_the_menu_button() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$render = new ReflectionMethod( FrontendBookings::class, 'render_page' );
		$render->setAccessible( true );

		// Only the header is under test. WordPress's head and footer output
		// (theme and core styles) is not, and needs built core assets the test
		// checkout may not have. The test case restores every hook afterwards.
		remove_all_actions( 'wp_head' );
		remove_all_actions( 'wp_footer' );

		// The test runner has already printed, so the page's own header()
		// calls can only warn here; that is not what is under test.
		set_error_handler(
			static function ( $errno, $errstr ) {
				return false !== strpos( $errstr, 'headers already sent' );
			},
			E_WARNING
		);

		ob_start();
		try {
			$render->invoke( null );
		} finally {
			$html = (string) ob_get_clean();
			restore_error_handler();
		}

		$header = substr( $html, (int) strpos( $html, '<header' ), (int) strpos( $html, '</header>' ) - (int) strpos( $html, '<header' ) );

		$this->assertStringContainsString( '<div class="meh-frontend-menu" id="meh-header-menu"></div>', $header, 'The slot is inside the header, and empty.' );
		$this->assertGreaterThan( strpos( $header, 'meh-frontend-user' ), strpos( $header, 'meh-header-menu' ), 'It comes last, on the right.' );
	}
}

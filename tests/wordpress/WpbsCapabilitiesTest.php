<?php
/**
 * WPBS Discounts and Coupons access for the manager role.
 *
 * WP Booking System asks for `manage_options` on its Discounts and Coupons
 * screens, and its own user-restrictions module — the one that relaxes that for
 * roles ticked in WPBS's settings — was never wired to those two screens. So the
 * hub relaxes them itself, through the capability filters WPBS applies as it
 * registers each screen, and only for `manager`.
 *
 * WPBS is not installed in the test environment, and it does not need to be: what
 * is under test is what the hub answers when those filters are applied, so the
 * test applies them itself with the default WPBS would have passed in. That also
 * keeps the filter *names* asserted, which is the part that would silently rot if
 * WPBS renamed one — a test that called `WpbsCapabilities::page_capability()`
 * directly would keep passing while the live site stayed administrator-only.
 *
 * `manager` is a custom role on this site, so the tests add it themselves rather
 * than standing in a stock WordPress role for it: the role slug is the whole
 * subject, and substituting `editor` would leave the actual configuration
 * untested.
 *
 * The callers, and what each is owed:
 *
 * - an **administrator** keeps `manage_options`, so nothing about the screens
 *   changes for them and no capability is quietly lowered site-wide;
 * - a **manager** gets `read`, which every signed-in user holds, making role
 *   membership the real gate;
 * - **everyone else** gets back whatever WPBS asked for, untouched — including a
 *   user the hub itself admits, since pricing is a narrower grant than working
 *   enquiries and bookings, and that separation is the point of the role list
 *   being its own rather than `Auth::allowed_roles()`.
 *
 * The write guard is asserted separately, because WPBS's own discount and coupon
 * handlers check a nonce and no capability at all: page visibility is the only
 * thing between a user and deleting every discount, so the hub refuses the
 * `wpbs_action_*` mutations for anyone it has not admitted.
 *
 * @package MarthrownEnquiryHub
 */

use MarthrownEnquiryHub\Auth;
use MarthrownEnquiryHub\WpbsCapabilities;

/**
 * Class WpbsCapabilitiesTest
 */
class WpbsCapabilitiesTest extends WP_UnitTestCase {

	/**
	 * The custom role the screens are opened for.
	 */
	const MANAGER_ROLE = 'manager';

	/**
	 * A role the hub admits but which must not reach the screens.
	 */
	const HUB_ROLE = 'editor';

	/**
	 * Load the classes under test.
	 *
	 * @param mixed $factory WordPress fixture factory (unused).
	 * @return void
	 */
	public static function wpSetUpBeforeClass( $factory = null ) {
		unset( $factory );

		require_once MEH_INCLUDES_DIR . 'class-auth.php';
		require_once MEH_INCLUDES_DIR . 'class-wpbs-capabilities.php';
	}

	/**
	 * Add the custom role, and admit a different role to the hub.
	 *
	 * The hub's Access list deliberately holds `editor` and not `manager`, so
	 * every assertion below distinguishes the two gates instead of two lists that
	 * happen to agree.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		add_role( self::MANAGER_ROLE, 'Manager', array( 'read' => true ) );

		update_option( 'meh_allowed_roles', array( self::HUB_ROLE ) );
	}

	/**
	 * Leave no current user, custom role or saved setting behind.
	 *
	 * @return void
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		remove_role( self::MANAGER_ROLE );
		delete_option( 'meh_allowed_roles' );

		parent::tear_down();
	}

	/**
	 * Sign in a user holding the given role.
	 *
	 * @param string $role Role slug.
	 * @return void
	 */
	private function sign_in( $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * The role list is the manager role, and only that.
	 *
	 * @return void
	 */
	public function test_only_the_manager_role_is_granted() {
		$this->assertSame( array( self::MANAGER_ROLE ), WpbsCapabilities::roles() );
	}

	/**
	 * The hooks the bootstrap must have registered.
	 *
	 * Asserted because everything else here applies the filters by hand: without
	 * this, the whole class would pass with `WpbsCapabilities::init()` never
	 * called from the plugin at all.
	 *
	 * @return void
	 */
	public function test_bootstrap_registers_the_capability_filters() {
		foreach ( WpbsCapabilities::PAGE_FILTERS as $filter ) {
			$this->assertSame(
				WpbsCapabilities::FILTER_PRIORITY,
				has_filter( $filter, array( WpbsCapabilities::class, 'page_capability' ) ),
				sprintf( 'The %s filter is not hooked at the expected priority.', $filter )
			);
		}

		$this->assertSame(
			WpbsCapabilities::FILTER_PRIORITY,
			has_filter( 'wpbs_menu_page_capability', array( WpbsCapabilities::class, 'menu_capability' ) ),
			'The WP Booking System menu capability is not filtered.'
		);
	}

	/**
	 * Every mutation WPBS dispatches is guarded, and guarded before WPBS acts.
	 *
	 * WPBS's own handlers sit at priority 50, so anything above that would run
	 * after the discount had already been written.
	 *
	 * @return void
	 */
	public function test_bootstrap_guards_every_mutation_ahead_of_wpbs() {
		foreach ( WpbsCapabilities::GUARDED_ACTIONS as $action ) {
			$priority = has_action( $action, array( WpbsCapabilities::class, 'guard_action' ) );

			$this->assertNotFalse( $priority, sprintf( 'The %s action is unguarded.', $action ) );
			$this->assertLessThan( 50, $priority, sprintf( 'The %s guard runs after WPBS has acted.', $action ) );
		}
	}

	/**
	 * An administrator is left on `manage_options`.
	 *
	 * @return void
	 */
	public function test_administrator_keeps_manage_options() {
		$this->sign_in( 'administrator' );

		foreach ( WpbsCapabilities::PAGE_FILTERS as $filter ) {
			$this->assertSame(
				'manage_options',
				apply_filters( $filter, 'manage_options' ),
				sprintf( 'An administrator was given a different capability on %s.', $filter )
			);
		}
	}

	/**
	 * A manager reaches both screens.
	 *
	 * @return void
	 */
	public function test_manager_is_granted_read() {
		$this->sign_in( self::MANAGER_ROLE );

		// The premise: a manager is not an administrator, so the grant below is
		// doing the work rather than `manage_options` already passing.
		$this->assertFalse( current_user_can( 'manage_options' ) );

		foreach ( WpbsCapabilities::PAGE_FILTERS as $filter ) {
			$this->assertSame(
				'read',
				apply_filters( $filter, 'manage_options' ),
				sprintf( 'A manager was not granted access on %s.', $filter )
			);
		}

		// And the menu the two screens hang off, or they would appear nowhere.
		$this->assertSame( 'read', apply_filters( 'wpbs_menu_page_capability', 'manage_options' ) );
	}

	/**
	 * Hub access is not enough on its own.
	 *
	 * The separation the role list exists for: a user the Access setting admits to
	 * `/bookings` and the REST API does not thereby get to price the events.
	 *
	 * @return void
	 */
	public function test_hub_access_alone_does_not_grant_the_screens() {
		$this->sign_in( self::HUB_ROLE );

		// The premise: this user really is admitted to the hub.
		$this->assertTrue( Auth::current_user_can_access() );

		foreach ( WpbsCapabilities::PAGE_FILTERS as $filter ) {
			$this->assertSame(
				'manage_options',
				apply_filters( $filter, 'manage_options' ),
				sprintf( 'A hub user without the manager role was let through on %s.', $filter )
			);
		}
	}

	/**
	 * A role outside both lists is refused.
	 *
	 * @return void
	 */
	public function test_outsider_is_refused() {
		$this->sign_in( 'subscriber' );

		$this->assertFalse( Auth::current_user_can_access() );

		foreach ( WpbsCapabilities::PAGE_FILTERS as $filter ) {
			$this->assertSame( 'manage_options', apply_filters( $filter, 'manage_options' ) );
		}
	}

	/**
	 * A signed-out visitor is refused too.
	 *
	 * @return void
	 */
	public function test_signed_out_visitor_is_refused() {
		wp_set_current_user( 0 );

		foreach ( WpbsCapabilities::PAGE_FILTERS as $filter ) {
			$this->assertSame( 'manage_options', apply_filters( $filter, 'manage_options' ) );
		}
	}

	/**
	 * The role list can be widened without touching the class.
	 *
	 * @return void
	 */
	public function test_roles_filter_can_widen_the_grant() {
		$this->sign_in( self::HUB_ROLE );

		$widen = static function () {
			return array( WpbsCapabilitiesTest::MANAGER_ROLE, WpbsCapabilitiesTest::HUB_ROLE );
		};

		add_filter( 'meh_wpbs_discounts_roles', $widen );

		$this->assertSame( 'read', apply_filters( WpbsCapabilities::PAGE_FILTERS[0], 'manage_options' ) );

		remove_filter( 'meh_wpbs_discounts_roles', $widen );
	}

	/**
	 * The grant can be withdrawn outright.
	 *
	 * @return void
	 */
	public function test_access_filter_can_narrow_the_grant() {
		$this->sign_in( self::MANAGER_ROLE );

		add_filter( 'meh_wpbs_discounts_access', '__return_false' );

		$this->assertSame( 'manage_options', apply_filters( WpbsCapabilities::PAGE_FILTERS[0], 'manage_options' ) );

		remove_filter( 'meh_wpbs_discounts_access', '__return_false' );
	}

	/**
	 * A manager's mutations run.
	 *
	 * @return void
	 */
	public function test_guard_lets_a_manager_through() {
		$this->sign_in( self::MANAGER_ROLE );

		WpbsCapabilities::guard_action();

		// Reaching here is the assertion: the guard returned rather than dying.
		$this->assertTrue( WpbsCapabilities::current_user_can_manage() );
	}

	/**
	 * A non-manager's mutations are refused with a 403, before WPBS writes.
	 *
	 * Asserted for a user the hub admits, because that is the caller most likely
	 * to reach a WPBS screen at all.
	 *
	 * @return void
	 */
	public function test_guard_refuses_a_non_manager() {
		$this->sign_in( self::HUB_ROLE );

		$this->expectException( WPDieException::class );
		$this->expectExceptionCode( 403 );

		WpbsCapabilities::guard_action();
	}
}

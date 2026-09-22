<?php
/**
 * WP Booking System capability overrides for Discounts and Coupons.
 *
 * WPBS registers every admin screen through one generic submenu system, and each
 * screen's capability passes through a filter of its own before
 * `add_submenu_page()` sees it. Its premium bundle also ships a user-restrictions
 * module that reads the roles ticked in *WPBS → Settings → General → User Role
 * Permissions* and, for a user holding one of them, drops that capability from
 * `manage_options` to `read`. The module registers that behaviour for calendars,
 * bookings, reporting, forms and the dashboard — and for nothing else. The
 * Discounts add-on's two screens were never wired into it, so they keep the
 * `manage_options` default and stay administrator-only however WPBS itself is
 * configured.
 *
 * This class closes that gap from the outside, for the `manager` role alone (see
 * `self::ROLES`), and it does so without touching a line of WPBS: the filters it
 * hooks are the plugin's own extension points.
 *
 *   - `wpbs_submenu_page_capability_discounts` — Discounts screen.
 *   - `wpbs_submenu_page_capability_coupons`   — Coupons screen.
 *   - `wpbs_menu_page_capability`              — the WP Booking System menu the
 *                                                two screens hang off.
 *
 * Three decisions worth stating:
 *
 * - **`read`, not `manage_options`.** The obvious-looking alternative — granting
 *   the role `manage_options` so WPBS's own check passes — hands out site-wide
 *   administrator rights to reach one screen. Lowering the requirement to `read`
 *   instead is the pattern WPBS uses internally
 *   (`wpbs_set_calendars_submenu_page_capabilities()`), and it keeps the decision
 *   here, in one readable role list, rather than in the WordPress roles table.
 *
 * - **The parent menu is filtered too.** WordPress hides a top-level menu whose
 *   own capability the user fails, and it hides each submenu the user fails
 *   independently, so opening up the menu exposes no screen this class has not
 *   opened up. Without it the two screens would exist but appear nowhere, being
 *   reachable only by typing `admin.php?page=wpbs-discounts`.
 *
 * - **The write handlers are guarded.** WPBS dispatches every discount and coupon
 *   mutation through `do_action( 'wpbs_action_' . $_REQUEST['wpbs_action'] )` on
 *   `admin_init`, and the handlers behind it verify a nonce and no capability
 *   whatsoever. Page visibility is therefore the only thing standing between a
 *   user and deleting every discount on the site. A non-administrator cannot mint
 *   the nonce today, so this guard forbids nothing that was previously possible —
 *   it is there so that widening page access widens exactly page access, and so
 *   the role list governs the writes as well as the view.
 *
 * @package MarthrownEnquiryHub
 */

namespace MarthrownEnquiryHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WpbsCapabilities
 */
class WpbsCapabilities {

	/**
	 * The capability WPBS asks for by default on the screens we open up.
	 */
	const DEFAULT_CAPABILITY = 'manage_options';

	/**
	 * The capability granted in its place.
	 *
	 * Every signed-in user holds `read`, so the gate becomes role membership rather
	 * than a WordPress capability.
	 */
	const GRANTED_CAPABILITY = 'read';

	/**
	 * WPBS capability filters for the Discounts and Coupons screens.
	 *
	 * Both are declared by the Discounts add-on. When the add-on is absent the
	 * filters are never applied and these hooks simply never fire.
	 */
	const PAGE_FILTERS = array(
		'wpbs_submenu_page_capability_discounts',
		'wpbs_submenu_page_capability_coupons',
	);

	/**
	 * Mutations the Discounts add-on dispatches through the `wpbs_action_*` hook.
	 *
	 * WPBS's own handlers sit at priority 50, so the guard runs first.
	 */
	const GUARDED_ACTIONS = array(
		'wpbs_action_add_discount',
		'wpbs_action_edit_discount',
		'wpbs_action_trash_discount',
		'wpbs_action_restore_discount',
		'wpbs_action_delete_discount',
		'wpbs_action_duplicate_discount',
		'wpbs_action_add_coupon',
		'wpbs_action_edit_coupon',
		'wpbs_action_trash_coupon',
		'wpbs_action_restore_coupon',
		'wpbs_action_delete_coupon',
		'wpbs_action_duplicate_coupon',
	);

	/**
	 * Priority the capability filters run at.
	 *
	 * After WPBS's own user-restrictions callbacks (priority 10) so that, on the
	 * parent menu filter they share, this class has the last word.
	 */
	const FILTER_PRIORITY = 20;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		foreach ( self::PAGE_FILTERS as $filter ) {
			add_filter( $filter, array( __CLASS__, 'page_capability' ), self::FILTER_PRIORITY );
		}

		add_filter( 'wpbs_menu_page_capability', array( __CLASS__, 'menu_capability' ), self::FILTER_PRIORITY );

		foreach ( self::GUARDED_ACTIONS as $action ) {
			add_action( $action, array( __CLASS__, 'guard_action' ), 1 );
		}
	}

	/**
	 * Roles granted access to Discounts and Coupons.
	 *
	 * Deliberately its own list rather than `Auth::allowed_roles()`. The hub's
	 * Access setting decides who may work enquiries and bookings, which is a wider
	 * group than should be pricing the events: discounts and coupons are money, and
	 * WPBS offers no view-only mode over them (see `guard_action()`), so everyone
	 * admitted here can also delete every discount on the site. `manager` is a
	 * custom role added on this site, not a WordPress one.
	 */
	const ROLES = array( 'manager' );

	/**
	 * Roles granted access to Discounts and Coupons.
	 *
	 * @return string[]
	 */
	public static function roles() {
		/**
		 * Filter the roles that may reach WPBS Discounts and Coupons.
		 *
		 * Administrators are admitted regardless and are not in this list, so
		 * emptying it does not lock anyone out of the screens.
		 *
		 * @param string[] $roles Role slugs.
		 */
		return (array) apply_filters( 'meh_wpbs_discounts_roles', self::ROLES );
	}

	/**
	 * Whether the current user may work with discounts and coupons.
	 *
	 * Administrators always may. Everyone else must hold one of `self::roles()` —
	 * hub access alone is not enough, and is not consulted.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		if ( current_user_can( self::DEFAULT_CAPABILITY ) ) {
			return true;
		}

		$allowed = false;

		if ( is_user_logged_in() ) {
			$user    = wp_get_current_user();
			$allowed = (bool) array_intersect( self::roles(), (array) $user->roles );
		}

		/**
		 * Filter whether the current user may reach WPBS Discounts and Coupons.
		 *
		 * The last word on the decision, after role membership has been resolved.
		 *
		 * @param bool $allowed Whether access is granted.
		 */
		return (bool) apply_filters( 'meh_wpbs_discounts_access', $allowed );
	}

	/**
	 * Capability required for the Discounts and Coupons screens.
	 *
	 * @param string $capability Capability WPBS would otherwise require.
	 * @return string
	 */
	public static function page_capability( $capability ) {
		// Never lower the bar for a user who already clears it: an administrator
		// keeps `manage_options`, so nothing about their access changes.
		if ( current_user_can( self::DEFAULT_CAPABILITY ) ) {
			return self::DEFAULT_CAPABILITY;
		}

		return self::current_user_can_manage() ? self::GRANTED_CAPABILITY : $capability;
	}

	/**
	 * Capability required for the WP Booking System menu itself.
	 *
	 * Opening the menu reveals no screen on its own: WordPress tests each submenu
	 * against its own capability, so a user sees only what they were granted —
	 * which, for a hub role WPBS itself knows nothing about, is Discounts and
	 * Coupons and nothing else.
	 *
	 * @param string $capability Capability WPBS would otherwise require.
	 * @return string
	 */
	public static function menu_capability( $capability ) {
		return self::page_capability( $capability );
	}

	/**
	 * Refuse a discount or coupon mutation from a user we have not admitted.
	 *
	 * Runs ahead of WPBS's handler, which checks a nonce and nothing else.
	 *
	 * @return void
	 */
	public static function guard_action() {
		if ( self::current_user_can_manage() ) {
			return;
		}

		wp_die(
			esc_html__( 'You are not allowed to manage discounts or coupons.', 'marthrown-enquiry-hub' ),
			esc_html__( 'Forbidden', 'marthrown-enquiry-hub' ),
			array( 'response' => 403 )
		);
	}
}

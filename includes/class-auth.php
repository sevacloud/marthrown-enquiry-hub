<?php
/**
 * Shared authorization.
 *
 * Single source of truth for who may access the hub — used by both the REST
 * controllers (permission_callback) and the admin/front-end pages.
 *
 * @package MarthrownEnquiryHub
 */

namespace MarthrownEnquiryHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Auth
 */
class Auth {

	/**
	 * Roles allowed by default when nothing has been saved yet.
	 */
	const DEFAULT_ROLES = array( 'administrator', 'manager', 'operations' );

	/**
	 * Roles allowed to access the hub.
	 *
	 * Read from the Access section of the settings screen, falling back to the
	 * defaults. Administrators are always included so access can't be lost.
	 *
	 * @return string[]
	 */
	public static function allowed_roles() {
		$saved = get_option( 'meh_allowed_roles', null );
		$roles = is_array( $saved ) ? $saved : self::DEFAULT_ROLES;

		if ( ! in_array( 'administrator', $roles, true ) ) {
			$roles[] = 'administrator';
		}

		/**
		 * Filter the roles allowed to access the Enquiry Hub.
		 *
		 * @param string[] $roles Role slugs.
		 */
		return (array) apply_filters( 'meh_allowed_roles', $roles );
	}

	/**
	 * Whether the current user may access the hub and its REST API.
	 *
	 * @return bool
	 */
	public static function current_user_can_access() {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Administrators always pass, regardless of custom role naming.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$user = wp_get_current_user();
		return (bool) array_intersect( self::allowed_roles(), (array) $user->roles );
	}

	/**
	 * REST permission callback.
	 *
	 * @return bool
	 */
	public static function rest_permission() {
		return self::current_user_can_access();
	}

	/**
	 * Build the login URL, honouring whatever hides the site's login screen.
	 *
	 * In order:
	 *
	 * 1. WordPress's own `wp_login_url()`, when something has already moved it
	 *    away from `wp-login.php`. Login-hiding security plugins filter
	 *    `login_url` to produce their masked address in exactly the form they
	 *    accept. A hand-built `/admin-console/?redirect_to=…` that does not
	 *    match that form is what such a plugin answers with a "forbidden for
	 *    security reasons" page instead of the login form, so their address
	 *    wins whenever they offer one.
	 * 2. `/{MEH_LOGIN_SLUG}/` (default `admin-console`), for a site that hides
	 *    the login screen without filtering `login_url`.
	 * 3. Plain `wp_login_url()`.
	 *
	 * The result is filterable via `meh_login_url`.
	 *
	 * @param string $redirect_to URL to return to after login.
	 * @return string
	 */
	public static function login_url( $redirect_to = '' ) {
		$core = wp_login_url( $redirect_to );
		$slug = defined( 'MEH_LOGIN_SLUG' ) ? trim( (string) MEH_LOGIN_SLUG, '/' ) : '';

		if ( false === strpos( (string) $core, 'wp-login.php' ) ) {
			$url = $core;
		} elseif ( $slug ) {
			$url = home_url( '/' . $slug . '/' );
			if ( $redirect_to ) {
				// Match core's wp_login_url() encoding.
				$url = add_query_arg( 'redirect_to', rawurlencode( $redirect_to ), $url );
			}
		} else {
			$url = $core;
		}

		/**
		 * Filter the login URL used by the hub's redirects.
		 *
		 * @param string $url         Login URL.
		 * @param string $redirect_to Post-login return URL.
		 */
		return apply_filters( 'meh_login_url', $url, $redirect_to );
	}

	/**
	 * Whether a given user may use the hub (the same rule as
	 * current_user_can_access(), for a user who is not the current one yet,
	 * as in the `login_redirect` filter).
	 *
	 * @param \WP_User|mixed $user User.
	 * @return bool
	 */
	public static function user_can_access( $user ) {
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return false;
		}

		if ( user_can( $user, 'manage_options' ) ) {
			return true;
		}

		return (bool) array_intersect( self::allowed_roles(), (array) $user->roles );
	}
}

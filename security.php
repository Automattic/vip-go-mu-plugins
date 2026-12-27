<?php

/*
Plugin Name: VIP Security
Description: Various security enhancements
Author: Automattic
Version: 1.2
License: GPL version 2 or later - http://www.gnu.org/licenses/old-licenses/gpl-2.0.html
*/

// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

require_once __DIR__ . '/security/class-lockout.php';
require_once __DIR__ . '/security/machine-user.php';
require_once __DIR__ . '/security/class-private-sites.php';
require_once __DIR__ . '/security/login-error.php';
require_once __DIR__ . '/security/password.php';

use Automattic\VIP\Utils\Context;

define( 'CACHE_GROUP_LOGIN_LIMIT', 'vip_login_limit' );
define( 'CACHE_GROUP_XMLRPC_LOGIN_LIMIT', 'vip_xmlrpc_login_limit' );
define( 'CACHE_GROUP_LOST_PASSWORD_LIMIT', 'vip_lost_password_limit' );
define( 'CACHE_GROUP_LOGIN_ATTEMPT', 'vip_login_limit_attempt' );
define( 'CACHE_KEY_LOCK_PREFIX', 'locked_' );
define( 'ERROR_CODE_LOGIN_LIMIT_EXCEEDED', 'login_limit_exceeded' );
define( 'ERROR_CODE_LOST_PASSWORD_LIMIT_EXCEEDED', 'lost_password_limit_exceeded' );

// Users are network-wide, so their limits are too.
wp_cache_add_global_groups( [ CACHE_GROUP_LOGIN_LIMIT, CACHE_GROUP_XMLRPC_LOGIN_LIMIT, CACHE_GROUP_LOST_PASSWORD_LIMIT, CACHE_GROUP_LOGIN_ATTEMPT ] );
// The current login attempt and the accounts core found for it, kept for the current request only.
wp_cache_add_non_persistent_groups( [ CACHE_GROUP_LOGIN_ATTEMPT ] );

// If the site has any privacy restrictions (enabled by constant, ip restriction, http basic auth), initialize the Private_Sites module
if ( \Automattic\VIP\Security\Private_Sites::has_privacy_restrictions() ) {
	\Automattic\VIP\Security\Private_Sites::instance();
}

/**
 * Enforces strict username sanitization.
 *
 * @param string  $username
 * @return string
 */
function vip_strict_sanitize_username( $username ) {
	if ( ! is_scalar( $username ) ) {
		return '';
	}

	if ( is_email( $username ) ) {
		// We don't want to do this strict filter on email addresses. Sanitize the email and return.
		$username = sanitize_email( $username );
		return $username;
	}

	$username = sanitize_user( $username, true );

	return $username;
}

/**
 * Return the logins of the accounts core found for the current login attempt with this username.
 *
 * WordPress matches a username to an account in more ways than a string compare can (case, the
 * account's email address, characters the database collation treats as equal), so failed attempts
 * count against the accounts core actually found.
 *
 * @internal
 *
 * @param string $username The username or email address as entered.
 * @return string[]
 */
function _vip_login_limit_attempt_logins( $username ) {
	$attempt = wp_cache_get( 'attempt', CACHE_GROUP_LOGIN_ATTEMPT );

	return is_array( $attempt ) && $attempt['username'] === $username ? $attempt['logins'] : [];
}

/**
 * Return the username that login and password reset limits apply to.
 *
 * @internal
 *
 * @param string $username An account's login, or a username or email address as entered.
 * @return string
 */
function _vip_login_limit_username( $username ) {
	// Fold characters the database matches to ASCII, such as fullwidth letters, before the rest are stripped.
	if ( is_string( $username ) && class_exists( 'Normalizer' ) ) {
		$normalized = Normalizer::normalize( $username, Normalizer::FORM_KC );
		if ( false !== $normalized ) {
			$username = $normalized;
		}
	}

	return strtolower( vip_strict_sanitize_username( $username ) );
}

/**
 * Return the cache group that the current request's login attempts count against.
 *
 * XML-RPC logins have their own username limit, so failed XML-RPC logins, often from bots on many IP
 * addresses guessing passwords, don't lock users out of wp-login.php. Lockouts from other logins still
 * apply to XML-RPC, see wpcom_vip_login_limiter_authenticate(). FedRAMP sites keep one limit for all
 * logins, as their thresholds implement FedRAMP's unsuccessful logon attempts control (AC-7).
 *
 * @internal
 *
 * @return string
 */
function _vip_login_limit_cache_group() {
	return Context::is_xmlrpc_api() && ! Context::is_fedramp() ? CACHE_GROUP_XMLRPC_LOGIN_LIMIT : CACHE_GROUP_LOGIN_LIMIT;
}

/**
 * Return the cache group that holds the counter and lock of one type of limit.
 *
 * Only the username limit is XML-RPC's own. The IP address and IP address + username limits are shared
 * with other logins, so XML-RPC doesn't give an IP address more guesses.
 *
 * @internal
 *
 * @param string $type        The type of limit: ip, ip_username or username.
 * @param string $cache_group The cache group the attempt counts against.
 * @return string
 */
function _vip_login_limit_type_group( $type, $cache_group ) {
	return CACHE_GROUP_XMLRPC_LOGIN_LIMIT === $cache_group && 'username' !== $type ? CACHE_GROUP_LOGIN_LIMIT : $cache_group;
}

/**
 * Start tracking the accounts core finds for a login attempt.
 *
 * @internal
 *
 * @param null|WP_User|WP_Error $user     The result so far.
 * @param string                $username The username or email address as entered.
 * @return null|WP_User|WP_Error
 */
function _vip_login_limit_start_attempt( $user, $username ) {
	$attempt = [
		'username' => $username,
		'logins'   => [],
	];
	wp_cache_set( 'attempt', $attempt, CACHE_GROUP_LOGIN_ATTEMPT );

	return $user;
}
add_filter( 'authenticate', '_vip_login_limit_start_attempt', PHP_INT_MIN, 2 );

/**
 * Apply the login limits to an account core found, before core or any other callback checks its password.
 *
 * Records the account for the current attempt and refuses it when it's locked, so later callbacks get the error
 * instead of the account. Sites that unhook wpcom_vip_login_limiter_authenticate() keep the limit off here too.
 *
 * Accounts with a restricted login are skipped: logging in by that login is refused anyway, and counting guesses
 * of it against the account would lock the account out of logging in by email. Their limits stay with the
 * username as entered.
 *
 * @internal
 *
 * @param WP_User|WP_Error $user The account core found for the login attempt.
 * @return WP_User|WP_Error
 */
function _vip_login_limit_check_user( $user ) {
	if ( ! $user instanceof WP_User || wpcom_vip_is_restricted_username( $user->user_login ) ) {
		return $user;
	}

	$attempt = wp_cache_get( 'attempt', CACHE_GROUP_LOGIN_ATTEMPT );
	if ( is_array( $attempt ) && ! in_array( $user->user_login, $attempt['logins'], true ) ) {
		$attempt['logins'][] = $user->user_login;
		wp_cache_set( 'attempt', $attempt, CACHE_GROUP_LOGIN_ATTEMPT );
	}

	if ( false === has_filter( 'authenticate', 'wpcom_vip_login_limiter_authenticate' ) ) {
		return $user;
	}

	return wpcom_vip_login_limiter_authenticate( $user, $user->user_login, '' );
}
add_filter( 'wp_authenticate_user', '_vip_login_limit_check_user', PHP_INT_MIN );

/**
 * When a login attempt succeeds, count it against any other account core checked first: its password check failed.
 *
 * Runs on every authentication, including XML-RPC, which doesn't fire wp_login.
 * Sites that unhook wpcom_vip_login_limiter() don't count failed logins, so this is skipped too.
 *
 * @internal
 *
 * @param null|WP_User|WP_Error $user     The result of the login attempt.
 * @param string                $username The username or email address as entered.
 * @return null|WP_User|WP_Error
 */
function _vip_login_limit_count_other_accounts( $user, $username ) {
	if ( ! $user instanceof WP_User || false === has_action( 'wp_login_failed', 'wpcom_vip_login_limiter' ) ) {
		return $user;
	}

	// The attempt as a whole succeeded, so it doesn't count against the IP address.
	foreach ( array_diff( _vip_login_limit_attempt_logins( $username ), [ $user->user_login ] ) as $account ) {
		wpcom_vip_track_auth_attempt( $account, _vip_login_limit_cache_group(), false );
	}

	return $user;
}
add_filter( 'authenticate', '_vip_login_limit_count_other_accounts', PHP_INT_MAX, 2 );

/**
 * Return the request's IP address that login and password reset limits apply to.
 *
 * @internal
 *
 * @return string The IP address, or an empty string when it isn't valid.
 */
function _vip_login_limit_ip() {
	// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders
	return filter_var( $_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP, [ 'options' => [ 'default' => '' ] ] );
}

function wpcom_vip_is_restricted_username( $username ) {
	$username = _vip_login_limit_username( $username );

	return 'admin' === $username
		|| strtolower( WPCOM_VIP_MACHINE_USER_LOGIN ) === $username
		|| ( 'vipgo' === $username && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' !== constant( 'WP_ENVIRONMENT_TYPE' ) );
}

/**
 * Return the defaults for login and password reset authorization limits, windows, and lockout periods.
 *
 * @internal The values are subject to change without notice.
 */
function _vip_get_auth_count_limit_defaults() {
	if ( Context::is_fedramp() ) {
		return [
			'ip_username_login'          => 3,
			'ip_login'                   => 5,
			'username_login'             => 10,
			'ip_username_password_reset' => 3,
			'ip_password_reset'          => 3,
			'username_password_reset'    => 15,

			'ip_username_window'         => MINUTE_IN_SECONDS * 15,
			'ip_window'                  => MINUTE_IN_SECONDS * 15,
			'username_window'            => MINUTE_IN_SECONDS * 15,

			'ip_username_lockout'        => MINUTE_IN_SECONDS * 30,
			'ip_lockout'                 => MINUTE_IN_SECONDS * 30,
			'username_lockout'           => MINUTE_IN_SECONDS * 30,
		];
	}


	return [
		'ip_username_login'          => 5,
		'ip_login'                   => 50,
		'username_login'             => 25,
		'ip_username_password_reset' => 3,
		'ip_password_reset'          => 3,
		'username_password_reset'    => 15,

		'ip_username_window'         => MINUTE_IN_SECONDS * 5,
		'ip_window'                  => MINUTE_IN_SECONDS * 60,
		'username_window'            => MINUTE_IN_SECONDS * 25,

		'ip_username_lockout'        => MINUTE_IN_SECONDS * 5,
		'ip_lockout'                 => MINUTE_IN_SECONDS * 60,
		'username_lockout'           => MINUTE_IN_SECONDS * 25,
	];
}

/**
 * Return the cache keys used for login and forgotten password rate limiting.
 *
 * @internal
 *
 * @param string      $raw_username The username to use for the cache keys.
 * @param string|null $ip           A valid IP address to use for the cache keys. Defaults to the request's.
 * @return array Associative array of cache keys.
 */
function _vip_login_cache_keys( $raw_username, $ip = null ) {
	$username = _vip_login_limit_username( $raw_username );
	$ip       = $ip ?? _vip_login_limit_ip();

	// One IPv6 client usually has a whole /64, so its addresses share limits. IPv4-mapped addresses (::ffff:0:0/96) are kept whole.
	$packed_ip = (string) inet_pton( $ip );
	if ( 16 === strlen( $packed_ip ) && ! str_starts_with( $packed_ip, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
		$ip = inet_ntop( substr( $packed_ip, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	// Each key type has its own prefix so that a username can't match an IP address key.
	return [
		'ip_username_cache_key' => 'ip_username:' . $ip . '|' . $username,
		'ip_cache_key'          => 'ip:' . $ip,
		'username_cache_key'    => 'username:' . $username,
	];
}

/**
 * Check if counts for the given username and IP address are above the given thresholds.
 * If so, the account is locked for a period of time.
 *
 * @internal
 *
 * @param string $username    The username to check.
 * @param string $cache_group The cache group to use for the rate limiting.
 * @param bool   $count_ip    Whether the attempt counted against the IP address. If not, the IP limit isn't checked.
 */
function _vip_maybe_temporary_lock_account( $username, $cache_group, $count_ip = true ) {
	$cache_keys = _vip_login_cache_keys( $username );
	$defaults   = _vip_get_auth_count_limit_defaults();

	$ip_username_count = wp_cache_get( $cache_keys['ip_username_cache_key'], _vip_login_limit_type_group( 'ip_username', $cache_group ) );
	$ip_count          = $count_ip ? wp_cache_get( $cache_keys['ip_cache_key'], _vip_login_limit_type_group( 'ip', $cache_group ) ) : 0;
	$username_count    = wp_cache_get( $cache_keys['username_cache_key'], _vip_login_limit_type_group( 'username', $cache_group ) );
	$ip                = _vip_login_limit_ip();
	$event_type        = CACHE_GROUP_LOST_PASSWORD_LIMIT === $cache_group ? 'password_reset' : 'login';

	/**
	 * Filters the threshold for limiting logins by IP + username combination.
	 *
	 * @param int    $threshold IP + Username combination login threshold.
	 * @param string $ip        IP address of the login request.
	 * @param string $username  Username of the login request.
	 */
	$ip_username_threshold = apply_filters( "wpcom_vip_ip_username_{$event_type}_threshold", $defaults[ "ip_username_{$event_type}" ], $ip, $username );

	/**
	 * Filters the threshold for limiting logins by IP.
	 *
	 * @param int    $threshold IP login threshold.
	 * @param string $ip        IP address of the login request.
	 */
	$ip_threshold = apply_filters( "wpcom_vip_ip_{$event_type}_threshold", $defaults[ "ip_{$event_type}" ], $ip );

	/**
	 * Filters the threshold for limiting logins by username.
	 *
	 * @param int    $threshold Username login threshold.
	 * @param string $username  Username of the login request.
	 */
	$username_threshold = apply_filters( "wpcom_vip_username_{$event_type}_threshold", $defaults[ "username_{$event_type}" ], $username );

	$is_restricted_username = wpcom_vip_is_restricted_username( $username );
	if ( $is_restricted_username ) {
		$ip_username_threshold = 2;
	}

	if ( $ip_username_count >= $ip_username_threshold || $ip_count >= $ip_threshold || $username_count >= $username_threshold ) {
		$lock_reason = 'username';
		if ( $ip_username_count >= $ip_username_threshold ) {
			$lock_reason = 'ip_username';
		} elseif ( $ip_count >= $ip_threshold ) {
			$lock_reason = 'ip';
		}

		$default_lockout = $defaults[ "{$lock_reason}_lockout" ];
		/**
		 * Filters the length of locked out time.
		 * vip_<login|password_reset>_<ip|ip_username|username>_lockout
		 *
		 * @param int    $lock_interval Seconds count of the lockout.
		 * @param string $username      Username of the request.
		 */
		$lock_interval = apply_filters( "vip_{$event_type}_{$lock_reason}_lockout", $default_lockout, $username );

		$lock_key   = CACHE_KEY_LOCK_PREFIX . $cache_keys[ "{$lock_reason}_cache_key" ];
		$lock_group = _vip_login_limit_type_group( $lock_reason, $cache_group );

		// Attempts refused while locked count too, but don't extend the lock or report it again. That includes
		// XML-RPC's own lock while the same lock for all logins, which refuses XML-RPC too, is in place.
		$is_locked_for_all_logins = CACHE_GROUP_XMLRPC_LOGIN_LIMIT === $lock_group && wp_cache_get( $lock_key, CACHE_GROUP_LOGIN_LIMIT );
		if ( $is_locked_for_all_logins || ! wp_cache_add( $lock_key, true, $lock_group, $lock_interval ) ) { // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
			return;
		}

		/**
		 * Fires when a login limit or password reset is exceeded.
		 *
		 * @param string $username Username of the request.
		 */
		do_action( "{$event_type}_limit_exceeded", $username );

		_vip_log_auth_lockout( $lock_reason, $username, $ip, $lock_interval );
	}
}

/**
 * Log a confirmed authentication or password reset lockout.
 *
 * @internal
 * @param string $lock_reason Quota that was locked.
 * @param string $username Username of the request.
 * @param string $ip IP address of the request.
 * @param int    $lock_interval Lockout duration in seconds.
 */
function _vip_log_auth_lockout( $lock_reason, $username, $ip, $lock_interval ) {
	\Automattic\VIP\Logstash\log2logstash( array(
		'severity' => 'warning',
		'feature'  => "security_lockout_{$lock_reason}",
		'message'  => sprintf( 'User locked out due to %s lockout. Username: %s, IP: %s, Interval: %d', $lock_reason, $username, $ip, $lock_interval ),
		'extra'    => [
			'uri'              => isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( $_SERVER['REQUEST_URI'] ) : '',
			'http_method'      => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( $_SERVER['REQUEST_METHOD'] ) : '',
			'username'         => vip_strict_sanitize_username( $username ),
			'lockout_type'     => $lock_reason,
			'lockout_duration' => $lock_interval,
			'ip_address'       => $ip,
		],
	) );
}


/**
 * Tracks and caches IP, IP|Username events, and Username events.
 * We're tracking IP, and IP|Username events for both login attempts and
 * password resets but only tracking Username events for password resets.
 *
 * @param string $username    The username to track.
 * @param string $cache_group The cache group to track the $username to.
 * @param bool   $count_ip    Whether to count the attempt against the IP address too. Defaults to true.
 */
function wpcom_vip_track_auth_attempt( $username, $cache_group, $count_ip = true ) {
	$cache_keys = _vip_login_cache_keys( $username );
	$defaults   = _vip_get_auth_count_limit_defaults();

	foreach ( $count_ip ? [ 'ip', 'ip_username', 'username' ] : [ 'ip_username', 'username' ] as $type ) {
		$event_type = CACHE_GROUP_LOST_PASSWORD_LIMIT === $cache_group ? 'password_reset' : 'login';
		$default    = $defaults[ "{$type}_window" ];

		/**
		 * Filters the window for tracking login attempts.
		 * vip_<login|password_reset>_<ip|ip_username|username>_window
		 *
		 * @param int    $window   Seconds count in the window.
		 * @param string $username Username of the request.
		 */
		$event_window = apply_filters( "vip_{$event_type}_{$type}_window", $default, $username );
		$type_group   = _vip_login_limit_type_group( $type, $cache_group );

		wp_cache_add( $cache_keys[ "{$type}_cache_key" ], 0, $type_group, $event_window ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
		wp_cache_incr( $cache_keys[ "{$type}_cache_key" ], 1, $type_group );
	}

	_vip_maybe_temporary_lock_account( $username, $cache_group, $count_ip );
}

add_filter( 'vip_login_ip_username_window', function ( $window, $username ) {
	if ( wpcom_vip_is_restricted_username( $username ) ) {
		// Longer, more-strict interval when logging in as admin
		return HOUR_IN_SECONDS + $window;
	}

	return $window;
}, 10, 2 );

/**
 * @param string $username
 * @param WP_Error $error
 * @return void
 */
function wpcom_vip_login_limiter( $username, $error ) {
	// `expired_session` must be the only error
	if ( 'expired_session' === $error->get_error_code() ) {
		// Don't track login attempts for expired sessions.
		return;
	}

	// Count the attempt against each account core checked the password of, usually one, or else the username as entered,
	// and once against the IP address.
	$accounts = _vip_login_limit_attempt_logins( $username );
	foreach ( $accounts ? $accounts : [ $username ] as $i => $account ) {
		wpcom_vip_track_auth_attempt( $account, _vip_login_limit_cache_group(), 0 === $i );
	}
}
add_action( 'wp_login_failed', 'wpcom_vip_login_limiter', 10, 2 );

function wpcom_vip_login_limiter_on_success( $username ) {
	$cache_keys = _vip_login_cache_keys( $username );

	wp_cache_decr( $cache_keys['ip_username_cache_key'], 1, CACHE_GROUP_LOGIN_LIMIT );
	wp_cache_decr( $cache_keys['ip_cache_key'], 1, CACHE_GROUP_LOGIN_LIMIT );
}
add_action( 'wp_login', 'wpcom_vip_login_limiter_on_success' );

/**
 * Whether an account is refused logins, whichever username or email it logs in with.
 *
 * @internal
 *
 * @param WP_User $user The account.
 * @return bool
 */
function _vip_is_restricted_account( WP_User $user ) {
	// Accounts named admin can still log in by email.
	$is_restricted = wpcom_vip_is_restricted_username( $user->user_login ) && 'admin' !== _vip_login_limit_username( $user->user_login );

	/**
	 * Filters whether an account is refused logins and login cookies, like `authenticate`.
	 *
	 * @internal For VIP's own accounts, such as the Jetpack connection owner.
	 *
	 * @param WP_User|WP_Error $user     The account, or a WP_Error to refuse it.
	 * @param string           $username The account's login.
	 */
	return $is_restricted || is_wp_error( apply_filters( 'vip_restrict_account_login', $user, $user->user_login ) );
}

function wpcom_vip_limit_logins_for_restricted_usernames( $user, $username ) {
	// Also check the account that was logged in, which another handler may have found by a different username.
	$is_restricted_account = $user instanceof WP_User && ! empty( $username ) && _vip_is_restricted_account( $user );
	if ( wpcom_vip_is_restricted_username( $username ) || $is_restricted_account ) {
		return new WP_Error( 'restricted-login', 'Logins are restricted for that user. Please try a different user account.' );
	}

	return $user;
}
add_filter( 'authenticate', 'wpcom_vip_limit_logins_for_restricted_usernames', 30, 2 ); // core authenticates on 20

/**
 * Refuses a restricted account's login cookie: ends its sessions and stops the request.
 *
 * @internal
 *
 * @param WP_User $user The account whose login cookie is being set or used.
 */
function _vip_refuse_restricted_account_cookie( WP_User $user ) {
	if ( _vip_is_restricted_account( $user ) ) {
		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
		wp_die( 'Logins are restricted for that user. Please try a different user account.', '', [ 'response' => 403 ] );
	}
}

// Logins that don't go through `authenticate`, such as single sign-on, still set login cookies.
add_action( 'set_auth_cookie', function ( $auth_cookie, $expire, $expiration, $user_id ) {
	$user = get_userdata( $user_id );
	if ( $user ) {
		_vip_refuse_restricted_account_cookie( $user );
	}
}, 10, 4 );

// Refuse login cookies that were set some other way, or before the account was restricted, when they're used.
add_action( 'auth_cookie_valid', function ( $cookie_elements, $user ) {
	_vip_refuse_restricted_account_cookie( $user );
}, 10, 2 );

function wpcom_vip_login_limiter_authenticate( $user, $username, $password ) {
	if ( empty( $username ) && empty( $password ) ) {
		return $user;
	}

	// Check the username as entered and its accounts: the one logged in, else the ones core found.
	// A restricted account's limits stay with the username as entered, as in _vip_login_limit_check_user().
	$logged_in = $user instanceof WP_User && ! wpcom_vip_is_restricted_username( $user->user_login );
	$accounts  = $logged_in ? [ $user->user_login ] : _vip_login_limit_attempt_logins( $username );
	// XML-RPC's own username lockouts apply to XML-RPC only, but every login, XML-RPC included, gets the other lockouts.
	$cache_groups = array_unique( [ CACHE_GROUP_LOGIN_LIMIT, _vip_login_limit_cache_group() ] );
	foreach ( array_unique( array_merge( [ $username ], $accounts ) ) as $account ) {
		foreach ( $cache_groups as $cache_group ) {
			$is_login_limited = wpcom_vip_username_is_limited( $account, $cache_group );
			if ( is_wp_error( $is_login_limited ) ) {
				return $is_login_limited;
			}
		}
	}

	return $user;
}
add_filter( 'authenticate', 'wpcom_vip_login_limiter_authenticate', 30, 3 ); // core authenticates on 20

function wpcom_vip_login_limit_dont_show_login_form() {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'post' != strtolower( $_SERVER['REQUEST_METHOD'] ) || ! isset( $_POST['log'] ) ) {
		return;
	}

	// Do some sanitization on the username.
	$username = vip_strict_sanitize_username( $_POST['log'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$error    = wpcom_vip_username_is_limited( $username, CACHE_GROUP_LOGIN_LIMIT );
	if ( is_wp_error( $error ) ) {
		login_header( __( 'Error' ), '', $error );
		login_footer();
		exit;
	}
}
add_action( 'login_form_login', 'wpcom_vip_login_limit_dont_show_login_form' );


function wpcom_vip_login_limit_xmlrpc_error( $error, $user ) {
	static $login_limit_error;

	if ( is_wp_error( $user ) && ERROR_CODE_LOGIN_LIMIT_EXCEEDED === $user->get_error_code() ) {
		// We need to set a persistent error here, as once there is an auth error in a system.multicall, core will no longer trigger any of the rate limit filters for further login attempts in the set.
		$login_limit_error = $user;
	}

	if ( is_wp_error( $login_limit_error ) ) {
		return new IXR_Error( 429, $login_limit_error->get_error_message() );
	}

	return $error;
}
add_filter( 'xmlrpc_login_error', 'wpcom_vip_login_limit_xmlrpc_error', 10, 2 );

function wpcom_set_status_header_on_xmlrpc_failed_login_requests( $error ) {
	if ( ! headers_sent() ) {
		header( "X-XMLRPC-Error-Code: {$error->code}" );
	}

	return $error;
}
add_action( 'xmlrpc_login_error', 'wpcom_set_status_header_on_xmlrpc_failed_login_requests' );

/**
 * @param WP_Error $errors
 * @param WP_User|false $user_data
 */
function wpcom_vip_lost_password_limit( $errors, $user_data ) {
	// Don't bother checking if we're already error-ing out
	if ( $errors->has_errors() ) {
		return $errors;
	}

	if ( false !== $user_data ) {
		$username = $user_data->user_login;
	} elseif ( ! empty( $_POST['user_login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- vip_strict_sanitize_username does sanitization
		$username = vip_strict_sanitize_username( wp_unslash( $_POST['user_login'] ) );
	} else {
		return $errors;
	}

	global $wp_object_cache;

	if ( function_exists( '\Automattic\VIP\Security\is_atomic_password_reset_limit_enabled' ) && \Automattic\VIP\Security\is_atomic_password_reset_limit_enabled() ) {
		if ( is_callable( [ $wp_object_cache, 'get_atomic_counter_prefix' ] ) && is_callable( [ $wp_object_cache, 'supports_atomic_counters' ] ) && $wp_object_cache->supports_atomic_counters( CACHE_GROUP_LOST_PASSWORD_LIMIT ) ) {
			$result = _vip_admit_password_reset( $wp_object_cache, $username );
			if ( is_wp_error( $result ) ) {
				$errors->add( $result->get_error_code(), $result->get_error_message() );
			}

			return $errors;
		}

		do_action( 'vip_password_reset_limit_legacy_fallback' );
	}

	$is_login_limited = wpcom_vip_username_is_limited( $username, CACHE_GROUP_LOST_PASSWORD_LIMIT );

	if ( is_wp_error( $is_login_limited ) ) {
		$errors->add( $is_login_limited->get_error_code(), $is_login_limited->get_error_message() );
		return $errors;
	}

	wpcom_vip_track_auth_attempt( $username, CACHE_GROUP_LOST_PASSWORD_LIMIT );

	return $errors;
}
add_action( 'lostpassword_post', 'wpcom_vip_lost_password_limit', 10, 2 );

/**
 * Charge each applicable reset quota before core can send mail.
 *
 * @internal
 * @param object $cache Object cache with status-aware atomic counters.
 * @param string $username Username of the request.
 * @return true|WP_Error
 */
function _vip_admit_password_reset( $cache, $username ) {
	$group    = CACHE_GROUP_LOST_PASSWORD_LIMIT;
	$keys     = _vip_login_cache_keys( $username );
	$defaults = _vip_get_auth_count_limit_defaults();
	$ip       = _vip_login_limit_ip();
	$limited  = new WP_Error( ERROR_CODE_LOST_PASSWORD_LIMIT_EXCEEDED, __( 'You have exceeded the password reset limit.  Please wait a few minutes and try again.' ) );
	$retry    = new WP_Error( 'vip_password_reset_limit_unavailable', __( 'Password reset is temporarily unavailable. Please try again in a few minutes.' ) );

	$prefix = $cache->get_atomic_counter_prefix( $group );
	if ( false === $prefix ) {
		return $retry;
	}

	// Read the same locks as the legacy limiter, including across flag changes.
	foreach ( $keys as $key ) {
		$lock = $cache->get_with_status( CACHE_KEY_LOCK_PREFIX . $key, $group, $prefix );
		if ( 'error' === $lock['status'] ) {
			return $retry;
		}
		if ( 'found' === $lock['status'] && $lock['value'] ) {
			return $limited;
		}
	}

	$thresholds = [
		'ip_username' => apply_filters( 'wpcom_vip_ip_username_password_reset_threshold', $defaults['ip_username_password_reset'], $ip, $username ),
		'ip'          => apply_filters( 'wpcom_vip_ip_password_reset_threshold', $defaults['ip_password_reset'], $ip ),
		'username'    => apply_filters( 'wpcom_vip_username_password_reset_threshold', $defaults['username_password_reset'], $username ),
	];
	if ( wpcom_vip_is_restricted_username( $username ) ) {
		$thresholds['ip_username'] = 2;
	}

	// Keep legacy integer counters and their original expiry. Charges are not
	// refunded if a later quota refuses the request: cache updates are per key.
	$lock_selected = false;
	foreach ( $thresholds as $type => $threshold ) {
		$key    = $keys[ "{$type}_cache_key" ];
		$window = (int) apply_filters( "vip_password_reset_{$type}_window", $defaults[ "{$type}_window" ], $username );
		$count  = $cache->increment_or_add( $key, $group, $window, $prefix );
		if ( false === $count ) {
			return $retry;
		}

		// A lock can outlive its counter window and appear after the initial read.
		// Check quotas for which this request will not attempt to publish a lock.
		// Legacy locks do not identify their counter window. A concurrent lock
		// can therefore deny a request even if its charge was within the limit.
		if ( $count < $threshold || $lock_selected ) {
			$lock = $cache->get_with_status( CACHE_KEY_LOCK_PREFIX . $key, $group, $prefix );
			if ( 'error' === $lock['status'] ) {
				return $retry;
			}
			if ( 'found' === $lock['status'] && $lock['value'] ) {
				return $limited;
			}
		}

		if ( ! $lock_selected && $count >= $threshold ) {
			$lock_selected = true;
			$lockout       = (int) apply_filters( "vip_password_reset_{$type}_lockout", $defaults[ "{$type}_lockout" ], $username );
			$result        = $cache->add_with_status( CACHE_KEY_LOCK_PREFIX . $key, $group, true, $lockout, $prefix );
			if ( 'error' === $result ) {
				return $retry;
			}
			// A conflicting lock may belong to a previous counter window. Do not
			// admit the request when the lock's window cannot be established.
			if ( 'conflict' === $result ) {
				return $limited;
			}

			do_action( 'password_reset_limit_exceeded', $username );
			_vip_log_auth_lockout( $type, $username, $ip, $lockout );
		}

		// The exact threshold is the last permitted request, not the first denied.
		// A higher-priority lock never exempts a later quota from this check.
		if ( $count > $threshold ) {
			return $limited;
		}
	}

	// A flush during admission invalidates the charges. Do not retry in the new namespace.
	return $prefix === $cache->get_atomic_counter_prefix( $group ) ? true : $retry;
}

function wpcom_vip_username_is_limited( $username, $cache_group ) {
	$cache_keys = _vip_login_cache_keys( $username );

	$is_ip_username_locked = wp_cache_get( CACHE_KEY_LOCK_PREFIX . $cache_keys['ip_username_cache_key'], $cache_group );
	$is_ip_locked          = wp_cache_get( CACHE_KEY_LOCK_PREFIX . $cache_keys['ip_cache_key'], $cache_group );
	$is_username_locked    = wp_cache_get( CACHE_KEY_LOCK_PREFIX . $cache_keys['username_cache_key'], $cache_group );
	if ( $is_ip_username_locked || $is_ip_locked || $is_username_locked ) {

		switch ( $cache_group ) {

			case CACHE_GROUP_LOST_PASSWORD_LIMIT:
				return new WP_Error( ERROR_CODE_LOST_PASSWORD_LIMIT_EXCEEDED, __( 'You have exceeded the password reset limit.  Please wait a few minutes and try again.' ) );

			case CACHE_GROUP_LOGIN_LIMIT:
			case CACHE_GROUP_XMLRPC_LOGIN_LIMIT:
				return new WP_Error( ERROR_CODE_LOGIN_LIMIT_EXCEEDED, __( 'You have exceeded the login limit.  Please wait a few minutes and try again.' ) );

		}
	}

	return false;
}

/**
 * Sends a header with the username of the current user for our logs.
 *
 * @param int|false $user User ID
 * @return int|false $user User ID
 */
function vip_send_wplogin_header( $user ) {
	if ( $user && isset( $_SERVER['HTTP_X_WPLOGIN'] ) && 'yes' === $_SERVER['HTTP_X_WPLOGIN'] && class_exists( 'WP_User' ) ) {
		$_user = new WP_User( $user );
		if ( isset( $_user->user_login ) ) {
			header( 'X-wplogin: ' . $_user->user_login );
		}
		unset( $_SERVER['HTTP_X_WPLOGIN'] );
	}
	return $user;
}
add_filter( 'determine_current_user', 'vip_send_wplogin_header', 10000 );

/**
 * Filters the list of disallowed usernames.
 *
 * @param array $usernames Array of disallowed usernames.
 * @return array $usernames Array of disallowed usernames.
 */
function vip_illegal_user_logins( $logins ) {
	if ( ! is_array( $logins ) ) {
		$logins = [];
	}

	$logins[] = 'admin';
	return $logins;
}

if ( ! defined( 'WP_RUN_CORE_TESTS' ) || ! WP_RUN_CORE_TESTS ) {
	add_filter( 'illegal_user_logins', 'vip_illegal_user_logins' );
}

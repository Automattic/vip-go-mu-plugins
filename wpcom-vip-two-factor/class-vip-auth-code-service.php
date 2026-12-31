<?php

namespace Automattic\VIP\Two_Factor;

use Automattic\VIP\Utils\Service_Tokens;
use Two_Factor_SMS;
use WP_Error;
use WP_User;

require_once __DIR__ . '/../lib/utils/class-service-tokens.php';

/**
 * Sends and checks 2FA codes through VIP Auth, so the site needs no credentials of the SMS provider.
 *
 * VIP Auth generates the code. The site only keeps the challenge it returns, to check the code the user types.
 */
class VIP_Auth_Code_Service {

	// Stored as Unix timestamp:hash of the phone number:challenge.
	const CHALLENGE_META_KEY = '_two_factor_vip_auth_challenge';

	private const CHALLENGE_LIFETIME = 10 * MINUTE_IN_SECONDS;

	// A challenge can't be used again after these errors. Others may be temporary.
	private const UNUSABLE_CHALLENGE_ERRORS = [ 'invalid_challenge', 'challenge_expired' ];

	// After these errors, no code was sent for sure. After others, like a timeout, it may still arrive.
	// No code is sent after too_many_codes either, but it still counts, because the user has to wait anyway.
	private const NOT_SENT_ERRORS = [ 'invalid_recipient', 'code_not_sent', 'not_configured', 'invalid_service_token', 'rest_rate_limit' ];

	// Giving up too soon would lose the challenge of a code that still arrives.
	private const TIMEOUT = 7;

	// Longer than sending or checking a code can take, so it only matters if the request that is doing it dies.
	private const LOCK_LIFETIME = 30;

	/**
	 * Whether the site has a VIP Auth token and knows its own ID.
	 */
	public static function is_available(): bool {
		return null !== self::get_config();
	}

	/**
	 * Send a code to the user via SMS. If it fails, the last code sent stays valid.
	 *
	 * @param string|null $phone Number to send the code to when verifying a new phone number, instead of the stored one.
	 *
	 * @return bool|WP_Error true on success, or WP_Error with a message for the user on failure.
	 */
	public function send( WP_User $user, ?string $phone = null ): bool|WP_Error {
		$lock = "sms_sending:{$user->ID}";

		// One send at a time, so a slow one can't replace the challenge of a newer code.
		$has_lock = $this->take_lock( $lock );
		if ( false === $has_lock ) {
			return new WP_Error( 'send_in_progress', static::get_message( 'send', 'send_in_progress' ) );
		}

		try {
			// Counted only now, so a request refused above, like a double click, doesn't use up the limits.
			if ( $this->is_send_limited( $user ) ) {
				return new WP_Error( 'too_many_codes', static::get_message( 'send', 'too_many_codes' ) );
			}

			$result = $this->request_code( $user, $phone ?? $this->get_stored_phone( $user ) );
			if ( is_wp_error( $result ) && in_array( $result->get_error_code(), self::NOT_SENT_ERRORS, true ) ) {
				$this->uncount_send( $user );
			}

			return $result;
		} finally {
			if ( $has_lock ) {
				wp_cache_delete( $lock, CACHE_GROUP_LOGIN_LIMIT );
			}
		}
	}

	/**
	 * Verify the code provided by the user.
	 *
	 * @return bool|WP_Error Whether the code is correct, or WP_Error with a message for the user if it could not be checked.
	 *                       Compare it with true, because a WP_Error is truthy.
	 */
	public function verify( WP_User $user, string $code ): bool|WP_Error {
		if ( ! static::is_available() ) {
			return $this->log_and_get_error( 'verify', $user, 'not_configured', 0 );
		}

		$stored = $this->get_pending_challenge( $user );
		if ( null === $stored ) {
			return new WP_Error( 'challenge_expired', static::get_message( 'verify', 'challenge_expired' ) );
		}

		if ( ! preg_match( '/^[0-9]{4,10}\z/', $code ) ) {
			return false;
		}

		// One check at a time, so nobody can keep many PHP processes waiting while VIP Auth is slow or down.
		$lock     = "sms_checking:{$user->ID}";
		$has_lock = $this->take_lock( $lock );
		if ( false === $has_lock ) {
			return new WP_Error( 'check_in_progress', static::get_message( 'verify', 'check_in_progress' ) );
		}

		try {
			$response = $this->request( 'verify', $user, [
				'challenge' => explode( ':', $stored, 3 )[2],
				'code'      => $code,
			] );
		} finally {
			if ( $has_lock ) {
				wp_cache_delete( $lock, CACHE_GROUP_LOGIN_LIMIT );
			}
		}

		if ( is_wp_error( $response ) ) {
			if ( in_array( $response->get_error_code(), self::UNUSABLE_CHALLENGE_ERRORS, true ) ) {
				$this->delete_challenge( $user, $stored );
			}

			return $response;
		}

		$is_approved = $response['approved'] ?? null;
		if ( ! is_bool( $is_approved ) ) {
			return $this->log_and_get_error( 'verify', $user, 'unexpected_response', 200 );
		}

		if ( $is_approved ) {
			$this->delete_challenge( $user, $stored );
		}

		return $is_approved;
	}

	/**
	 * Whether a code was sent to the user's current number and can still be used.
	 */
	public function has_pending_code( WP_User $user ): bool {
		return null !== $this->get_pending_challenge( $user );
	}

	/**
	 * Forget the last code sent, whatever its number.
	 */
	public function clear_pending_code( WP_User $user ): void {
		delete_user_meta( $user->ID, self::CHALLENGE_META_KEY );

		// TODO: Remove these two lines in a later release. They delete the data left by the code used before VIP Auth.
		delete_user_meta( $user->ID, '_two_factor_sms_token' );
		delete_user_meta( $user->ID, '_two_factor_twilio_verification_sid' );
	}

	/**
	 * Message for the user for an error of VIP Auth.
	 *
	 * @param string $action     'send' or 'verify'.
	 * @param string $error_code Error code.
	 */
	public static function get_message( string $action, string $error_code ): string {
		return match ( $error_code ) {
			'invalid_recipient' => __( 'The code could not be sent because the phone number is not valid. Check that it includes your country calling code.', 'two-factor' ),
			'too_many_codes' => __( 'Too many codes were requested. If the last code you received does not work, try again later.', 'two-factor' ),
			'send_in_progress' => __( 'A code is already being sent. If it does not arrive in a minute, request a new one.', 'two-factor' ),
			'check_in_progress' => __( 'Another code is being checked. Please wait a moment and try again.', 'two-factor' ),
			// After a timeout the code can still arrive, but its challenge is lost.
			'send_request_failed' => __( 'A verification code could not be sent. If one arrives anyway, it will not work. Please try again later or use another method.', 'two-factor' ),
			'challenge_not_saved' => __( 'The code you are about to receive will not work. Please try again to get a new one.', 'two-factor' ),
			'rest_rate_limit' => __( 'Too many requests. Please wait a moment and try again.', 'two-factor' ),
			'invalid_challenge', 'challenge_expired' => __( 'That code can no longer be used. Log in again, or resend it from your profile, to get a new one.', 'two-factor' ),
			'invalid_service_token', 'not_configured' => __( 'SMS codes are not available on this site at the moment. Please use another method or contact your site administrator.', 'two-factor' ),
			default => 'send' === $action
				? __( 'A verification code could not be sent to the phone number associated with your account. Please try again later or use another method.', 'two-factor' )
				: __( 'The code could not be checked. Please try again later or use another method.', 'two-factor' ),
		};
	}

	/**
	 * @return bool|null Whether this request took the lock, which it then has to release. False if another request has it.
	 *                   Null if the cache is down: continue without a lock, because that must not block logins.
	 */
	private function take_lock( string $lock ): ?bool {
		// The second try is for a lock released just after the first one.
		for ( $i = 0; $i < 2; $i++ ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
			if ( wp_cache_add( $lock, 1, CACHE_GROUP_LOGIN_LIMIT, self::LOCK_LIFETIME ) ) {
				return true;
			}

			if ( false !== wp_cache_get( $lock, CACHE_GROUP_LOGIN_LIMIT, true ) ) {
				return false;
			}
		}

		return null;
	}

	/**
	 * Counts a code about to be sent, and returns whether that goes over a limit.
	 *
	 * @param WP_User $user User the code is for.
	 */
	private function is_send_limited( WP_User $user ): bool {
		// Only unverified numbers are limited here, so using up these shared limits can't block other users' logins.
		if ( Two_Factor_SMS::get_instance()->is_available_for_user( $user ) ) {
			return false;
		}

		$phone = preg_replace( '/\D/', '', $this->get_stored_phone( $user ) );

		// Limit => cache key, codes allowed, seconds they are counted for.
		$limits = [
			'user'   => [ "sms_user:{$user->ID}", 3, 15 * MINUTE_IN_SECONDS ],
			'number' => [ "sms_number:$phone", 5, 15 * MINUTE_IN_SECONDS ],
			'site'   => [ 'sms_site', 100, HOUR_IN_SECONDS ],
		];

		// Stops at the first limit reached, so one user's blocked requests don't use up the site's limit.
		foreach ( $limits as $type => [ $key, $limit, $window ] ) {
			if ( _vip_count_rate_limit_event( $key, CACHE_GROUP_LOGIN_LIMIT, $window ) > $limit ) {
				// Don't log the key, since it can have the phone number.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				trigger_error( sprintf( '2FA code not sent to user %d: too many codes for the same %s #vip-go-sms-error', (int) $user->ID, esc_html( $type ) ), E_USER_WARNING );

				return true;
			}
		}

		return false;
	}

	/**
	 * Take a code that was not sent off the limits of the user and the site, but not of the number that failed.
	 */
	private function uncount_send( WP_User $user ): void {
		// Codes for verified numbers are not counted.
		if ( Two_Factor_SMS::get_instance()->is_available_for_user( $user ) ) {
			return;
		}

		wp_cache_decr( "sms_user:{$user->ID}", 1, CACHE_GROUP_LOGIN_LIMIT );
		wp_cache_decr( 'sms_site', 1, CACHE_GROUP_LOGIN_LIMIT );
	}

	private function request_code( WP_User $user, string $phone ): bool|WP_Error {
		$home = wp_parse_url( home_url() );

		$response = $this->request( 'send', $user, [
			'method'      => 'sms',
			'to'          => $phone,
			// False while the user is setting up the number.
			'is_verified' => Two_Factor_SMS::get_instance()->is_available_for_user( $user ),
			'site_name'   => wp_specialchars_decode( get_bloginfo(), ENT_QUOTES ),
			'domain'      => $home['host'] . ( $home['path'] ?? '' ),
			'user_id'     => $user->ID,
			'blog_id'     => get_current_blog_id(),
		] );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$challenge = $response['challenge'] ?? null;
		if ( ! is_string( $challenge ) || '' === $challenge ) {
			return $this->log_and_get_error( 'send', $user, 'unexpected_response', 200 );
		}

		$stored = time() . ':' . wp_hash( $phone ) . ':' . $challenge;
		update_user_meta( $user->ID, self::CHALLENGE_META_KEY, $stored );

		// Without its challenge, the code that was just sent can't be checked.
		if ( get_user_meta( $user->ID, self::CHALLENGE_META_KEY, true ) !== $stored ) {
			return $this->log_and_get_error( 'send', $user, 'challenge_not_saved', 200 );
		}

		return true;
	}

	private function get_stored_phone( WP_User $user ): string {
		return (string) get_user_meta( $user->ID, Two_Factor_SMS::PHONE_META_KEY, true );
	}

	/**
	 * @return string|null The stored value of the last challenge, or null if it expired or its code went to another number.
	 */
	private function get_pending_challenge( WP_User $user ): ?string {
		$stored = (string) get_user_meta( $user->ID, self::CHALLENGE_META_KEY, true );

		[ $sent_at, $phone_hash ] = explode( ':', $stored, 3 ) + [ '', '' ];

		$is_expired     = time() - (int) $sent_at >= self::CHALLENGE_LIFETIME;
		$is_same_number = hash_equals( wp_hash( $this->get_stored_phone( $user ) ), $phone_hash );

		return ! $is_expired && $is_same_number ? $stored : null;
	}

	/**
	 * Delete a challenge, unless a newer code has already replaced it.
	 */
	private function delete_challenge( WP_User $user, string $stored ): void {
		global $wpdb;

		// Compares and deletes in one query. delete_user_meta() needs two, and could delete a challenge saved in between.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->usermeta, [
			'user_id'    => $user->ID,
			'meta_key'   => self::CHALLENGE_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $stored, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		] );

		wp_cache_delete( $user->ID, 'user_meta' );
	}

	/**
	 * @param string $action 'send' or 'verify'.
	 *
	 * @return array<mixed>|WP_Error The response body of a successful request.
	 */
	private function request( string $action, WP_User $user, array $body ): array|WP_Error {
		$config = self::get_config();
		if ( null === $config ) {
			return $this->log_and_get_error( $action, $user, 'not_configured', 0 );
		}

		// Not vip_safe_wp_remote_request(): after a few failures it would block sending and checking codes for everyone.
		$response = wp_remote_post( $config[ "{$action}_url" ], [
			// phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout
			'timeout'     => self::TIMEOUT,
			// The token must not be sent anywhere else.
			'redirection' => 0,
			'headers'     => [
				'Authorization' => 'Bearer ' . $config['token'],
				'Content-Type'  => 'application/json',
			],
			'body'        => wp_json_encode( $body ),
		] );

		if ( is_wp_error( $response ) ) {
			return $this->log_and_get_error( $action, $user, "{$action}_request_failed", 0, $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $status && true === ( $data['success'] ?? null ) ) {
			return $data;
		}

		$error_code = 200 !== $status ? ( $data['code'] ?? null ) : null;
		if ( ! is_string( $error_code ) || ! preg_match( '/^[a-z_]{1,64}\z/', $error_code ) ) {
			$error_code = 'unexpected_response';
		}

		return $this->log_and_get_error( $action, $user, $error_code, $status );
	}

	/**
	 * @return array{send_url: string, verify_url: string, token: string}|null
	 */
	private static function get_config(): ?array {
		// The token is issued to this ID too.
		$site_id = defined( 'VIP_GO_APP_ID' ) ? (int) constant( 'VIP_GO_APP_ID' ) : 0;
		$service = Service_Tokens::get_for_site( 'vip-auth-2fa-code' );

		if ( $site_id <= 0 || null === $service ) {
			return null;
		}

		return [
			'send_url'   => $service['url'] . "/wp-json/auth/v1/sites/$site_id/2fa/code/send",
			'verify_url' => $service['url'] . "/wp-json/auth/v1/sites/$site_id/2fa/code/verify",
			'token'      => $service['token'],
		];
	}

	/**
	 * Log a failure and get the error for it. Never log the token, the request or the response body.
	 *
	 * @param string $details Only for the log, like why the connection failed.
	 */
	private function log_and_get_error( string $action, WP_User $user, string $error_code, int $status, string $details = '' ): WP_Error {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		trigger_error( sprintf( 'VIP Auth 2FA code %s failed for user %d: %s (HTTP %d) %s #vip-go-sms-error', esc_html( $action ), (int) $user->ID, esc_html( $error_code ), (int) $status, esc_html( $details ) ), E_USER_WARNING );

		return new WP_Error( $error_code, static::get_message( $action, $error_code ) );
	}
}

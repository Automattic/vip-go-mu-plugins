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

	// Giving up too soon would lose the challenge of a code that still arrives.
	private const TIMEOUT = 7;

	// Longer than a send can take, so it only matters if the request that is sending dies.
	private const SEND_LOCK_LIFETIME = 30;

	private const UNUSABLE_CHALLENGE_ERRORS = [ 'invalid_challenge', 'challenge_expired' ];

	/**
	 * Whether the site has a VIP Auth token and knows its own ID.
	 */
	public static function is_available(): bool {
		return null !== self::get_config();
	}

	/**
	 * Reserve sending a code to the user, until unlock_sending() is called.
	 *
	 * @return bool False if another request is sending one.
	 */
	private function lock_sending( WP_User $user ): bool {
		$key = $this->get_send_lock_key( $user );

		// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
		if ( wp_cache_add( $key, 1, CACHE_GROUP_LOGIN_LIMIT, self::SEND_LOCK_LIFETIME ) ) {
			return true;
		}

		// Adding also fails when the cache is down, which must not block logins.
		return false === wp_cache_get( $key, CACHE_GROUP_LOGIN_LIMIT, true );
	}

	private function unlock_sending( WP_User $user ): void {
		wp_cache_delete( $this->get_send_lock_key( $user ), CACHE_GROUP_LOGIN_LIMIT );
	}

	private function get_send_lock_key( WP_User $user ): string {
		return "sms_sending:{$user->ID}";
	}

	/**
	 * Send a code to the user via SMS
	 *
	 * If it can't be sent, the last one sent stays valid.
	 *
	 * @param string|null $phone Number to send the code to when verifying a new phone number, instead of the stored one.
	 *
	 * @return bool|WP_Error true on success, or WP_Error with a message for the user on failure.
	 */
	public function send( WP_User $user, ?string $phone = null ): bool|WP_Error {
		// Only the challenge stored last can be used. With two sends at the same time, that could be the one of the older code.
		if ( ! $this->lock_sending( $user ) ) {
			return new WP_Error( 'send_in_progress', static::get_message( 'send', 'send_in_progress' ) );
		}

		try {
			return $this->request_code( $user, $phone ?? $this->get_stored_phone( $user ) );
		} finally {
			$this->unlock_sending( $user );
		}
	}

	private function get_stored_phone( WP_User $user ): string {
		return (string) get_user_meta( $user->ID, Two_Factor_SMS::PHONE_META_KEY, true );
	}

	private function request_code( WP_User $user, string $phone ): bool|WP_Error {
		$home = wp_parse_url( home_url() );

		$response = $this->request( 'send', $user, [
			'method'    => 'sms',
			'to'        => $phone,
			'site_name' => wp_specialchars_decode( get_bloginfo(), ENT_QUOTES ),
			'domain'    => $home['host'] . ( $home['path'] ?? '' ),
			'user_id'   => $user->ID,
			'blog_id'   => get_current_blog_id(),
		] );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$challenge = $response['challenge'] ?? null;
		if ( ! is_string( $challenge ) || '' === $challenge ) {
			return $this->get_error( 'send', $user, 'unexpected_response', 200 );
		}

		update_user_meta( $user->ID, self::CHALLENGE_META_KEY, time() . ':' . wp_hash( $phone ) . ':' . $challenge );

		return true;
	}

	/**
	 * Verify the code provided by the user.
	 *
	 * @param string $code User token.
	 *
	 * @return bool|WP_Error Whether the code is correct, or WP_Error with a message for the user if it could not be checked.
	 *                       Compare it with true, because a WP_Error is truthy.
	 */
	public function verify( WP_User $user, string $code ): bool|WP_Error {
		$stored = (string) get_user_meta( $user->ID, self::CHALLENGE_META_KEY, true );
		if ( '' === $stored ) {
			// A challenge that can't be used is deleted, so later attempts with its code find none.
			return new WP_Error( 'challenge_expired', static::get_message( 'verify', 'challenge_expired' ) );
		}

		[ $sent_at, $phone_hash, $challenge ] = array_pad( explode( ':', $stored, 3 ), 3, '' );

		if ( time() - (int) $sent_at >= self::CHALLENGE_LIFETIME ) {
			delete_user_meta( $user->ID, self::CHALLENGE_META_KEY, $stored );
			return new WP_Error( 'challenge_expired', static::get_message( 'verify', 'challenge_expired' ) );
		}

		// A code only verifies the number it was sent to.
		if ( ! hash_equals( wp_hash( $this->get_stored_phone( $user ) ), $phone_hash ) || ! preg_match( '/^[0-9]{4,10}\z/', $code ) ) {
			return false;
		}

		$response = $this->request( 'verify', $user, [
			'challenge' => $challenge,
			'code'      => $code,
		] );

		if ( is_wp_error( $response ) ) {
			// Other errors may be temporary, so the user can try the same code again.
			if ( in_array( $response->get_error_code(), self::UNUSABLE_CHALLENGE_ERRORS, true ) ) {
				delete_user_meta( $user->ID, self::CHALLENGE_META_KEY, $stored );
			}

			return $response;
		}

		$approved = $response['approved'] ?? null;
		if ( true === $approved ) {
			// Deleting by value keeps the challenge of a code sent while this one was checked.
			delete_user_meta( $user->ID, self::CHALLENGE_META_KEY, $stored );
			return true;
		}

		if ( false !== $approved ) {
			return $this->get_error( 'verify', $user, 'unexpected_response', 200 );
		}

		return false;
	}

	/**
	 * Clean up any verification data associated with the user.
	 */
	public function cleanup_verification_data( WP_User $user ): void {
		delete_user_meta( $user->ID, self::CHALLENGE_META_KEY );
	}

	/**
	 * Check if there is a code that can still be used.
	 */
	public function has_pending_metadata( WP_User $user ): bool {
		$sent_at = (int) get_user_meta( $user->ID, self::CHALLENGE_META_KEY, true );

		return time() - $sent_at < self::CHALLENGE_LIFETIME;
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
			'too_many_codes' => __( 'Too many codes were requested. Use the last code you received, or try again later.', 'two-factor' ),
			'send_in_progress' => __( 'A code is already being sent. If it does not arrive in a minute, request a new one.', 'two-factor' ),
			'rest_rate_limit' => __( 'Too many requests. Please wait a moment and try again.', 'two-factor' ),
			'invalid_challenge', 'challenge_expired' => __( 'That code can no longer be used. Log in again, or resend it from your profile, to get a new one.', 'two-factor' ),
			'invalid_service_token', 'not_configured' => __( 'SMS codes are not available on this site at the moment. Please use another method or contact your site administrator.', 'two-factor' ),
			default => 'send' === $action
				? __( 'A verification code could not be sent to the phone number associated with your account. Please try again later or use another method.', 'two-factor' )
				: __( 'The code could not be checked. Please try again later or use another method.', 'two-factor' ),
		};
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
	 * @param string $action 'send' or 'verify'.
	 *
	 * @return array<mixed>|WP_Error The response body of a successful request.
	 */
	private function request( string $action, WP_User $user, array $body ): array|WP_Error {
		$config = self::get_config();
		if ( null === $config ) {
			return $this->get_error( $action, $user, 'not_configured', 0 );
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
			return $this->get_error( $action, $user, 'request_failed', 0 );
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

		return $this->get_error( $action, $user, $error_code, $status );
	}

	/**
	 * Log a failure and get the error for it. Never log the token, the request or the response body.
	 */
	private function get_error( string $action, WP_User $user, string $error_code, int $status ): WP_Error {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		trigger_error( sprintf( 'VIP Auth 2FA code %s failed for user %d: %s (HTTP %d) #vip-go-sms-error', esc_html( $action ), (int) $user->ID, esc_html( $error_code ), (int) $status ), E_USER_WARNING );

		return new WP_Error( $error_code, static::get_message( $action, $error_code ) );
	}
}

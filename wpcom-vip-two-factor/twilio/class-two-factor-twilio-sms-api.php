<?php

if ( file_exists( __DIR__ . '/interface-two-factor-twilio-sms.php' ) ) {
	require_once __DIR__ . '/interface-two-factor-twilio-sms.php';
}

/**
 * Twilio SMS strategy for 2FA using the Twilio's SMS API.
 *
 * @package Two_Factor
 */
class Two_Factor_Twilio_SMS_API implements Two_Factor_Twilio_SMS {

	// Stored as Unix timestamp:UUIDv4:hash. Legacy bare hashes are rejected because their age is unknown.
	const TOKEN_META_KEY = '_two_factor_sms_token';

	private const TOKEN_LIFETIME = 10 * MINUTE_IN_SECONDS;

	// The verifier's clock may lag behind the issuer's during a login.
	private const TOKEN_CLOCK_SKEW = 30;

	private int $user_id;
	private string $phone;

	public function __construct( int $user_id, string $phone ) {
		$this->user_id = $user_id;
		$this->phone   = $phone;
	}

	/**
	 * Send a code to the user via SMS
	 *
	 * @param string $code Code to send to the user.
	 * @return bool|WP_Error true on success, or WP_Error on failure.
	 */
	public function send_code( string $code ): bool|WP_Error {
		require_once WPVIP_MU_PLUGIN_DIR . '/lib/sms.php';

		// Keep the metadata a string so older instances reject it without a type error during rollout.
		$token = $this->current_timestamp() . ':' . wp_generate_uuid4() . ':' . $this->hash_code( $code );
		update_user_meta( $this->user_id, self::TOKEN_META_KEY, $token );

		$message = $this->format_sms_message( $code );

		return \Automattic\VIP\SMS\send_sms( $this->phone, $message );
	}

	/**
	 * Standardize the format of the SMS message
	 *
	 * @param string $verification_code Verification code.
	 */
	private function format_sms_message( string $verification_code ): string {
		$site_title                = get_bloginfo();
		$parse                     = wp_parse_url( home_url() );
		$home_url_without_protocol = $parse['host'] . ( $parse['path'] ?? '' );

		$format = '%1$s is your %2$s verification code.' . "\n\n" . '@%3$s #%1$s';

		// Shorten a long site title so the message goes out whole, keeping the code and the last line phones use to autofill it.
		$max_title_length = MAX_SMS_LENGTH - mb_strlen( sprintf( $format, $verification_code, '', $home_url_without_protocol ) );
		if ( mb_strlen( $site_title ) > $max_title_length ) {
			$site_title = wp_html_excerpt( $site_title, max( 0, $max_title_length - 3 ), '...' );
		}

		return sprintf( $format, $verification_code, $site_title, $home_url_without_protocol );
	}

	/**
	 * Verify the code provided by the user.
	 *
	 * @param string $code User token.
	 * @return bool True if the code is valid, false otherwise.
	 */
	public function verify_code( string $code ): bool {
		$token = get_user_meta( $this->user_id, self::TOKEN_META_KEY, true );
		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}

		$hashed_token = $this->get_fresh_token_hash( $token );
		if ( null === $hashed_token ) {
			$this->invalidate_token( $token );
			return false;
		}

		if ( ! hash_equals( $hashed_token, $this->hash_code( $code ) ) ) {
			return false;
		}

		return $this->invalidate_token( $token );
	}

	private function get_fresh_token_hash( mixed $token ): ?string {
		if ( ! is_string( $token ) ) {
			return null;
		}

		$parts = explode( ':', $token, 3 );
		if ( count( $parts ) !== 3 ) {
			return null;
		}

		[ $timestamp, $issuance_id, $hash ] = $parts;
		if ( ! ctype_digit( $timestamp ) || ! wp_is_uuid( $issuance_id, 4 ) || '' === $hash ) {
			return null;
		}

		$age = $this->current_timestamp() - (int) $timestamp;
		if ( $age < -self::TOKEN_CLOCK_SKEW || $age >= self::TOKEN_LIFETIME ) {
			return null;
		}

		return $hash;
	}

	protected function current_timestamp(): int {
		return time();
	}

	private function invalidate_token( string $token ): bool {
		global $wpdb;

		// Match the token in the DELETE itself. delete_user_meta() looks up row IDs
		// separately, so it can delete a replacement written to the same row.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Atomic compare-and-delete; invalidate the metadata cache below.
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s AND BINARY meta_value = %s",
			$this->user_id,
			self::TOKEN_META_KEY,
			$token
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		if ( false === $deleted ) {
			return false;
		}

		// Zero matches can mean this process read a stale cached token.
		wp_cache_delete( $this->user_id, 'user_meta' );
		return $deleted > 0;
	}

	/**
	 * Hash a code with the number it is sent to, so it can't verify a number saved after it was sent.
	 */
	private function hash_code( string $code ): string {
		return wp_hash( $this->phone . ':' . $code );
	}

	/**
	 * Clean up any verification data associated with the user.
	 */
	public function cleanup_verification_data(): void {
		delete_user_meta( $this->user_id, self::TOKEN_META_KEY );
	}

	/**
	 * Check if there is any pending metadata.
	 */
	public function has_pending_metadata(): bool {
		$token = get_user_meta( $this->user_id, self::TOKEN_META_KEY, true );
		return null !== $this->get_fresh_token_hash( $token );
	}
}

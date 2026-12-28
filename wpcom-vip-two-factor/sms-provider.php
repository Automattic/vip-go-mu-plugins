<?php

if ( file_exists( __DIR__ . '/twilio/interface-two-factor-twilio-sms.php' ) ) {
	require_once __DIR__ . '/twilio/interface-two-factor-twilio-sms.php';
}
if ( file_exists( __DIR__ . '/twilio/class-two-factor-twilio-sms-api.php' ) ) {
	require_once __DIR__ . '/twilio/class-two-factor-twilio-sms-api.php';
}
if ( file_exists( __DIR__ . '/twilio/class-two-factor-twilio-verify-api.php' ) ) {
	require_once __DIR__ . '/twilio/class-two-factor-twilio-verify-api.php';
}

/**
 * Class for creating an sms provider.
 *
 * @package Two_Factor
 */
class Two_Factor_SMS extends Two_Factor_Provider {

	const PHONE_META_KEY = '_vip_two_factor_phone';

	const SMS_CONFIGURED_META_KEY = '_vip_two_factor_sms_configured';

	const QATAR_PHONE_REGEX = '/^\+?974[3-7]\d{7}$/';

	public static function get_instance() {
		static $instance;
		$class = __CLASS__;
		if ( ! is_a( $instance, $class ) ) {
			$instance = new $class();
		}
		return $instance;
	}

	protected function __construct() {
		add_action( 'two_factor_user_options_' . __CLASS__, array( $this, 'user_options' ) );
		// Before the Two Factor plugin saves enabled providers, so a number verified in the same request can be enabled.
		add_action( 'personal_options_update', array( $this, 'user_options_update' ), 9 );
		add_action( 'edit_user_profile_update', array( $this, 'user_options_update' ), 9 );
		add_filter( 'update_user_metadata', array( $this, 'mark_unavailable_number_unverified_on_enable' ), 10, 4 );
		parent::__construct();
	}

	/**
	 * @param int         $user_id
	 * @param string|null $phone Number to use instead of the stored one.
	 * @return Two_Factor_Twilio_SMS
	 */
	public function get_sms_strategy( int $user_id, ?string $phone = null ): Two_Factor_Twilio_SMS {
		$phone ??= get_user_meta( $user_id, self::PHONE_META_KEY, true );

		if ( Two_Factor_Twilio_Verify_API::is_available() ) {
			if ( preg_match( self::QATAR_PHONE_REGEX, $phone ) ) {
				return new Two_Factor_Twilio_Verify_API( $user_id, $phone );
			}
		}

		return new Two_Factor_Twilio_SMS_API( $user_id, $phone );
	}

	/**
	 * Returns the name of the provider.
	 */
	public function get_label() {
		return _x( 'SMS', 'Provider Label', 'two-factor' );
	}

	/**
	 * Counts a code about to be sent, and returns whether that goes over a limit.
	 *
	 * @param WP_User $user User the code is for.
	 */
	private function is_send_limited( WP_User $user ): bool {
		// Cache key => codes allowed, seconds they are counted for.
		$limits = [ "sms_user:{$user->ID}" => [ 5, 10 * MINUTE_IN_SECONDS ] ];

		// Codes for verified numbers don't count towards the shared limits, so using those up can't block other users' logins.
		if ( ! $this->is_available_for_user( $user ) ) {
			$phone = preg_replace( '/\D/', '', get_user_meta( $user->ID, self::PHONE_META_KEY, true ) );

			$limits[ "sms_number:$phone" ] = [ 5, HOUR_IN_SECONDS ];
			$limits['sms_site']            = [ 30, HOUR_IN_SECONDS ];
		}

		// Stops at the first limit reached, so one user's blocked requests don't use up the site's limit.
		foreach ( $limits as $key => [ $limit, $window ] ) {
			wp_cache_add( $key, 0, CACHE_GROUP_LOGIN_LIMIT, $window ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
			if ( wp_cache_incr( $key, 1, CACHE_GROUP_LOGIN_LIMIT ) > $limit ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Generate and send the user token.
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 */
	public function generate_and_send_token( $user ) {
		// Over the limit, the last code sent stays valid.
		if ( ! $this->is_send_limited( $user ) ) {
			$strategy = $this->get_sms_strategy( $user->ID );
			if ( ! is_wp_error( $strategy->send_code( $this->get_code() ) ) ) {
				return;
			}
			$strategy->cleanup_verification_data();
		}

		return new WP_Error( 'verification_failed', __( 'Failed to send verification code.', 'two-factor' ) );
	}

	/**
	 * Prints the form that prompts the user to authenticate.
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 */
	public function authentication_page( $user ) {
		if ( ! $user ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		$action = sanitize_key( $_GET['action'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		$provider = sanitize_text_field( $_GET['provider'] ?? '' );
		$method   = sanitize_text_field( $_SERVER['REQUEST_METHOD'] ?? '' );

		$send_result = null;
		if ( ( 'POST' === $method && 'validate_2fa' !== $action ) || ( 'GET' === $method || 'Two_Factor_SMS' === $provider ) ) {
			$send_result = $this->generate_and_send_token( $user );
		}

		// Including template.php for submit_button()
		require_once ABSPATH . '/wp-admin/includes/template.php';
		?>
		<?php if ( is_wp_error( $send_result ) ) : ?>
			<p><?php esc_html_e( 'A verification code could not be sent to the phone number associated with your account. Please try again later or use another method.', 'two-factor' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'A verification code has been sent to the phone number associated with your account.', 'two-factor' ); ?></p>
		<?php endif; ?>
	<p>
		<label for="authcode"><?php esc_html_e( 'Verification Code:', 'two-factor' ); ?></label>
		<input type="tel" name="two-factor-sms-code" id="authcode" class="input" value="" size="20" pattern="[0-9]*" />
	</p>
		<?php
		submit_button( __( 'Log In', 'two-factor' ) );
	}

	/**
	 * Validates the users input token.
	 *
	 * @param WP_User     $user  WP_User object of the logged-in user.
	 * @param string|null $phone Number the code has to be for, instead of the stored one.
	 * @return boolean
	 */
	public function validate_authentication( $user, ?string $phone = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		if ( ! isset( $user->ID ) || ! is_string( $_REQUEST['two-factor-sms-code'] ?? null ) ) {
			return false;
		}

		$code = self::sanitize_code_from_request( 'two-factor-sms-code' );
		return $code && $this->get_sms_strategy( $user->ID, $phone )->verify_code( $code );
	}

	/**
	 * Whether this Two Factor provider is configured and available for the user specified.
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @return boolean
	 */
	public function is_available_for_user( $user ) {
		$phone = get_user_meta( $user->ID, self::PHONE_META_KEY, true );
		if ( empty( $phone ) ) {
			return false;
		}

		// Verification stores the number it checked (earlier verifications stored 1), so a number changed during a check stays unverified.
		$configured = get_user_meta( $user->ID, self::SMS_CONFIGURED_META_KEY, true );
		if ( $phone === $configured || '1' === $configured ) {
			return true;
		}

		// Numbers saved before verification was enforced have no flag. Keep them working where SMS is already enabled.
		$enabled_providers = (array) get_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true );
		return '' === $configured && in_array( __CLASS__, $enabled_providers, true );
	}

	/**
	 * Inserts markup at the end of the user profile field for this provider.
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 */
	public function user_options( $user ) {
		$sms        = get_user_meta( $user->ID, self::PHONE_META_KEY, true );
		$is_pending = $this->get_sms_strategy( $user->ID )->has_pending_metadata();
		wp_nonce_field( 'user_two_factor_sms_options', '_nonce_user_two_factor_sms_options', false );
		?>
		<div>
			<?php if ( $this->is_available_for_user( $user ) ) : ?>
				Correctly configured for <?php echo esc_attr( $sms ); ?>.
				<input type="submit" class="button" name="vip-two-factor-phone-delete"
					value="<?php esc_attr_e( 'Delete', 'two-factor' ); ?>"/>
			<?php elseif ( $is_pending ) : ?>
				<p>
					Verification code has been sent to <?php echo esc_attr( $sms ); ?>
					<input type="submit" class="button" name="vip-two-factor-phone-send-code"
						value="<?php esc_attr_e( 'Resend', 'two-factor' ); ?>"/>
					<input type="submit" class="button" name="vip-two-factor-phone-delete"
						value="<?php esc_attr_e( 'Delete', 'two-factor' ); ?>"/>
				</p>
				<label>Verification Code:
					<input name="two-factor-sms-code"/>
				</label>
				<input type="submit" class="button" name="vip-two-factor-phone-verify-code"
					value="<?php esc_attr_e( 'Submit', 'two-factor' ); ?>"/>
			<?php else : ?>
				<label>Phone Number
					<input name="vip-two-factor-phone" type="tel"
						value="<?php echo esc_attr( $sms ); ?>"/>
				</label>
				<input type="submit" class="button" name="vip-two-factor-phone-send-code"
					value="<?php esc_attr_e( 'Submit', 'two-factor' ); ?>"/>
				<p><strong>Note:</strong> Please include your country calling code (e.g. +44, +1, +61, etc.) to ensure
					SMS messages are correctly sent.</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Enabling SMS outside the profile form (for example `wp two-factor enable`) skips the availability check, so a
	 * number that isn't available then is marked unverified, and can't count as one that already had SMS enabled.
	 */
	public function mark_unavailable_number_unverified_on_enable( $check, $user_id, $meta_key, $meta_value ) {
		if ( Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY === $meta_key
			&& in_array( __CLASS__, (array) $meta_value, true )
			&& ! $this->is_available_for_user( new WP_User( $user_id ) )
		) {
			update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, 0 );
		}

		return $check;
	}

	public function user_options_update( $user_id ) {
		// Changes need the same recently revalidated session as the Two Factor plugin's own settings.
		if ( ! isset( $_POST['_nonce_user_two_factor_sms_options'] ) || ! Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) ) {
			return;
		}
		check_admin_referer( 'user_two_factor_sms_options', '_nonce_user_two_factor_sms_options' );
		$user = get_userdata( $user_id );

		if ( isset( $_POST['vip-two-factor-phone-verify-code'] ) ) {
			// The code is checked for the number that is flagged, even if another request changes the stored number meanwhile.
			$phone = get_user_meta( $user_id, self::PHONE_META_KEY, true );
			if ( $this->validate_authentication( $user, $phone ) ) {
				update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, $phone );
			}
		}

		// Pending codes are cleared before the number changes, since the stored number picks the strategy that holds them.
		if ( isset( $_POST['vip-two-factor-phone-delete'] ) ) {
			$this->get_sms_strategy( $user_id )->cleanup_verification_data();
			delete_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY );
			delete_user_meta( $user_id, self::PHONE_META_KEY );
		}

		// A number in use has to be deleted before it can be replaced, so changing it never turns SMS off unnoticed.
		if ( isset( $_POST['vip-two-factor-phone'] ) && ! $this->is_available_for_user( $user ) ) {
			// Remove all characters except digits and +-
			$sms = filter_var( $_POST['vip-two-factor-phone'], FILTER_SANITIZE_NUMBER_FLOAT );
			// Every profile save resubmits an unverified number, so only a changed number has to be verified again.
			if ( get_user_meta( $user_id, self::PHONE_META_KEY, true ) !== $sms ) {
				$this->get_sms_strategy( $user_id )->cleanup_verification_data();
				update_user_meta( $user_id, self::PHONE_META_KEY, $sms );
				update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, 0 );
			}
		}

		if ( isset( $_POST['vip-two-factor-phone-send-code'] ) ) {
			$this->generate_and_send_token( $user );
		}
	}
}

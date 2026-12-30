<?php

use Automattic\VIP\Two_Factor\VIP_Auth_Code_Service;

require_once __DIR__ . '/class-vip-auth-code-service.php';

/**
 * Class for creating an sms provider.
 *
 * @package Two_Factor
 */
class Two_Factor_SMS extends Two_Factor_Provider {

	const PHONE_META_KEY = '_vip_two_factor_phone';

	const SMS_CONFIGURED_META_KEY = '_vip_two_factor_sms_configured';

	// Shown on the next load of the profile, since saving it redirects.
	const PROFILE_ERROR_TRANSIENT_PREFIX = 'vip_two_factor_sms_error_';

	/**
	 * Why the last code could not be checked, for the login form rendered in the same request.
	 */
	private ?string $verification_error = null;

	private VIP_Auth_Code_Service $code_service;

	public static function get_instance() {
		static $instance;
		$class = __CLASS__;
		if ( ! is_a( $instance, $class ) ) {
			$instance = new $class();
		}
		return $instance;
	}

	protected function __construct() {
		$this->code_service = new VIP_Auth_Code_Service();

		add_action( 'two_factor_user_options_' . __CLASS__, array( $this, 'user_options' ) );
		// Before the Two Factor plugin saves enabled providers, so a number verified in the same request can be enabled.
		add_action( 'personal_options_update', array( $this, 'user_options_update' ), 9 );
		add_action( 'edit_user_profile_update', array( $this, 'user_options_update' ), 9 );
		add_filter( 'update_user_metadata', array( $this, 'mark_unavailable_number_unverified_on_enable' ), 10, 4 );
		parent::__construct();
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
	 * @param WP_User     $user  User the code is for.
	 * @param string|null $phone Number the code is for, instead of the stored one.
	 */
	private function is_send_limited( WP_User $user, ?string $phone ): bool {
		// Only unverified numbers are limited here, so using up the shared limits can't block other users' logins.
		if ( $this->is_available_for_user( $user ) ) {
			return false;
		}

		$phone = preg_replace( '/\D/', '', $phone ?? get_user_meta( $user->ID, self::PHONE_META_KEY, true ) );

		// Cache key => codes allowed, seconds they are counted for.
		$limits = [
			"sms_user:{$user->ID}" => [ 5, 10 * MINUTE_IN_SECONDS ],
			"sms_number:$phone"    => [ 5, HOUR_IN_SECONDS ],
			'sms_site'             => [ 45, HOUR_IN_SECONDS ],
		];

		// Stops at the first limit reached, so one user's blocked requests don't use up the site's limit.
		foreach ( $limits as $key => [ $limit, $window ] ) {
			if ( _vip_count_rate_limit_event( $key, CACHE_GROUP_LOGIN_LIMIT, $window ) > $limit ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $user_message What to tell the user.
	 */
	private function get_send_error( string $user_message ): WP_Error {
		return new WP_Error( 'verification_failed', __( 'Failed to send verification code.', 'two-factor' ), $user_message );
	}

	/**
	 * Generate and send the user token.
	 *
	 * @param WP_User     $user  WP_User object of the logged-in user.
	 * @param string|null $phone Number to send the code to when verifying a new phone number, instead of the stored one.
	 */
	public function generate_and_send_token( $user, ?string $phone = null ) {
		if ( $this->is_send_limited( $user, $phone ) ) {
			return $this->get_send_error( VIP_Auth_Code_Service::get_message( 'send', 'too_many_codes' ) );
		}

		$result = $this->code_service->send( $user, $phone );
		if ( is_wp_error( $result ) ) {
			return $this->get_send_error( $result->get_error_message() );
		}

		// The login form may be rendered after a failed check and a new code, as when revalidating.
		$this->verification_error = null;

		return null;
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
			<p><?php echo esc_html( $send_result->get_error_data() ); ?></p>
		<?php elseif ( $this->verification_error ) : ?>
			<p><?php echo esc_html( $this->verification_error ); ?></p>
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
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @return boolean
	 */
	public function validate_authentication( $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		if ( ! isset( $user->ID ) || ! is_string( $_REQUEST['two-factor-sms-code'] ?? null ) ) {
			return false;
		}

		$code = self::sanitize_code_from_request( 'two-factor-sms-code' );
		if ( ! $code ) {
			return false;
		}

		$result = $this->code_service->verify( $user, $code );

		$this->verification_error = is_wp_error( $result ) ? $result->get_error_message() : null;

		return true === $result;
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
		$is_pending = $this->code_service->has_pending_metadata( $user );
		$error      = get_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user->ID );
		if ( $error ) {
			delete_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user->ID );
		}
		wp_nonce_field( 'user_two_factor_sms_options', '_nonce_user_two_factor_sms_options', false );
		?>
		<div>
			<?php if ( $error ) : ?>
				<p><strong><?php echo esc_html( $error ); ?></strong></p>
			<?php endif; ?>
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
			// Read before the check, so a number that another request saves during it isn't flagged as verified.
			$phone = get_user_meta( $user_id, self::PHONE_META_KEY, true );
			if ( $this->validate_authentication( $user ) ) {
				update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, $phone );
			} elseif ( $this->verification_error ) {
				set_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user_id, $this->verification_error, MINUTE_IN_SECONDS );
			}
		}

		if ( isset( $_POST['vip-two-factor-phone-delete'] ) ) {
			$this->code_service->cleanup_verification_data( $user );
			delete_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY );
			delete_user_meta( $user_id, self::PHONE_META_KEY );
		}

		// A number in use has to be deleted before it can be replaced, so changing it never turns SMS off unnoticed.
		if ( isset( $_POST['vip-two-factor-phone'] ) && ! $this->is_available_for_user( $user ) ) {
			// Remove all characters except digits and +-
			$sms = filter_var( $_POST['vip-two-factor-phone'], FILTER_SANITIZE_NUMBER_FLOAT );
			// Every profile save resubmits an unverified number, so only a changed number has to be verified again.
			if ( get_user_meta( $user_id, self::PHONE_META_KEY, true ) !== $sms ) {
				$this->code_service->cleanup_verification_data( $user );
				update_user_meta( $user_id, self::PHONE_META_KEY, $sms );
				update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, 0 );
			}
		}

		if ( isset( $_POST['vip-two-factor-phone-send-code'] ) ) {
			$result = $this->generate_and_send_token( $user, get_user_meta( $user_id, self::PHONE_META_KEY, true ) );
			if ( is_wp_error( $result ) ) {
				set_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user_id, $result->get_error_data(), MINUTE_IN_SECONDS );
			}
		}
	}
}

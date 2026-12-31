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

	const INPUT_NAME_RESEND_CODE = 'two-factor-sms-code-resend';

	// Shown on the next load of the profile, since saving it redirects.
	const PROFILE_ERROR_TRANSIENT_PREFIX = 'vip_two_factor_sms_error_';

	/**
	 * Why the last code could not be checked, for the login form rendered in the same request.
	 */
	private ?string $verification_error = null;

	/**
	 * Whether the submitted code is right, once pre_process_authentication() has checked it. Null if it hasn't.
	 */
	private ?bool $is_code_valid = null;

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
	 * Generate and send the user token.
	 *
	 * @param WP_User     $user  WP_User object of the logged-in user.
	 * @param string|null $phone Number to send the code to when verifying a new phone number, instead of the stored one.
	 * @return bool|WP_Error true on success, or WP_Error with a message for the user on failure.
	 */
	public function generate_and_send_token( $user, ?string $phone = null ) {
		return $this->code_service->send( $user, $phone );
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

		$error  = $this->verification_error;
		$result = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		$is_resend = isset( $_REQUEST[ self::INPUT_NAME_RESEND_CODE ] );
		// After a code that was wrong or could not be checked, the user can try again while the last one sent can still be used.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		$can_retry = isset( $_REQUEST['two-factor-sms-code'] ) && $this->code_service->has_pending_code( $user );
		if ( $is_resend || ( ! $can_retry && ( ( 'POST' === $method && 'validate_2fa' !== $action ) || ( 'GET' === $method || 'Two_Factor_SMS' === $provider ) ) ) ) {
			$result = $this->generate_and_send_token( $user );
			$error  = is_wp_error( $result ) ? $result->get_error_message() : null;
		}

		// Including template.php for submit_button()
		require_once ABSPATH . '/wp-admin/includes/template.php';
		?>
		<?php if ( $error ) : ?>
			<p><?php echo esc_html( $error ); ?></p>
		<?php elseif ( $result ) : ?>
			<p><?php esc_html_e( 'A verification code has been sent to the phone number associated with your account.', 'two-factor' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Enter the last verification code sent to the phone number associated with your account.', 'two-factor' ); ?></p>
		<?php endif; ?>
	<p>
		<label for="authcode"><?php esc_html_e( 'Verification Code:', 'two-factor' ); ?></label>
		<input type="tel" name="two-factor-sms-code" id="authcode" class="input" value="" size="20" pattern="[0-9 ]*" />
	</p>
		<?php
		submit_button( __( 'Log In', 'two-factor' ) );
		?>
	<p>
		<input type="submit" class="button" name="<?php echo esc_attr( self::INPUT_NAME_RESEND_CODE ); ?>" value="<?php esc_attr_e( 'Resend Code', 'two-factor' ); ?>" formnovalidate />
	</p>
		<?php

		// Focuses the code field.
		wp_enqueue_script( 'two-factor-login' );

		// The first of two clicks would use up the code, but the browser would show the answer to the second one.
		// The timeout is because the browser doesn't send the name of the button if it is already disabled.
		wp_print_inline_script_tag( <<<'JS'
			( ( form ) => form.addEventListener( 'submit', () => setTimeout( () => {
				form.querySelectorAll( '[type="submit"]' ).forEach( ( button ) => {
					button.disabled = true;
				} );
			} ) ) )( document.currentScript.closest( 'form' ) );
			JS );
	}

	/**
	 * Checks the code before the Two Factor plugin asks for the result, to stop there if it can't be checked.
	 *
	 * The plugin counts every code that validate_authentication() refuses as a wrong one, and resets the user's password
	 * after too many. An outage must not count.
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @return boolean True to show the form again, with the reason, without counting the attempt.
	 */
	public function pre_process_authentication( $user ) {
		$this->is_code_valid = null;

		// authentication_page() sends the new code.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The plugin checks the nonce before calling this method.
		if ( isset( $_REQUEST[ self::INPUT_NAME_RESEND_CODE ] ) ) {
			return true;
		}

		// The plugin does these two checks itself, but only after calling this method.
		$is_post = 'POST' === sanitize_text_field( $_SERVER['REQUEST_METHOD'] ?? '' );
		if ( ! $is_post || Two_Factor_Core::is_user_rate_limited( $user ) ) {
			return false;
		}

		$result = $this->check_submitted_code( $user );
		if ( is_wp_error( $result ) ) {
			return true;
		}

		$this->is_code_valid = $result;

		return false;
	}

	/**
	 * Validates the users input token.
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @return boolean
	 */
	public function validate_authentication( $user ) {
		// An approved code can't be checked twice, so use the result of pre_process_authentication() if there is one.
		$result = $this->is_code_valid ?? $this->check_submitted_code( $user );

		$this->is_code_valid = null;

		return true === $result;
	}

	/**
	 * @return bool|WP_Error Whether the submitted code is right, or WP_Error with a message for the user if it could not be checked.
	 */
	private function check_submitted_code( WP_User $user ): bool|WP_Error {
		$this->verification_error = null;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce is not available
		if ( ! is_string( $_REQUEST['two-factor-sms-code'] ?? null ) ) {
			return false;
		}

		$code = self::sanitize_code_from_request( 'two-factor-sms-code' );
		if ( ! $code ) {
			return false;
		}

		$result = $this->code_service->verify( $user, $code );
		if ( is_wp_error( $result ) ) {
			$this->verification_error = $result->get_error_message();
		}

		return $result;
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
		$sms            = get_user_meta( $user->ID, self::PHONE_META_KEY, true );
		$can_send_codes = VIP_Auth_Code_Service::is_available();
		$error          = get_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user->ID );
		if ( $error ) {
			delete_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user->ID );
		}
		wp_nonce_field( 'user_two_factor_sms_options', '_nonce_user_two_factor_sms_options', false );
		?>
		<div>
			<?php if ( $error ) : ?>
				<p><strong><?php echo esc_html( $error ); ?></strong></p>
			<?php endif; ?>
			<?php if ( ! $can_send_codes ) : ?>
				<p><?php echo esc_html( VIP_Auth_Code_Service::get_message( 'send', 'not_configured' ) ); ?></p>
			<?php endif; ?>
			<?php if ( $this->is_available_for_user( $user ) ) : ?>
				Correctly configured for <?php echo esc_attr( $sms ); ?>.
				<?php $this->render_delete_button(); ?>
			<?php elseif ( ! $can_send_codes ) : ?>
				<?php if ( $sms ) : ?>
					<?php $this->render_delete_button(); ?>
				<?php endif; ?>
			<?php elseif ( $this->code_service->has_pending_code( $user ) ) : ?>
				<p>
					Verification code has been sent to <?php echo esc_attr( $sms ); ?>
					<input type="submit" class="button" name="vip-two-factor-phone-send-code"
						value="<?php esc_attr_e( 'Resend', 'two-factor' ); ?>"/>
					<?php $this->render_delete_button(); ?>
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

	private function render_delete_button(): void {
		?>
		<input type="submit" class="button" name="vip-two-factor-phone-delete"
			value="<?php esc_attr_e( 'Delete', 'two-factor' ); ?>"/>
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
		$user  = get_userdata( $user_id );
		$error = null;

		if ( isset( $_POST['vip-two-factor-phone-verify-code'] ) ) {
			// Read before the check, so a number that another request saves during it isn't flagged as verified.
			$phone  = get_user_meta( $user_id, self::PHONE_META_KEY, true );
			$result = $this->check_submitted_code( $user );
			if ( true === $result ) {
				update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, $phone );
			} else {
				$error = is_wp_error( $result ) ? $result->get_error_message() : __( 'Invalid verification code.', 'two-factor' );
			}
		}

		if ( isset( $_POST['vip-two-factor-phone-delete'] ) ) {
			$this->code_service->clear_pending_code( $user );
			delete_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY );
			delete_user_meta( $user_id, self::PHONE_META_KEY );
		}

		// A number in use has to be deleted before it can be replaced, so changing it never turns SMS off unnoticed.
		if ( isset( $_POST['vip-two-factor-phone'] ) && ! $this->is_available_for_user( $user ) ) {
			// Remove all characters except digits and +-
			$sms = filter_var( $_POST['vip-two-factor-phone'], FILTER_SANITIZE_NUMBER_FLOAT );
			// Every profile save resubmits an unverified number, so only a changed number has to be verified again.
			if ( get_user_meta( $user_id, self::PHONE_META_KEY, true ) !== $sms ) {
				$this->code_service->clear_pending_code( $user );
				update_user_meta( $user_id, self::PHONE_META_KEY, $sms );
				update_user_meta( $user_id, self::SMS_CONFIGURED_META_KEY, 0 );
			}
		}

		if ( isset( $_POST['vip-two-factor-phone-send-code'] ) ) {
			$phone  = get_user_meta( $user_id, self::PHONE_META_KEY, true );
			$result = $phone
				? $this->generate_and_send_token( $user, $phone )
				: new WP_Error( 'invalid_recipient', VIP_Auth_Code_Service::get_message( 'send', 'invalid_recipient' ) );
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
			}
		}

		if ( $error ) {
			set_transient( self::PROFILE_ERROR_TRANSIENT_PREFIX . $user_id, $error, MINUTE_IN_SECONDS );
		}
	}
}

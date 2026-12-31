<?php

// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Tests log in through the logged-in cookie.

use Automattic\Test\Constant_Mocker;
use Automattic\VIP\Two_Factor\VIP_Auth_Code_Service;

use function Automattic\Test\Utils\http_response;

require_once __DIR__ . '/../../shared-plugins/two-factor/two-factor.php';
require_once __DIR__ . '/../../wpcom-vip-two-factor/sms-provider.php';
require_once __DIR__ . '/../../lib/wpcom-error-handler/wpcom-error-handler.php';

class Test_Two_Factor_SMS_Provider extends WP_UnitTestCase {

	private const QATAR_PHONE         = '+97476543210';
	private const VIP_AUTH_URL        = 'https://vip-auth.example.test';
	private const VIP_AUTH_SEND_URL   = self::VIP_AUTH_URL . '/wp-json/auth/v1/sites/' . self::SITE_ID . '/2fa/code/send';
	private const VIP_AUTH_VERIFY_URL = self::VIP_AUTH_URL . '/wp-json/auth/v1/sites/' . self::SITE_ID . '/2fa/code/verify';
	private const VIP_AUTH_TOKEN      = 'fake-site-token';
	private const SITE_ID             = 4321;

	private static WP_User $user;

	private array $http_requests;
	private mixed $original_error_handler;
	private string $original_display_errors;
	private string $original_error_log;
	private array $http_response_mocks;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		// Shared by every test; the phone and verification meta each test sets are rolled back with it.
		self::$user = $factory->user->create_and_get();
	}

	public function setUp(): void {
		parent::setUp();

		// Set up HTTP request mocking
		add_filter( 'pre_http_request', [ $this, 'mock_http_request' ], 10, 3 );

		$this->original_display_errors = (string) ini_get( 'display_errors' );
		$this->original_error_log      = (string) ini_get( 'error_log' );

		// Set up error handler to the same used in production
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		$this->original_error_handler = set_error_handler( 'wpcom_error_handler' );
		// phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed
		ini_set( 'display_errors', '0' ); // wpcom_error_handler logs to stderr
		// phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'error_log', '/dev/null' ); // wpcom_error_handler logs to error_log

		$this->http_requests       = [];
		$this->http_response_mocks = [];

		$this->set_vip_auth_token();
	}

	public function tearDown(): void {
		// Pop exactly the handler installed in setUp, including when its predecessor was null.
		restore_error_handler();
		// phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed -- Restore the saved diagnostic configuration.
		ini_set( 'display_errors', $this->original_display_errors );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the saved diagnostic configuration.
		ini_set( 'error_log', $this->original_error_log );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Observe and immediately restore the current handler.
		$restored_handler = set_error_handler( static fn() => false );
		restore_error_handler();

		// Remove HTTP request filter
		remove_filter( 'pre_http_request', [ $this, 'mock_http_request' ] );

		// Clear request globals
		$_REQUEST = [];
		$_POST    = [];
		$_GET     = [];
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );

		parent::tearDown();

		$this->assertSame( $this->original_display_errors, ini_get( 'display_errors' ) );
		$this->assertSame( $this->original_error_log, ini_get( 'error_log' ) );
		$this->assertSame( $this->original_error_handler, $restored_handler );
	}

	public function data_authentication_page_send_result(): array {
		return [
			'code sent'     => [ self::vip_auth_response( [ 'challenge' => 'challenge-1' ] ), 'A verification code has been sent' ],
			'code not sent' => [ self::network_error(), 'A verification code could not be sent' ],
		];
	}

	/**
	 * The login prompt says whether the code was sent (the test bootstrap's GET request sends one).
	 *
	 * @dataProvider data_authentication_page_send_result
	 */
	public function test_authentication_page_reports_send_result( array|WP_Error $response, string $expected_message ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, $response );
		// The header of the login page does this before the form is rendered.
		Two_Factor_Core::login_enqueue_scripts();

		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );
		$page = ob_get_clean();

		$this->assertStringContainsString( $expected_message, $page );
		// The browser must not refuse a new code because of what was typed in the field.
		$this->assertMatchesRegularExpression( '/<input[^>]+name="two-factor-sms-code-resend"[^>]+formnovalidate/', $page );
		// Focuses the code field.
		$this->assertTrue( wp_script_is( 'two-factor-login' ) );
	}

	public function test_validate_authentication_rejects_non_string_code(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$_REQUEST['two-factor-sms-code'] = [ '12345678' ];

		$this->assertFalse( Two_Factor_SMS::get_instance()->validate_authentication( $user ) );
	}

	public function data_user_options_update_revalidation(): array {
		return [
			'session revalidated within the grace period' => [ 0, '' ],
			'session past the grace period'               => [ 21 * MINUTE_IN_SECONDS, '+1234567890' ],
		];
	}

	/**
	 * Changing the SMS settings of a user who uses two-factor (here, emailed codes) needs a recently revalidated session.
	 *
	 * @dataProvider data_user_options_update_revalidation
	 */
	public function test_user_options_update_requires_revalidated_session( int $seconds_since_two_factor, string $expected_phone ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, [ 'Two_Factor_Email' ] );

		// Log the user in with a session that passed two-factor $seconds_since_two_factor ago.
		$expiration                  = time() + HOUR_IN_SECONDS;
		$token                       = WP_Session_Tokens::get_instance( $user->ID )->create( $expiration );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user->ID, $expiration, 'logged_in', $token );
		wp_set_current_user( $user->ID );
		Two_Factor_Core::update_current_user_session( [ 'two-factor-login' => time() - $seconds_since_two_factor ] );

		$this->submit_sms_options( $user, [ 'vip-two-factor-phone-delete' => 'Delete' ] );

		$this->assertSame( $expected_phone, get_user_meta( $user->ID, Two_Factor_SMS::PHONE_META_KEY, true ) );
	}

	public function data_is_available_for_user(): array {
		return [
			'verified number'                      => [ '+1234567890', [], true ],
			'number verified before it was stored' => [ '1', [], true ],
			'another number verified'              => [ '+1234567899', [ 'Two_Factor_SMS' ], false ],
			'number without flag, SMS enabled'     => [ '', [ 'Two_Factor_SMS' ], true ],
			'number without flag, SMS not enabled' => [ '', [], false ],
			'unverified number, SMS enabled'       => [ '0', [ 'Two_Factor_SMS' ], false ],
		];
	}

	/**
	 * Only a verified number can be enabled; numbers saved before verification was required keep working where SMS is enabled.
	 *
	 * @dataProvider data_is_available_for_user
	 */
	public function test_is_available_for_user( string $configured, array $enabled_providers, bool $expected ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, $enabled_providers );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, $configured );

		$this->assertSame( $expected, Two_Factor_SMS::get_instance()->is_available_for_user( $user ) );
	}

	public function data_enable_provider_for_user(): array {
		return [
			'SMS enabled'                      => [ [], 'Two_Factor_SMS', false ],
			'another enabled, SMS was enabled' => [ [ 'Two_Factor_SMS' ], 'Two_Factor_Email', true ],
		];
	}

	/**
	 * Enabling SMS outside the profile form, as `wp two-factor enable` does, doesn't make a number without the flag usable.
	 * One that already had SMS enabled keeps working when the enabled providers are saved again.
	 *
	 * @dataProvider data_enable_provider_for_user
	 */
	public function test_enable_provider_for_user_with_unflagged_number( array $enabled_providers, string $provider, bool $expected ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, $enabled_providers );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, '' );
		// The provider is a singleton, so an earlier test's hook reset may have removed the hooks its constructor added.
		add_filter( 'update_user_metadata', [ Two_Factor_SMS::get_instance(), 'mark_unavailable_number_unverified_on_enable' ], 10, 4 );

		$this->assertTrue( Two_Factor_Core::enable_provider_for_user( $user->ID, $provider ) );

		$this->assertSame( $expected, Two_Factor_SMS::get_instance()->is_available_for_user( $user ) );
	}

	public function data_user_options_update_phone(): array {
		return [
			'same number'                => [ '', '+1234567890', '+1234567890', '' ],
			'different number'           => [ '', '+1234567899', '+1234567899', '0' ],
			'different number, verified' => [ '+1234567890', '+1234567899', '+1234567890', '+1234567890' ],
		];
	}

	/**
	 * Saving a different number marks it unverified, so a number without the flag can't be swapped for an unverified one.
	 * A verified number stays until it is deleted.
	 *
	 * @dataProvider data_user_options_update_phone
	 */
	public function test_user_options_update_changed_number( string $configured, string $phone, string $expected_phone, string $expected_configured ): void {
		$user = $this->setup_user_with_phone( '+1234567890', $configured );
		wp_set_current_user( $user->ID );

		$this->submit_sms_options( $user, [ 'vip-two-factor-phone' => $phone ] );

		$this->assertSame( $expected_phone, get_user_meta( $user->ID, Two_Factor_SMS::PHONE_META_KEY, true ) );
		$this->assertSame( $expected_configured, get_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, true ) );
	}

	public function data_user_options_update_verify_code(): array {
		// Number saved when the check ends, whether SMS is available then.
		return [
			'number unchanged'                => [ self::QATAR_PHONE, true ],
			'number changed during the check' => [ '+1234567899', false ],
		];
	}

	/**
	 * An approved check verifies only the number the submitted code was for, not a number saved by another request
	 * during the check.
	 *
	 * @dataProvider data_user_options_update_verify_code
	 */
	public function test_user_options_update_verifies_checked_number( string $phone_after_check, bool $expected_available ): void {
		$user = $this->setup_user_with_phone( self::QATAR_PHONE, '0' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		wp_set_current_user( $user->ID );
		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, self::vip_auth_response( [ 'approved' => true ] ) );
		// Another request saves $phone_after_check during the check.
		add_filter( 'pre_http_request', function ( $preempt ) use ( $user, $phone_after_check ) {
			update_user_meta( $user->ID, Two_Factor_SMS::PHONE_META_KEY, $phone_after_check );
			return $preempt;
		}, 9 );

		$this->submit_sms_options( $user, [
			'vip-two-factor-phone-verify-code' => 'Submit',
			'two-factor-sms-code'              => '123456',
		] );

		$this->assertSame( $expected_available, Two_Factor_SMS::get_instance()->is_available_for_user( $user ) );
	}

	public function data_user_options_update_number_removed(): array {
		return [
			'number deleted' => [ [ 'vip-two-factor-phone-delete' => 'Delete' ] ],
			'number changed' => [ [ 'vip-two-factor-phone' => '+1234567890' ] ],
		];
	}

	/**
	 * A code pending for the old number is cleared when the number is deleted or changed.
	 *
	 * @dataProvider data_user_options_update_number_removed
	 */
	public function test_user_options_update_clears_pending_code_for_old_number( array $fields ): void {
		$user = $this->setup_user_with_phone( self::QATAR_PHONE, '0' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		wp_set_current_user( $user->ID );

		$this->submit_sms_options( $user, $fields );

		$this->assertFalse( metadata_exists( 'user', $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY ) );
	}

	public function test_vip_auth_sends_and_verifies_a_code(): void {
		$user = $this->setup_user_with_phone( self::QATAR_PHONE );
		update_option( 'blogname', 'Tom & Jerry\'s' );

		$this->assertTrue( $this->send_with_vip_auth( $user, 'challenge-1' ) );

		$request = $this->http_requests[0]['args'];
		$this->assertSame( 0, $request['redirection'] );
		$this->assertSame( 7, $request['timeout'] );
		$this->assertSame(
			[
				'method'      => 'sms',
				'to'          => self::QATAR_PHONE,
				'is_verified' => true,
				'site_name'   => 'Tom & Jerry\'s',
				'domain'      => 'example.org',
				'user_id'     => $user->ID,
				'blog_id'     => get_current_blog_id(),
			],
			json_decode( $request['body'], true )
		);
		$this->assertStringEndsWith( ':challenge-1', get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );

		$this->assertTrue( $this->verify_with_vip_auth( $user, self::vip_auth_response( [ 'approved' => true ] ) ) );

		$this->assertSame(
			[
				'challenge' => 'challenge-1',
				'code'      => '12345678',
			],
			json_decode( $this->http_requests[1]['args']['body'], true )
		);
		$this->assertEmpty( get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
		$this->assertFalse( $this->submit_code( $user, '12345678' ), 'A consumed code cannot be used again' );
		$this->assertCount( 2, $this->http_requests );
	}

	public function test_send_says_that_a_number_being_set_up_is_not_verified(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		wp_set_current_user( $user->ID );
		$this->submit_sms_options( $user, [ 'vip-two-factor-phone-delete' => 'Delete' ] );

		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => 'challenge-1' ] ) );
		$this->submit_sms_options( $user, [
			'vip-two-factor-phone'           => '+1234567899',
			'vip-two-factor-phone-send-code' => 'Submit',
		] );

		$body = json_decode( $this->http_requests[0]['args']['body'], true );
		$this->assertSame( '+1234567899', $body['to'] );
		$this->assertFalse( $body['is_verified'] );
	}

	public function data_vip_auth_send_errors(): array {
		return [
			'invalid_recipient'     => [ self::vip_auth_error( 400, 'invalid_recipient' ), 'phone number is not valid' ],
			'invalid_service_token' => [ self::vip_auth_error( 401, 'invalid_service_token' ), 'not available on this site' ],
			'too_many_codes'        => [ self::vip_auth_error( 429, 'too_many_codes' ), 'If the last code you received does not work, try again later' ],
			'rest_rate_limit'       => [ self::vip_auth_error( 429, 'rest_rate_limit' ), 'Too many requests' ],
			'not_configured'        => [ self::vip_auth_error( 500, 'not_configured' ), 'not available on this site' ],
			'code_not_sent'         => [ self::vip_auth_error( 502, 'code_not_sent' ), 'could not be sent' ],
			'network error'         => [ self::network_error(), 'If one arrives anyway, it will not work' ],
			'route not found'       => [ self::vip_auth_error( 404, 'rest_no_route' ), 'could not be sent' ],
			'not JSON'              => [ http_response( 200, '<html></html>' ), 'could not be sent' ],
			'redirect'              => [ http_response( 302, '' ), 'could not be sent' ],
			'no challenge'          => [ self::vip_auth_response( [] ), 'could not be sent' ],
			'not successful'        => [
				self::vip_auth_response( [
					'success'   => false,
					'challenge' => 'x',
				] ),
				'could not be sent',
			],
		];
	}

	/**
	 * A failed send says why, and keeps the last code sent usable.
	 *
	 * @dataProvider data_vip_auth_send_errors
	 */
	public function test_vip_auth_send_error( array|WP_Error $response, string $message ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$stored = get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, $response );

		$result = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );

		$this->assertWPError( $result );
		$this->assertStringContainsString( $message, $result->get_error_message() );
		$this->assertSame( $stored, get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
		$this->assertCount( 2, $this->http_requests );
	}

	public function data_vip_auth_verify_failures(): array {
		return [
			// Response, whether the challenge is kept, message.
			'wrong code'            => [ self::vip_auth_response( [ 'approved' => false ] ), true, null ],
			'invalid_challenge'     => [ self::vip_auth_error( 400, 'invalid_challenge' ), false, 'can no longer be used' ],
			'challenge_expired'     => [ self::vip_auth_error( 400, 'challenge_expired' ), false, 'can no longer be used' ],
			'invalid_service_token' => [ self::vip_auth_error( 401, 'invalid_service_token' ), true, 'not available on this site' ],
			'rest_rate_limit'       => [ self::vip_auth_error( 429, 'rest_rate_limit' ), true, 'Too many requests' ],
			'not_configured'        => [ self::vip_auth_error( 500, 'not_configured' ), true, 'not available on this site' ],
			'code_not_verified'     => [ self::vip_auth_error( 502, 'code_not_verified' ), true, 'could not be checked' ],
			'network error'         => [ self::network_error(), true, 'could not be checked' ],
			'approved on an error'  => [ http_response( 500, '{"success":true,"approved":true}' ), true, 'could not be checked' ],
			'not successful'        => [
				self::vip_auth_response( [
					'success'  => false,
					'approved' => true,
				] ),
				true,
				'could not be checked',
			],
			'approved as a string'  => [ self::vip_auth_response( [ 'approved' => 'true' ] ), true, 'could not be checked' ],
			'no approved'           => [ self::vip_auth_response( [] ), true, 'could not be checked' ],
		];
	}

	/**
	 * Only an explicit approval passes, and the login form says why a code could not be checked.
	 *
	 * @dataProvider data_vip_auth_verify_failures
	 */
	public function test_vip_auth_verify_failure( array|WP_Error $response, bool $kept, ?string $message ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );

		$this->assertFalse( $this->verify_with_vip_auth( $user, $response ) );

		$this->assertSame( $kept, metadata_exists( 'user', $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY ) );
		$this->assertStringContainsString( $message ?? 'Enter the last verification code sent', $this->render_login_after_failed_code( $user ) );
		$this->assertCount( 2, $this->http_requests );
	}

	public function data_revalidation_after_a_failed_check(): array {
		return [
			// Response to the check, text on the form, challenge stored in the end, requests.
			'expired code' => [ self::vip_auth_error( 400, 'challenge_expired' ), 'A verification code has been sent', ':challenge-2', 3 ],
			'outage'       => [ self::network_error(), 'could not be checked', ':challenge-1', 2 ],
			'wrong code'   => [ self::vip_auth_response( [ 'approved' => false ] ), 'Enter the last verification code sent', ':challenge-1', 2 ],
		];
	}

	/**
	 * Revalidating sends a new code after a failed check, unless the last one can still be used.
	 *
	 * @dataProvider data_revalidation_after_a_failed_check
	 */
	public function test_revalidation_only_sends_a_new_code_if_the_last_one_cannot_be_used( array|WP_Error $response, string $expected_text, string $expected_challenge, int $expected_requests ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, $response );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => 'challenge-2' ] ) );
		$this->post_code( '12345678' );
		$_GET['action'] = 'revalidate_2fa';

		$this->assertNotTrue( Two_Factor_Core::process_provider( Two_Factor_SMS::get_instance(), $user, true ) );
		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );

		$this->assertStringContainsString( $expected_text, ob_get_clean() );
		$this->assertStringEndsWith( $expected_challenge, get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
		$this->assertCount( $expected_requests, $this->http_requests );
	}

	public function data_resend_screens(): array {
		return [
			'login'        => [ 'validate_2fa' ],
			'revalidation' => [ 'revalidate_2fa' ],
		];
	}

	/**
	 * The button sends a new code even if the last one can still be used, and doesn't check or count what was typed.
	 *
	 * @dataProvider data_resend_screens
	 */
	public function test_resend_button_sends_a_new_code( string $action ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => 'challenge-2' ] ) );
		$this->post_code( '12345678' );
		$_REQUEST[ Two_Factor_SMS::INPUT_NAME_RESEND_CODE ] = 'Resend Code';
		$_GET['action']                                     = $action;

		$this->assertFalse( Two_Factor_Core::process_provider( Two_Factor_SMS::get_instance(), $user, true ) );
		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );

		$this->assertStringContainsString( 'A verification code has been sent', ob_get_clean() );
		$this->assertStringEndsWith( ':challenge-2', get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ) );
		$this->assertCount( 2, $this->http_requests );
	}

	public function data_vip_auth_first_send(): array {
		return [
			'sent'     => [ self::vip_auth_response( [ 'challenge' => 'challenge-1' ] ), ':challenge-1' ],
			'not sent' => [ self::vip_auth_error( 502, 'code_not_sent' ), '' ],
		];
	}

	/**
	 * The slower of two overlapping sends would otherwise replace the challenge of the newer code.
	 *
	 * @dataProvider data_vip_auth_first_send
	 */
	public function test_vip_auth_refuses_a_send_during_another( array $response, string $expected_challenge ): void {
		$user   = $this->setup_user_with_phone( '+1234567890', '0' );
		$during = null;

		$send_again = function ( $preempt ) use ( &$send_again, &$during, $user ) {
			remove_filter( 'pre_http_request', $send_again, 5 );
			$during = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
			return $preempt;
		};
		add_filter( 'pre_http_request', $send_again, 5 );

		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, $response );
		Two_Factor_SMS::get_instance()->generate_and_send_token( $user );

		$this->assertWPError( $during );
		$this->assertStringContainsString( 'already being sent', $during->get_error_message() );
		$this->assertSame( 1, wp_cache_get( 'sms_number:1234567890', CACHE_GROUP_LOGIN_LIMIT ), 'The refused send is not counted' );
		$this->assertCount( 1, $this->http_requests );
		$this->assertStringEndsWith( $expected_challenge, get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );

		$this->assertTrue( $this->send_with_vip_auth( $user, 'challenge-2' ), 'A new code can be sent once the first send ends' );
		$this->assertStringEndsWith( ':challenge-2', get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
	}

	public function data_first_adds_that_fail(): array {
		return [
			// How many times adding the lock fails, whether another send is refused meanwhile.
			'lock released right after the first try' => [ 1, true ],
			'cache down'                              => [ PHP_INT_MAX, false ],
		];
	}

	/**
	 * A send that finds the lock just released takes it. If the cache is down, codes are sent without a lock.
	 *
	 * @dataProvider data_first_adds_that_fail
	 */
	public function test_send_lock_if_it_cannot_be_added( int $failures, bool $expected_refused ): void {
		$user   = $this->setup_user_with_phone( '+1234567890' );
		$during = null;

		$send_again = function ( $preempt ) use ( &$send_again, &$during, $user ) {
			remove_filter( 'pre_http_request', $send_again, 5 );
			$during = $this->send_with_vip_auth( $user, 'challenge-2' );
			return $preempt;
		};
		add_filter( 'pre_http_request', $send_again, 5 );

		$this->run_with_failing_locks( $failures, function () use ( $user ) {
			$this->assertTrue( $this->send_with_vip_auth( $user, 'challenge-1' ) );
		} );

		$this->assertSame( $expected_refused, is_wp_error( $during ) );
	}

	/**
	 * Run a callback with a cache where the first tries to add an SMS lock fail.
	 */
	private function run_with_failing_locks( int $failures, callable $callback ): void {
		$original_cache = $GLOBALS['wp_object_cache'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		$GLOBALS['wp_object_cache'] = new class( $failures ) extends WP_Object_Cache {
			public function __construct( private int $failures ) {
				parent::__construct();
			}

			// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound
			public function add( $key, $data, $group = 'default', $expire = 0 ) {
				if ( preg_match( '/^sms_(sending|checking):/', (string) $key ) && $this->failures-- > 0 ) {
					return false;
				}

				return parent::add( $key, $data, $group, $expire );
			}
		};

		try {
			$callback();
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['wp_object_cache'] = $original_cache;
		}
	}

	public function data_locks(): array {
		return [
			'send'  => [ 'sms_sending' ],
			'check' => [ 'sms_checking' ],
		];
	}

	/**
	 * A request that started while the cache was down has no lock, so it must not release the one of another request.
	 *
	 * @dataProvider data_locks
	 */
	public function test_does_not_release_the_lock_of_another_request( string $lock ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$key = "$lock:{$user->ID}";

		// Both tries to take the lock fail, and then the cache is back.
		$this->run_with_failing_locks( 2, function () use ( $user, $lock, $key ) {
			$take_lock = function ( $preempt ) use ( $key ) {
				$this->assertTrue( wp_cache_add( $key, 1, CACHE_GROUP_LOGIN_LIMIT, 30 ), 'Another request takes the lock' );
				return $preempt;
			};
			add_filter( 'pre_http_request', $take_lock, 5 );

			$result = 'sms_sending' === $lock
				? $this->send_with_vip_auth( $user, 'challenge-2' )
				: $this->verify_with_vip_auth( $user, self::vip_auth_response( [ 'approved' => true ] ) );
			remove_filter( 'pre_http_request', $take_lock, 5 );

			$this->assertTrue( $result );
			$this->assertSame( 1, wp_cache_get( $key, CACHE_GROUP_LOGIN_LIMIT, true ) );
		} );
	}

	public function test_checks_one_code_per_user_at_a_time(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$during = null;

		$check_again = function ( $preempt ) use ( &$check_again, &$during, $user ) {
			remove_filter( 'pre_http_request', $check_again, 5 );
			$during = ( new VIP_Auth_Code_Service() )->verify( $user, '87654321' );
			return $preempt;
		};
		add_filter( 'pre_http_request', $check_again, 5 );

		$this->assertFalse( $this->verify_with_vip_auth( $user, self::network_error() ) );

		$this->assertWPError( $during );
		$this->assertSame( 'check_in_progress', $during->get_error_code() );
		$this->assertCount( 2, $this->http_requests, 'The code sent and the first check' );

		$this->assertTrue( $this->verify_with_vip_auth( $user, self::vip_auth_response( [ 'approved' => true ] ) ), 'A code can be checked once the first check ends' );
	}

	public function data_code_that_cannot_be_used(): array {
		return [
			// Age of the last code in seconds, if one was sent, and its number.
			'no code sent'           => [ null ],
			'expired'                => [ 10 * MINUTE_IN_SECONDS ],
			'sent to another number' => [ 0, '+1234567899' ],
		];
	}

	/**
	 * @dataProvider data_code_that_cannot_be_used
	 */
	public function test_refuses_without_a_request_if_no_code_can_be_used( ?int $age, string $phone = '+1234567890' ): void {
		$user   = $this->setup_user_with_phone( '+1234567890' );
		$stored = null === $age ? '' : self::stored_challenge( 'challenge-1', $age, $phone );
		update_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, $stored );

		$this->assertFalse( ( new VIP_Auth_Code_Service() )->has_pending_code( $user ) );
		$this->assertFalse( $this->submit_code( $user, '12345678' ) );
		$this->assertStringContainsString( 'can no longer be used', $this->render_login_after_failed_code( $user ) );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_refuses_a_code_that_is_not_numeric_without_a_request(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );

		$this->assertFalse( $this->submit_code( $user, 'abcdefgh' ) );
		$this->assertCount( 1, $this->http_requests );
	}

	public function test_codes_are_refused_after_the_site_loses_its_token(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		Constant_Mocker::undefine( 'VIP_SERVICES_AUTH_TOKENS' );

		$this->assertFalse( $this->submit_code( $user, '12345678' ) );
		$this->assertStringContainsString( 'not available on this site', $this->render_login_after_failed_code( $user ) );

		$result = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'not available on this site', $result->get_error_message() );
		$this->assertCount( 1, $this->http_requests );
	}

	public function test_login_still_requires_a_second_factor_on_vip_without_a_token(): void {
		Constant_Mocker::clear();
		Constant_Mocker::define( 'WPCOM_IS_VIP_ENV', true );
		require __DIR__ . '/../../wpcom-vip-two-factor/set-providers.php';

		$user = $this->setup_user_with_phone( '+1234567890' );
		// Backup codes are enabled, but the user has none left.
		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, [ 'Two_Factor_SMS', 'Two_Factor_Backup_Codes' ] );

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		ob_start();
		Two_Factor_Core::get_primary_provider_for_user( $user )->authentication_page( $user );
		$this->assertStringContainsString( 'not available on this site', ob_get_clean() );
		$this->assertFalse( $this->submit_code( $user, '12345678' ) );
		$this->assertStringContainsString( 'not available on this site', $this->render_login_after_failed_code( $user ) );
		$this->assertCount( 0, $this->http_requests );
	}

	public function data_profile_without_a_token(): array {
		// Number, verified flag, whether a code is pending, whether the number is shown as configured, whether it can be deleted.
		return [
			'no number'                       => [ '', '', false, false, false ],
			'unverified number'               => [ '+1234567890', '0', false, false, true ],
			'unverified number, code pending' => [ '+1234567890', '0', true, false, true ],
			'verified number'                 => [ '+1234567890', '1', false, true, true ],
		];
	}

	/**
	 * Without a token the profile says that SMS isn't available. No number can be set up, but one that is saved can still be deleted.
	 *
	 * @dataProvider data_profile_without_a_token
	 */
	public function test_profile_hides_the_setup_form_without_a_token( string $phone, string $configured, bool $is_pending, bool $is_configured, bool $can_delete ): void {
		$user = $this->setup_user_with_phone( $phone, $configured );
		if ( $is_pending ) {
			$this->send_with_vip_auth( $user, 'challenge-1' );
		}
		Constant_Mocker::undefine( 'VIP_SERVICES_AUTH_TOKENS' );

		$page = $this->render_profile( $user );

		$this->assertStringContainsString( 'not available on this site', $page );
		$this->assertSame( $is_configured, str_contains( $page, 'Correctly configured' ) );
		$this->assertSame( $can_delete, str_contains( $page, 'vip-two-factor-phone-delete' ) );
		$this->assertStringNotContainsString( 'type="tel"', $page );
		$this->assertStringNotContainsString( 'vip-two-factor-phone-send-code', $page );
		$this->assertStringNotContainsString( 'vip-two-factor-phone-verify-code', $page );
	}

	public function data_login_attempts(): array {
		return [
			// Response, wrong codes just before, expected result, wrong codes counted, requests to check the code, text on the form.
			'right code'            => [ self::vip_auth_response( [ 'approved' => true ] ), 0, true, 0, 1 ],
			'wrong code'            => [ self::vip_auth_response( [ 'approved' => false ] ), 0, 'two_factor_invalid', 1, 1 ],
			'network error'         => [ self::network_error(), 0, false, 0, 1, 'could not be checked' ],
			'server error'          => [ self::vip_auth_error( 502, 'code_not_verified' ), 0, false, 0, 1, 'could not be checked' ],
			'expired code'          => [ self::vip_auth_error( 400, 'challenge_expired' ), 0, false, 0, 1, 'can no longer be used' ],
			'too soon after others' => [ null, 5, 'two_factor_too_fast', 5, 0 ],
		];
	}

	/**
	 * Only wrong codes count for the limits of the Two Factor plugin, and each code is checked once.
	 *
	 * @dataProvider data_login_attempts
	 */
	public function test_only_wrong_codes_count_as_failed_attempts( array|WP_Error|null $response, int $previous_count, bool|string $expected, int $expected_count, int $expected_checks, ?string $expected_text = null ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		if ( $previous_count ) {
			update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );
			update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, $previous_count );
		}
		if ( null !== $response ) {
			$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, $response );
		}
		$this->post_code( '12345678' );

		$result = Two_Factor_Core::process_provider( Two_Factor_SMS::get_instance(), $user, true );

		$this->assertSame( $expected, is_wp_error( $result ) ? $result->get_error_code() : $result );
		$this->assertSame( $expected_count, (int) get_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ) );
		$this->assertCount( 1 + $expected_checks, $this->http_requests );
		if ( $expected_text ) {
			$this->assertStringContainsString( $expected_text, $this->render_login_after_failed_code( $user ) );
		}
	}

	public function test_an_approval_is_only_used_once(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$sms  = Two_Factor_SMS::get_instance();
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, self::vip_auth_response( [ 'approved' => true ] ) );
		$this->post_code( '12345678' );

		$this->assertFalse( $sms->pre_process_authentication( $user ), 'The plugin goes on to validate the code' );
		$this->assertTrue( $sms->validate_authentication( $user ) );
		$this->assertFalse( $sms->validate_authentication( $user ) );
	}

	/**
	 * The plugin checks the limit of wrong codes again after the provider, and by then the wait may be over.
	 */
	public function test_a_code_not_checked_during_the_wait_is_checked_when_validating(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$sms  = Two_Factor_SMS::get_instance();
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, self::vip_auth_response( [ 'approved' => true ] ) );
		$this->post_code( '12345678' );

		add_filter( 'two_factor_is_user_rate_limited', '__return_true' );
		$this->assertFalse( $sms->pre_process_authentication( $user ) );

		$this->assertTrue( $sms->validate_authentication( $user ) );
	}

	public function data_cleanup_during_a_resend(): array {
		return [
			// Response, expected result.
			'approved code' => [ self::vip_auth_response( [ 'approved' => true ] ), true ],
			'unusable code' => [ self::vip_auth_error( 400, 'invalid_challenge' ), false ],
		];
	}

	/**
	 * A code sent just before the old challenge is deleted stays usable.
	 *
	 * @dataProvider data_cleanup_during_a_resend
	 */
	public function test_cleanup_keeps_the_challenge_of_a_newer_code( array $response, bool $expected ): void {
		global $wpdb;

		$user  = $this->setup_user_with_phone( '+1234567890' );
		$newer = self::stored_challenge( 'challenge-2' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, $response );

		// Another request stores a newer challenge in the same row right before the DELETE runs.
		$replaced = false;
		$replace  = function ( $query ) use ( &$replace, &$replaced, $wpdb, $user, $newer ) {
			if ( str_starts_with( $query, "DELETE FROM `$wpdb->usermeta`" ) ) {
				remove_filter( 'query', $replace );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Keeps the cache as it is, like another request would.
				$replaced = 1 === $wpdb->query( $wpdb->prepare(
					"UPDATE $wpdb->usermeta SET meta_value = %s WHERE user_id = %d AND meta_key = %s",
					$newer,
					$user->ID,
					VIP_Auth_Code_Service::CHALLENGE_META_KEY
				) );
			}

			return $query;
		};
		add_filter( 'query', $replace );

		$this->assertSame( $expected, $this->submit_code( $user, '12345678' ) );

		$this->assertTrue( $replaced );
		$this->assertSame( $newer, get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
	}

	/**
	 * A send that ends after another number was saved leaves a challenge for the old number.
	 */
	public function test_profile_does_not_claim_a_code_was_sent_to_a_number_saved_during_the_send(): void {
		$user = $this->setup_user_with_phone( self::QATAR_PHONE, '0' );
		wp_set_current_user( $user->ID );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->assertStringContainsString( 'code has been sent to ' . self::QATAR_PHONE, $this->render_profile( $user ) );

		add_filter( 'pre_http_request', function ( $preempt ) use ( $user ) {
			$this->submit_sms_options( $user, [ 'vip-two-factor-phone' => '+1234567899' ] );
			return $preempt;
		}, 9 );
		$this->send_with_vip_auth( $user, 'challenge-2' );

		$page = $this->render_profile( $user );
		$this->assertStringNotContainsString( 'code has been sent', $page );
		$this->assertMatchesRegularExpression( '/type="tel"\s+value="\+1234567899"/', $page );
	}

	public function data_challenge_not_saved(): array {
		return [
			'first code' => [ false ],
			'resend'     => [ true ],
		];
	}

	/**
	 * @dataProvider data_challenge_not_saved
	 */
	public function test_send_fails_if_the_challenge_is_not_saved( bool $is_resend ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		if ( $is_resend ) {
			$this->send_with_vip_auth( $user, 'challenge-1' );
		}
		$stored = get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true );
		add_filter( 'update_user_metadata', static fn( $check, $user_id, $meta_key ) => VIP_Auth_Code_Service::CHALLENGE_META_KEY === $meta_key ? false : $check, 10, 3 );

		$result = $this->send_with_vip_auth( $user, 'challenge-2' );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'will not work', $result->get_error_message() );
		$this->assertSame( $stored, get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
	}

	public function data_profile_errors(): array {
		return [
			// Submitted button, endpoint, response, error.
			'code not sent' => [ 'send-code', self::VIP_AUTH_SEND_URL, self::vip_auth_error( 400, 'invalid_recipient' ), 'phone number is not valid' ],
			'wrong code'    => [ 'verify-code', self::VIP_AUTH_VERIFY_URL, self::vip_auth_response( [ 'approved' => false ] ), 'Invalid verification code' ],
			'outage'        => [ 'verify-code', self::VIP_AUTH_VERIFY_URL, self::network_error(), 'could not be checked' ],
		];
	}

	/**
	 * The profile shows an error once, and the code sent before it can still be used.
	 *
	 * @dataProvider data_profile_errors
	 */
	public function test_profile_shows_an_error_once( string $button, string $url, array|WP_Error $response, string $error ): void {
		$user = $this->setup_user_with_phone( '+1234567890', '0' );
		wp_set_current_user( $user->ID );
		$this->send_with_vip_auth( $user, 'challenge-1' );

		$this->add_http_response_mock( $url, $response );
		$this->submit_sms_options( $user, [
			"vip-two-factor-phone-$button" => 'Submit',
			'two-factor-sms-code'          => '12345678',
		] );

		$this->assertStringContainsString( $error, $this->render_profile( $user ) );
		$this->assertStringNotContainsString( $error, $this->render_profile( $user ) );

		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, self::vip_auth_response( [ 'approved' => true ] ) );
		$this->submit_sms_options( $user, [
			'vip-two-factor-phone-verify-code' => 'Submit',
			'two-factor-sms-code'              => '12345678',
		] );
		$this->assertStringContainsString( 'Correctly configured', $this->render_profile( $user ) );
	}

	public function test_profile_asks_for_a_valid_number_if_it_is_empty(): void {
		$user = $this->setup_user_with_phone( '', '' );
		wp_set_current_user( $user->ID );

		$this->submit_sms_options( $user, [
			'vip-two-factor-phone'           => '',
			'vip-two-factor-phone-send-code' => 'Submit',
		] );

		$this->assertStringContainsString( 'phone number is not valid', $this->render_profile( $user ) );
		$this->assertCount( 0, $this->http_requests );
		$this->assertFalse( wp_cache_get( 'sms_site', CACHE_GROUP_LOGIN_LIMIT ) );
	}

	public function test_deleting_the_number_deletes_the_data_of_old_codes(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		wp_set_current_user( $user->ID );
		update_user_meta( $user->ID, '_two_factor_sms_token', 'old' );
		update_user_meta( $user->ID, '_two_factor_twilio_verification_sid', 'old' );

		$this->submit_sms_options( $user, [ 'vip-two-factor-phone-delete' => 'Delete' ] );

		$this->assertFalse( metadata_exists( 'user', $user->ID, '_two_factor_sms_token' ) );
		$this->assertFalse( metadata_exists( 'user', $user->ID, '_two_factor_twilio_verification_sid' ) );
	}

	public function test_logs_why_a_request_failed_without_showing_it_to_the_user(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::network_error() );

		$log = [];
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored below.
		set_error_handler( static function ( int $level, string $message ) use ( &$log ): bool {
			$log[] = $message;
			return true;
		} );
		$result = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
		restore_error_handler();

		$this->assertCount( 1, $log );
		$this->assertStringContainsString( 'cURL error 28: Operation timed out', $log[0] );
		$this->assertStringNotContainsString( 'cURL', $result->get_error_message() );
	}

	public function data_vip_auth_local_limits(): array {
		return [
			'verified number, not limited here' => [ '1', 6 ],
			'unverified number'                 => [ '0', 3 ],
		];
	}

	/**
	 * @dataProvider data_vip_auth_local_limits
	 */
	public function test_vip_auth_local_send_limits( string $configured, int $expected_requests ): void {
		$user = $this->setup_user_with_phone( '+1234567890', $configured );

		for ( $i = 1; $i <= 6; $i++ ) {
			$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => "challenge-$i" ] ) );
			$result = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
		}

		$this->assertCount( $expected_requests, $this->http_requests );
		if ( $expected_requests < 6 ) {
			$this->assertStringContainsString( 'Too many codes', $result->get_error_message() );
			// The refused code doesn't use up the limits that users share.
			$this->assertSame( 3, wp_cache_get( 'sms_number:1234567890', CACHE_GROUP_LOGIN_LIMIT ) );
			$this->assertSame( 3, wp_cache_get( 'sms_site', CACHE_GROUP_LOGIN_LIMIT ) );
		}
	}

	public function data_failed_sends_and_limits(): array {
		return [
			// Response, verified flag, codes counted in the end for the user and the site, and for the number.
			'invalid number'               => [ self::vip_auth_error( 400, 'invalid_recipient' ), '0', 1, 2 ],
			'not sent'                     => [ self::vip_auth_error( 502, 'code_not_sent' ), '0', 1, 2 ],
			'not configured'               => [ self::vip_auth_error( 500, 'not_configured' ), '0', 1, 2 ],
			'token rejected'               => [ self::vip_auth_error( 401, 'invalid_service_token' ), '0', 1, 2 ],
			'too many requests'            => [ self::vip_auth_error( 429, 'rest_rate_limit' ), '0', 1, 2 ],
			'too many codes'               => [ self::vip_auth_error( 429, 'too_many_codes' ), '0', 2, 2 ],
			'timeout, the code may arrive' => [ self::network_error(), '0', 2, 2 ],
			'not sent, verified number'    => [ self::vip_auth_error( 502, 'code_not_sent' ), '1', 1, 1 ],
		];
	}

	/**
	 * A code that was not sent doesn't use up the limits of the user and the site.
	 *
	 * @dataProvider data_failed_sends_and_limits
	 */
	public function test_codes_that_were_not_sent_do_not_use_up_the_limits( array|WP_Error $response, string $configured, int $expected_count, int $expected_number_count ): void {
		$user = $this->setup_user_with_phone( '+1234567890', $configured );
		foreach ( [ "sms_user:{$user->ID}", 'sms_site', 'sms_number:1234567890' ] as $key ) {
			wp_cache_set( $key, 1, CACHE_GROUP_LOGIN_LIMIT, HOUR_IN_SECONDS );
		}
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, $response );

		$this->assertWPError( Two_Factor_SMS::get_instance()->generate_and_send_token( $user ) );

		$this->assertSame( $expected_count, wp_cache_get( "sms_user:{$user->ID}", CACHE_GROUP_LOGIN_LIMIT ) );
		$this->assertSame( $expected_count, wp_cache_get( 'sms_site', CACHE_GROUP_LOGIN_LIMIT ) );
		$this->assertSame( $expected_number_count, wp_cache_get( 'sms_number:1234567890', CACHE_GROUP_LOGIN_LIMIT ) );
	}

	public function data_unverified_number_limits(): array {
		return [
			// Limit, cache key without the user ID, codes allowed.
			'user'   => [ 'user', 'sms_user:', 3 ],
			'number' => [ 'number', 'sms_number:1234567890', 5 ],
			'site'   => [ 'site', 'sms_site', 100 ],
		];
	}

	/**
	 * Each limit allows its last code, then refuses the next one and logs which limit it was, without the number.
	 *
	 * @dataProvider data_unverified_number_limits
	 */
	public function test_unverified_number_limits( string $type, string $key, int $limit ): void {
		$user = $this->setup_user_with_phone( '+1234567890', '0' );
		$key .= 'user' === $type ? $user->ID : '';
		wp_cache_set( $key, $limit - 1, CACHE_GROUP_LOGIN_LIMIT, HOUR_IN_SECONDS );

		$this->assertTrue( $this->send_with_vip_auth( $user, 'challenge-1' ) );

		$log = [];
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored below.
		set_error_handler( static function ( int $level, string $message ) use ( &$log ): bool {
			$log[] = $message;
			return true;
		} );
		$result = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
		restore_error_handler();

		$this->assertWPError( $result );
		$this->assertSame( 'too_many_codes', $result->get_error_code() );
		$this->assertCount( 1, $this->http_requests );
		$this->assertCount( 1, $log );
		$this->assertStringContainsString( "too many codes for the same $type", $log[0] );
		$this->assertStringNotContainsString( '1234567890', $log[0] );
	}

	/**
	 * A network shares one token, so each request says which blog it is for.
	 */
	public function test_vip_auth_send_describes_the_current_blog(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite' );
		}

		$user    = $this->setup_user_with_phone( '+1234567890' );
		$blog_id = self::factory()->blog->create( [
			'domain' => 'example.org',
			'path'   => '/sub/',
			'title'  => 'Sub site',
		] );

		switch_to_blog( $blog_id );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		restore_current_blog();

		$body = json_decode( $this->http_requests[0]['args']['body'], true );
		$this->assertSame( $blog_id, $body['blog_id'] );
		$this->assertSame( 'example.org/sub', $body['domain'] );
		$this->assertSame( 'Sub site', $body['site_name'] );
	}

	public function data_provider_registration(): array {
		$constants = static fn( array $service, $site_id = self::SITE_ID ) => [
			'VIP_GO_APP_ID'            => $site_id,
			'VIP_SERVICES_AUTH_TOKENS' => base64_encode( wp_json_encode( [ 'site' => $service ] ) ),
		];

		$vip_auth = [
			'url'   => self::VIP_AUTH_URL,
			'token' => 'fake',
		];

		$configured      = $constants( [ 'vip-auth-2fa-code' => $vip_auth ] );
		$without_site_id = $configured;
		unset( $without_site_id['VIP_GO_APP_ID'] );

		return [
			'nothing'           => [ [], [] ],
			'nothing, on VIP'   => [ [ 'WPCOM_IS_VIP_ENV' => true ], [ 'Two_Factor_SMS' ] ],
			'token'             => [ $configured, [ 'Two_Factor_SMS' ] ],
			'no site ID'        => [ $without_site_id, [] ],
			'invalid site ID'   => [ $constants( [ 'vip-auth-2fa-code' => $vip_auth ], -1 ), [] ],
			'not JSON'          => [ array_merge( $configured, [ 'VIP_SERVICES_AUTH_TOKENS' => base64_encode( 'not JSON' ) ] ), [] ],
			'other service'     => [ $constants( [ 'vip-site-details' => $vip_auth ] ), [] ],
			'token without url' => [ $constants( [ 'vip-auth-2fa-code' => [ 'token' => 'fake' ] ] ), [] ],
			'url without token' => [ $constants( [ 'vip-auth-2fa-code' => [ 'url' => self::VIP_AUTH_URL ] ] ), [] ],
		];
	}

	/**
	 * @dataProvider data_provider_registration
	 */
	public function test_sms_provider_registration( array $constants, array $expected ): void {
		Constant_Mocker::clear();
		foreach ( $constants as $name => $value ) {
			Constant_Mocker::define( $name, $value );
		}

		// WP_UnitTestCase removes the filter that this adds after each test.
		require __DIR__ . '/../../wpcom-vip-two-factor/set-providers.php';

		$this->assertSame( $expected, array_keys( apply_filters( 'two_factor_providers', [ 'Two_Factor_Dummy' => '' ] ) ) );
	}

	private function set_vip_auth_token(): void {
		Constant_Mocker::define( 'VIP_GO_APP_ID', self::SITE_ID );
		Constant_Mocker::define( 'VIP_SERVICES_AUTH_TOKENS', base64_encode( wp_json_encode( [
			'site' => [
				'vip-auth-2fa-code' => [
					'url'   => self::VIP_AUTH_URL . '/',
					'token' => self::VIP_AUTH_TOKEN,
				],
			],
		] ) ) );
	}

	private function send_with_vip_auth( WP_User $user, string $challenge ): bool|WP_Error {
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => $challenge ] ) );
		return Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
	}

	private function verify_with_vip_auth( WP_User $user, array|WP_Error $response ): bool {
		$this->add_http_response_mock( self::VIP_AUTH_VERIFY_URL, $response );
		return $this->submit_code( $user, '12345678' );
	}

	private function submit_code( WP_User $user, string $code ): bool {
		$_REQUEST['two-factor-sms-code'] = $code;
		return Two_Factor_SMS::get_instance()->validate_authentication( $user );
	}

	/**
	 * Prepare a login request with a code, for the methods that the Two Factor plugin calls.
	 */
	private function post_code( string $code ): void {
		$_SERVER['REQUEST_METHOD']       = 'POST';
		$_REQUEST['two-factor-sms-code'] = $code;
	}

	private static function stored_challenge( string $challenge, int $age = 0, string $phone = '+1234567890' ): string {
		return ( time() - $age ) . ':' . wp_hash( $phone ) . ':' . $challenge;
	}

	private function render_login_after_failed_code( WP_User $user ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['action']            = 'validate_2fa';

		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );
		return ob_get_clean();
	}

	private function render_profile( WP_User $user ): string {
		ob_start();
		Two_Factor_SMS::get_instance()->user_options( $user );
		return ob_get_clean();
	}

	private static function vip_auth_response( array $body ): array {
		return http_response( 200, wp_json_encode( $body + [ 'success' => true ] ) );
	}

	private static function vip_auth_error( int $status, string $code ): array {
		return http_response( $status, wp_json_encode( [
			'code'    => $code,
			'message' => 'Message from VIP Auth',
			'data'    => [ 'status' => $status ],
		] ) );
	}

	// phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.MissingReturnStatement
	public function mock_http_request( false|array|WP_Error $preempt, array $args, string $url ): array|WP_Error {
		$this->http_requests[] = [
			'url'  => $url,
			'args' => $args,
		];

		if ( ! empty( $this->http_response_mocks ) ) {
			$fixture = array_shift( $this->http_response_mocks );
			$this->assertSame( $fixture['url'], $url );
			$this->assertSame( 'POST', $args['method'] );
			$this->assertSame( 'Bearer ' . self::VIP_AUTH_TOKEN, $args['headers']['Authorization'] ?? null );
			return $fixture['response'];
		}

		$this->fail( 'Unexpected HTTP request: ' . $url );
	}

	private static function network_error(): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30000 milliseconds' );
	}

	/**
	 * Bind the queued response to its expected endpoint.
	 */
	private function add_http_response_mock( string $url, array|WP_Error $response ): void {
		$this->http_response_mocks[] = [
			'url'      => $url,
			'response' => $response,
		];
	}

	/**
	 * Submit the SMS profile options with a valid nonce, as the profile form does.
	 */
	private function submit_sms_options( WP_User $user, array $fields ): void {
		$form     = [ '_nonce_user_two_factor_sms_options' => wp_create_nonce( 'user_two_factor_sms_options' ) ] + $fields;
		$_POST    = $form;
		$_REQUEST = $form;
		Two_Factor_SMS::get_instance()->user_options_update( $user->ID );
	}

	private function setup_user_with_phone( string $phone_number, string $configured = '1' ): WP_User {
		update_user_meta( self::$user->ID, Two_Factor_SMS::PHONE_META_KEY, $phone_number );
		update_user_meta( self::$user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, $configured );
		return self::$user;
	}
}

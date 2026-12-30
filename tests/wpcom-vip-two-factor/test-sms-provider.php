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

		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );

		$this->assertStringContainsString( $expected_message, ob_get_clean() );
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
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, $configured );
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
		$user = $this->setup_user_with_phone( self::QATAR_PHONE );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, '0' );
		update_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, time() . ':' . wp_hash( self::QATAR_PHONE ) . ':challenge-1' );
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
		$user = $this->setup_user_with_phone( self::QATAR_PHONE );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, '0' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		wp_set_current_user( $user->ID );

		$this->submit_sms_options( $user, $fields );

		$this->assertFalse( metadata_exists( 'user', $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY ) );
	}

	public function test_vip_auth_sends_and_verifies_a_code(): void {
		$user = $this->setup_user_with_phone( self::QATAR_PHONE );
		update_option( 'blogname', 'Tom & Jerry\'s' );

		$this->assertNull( $this->send_with_vip_auth( $user, 'challenge-1' ) );

		$request = $this->http_requests[0]['args'];
		$this->assertSame( 0, $request['redirection'] );
		$this->assertSame( 7, $request['timeout'] );
		$this->assertSame(
			[
				'method'    => 'sms',
				'to'        => self::QATAR_PHONE,
				'site_name' => 'Tom & Jerry\'s',
				'domain'    => 'example.org',
				'user_id'   => $user->ID,
				'blog_id'   => get_current_blog_id(),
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

	public function data_vip_auth_send_errors(): array {
		return [
			'invalid_recipient'     => [ self::vip_auth_error( 400, 'invalid_recipient' ), 'phone number is not valid' ],
			'invalid_service_token' => [ self::vip_auth_error( 401, 'invalid_service_token' ), 'not available on this site' ],
			'too_many_codes'        => [ self::vip_auth_error( 429, 'too_many_codes' ), 'Too many codes' ],
			'rest_rate_limit'       => [ self::vip_auth_error( 429, 'rest_rate_limit' ), 'Too many requests' ],
			'not_configured'        => [ self::vip_auth_error( 500, 'not_configured' ), 'not available on this site' ],
			'code_not_sent'         => [ self::vip_auth_error( 502, 'code_not_sent' ), 'could not be sent' ],
			'network error'         => [ self::network_error(), 'could not be sent' ],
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
		$this->assertStringContainsString( $message, $result->get_error_data() );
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
		$this->assertStringContainsString( $message ?? 'A verification code has been sent', $this->render_login_after_failed_code( $user ) );
		$this->assertCount( 2, $this->http_requests );
	}

	public function test_vip_auth_expired_code_is_still_explained_on_the_next_attempt(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->verify_with_vip_auth( $user, self::vip_auth_error( 400, 'challenge_expired' ) );

		$this->assertFalse( $this->submit_code( $user, '12345678' ) );

		$this->assertStringContainsString( 'can no longer be used', $this->render_login_after_failed_code( $user ) );
		$this->assertCount( 2, $this->http_requests );
	}

	/**
	 * Revalidating sends a new code after a failed check, and the form then talks about the new one.
	 */
	public function test_vip_auth_new_code_replaces_the_verification_error(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->verify_with_vip_auth( $user, self::vip_auth_error( 400, 'challenge_expired' ) );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => 'challenge-2' ] ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['action']            = 'revalidate_2fa';

		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );
		$page = ob_get_clean();

		$this->assertStringContainsString( 'A verification code has been sent', $page );
		$this->assertStringEndsWith( ':challenge-2', get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
	}

	public function test_vip_auth_resend_replaces_the_challenge(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );

		$this->send_with_vip_auth( $user, 'challenge-1' );
		$this->send_with_vip_auth( $user, 'challenge-2' );
		$this->verify_with_vip_auth( $user, self::vip_auth_response( [ 'approved' => true ] ) );

		$this->assertSame( 'challenge-2', json_decode( $this->http_requests[2]['args']['body'], true )['challenge'] );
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
		$user   = $this->setup_user_with_phone( '+1234567890' );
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
		$this->assertStringContainsString( 'already being sent', $during->get_error_data() );
		$this->assertCount( 1, $this->http_requests );
		$this->assertStringEndsWith( $expected_challenge, get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );

		$this->assertNull( $this->send_with_vip_auth( $user, 'challenge-2' ), 'A new code can be sent once the first send ends' );
		$this->assertStringEndsWith( ':challenge-2', get_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, true ) );
	}

	public function test_vip_auth_challenge_expires_after_10_minutes(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY, ( time() - 10 * MINUTE_IN_SECONDS ) . ':' . wp_hash( '+1234567890' ) . ':challenge-1' );

		$this->assertFalse( ( new VIP_Auth_Code_Service() )->has_pending_metadata( $user ) );
		$this->assertFalse( $this->submit_code( $user, '12345678' ) );
		$this->assertFalse( metadata_exists( 'user', $user->ID, VIP_Auth_Code_Service::CHALLENGE_META_KEY ) );
		$this->assertCount( 0, $this->http_requests );
	}

	public function data_codes_not_sent_to_vip_auth(): array {
		return [
			'code for another number' => [ '+1234567899', '12345678' ],
			'not a numeric code'      => [ '+1234567890', 'abcdefgh' ],
		];
	}

	/**
	 * @dataProvider data_codes_not_sent_to_vip_auth
	 */
	public function test_vip_auth_rejects_without_a_request( string $phone_at_check, string $code ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		$this->send_with_vip_auth( $user, 'challenge-1' );
		update_user_meta( $user->ID, Two_Factor_SMS::PHONE_META_KEY, $phone_at_check );

		$this->assertFalse( $this->submit_code( $user, $code ) );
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
		$this->assertStringContainsString( 'not available on this site', $result->get_error_data() );
		$this->assertCount( 1, $this->http_requests );
	}

	public function data_vip_auth_local_limits(): array {
		return [
			'verified number, not limited here' => [ '1', 6 ],
			'unverified number'                 => [ '0', 5 ],
		];
	}

	/**
	 * @dataProvider data_vip_auth_local_limits
	 */
	public function test_vip_auth_local_send_limits( string $configured, int $expected_requests ): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, $configured );

		for ( $i = 1; $i <= 6; $i++ ) {
			$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_response( [ 'challenge' => "challenge-$i" ] ) );
			$result = Two_Factor_SMS::get_instance()->generate_and_send_token( $user );
		}

		$this->assertCount( $expected_requests, $this->http_requests );
		if ( $expected_requests < 6 ) {
			$this->assertStringContainsString( 'Too many codes', $result->get_error_data() );
			// The refused code doesn't use up the limits that users share.
			$this->assertSame( 5, wp_cache_get( 'sms_number:1234567890', CACHE_GROUP_LOGIN_LIMIT ) );
			$this->assertSame( 5, wp_cache_get( 'sms_site', CACHE_GROUP_LOGIN_LIMIT ) );
		}
	}

	public function test_vip_auth_errors_are_shown_on_the_profile_once(): void {
		$user = $this->setup_user_with_phone( '+1234567890' );
		update_user_meta( $user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, '0' );
		wp_set_current_user( $user->ID );
		$this->add_http_response_mock( self::VIP_AUTH_SEND_URL, self::vip_auth_error( 400, 'invalid_recipient' ) );

		$this->submit_sms_options( $user, [ 'vip-two-factor-phone-send-code' => 'Submit' ] );

		$render = static function () use ( $user ) {
			ob_start();
			Two_Factor_SMS::get_instance()->user_options( $user );
			return ob_get_clean();
		};
		$this->assertStringContainsString( 'phone number is not valid', $render() );
		$this->assertStringNotContainsString( 'phone number is not valid', $render() );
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

	private function send_with_vip_auth( WP_User $user, string $challenge ): ?WP_Error {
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

	private function render_login_after_failed_code( WP_User $user ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['action']            = 'validate_2fa';

		ob_start();
		Two_Factor_SMS::get_instance()->authentication_page( $user );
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

	private function setup_user_with_phone( string $phone_number ): WP_User {
		update_user_meta( self::$user->ID, Two_Factor_SMS::PHONE_META_KEY, $phone_number );
		update_user_meta( self::$user->ID, Two_Factor_SMS::SMS_CONFIGURED_META_KEY, '1' );
		return self::$user;
	}
}

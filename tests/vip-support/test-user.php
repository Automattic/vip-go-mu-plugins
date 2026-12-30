<?php
/**
 * Test support user
 */

namespace Automattic\VIP\Support_User;

use Automattic\Test\Constant_Mocker;
use WP_UnitTestCase;

/**
 * @group vip_support_user
 */
class VIPSupportUserTest extends WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();
		reset_phpmailer_instance();
	}

	public function tearDown(): void {
		reset_phpmailer_instance();
		parent::tearDown();
	}

	/**
	 * @dataProvider data_a8c_email
	 */
	public function test_is_a8c_email( string $email, bool $expected ): void {
		$user_instance = User::init();
		self::assertEquals( $expected, $user_instance::is_a8c_email( $email ) );
	}

	public function data_a8c_email(): iterable {
		return [
			[ 'vip@matticspace.com', true ],
			[ 'v.ip@matticspace.com', true ],
			[ 'vip+test@matticspace.com', true ],
			[ 'v.ip+test@matticspace.com', true ],
			[ 'some.user@automattic.com', true ],
			[ 'someuser@automattic.com', true ],
			[ 'some.user+test@automattic.com', true ],
			[ 'someuser+test@automattic.com', true ],
			[ 'some.user@a8c.com', true ],
			[ 'someuser@a8c.com', true ],
			[ 'some.user+test@a8c.com', true ],
			[ 'someuser+test@a8c.com', true ],
			[ 'someuser@wpvip.com', true ],
			[ 'someone@example.com', false ],
			[ 'someone.else@example.com', false ],
			[ 'automattic.com@example.invalid', false ],
			[ 'someone@automattic', false ],
			[ 'matticspace.com@example.com', false ],
			[ 'a8c.com@example.com', false ],
			[ 'automattic@bbc.co.uk', false ],
			[ 'a8c@bbc.co.uk', false ],
		];
	}

	public function test_is_allowed_email_with_no_config(): void {
		$instance = User::init();

		$this->assertTrue( $instance->is_allowed_email( 'admin@automattic.com' ) );
	}

	public function test_is_allowed_email_with_config(): void {
		Constant_Mocker::define( 'VIP_SUPPORT_USER_ALLOWED_EMAILS', array( 'admin@automattic.com' ) );

		$instance = User::init();

		$this->assertTrue( $instance->is_allowed_email( 'admin@automattic.com' ) );
		$this->assertFalse( $instance->is_allowed_email( 'foo@automattic.com' ) );
	}

	public function test_is_verified_automattician_for_disallowed_user(): void {
		Constant_Mocker::define( 'VIP_SUPPORT_USER_ALLOWED_EMAILS', array( 'admin@automattic.com' ) );

		$user_id = $this->factory()->user->create( [
			'user_email' => 'foo@automattic.com',
			'user_login' => 'vip_foo',
		] );

		$instance = User::init();

		$instance->mark_user_email_verified( $user_id, 'foo@automattic.com' );

		$this->assertFalse( $instance->is_verified_automattician( $user_id ) );
	}

	/**
	 * Allowed company addresses require current ownership verification.
	 */
	public function test_unverified_and_changed_company_email_are_not_trusted(): void {
		$user     = $this->factory()->user->create_and_get( [ 'user_email' => 'owner@automattic.com' ] );
		$instance = User::init();
		$this->assertFalse( $instance->is_verified_automattician( $user->ID ) );
		$instance->mark_user_email_verified( $user->ID, $user->user_email );
		$this->assertTrue( $instance->is_verified_automattician( $user->ID ) );
		wp_update_user( [
			'ID'         => $user->ID,
			'user_email' => 'changed@automattic.com',
		] );
		$this->assertFalse( $instance->is_verified_automattician( $user->ID ) );
	}

	/**
	 * A verification link opened by someone other than its owner, or without the A8C proxy, is rejected
	 * before the signature is checked. The suite runs with the global A8C_PROXIED_REQUEST set to false.
	 *
	 * @dataProvider data_verification_link_denied_before_signature_check
	 */
	public function test_verification_link_denied_before_signature_check( bool $as_owner, string $expected_message ): void {
		[ $instance, $user, $hash ] = $this->create_pending_verification();

		$this->assert_verification_link_response( $instance, $user, $hash, $as_owner, $expected_message, false );
	}

	public function data_verification_link_denied_before_signature_check(): array {
		return [
			'wrong owner' => [ false, 'This email verification link' ],
			'unproxied'   => [ true, 'please proxy' ],
		];
	}

	/**
	 * A proxied owner is rejected with a wrong signature, then verified and promoted with the right one.
	 *
	 * Runs in a separate process because it defines the namespaced A8C_PROXIED_REQUEST constant.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_proxied_verification_link_requires_signature_then_promotes(): void {
		[ $instance, $user, $hash ] = $this->create_pending_verification();
		\define( __NAMESPACE__ . '\\A8C_PROXIED_REQUEST', true );

		$this->assert_verification_link_response( $instance, $user, 'wrong-hash', true, 'This email verification link', false );
		$this->assert_verification_link_response( $instance, $user, $hash, true, 'Your email has been verified', true );
	}

	/**
	 * Create an inactive support user with a pending challenge, as the email sender does, and independently sign its link.
	 *
	 * @return array{0: User, 1: \WP_User, 2: string}
	 */
	private function create_pending_verification(): array {
		Role::init()->maybe_upgrade_version();
		$user = $this->factory()->user->create_and_get( [
			'user_email' => 'link-owner@automattic.com',
			'role'       => Role::VIP_SUPPORT_INACTIVE_ROLE,
		] );
		$code = 'test-pending-email-code';
		update_user_meta( $user->ID, User::META_VERIFICATION_DATA, [
			'email' => $user->user_email,
			'code'  => $code,
			'touch' => time(),
		] );

		return [ User::init(), $user, wp_hash( $user->ID . $code . $user->user_email ) ];
	}

	private function assert_verification_link_response( User $instance, \WP_User $user, string $hash, bool $as_owner, string $expected_message, bool $expected_verified ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve request fixture state.
		$original_get = $_GET;
		try {
			$_GET[ User::GET_EMAIL_USER_LOGIN ] = $user->user_login;
			$_GET[ User::GET_EMAIL_VERIFY ]     = $hash;
			wp_set_current_user( $as_owner ? $user->ID : 0 );
			try {
				$instance->action_parse_request();
				$this->fail( 'Expected verification response.' );
			} catch ( \WPDieException $error ) {
				$this->assertStringContainsString( $expected_message, $error->getMessage() );
			}
			$this->assertSame( $expected_verified, $instance->is_verified_automattician( $user->ID ) );
			$this->assertSame( $expected_verified, User::user_has_vip_support_role( $user->ID ) );
		} finally {
			$_GET = $original_get;
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Test that cron callback is registered properly
	 */
	public function test_cron_cleanup_has_callback(): void {
		$this->assertSame( 10, has_action( User::CRON_ACTION, [ User::class, 'do_cron_cleanup' ] ) );
	}

	public function test__has_vip_support_meta__yep(): void {
		$vip_support_user = User::add( array(
			'user_email' => 'vip-support@example.test',
			'user_login' => 'vip-support',
			'user_pass'  => 'password',
		) );

		$is_vip_support_user = User::has_vip_support_meta( $vip_support_user );
		$this->assertTrue( $is_vip_support_user );
	}

	public function test__has_vip_support_meta__nope(): void {
		$user = $this->factory()->user->create( array( 'user_login' => 'not-vip-support' ) );

		$is_vip_support_user = User::has_vip_support_meta( $user );
		$this->assertFalse( $is_vip_support_user );
	}

	public function test__add__update_email_for_existing_user_with_different_login(): void {
		$existing_user_id = $this->factory()->user->create( [
			'user_email' => 'existing123@automattic.com',
			'user_login' => 'existing-user-123',
		] );

		$new_user_id = User::add( [
			'user_email' => 'existing123@automattic.com',
			'user_login' => 'new-vip-support-user-123',
			'user_pass'  => 'password',
		] );

		$this->assertNotEquals( $existing_user_id, $new_user_id, 'Existing and new IDs are the same which should not happen' );

		$existing_user_obj = get_userdata( $existing_user_id );
		$this->assertEquals( 'existing123+old@automattic.com', $existing_user_obj->user_email, 'Email for existing user was not updated to avoid conflict' );

		$new_user_obj = get_userdata( $new_user_id );
		$this->assertEquals( 'existing123@automattic.com', $new_user_obj->user_email, 'Email for new user was not correctly set.' );
	}

	public function test__add__update_account_for_existing_user_with_same_login(): void {
		$existing_user_id = $this->factory()->user->create( [
			'user_email'   => 'existing456@automattic.com',
			'user_login'   => 'vip-support-user-456',
			'display_name' => 'Existing User',
		] );

		$new_user_id = User::add( [
			'user_email'   => 'existing456+test@automattic.com',
			'user_login'   => 'vip-support-user-456',
			'display_name' => 'New User',
			'user_pass'    => 'password',
		] );

		$this->assertEquals( $existing_user_id, $new_user_id, 'Existing and new IDs are not the same. Existing account was not updated.' );

		$new_user_obj = get_userdata( $new_user_id );
		$this->assertEquals( 'existing456+test@automattic.com', $new_user_obj->user_email, 'Email for user was not updated.' );
		$this->assertEquals( 'New User', $new_user_obj->display_name, 'Display name for new user was not updated.' );
	}

	public function test__remove__existing_vip_support_user(): void {
		$new_user_id = User::add( [
			'user_email' => 'existing1234@automattic.com',
			'user_login' => 'new-vip-support-user-123',
			'user_pass'  => 'password',
		] );

		User::remove( 'existing1234@automattic.com' );

		$removed_user_obj = get_userdata( $new_user_id );

		$this->assertFalse( $removed_user_obj, 'User was not deleted' );
	}

	public function test__login__sends_email_verification_after_revocation_retry_succeeds(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		Role::init()->maybe_upgrade_version();
		$instance  = User::init();
		$new_email = 'replacement-support@automattic.com';
		$user_id   = User::add( [
			'user_email' => 'original-support@automattic.com',
			'user_login' => 'vip_email_retry',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		$this->assertTrue( is_super_admin( $user_id ) );

		$recipients      = [];
		$capture_mail    = static function ( $result, $mail ) use ( &$recipients ) {
			$recipients[] = $mail['to'];
			return true;
		};
		$protected_email = static function () use ( $new_email ) {
			return $new_email;
		};
		add_filter( 'pre_wp_mail', $capture_mail, 10, 2 );
		$email_change_disabled = static function () {
			return false;
		};
		add_filter( 'send_email_change_email', $email_change_disabled );
		add_filter( 'pre_site_option_admin_email', $protected_email );

		try {
			$this->assertSame( $user_id, wp_update_user( [
				'ID'         => $user_id,
				'user_email' => $new_email,
			] ) );
			$user = get_userdata( $user_id );
			$this->assertTrue( User::user_has_vip_support_role( $user_id, false ) );
			$this->assertTrue( is_super_admin( $user_id ) );
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertSame( [], $recipients, 'Do not send verification while revocation is blocked.' );

			remove_filter( 'pre_site_option_admin_email', $protected_email );
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertFalse( is_super_admin( $user_id ) );
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertSame( [ $new_email ], $recipients, 'Send verification once after revocation succeeds.' );
		} finally {
			remove_filter( 'pre_site_option_admin_email', $protected_email );
			remove_filter( 'pre_wp_mail', $capture_mail );
			remove_filter( 'send_email_change_email', $email_change_disabled );
		}
	}

	public function test__login__preserves_network_admin_after_rejected_support_assignment(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		Role::init()->maybe_upgrade_version();
		$instance = User::init();
		$user     = $this->factory()->user->create_and_get( [
			'user_email' => 'network-admin@automattic.com',
			'role'       => '',
		] );
		$this->assertTrue( grant_super_admin( $user->ID ) );
		Constant_Mocker::define( 'VIP_SUPPORT_USER_ALLOWED_EMAILS', [ 'allowed@automattic.com' ] );

		try {
			$user->set_role( Role::VIP_SUPPORT_ROLE );
			$user = get_userdata( $user->ID );
			$this->assertSame( [], $user->roles );
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertTrue( is_super_admin( $user->ID ) );
		} finally {
			Constant_Mocker::undefine( 'VIP_SUPPORT_USER_ALLOWED_EMAILS' );
		}
	}

	public function test__set_user_role__sends_one_verification_email_to_existing_account_without_site_role(): void {
		Role::init()->maybe_upgrade_version();
		$email = 'existing-no-role@automattic.com';

		$recipients   = [];
		$capture_mail = static function ( $result, $mail ) use ( &$recipients ) {
			$recipients[] = $mail['to'];
			return true;
		};
		add_filter( 'pre_wp_mail', $capture_mail, 10, 2 );
		Constant_Mocker::define( 'VIP_SUPPORT_USER_ALLOWED_EMAILS', [ $email ] );

		try {
			$user = $this->factory()->user->create_and_get( [
				'user_email' => $email,
				'role'       => '',
			] );
			$this->assertSame( [], $recipients, 'Creating an account without the Support role sends nothing.' );

			$user->set_role( Role::VIP_SUPPORT_ROLE );

			$user = get_userdata( $user->ID );
			$this->assertSame( [], $user->roles, 'The rejected assignment keeps the account without a site role.' );
			$this->assertSame( [ $email ], $recipients, 'Existing accounts receive exactly one verification email.' );
		} finally {
			Constant_Mocker::undefine( 'VIP_SUPPORT_USER_ALLOWED_EMAILS' );
			remove_filter( 'pre_wp_mail', $capture_mail, 10 );
		}
	}

	public function test__login__retries_failed_verification_mail(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		Role::init()->maybe_upgrade_version();
		$instance   = User::init();
		$email      = 'mail-retry@automattic.com';
		$recipients = [];
		$send_mail  = static function ( $result, $mail ) use ( &$recipients ) {
			$recipients[] = $mail['to'];
			return count( $recipients ) > 1;
		};
		add_filter( 'pre_wp_mail', $send_mail, 10, 2 );

		try {
			$user = $this->factory()->user->create_and_get( [
				'user_email' => $email,
				'role'       => Role::VIP_SUPPORT_ROLE,
			] );
			$this->assertTrue( User::user_has_vip_support_role( $user->ID, false ) );
			$this->assertSame( [ $email ], $recipients, 'Registration attempts verification even if mail fails.' );
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertSame( [ $email, $email ], $recipients, 'Login retries the failed send.' );
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertSame( [ $email, $email ], $recipients, 'Login does not resend a delivered verification.' );
		} finally {
			remove_filter( 'pre_wp_mail', $send_mail, 10 );
		}
	}

	public function test__login__skips_membership_enumeration_for_ordinary_users(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$instance = User::init();
		$user     = $this->factory()->user->create_and_get( [ 'role' => 'subscriber' ] );
		$lookups  = [];
		$observe  = static function ( $sites, $user_id ) use ( &$lookups ) {
			$lookups[] = $user_id;
			return $sites;
		};
		Constant_Mocker::define( 'VIP_SUPPORT_USER_ALLOWED_EMAILS', [ 'allowed@automattic.com' ] );
		add_filter( 'pre_get_blogs_of_user', $observe, 10, 2 );

		try {
			$instance->action_wp_login( $user->user_login, $user );
			$this->assertNotContains( $user->ID, $lookups );
		} finally {
			remove_filter( 'pre_get_blogs_of_user', $observe, 10 );
			Constant_Mocker::undefine( 'VIP_SUPPORT_USER_ALLOWED_EMAILS' );
		}
	}

	public function test__remove__preserves_user_when_super_admin_revocation_fails(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$user_id = User::add( [
			'user_email' => 'protected-support@automattic.com',
			'user_login' => 'vip_protected_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		$user                  = get_userdata( $user_id );
		$original_capabilities = $user->caps;
		$original_super_admins = $GLOBALS['super_admins'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a configured super-admin override for this test only.
		$GLOBALS['super_admins'] = array_merge( get_super_admins(), [ $user->user_login ] );

		try {
			$result = User::remove( $user_id, 'id' );
			$this->assertWPError( $result );
			$this->assertSame( 'support-super-admin-revoke-failed', $result->get_error_code() );
			$remaining_user = get_userdata( $user_id );
			$this->assertInstanceOf( \WP_User::class, $remaining_user );
			$this->assertSame( $original_capabilities, $remaining_user->caps );
		} finally {
			if ( null === $original_super_admins ) {
				unset( $GLOBALS['super_admins'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the override after the test.
				$GLOBALS['super_admins'] = $original_super_admins;
			}
		}
	}
}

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
	/** @var int Reads of the stored administrator list issued for privilege checks during a test. */
	private $primary_admin_reads = 0;

	/** @var string[] Writes WordPress issued against the stored administrator list during a test. */
	private array $site_admin_writes = [];

	public function setUp(): void {
		parent::setUp();
		reset_phpmailer_instance();
	}

	public function tearDown(): void {
		reset_phpmailer_instance();
		parent::tearDown();
	}

	/** Record every write issued against the stored administrator list, whichever code issued it. */
	public function filter_record_site_admin_writes( $query ) {
		if ( str_starts_with( $query, 'UPDATE ' ) && str_contains( $query, 'site_admins' ) ) {
			$this->site_admin_writes[] = $query;
		}

		return $query;
	}

	/**
	 * Count primary reads made on the check path. A revocation reads the primary directly to
	 * confirm its writes; those reads are covered by the freshness tests and are not counted.
	 */
	public function filter_count_primary_admin_reads( $query ) {
		if ( ! doing_filter( 'pre_site_option_site_admins' ) ) {
			return $query;
		}

		$network_id = get_current_network_id();
		if ( str_starts_with( $query, 'SELECT meta_id, meta_value FROM ' ) && str_contains( $query, "site_id = $network_id AND meta_key = 'site_admins'" ) ) {
			++$this->primary_admin_reads;
		}

		return $query;
	}

	/** Read every stored list directly, bypassing the option API and its filters. */
	private function stored_super_admin_logins( int $network_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Inspect every stored row without consulting the option cache.
		$stored_lists = $wpdb->get_col( $wpdb->prepare(
			"SELECT meta_value FROM $wpdb->sitemeta WHERE site_id = %d AND meta_key = 'site_admins' ORDER BY meta_id",
			$network_id
		) );

		$logins = [];
		foreach ( array_map( 'maybe_unserialize', $stored_lists ) as $stored_list ) {
			$logins = array_merge( $logins, $stored_list );
		}

		return $logins;
	}

	/**
	 * Store a list directly, bypassing the option API and its filters, as a write made by another
	 * code path would be. One row when its ID is given; otherwise every stored row.
	 */
	private function store_site_admins_list( int $network_id, array $list, ?int $row_id = null ): void {
		global $wpdb;

		$row = [
			'site_id'  => $network_id,
			'meta_key' => 'site_admins',
		];
		if ( null !== $row_id ) {
			$row['meta_id'] = $row_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stand in for a write made outside the option API; the Support module reads stored rows from the primary, not from the cache.
		$this->assertSame( 1, $wpdb->update(
			$wpdb->sitemeta,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Match the stored option format.
			[ 'meta_value' => maybe_serialize( $list ) ],
			$row
		) );
	}

	/** Add a second stored list directly; the option API will not create one for an existing option. */
	private function add_duplicate_site_admins_row( int $network_id, array $list ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert a duplicate option directly.
		$this->assertSame( 1, $wpdb->insert( $wpdb->sitemeta, [
			'site_id'    => $network_id,
			'meta_key'   => 'site_admins',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Match the stored option format.
			'meta_value' => maybe_serialize( $list ),
		] ) );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Record every change WordPress announced but which is not stored, as [ login, granted ].
	 *
	 * @return callable The recorder, for remove_action().
	 */
	private function capture_super_admin_write_failures( array &$failures ): callable {
		$capture = function ( $network_id, $login, $granted ) use ( &$failures ) {
			$failures[] = [ $login, $granted ];
		};
		add_action( 'vip_support_super_admin_write_failed', $capture, 10, 3 );

		return $capture;
	}

	/** Render the notices the Support user module adds to the current admin screen. */
	private function render_admin_notices(): string {
		ob_start();
		User::init()->action_admin_notices();

		return (string) ob_get_clean();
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

	public function test__remove__revokes_super_admin_from_every_stored_row(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		$user_id = User::add( [
			'user_email' => 'duplicate-grant@automattic.com',
			'user_login' => 'vip_duplicate_grant',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		$user       = get_userdata( $user_id );
		$network_id = get_current_network_id();
		update_network_option( $network_id, 'site_admins', [ 'admin', $user->user_login ] );

		try {
			// The option API will not create a second row for an existing option.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert a duplicate option directly.
			$this->assertSame( 1, $wpdb->insert( $wpdb->sitemeta, [
				'site_id'    => $network_id,
				'meta_key'   => 'site_admins',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Match the stored option format.
				'meta_value' => maybe_serialize( [ 'other-admin', $user->user_login ] ),
			] ) );

			$failures = [];
			$capture  = $this->capture_super_admin_write_failures( $failures );

			$this->assertTrue( User::remove( $user->ID, 'id' ) );
			$this->assertFalse( get_userdata( $user->ID ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Inspect every stored row without consulting the option cache.
			$stored_lists = $wpdb->get_col( $wpdb->prepare(
				"SELECT meta_value FROM $wpdb->sitemeta WHERE site_id = %d AND meta_key = 'site_admins' ORDER BY meta_id",
				$network_id
			) );
			$this->assertSame( [ [ 'admin' ], [ 'other-admin' ] ], array_map( 'maybe_unserialize', $stored_lists ) );
			$this->assertSame( [], $failures, 'A revocation absent from every stored row is confirmed without a failure report.' );
		} finally {
			remove_action( 'vip_support_super_admin_write_failed', $capture );
			wp_cache_delete( "$network_id:site_admins", 'site-options' );
		}
	}

	public function test__remove__does_not_authorize_from_stale_positive_cache(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$user_id = User::add( [
			'user_email' => 'cached-grant@automattic.com',
			'user_login' => 'vip_cached_grant',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		$user       = get_userdata( $user_id );
		$network_id = get_current_network_id();
		$cache_key  = "$network_id:site_admins";
		update_network_option( $network_id, 'site_admins', [ $user->user_login ] );

		try {
			$this->assertSame( [ $user->user_login ], wp_cache_get( $cache_key, 'site-options' ) );
			$this->assertTrue( User::remove( $user->ID, 'id' ) );
			$this->assertSame( [ $user->user_login ], wp_cache_get( $cache_key, 'site-options' ) );
			$this->assertSame( [], get_super_admins() );
		} finally {
			wp_cache_delete( $cache_key, 'site-options' );
		}
	}

	public function test__remove__keeps_missing_admin_option_insertable(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$user_id = User::add( [
			'user_email' => 'missing-grant@automattic.com',
			'user_login' => 'vip_missing_grant',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		$network_id = get_current_network_id();
		$cache_key  = "$network_id:site_admins";
		delete_network_option( $network_id, 'site_admins' );
		wp_cache_set( "$network_id:notoptions", [ 'unrelated_missing_option' => true ], 'site-options' );

		try {
			$this->assertTrue( User::remove( $user_id, 'id' ) );
			$this->assertFalse( wp_cache_get( $cache_key, 'site-options' ) );
			$this->assertSame( [ 'admin' ], get_super_admins() );
			$this->assertFalse( wp_cache_get( $cache_key, 'site-options' ) );
			$this->assertSame( [ 'unrelated_missing_option' => true ], wp_cache_get( "$network_id:notoptions", 'site-options' ) );
			wp_cache_set( $cache_key, [ 'vip_missing_grant' ], 'site-options' );
			$this->assertFalse( get_network_option( $network_id, 'site_admins' ) );
			$this->assertSame( [ 'unrelated_missing_option' => true ], wp_cache_get( "$network_id:notoptions", 'site-options' ) );
			wp_cache_delete( $cache_key, 'site-options' );
			$this->assertTrue( update_network_option( $network_id, 'site_admins', [ 'admin', 'new-admin' ] ) );
			wp_cache_set( "$network_id:notoptions", [ 'site_admins' => true ], 'site-options' );
			$this->assertSame( [ 'admin', 'new-admin' ], get_network_option( $network_id, 'site_admins' ) );
		} finally {
			wp_cache_delete( $cache_key, 'site-options' );
			wp_cache_delete( "$network_id:notoptions", 'site-options' );
		}
	}

	/** @dataProvider data_primary_admin_read_recovery */
	public function test_failed_primary_admin_read_vetoes_an_update_even_after_recovery( bool $has_stored_admins ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$network_id = $this->factory()->network->create();
		delete_network_option( $network_id, 'site_admins' );
		if ( $has_stored_admins ) {
			$this->assertTrue( update_network_option( $network_id, 'site_admins', [ 'existing-admin' ] ) );
		}

		// Simulate an invalid primary result for the read that supplies the update's starting list.
		$invalid_read = static function ( $query ) use ( $network_id ) {
			if ( str_starts_with( $query, 'SELECT meta_id, meta_value FROM ' ) && str_contains( $query, "site_id = $network_id AND meta_key = 'site_admins'" ) ) {
				return 'SELECT NULL AS meta_id, NULL AS meta_value';
			}

			return $query;
		};
		add_filter( 'query', $invalid_read );
		try {
			$admins = get_network_option( $network_id, 'site_admins', [ 'admin' ] );
			$this->assertSame( [], $admins );
		} finally {
			remove_filter( 'query', $invalid_read );
		}

		$admins[] = 'new-admin';
		$this->assertFalse( update_network_option( $network_id, 'site_admins', $admins ) );
		$expected = $has_stored_admins ? [ 'existing-admin' ] : false;
		$this->assertSame( $expected, get_network_option( $network_id, 'site_admins' ) );
	}

	public function data_primary_admin_read_recovery(): iterable {
		yield 'stored option remains unchanged' => [ true ];
		yield 'missing option is not inserted' => [ false ];
	}

	public function test_primary_site_admin_read_preserves_the_stored_option_filter(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'stored-admin' ] );
		$filter = static function ( array $admins ): array {
			return array_merge( $admins, [ 'filtered-admin' ] );
		};
		add_filter( 'site_option_site_admins', $filter, -1 );
		try {
			$this->assertSame( [ 'stored-admin', 'filtered-admin' ], get_super_admins() );
		} finally {
			remove_filter( 'site_option_site_admins', $filter, -1 );
		}
	}

	public function test_primary_site_admin_read_preserves_the_missing_option_filter(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		delete_site_option( 'site_admins' );
		$filter = static function ( array $admins ): array {
			return array_merge( $admins, [ 'filtered-default-admin' ] );
		};
		add_filter( 'default_site_option_site_admins', $filter );
		try {
			$this->assertSame( [ 'admin', 'filtered-default-admin' ], get_super_admins() );
		} finally {
			remove_filter( 'default_site_option_site_admins', $filter );
		}
	}

	public function test_primary_site_admin_read_preserves_an_earlier_override(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'stored-admin' ] );
		$override = static function () {
			return [ 'filtered-admin' ];
		};
		add_filter( 'pre_site_option_site_admins', $override, 5 );
		try {
			$this->assertSame( [ 'filtered-admin' ], get_super_admins() );
		} finally {
			remove_filter( 'pre_site_option_site_admins', $override, 5 );
		}
	}

	/**
	 * @dataProvider data_primary_site_admin_read_routing
	 */
	public function test_primary_site_admin_read_restores_database_routing( $routing ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;
		$network_id  = get_current_network_id();
		$original_db = $wpdb;
		// Model only the routing boundary; the ordinary test database has no replica.
		$routed_db = new class( $original_db, $routing ) {
			public $srtm;
			public $sitemeta;
			public $last_error = '';

			public function __construct( private \wpdb $db, $routing ) {
				$this->sitemeta = $db->sitemeta;
				$this->srtm     = $routing;
			}

			public function send_reads_to_masters(): void {
				$this->srtm = true;
			}

			public function prepare( ...$args ): string {
				return $this->db->prepare( ...$args );
			}

			public function get_results( $query ): array {
				$admins = true === $this->srtm ? [ 'primary-admin' ] : [ 'replica-admin' ];
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This is a synthetic database result, not a query.
				return [ (object) [ 'meta_value' => maybe_serialize( $admins ) ] ];
			}
		};

		$wpdb = $routed_db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the database routing boundary for this test.
		try {
			$this->assertSame( [ 'primary-admin' ], get_network_option( $network_id, 'site_admins' ) );
			$this->assertSame( $routing, $routed_db->srtm );
		} finally {
			$wpdb = $original_db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database after the test.
		}
	}

	public function data_primary_site_admin_read_routing(): iterable {
		return [
			'all reads already use primary'    => [ true ],
			'only selected tables use primary' => [ [ 'wp_users' => true ] ],
		];
	}

	public function test_lockout_still_overrides_the_primary_site_admin_read(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'stored-admin' ] );
		$this->assertSame( [ 'stored-admin' ], get_super_admins() );

		$previous_user = get_current_user_id();
		wp_set_current_user( $this->factory()->user->create( [ 'user_email' => 'locked@example.org' ] ) );
		Constant_Mocker::define( 'VIP_LOCKOUT_STATE', \Automattic\VIP\Security\Lockout::ACCOUNT_STATUS_LOCK );
		$lockout = new \Automattic\VIP\Security\Lockout();
		try {
			$this->assertSame( [], get_super_admins() );
		} finally {
			remove_action( 'admin_notices', [ $lockout, 'add_admin_notice' ], 1 );
			remove_action( 'user_admin_notices', [ $lockout, 'add_admin_notice' ], 1 );
			remove_filter( 'user_has_cap', [ $lockout, 'filter_user_has_cap' ], PHP_INT_MAX );
			remove_filter( 'pre_site_option_site_admins', [ $lockout, 'filter_site_admin_option' ], PHP_INT_MAX );
			remove_filter( 'pre_update_site_option_site_admins', [ $lockout, 'filter_prevent_site_admin_option_updates' ], PHP_INT_MAX );
			wp_set_current_user( $previous_user );
		}
	}

	public function test__remove__rejects_reentrant_revocation_from_the_revoke_hook(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$first_id  = User::add( [
			'user_email' => 'first-revocation@automattic.com',
			'user_login' => 'vip_first_revocation',
			'user_pass'  => 'password',
		] );
		$second_id = User::add( [
			'user_email' => 'second-revocation@automattic.com',
			'user_login' => 'vip_second_revocation',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $first_id );
		$this->assertIsInt( $second_id );

		$network_id = get_current_network_id();
		$cache_key  = "$network_id:site_admins";
		update_network_option( $network_id, 'site_admins', [ 'vip_first_revocation', 'vip_second_revocation' ] );

		$overlap       = null;
		$revoke_second = static function ( $user_id ) use ( $first_id, $second_id, &$overlap ) {
			if ( $user_id === $first_id ) {
				$overlap = User::remove( $second_id, 'id' );
			}
		};
		add_action( 'revoke_super_admin', $revoke_second );

		try {
			$this->assertTrue( User::remove( $first_id, 'id' ) );
			$this->assertWPError( $overlap );
			$this->assertSame( 'support-super-admin-revoke-failed', $overlap->get_error_code() );
			$this->assertInstanceOf( \WP_User::class, get_userdata( $second_id ) );
			$this->assertSame( [ 'vip_second_revocation' ], array_values( get_super_admins() ) );

			$this->assertTrue( User::remove( $second_id, 'id' ) );
			$this->assertSame( [], get_super_admins() );
		} finally {
			remove_action( 'revoke_super_admin', $revoke_second );
			wp_cache_delete( $cache_key, 'site-options' );
		}
	}

	public function test__remove__does_not_write_after_losing_the_revocation_lock(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;
		$user_id = User::add( [
			'user_email' => 'lost-lock@automattic.com',
			'user_login' => 'vip_lost_lock',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		update_site_option( 'site_admins', [ 'vip_lost_lock', 'other-admin' ] );

		$release_lock = static function () use ( $wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulate loss of the writer session's advisory lock before the write.
			$wpdb->get_var( 'SELECT RELEASE_ALL_LOCKS()' );
		};
		add_action( 'revoke_super_admin', $release_lock );
		try {
			$result = User::remove( $user_id, 'id' );
			$this->assertWPError( $result );
			$this->assertSame( 'support-super-admin-revoke-failed', $result->get_error_code() );
			$this->assertInstanceOf( \WP_User::class, get_userdata( $user_id ) );
			$this->assertSame( [ 'vip_lost_lock', 'other-admin' ], get_super_admins() );
		} finally {
			remove_action( 'revoke_super_admin', $release_lock );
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

	public function test_repeated_admin_checks_reuse_the_validated_list_until_a_revocation(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$support_id = User::add( [
			'user_email' => 'snapshot-support@automattic.com',
			'user_login' => 'vip_snapshot_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );

		$user_ids = [ $support_id ];
		for ( $i = 0; $i < 3; $i++ ) {
			$user_ids[] = $this->factory()->user->create( [ 'role' => '' ] );
		}

		add_filter( 'query', [ $this, 'filter_count_primary_admin_reads' ] );
		try {
			foreach ( $user_ids as $user_id ) {
				$this->assertSame( $support_id === $user_id, is_super_admin( $user_id ), 'Each user is checked against the stored list.' );
				is_super_admin( $user_id );
			}
			$this->assertSame( 1, $this->primary_admin_reads, 'Repeated checks read the primary once per network.' );

			$this->assertTrue( User::remove( $support_id, 'id' ) );

			$this->assertNotContains( 'vip_snapshot_support', get_super_admins(), 'A check after the revocation does not get the list validated before it.' );
			$this->assertNotContains( 'vip_snapshot_support', $this->stored_super_admin_logins( get_current_network_id() ) );
			$this->assertSame( 2, $this->primary_admin_reads, 'The revocation discards the validated list, so the next check reads the primary once more.' );

			get_super_admins();
			$this->assertSame( 2, $this->primary_admin_reads, 'The revalidated list is reused until the list changes again.' );
		} finally {
			remove_filter( 'query', [ $this, 'filter_count_primary_admin_reads' ] );
		}
	}

	public function test_administrator_list_changes_refresh_the_validated_list(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$new_admin = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'fresh-list@example.test',
			]
		);

		delete_site_option( 'site_admins' );
		$this->assertSame( [ 'admin' ], get_super_admins() );

		$this->assertTrue( grant_super_admin( $new_admin->ID ) );
		$this->assertSame( [ 'admin', $new_admin->user_login ], get_super_admins(), 'An inserted list replaces the validated one.' );

		$this->assertTrue( revoke_super_admin( $new_admin->ID ) );
		$this->assertSame( [ 'admin' ], get_super_admins(), 'An updated list replaces the validated one.' );

		update_site_option( 'site_admins', [ 'admin', 'kept-admin' ] );
		$this->assertSame( [ 'admin', 'kept-admin' ], get_super_admins() );

		delete_site_option( 'site_admins' );
		$this->assertSame( [ 'admin' ], get_super_admins(), 'A deleted list is not served from the validated one.' );
	}

	public function test__remove__stale_administrator_copy_cannot_restore_the_revoked_login(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'stale-copy@automattic.com',
			'user_login' => 'vip_stale_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );

		// An unrelated administrator update starts from the list it read before the removal.
		$stale_copy = get_super_admins();
		$this->assertContains( 'vip_stale_support', $stale_copy );

		$this->assertTrue( User::remove( $support_id, 'id' ) );

		$stale_copy[] = 'unrelated-admin';
		$this->assertTrue( update_site_option( 'site_admins', $stale_copy ) );

		$this->assertContains( 'unrelated-admin', get_super_admins(), 'The unrelated administrator change is retained.' );
		$this->assertSame( [ 'admin', 'unrelated-admin' ], $this->stored_super_admin_logins( get_current_network_id() ), 'The removed login stays absent from storage.' );
	}

	public function test__remove__a_revocation_cannot_interleave_with_a_whole_list_write(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'racing-revocation@automattic.com',
			'user_login' => 'vip_racing_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );
		$network_id = get_current_network_id();

		// An unrelated administrator update starts from the list it read before the removal.
		$stale_copy = get_super_admins();
		$this->assertContains( 'vip_racing_support', $stale_copy );
		$stale_copy[] = 'unrelated-admin';

		// Another request confirms the removal after WordPress has validated the copy and just before it writes.
		$interleaved    = null;
		$injecting      = false;
		$inject_removal = static function ( $query ) use ( $wpdb, $support_id, &$interleaved, &$injecting ) {
			if ( $injecting || null !== $interleaved ) {
				return $query;
			}

			$is_core_write = str_starts_with( $query, "UPDATE `$wpdb->sitemeta` SET `meta_value`" )
				&& str_contains( $query, "`meta_key` = 'site_admins'" );
			if ( ! $is_core_write ) {
				return $query;
			}

			$injecting   = true;
			$interleaved = User::remove( $support_id, 'id' );
			$injecting   = false;

			return $query;
		};
		add_filter( 'query', $inject_removal );

		try {
			$this->assertTrue( update_site_option( 'site_admins', $stale_copy ) );
		} finally {
			remove_filter( 'query', $inject_removal );
		}

		$this->assertWPError( $interleaved, 'The removal is refused while the write is pending instead of confirming a revocation it would undo.' );
		$this->assertSame( 'support-super-admin-revoke-failed', $interleaved->get_error_code() );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $support_id ), 'An unconfirmed removal keeps the account.' );
		$this->assertSame( [ 'admin', 'vip_racing_support', 'unrelated-admin' ], $this->stored_super_admin_logins( $network_id ) );

		// The write has ended, so the retried removal is confirmed and leaves the unrelated change in place.
		$this->assertTrue( User::remove( $support_id, 'id' ), 'The lock ended with the write.' );
		$this->assertSame( [ 'admin', 'unrelated-admin' ], $this->stored_super_admin_logins( $network_id ) );
	}

	public function test_a_whole_list_write_waits_for_a_revocation_held_by_another_request(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'admin', 'other-admin' ] );
		$network_id = get_current_network_id();

		// A second database session stands in for the request whose revocation holds the lock.
		$other_request = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name     = ( new \ReflectionMethod( User::class, 'super_admin_lock_name' ) )->invoke( null, $network_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Hold the lock from a session that is not this one.
		$this->assertSame( '1', (string) $other_request->get_var( $other_request->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) );

		$updated = [ 'admin', 'other-admin', 'unrelated-admin' ];
		try {
			$this->assertFalse( update_site_option( 'site_admins', $updated ), 'The change is dropped rather than written beside the revocation.' );
			$this->assertSame( [ 'admin', 'other-admin' ], $this->stored_super_admin_logins( $network_id ), 'Nothing was written while the other request held the lock.' );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the lock held on behalf of the other request.
			$other_request->query( $other_request->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			$other_request->close();
		}

		$this->assertTrue( update_site_option( 'site_admins', $updated ), 'The change succeeds once the revocation is over.' );
		$this->assertSame( $updated, $this->stored_super_admin_logins( $network_id ) );
	}

	public function test_a_whole_list_write_with_nothing_to_persist_does_not_keep_the_lock(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'unchanged-list@automattic.com',
			'user_login' => 'vip_unchanged_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );
		$network_id = get_current_network_id();

		// This request's validated copy still holds a login that another request has already removed.
		$this->assertSame( [ 'admin', 'vip_unchanged_support' ], get_super_admins() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulate the stored write of a revocation in another request.
		$wpdb->update(
			$wpdb->sitemeta,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Match the stored option format.
			[ 'meta_value' => maybe_serialize( [ 'admin' ] ) ],
			[
				'site_id'  => $network_id,
				'meta_key' => 'site_admins',
			]
		);

		// WordPress finds the stored value already identical and fires no post-write action.
		add_filter( 'query', array( $this, 'filter_record_site_admin_writes' ) );
		$this->assertFalse( update_site_option( 'site_admins', [ 'admin' ] ) );
		remove_filter( 'query', array( $this, 'filter_record_site_admin_writes' ) );

		// The stale copy was never written: the write would have restored the removed login.
		$this->assertSame( array(), $this->site_admin_writes, 'The stale copy was never written back over the stored list.' );
		$this->assertSame( [ 'admin' ], get_super_admins(), 'WordPress reports the list as it is stored, not as it was cached.' );

		// The hold ended with the decision not to write, so a removal in this same request can take the lock.
		$this->assertTrue( User::remove( $support_id, 'id' ) );
		$this->assertSame( [ 'admin' ], $this->stored_super_admin_logins( $network_id ) );
	}

	public function test_a_whole_list_write_matching_no_stored_row_does_not_keep_the_lock(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'orphaned-list@automattic.com',
			'user_login' => 'vip_orphaned_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );
		$network_id = get_current_network_id();

		// This request's copy still reports a list that another request has since removed entirely.
		$this->assertSame( [ 'admin', 'vip_orphaned_support' ], get_super_admins() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulate another request deleting the stored list.
		$wpdb->delete(
			$wpdb->sitemeta,
			[
				'site_id'  => $network_id,
				'meta_key' => 'site_admins',
			]
		);

		// WordPress updates no row, reports the failure, and fires no post-write action.
		$this->assertFalse( update_site_option( 'site_admins', [ 'admin', 'unrelated-admin' ] ) );

		// The hold ended with the failed write, so a removal in this same request can take the lock.
		$this->assertTrue( User::remove( $support_id, 'id' ) );
	}

	public function test_a_whole_list_write_whose_fresh_primary_read_fails_writes_nothing_and_keeps_no_lock(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'unreadable-list@automattic.com',
			'user_login' => 'vip_unreadable_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );
		$network_id = get_current_network_id();

		// This request's validated copy is sound; the fresh read that guards the write finds no valid row.
		$this->assertSame( [ 'admin', 'vip_unreadable_support' ], get_super_admins() );

		$primary_reads   = 0;
		$fail_fresh_read = static function ( $query ) use ( $network_id, &$primary_reads ) {
			$is_primary_read = str_starts_with( $query, 'SELECT meta_id, meta_value FROM ' )
				&& str_contains( $query, "site_id = $network_id AND meta_key = 'site_admins'" );
			if ( ! $is_primary_read ) {
				return $query;
			}

			++$primary_reads;
			return 'SELECT NULL AS meta_id, NULL AS meta_value';
		};
		add_filter( 'query', $fail_fresh_read );
		add_filter( 'query', array( $this, 'filter_record_site_admin_writes' ) );
		try {
			$this->assertFalse( update_site_option( 'site_admins', [ 'admin', 'new-admin' ] ), 'WordPress reports no change for a write it could not validate.' );
		} finally {
			remove_filter( 'query', array( $this, 'filter_record_site_admin_writes' ) );
			remove_filter( 'query', $fail_fresh_read );
		}

		// The validated copy is reused by the read that supplies the old value, so the only primary read is the guard's.
		$this->assertSame( 1, $primary_reads, 'The write was validated by a fresh primary read.' );
		$this->assertSame( array(), $this->site_admin_writes, 'An unvalidated list was never written.' );
		$this->assertSame( [ 'admin', 'vip_unreadable_support' ], $this->stored_super_admin_logins( $network_id ), 'The stored list is unchanged.' );

		// The hold ended with the failed read, so another request can take the lock at once.
		$other_request = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name     = ( new \ReflectionMethod( User::class, 'super_admin_lock_name' ) )->invoke( null, $network_id );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Probe the lock from a session that is not this one.
			$this->assertSame( '1', (string) $other_request->get_var( $other_request->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the lock taken on behalf of the other request.
			$other_request->query( $other_request->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			$other_request->close();
		}
	}

	public function test__remove__a_grant_after_revocation_still_stores_the_login(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'admin' ] );
		$user_data = [
			'user_email' => 'regranted@automattic.com',
			'user_login' => 'vip_regranted_support',
			'user_pass'  => 'password',
		];
		$first_id  = User::add( $user_data );
		$this->assertIsInt( $first_id );
		$this->assertTrue( User::remove( $first_id, 'id' ) );

		// Adding the same login again grants through WordPress in the same request.
		$second_id = User::add( $user_data );
		$this->assertIsInt( $second_id );

		$this->assertTrue( is_super_admin( $second_id ), 'A grant made after the removal is honored.' );
		$this->assertSame( [ 'admin', 'vip_regranted_support' ], $this->stored_super_admin_logins( get_current_network_id() ) );
	}

	public function test_an_earlier_grant_does_not_authorize_restoring_a_login_revoked_later(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'admin' ] );
		$admin = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'short-lived@example.test',
			]
		);

		$this->assertTrue( grant_super_admin( $admin->ID ) );
		$stale_copy = get_super_admins();
		$this->assertContains( $admin->user_login, $stale_copy );

		$this->assertTrue( revoke_super_admin( $admin->ID ) );
		update_site_option( 'site_admins', $stale_copy );

		$this->assertNotContains( $admin->user_login, get_super_admins(), 'The revocation outlasts the earlier grant.' );
		$this->assertNotContains( $admin->user_login, $this->stored_super_admin_logins( get_current_network_id() ) );
		$this->assertFalse( is_super_admin( $admin->ID ) );
	}

	public function test__remove__a_confirmed_retry_without_a_change_still_ends_an_earlier_grant(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'retried-removal@automattic.com',
			'user_login' => 'vip_retried_support',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );
		$network_id = get_current_network_id();

		$stale_copy = get_super_admins();
		$this->assertContains( 'vip_retried_support', $stale_copy );

		// An earlier attempt already removed the login from storage without firing any action.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulate the partial write of an unconfirmed attempt.
		$wpdb->update(
			$wpdb->sitemeta,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Match the stored option format.
			[ 'meta_value' => maybe_serialize( [ 'admin' ] ) ],
			[
				'site_id'  => $network_id,
				'meta_key' => 'site_admins',
			]
		);

		// WordPress asked to grant the login again, but that write did not complete, so the
		// exemption is still pending when the retry confirms the login is absent.
		do_action( 'grant_super_admin', $support_id );

		$this->assertTrue( User::remove( $support_id, 'id' ), 'The retry confirms the login is absent.' );

		update_site_option( 'site_admins', $stale_copy );

		$this->assertNotContains( 'vip_retried_support', get_super_admins(), 'The confirmed removal outlasts the pending grant.' );
		$this->assertNotContains( 'vip_retried_support', $this->stored_super_admin_logins( $network_id ) );
	}

	public function test__remove__revokes_from_the_stored_lists_not_the_validated_list(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		update_site_option( 'site_admins', [ 'admin' ] );
		$support_id = User::add( [
			'user_email' => 'fresh-revocation@automattic.com',
			'user_login' => 'vip_fresh_revoke',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );
		$network_id = get_current_network_id();

		$this->assertSame( [ 'admin', 'vip_fresh_revoke' ], get_super_admins() );

		// Another request adds an administrator without touching this request's validated list.
		$stored_list = [ 'admin', 'other-admin', 'vip_fresh_revoke' ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulate a concurrent write that bypasses the option API.
		$wpdb->update(
			$wpdb->sitemeta,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Match the stored option format.
			[ 'meta_value' => maybe_serialize( $stored_list ) ],
			[
				'site_id'  => $network_id,
				'meta_key' => 'site_admins',
			]
		);
		wp_cache_delete( "$network_id:site_admins", 'site-options' );

		$this->assertTrue( User::remove( $support_id, 'id' ) );

		$this->assertSame( [ 'admin', 'other-admin' ], $this->stored_super_admin_logins( $network_id ), 'The revocation reads the stored lists and keeps the concurrent change.' );
		$this->assertNotContains( 'vip_fresh_revoke', get_super_admins() );
	}

	public function test__remove__preserves_the_network_admin_grant_whatever_the_email_case(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$support_id = User::add( [
			'user_email' => 'mixed-case@automattic.com',
			'user_login' => 'vip_mixed_case',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $support_id );

		// WordPress compared the addresses case-insensitively until 6.9; the stored address may
		// be cased differently from the Support user's.
		$mixed_case_email = static function () {
			return 'Mixed-Case@Automattic.com';
		};
		add_filter( 'pre_site_option_admin_email', $mixed_case_email );

		try {
			$removed = User::remove( $support_id, 'id' );
		} finally {
			remove_filter( 'pre_site_option_admin_email', $mixed_case_email );
		}

		$this->assertWPError( $removed, 'The protected grant is not revoked.' );
		$this->assertSame( 'support-super-admin-revoke-failed', $removed->get_error_code() );
		$this->assertContains( 'vip_mixed_case', $this->stored_super_admin_logins( get_current_network_id() ) );
		$this->assertNotFalse( get_userdata( $support_id ), 'The account is kept when its revocation is refused.' );
	}

	public function requested_change_provider(): array {
		return [
			'a grant'      => [ true ],
			'a revocation' => [ false ],
		];
	}

	/**
	 * WP-CLI `super-admin add` writes a copy of the list it read before the grant was requested,
	 * and any caller may hold a copy read earlier. The write therefore changes only the requested
	 * login in the list as it is stored, keeping every administrator added since the copy was made.
	 *
	 * @dataProvider requested_change_provider
	 */
	public function test_a_whole_list_write_changes_only_the_requested_login_in_the_stored_list( bool $grant ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$network_id = get_current_network_id();
		$user       = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'copied-list@example.test',
			]
		);

		update_site_option( 'site_admins', [ 'admin' ] );
		if ( ! $grant ) {
			$this->assertTrue( grant_super_admin( $user->ID ) );
		}

		// The caller's copy, read before the change was requested.
		$copied_list = get_site_option( 'site_admins' );
		if ( $grant ) {
			do_action( 'grant_super_admin', $user->ID );
		} else {
			do_action( 'revoke_super_admin', $user->ID );
		}

		// Another administrator is stored while the caller holds its copy.
		$this->store_site_admins_list(
			$network_id,
			$grant ? [ 'admin', 'unrelated-admin' ] : [ 'admin', $user->user_login, 'unrelated-admin' ]
		);

		if ( $grant ) {
			$this->assertNotFalse( update_site_option( 'site_admins', array_merge( $copied_list, [ $user->user_login ] ) ) );
			do_action( 'granted_super_admin', $user->ID );
		} else {
			$this->assertNotFalse( update_site_option( 'site_admins', array_values( array_diff( $copied_list, [ $user->user_login ] ) ) ) );
			do_action( 'revoked_super_admin', $user->ID );
		}

		$this->assertSame( $grant, is_super_admin( $user->ID ) );
		$this->assertSame(
			$grant ? [ 'admin', 'unrelated-admin', $user->user_login ] : [ 'admin', 'unrelated-admin' ],
			get_super_admins(),
			'The write changes the requested login in the stored list instead of replacing the list with the caller’s copy.'
		);
	}

	public function test_a_grant_does_not_make_a_login_held_only_by_a_later_duplicate_row_effective(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$network_id = get_current_network_id();
		$user       = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'duplicate-rows-grant@example.test',
			]
		);

		update_site_option( 'site_admins', [ 'admin', 'second-admin' ] );
		$this->add_duplicate_site_admins_row( $network_id, [ 'admin', 'later-row-only' ] );

		$copied_list = get_site_option( 'site_admins' );
		$this->assertSame( [ 'admin', 'second-admin' ], $copied_list, 'Only the first stored row is effective.' );

		do_action( 'grant_super_admin', $user->ID );
		$this->assertNotFalse( update_site_option( 'site_admins', array_merge( $copied_list, [ $user->user_login ] ) ) );
		do_action( 'granted_super_admin', $user->ID );

		$this->assertTrue( is_super_admin( $user->ID ) );
		$this->assertSame(
			[ 'admin', 'second-admin', $user->user_login ],
			get_super_admins(),
			'The grant is added to the effective list; a login held only by a later row is not promoted.'
		);
	}

	public function test_a_grant_held_only_by_a_later_duplicate_row_is_reported_unconfirmed(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$network_id = get_current_network_id();
		$user       = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'later-row-grant@example.test',
			]
		);

		update_site_option( 'site_admins', [ 'admin' ] );
		$later_row = $this->add_duplicate_site_admins_row( $network_id, [ 'admin' ] );

		$failures = [];
		$capture  = $this->capture_super_admin_write_failures( $failures );

		// Only the later row receives the login, which does not make the user a super admin.
		do_action( 'grant_super_admin', $user->ID );
		$this->store_site_admins_list( $network_id, [ 'admin', $user->user_login ], $later_row );
		do_action( 'granted_super_admin', $user->ID );

		remove_action( 'vip_support_super_admin_write_failed', $capture );

		$this->assertFalse( is_super_admin( $user->ID ) );
		$this->assertSame( [ [ $user->user_login, true ] ], $failures, 'A grant is confirmed by effective membership, not by any stored row.' );
	}

	public function test_a_revocation_left_in_a_later_duplicate_row_is_reported_unconfirmed(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		global $wpdb;

		$network_id = get_current_network_id();
		$user       = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'later-row-revocation@example.test',
			]
		);

		update_site_option( 'site_admins', [ 'admin', $user->user_login ] );
		$this->add_duplicate_site_admins_row( $network_id, [ 'admin', 'other-admin', $user->user_login ] );

		$failures = [];
		$capture  = $this->capture_super_admin_write_failures( $failures );

		// Only the effective row loses the login.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Locate the effective row, the first one stored.
		$effective_row = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(meta_id) FROM $wpdb->sitemeta WHERE site_id = %d AND meta_key = 'site_admins'",
			$network_id
		) );
		do_action( 'revoke_super_admin', $user->ID );
		$this->store_site_admins_list( $network_id, [ 'admin' ], $effective_row );
		do_action( 'revoked_super_admin', $user->ID );

		remove_action( 'vip_support_super_admin_write_failed', $capture );

		$this->assertSame( [ [ $user->user_login, false ] ], $failures, 'A revocation is confirmed only once the login is absent from every stored row.' );
	}

	public function test_a_grant_during_a_support_removal_is_refused_and_reported(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$user_id = User::add( [
			'user_email' => 'removal-race@automattic.com',
			'user_login' => 'vip_removal_race',
			'user_pass'  => 'password',
		] );
		$this->assertIsInt( $user_id );
		$user = get_userdata( $user_id );
		$this->assertTrue( is_super_admin( $user_id ) );

		$failures = [];
		$capture  = $this->capture_super_admin_write_failures( $failures );

		// Attempted once the Support login has been revoked, but before its account is deleted.
		$was_super_admin_during_removal = null;
		$attempt_grant                  = function ( $deleted_id ) use ( $user_id, &$was_super_admin_during_removal ) {
			if ( (int) $deleted_id !== $user_id ) {
				return;
			}

			grant_super_admin( $user_id );
			$was_super_admin_during_removal = is_super_admin( $user_id );
		};
		add_action( 'wpmu_delete_user', $attempt_grant );

		try {
			$this->assertTrue( User::remove( $user_id, 'id' ) );
		} finally {
			remove_action( 'wpmu_delete_user', $attempt_grant );
			remove_action( 'vip_support_super_admin_write_failed', $capture );
		}

		$this->assertFalse( get_userdata( $user_id ), 'The Support account is deleted.' );
		$this->assertFalse( $was_super_admin_during_removal, 'A grant requested during the removal is refused.' );
		$this->assertNotContains( $user->user_login, get_super_admins(), 'The removed login does not outlive the Support account.' );
		$this->assertSame( [ [ $user->user_login, true ] ], $failures, 'The refused grant is reported to whoever asked for it.' );
	}

	public function test_an_unconfirmed_change_is_shown_once_to_the_administrator_who_asked_for_it(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		$administrator_id = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		$user             = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'unconfirmed-notice@example.test',
			]
		);

		update_site_option( 'site_admins', [ 'admin' ] );

		wp_set_current_user( $administrator_id );
		set_current_screen( 'dashboard' );

		// Announced by WordPress although its write never went ahead.
		do_action( 'grant_super_admin', $user->ID );
		do_action( 'granted_super_admin', $user->ID );

		$first_screen  = $this->render_admin_notices();
		$second_screen = $this->render_admin_notices();

		$this->assertStringContainsString( 'class="notice is-dismissible error"', $first_screen );
		$this->assertStringContainsString( $user->user_login, $first_screen );
		$this->assertStringContainsString( 'could not be saved', $first_screen );
		$this->assertSame( '', $second_screen, 'The notice is shown once, and is then forgotten.' );
	}

	public function test_a_reported_change_that_cannot_be_made_is_surfaced(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only valid for multisite' );
		}

		update_site_option( 'site_admins', [ 'admin' ] );
		$network_id   = get_current_network_id();
		$revoked_user = $this->factory()->user->create_and_get(
			[
				'role'       => '',
				'user_email' => 'unconfirmed-revocation@example.test',
			]
		);
		$this->assertTrue( grant_super_admin( $revoked_user->ID ) );

		$other_request = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name     = ( new \ReflectionMethod( User::class, 'super_admin_lock_name' ) )->invoke( null, $network_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Hold the lock from a session that is not this one.
		$this->assertSame( '1', (string) $other_request->get_var( $other_request->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) );

		$failures = [];
		$capture  = function ( $reported_network_id, $login, $granted, $error ) use ( &$failures ) {
			$failures[] = [ $reported_network_id, $login, $granted, $error ];
		};
		add_action( 'vip_support_super_admin_write_failed', $capture, 10, 4 );

		try {
			$this->assertTrue( revoke_super_admin( $revoked_user->ID ), 'WordPress reports the revocation without checking its write.' );

			$this->assertSame( [ 'admin', $revoked_user->user_login ], $this->stored_super_admin_logins( $network_id ), 'The revocation is not stored while the other request holds the lock.' );
			$this->assertCount( 1, $failures, 'A reported change that is not stored is surfaced.' );

			list( $reported_network_id, $login, $granted, $error ) = $failures[0];
			$this->assertSame( $network_id, $reported_network_id );
			$this->assertSame( $revoked_user->user_login, $login );
			$this->assertFalse( $granted );
			$this->assertWPError( $error );
			$this->assertSame( 'support-super-admin-write-unconfirmed', $error->get_error_code() );
		} finally {
			remove_action( 'vip_support_super_admin_write_failed', $capture );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the lock held on behalf of the other request.
			$other_request->query( $other_request->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			$other_request->close();
		}

		$this->assertTrue( revoke_super_admin( $revoked_user->ID ), 'A later attempt succeeds once the lock is free.' );
		$this->assertSame( [ 'admin' ], $this->stored_super_admin_logins( $network_id ) );
	}
}

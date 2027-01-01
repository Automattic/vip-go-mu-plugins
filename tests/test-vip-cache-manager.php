<?php

use Automattic\Test\Utils\Captures_Errors;

use function Automattic\Test\Utils\block_http_requests;
use function Automattic\Test\Utils\get_class_method_as_public;
use function Automattic\Test\Utils\get_class_property_as_public;

require_once __DIR__ . '/fixtures/class-cache-manager-input-stream.php';

class VIP_Go_Cache_Manager_Test extends WP_UnitTestCase {
	use Captures_Errors;

	/** @var WPCOM_VIP_Cache_Manager */
	public $cache_manager;

	public function setUp(): void {
		parent::setUp();

		$this->cache_manager = WPCOM_VIP_Cache_Manager::instance();
		$this->cache_manager->init();
		$this->cache_manager->clear_queued_purge_urls();
		$this->reset_cache_manager_state();

		// The page-cache AJAX handler reports its outcome with a stats pixel request.
		block_http_requests();
	}

	public function tearDown(): void {
		$this->reset_cache_manager_state();
		parent::tearDown();
	}

	/**
	 * Call the private WPCOM_VIP_Cache_Manager::current_user_can_purge_cache().
	 *
	 * @param string ...$scope Optional purge scope; omitted to use the method's default.
	 */
	private function can_purge( string ...$scope ): bool {
		return get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'current_user_can_purge_cache' )->invoke( $this->cache_manager, ...$scope );
	}

	public function get_data_for_valid_queue_purge_url_test() {
		return [
			// 1: input URL
			// 2: array of expected purge_urls list

			'normal_url'                     => [
				'http://example.com/path/to/files',
				[ 'http://example.com/path/to/files' ],
			],

			'strip_querystring'              => [
				'https://example.com/path/to/file?query',
				[ 'https://example.com/path/to/file' ],
			],

			'strip_fragment'                 => [
				'https://example.com/post#fragment',
				[ 'https://example.com/post' ],
			],

			'strip_querystring_and_fragment' => [
				'https://example.com/post?query#fragment',
				[ 'https://example.com/post' ],
			],
		];
	}

	public function get_data_for_invalid_queue_purge_url_test() {
		return [
			'invalid_scheme' => [
				'badscheme://example.com/path',
			],
		];
	}

	/**
	 * Tests valid URL inputs for `queue_purge_url`
	 *
	 * @dataProvider get_data_for_valid_queue_purge_url_test
	 */
	public function test__valid__queue_purge_url( $queue_url, $expected_urls ) {
		$actual_output = $this->cache_manager->queue_purge_url( $queue_url );

		$this->assertTrue( $actual_output, 'Return value from `queue_purge_url` does not match.' );
		$this->assertEquals( $expected_urls, $this->cache_manager->get_queued_purge_urls(), 'List of queued purge urls do not match' );
	}

	/**
	 * Tests invalid URL inputs for `queue_purge_url`
	 *
	 * They are all expected to return false, queue nothing, and throw a warning.
	 *
	 * @dataProvider get_data_for_invalid_queue_purge_url_test
	 */
	public function test__invalid__queue_purge_url( $queue_url ) {
		[ $result, $warnings ] = $this->capture_errors( fn() => $this->cache_manager->queue_purge_url( $queue_url ) );

		self::assertFalse( $result );
		self::assertSame( [ 'vip-cache-manager: Tried to PURGE invalid URL: ' . esc_html( $queue_url ) ], $warnings );
		self::assertEmpty( $this->cache_manager->get_queued_purge_urls(), 'List of queued purge urls should be empty' );
	}

	public function test__page_for_posts_post_purge_url() {
		$page_for_posts = $this->factory()->post->create_and_get(
			[
				'post_type'  => 'page',
				'post_title' => 'blog-archive',
			]
		);
		update_option( 'page_for_posts', $page_for_posts->ID );
		$permalink = get_permalink( $page_for_posts );

		$post = (array) $this->factory()->post->create_and_get( [ 'post_title' => 'test post' ] );

		$post['post_title'] = 'updated';

		wp_update_post( $post );

		$this->assertIsArray( $this->cache_manager->get_queued_purge_urls(), 'Queued purge urls variable is an array' );

		$this->assertContains( $permalink, $this->cache_manager->get_queued_purge_urls(), 'Queued purge urls should contain page_for_posts permlink' );
	}

	public function get_data_for_unpublished_post_purge_test() {
		return [
			// 1: old status
			// 2: new status
			// 3: whether the post's URLs are queued

			'publish to draft'   => [ 'publish', 'draft', true ],
			'publish to private' => [ 'publish', 'private', true ],
			// Already queued through `clean_post_cache`.
			'publish to trash'   => [ 'publish', 'trash', false ],
			'publish to publish' => [ 'publish', 'publish', false ],
			'draft to pending'   => [ 'draft', 'pending', false ],
		];
	}

	/**
	 * @dataProvider get_data_for_unpublished_post_purge_test
	 */
	public function test__queue_unpublished_post_purge( $old_status, $new_status, $expected_purge ) {
		$post = $this->factory()->post->create_and_get( [ 'post_status' => $new_status ] );
		$this->cache_manager->clear_queued_purge_urls();

		$this->cache_manager->queue_unpublished_post_purge( $new_status, $old_status, $post );

		$this->assertSame( $expected_purge, in_array( home_url( '/' ), $this->cache_manager->get_queued_purge_urls(), true ) );
	}

	/**
	 * A post made private keeps its permalink, so only the unpublish purge clears its cached page.
	 */
	public function test__unpublished_post_purge__private_post_permalink() {
		$post_id = $this->factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->cache_manager->clear_queued_purge_urls();

		wp_update_post( [
			'ID'          => $post_id,
			'post_status' => 'private',
		] );

		$this->assertContains( get_permalink( $post_id ), $this->cache_manager->get_queued_purge_urls() );
	}

	/**
	 * Shutdown callbacks registered after the cache manager's, like bulk edit's deferred term counts, can queue purges.
	 */
	public function test_purges_queued_during_shutdown_are_sent() {
		$sent = [];
		add_action( 'wpcom_vip_cache_pre_execute_purges', function ( $urls ) use ( &$sent ) {
			$sent = $urls;
		} );
		remove_all_actions( 'shutdown' );
		$this->cache_manager->init();
		add_action( 'shutdown', fn() => $this->cache_manager->queue_purge_url( home_url( '/late/' ) ) );

		// With no purge server configured, sending the purges raises a notice instead.
		$this->capture_errors( fn() => do_action( 'shutdown' ), E_USER_NOTICE );

		$this->assertContains( home_url( '/late/' ), $sent );
	}

	/**
	 * With `%category%` permalinks, a category change moves the post, and the new category is saved before `post_updated`.
	 */
	public function test__old_permalink_purge__category_change() {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		try {
			$post_id       = self::factory()->post->create( [ 'post_category' => [ self::factory()->category->create() ] ] );
			$old_permalink = get_permalink( $post_id );
			$this->cache_manager->clear_queued_purge_urls();

			wp_update_post( [
				'ID'            => $post_id,
				'post_category' => [ self::factory()->category->create() ],
			] );

			$this->assertNotSame( $old_permalink, get_permalink( $post_id ) );
			$this->assertContains( $old_permalink, $this->cache_manager->get_queued_purge_urls() );
		} finally {
			$this->set_permalink_structure( '' );
		}
	}

	public function get_data_for_deleted_post_purge_test() {
		return [
			'published post' => [ 'publish', true ],
			// Already purged when it was trashed.
			'trashed post'   => [ 'trash', false ],
		];
	}

	/**
	 * A deleted post is gone by the time its post cache is cleaned, so it's purged before deletion.
	 *
	 * @dataProvider get_data_for_deleted_post_purge_test
	 */
	public function test__force_deleted_post_purge( $status, $expected_purge ) {
		$post_id   = $this->factory()->post->create( [ 'post_status' => $status ] );
		$permalink = get_permalink( $post_id );
		$this->cache_manager->clear_queued_purge_urls();

		wp_delete_post( $post_id, true );

		$this->assertSame( $expected_purge, in_array( $permalink, $this->cache_manager->get_queued_purge_urls(), true ) );
	}

	public function get_data_for_special_purge_actions() {
		return [
			'origin'  => [ 'purge_origin_cache', '/.vip/purge-all-origin' ],
			'uploads' => [ 'purge_uploads_cache', '/.vip/purge-all-uploads' ],
			'static'  => [ 'purge_static_files_cache', '/.vip/purge-all-static-assets' ],
			'private' => [ 'purge_private_files_cache', '/.vip/purge-all-private-files' ],
		];
	}

	/**
	 * @dataProvider get_data_for_special_purge_actions
	 */
	public function test_special_purge_actions_queue_expected_urls( $method, $path ) {
		$result = $this->cache_manager->{$method}();
		$this->assertTrue( $result, 'Special purge method should return true.' );

		$expected_url = trailingslashit( home_url() ) . ltrim( $path, '/' );
		$this->assertContains( $expected_url, $this->cache_manager->get_queued_purge_urls(), 'Expected purge URL missing.' );

		$this->cache_manager->clear_queued_purge_urls();
	}

	public function test_purge_site_cache_returns_false_after_first_call() {
		$this->assertTrue( $this->cache_manager->purge_site_cache(), 'First site purge should return true.' );
		$this->assertFalse( $this->cache_manager->purge_site_cache(), 'Subsequent site purge should return false for same request.' );
	}

	/**
	 * Logged-out visitors can't purge by default. test_ajax_permissions_with_valid_nonce covers the default for roles.
	 */
	public function test_default_purge_permissions_deny_logged_out_users(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( $this->can_purge( 'url' ) );
	}

	/**
	 * Supply denied and allowed users for the real AJAX action.
	 */
	public function get_ajax_permission_cases(): array {
		return [
			'subscriber' => [ 'subscriber', false ],
			'editor'     => [ 'editor', true ],
		];
	}

	/**
	 * Dispatch the production AJAX hook with a valid request.
	 *
	 * @dataProvider get_ajax_permission_cases
	 */
	public function test_ajax_permissions_with_valid_nonce( string $role, bool $allowed ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_cache_manager_dashboard_purge', [
			'nonce'        => wp_create_nonce( 'vip_cache_manager_dashboard_purge' ),
			'purge_action' => 'url',
			'url'          => home_url( '/cache-permission-test/' ),
		] );
		$this->assertSame( $allowed, $decoded['success'] );
		if ( $allowed ) {
			$this->assertContains( home_url( '/cache-permission-test/' ), $this->cache_manager->get_queued_purge_urls() );
		} else {
			$this->assertSame( [ 'message' => 'Unauthorized.' ], $decoded['data'] );
			$this->assertEmpty( $this->cache_manager->get_queued_purge_urls() );
		}
	}

	public function get_ajax_nonce_cases(): array {
		return [
			'dashboard missing'        => [ 'wp_ajax_vip_cache_manager_dashboard_purge', 'missing' ],
			'dashboard invalid'        => [ 'wp_ajax_vip_cache_manager_dashboard_purge', 'invalid' ],
			'dashboard wrong purpose'  => [ 'wp_ajax_vip_cache_manager_dashboard_purge', 'wrong-purpose' ],
			'page cache missing'       => [ 'wp_ajax_vip_purge_page_cache', 'missing' ],
			'page cache invalid'       => [ 'wp_ajax_vip_purge_page_cache', 'invalid' ],
			'page cache wrong purpose' => [ 'wp_ajax_vip_purge_page_cache', 'wrong-purpose' ],
		];
	}

	/**
	 * @dataProvider get_ajax_nonce_cases
	 */
	public function test_ajax_rejects_bad_nonce_without_queueing( string $hook, string $nonce_case ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$is_dashboard  = 'wp_ajax_vip_cache_manager_dashboard_purge' === $hook;
		$other_purpose = $is_dashboard ? 'purge-page' : 'vip_cache_manager_dashboard_purge';
		$url           = home_url( '/cache-nonce-test/' );
		$payload       = $is_dashboard ? [
			'purge_action' => 'url',
			'url'          => $url,
		] : [ 'urls' => [ $url ] ];

		if ( 'invalid' === $nonce_case ) {
			$payload['nonce'] = 'invalid';
		} elseif ( 'wrong-purpose' === $nonce_case ) {
			$payload['nonce'] = wp_create_nonce( $other_purpose );
		}

		$decoded = $this->dispatch_purge_ajax( $hook, $payload );
		$this->assertSame( false, $decoded['success'] );
		$this->assertSame( $is_dashboard ? [ 'message' => 'Unauthorized.' ] : [ 'error' => 'Unauthorized' ], $decoded['data'] );
		$this->assertEmpty( $this->cache_manager->get_queued_purge_urls() );
	}

	public function test_subdirectory_purge_permissions_require_manage_network_for_host_wide_actions(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );

		$network = get_network();
		$subsite = self::factory()->blog->create( [
			'domain'  => $network->domain,
			'path'    => $network->path . 'news/',
			'user_id' => $admin,
		] );

		$this->assertSame( [ 'url' ], $this->get_rendered_purge_actions() );

		switch_to_blog( $subsite );
		try {
			$this->assertSame( [ 'site', 'url' ], $this->get_rendered_purge_actions() );
		} finally {
			restore_current_blog();
		}

		foreach ( [ 'site', 'origin', 'uploads', 'static', 'private' ] as $scope ) {
			$this->assertFalse( $this->can_purge( $scope ), $scope );
		}

		grant_super_admin( $admin );
		try {
			$this->assertSame( [ 'site', 'url', 'origin', 'uploads', 'static', 'private' ], $this->get_rendered_purge_actions() );
			foreach ( [ 'site', 'origin', 'uploads', 'static', 'private' ] as $scope ) {
				$this->assertTrue( $this->can_purge( $scope ), $scope );
			}
		} finally {
			revoke_super_admin( $admin );
		}
	}

	public function test_whole_site_purge_requires_network_permission_when_a_child_site_shares_its_prefix(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires multisite.' );
		}

		$admin   = self::factory()->user->create();
		$domain  = get_network()->domain;
		$site_id = self::factory()->blog->create( [
			'domain'  => $domain,
			'path'    => '/news/',
			'user_id' => $admin,
		] );
		self::factory()->blog->create( [
			'domain' => $domain,
			'path'   => '/newsroom/',
		] );

		switch_to_blog( $site_id );
		wp_set_current_user( $admin );
		try {
			$this->assertTrue( $this->can_purge( 'site' ), 'A neighbouring path does not share the purge prefix.' );

			$child = self::factory()->blog->create( [
				'domain' => 'sports.example.test',
				'path'   => '/',
			] );
			update_blog_option( $child, 'home', home_url( 'sports/' ) );

			$this->assertFalse( $this->can_purge( 'site' ), 'The site purge includes the mapped child site.' );

			update_blog_option( $child, 'home', 'https://sports.example.test' );
			$this->assertTrue( $this->can_purge( 'site' ), 'The child now has an isolated route.' );

			wp_update_site( $child, [
				'domain' => $domain,
				'path'   => '/news/sports/',
			] );
			$this->assertSame( 'https://sports.example.test', get_home_url( $child ) );
			$fake_sites = $this->simulate_large_network( ... );
			add_filter( 'sites_pre_query', $fake_sites, 10, 2 );
			try {
				$this->assertSame( [ 'url' ], $this->get_rendered_purge_actions() );

				$response = $this->dispatch_purge_ajax( 'wp_ajax_vip_cache_manager_dashboard_purge', [
					'nonce'        => wp_create_nonce( 'vip_cache_manager_dashboard_purge' ),
					'purge_action' => 'site',
				] );

				$this->assertFalse( $response['success'] );
				$this->assertSame( [ 'message' => 'Unauthorized.' ], $response['data'] );
				$ban_urls = get_class_property_as_public( WPCOM_VIP_Cache_Manager::class, 'ban_urls' );
				$this->assertEmpty( $ban_urls->getValue( $this->cache_manager ) );
			} finally {
				remove_filter( 'sites_pre_query', $fake_sites, 10 );
			}
			$this->assertTrue( $this->can_purge( 'url' ), 'Single-URL purges remain available.' );

			grant_super_admin( $admin );
			try {
				$this->assertTrue( $this->can_purge( 'site' ), 'Network administrators may purge both sites.' );
			} finally {
				revoke_super_admin( $admin );
			}
		} finally {
			restore_current_blog();
		}
	}

	public function test_mapped_site_admin_can_purge_its_unshared_host(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$admin   = self::factory()->user->create();
		$site_id = self::factory()->blog->create( [
			'domain'  => get_network()->domain,
			'path'    => '/mapped/',
			'user_id' => $admin,
		] );
		update_blog_option( $site_id, 'home', 'https://mapped.example.test' );

		$other_site = self::factory()->blog->create( [
			'domain' => 'elsewhere.example.test',
			'path'   => '/',
		] );

		switch_to_blog( $site_id );
		wp_set_current_user( $admin );
		try {
			$html = $this->render_purge_dashboard();
			$this->assertSame( [ 'site', 'url', 'origin', 'uploads', 'static', 'private' ], $this->get_rendered_purge_actions( $html ) );
			$this->assertStringNotContainsString( 'Some purge actions are unavailable', $html );

			$fake_sites = $this->simulate_large_network( ... );
			add_filter( 'sites_pre_query', $fake_sites, 10, 2 );
			try {
				$this->assertSame( [ 'url' ], $this->get_rendered_purge_actions(), 'An incomplete scan cannot establish ownership of the mapped host.' );
				$this->assertFalse( $this->can_purge( 'site' ) );
			} finally {
				remove_filter( 'sites_pre_query', $fake_sites, 10 );
			}

			wp_update_site( $other_site, [
				'domain' => 'mapped.example.test',
				'path'   => '/elsewhere/',
			] );

			$this->assertSame( [ 'url' ], $this->get_rendered_purge_actions() );
		} finally {
			restore_current_blog();
		}
	}

	private function render_purge_dashboard(): string {
		ob_start();
		try {
			$this->cache_manager->render_dashboard_widget();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function get_rendered_purge_actions( ?string $html = null ): array {
		preg_match_all( '/<option value="([a-z]+)" data-label=/', $html ?? $this->render_purge_dashboard(), $matches );
		return $matches[1];
	}

	public function test_large_network_allows_broad_purges_on_an_unshared_registered_host(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires multisite.' );
		}

		$admin   = self::factory()->user->create();
		$site_id = self::factory()->blog->create( [
			'domain'  => 'isolated.example.test',
			'path'    => '/',
			'user_id' => $admin,
		] );

		$fake_sites = $this->simulate_large_network( ... );
		switch_to_blog( $site_id );
		wp_set_current_user( $admin );
		add_filter( 'sites_pre_query', $fake_sites, 10, 2 );
		try {
			$html = $this->render_purge_dashboard();
			$this->assertSame( [ 'site', 'url', 'origin', 'uploads', 'static', 'private' ], $this->get_rendered_purge_actions( $html ) );
			$this->assertStringNotContainsString( 'Some purge actions are unavailable', $html );

			$response = $this->dispatch_purge_ajax( 'wp_ajax_vip_cache_manager_dashboard_purge', [
				'nonce'        => wp_create_nonce( 'vip_cache_manager_dashboard_purge' ),
				'purge_action' => 'site',
			] );

			$this->assertTrue( $response['success'] );
			$ban_urls = get_class_property_as_public( WPCOM_VIP_Cache_Manager::class, 'ban_urls' );
			$this->assertSame( [ 'http://isolated.example.test/' ], $ban_urls->getValue( $this->cache_manager ) );
		} finally {
			remove_filter( 'sites_pre_query', $fake_sites, 10 );
			restore_current_blog();
		}
	}

	public function test_large_network_restricts_www_purges_with_a_mapped_only_conflict(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$admin      = self::factory()->user->create();
		$site_id    = self::factory()->blog->create( [
			'domain'  => 'brand.example.test',
			'path'    => '/',
			'user_id' => $admin,
		] );
		$other_site = self::factory()->blog->create( [
			'domain' => 'elsewhere.example.test',
			'path'   => '/',
		] );
		update_blog_option( $site_id, 'home', 'https://www.brand.example.test' );
		update_blog_option( $other_site, 'home', 'https://www.brand.example.test/child' );

		$fake_sites = $this->simulate_large_network( ... );
		switch_to_blog( $site_id );
		wp_set_current_user( $admin );
		add_filter( 'sites_pre_query', $fake_sites, 10, 2 );
		try {
			$this->assertSame( [ 'url' ], $this->get_rendered_purge_actions() );
			$this->assertFalse( $this->can_purge( 'site' ) );
		} finally {
			remove_filter( 'sites_pre_query', $fake_sites, 10 );
			restore_current_blog();
		}
	}

	public function test_www_subdirectory_purges_require_a_complete_scan(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$admin   = self::factory()->user->create();
		$site_id = self::factory()->blog->create( [
			'domain'  => 'brand.example.test',
			'path'    => '/news/',
			'user_id' => $admin,
		] );
		update_blog_option( $site_id, 'home', 'https://www.brand.example.test/news' );

		$fake_sites = $this->simulate_large_network( ... );
		switch_to_blog( $site_id );
		wp_set_current_user( $admin );
		try {
			$this->assertSame( [ 'site', 'url', 'origin', 'uploads', 'static', 'private' ], $this->get_rendered_purge_actions() );

			add_filter( 'sites_pre_query', $fake_sites, 10, 2 );
			$this->assertSame( [ 'url' ], $this->get_rendered_purge_actions() );
			$this->assertFalse( $this->can_purge( 'site' ) );
		} finally {
			remove_filter( 'sites_pre_query', $fake_sites, 10 );
			restore_current_blog();
		}
	}

	private function simulate_large_network( $results, $query ) {
		// Supply an oversized network at the site-query boundary without creating 101 sites.
		if ( ! empty( $query->query_vars['domain'] ) || [ get_current_blog_id() ] !== $query->query_vars['site__not_in'] ) {
			return $results;
		}

		$site_ids = range( 1000, 1100 );
		$number   = (int) $query->query_vars['number'];

		return $number > 0 ? array_slice( $site_ids, 0, $number ) : $site_ids;
	}

	public function test_large_network_requires_a_positive_match_for_mapped_url_purges(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$site_id = self::factory()->blog->create( [
			'domain' => 'brand.example.test',
			'path'   => '/',
		] );
		$admin   = self::factory()->user->create();
		add_user_to_blog( $site_id, $admin, 'administrator' );
		update_blog_option( $site_id, 'home', 'https://www.brand.example.test' );
		$filter_urls = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'filter_user_purgeable_urls' );
		$fake_sites  = $this->simulate_large_network( ... );

		switch_to_blog( $site_id );
		wp_set_current_user( $admin );
		add_filter( 'sites_pre_query', $fake_sites, 10, 2 );
		try {
			$homepage = home_url( '/' );
			$this->assertSame( [ $homepage ], $filter_urls->invoke( $this->cache_manager, [ $homepage ] ) );

			update_option( 'home', 'https://unregistered.example.test' );
			$this->assertSame( [], $filter_urls->invoke( $this->cache_manager, [ home_url( '/' ) ] ) );
		} finally {
			remove_filter( 'sites_pre_query', $fake_sites, 10 );
			restore_current_blog();
		}
	}

	public function test_subdirectory_url_purges_are_limited_to_the_current_site(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$network = get_network();
		$site_id = self::factory()->blog->create( [
			'domain' => $network->domain,
			'path'   => $network->path . 'news/',
		] );
		$sibling = self::factory()->blog->create( [
			'domain' => $network->domain,
			'path'   => $network->path . 'newsroom/',
		] );
		$root    = home_url( '/article/' );
		$allowed = home_url( '/news/article/' );
		$outside = get_home_url( $sibling, '/article/' );

		$is_user_purgeable_url = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'is_user_purgeable_url' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertTrue( $is_user_purgeable_url->invoke( $this->cache_manager, $root ) );
		$this->assertFalse( $is_user_purgeable_url->invoke( $this->cache_manager, $allowed ) );

		$filter_urls = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'filter_user_purgeable_urls' );
		$another     = home_url( '/another-article/' );
		$this->assertSame( [ $root, $another ], $filter_urls->invoke( $this->cache_manager, [ $root, $another ] ) );
		$this->assertSame( [
			0 => $root,
			2 => $another,
		], $filter_urls->invoke( $this->cache_manager, [ $root, $allowed, $another ] ) );

		switch_to_blog( $site_id );
		try {
			$this->assertTrue( $is_user_purgeable_url->invoke( $this->cache_manager, $allowed ) );
			$this->assertFalse( $is_user_purgeable_url->invoke( $this->cache_manager, $outside ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_subdirectory_purge_batch_accepts_paths_owned_by_current_site(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$site        = get_site();
		$batch_check = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'batch_paths_have_only_current_site' );
		$this->assertTrue( $batch_check->invoke( $this->cache_manager, $site, [
			$site->path . 'section/article/',
			$site->path . 'another-article/',
		] ) );
	}

	public function test_subdirectory_purge_batch_honors_custom_site_routing(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$allowed       = home_url( '/article/' );
		$unmapped      = home_url( '/unmapped/' );
		$unmapped_path = wp_parse_url( $unmapped, PHP_URL_PATH );
		$filter_urls   = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'filter_user_purgeable_urls' );

		// Model a routing override that deliberately leaves one path without a site.
		$route = static fn ( $site, $domain, $path ) => $unmapped_path === $path ? false : $site;
		add_filter( 'pre_get_site_by_path', $route, 10, 3 );
		try {
			$this->assertSame( [ $allowed ], $filter_urls->invoke( $this->cache_manager, [ $allowed, $unmapped ] ) );
		} finally {
			remove_filter( 'pre_get_site_by_path', $route, 10 );
		}
	}

	public function test_mapped_home_purges_fall_back_only_on_a_registered_route_miss(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$host       = 'mapped-purge.example.org';
		$home       = 'https://' . $host . '/news';
		$allowed    = $home . '/article/';
		$denied     = $home . '/unmapped/';
		$registered = $home . '/sports/article/';
		$other      = self::factory()->blog->create( [
			'domain' => $host,
			'path'   => '/news/sports/',
		] );
		switch_to_blog( $other );
		try {
			update_option( 'home', 'https://other-purge.example.org' );
		} finally {
			restore_current_blog();
		}

		update_option( 'home', $home );
		$filter_urls = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'filter_user_purgeable_urls' );
		$route       = static function ( $site, $domain, $path ) use ( $host ) {
			return $host === $domain && '/news/unmapped/' === $path ? false : $site;
		};
		add_filter( 'pre_get_site_by_path', $route, 10, 3 );
		try {
			$this->assertSame( [ $allowed ], $filter_urls->invoke( $this->cache_manager, [ $allowed, $denied, $registered ] ) );
		} finally {
			remove_filter( 'pre_get_site_by_path', $route, 10 );
		}
	}

	public function test_parent_and_mapped_child_admins_can_only_purge_their_own_urls(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		$host   = 'mapped-parent.example.org';
		$parent = self::factory()->blog->create( [
			'domain' => $host,
			'path'   => '/network/',
		] );
		$child  = self::factory()->blog->create( [
			'domain' => 'mapped-child.example.org',
			'path'   => '/',
		] );

		switch_to_blog( $child );
		try {
			update_option( 'home', 'https://' . $host . '/network/news' );
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

			$url = home_url( '/article/' );
			$this->assertSame( $parent, (int) get_site_by_path( $host, '/network/news/article/' )->blog_id );

			$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
				'nonce' => wp_create_nonce( 'purge-page' ),
				'urls'  => [ $url ],
			] );

			$this->assertTrue( $decoded['success'] );
			$this->assertTrue( $decoded['data']['page_purged'] );
			$this->assertSame( [ $url ], $this->cache_manager->get_queued_purge_urls() );
		} finally {
			restore_current_blog();
		}

		$this->cache_manager->clear_queued_purge_urls();
		switch_to_blog( $parent );
		try {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
			$parent_url = home_url( '/article/' );

			$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
				'nonce' => wp_create_nonce( 'purge-page' ),
				'urls'  => [ $parent_url, $url ],
			] );

			$this->assertTrue( $decoded['success'] );
			$this->assertTrue( $decoded['data']['page_purged'] );
			$this->assertSame( [ $parent_url ], $this->cache_manager->get_queued_purge_urls() );
		} finally {
			restore_current_blog();
		}
	}

	public function get_ambiguous_purge_paths(): array {
		return [
			'dot segment'       => [ '/section/./article/' ],
			'parent segment'    => [ '/section/../article/' ],
			'encoded backslash' => [ '/section%5Carticle/' ],
			'encoded percent'   => [ '/section%25article/' ],
			'repeated slash'    => [ '/section//article/' ],
		];
	}

	/**
	 * @dataProvider get_ambiguous_purge_paths
	 */
	public function test_subdirectory_url_purges_reject_ambiguous_paths( string $path ): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$is_user_purgeable_url = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'is_user_purgeable_url' );

		$this->assertFalse( $is_user_purgeable_url->invoke( $this->cache_manager, home_url( $path ) ) );
	}

	public function get_host_wide_dashboard_actions(): array {
		return [
			'root site' => [ 'site' ],
			'origin'    => [ 'origin' ],
		];
	}

	/**
	 * @dataProvider get_host_wide_dashboard_actions
	 */
	public function test_dashboard_rejects_host_wide_purge_with_permissive_filter( string $action ): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		self::factory()->blog->create( [
			'domain' => get_network()->domain,
			'path'   => '/shared-host/',
		] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$allow_purge = static fn () => true;
		add_filter( 'vip_cache_manager_can_purge_cache', $allow_purge );
		try {
			$response = $this->dispatch_purge_ajax( 'wp_ajax_vip_cache_manager_dashboard_purge', [
				'nonce'        => wp_create_nonce( 'vip_cache_manager_dashboard_purge' ),
				'purge_action' => $action,
			] );
		} finally {
			remove_filter( 'vip_cache_manager_can_purge_cache', $allow_purge );
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame( [ 'message' => 'Unauthorized.' ], $response['data'] );
		$this->assertEmpty( $this->cache_manager->get_queued_purge_urls() );
	}

	public function get_urls_outside_the_site(): array {
		return [
			'other host'            => [ 'https://example.net/page/' ],
			'reserved path'         => [ 'http://example.org/.vip/purge-all-origin' ],
			'encoded reserved path' => [ 'http://example.org/%2Evip/purge-all-static-assets' ],
		];
	}

	/**
	 * Users can purge this site's pages only, not other hosts or the reserved purge-all paths.
	 *
	 * @dataProvider get_urls_outside_the_site
	 */
	public function test_ajax_url_purges_reject_urls_outside_the_site( string $url ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$dashboard = $this->dispatch_purge_ajax( 'wp_ajax_vip_cache_manager_dashboard_purge', [
			'nonce'        => wp_create_nonce( 'vip_cache_manager_dashboard_purge' ),
			'purge_action' => 'url',
			'url'          => $url,
		] );
		$page      = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
			'nonce' => wp_create_nonce( 'purge-page' ),
			'urls'  => [ $url ],
		] );

		$this->assertSame( [ 'message' => 'Enter a valid URL on this site to purge.' ], $dashboard['data'] );
		$this->assertSame( [ 'error' => 'No URLs' ], $page['data'] );
		$this->assertEmpty( $this->cache_manager->get_queued_purge_urls() );
	}

	/**
	 * Sites served from more than one domain can purge pages on the domain the request came in on,
	 * and on the domains they allow redirects to.
	 */
	public function test_user_url_purges_allow_the_site_domains(): void {
		if ( is_multisite() && ! is_subdomain_install() ) {
			$this->markTestSkipped( 'Site-scoped multisite aliases require a routing match.' );
		}

		$is_user_purgeable_url = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'is_user_purgeable_url' );
		$_SERVER['HTTP_HOST']  = 'fr.example.org';
		add_filter( 'allowed_redirect_hosts', fn( $hosts ) => array_merge( $hosts, [ 'de.example.org' ] ) );
		try {
			$this->assertTrue( $is_user_purgeable_url->invoke( $this->cache_manager, 'https://fr.example.org/page/' ) );
			$this->assertTrue( $is_user_purgeable_url->invoke( $this->cache_manager, 'https://de.example.org/page/' ) );
			$this->assertFalse( $is_user_purgeable_url->invoke( $this->cache_manager, 'https://es.example.org/page/' ) );
		} finally {
			$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		}
	}

	public function test_multisite_alternate_host_requires_a_route_to_the_current_site(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			$this->markTestSkipped( 'Requires a subdirectory multisite.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$allows_alias   = static fn ( $hosts ) => array_merge( $hosts, [ 'alias.example.test' ] );
		$current_site   = get_site();
		$resolved_paths = [];
		// Model a mapping plugin that positively identifies one route on the alias.
		$route_alias = static function ( $site, $host, $path ) use ( $current_site, &$resolved_paths ) {
			if ( 'alias.example.test' !== $host ) {
				return $site;
			}

			$resolved_paths[] = $path;
			return '/article/' === $path ? $current_site : false;
		};

		add_filter( 'allowed_redirect_hosts', $allows_alias );
		add_filter( 'pre_get_site_by_path', $route_alias, 10, 3 );
		try {
			$allowed = [ 'https://alias.example.test/article/?a', 'https://alias.example.test/article/?b' ];
			$batch   = array_merge( $allowed, [ 'https://alias.example.test/unmapped/?a', 'https://alias.example.test/unmapped/?b' ] );
			$filter  = get_class_method_as_public( WPCOM_VIP_Cache_Manager::class, 'filter_user_purgeable_urls' );

			$this->assertSame( $allowed, $filter->invoke( $this->cache_manager, $batch ) );
			$this->assertSame( [ '/article/', '/unmapped/' ], $resolved_paths );
		} finally {
			remove_filter( 'pre_get_site_by_path', $route_alias, 10 );
			remove_filter( 'allowed_redirect_hosts', $allows_alias );
		}
	}

	public function test_page_cache_ajax_rejects_oversized_batches_before_url_validation(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$limit              = defined( 'PURGE_BATCH_SERVER_URL' ) ? 4000 : 100;
		$validated          = false;
		$observe_validation = static function ( $hosts ) use ( &$validated ) {
			$validated = true;
			return $hosts;
		};

		add_filter( 'allowed_redirect_hosts', $observe_validation );
		try {
			$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
				'nonce' => wp_create_nonce( 'purge-page' ),
				'urls'  => array_fill( 0, $limit + 1, home_url( '/article/' ) ),
			] );
		} finally {
			remove_filter( 'allowed_redirect_hosts', $observe_validation );
		}

		$this->assertFalse( $decoded['success'] );
		$this->assertSame( [ 'error' => 'Too many URLs' ], $decoded['data'] );
		$this->assertFalse( $validated );
		$this->assertEmpty( $this->cache_manager->get_queued_purge_urls() );
	}

	public function test_page_cache_ajax_denies_subscriber_with_valid_nonce(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$url = home_url( '/cache-permission-test/' );

		$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
			'nonce' => wp_create_nonce( 'purge-page' ),
			'urls'  => [ $url ],
		] );

		$this->assertFalse( $decoded['success'] );
		$this->assertSame( [ 'error' => 'Unauthorized' ], $decoded['data'] );
		$this->assertEmpty( $this->cache_manager->get_queued_purge_urls() );
	}

	public function test_page_cache_ajax_accepts_a_batch_at_the_limit(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$url    = home_url( '/cache-nonce-test/' );
		$limit  = defined( 'PURGE_BATCH_SERVER_URL' ) ? 4000 : 100;
		$urls   = array_fill( 0, $limit - 1, 'https://example.net/page/' );
		$urls[] = $url;

		$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
			'nonce' => wp_create_nonce( 'purge-page' ),
			'urls'  => $urls,
		] );
		$this->assertSame( true, $decoded['success'] );
		$this->assertSame( '✅ 1 URLS purged', $decoded['data']['result'] );
		$this->assertFalse( $decoded['data']['page_purged'] );
		$this->assertSame( [ $url ], $this->cache_manager->get_queued_purge_urls() );
	}

	public function test_page_cache_ajax_does_not_confirm_rejected_page_when_an_asset_queues(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$asset = home_url( '/cache-toolbar-asset.css' );

		$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
			'nonce' => wp_create_nonce( 'purge-page' ),
			'urls'  => [ 'https://example.net/page/', $asset ],
		] );

		$this->assertTrue( $decoded['success'] );
		$this->assertFalse( $decoded['data']['page_purged'] );
		$this->assertSame( [ $asset ], $this->cache_manager->get_queued_purge_urls() );
	}

	public function test_page_cache_ajax_confirms_page_when_an_asset_is_rejected(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$url = home_url( '/cache-toolbar-page/' );

		$decoded = $this->dispatch_purge_ajax( 'wp_ajax_vip_purge_page_cache', [
			'nonce' => wp_create_nonce( 'purge-page' ),
			'urls'  => [ $url, 'https://example.net/asset.css' ],
		] );

		$this->assertTrue( $decoded['success'] );
		$this->assertTrue( $decoded['data']['page_purged'] );
		$this->assertSame( [ $url ], $this->cache_manager->get_queued_purge_urls() );
	}

	/**
	 * Dispatch a JSON request through the registered production AJAX action.
	 *
	 * @return array Decoded JSON response.
	 */
	private function dispatch_purge_ajax( string $hook, array $payload ): array {
		$previous_body                        = VIP_Cache_Manager_Input_Stream::$body;
		VIP_Cache_Manager_Input_Stream::$body = wp_json_encode( $payload );
		$die_handler                          = static function () {
			return static function () {
				throw new RuntimeException( 'AJAX complete' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );
		$stream_replaced = false;
		try {
			$this->assertTrue( stream_wrapper_unregister( 'php' ) );
			$stream_replaced = true;
			$this->assertTrue( stream_wrapper_register( 'php', VIP_Cache_Manager_Input_Stream::class ) );
			ob_start();
			try {
				do_action( $hook );
				$this->fail( 'The AJAX response must terminate.' );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( 'AJAX complete', $exception->getMessage() );
			} finally {
				$response = ob_get_clean();
			}
		} finally {
			if ( $stream_replaced ) {
				stream_wrapper_restore( 'php' );
			}
			VIP_Cache_Manager_Input_Stream::$body = $previous_body;
			remove_filter( 'wp_die_ajax_handler', $die_handler );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
		$decoded = json_decode( $response, true );
		$this->assertIsArray( $decoded, 'AJAX response must be JSON.' );
		return $decoded;
	}

	public function test_current_user_can_purge_cache_filter() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );

		$calls = [];
		add_filter( 'vip_cache_manager_can_purge_cache', static function ( $can_purge_cache, $user, $scope ) use ( &$calls ) {
			$calls[] = [ $can_purge_cache, $user, $scope ];

			return 'url' === $scope;
		}, 10, 3 );

		$this->assertTrue( $this->can_purge( 'url' ), 'URL scope should be allowed by the filter callback.' );
		$this->assertFalse( $this->can_purge( 'site' ), 'The subscriber should not be allowed to purge the whole site.' );
		$this->assertFalse( $this->can_purge(), 'No scope should be denied by the filter callback.' );

		[ $can_purge_cache, $user, $scope ] = $calls[0];
		$this->assertFalse( $can_purge_cache, 'Subscribers cannot purge the cache by default.' );
		$this->assertInstanceOf( WP_User::class, $user, 'Current user should be passed to the permission filter.' );
		$this->assertSame( $user_id, $user->ID, 'Permission filter should receive the current user ID.' );
		$this->assertSame( 'url', $scope, 'Scope should be passed to the permission filter.' );
		$this->assertSame( [ 'url', 'site', null ], array_column( $calls, 2 ), 'Each scope should reach the filter on an unshared host.' );
	}

	public function test_render_dashboard_widget_dropdown_only_shows_allowed_scopes() {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );

		// Give the fixture access to host-wide actions so this test isolates the scope filter.
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}

		$callback = static function ( $can_purge_cache, $user, $scope ) {
			return in_array( $scope, [ 'url', 'origin' ], true );
		};

		add_filter( 'vip_cache_manager_can_purge_cache', $callback, 10, 3 );

		try {
			ob_start();
			$this->cache_manager->render_dashboard_widget();
			$widget_html = (string) ob_get_clean();
		} finally {
			remove_filter( 'vip_cache_manager_can_purge_cache', $callback, 10 );
			if ( is_multisite() ) {
				revoke_super_admin( $user_id );
			}
		}

		$this->assertStringContainsString( 'value="url"', $widget_html, 'URL action should be visible when URL scope is allowed.' );
		$this->assertStringContainsString( 'value="origin"', $widget_html, 'Origin action should be visible when origin scope is allowed.' );
		$this->assertStringNotContainsString( 'value="site"', $widget_html, 'Site action should be hidden when site scope is denied.' );
		$this->assertStringNotContainsString( 'value="uploads"', $widget_html, 'Uploads action should be hidden when uploads scope is denied.' );
		$this->assertStringNotContainsString( 'value="static"', $widget_html, 'Static action should be hidden when static scope is denied.' );
		$this->assertStringNotContainsString( 'value="private"', $widget_html, 'Private files action should be hidden when private scope is denied.' );
	}

	public function test_enqueue_dashboard_widget_assets_localizes_confirmation_guardrail_data() {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );

		$this->cache_manager->enqueue_dashboard_widget_assets( 'vip_page_vip-purge-cache' );

		$this->assertTrue( wp_script_is( 'vip-cache-manager-dashboard-widget', 'enqueued' ), 'Dashboard widget script should be enqueued.' );
		$this->assertTrue( wp_style_is( 'wp-components', 'enqueued' ), 'WordPress component styles should be enqueued for modal rendering.' );
		$this->assertTrue( wp_style_is( 'vip-cache-manager-dashboard-widget-style', 'enqueued' ), 'Dashboard widget modal styles should be enqueued.' );

		global $wp_scripts;
		$localized_data = $wp_scripts->get_data( 'vip-cache-manager-dashboard-widget', 'data' );

		$this->assertIsString( $localized_data, 'Dashboard widget localized data should be available.' );
		$this->assertSame( 1, preg_match( '/var VIPCacheManagerDashboard = (\{.*\});/s', $localized_data, $matches ), 'Dashboard localized data should be present.' );

		$dashboard_data = json_decode( $matches[1], true );
		$this->assertIsArray( $dashboard_data, 'Dashboard localized data should decode to an array.' );
		$this->assertSame( home_url( '/' ), $dashboard_data['siteUrl'], 'Dashboard localized data should include the current site URL for confirmation matching.' );
		$this->assertArrayHasKey( 'confirmationMismatchMessage', $dashboard_data, 'Dashboard localized data should include mismatch copy for the confirmation guardrail.' );
	}

	private function reset_cache_manager_state(): void {
		$properties = [
			'ban_urls'          => array(),
			'purge_urls'        => array(),
			'site_cache_purged' => false,
		];

		foreach ( $properties as $property => $value ) {
			get_class_property_as_public( WPCOM_VIP_Cache_Manager::class, $property )->setValue( $this->cache_manager, $value );
		}
	}
}

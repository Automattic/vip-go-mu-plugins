<?php
/**
 * Test: Real-Time Collaboration plugin adapter.
 *
 * @package Automattic\VIP\Integrations
 */

namespace Automattic\VIP\Integrations;

use WP_UnitTestCase;

use function Automattic\Test\Utils\run_php;

require_once __DIR__ . '/../../integrations/wp-rtc-adapter.php';

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing

class WP_RTC_Adapter_Test extends WP_UnitTestCase {
	public function test_socket_url_uses_the_admin_host_only_on_single_site(): void {
		update_option( 'home', 'https://www.example.com' );
		update_option( 'siteurl', 'http://admin.example.com/wp' );

		register_wp_rtc_adapter();

		$this->assertSame(
			is_multisite() ? '' : 'wss://admin.example.com/_ws/',
			apply_filters( 'wp_rtc_websocket_url', 'ws://127.0.0.1:8787' )
		);
	}

	public function test_allowed_origins_gain_only_their_https_form(): void {
		register_wp_rtc_adapter();

		$this->assertSame(
			[ 'http://www.example.com', 'https://admin.example.com', 'https://www.example.com' ],
			apply_filters( 'wp_rtc_websocket_allowed_origins', [ 'http://www.example.com', 'https://admin.example.com' ] )
		);
	}

	public function test_site_cannot_turn_the_socket_off(): void {
		update_option( 'wp_rtc_enabled', '0' );
		update_option( 'wp_rtc_transport', 'http-polling' );
		add_filter( 'pre_option_wp_rtc_enabled', '__return_zero', 99 );
		add_filter( 'pre_option_wp_rtc_transport', '__return_zero', 99 );

		register_wp_rtc_adapter();

		$this->assertTrue( (bool) get_option( 'wp_rtc_enabled', true ) );
		$this->assertSame( 'websocket', get_option( 'wp_rtc_transport', '' ) );
	}

	public function test_cache_refresh_forgets_the_flush_numbers(): void {
		$result = run_php( [ __DIR__ . '/fixtures/wp-rtc-cache-refresh.php', ABSPATH ] );

		$this->assertSame( 0, $result['exit'], $result['stderr'] . $result['stdout'] );
		$this->assertSame(
			[
				'refreshed' => null, // The plugin then flushes the runtime cache itself.
				'site'      => 2,
				'global'    => 2,
			],
			json_decode( $result['stdout'], true ),
			$result['stderr'] . $result['stdout']
		);
	}
}

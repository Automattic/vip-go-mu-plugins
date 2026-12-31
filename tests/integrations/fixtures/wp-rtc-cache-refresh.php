<?php
/**
 * Runs the daemon's cache refresh against the production Memcached drop-in, in its own process
 * because the test suite already defines WP_Object_Cache.
 *
 * Usage: php wp-rtc-cache-refresh.php <ABSPATH>
 */

use Automattic\Memcached\Memcached_Adapter;

use function Automattic\VIP\Integrations\register_wp_rtc_adapter;

require $argv[1] . '/wp-includes/plugin.php';
require __DIR__ . '/../../../drop-ins/wp-memcached/object-cache.php';
require __DIR__ . '/../../../integrations/wp-rtc-adapter.php';

// Stores the flush numbers in an array instead of a Memcached server.
class In_Memory_Adapter extends Memcached_Adapter {
	private array $store = [];

	// phpcs:disable Squiz.Commenting.FunctionComment.Missing
	public function __construct( array $memcached_servers = [] ) {}

	public function get_connections() {
		return [];
	}

	public function get_default_connections() {
		return [ $this ];
	}

	public function set_with_redundancy( $key, $data, $expiration, $servers_to_update = null ) {
		$this->store[ $key ] = $data;
	}

	public function get_with_redundancy( $key ) {
		return [ $this->store[ $key ] ];
	}
	// phpcs:enable Squiz.Commenting.FunctionComment.Missing
}

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
$table_prefix    = 'wp_';
$wp_object_cache = new WP_Object_Cache( new In_Memory_Adapter() );
// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
register_wp_rtc_adapter();

// The daemon stores and remembers flush number 1.
$wp_object_cache->rotate_site_keys( 1 );
$wp_object_cache->rotate_global_keys( 1 );

// A web request flushes the cache, which changes only the stored numbers.
$wp_object_cache->set_flush_number( 2, $wp_object_cache->flush_group );
$wp_object_cache->set_flush_number( 2, $wp_object_cache->global_flush_group );

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded.
echo json_encode( [
	'refreshed' => apply_filters( 'wp_rtc_daemon_refresh_runtime_cache', null ),
	'site'      => $wp_object_cache->get_blog_flush_number(),
	'global'    => $wp_object_cache->get_global_flush_number(),
] );

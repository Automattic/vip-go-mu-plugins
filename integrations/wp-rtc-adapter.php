<?php
/**
 * WordPress VIP adapter for the Real-Time Collaboration plugin.
 *
 * @package Automattic\VIP\Integrations
 */

namespace Automattic\VIP\Integrations;

/**
 * Connects the Real-Time Collaboration plugin to the VIP platform.
 *
 * Based on the plugin's own example: https://github.com/WordPress/real-time-collaboration/blob/v0.2.1/examples/wpvip/wp-rtc-wpvip.php
 *
 * @private
 */
function register_wp_rtc_adapter(): void {
	// The sync daemon authenticates with the WordPress login cookie, so the socket must be on the
	// wp-admin host. The edge recognizes WebSocket upgrades under /_ws/, with the trailing slash.
	// The daemon runs as one site, so on multisite return no URL. The plugin then uses polling.
	add_filter( 'wp_rtc_websocket_url', fn () => is_multisite() ? '' : 'wss://' . wp_parse_url( admin_url(), PHP_URL_HOST ) . '/_ws/' );

	// WP-CLI can see HTTP site URLs behind the TLS proxy. Accept the HTTPS origins of those same
	// hosts. Never trust the host of the request.
	add_filter( 'wp_rtc_websocket_allowed_origins', fn ( $origins ) => array_unique( array_merge( $origins, str_replace( 'http://', 'https://', $origins ) ) ) );

	// Every connection reaches the daemon from the nginx beside it, so a limit per address would
	// count the whole site as one address.
	add_filter( 'wp_rtc_websocket_max_connections_per_ip', fn () => PHP_INT_MAX );

	// Share metric names with the Node.js collaboration server, so dashboards and alerts read both.
	add_filter( 'wp_rtc_metrics_prefix', fn () => 'wpvip_rtc' );

	// The Memcached drop-in remembers its flush numbers outside the runtime cache. Forget them too,
	// or the daemon keeps reading keys from before a flush. The plugin then flushes the runtime cache.
	add_filter( 'wp_rtc_daemon_refresh_runtime_cache', function ( $refreshed ) {
		global $wp_object_cache;

		if ( property_exists( $wp_object_cache, 'flush_number' ) ) {
			$wp_object_cache->flush_number        = [];
			$wp_object_cache->global_flush_number = null;
		}

		return $refreshed;
	} );

	// The daemon is long-running and must read its own writes, so send its reads to the primary.
	add_action( 'wp_rtc_daemon_starting', function () {
		global $wpdb;

		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
		if ( method_exists( $wpdb, 'ex_mysql_connect_timeout' ) ) {
			$wpdb->ex_mysql_connect_timeout( 2 );
		}
	} );

	// The platform decides that collaboration is on and uses the socket. If a site could turn it
	// off, the daemon would exit on every start.
	add_filter( 'pre_option_wp_rtc_enabled', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_option_wp_rtc_transport', fn () => 'websocket', PHP_INT_MAX );

	// The plugin adds its settings page at priority 10.
	add_action( 'admin_menu', function () {
		remove_submenu_page( 'options-general.php', 'wp-rtc' );
	}, 11 );
}

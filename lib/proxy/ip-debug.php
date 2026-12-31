<?php

namespace Automattic\VIP\Proxy;

require_once __DIR__ . '/ip-forward.php';

/**
 * Print how the site sees the current request's IP address, as plain text.
 *
 * @param bool $is_proxied Whether the request came through the Automattic proxy, which adds internal details.
 */
function render_ip_debug( bool $is_proxied ): void {
	render_server_vars( [ 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_TRUE_CLIENT_IP', 'HTTP_CF_CONNECTING_IP' ] );

	if ( $is_proxied ) {
		// Documented as an HMAC with an empty key, so that it can be reproduced for comparison.
		$hash = fn( string $key ): string => '' === $key ? 'undefined' : hash_hmac( 'sha256', $key, '' ) . ' (hashed)';

		echo PHP_EOL . 'Note: Everything below is for Automattic use only.' . PHP_EOL . PHP_EOL;
		render_server_vars( [ 'HTTPS', 'SERVER_PORT', 'REMOTE_ADDR_ORIG', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_PORT', 'HTTP_X_IP_TRAIL' ] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only output as a hash.
		echo 'HTTP_X_VIP_PROXY_VERIFICATION: ' . esc_html( $hash( $_SERVER['HTTP_X_VIP_PROXY_VERIFICATION'] ?? '' ) ) . PHP_EOL;
		echo 'WPCOM_VIP_PROXY_VERIFICATION: ' . esc_html( $hash( _get_wpcom_vip_proxy_verification() ?? '' ) ) . PHP_EOL;
	}
}

function render_server_vars( array $names ): void {
	foreach ( $names as $name ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Shown as received, escaped on output.
		echo esc_html( $name . ': ' . ( $_SERVER[ $name ] ?? 'undefined' ) ) . PHP_EOL;
	}
}

<?php

namespace Automattic\VIP\Utils;

/**
 * Reads the tokens that the platform gives to the site to call VIP services, in `VIP_SERVICES_AUTH_TOKENS`.
 */
class Service_Tokens {
	/**
	 * @param string $service Name of the service, like `vip-auth-2fa-code`.
	 *
	 * @return array{url: string, token: string}|null The URL, without a trailing slash, and the token of the service.
	 *                                                Null if either is missing.
	 */
	public static function get_for_site( string $service ): ?array {
		if ( ! defined( 'VIP_SERVICES_AUTH_TOKENS' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How the platform provides the tokens.
		$tokens = json_decode( (string) base64_decode( (string) constant( 'VIP_SERVICES_AUTH_TOKENS' ) ), true );
		$url    = $tokens['site'][ $service ]['url'] ?? null;
		$token  = $tokens['site'][ $service ]['token'] ?? null;

		if ( ! is_string( $url ) || '' === $url || ! is_string( $token ) || '' === $token ) {
			return null;
		}

		return [
			'url'   => rtrim( $url, '/' ),
			'token' => $token,
		];
	}
}

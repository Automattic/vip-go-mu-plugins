<?php

namespace Automattic\VIP\Tests;

use function Automattic\VIP\Proxy\render_ip_debug;

require_once __DIR__ . '/class-ip-forward-test-base.php';
require_once __DIR__ . '/../../../lib/proxy/ip-debug.php';

class IP_Debug_Test extends IP_Forward_Test_Base {
	const PROXY_VERIFICATION_KEY = 'configured-key';

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_VIP_PROXY_VERIFICATION'] );
		parent::tearDown();
	}

	private function render( bool $is_proxied ): string {
		ob_start();
		render_ip_debug( $is_proxied );
		return ob_get_clean();
	}

	public function test__internal_details_only_for_proxied_requests(): void {
		$_SERVER['HTTP_X_VIP_PROXY_VERIFICATION'] = 'submitted-key';

		$public = $this->render( false );
		$this->assertStringContainsString( 'REMOTE_ADDR: ' . self::DEFAULT_REMOTE_ADDR . PHP_EOL, $public );
		$this->assertStringNotContainsString( 'REMOTE_ADDR_ORIG', $public );
		$this->assertStringNotContainsString( 'VERIFICATION', $public );

		$proxied = $this->render( true );
		$this->assertStringStartsWith( $public, $proxied );
		$this->assertStringContainsString( 'REMOTE_ADDR_ORIG', $proxied );
		$this->assertStringContainsString( 'HTTP_X_VIP_PROXY_VERIFICATION: ' . hash_hmac( 'sha256', 'submitted-key', '' ), $proxied );
		$this->assertStringContainsString( 'WPCOM_VIP_PROXY_VERIFICATION: ' . hash_hmac( 'sha256', 'configured-key', '' ), $proxied );
	}
}

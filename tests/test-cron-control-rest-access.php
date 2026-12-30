<?php

use Automattic\WP\Cron_Control\Events;

class Cron_Control_REST_Access_Test extends WP_UnitTestCase {
	/**
	 * Load the real Cron Control plugin without changing the rest of the suite's cron hooks.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cron_control_does_not_expose_rest_routes(): void {
		global $wp_rest_server;

		require_once dirname( __DIR__ ) . '/cron/cron-control/cron-control.php';

		$this->assertTrue( class_exists( Events::class ) );

		$wp_rest_server = null;
		$routes         = rest_get_server()->get_routes();
		$this->assertArrayNotHasKey( '/cron-control/v1/events', $routes );
		$this->assertArrayNotHasKey( '/cron-control/v1/event', $routes );
	}
}

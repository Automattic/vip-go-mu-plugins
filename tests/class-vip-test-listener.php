<?php

use Automattic\Test\Constant_Mocker;
use Automattic\VIP\Support_User\User;
use PHPUnit\Framework\Test;
use PHPUnit\Framework\TestListener;
use PHPUnit\Framework\TestSuite;
use Yoast\PHPUnitPolyfills\TestListeners\TestListenerDefaultImplementation;

class VIP_Test_Listener implements TestListener {
	use TestListenerDefaultImplementation;

	private static $hooks_saved = [];
	private static $globals     = [ 'wp_actions', 'wp_filters', 'wp_current_filter' ];
	private static $server      = [];

	/** Request-scoped state that production discards with the request, while the suite shares one process. */
	private const REQUEST_STATE = [
		User::class => [ 'validated_super_admin_rows', 'failed_super_admin_reads', 'seen_super_admin_logins', 'requested_super_admin_grants', 'requested_super_admin_revocations', 'held_super_admin_write_locks' ],
	];

	public function startTestSuite( TestSuite $suite ): void {
		$this->backup_hooks();
	}

	public function endTestSuite( TestSuite $suite ): void {
		$this->restore_hooks();
	}

	public function startTest( Test $test ): void {
		self::$server = $_SERVER;
		Constant_Mocker::clear();
	}

	public function endTest( Test $test, float $time ): void {
		// Request state and mocked constants never leak into the next test, whatever order the tests run in.
		$_SERVER = self::$server;
		Constant_Mocker::clear();
		// Locks are held by the database session, which outlives the rolled-back test transaction.
		User::release_super_admin_write_locks();
		$this->reset_request_state();
	}

	private function reset_request_state(): void {
		foreach ( self::REQUEST_STATE as $class => $properties ) {
			$reflection = new \ReflectionClass( $class );

			foreach ( $properties as $property ) {
				$reflection->getProperty( $property )->setValue( null, [] );
			}
		}
	}

	private function backup_hooks(): void {
		self::$hooks_saved['wp_filter'] = [];

		foreach ( $GLOBALS['wp_filter'] as $hook_name => $hook_object ) {
			self::$hooks_saved['wp_filter'][ $hook_name ] = clone $hook_object;
		}

		foreach ( self::$globals as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				self::$hooks_saved[ $key ] = $GLOBALS[ $key ];
			}
		}
	}

	private function restore_hooks(): void {
		if ( isset( self::$hooks_saved['wp_filter'] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['wp_filter'] = [];

			foreach ( self::$hooks_saved['wp_filter'] as $hook_name => $hook_object ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$GLOBALS['wp_filter'][ $hook_name ] = clone $hook_object;
			}
		}

		foreach ( self::$globals as $key ) {
			if ( isset( self::$hooks_saved[ $key ] ) ) {
				$GLOBALS[ $key ] = self::$hooks_saved[ $key ];
			}
		}
	}
}

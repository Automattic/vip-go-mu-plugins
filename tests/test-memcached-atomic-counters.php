<?php

use Automattic\Memcached\Memcached_Adapter;
use PHPUnit\Framework\TestCase;

class Test_Memcached_Atomic_Counters extends TestCase {
	private Memcached_Adapter $adapter;
	private string $group;
	private string $key;

	protected function setUp(): void {
		parent::setUp();

		$server = getenv( 'VIP_TEST_MEMCACHED_SERVER' );
		if ( ! $server || ! extension_loaded( 'memcached' ) ) {
			if ( getenv( 'VIP_TEST_REQUIRE_SHARED_CACHE' ) ) {
				self::fail( 'Shared-cache CI requires a Memcached server and the memcached extension.' );
			}
			self::markTestSkipped( 'Requires a Memcached server and the memcached extension.' );
		}

		require_once __DIR__ . '/../drop-ins/wp-memcached/includes/adapter-interface.php';
		require_once __DIR__ . '/../drop-ins/wp-memcached/includes/memcached-adapter.php';

		$this->group   = 'atomic-counter-test';
		$this->key     = 'atomic-counter-test-' . bin2hex( random_bytes( 16 ) );
		$this->adapter = new Memcached_Adapter( [ 'default' => [ $server ] ] );
	}

	protected function tearDown(): void {
		if ( isset( $this->adapter ) ) {
			$this->adapter->delete( $this->key, $this->group );
		}

		parent::tearDown();
	}

	public function test_initializes_a_missing_counter_at_one(): void {
		self::assertSame( [ 'status' => 'missing' ], $this->adapter->get_with_status( $this->key, $this->group ) );
		self::assertSame( 1, $this->adapter->increment_or_add( $this->key, $this->group, 60 ) );
		self::assertSame( 2, $this->adapter->increment_or_add( $this->key, $this->group, 60 ) );
	}

	public function test_retries_when_another_client_initializes_the_missing_counter(): void {
		$servers             = [ 'default' => [ getenv( 'VIP_TEST_MEMCACHED_SERVER' ) ] ];
		$adapter             = new class( $servers ) extends Memcached_Adapter {
			public int|false $competing_count = false;
			public Memcached_Adapter $competitor;

			public function add_with_status( string $key, string $group, mixed $data, int $expiration ): string {
				// Put the competing charge between the first client's miss and add.
				$this->competing_count = $this->competitor->increment_or_add( $key, $group, $expiration );

				return parent::add_with_status( $key, $group, $data, $expiration );
			}
		};
		$adapter->competitor = $this->adapter;

		self::assertSame( 2, $adapter->increment_or_add( $this->key, $this->group, 60 ) );
		self::assertSame( 1, $adapter->competing_count );
		self::assertSame( 2, $this->adapter->get_with_status( $this->key, $this->group )['value'] );
	}

	public function test_increments_a_legacy_integer_without_replacing_its_expiry(): void {
		self::assertTrue( $this->adapter->add( $this->key, $this->group, 7, 3 ) );
		self::assertSame( 8, $this->adapter->increment_or_add( $this->key, $this->group, 0 ) );

		$deadline = hrtime( true ) + 6_000_000_000;
		do {
			$entry = $this->adapter->get_with_status( $this->key, $this->group );
			if ( 'found' !== $entry['status'] ) {
				break;
			}
			usleep( 50_000 );
		} while ( hrtime( true ) < $deadline );

		self::assertSame( [ 'status' => 'missing' ], $entry );
	}

	public function test_reports_backend_errors_instead_of_cache_misses(): void {
		$group   = 'atomic-counter-test-no-servers';
		$adapter = new Memcached_Adapter( [
			'default' => [],
			$group    => [],
		] );

		self::assertSame( [ 'status' => 'error' ], $adapter->get_with_status( $this->key, $group ) );
		self::assertSame( 'error', $adapter->add_with_status( $this->key, $group, 1, 60 ) );
		self::assertFalse( $adapter->increment_or_add( $this->key, $group, 60 ) );
	}
}

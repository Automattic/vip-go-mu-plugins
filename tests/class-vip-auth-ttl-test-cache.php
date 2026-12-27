<?php

/**
 * Cache boundary with a controlled clock; production limiter functions remain real.
 */
class VIP_Auth_TTL_Test_Cache extends WP_Object_Cache {
	public $now         = 0;
	public $expirations = [];
	public $timed_group = CACHE_GROUP_LOGIN_LIMIT;
	public $failed_increment_key;

	public function supports_atomic_counters( string $group ): bool {
		return CACHE_GROUP_LOST_PASSWORD_LIMIT === $group;
	}

	public function get_atomic_counter_prefix( string $group ): string|false {
		return '1:';
	}

	public function get_with_status( string $key, string $group ): array {
		$value = $this->get( $key, $group, true, $found );
		if ( ! $found ) {
			return [ 'status' => 'missing' ];
		}

		return [
			'status' => 'found',
			'value'  => $value,
		];
	}

	public function increment_or_add( string $key, string $group, int $expiration ): int|false {
		if ( $key === $this->failed_increment_key ) {
			return false;
		}

		if ( $this->add( $key, 1, $group, $expiration ) ) {
			return 1;
		}

		return $this->incr( $key, 1, $group );
	}

	public function add_with_status( string $key, string $group, mixed $data, int $expiration ): string {
		return $this->add( $key, $data, $group, $expiration ) ? 'stored' : 'conflict';
	}

	/**
	 * Record expiry only when a counter is initially added.
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		$result = parent::add( $key, $data, $group, $expire );
		if ( $result && $this->timed_group === $group ) {
			$this->expirations[ $key ] = $expire ? $this->now + $expire : PHP_INT_MAX;
		}
		return $result;
	}

	/**
	 * Record expiry of lockout writes.
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		if ( $this->timed_group === $group ) {
			$this->expirations[ $key ] = $expire ? $this->now + $expire : PHP_INT_MAX;
		}
		return parent::set( $key, $data, $group, $expire );
	}

	/**
	 * Expire entries against the controlled clock before returning cached values.
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		if ( $this->timed_group === $group && isset( $this->expirations[ $key ] ) && $this->now >= $this->expirations[ $key ] ) {
			parent::delete( $key, $group );
		}
		return parent::get( $key, $group, $force, $found );
	}
}

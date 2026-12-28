<?php

/**
 * Cache boundary with a controlled clock; production limiter functions remain real.
 */
class VIP_Auth_TTL_Test_Cache extends WP_Object_Cache {
	public $now         = 0;
	public $expirations = [];
	public $timed_group = CACHE_GROUP_LOGIN_LIMIT;
	public $failed_increment_key;
	public $failed_add_key;

	public function incr( $key, $offset = 1, $group = 'default' ) {
		if ( $key === $this->failed_increment_key ) {
			return false;
		}

		$this->expire_entry( $key, $group );
		return parent::incr( $key, $offset, $group );
	}

	/**
	 * Record expiry only when a counter is initially added.
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		if ( $key === $this->failed_add_key ) {
			return false;
		}

		$this->expire_entry( $key, $group );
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
		$this->expire_entry( $key, $group );
		return parent::get( $key, $group, $force, $found );
	}

	private function expire_entry( $key, $group ) {
		if ( $this->timed_group === $group && isset( $this->expirations[ $key ] ) && $this->now >= $this->expirations[ $key ] ) {
			parent::delete( $key, $group );
			unset( $this->expirations[ $key ] );
		}
	}
}

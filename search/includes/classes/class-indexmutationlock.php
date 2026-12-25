<?php

namespace Automattic\VIP\Search;

/**
 * Serialize short index mutations, including setup's DELETE/PUT, with the final
 * identity check and activation. Never hold a lock for a whole content sync.
 * The unique option_name arbitrates across workers even without object cache.
 */
final class IndexMutationLock {
	private const KEY    = 'vip_search_index_mutation_lock';
	private static $held = [];

	public static function run( callable $operation, bool $global = false ) {
		$release = self::acquire( $global );
		if ( is_wp_error( $release ) ) {
			return $release;
		}
		try {
			return $operation();
		} finally {
			$release();
		}
	}

	/** @return \Closure|\WP_Error Release callback, or an error if another worker owns the lock. */
	public static function acquire( bool $global = false ) {
		global $wpdb;

		// The ES transport takes the current blog lock. Reserve it before a global
		// DELETE too, so contention on the subsite cannot prevent its matching PUT.
		if ( $global && is_multisite() ) {
			$local = self::acquire_table( $wpdb->options );
			if ( is_wp_error( $local ) ) {
				return $local;
			}
			$network = self::acquire_table( $wpdb->get_blog_prefix( get_main_site_id() ) . 'options' );
			if ( is_wp_error( $network ) ) {
				$local();
				return $network;
			}
			return static function () use ( $local, $network ) {
				$network();
				$local();
			};
		}
		return self::acquire_table( $wpdb->options );
	}

	private static function acquire_table( string $table ) {
		global $wpdb;

		// Version changes call through to the same guarded ES transport.
		if ( isset( self::$held[ $table ] ) ) {
			return static function () {};
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic operations on the options table supplied by wpdb.
		$token = time() . ':' . wp_generate_uuid4();
		$added = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			self::KEY, $token
		) );
		if ( 0 === $added ) {
			// Recover after a killed process. A normal operation takes only a few ES round trips.
			$added = $wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, %s, 1) AS UNSIGNED) < %d",
				$token, self::KEY, ':', time() - 15 * MINUTE_IN_SECONDS
			) );
		}
		if ( 1 !== $added ) {
			return new \WP_Error( 'es-index-busy', 'Could not acquire the Search index mutation lock. Retry after the current operation finishes.' );
		}

		self::$held[ $table ] = $token;
		return static function () use ( $wpdb, $table, $token ) {
			if ( ( self::$held[ $table ] ?? null ) !== $token ) {
				return;
			}
			unset( self::$held[ $table ] );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE option_name = %s AND option_value = %s", self::KEY, $token ) );
		};
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

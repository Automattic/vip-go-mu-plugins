<?php

namespace Automattic\VIP\Search\Commands;

use Automattic\VIP\Search\IndexMutationLock;
use Automattic\VIP\Search\Search;
use WP_CLI;
use WP_Error;

/** Hold one lock from before EP resolves the DELETE target until after the PUT. */
final class SetupGuard {
	private $search;
	private $selected = [];
	private $active   = [];
	private $release;

	public function __construct( Search $search, array $explicit_versions ) {
		$this->search = $search;
		foreach ( $explicit_versions as $indexable ) {
			$this->selected[ $indexable->slug ] = $search->versioning->get_current_version_number( $indexable );
			$this->active[ $indexable->slug ]   = $search->versioning->get_active_version( $indexable );
		}
	}

	public function attach() {
		add_filter( 'ep_skip_index_reset', [ $this, 'before_reset' ], PHP_INT_MAX, 2 );
		add_action( 'ep_sync_put_mapping', [ $this, 'release' ], PHP_INT_MIN, 0 );
	}

	/** EP's standalone command resolves the name separately for DELETE and PUT. */
	public function attach_standalone() {
		add_filter( 'ep_index_name', [ $this, 'before_name' ], PHP_INT_MIN, 3 );
		add_action( 'ep_cli_put_mapping', [ $this, 'release' ], PHP_INT_MIN, 0 );
	}

	public function before_name( $name, $blog_id, $indexable ) {
		if ( ! $this->release ) {
			$result = $this->lock_target( $indexable );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
		}
		return $name;
	}

	public function before_reset( $skip, $meta ) {
		if ( $skip ) {
			return $skip;
		}
		$indexable = $this->search->indexables->get( $meta['current_sync_item']['indexable'] );
		$result    = $this->lock_target( $indexable );
		if ( is_wp_error( $result ) ) {
			if ( ( get_option( 'ep_index_meta', [] )['start_time'] ?? null ) === $meta['start_time'] ) {
				\ElasticPress\IndexHelper::factory()->clear_index_meta();
			}
			WP_CLI::error( $result->get_error_message() );
		}
		return false;
	}

	public function lock_target( $indexable ) {
		$release = IndexMutationLock::acquire( (bool) $indexable->global );
		if ( is_wp_error( $release ) ) {
			return $release;
		}
		$this->release = $release;
		$versions      = $this->search->versioning;
		$selected      = $this->selected[ $indexable->slug ] ?? null;
		if ( ! $versions->versions_are_current( $indexable )
			|| ( null !== $selected && ( is_wp_error( $selected )
				|| $selected !== $versions->get_current_version_number( $indexable )
				|| $this->active[ $indexable->slug ] !== $versions->get_active_version( $indexable ) ) ) ) {
			$this->release();
			return new WP_Error( 'es-setup-changed', 'Index versions changed before setup. Check the active version and retry.' );
		}
		return true;
	}

	public function release() {
		if ( $this->release ) {
			( $this->release )();
			$this->release = null;
		}
	}

	public function reset() {
		remove_filter( 'ep_index_name', [ $this, 'before_name' ], PHP_INT_MIN );
		remove_action( 'ep_cli_put_mapping', [ $this, 'release' ], PHP_INT_MIN );
		remove_filter( 'ep_skip_index_reset', [ $this, 'before_reset' ], PHP_INT_MAX );
		remove_action( 'ep_sync_put_mapping', [ $this, 'release' ], PHP_INT_MIN );
		$this->release();
	}
}

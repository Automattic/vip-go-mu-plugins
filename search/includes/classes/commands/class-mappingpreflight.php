<?php

namespace Automattic\VIP\Search\Commands;

use Automattic\VIP\Search\IndexMapping;
use Automattic\VIP\Search\IndexMutationLock;
use Automattic\VIP\Search\Search;
use ElasticPress\Elasticsearch;
use WP_CLI;
use WP_Error;

/**
 * Scoped to one ordinary vip-search index invocation. Never rebuild during document sync.
 */
class MappingPreflight {
	private $search;
	private $inspector;
	private $partial;
	private $pending = [];
	private $builds  = [];
	private $totals;
	private $start;
	private $slug;
	private $restricted    = [];
	private $original_args = [];
	private $pagination    = [];
	private $sync_id;
	private $building = [];

	// These hooks run inside WordPress after EP's own argument filters. Only
	// inspect queries tagged with EP's sync ID, including the verification reads.
	private const WP_FILTERS = [
		'parse_query'            => 'post',
		'pre_get_posts'          => 'post',
		'posts_search'           => 'post',
		'posts_where'            => 'post',
		'posts_join'             => 'post',
		'posts_where_paged'      => 'post',
		'posts_join_paged'       => 'post',
		'posts_groupby'          => 'post',
		'posts_orderby'          => 'post',
		'posts_distinct'         => 'post',
		'post_limits'            => 'post',
		'posts_fields'           => 'post',
		'posts_where_request'    => 'post',
		'posts_join_request'     => 'post',
		'posts_groupby_request'  => 'post',
		'posts_orderby_request'  => 'post',
		'posts_distinct_request' => 'post',
		'post_limits_request'    => 'post',
		'posts_fields_request'   => 'post',
		'posts_clauses_request'  => 'post',
		'posts_request_ids'      => 'post',
		'found_posts_query'      => 'post',
		'posts_clauses'          => 'post',
		'posts_request'          => 'post',
		'posts_pre_query'        => 'post',
		'posts_results'          => 'post',
		'the_posts'              => 'post',
		'found_posts'            => 'post',
		'parse_term_query'       => 'term',
		'pre_get_terms'          => 'term',
		'get_terms_args'         => 'term',
		'list_terms_exclusions'  => 'term',
		'get_terms_fields'       => 'term',
		'terms_clauses'          => 'term',
		'terms_pre_query'        => 'term',
		'parse_comment_query'    => 'comment',
		'pre_get_comments'       => 'comment',
		'comments_clauses'       => 'comment',
		'comments_pre_query'     => 'comment',
		'the_comments'           => 'comment',
	];

	// These run inside query_db(), after the CLI selection filters. A restriction
	// here can affect both the sync and its verification query in exactly the same way.
	private const DB_FILTERS = [
		'ep_post_query_db_args'              => 'post',
		'ep_index_posts_args'                => 'post',
		'ep_term_query_db_args'              => 'term',
		'ep_term_all_query_db_args'          => 'term',
		'ep_comment_query_db_args'           => 'comment',
		'ep_comment_all_query_db_args'       => 'comment',
		'ep_user_query_db_args'              => 'user',
		'ep_user_pre_query_db_results'       => 'user',
		'ep_user_query_db_sql'               => 'user',
		'ep_user_query_db_count_objects_sql' => 'user',
	];

	public function __construct( Search $search, array $args, ?IndexMapping $inspector = null ) {
		$this->search    = $search;
		$this->inspector = $inspector ?? new IndexMapping( Elasticsearch::factory() );
		$this->partial   = (bool) array_intersect( array_keys( $args ), [
			'include',
			'post-ids',
			'post-type',
			'offset',
			'upper-limit-object-id',
			'lower-limit-object-id',
		] );
	}

	public function attach() {
		add_filter( 'ep_index_meta', [ $this, 'prepare' ], PHP_INT_MAX );
		add_filter( 'pre_update_option_ep_last_cli_index', [ $this, 'capture_totals' ], PHP_INT_MAX );
		add_filter( 'ep_cli_index_args', [ $this, 'filter_batch' ], PHP_INT_MAX );
		add_action( 'ep_pre_cli_index', [ $this, 'before_batch' ], PHP_INT_MAX, 3 );
		foreach ( self::WP_FILTERS as $hook => $slug ) {
			add_filter( $hook, [ $this, 'remember_query' ], PHP_INT_MIN, 3 );
			add_filter( $hook, [ $this, 'compare_query' ], PHP_INT_MAX );
		}
		foreach ( self::DB_FILTERS as $hook => $slug ) {
			add_filter( $hook, [ $this, 'remember_scope' ], PHP_INT_MIN );
			add_filter( $hook, [ $this, 'compare_scope' ], PHP_INT_MAX );
		}
	}

	public function remember_query( $value, $query = null, $args = null ) {
		$hook = current_filter();
		// Actions receive a mutable query object. Snapshot its variables, not the object.
		$vars = $value->query_vars ?? $query->query_vars ?? $args;
		if ( 'get_terms_args' === $hook ) {
			$vars = $value;
		} elseif ( 'list_terms_exclusions' === $hook || 'get_terms_fields' === $hook ) {
			$vars = $query;
		}
		$expected = null;
		if ( isset( $vars['ep_sync_id'] ) ) {
			$expected = $value->query_vars ?? $value;
			// Account for EP's own late pagination and ordering callbacks.
			if ( 'posts_where' === $hook && ! empty( $vars['ep_indexing_advanced_pagination'] ) ) {
				$post = $this->search->indexables->get( 'post' );
				if ( $post instanceof \ElasticPress\Indexable\Post\Post ) {
					$expected = $post->bulk_indexing_filter_posts_where( $value, $query );
				}
			} elseif ( 'terms_clauses' === $hook ) {
				$expected['orderby'] = 'ORDER BY t.term_id';
			}
			// A null value is meaningful on the pre-query short-circuit filters.
			$expected = [ 'value' => $expected ];
		}
		$this->original_args[ $hook ][] = $expected;
		return $value;
	}

	public function compare_query( $value ) {
		$hook     = current_filter();
		$expected = array_pop( $this->original_args[ $hook ] );
		if ( null !== $expected && ( $value->query_vars ?? $value ) !== $expected['value'] ) {
			$this->restricted[ self::WP_FILTERS[ $hook ] ] = true;
		}
		return $value;
	}

	public function remember_scope( $args ) {
		$this->original_args[ current_filter() ][] = $args;
		return $args;
	}

	public function compare_scope( $args ) {
		$hook     = current_filter();
		$original = array_pop( $this->original_args[ $hook ] );
		// The bundled Protected Content feature includes password-protected posts.
		if ( 'post' === self::DB_FILTERS[ $hook ] && array_key_exists( 'has_password', $args ) && null === $args['has_password'] ) {
			$original['has_password'] = null;
		}
		// Priming and cache flags do not change the selection.
		$effective = $args;
		if ( is_array( $args ) && is_array( $original ) ) {
			foreach ( [ 'cache_results', 'update_post_meta_cache', 'update_post_term_cache', 'update_term_meta_cache', 'update_comment_meta_cache' ] as $key ) {
				unset( $original[ $key ], $effective[ $key ] );
			}
		}
		if ( $effective !== $original ) {
			$this->restricted[ self::DB_FILTERS[ $hook ] ] = true;
		}
		return $args;
	}

	private static function marker( string $name ): string {
		return 'vip_search_pending_mapping_' . md5( $name );
	}

	/** Check all targets before allocating any inactive versions. */
	public function plan( array $stack ) {
		$targets    = [];
		$versioning = $this->search->versioning;
		foreach ( $stack as $item ) {
			$indexable = $this->search->indexables->get( $item['indexable'] );
			if ( ! $indexable ) {
				return new WP_Error( 'es-mapping-preflight', 'Unregistered indexable in the ElasticPress sync stack.' );
			}
			$result = $this->inspector->inspect( $indexable );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$name = $result['index'];
			// A previous create may have stopped between PUT and the first successful full sync.
			$marker = get_option( self::marker( $name ) );
			$retry  = $marker && ( 'creating' === $marker || ( $result['uuid'] ?? null ) === $marker );
			if ( ! $retry && 'compatible' === $result['status'] ) {
				continue;
			}
			if ( $retry && 'unknown' === $result['status'] ) {
				return new WP_Error( 'es-unverified-mapping', "Cannot verify the new mapping for $name. Check the expected query fields before retrying." );
			}
			if ( ! $retry && 'unknown' === $result['status'] ) {
				WP_CLI::warning( "Unrecognized mapping for $name. Keeping the existing index." );
				continue;
			}
			$active = $versioning->get_active_version_number( $indexable );
			if ( is_wp_error( $active ) || $versioning->get_current_version_number( $indexable ) !== $active ) {
				return new WP_Error( 'es-mapping-preflight', "Cannot identify an active {$indexable->slug} version. Check wp vip-search index-versions list {$indexable->slug}." );
			}
			if ( is_multisite() && $indexable->global ) {
				return new WP_Error( 'es-shared-index', "Cannot automatically build shared index $name from a subsite. Review network-wide role coverage first." );
			}
			if ( 'incompatible' === $result['status'] ) {
				$details = implode( ', ', $result['reasons'] );
				return new WP_Error( 'es-mapping-preflight', "Incompatible mapping for $name ($details). Review custom mappings before rebuilding." );
			}
			if ( $this->partial || ! empty( $this->restricted[ $indexable->slug ] ) ) {
				return new WP_Error( 'es-mapping-preflight', "Cannot populate or repair $name from a subset. Run wp vip-search index --indexables={$indexable->slug} without content filters." );
			}
			if ( defined( 'VIP_ELASTICSEARCH_MIGRATION_IN_PROGRESS' ) && VIP_ELASTICSEARCH_MIGRATION_IN_PROGRESS ) {
				return new WP_Error( 'es-mapping-preflight', "Cannot create or repair $name while writes are mirrored to another cluster." );
			}
			if ( 'dynamic' === $result['status'] && ( $result['aliases'] || Search::is_network_mode() || $versioning->get_inactive_versions( $indexable ) ) ) {
				return new WP_Error( 'es-mapping-preflight', "Dynamic mapping on $name. Review wp vip-search index-versions list {$indexable->slug} and network aliases before rebuilding." );
			}
			$targets[ $name ] = [
				'indexable' => $indexable,
				'active'    => $active,
				'expected'  => $item['found_items'],
				'source'    => $result,
			];
			$valid            = $this->check_scope( $targets[ $name ] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		return $targets;
	}

	/** The initial stack already incorporates EP's filtered CLI query arguments. */
	public function prepare( $meta ) {
		$this->slug = null;
		$targets    = $this->plan( $meta['sync_stack'] );
		if ( is_wp_error( $targets ) ) {
			WP_CLI::error( $targets->get_error_message() );
		}
		foreach ( $targets as $build ) {
			$this->pending[ $build['indexable']->slug ] = $build;
		}
		$this->start = $meta['start_time'];
		return $meta;
	}

	/** Detect filtered subsets and failed COUNTs that EP silently casts to zero. */
	private function check_scope( $build ) {
		global $wpdb;

		$name = $build['source']['index'];
		// EP memoizes nonzero post counts by normalized args for the lifetime of this process.
		$db    = $build['indexable']->query_db( [
			'per_page'      => 1,
			'ep_sync_id'    => wp_generate_uuid4(),
			'cache_results' => false,
		] );
		$total = $db['total_objects'] ?? null;
		if ( ! empty( $this->restricted[ $build['indexable']->slug ] ) || $wpdb->last_error || ! is_numeric( $total ) || ! is_array( $db['objects'] ?? null )
			|| ! is_numeric( $build['expected'] ) || (int) $total !== (int) $build['expected']
			|| ( 0 === (int) $total ) !== empty( $db['objects'] ) ) {
			return new WP_Error( 'es-incomplete-scope', "Cannot confirm full database scope for $name. Check database errors and indexing filters." );
		}
		if ( 0 === (int) $total && 'dynamic' === $build['source']['status'] ) {
			return new WP_Error( 'es-unsafe-empty', "Cannot automatically replace $name with an empty index. Verify its contents manually." );
		}
		return true;
	}

	/** EP supplies the indexable here, then passes only the arguments to ep_cli_index_args. */
	public function before_batch( $meta, $start, $indexable ) {
		$this->slug       = $indexable->slug;
		$this->sync_id    = $meta['start_time'] ?? null;
		$offset           = $indexable->support_indexing_advanced_pagination && 'offset' !== ( $meta['pagination_method'] ?? null ) ? 0 : ( $meta['offset'] ?? 0 );
		$this->pagination = [ 'offset' => $offset ];
		if ( ! empty( $meta['current_sync_item']['last_processed_object_id'] ) ) {
			$this->pagination['ep_indexing_last_processed_object_id'] = $meta['current_sync_item']['last_processed_object_id'];
		}
	}

	public function filter_batch( $args ) {
		$result = $this->check_args( $args );
		if ( is_wp_error( $result ) ) {
			// EP has written its progress record by now. Never clear another run's record.
			if ( ( get_option( 'ep_index_meta', [] )['start_time'] ?? null ) === $this->start ) {
				\ElasticPress\IndexHelper::factory()->clear_index_meta();
			}
			WP_CLI::error( $result->get_error_message() );
		}
		return $result;
	}

	/** Check the planning query and every real batch after the sync and CLI filters. */
	public function check_args( $args ) {
		$slug = $this->slug;
		if ( ! $slug || ( null !== $this->start && ! isset( $this->pending[ $slug ] ) && ! isset( $this->building[ $slug ] ) ) ) {
			return $args;
		}
		$scope = $args;
		unset( $scope['per_page'], $scope['ep_sync_id'] );
		$scope      = [ 'offset' => $scope['offset'] ?? 0 ] + $scope;
		$restricted = $scope !== $this->pagination || ( null !== $this->sync_id && ( $args['ep_sync_id'] ?? null ) !== $this->sync_id );
		if ( null === $this->start ) {
			if ( $restricted ) {
				$this->restricted[ $slug ] = true;
			}
			return $args;
		}
		if ( $restricted || ! empty( $this->restricted[ $slug ] ) ) {
			$this->restricted[ $slug ] = true;
			return new WP_Error( 'es-incomplete-scope', "Cannot build $slug from a filtered batch." );
		}
		if ( isset( $this->pending[ $slug ] ) ) {
			$build  = $this->pending[ $slug ];
			$result = IndexMutationLock::run( function () use ( $build ) {
				return $this->begin( $build );
			} );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			unset( $this->pending[ $slug ] );
			$this->building[ $slug ] = true;
		}
		return $args;
	}

	private function begin( $build ) {
		$indexable  = $build['indexable'];
		$versioning = $this->search->versioning;
		$name       = $build['source']['index'];
		$source     = $this->inspector->inspect( $indexable, true );
		if ( $source !== $build['source'] || ! $versioning->versions_are_current( $indexable ) ) {
			return new WP_Error( 'es-source-changed', "Index state changed while preparing $name. Retry indexing." );
		}
		if ( 'missing' === $source['status'] ) {
			$key = self::marker( $name );
			if ( 'creating' !== get_option( $key ) && ! update_option( $key, 'creating', false ) ) {
				return new WP_Error( 'es-marker-failed', "Could not track creation of $name." );
			}
			$target = $this->inspector->create_missing( $indexable );
		} elseif ( 'dynamic' !== $source['status'] ) {
			$target = $source;
		} else {
			$version = $versioning->add_version( $indexable, $this->inspector );
			if ( is_wp_error( $version ) ) {
				return $version;
			}
			$build['number'] = $version['number'];
			$set             = $versioning->set_current_version_number( $indexable, $build['number'] );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			$target = $version['target'];
		}
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( ! isset( $build['number'] ) ) {
			$key = self::marker( $name );
			if ( get_option( $key ) !== $target['uuid'] && ! update_option( $key, $target['uuid'], false ) ) {
				return new WP_Error( 'es-marker-failed', "Could not track verification of $name." );
			}
		}
		$build['target'] = $target;
		$this->builds[]  = $build;
		return true;
	}

	/** Capture this process's totals, never a previous or concurrent run's option. */
	public function capture_totals( $totals ) {
		$this->totals = $totals;
		return $totals;
	}

	/** Verify all creations and replacements before activating any of them. */
	public function finish() {
		if ( $this->pending ) {
			return new WP_Error( 'es-target-skipped', 'ElasticPress did not process every planned index.' );
		}
		if ( ! $this->builds ) {
			return true;
		}
		if ( 0 !== ( $this->totals['failed'] ?? null ) || ! empty( $this->totals['errors'] ) || ! empty( $this->totals['skipped'] ) ) {
			return new WP_Error( 'es-incomplete-sync', 'Incomplete indexing. Check newly created indices and inactive versions before retrying.' );
		}
		foreach ( $this->builds as $build ) {
			$valid = $this->check_scope( $build );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$valid = $this->inspector->verify_count( $build['target']['index'], $build['expected'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		// EP already cleared its progress marker. Fence setup and version mutations through cutover.
		return IndexMutationLock::run( function () {
			$versioning = $this->search->versioning;
			foreach ( $this->builds as $build ) {
				$indexable = $build['indexable'];
				if ( ! $versioning->versions_are_current( $indexable )
					|| $versioning->get_active_version_number( $indexable ) !== $build['active']
					|| $this->inspector->inspect( $indexable, true ) !== $build['target'] ) {
					return new WP_Error( 'es-target-changed', "Version or mapping changed for {$build['target']['index']}. Skipping activation." );
				}
				if ( isset( $build['number'] ) ) {
					$versioning->reset_current_version_number( $indexable );
					if ( $this->inspector->inspect( $indexable ) !== $build['source'] ) {
						return new WP_Error( 'es-source-changed', "Source index changed for {$indexable->slug}. Skipping activation." );
					}
				}
			}
			foreach ( $this->builds as $build ) {
				if ( ! isset( $build['number'] ) ) {
					$key = self::marker( $build['target']['index'] );
					if ( get_option( $key ) !== $build['target']['uuid'] || ! delete_option( $key ) ) {
						return new WP_Error( 'es-marker-failed', "Could not complete verification of {$build['target']['index']}." );
					}
					continue;
				}
				$result = $versioning->activate_version( $build['indexable'], $build['number'] );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			return true;
		} );
	}

	public function report() {
		foreach ( $this->builds as $build ) {
			$action = isset( $build['number'] ) ? 'Verified and activated' : 'Verified';
			WP_CLI::success( "$action {$build['target']['index']}." );
		}
	}

	public function reset() {
		remove_filter( 'ep_index_meta', [ $this, 'prepare' ], PHP_INT_MAX );
		remove_filter( 'pre_update_option_ep_last_cli_index', [ $this, 'capture_totals' ], PHP_INT_MAX );
		remove_filter( 'ep_cli_index_args', [ $this, 'filter_batch' ], PHP_INT_MAX );
		remove_action( 'ep_pre_cli_index', [ $this, 'before_batch' ], PHP_INT_MAX );
		foreach ( self::WP_FILTERS as $hook => $slug ) {
			remove_filter( $hook, [ $this, 'remember_query' ], PHP_INT_MIN );
			remove_filter( $hook, [ $this, 'compare_query' ], PHP_INT_MAX );
		}
		foreach ( self::DB_FILTERS as $hook => $slug ) {
			remove_filter( $hook, [ $this, 'remember_scope' ], PHP_INT_MIN );
			remove_filter( $hook, [ $this, 'compare_scope' ], PHP_INT_MAX );
		}
		foreach ( $this->builds as $build ) {
			if ( isset( $build['number'] ) ) {
				$this->search->versioning->reset_current_version_number( $build['indexable'] );
			}
		}
	}
}

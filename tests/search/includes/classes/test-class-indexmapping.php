<?php

namespace Automattic\VIP\Search;

use ElasticPress\Elasticsearch;
use ElasticPress\Indexable;
use WP_UnitTestCase;

require_once __DIR__ . '/../../../../search/search.php';
require_once __DIR__ . '/../../../../search/includes/classes/class-health.php';
require_once __DIR__ . '/../../../../search/elasticpress/elasticpress.php';
require_once __DIR__ . '/trait-es-http-mock.php';
require_once __DIR__ . '/../../../../search/includes/classes/commands/class-mappingpreflight.php';
require_once __DIR__ . '/../../../../search/includes/classes/commands/class-setupguard.php';
require_once __DIR__ . '/../../../../search/includes/classes/class-versioning.php';

class IndexMapping_Test extends WP_UnitTestCase {
	use ES_HTTP_Mock;

	private const NAME = 'vip-12-term-1';

	private function indexable() {
		$indexable       = $this->createMock( Indexable::class );
		$indexable->slug = 'term';
		$indexable->method( 'get_index_name' )->willReturn( self::NAME );
		$indexable->expects( self::never() )->method( 'delete_index' );
		$indexable->expects( self::never() )->method( 'index_exists' );
		return $indexable;
	}

	private function client( $response ) {
		$client = $this->createMock( Elasticsearch::class );
		$client->expects( self::once() )->method( 'remote_request' )
			->with( self::stringStartsWith( self::NAME . '?filter_path=' ), [ 'method' => 'GET' ], [], 'get_mapping' )
			->willReturn( $response );
		return new IndexMapping( $client );
	}

	public function test_only_exact_missing_index_is_creatable() {
		$indexable = $this->indexable();
		$indexable->expects( self::never() )->method( 'put_mapping' );
		$body = '{"error":{"type":"index_not_found_exception","index":"vip-12-term-1"}}';
		$this->assertSame( 'missing', $this->client( self::es_response( $body, 404 ) )->inspect( $indexable )['status'] );
		foreach ( [
			self::es_response( $body, 403 ),
			self::es_response( $body, 429 ),
			self::es_response( $body, 500 ),
			self::es_response( 'Not found', 404 ),
			self::es_response( str_replace( self::NAME, 'other', $body ), 404 ),
			self::es_response( '{}' ),
			new \WP_Error( 'timeout' ),
		] as $response ) {
			$this->assertWPError( $this->client( $response )->inspect( $indexable ) );
		}
	}

	public function test_bundled_mappings_and_custom_metadata_are_compatible() {
		foreach ( [ 'post', 'term', 'user', 'comment' ] as $slug ) {
			$index                                    = require __DIR__ . "/../../../../search/elasticpress/includes/mappings/$slug/7-0.php";
			$index['mappings']['properties']['extra'] = [ 'type' => 'long' ];
			$this->assertSame( 'compatible', IndexMapping::classify( $slug, $index )['status'], $slug );
		}
	}

	public function test_dynamic_signature_requires_independent_fields_and_no_custom_analysis() {
		$index = [];
		foreach ( [ 'taxonomy', 'name', 'slug' ] as $key ) {
			$index['mappings']['properties'][ $key ] = [
				'type'   => 'text',
				'fields' => [
					'keyword' => [
						'type'         => 'keyword',
						'ignore_above' => 256,
					],
				],
			];
		}
		$this->assertSame( 'dynamic', IndexMapping::classify( 'term', $index )['status'] );
		$this->assertSame( 'unknown', IndexMapping::classify( 'custom', $index )['status'] );
		$index['settings']['index']['analysis'] = [ 'normalizer' => [ 'custom' ] ];
		$this->assertSame( 'unknown', IndexMapping::classify( 'term', $index )['status'] );
		unset( $index['settings'], $index['mappings']['properties']['slug'] );
		$this->assertSame( 'unknown', IndexMapping::classify( 'term', $index )['status'] );
		$index['mappings']['properties']['taxonomy']['fields']['raw']['type'] = 'long';
		$this->assertSame( 'incompatible', IndexMapping::classify( 'term', $index )['status'] );
	}

	public function test_creation_and_concurrent_creation_must_be_verified() {
		$index                              = require __DIR__ . '/../../../../search/elasticpress/includes/mappings/term/7-0.php';
		$index['settings']['index']['uuid'] = 'new';
		$response                           = self::es_response( wp_json_encode( [ self::NAME => $index ] ) );
		foreach ( [ true, false ] as $created ) {
			$indexable = $this->indexable();
			$indexable->method( 'generate_mapping' )->willReturn( $index );
			$indexable->expects( self::once() )->method( 'put_mapping' )->willReturn( $created );
			$this->assertSame( 'compatible', $this->client( $response )->create_missing( $indexable )['status'] );
		}

		$indexable = $this->indexable();
		$indexable->expects( self::once() )->method( 'put_mapping' )->willReturn( false );
		$this->assertWPError( $this->client( self::es_response( '{}', 503 ) )->create_missing( $indexable ) );
	}

	public function test_count_verification_rejects_incomplete_or_partial_results() {
		$ok = self::es_response( '{"_shards":{"failed":0}}' );
		foreach ( [
			[ 0, '{"_shards":{"failed":0},"count":0}', true ],
			[ 1, '{"_shards":{"failed":0},"count":1}', true ],
			[ 1, '{"_shards":{"failed":0},"count":0}', false ],
			[ 1, '{"_shards":{"failed":1},"count":1}', false ],
			[ 0, '{"_shards":{"failed":0}}', false ],
		] as [ $expected, $body, $valid ] ) {
			$client = $this->createMock( Elasticsearch::class );
			$client->expects( self::exactly( 2 ) )->method( 'remote_request' )->willReturnOnConsecutiveCalls( $ok, self::es_response( $body ) );
			$result = ( new IndexMapping( $client ) )->verify_count( self::NAME, $expected );
			if ( $valid ) {
				$this->assertTrue( $result );
			} else {
				$this->assertWPError( $result );
			}
		}
	}

	public function test_health_only_inspects_requested_indexables() {
		$term       = $this->indexable();
		$post       = $this->createMock( Indexable::class );
		$post->slug = 'post';
		$post->expects( self::never() )->method( 'get_index_name' );
		$health             = new Health( $this->createMock( Search::class ) );
		$health->indexables = $this->createMock( \ElasticPress\Indexables::class );
		$health->indexables->method( 'get_all' )->willReturn( [ $post, $term ] );
		$health->elasticsearch = $this->createMock( Elasticsearch::class );
		$health->elasticsearch->expects( self::once() )->method( 'remote_request' )->willReturn( new \WP_Error( 'down', 'offline' ) );
		$rows = $health->inspect_mappings( [ 'term' ] );
		$this->assertSame( [ 'term' ], array_keys( $rows ) );
		$this->assertSame( 'error', $rows['term']['status'] );
		$this->assertSame( [ 'offline' ], $rows['term']['reasons'] );
	}

	public function test_preflight_plans_only_full_unaliased_replacements() {
		$search             = $this->createMock( Search::class );
		$search->indexables = $this->createMock( \ElasticPress\Indexables::class );
		$term               = $this->indexable();
		$term->method( 'query_db' )->willReturn( [
			'total_objects' => 1,
			'objects'       => [ 1 ],
		] );
		$search->indexables->method( 'get' )->with( 'term' )->willReturn( $term );
		$search->versioning = $this->createMock( Versioning::class );
		$search->versioning->method( 'get_active_version_number' )->willReturn( 1 );
		$search->versioning->method( 'get_current_version_number' )->willReturn( 1 );
		$search->versioning->method( 'get_inactive_versions' )->willReturnOnConsecutiveCalls( [], [ 2 ] );
		$search->versioning->expects( self::never() )->method( 'add_version' );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->expects( self::never() )->method( 'create_missing' );
		$row     = [
			'index'   => self::NAME,
			'reasons' => [],
			'aliases' => [],
		];
		$dynamic = [ 'status' => 'dynamic' ] + $row;
		$inspector->method( 'inspect' )->willReturnOnConsecutiveCalls(
			[ 'status' => 'compatible' ] + $row,
			[ 'status' => 'missing' ] + $row,
			[ 'status' => 'missing' ] + $row,
			$dynamic,
			[ 'aliases' => [ 'network' ] ] + $dynamic,
			$dynamic,
			$dynamic
		);
		$stack   = [
			[
				'indexable'   => 'term',
				'found_items' => 1,
			],
		];
		$full    = new Commands\MappingPreflight( $search, [], $inspector );
		$partial = new Commands\MappingPreflight( $search, [ 'include' => '1' ], $inspector );
		$this->assertSame( [], $full->plan( $stack ) );
		$this->assertArrayHasKey( self::NAME, $full->plan( $stack ) );
		$this->assertWPError( $partial->plan( $stack ) );
		$this->assertWPError( $partial->plan( $stack ) );
		$this->assertWPError( $full->plan( $stack ) );
		$this->assertArrayHasKey( self::NAME, $full->plan( $stack ) );
		$this->assertWPError( $full->plan( $stack ) );
	}

	public function test_full_dynamic_candidate_rejects_custom_fields_and_settings() {
		$term     = $this->indexable();
		$expected = require __DIR__ . '/../../../../search/elasticpress/includes/mappings/term/7-0.php';
		$expected['settings']['index.routing.allocation.include.dc']       = 'testdc';
		$expected['settings']['index.search.slowlog.threshold.query.warn'] = '10s';
		$term->method( 'generate_mapping' )->willReturn( $expected );
		$sample = [ 'settings' => [ 'index' => [ 'uuid' => 'original' ] ] ];
		foreach ( [ 'name', 'slug', 'taxonomy' ] as $key ) {
			$sample['mappings']['properties'][ $key ] = [
				'type'   => 'text',
				'fields' => [
					'keyword' => [
						'type'         => 'keyword',
						'ignore_above' => 256,
					],
				],
			];
		}
		foreach ( [
			[ [], 'dynamic' ],
			[
				[
					'settings' => [
						'index' => [
							'max_result_window' => (string) $expected['settings']['index.max_result_window'],
							'routing'           => [
								'allocation' => [
									'include' => [
										'_tier_preference' => 'data_content',
										'dc'               => 'testdc',
									],
								],
							],
							'search'            => [ 'slowlog' => [ 'threshold' => [ 'query' => [ 'warn' => '10s' ] ] ] ],
						],
					],
				],
				'dynamic',
			],
			[ [ 'settings' => [ 'index' => [ 'max_result_window' => '77' ] ] ], 'incompatible' ],
			[ [ 'settings' => [ 'index' => [ 'routing' => [ 'allocation' => [ 'include' => [ 'dc' => 'custom' ] ] ] ] ] ], 'incompatible' ],
			[ [ 'mappings' => [ 'properties' => [ 'location' => [ 'type' => 'geo_point' ] ] ] ], 'incompatible' ],
			[ [ 'mappings' => [ '_source' => [ 'enabled' => false ] ] ], 'incompatible' ],
			[ [ 'settings' => [ 'index' => [ 'default_pipeline' => 'custom' ] ] ], 'incompatible' ],
		] as [ $extra, $status ] ) {
			$client = $this->createMock( Elasticsearch::class );
			$client->expects( self::exactly( 2 ) )->method( 'remote_request' )->willReturnOnConsecutiveCalls(
				self::es_response( wp_json_encode( [ self::NAME => $sample ] ) ),
				self::es_response( wp_json_encode( [ self::NAME => array_replace_recursive( $sample, $extra ) ] ) )
			);
			$this->assertSame( $status, ( new IndexMapping( $client ) )->inspect( $term )['status'] );
		}

		$expected['mappings']['properties']['name']['fields']['sortable']['type'] = 'icu_collation_keyword';
		$expected['settings']['index']['uuid']                                    = 'filtered';
		add_filter( 'ep_config_mapping', static fn() => $expected );
		$response = self::es_response( wp_json_encode( [ self::NAME => $expected ] ) );
		$this->assertSame( 'compatible', $this->client( $response )->inspect( $term )['status'] );
	}

	private function search_for( $term ) {
		$search             = $this->createMock( Search::class );
		$search->indexables = $this->createMock( \ElasticPress\Indexables::class );
		$search->indexables->method( 'get' )->willReturn( $term );
		$search->versioning = $this->createMock( Versioning::class );
		$search->versioning->method( 'get_active_version_number' )->willReturn( 1 );
		$search->versioning->method( 'get_current_version_number' )->willReturn( 1 );
		$search->versioning->method( 'get_inactive_versions' )->willReturn( [] );
		return $search;
	}

	public function test_legacy_version_without_active_flag_allows_compatible_partial_indexing_only() {
		$term = $this->indexable();
		update_option( Versioning::INDEX_VERSIONS_OPTION, [ 'term' => [ 1 => [ 'number' => 1 ] ] ] );
		$search             = $this->search_for( $term );
		$search->versioning = new Versioning();
		$this->assertWPError( $search->versioning->get_active_version_number( $term ) );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturnOnConsecutiveCalls(
			[
				'index'  => self::NAME,
				'status' => 'compatible',
			],
			[
				'index'  => self::NAME,
				'status' => 'missing',
			]
		);
		$stack = [
			[
				'indexable'   => 'term',
				'found_items' => 1,
			],
		];
		$this->assertSame( [], ( new Commands\MappingPreflight( $search, [ 'include' => '1' ], $inspector ) )->plan( $stack ) );
		$this->assertWPError( ( new Commands\MappingPreflight( $search, [], $inspector ) )->plan( $stack ) );
	}

	public function test_rejects_empty_replacements_inconsistent_counts_and_filtered_selections() {
		$term = $this->indexable();
		$term->expects( self::exactly( 3 ) )->method( 'query_db' )->willReturnOnConsecutiveCalls(
			[
				'total_objects' => 0,
				'objects'       => [],
			],
			[
				'total_objects' => 0,
				'objects'       => [ 1 ],
			],
			[
				'total_objects' => 2,
				'objects'       => [ 1 ],
			]
		);
		$search    = $this->search_for( $term );
		$inspector = $this->createMock( IndexMapping::class );
		$missing   = [
			'index'  => self::NAME,
			'status' => 'missing',
		];
		$inspector->method( 'inspect' )->willReturnOnConsecutiveCalls(
			[
				'index'   => self::NAME,
				'status'  => 'dynamic',
				'aliases' => [],
			], $missing, $missing, $missing
		);
		$preflight = new Commands\MappingPreflight( $search, [], $inspector );
		foreach ( [ 0, 0, 1 ] as $total ) {
			$this->assertWPError( $preflight->plan( [
				[
					'indexable'   => 'term',
					'found_items' => $total,
				],
			] ) );
		}
		$preflight->before_batch( [], true, $term );
		$preflight->check_args( [
			'per_page' => 1,
			'include'  => [ 1 ],
		] );
		$this->assertWPError( $preflight->plan( [
			[
				'indexable'   => 'term',
				'found_items' => 1,
			],
		] ) );
	}

	public function test_global_user_repair_is_blocked_only_on_multisite() {
		$user         = $this->indexable();
		$user->global = true;
		$user->slug   = 'user';
		$user->method( 'query_db' )->willReturn( [
			'total_objects' => 2,
			'objects'       => [ 1 ],
		] );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturn( [
			'index'   => 'vip-12-user',
			'status'  => 'dynamic',
			'aliases' => [],
		] );
		$preflight = new Commands\MappingPreflight( $this->search_for( $user ), [], $inspector );
		$plan      = $preflight->plan( [
			[
				'indexable'   => 'user',
				'found_items' => 2,
			],
		] );
		if ( is_multisite() ) {
			$this->assertSame( 'es-shared-index', $plan->get_error_code() );
		} else {
			$this->assertArrayHasKey( 'vip-12-user', $plan );
		}
	}

	public function test_creation_requires_first_batch_clean_totals_and_verified_count() {
		$term = $this->indexable();
		$term->method( 'query_db' )->willReturn( [
			'total_objects' => 1,
			'objects'       => [ 1 ],
		] );
		$search = $this->search_for( $term );
		$search->versioning->method( 'versions_are_current' )->willReturn( true );
		$search->versioning->expects( self::never() )->method( 'activate_version' );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturn( [
			'index'  => self::NAME,
			'status' => 'missing',
		] );
		$inspector->expects( self::once() )->method( 'create_missing' )->willReturn( [
			'uuid'   => 'created',
			'index'  => self::NAME,
			'status' => 'compatible',
		] );
		$inspector->expects( self::once() )->method( 'verify_count' )->with( self::NAME, 1 )->willReturn( new \WP_Error( 'es-count-mismatch' ) );
		$preflight = new Commands\MappingPreflight( $search, [], $inspector );
		$preflight->prepare( [
			'sync_stack' => [
				[
					'indexable'   => 'term',
					'found_items' => 1,
				],
			],
			'start_time' => 1,
		] );
		$this->assertSame( 'es-target-skipped', $preflight->finish()->get_error_code() );
		$preflight->before_batch( [], true, $term );
			$preflight->check_args( [
				'per_page'   => 1,
				'ep_sync_id' => 1,
			] );
		$preflight->before_batch( [ 'offset' => 1 ], false, $term );
		$preflight->check_args( [ 'offset' => 1 ] );
		$this->assertWPError( $preflight->finish() );
		$preflight->capture_totals( [ 'failed' => 1 ] );
		$this->assertSame( 'es-incomplete-sync', $preflight->finish()->get_error_code() );
		$preflight->capture_totals( [ 'failed' => 0 ] );
		$this->assertSame( 'es-count-mismatch', $preflight->finish()->get_error_code() );
	}

	public function test_activation_requires_unchanged_source_target_and_version_metadata() {
		foreach ( [ 'source', 'target', 'versions', 'unchanged' ] as $scenario ) {
			$term = $this->indexable();
			$term->method( 'query_db' )->willReturn( [
				'total_objects' => 1,
				'objects'       => [ 1 ],
			] );
			$search = $this->search_for( $term );
			$search->versioning->method( 'versions_are_current' )->willReturnOnConsecutiveCalls( true, 'versions' !== $scenario );
			$search->versioning->expects( 'unchanged' === $scenario ? self::once() : self::never() )->method( 'activate_version' )->with( $term, 2 )->willReturn( true );
			$inspector = $this->createMock( IndexMapping::class );
			$source    = [
				'index'   => self::NAME,
				'status'  => 'dynamic',
				'aliases' => [],
				'uuid'    => 'source',
			];
			$target    = [
				'index'   => self::NAME . '-v2',
				'status'  => 'compatible',
				'aliases' => [],
				'uuid'    => 'target',
			];
			$search->versioning->expects( self::once() )->method( 'add_version' )->willReturn( [
				'number' => 2,
				'target' => $target,
			] );
			$inspector->method( 'inspect' )->willReturnOnConsecutiveCalls(
				$source, $source,
				'target' === $scenario ? [ 'uuid' => 'other' ] + $target : $target,
				'source' === $scenario ? [ 'uuid' => 'other' ] + $source : $source
			);
			$inspector->expects( self::once() )->method( 'verify_count' )->willReturn( true );
			$preflight = new Commands\MappingPreflight( $search, [], $inspector );
			$preflight->prepare( [
				'sync_stack' => [
					[
						'indexable'   => 'term',
						'found_items' => 1,
					],
				],
				'start_time' => 1,
			] );
			$preflight->before_batch( [], true, $term );
			$preflight->check_args( [
				'per_page'   => 1,
				'ep_sync_id' => 1,
			] );
			$preflight->capture_totals( [ 'failed' => 0 ] );
			$this->assertSame( 'unchanged' === $scenario, true === $preflight->finish(), $scenario );
			$preflight->reset();
		}
	}

	public function test_lock_excludes_other_workers_and_releases_after_errors() {
		$key = 'vip_search_index_mutation_lock';
		add_option( $key, time() . ':peer', '', false );
		$this->assertWPError( IndexMutationLock::run( '__return_true' ) );
		delete_option( $key );
		$this->assertWPError( IndexMutationLock::run( static fn() => new \WP_Error( 'failed' ) ) );
		$this->assertTrue( IndexMutationLock::run( static fn() => IndexMutationLock::run( '__return_true' ) ) );
	}

	public function test_stale_local_version_cache_is_detected() {
		$term       = $this->indexable();
		$versioning = new Versioning();
		update_option( Versioning::INDEX_VERSIONS_OPTION, [
			'term' => [
				1 => [
					'number' => 1,
					'active' => true,
				],
			],
		], false );
		$this->assertTrue( $versioning->versions_are_current( $term ) );
		add_filter( 'option_' . Versioning::INDEX_VERSIONS_OPTION, '__return_empty_array' );
		$this->assertFalse( $versioning->versions_are_current( $term ) );
		$this->assertSame( 'es-stale-versions', $versioning->delete_version( $term, 1 )->get_error_code() );
	}

	public function test_untracked_or_concurrently_created_version_is_never_registered() {
		\Automattic\Test\Constant_Mocker::define( 'FILES_CLIENT_SITE_ID', 12 );
		$versions = new Versioning();
		foreach ( [ 'compatible', 'missing' ] as $state ) {
			$term      = $this->indexable();
			$inspector = $this->createMock( IndexMapping::class );
			$inspector->expects( self::once() )->method( 'inspect' )->willReturnCallback( function () use ( $versions, $term, $state ) {
				$this->assertSame( 2, $versions->get_current_version_number( $term ) );
				$this->assertArrayNotHasKey( 2, $versions->get_versions( $term ) );
				return [
					'index'  => $versions->get_index_name( $term, 2 ),
					'status' => $state,
				];
			} );
			$term->expects( 'missing' === $state ? self::once() : self::never() )->method( 'put_mapping' )->willReturn( false );
			$result = $versions->add_version( $term, $inspector );
			$this->assertSame( 'missing' === $state ? 'es-create-new-index-failed' : 'es-candidate-exists', $result->get_error_code() );
			$this->assertSame( 1, $versions->get_current_version_number( $term ) );
			$this->assertSame( [], $versions->get_versions( $term, false ) );
		}
	}

	public function test_database_filters_cannot_narrow_a_replacement_even_if_all_counts_agree() {
		$term = $this->indexable();
		$term->method( 'query_db' )->willReturnCallback( static function () {
			$args = apply_filters( 'ep_term_query_db_args', [ 'taxonomy' => [ 'category', 'post_tag' ] ] );
			return [
				'total_objects' => count( $args['taxonomy'] ),
				'objects'       => [ 1 ],
			];
		} );
		$search    = $this->search_for( $term );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturn( [
			'index'   => self::NAME,
			'status'  => 'dynamic',
			'aliases' => [],
		] );
		add_filter( 'ep_term_query_db_args', static fn() => [ 'taxonomy' => [ 'category' ] ] );
		$preflight = new Commands\MappingPreflight( $search, [], $inspector );
		$preflight->attach();
		try {
			$plan = $preflight->plan( [
				[
					'indexable'   => 'term',
					'found_items' => 1,
				],
			] );
			$this->assertSame( 'es-incomplete-scope', $plan->get_error_code() );
		} finally {
			$preflight->reset();
		}
		$this->assertFalse( has_filter( 'ep_term_query_db_args', [ $preflight, 'compare_scope' ] ) );
	}

	public function test_repeated_failed_create_is_verified_until_a_full_sync_succeeds() {
		$term = $this->indexable();
		$term->method( 'query_db' )->willReturn( [
			'total_objects' => 2,
			'objects'       => [ 1 ],
		] );
		$search = $this->search_for( $term );
		$search->versioning->method( 'versions_are_current' )->willReturn( true );
		$inspector = $this->createMock( IndexMapping::class );
		$target    = [
			'index'  => self::NAME,
			'status' => 'compatible',
			'uuid'   => 'new',
		];
		$missing   = [
			'index'  => self::NAME,
			'status' => 'missing',
		];
		$inspector->method( 'inspect' )->willReturnOnConsecutiveCalls( $missing, $missing, $target, $target, $target, $target, $target, $target );
		$inspector->expects( self::once() )->method( 'create_missing' )->willReturn( $target );
		$inspector->expects( self::once() )->method( 'verify_count' )->with( self::NAME, 2 )->willReturn( true );
		$stack = [
			[
				'indexable'   => 'term',
				'found_items' => 2,
			],
		];
		foreach ( [ 1, 1, 0 ] as $failed ) {
			$preflight = new Commands\MappingPreflight( $search, [], $inspector );
			$preflight->prepare( [
				'sync_stack' => $stack,
				'start_time' => 1,
			] );
			$preflight->before_batch( [], true, $term );
			$preflight->check_args( [ 'per_page' => 1 ] );
			$preflight->capture_totals( [ 'failed' => $failed ] );
			$this->assertSame( 0 === $failed, true === $preflight->finish() );
			$preflight->reset();
		}
		$this->assertSame( [], ( new Commands\MappingPreflight( $search, [], $inspector ) )->plan( $stack ) );
	}

	public function test_post_verification_observes_new_posts_in_same_process() {
		$post = $this->getMockBuilder( \ElasticPress\Indexable\Post\Post::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_indexable_post_types', 'get_indexable_post_status' ] )
			->getMock();
		$post->method( 'get_indexable_post_types' )->willReturn( [ 'post' ] );
		$post->method( 'get_indexable_post_status' )->willReturn( [ 'publish' ] );
		self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$search    = $this->search_for( $post );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturn( [
			'index'   => 'vip-12-post-1',
			'status'  => 'dynamic',
			'aliases' => [],
		] );
		$stack     = [
			[
				'indexable'   => 'post',
				'found_items' => 1,
			],
		];
		$preflight = new Commands\MappingPreflight( $search, [], $inspector );
		$this->assertIsArray( $preflight->plan( $stack ) );
		self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->assertSame( 'es-incomplete-scope', $preflight->plan( $stack )->get_error_code() );
	}

	public function test_setup_revalidates_selection_and_holds_lock_until_mapping_sent() {
		$term               = $this->indexable();
		$search             = $this->search_for( $term );
		$search->versioning = $this->createMock( Versioning::class );
		$search->versioning->method( 'versions_are_current' )->willReturn( true );
		$search->versioning->method( 'get_current_version_number' )->willReturnOnConsecutiveCalls( 2, 3, 2, 2 );
		$stale = new Commands\SetupGuard( $search, [ $term ] );
		$this->assertSame( 'es-setup-changed', $stale->lock_target( $term )->get_error_code() );
		$guard = new Commands\SetupGuard( $search, [ $term ] );
		$guard->attach();
		try {
			$this->assertFalse( apply_filters( 'ep_skip_index_reset', false, [ 'current_sync_item' => [ 'indexable' => 'term' ] ] ) );
			$this->assertNotFalse( get_option( 'vip_search_index_mutation_lock' ) );
			do_action( 'ep_sync_put_mapping', [], $term, true );
			wp_cache_delete( 'vip_search_index_mutation_lock', 'options' );
			$this->assertFalse( get_option( 'vip_search_index_mutation_lock' ) );
		} finally {
			$guard->reset();
		}
	}

	public function test_creation_and_retry_reject_missing_required_mapping_fields() {
		$term  = $this->indexable();
		$index = require __DIR__ . '/../../../../search/elasticpress/includes/mappings/term/7-0.php';
		$term->method( 'generate_mapping' )->willReturn( $index );
		$term->method( 'put_mapping' )->willReturn( true );
		unset( $index['mappings']['properties']['taxonomy']['fields']['raw'] );
		$index['settings']['index']['uuid'] = 'created';
		$response                           = self::es_response( wp_json_encode( [ self::NAME => $index ] ) );
		$this->assertWPError( $this->client( $response )->create_missing( $term ) );
		foreach ( [ 'creating', 'created' ] as $marker ) {
			update_option( 'vip_search_pending_mapping_' . md5( self::NAME ), $marker );
			$preflight = new Commands\MappingPreflight( $this->search_for( $term ), [], $this->client( $response ) );
			$this->assertSame( 'es-unverified-mapping', $preflight->plan( [
				[
					'indexable'   => 'term',
					'found_items' => 1,
				],
			] )->get_error_code() );
		}
	}

	public function test_creation_checks_filtered_definition_even_when_stock_fields_match() {
		$term  = $this->indexable();
		$index = require __DIR__ . '/../../../../search/elasticpress/includes/mappings/term/7-0.php';
		$term->method( 'generate_mapping' )->willReturn( $index );
		$term->method( 'put_mapping' )->willReturn( true );
		add_filter( 'ep_config_mapping', static function ( $mapping ) {
			$mapping['mappings']['properties']['name']['fields']['sortable']['type'] = 'icu_collation_keyword';
			return $mapping;
		} );
		$index['settings']['index']['uuid'] = 'created';
		$response                           = self::es_response( wp_json_encode( [ self::NAME => $index ] ) );
		$this->assertWPError( $this->client( $response )->create_missing( $term ) );
	}

	public function test_pre_get_terms_restriction_is_detected_even_if_counts_match() {
		$term = $this->getMockBuilder( \ElasticPress\Indexable\Term\Term::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_indexable_taxonomies' ] )
			->getMock();
		$term->method( 'get_indexable_taxonomies' )->willReturn( [ 'post_tag' ] );
		$ids       = self::factory()->term->create_many( 2, [ 'taxonomy' => 'post_tag' ] );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturn( [
			'index'  => self::NAME,
			'status' => 'missing',
		] );
		$preflight = new Commands\MappingPreflight( $this->search_for( $term ), [], $inspector );
		$preflight->attach();
		try {
			$stack = [
				[
					'indexable'   => 'term',
					'found_items' => 2,
				],
			];
			$this->assertIsArray( $preflight->plan( $stack ) );
			add_action( 'pre_get_terms', static function ( $query ) use ( $ids ) {
				if ( isset( $query->query_vars['ep_sync_id'] ) ) {
					$query->query_vars['include'] = [ $ids[0] ];
				}
			} );
			$stack[0]['found_items'] = 1;
			$this->assertWPError( $preflight->plan( $stack ) );
		} finally {
			$preflight->reset();
		}
	}

	public function post_scope_filters() {
		return [
			[ 'pre_get_posts' ],
			[ 'posts_where_paged' ],
		];
	}

	/** @dataProvider post_scope_filters */
	public function test_wordpress_filters_cannot_narrow_full_post_scope( $filter ) {
		$post       = $this->getMockBuilder( \ElasticPress\Indexable\Post\Post::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_indexable_post_types', 'get_indexable_post_status' ] )
			->getMock();
		$post->slug = 'post';
		$post->method( 'get_indexable_post_types' )->willReturn( [ 'post' ] );
		$post->method( 'get_indexable_post_status' )->willReturn( [ 'publish' ] );
		$ids       = self::factory()->post->create_many( 2, [ 'post_status' => 'publish' ] );
		$inspector = $this->createMock( IndexMapping::class );
		$inspector->method( 'inspect' )->willReturn( [
			'index'   => 'vip-12-post-1',
			'status'  => 'dynamic',
			'aliases' => [],
		] );
		$preflight = new Commands\MappingPreflight( $this->search_for( $post ), [], $inspector );
		$preflight->attach();
		try {
			$stack = [
				[
					'indexable'   => 'post',
					'found_items' => 2,
				],
			];
			$this->assertIsArray( $preflight->plan( $stack ) );
			if ( 'pre_get_posts' === $filter ) {
				add_action( $filter, static function ( $query ) use ( $ids ) {
					if ( $query->get( 'ep_indexing_advanced_pagination' ) ) {
						$query->set( 'post__in', [ $ids[0] ] );
					}
				} );
			} else {
				add_filter( $filter, static function ( $where, $query ) use ( $ids ) {
					global $wpdb;
					if ( $query->get( 'ep_indexing_advanced_pagination' ) ) {
						$where .= $wpdb->prepare( " AND $wpdb->posts.ID = %d", $ids[0] );
					}
					return $where;
				}, 10, 2 );
			}
			$stack[0]['found_items'] = 1;
			$this->assertWPError( $preflight->plan( $stack ) );
		} finally {
			$preflight->reset();
		}
	}

	public function test_later_batch_cannot_change_the_selection_even_if_counts_match() {
		$post       = $this->indexable();
		$post->slug = 'post';
		$post->method( 'query_db' )->willReturn( [
			'total_objects' => 2,
			'objects'       => [ 3 ],
		] );
		$search = $this->search_for( $post );
		$search->versioning->method( 'versions_are_current' )->willReturn( true );
		$inspector = $this->createMock( IndexMapping::class );
		$source    = [
			'index'  => 'vip-12-post-1',
			'status' => 'missing',
		];
		$target    = [
			'index'  => 'vip-12-post-1',
			'status' => 'compatible',
			'uuid'   => 'new',
		];
		$inspector->method( 'inspect' )->willReturnOnConsecutiveCalls( $source, $source, $target );
		$inspector->method( 'create_missing' )->willReturn( $target );
		$inspector->method( 'verify_count' )->willReturn( true );
		$preflight = new Commands\MappingPreflight( $search, [], $inspector );
		$preflight->prepare( [
			'sync_stack' => [
				[
					'indexable'   => 'post',
					'found_items' => 2,
				],
			],
			'start_time' => 1,
		] );
		$preflight->before_batch( [], true, $post );
		$preflight->check_args( [ 'per_page' => 1 ] );
		$preflight->before_batch( [ 'current_sync_item' => [ 'last_processed_object_id' => 3 ] ], false, $post );
		$preflight->check_args( [
			'per_page'                             => 1,
			'ep_indexing_last_processed_object_id' => 3,
			'post_status'                          => [ 'draft' ],
		] );
		$preflight->capture_totals( [ 'failed' => 0 ] );
		$this->assertWPError( $preflight->finish() );
	}

	public function test_standalone_mapping_holds_one_lock_across_both_requests() {
		$term   = $this->indexable();
		$search = $this->search_for( $term );
		$search->versioning->method( 'versions_are_current' )->willReturn( true );
		$guard = new Commands\SetupGuard( $search, [] );
		$guard->attach_standalone();
		try {
			foreach ( [ 'delete_index', 'put_mapping' ] as $operation ) {
				apply_filters( 'ep_index_name', self::NAME, get_current_blog_id(), $term );
				$this->assertFalse( add_option( 'vip_search_index_mutation_lock', 'peer', '', false ), $operation );
			}
			do_action( 'ep_cli_put_mapping', $term, [], [] );
			wp_cache_delete( 'vip_search_index_mutation_lock', 'options' );
			$this->assertTrue( add_option( 'vip_search_index_mutation_lock', 'peer', '', false ) );
		} finally {
			$guard->reset();
		}
	}

	public function test_setup_rejects_stale_global_versions() {
		$user               = $this->indexable();
		$user->slug         = 'user';
		$user->global       = true;
		$search             = $this->search_for( $user );
		$search->versioning = new Versioning();
		update_site_option( Versioning::INDEX_VERSIONS_OPTION_GLOBAL, [
			'user' => [
				2 => [
					'number' => 2,
					'active' => true,
				],
			],
		] );
		$this->assertTrue( $search->versioning->versions_are_current( $user ) );
		add_filter( 'site_option_' . Versioning::INDEX_VERSIONS_OPTION_GLOBAL, '__return_empty_array' );
		$guard = new Commands\SetupGuard( $search, [ $user ] );
		$this->assertSame( 'es-setup-changed', $guard->lock_target( $user )->get_error_code() );
		$this->assertSame( 'es-stale-versions', $search->versioning->delete_version( $user, 1 )->get_error_code() );
	}
}

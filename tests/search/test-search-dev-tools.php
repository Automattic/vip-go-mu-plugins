<?php

namespace Automattic\VIP\Search;

use Automattic\Test\Constant_Mocker;
use WP_UnitTestCase;

require_once __DIR__ . '/../../search/search.php';
require_once __DIR__ . '/../../search/includes/classes/class-versioning.php';
require_once __DIR__ . '/../../search/elasticpress/elasticpress.php';

class Search_Dev_Tools_Test extends WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/../../search/search-dev-tools/search-dev-tools.php';
	}

	/**
	 * A fresh Search instance (not the global singleton, which would outlive this test).
	 */
	private function init_search(): Search {
		Constant_Mocker::define( 'VIP_ELASTICSEARCH_ENDPOINTS', [ 'https://elasticsearch:9200' ] );
		$search = new Search();
		$search->init();
		// Required so that EP registers the Indexables.
		do_action( 'plugins_loaded' );
		return $search;
	}

	public function data_provider_endpoint_urls() {
		return [
			[
				'input'    => 'http://vip-search:9200/vip-123-post-1/_search',
				'expected' => true,
			],
			[
				'input'    => 'http://vip-search:9200/vip-123-post-1,vip-123-term-1-v2/_search',
				'expected' => true,
			],
			[
				'input'    => 'http://vip-search:9200/vip-123-post-1,vip-123-post-2/_search',
				'expected' => new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', 'url' ) ),
			],
			[
				'input'    => 'http://vip-search:9200/vip-123-user/_search',
				'expected' => new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', 'url' ) ),
			],
			[
				'input'    => 'http://vip-search:9200/vip-123-post-v1,vip-3456-post-2-v1/_search',
				'expected' => new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', 'url' ) ),
			],
			[
				'input'    => 'http://vip-search:9200/vip-2345-post-v1/_search',
				'expected' => new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', 'url' ) ),
			],
			[
				'input'    => 'http://vip-search:9200/restricted/_endpoint',
				'expected' => new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', 'url' ) ),
			],
			[
				'input'    => 'notavalidurl',
				'expected' => new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', 'url' ) ),
			],
		];
	}

	public function test__get_information_exposes_stable_keys() {
		$search = $this->init_search();
		// Keep the ES version lookup offline.
		add_filter( 'pre_http_request', fn () => new \WP_Error( 'http_blocked', 'Blocked in tests' ) );

		$information = \Automattic\VIP\Search\Dev_Tools\get_information( $search );

		$this->assertSame(
			[ 'es_version', 'rate_limited', 'concurrent_requests', 'post_types', 'post_statuses', 'meta_allow_list' ],
			array_column( $information, 'key' ),
			'Info items must keep their keys and order; the frontend relies on them'
		);

		foreach ( $information as $item ) {
			$this->assertArrayHasKey( 'label', $item );
			$this->assertArrayHasKey( 'value', $item );
			$this->assertIsBool( $item['options']['collapsible'] );
		}
	}

	public function test__is_cross_site_request() {
		$this->init_search();
		$own = \ElasticPress\Indexables::factory()->get( 'post' )->get_index_name();

		$this->assertFalse( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( $own ) );
		$this->assertFalse( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( '' ) );
		if ( ! is_multisite() ) {
			// A single site has nowhere else to search.
			$this->assertFalse( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( 'vip-123-post-all' ) );
			return;
		}

		$other = \ElasticPress\Indexables::factory()->get( 'post' )->get_index_name( self::factory()->blog->create() );
		$this->assertTrue( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( $other ) );
		$this->assertTrue( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( "{$own},{$other}" ) );
		$this->assertTrue( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( \ElasticPress\Indexables::factory()->get( 'post' )->get_network_alias() ) );
	}

	public function test__record_cross_site_judges_the_site_the_query_ran_on() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}
		$this->init_search();
		$blog_id = self::factory()->blog->create();

		// A query made inside switch_to_blog() against that site's own index stays on its site...
		switch_to_blog( $blog_id );
		$index = \ElasticPress\Indexables::factory()->get( 'post' )->get_index_name();
		$query = [
			'url'        => "https://elasticsearch:9200/{$index}/_search",
			'time_start' => 1.5,
		];
		\Automattic\VIP\Search\Dev_Tools\record_cross_site( $query );
		restore_current_blog();

		$this->assertFalse( \Automattic\VIP\Search\Dev_Tools\cross_site_decisions()[ \Automattic\VIP\Search\Dev_Tools\query_log_key( $query ) ] );
		// ...although judged from the current site in the footer, it would look cross-site.
		$this->assertTrue( \Automattic\VIP\Search\Dev_Tools\is_cross_site_request( $index ) );
	}

	public function test__rest_callback_reports_a_non_json_response() {
		$data = $this->run_rest_callback_with_response( 502, 'Bad Gateway', '<html><body>Bad Gateway</body></html>' );

		$this->assertSame( [ 'error' => 'Elasticsearch returned a non-JSON response (HTTP 502).' ], $data['result']['body'] );
		$this->assertSame( 502, $data['result']['response']['code'] );
	}

	public function test__rest_callback_keeps_the_status_of_a_json_error_response() {
		// A gateway error can be JSON without an `error` field; the status is what marks it as failed.
		$data = $this->run_rest_callback_with_response( 502, 'Bad Gateway', '{"message":"Bad Gateway"}' );

		$this->assertSame( 'Bad Gateway', $data['result']['body']->message );
		$this->assertSame(
			[
				'code'    => 502,
				'message' => 'Bad Gateway',
			],
			$data['result']['response']
		);
	}

	/**
	 * Run the Dev Tools REST callback against a mocked Elasticsearch response.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $message HTTP status message.
	 * @param string $body    Response body.
	 * @return array REST response data.
	 */
	private function run_rest_callback_with_response( int $code, string $message, string $body ): array {
		$this->init_search();
		add_filter(
			'pre_http_request',
			fn () => [
				'headers'  => [],
				'body'     => $body,
				'response' => [
					'code'    => $code,
					'message' => $message,
				],
				'cookies'  => [],
			]
		);

		$request = new \WP_REST_Request( 'POST' );
		// The route's sanitize_callback reduces `url` to its index names before the callback runs.
		$request->set_param( 'url', 'vip-123-post-1' );
		$request->set_param( 'query', '{}' );
		return \Automattic\VIP\Search\Dev_Tools\rest_callback( $request )->get_data();
	}

	/**
	 * @dataProvider get_route_permission_cases
	 */
	public function test_registered_route_checks_permission_before_query( ?string $role, bool $allowed ): void {
		$this->init_search();
		// WordPress resets actions between tests, while require_once keeps this module loaded.
		add_action( 'rest_api_init', '\\Automattic\\VIP\\Search\\Dev_Tools\\register_rest_routes' );
		// Earlier tests may have initialized the REST server before this module was loaded.
		do_action( 'rest_api_init' );
		$this->assertTrue( function_exists( 'ep_get_query_log' ), 'The query-log prerequisite must be available.' );

		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Disable debug-mode cookies for this permission test.
		unset( $_COOKIE['vip-go-cb'], $_COOKIE['a8c-debug'] );
		$this->assertFalse( is_debug_mode_enabled(), 'Debug mode would bypass the capability gate.' );
		add_filter( 'vip_search_dev_tools_cap', static fn () => 'manage_options' );
		wp_set_current_user( null === $role ? 0 : self::factory()->user->create( [ 'role' => $role ] ) );

		$requests = [];
		add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( &$requests ) {
			$requests[] = $url;
			return [
				'headers'  => [],
				'body'     => '{}',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
			];
		}, 10, 3 );

		$request = new \WP_REST_Request( 'POST', '/vip/v1/search/dev-tools' );
		$request->set_param( 'url', 'https://elasticsearch:9200/vip-' . FILES_CLIENT_SITE_ID . '-post-1/_search' );
		$request->set_param( 'query', '{}' );
		$response = rest_do_request( $request );

		if ( $allowed ) {
			$this->assertSame( 200, $response->get_status() );
			$this->assertNotEmpty( $requests, 'An authorized request must reach Elasticsearch.' );
			$this->assertSame( 'https://elasticsearch:9200/vip-' . FILES_CLIENT_SITE_ID . '-post-1/_search', end( $requests ) );
		} else {
			$this->assertSame( null === $role ? 401 : 403, $response->get_status() );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
			$this->assertSame( [], $requests, 'Denied requests must not reach Elasticsearch.' );
		}
	}

	public function get_route_permission_cases(): array {
		return [
			'anonymous'  => [ null, false ],
			'subscriber' => [ 'subscriber', false ],
			'admin'      => [ 'administrator', true ],
		];
	}

	public function test__get_alias_indexes_resolves_network_alias_once() {
		$this->init_search();

		$requests = [];
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$requests ) {
				$requests[] = $url;
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'vip-123-post-3-v2' => [ 'aliases' => [ 'vip-123-post-all' => [] ] ],
							'vip-123-post-1'    => [ 'aliases' => [ 'vip-123-post-all' => [] ] ],
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);

		$indexes = \Automattic\VIP\Search\Dev_Tools\get_alias_indexes( 'vip-123-post-all' );
		$again   = \Automattic\VIP\Search\Dev_Tools\get_alias_indexes( 'vip-123-post-all' );

		$this->assertSame( [ 'vip-123-post-1', 'vip-123-post-3-v2' ], $indexes, 'Alias members should be sorted index names' );
		$this->assertSame( $indexes, $again );
		$this->assertCount( 1, $requests, 'The alias should be looked up once per request' );
		$this->assertStringContainsString( 'vip-123-post-all/_alias', $requests[0] );
	}

	public function test__get_alias_details_flags_failed_lookups() {
		$this->init_search();
		add_filter( 'pre_http_request', fn () => new \WP_Error( 'http_request_failed', 'Timed out' ) );

		// A unique alias name: get_alias_indexes() caches per request, and other tests resolve their own alias.
		$this->assertSame( [ 'alias_unresolved' => true ], \Automattic\VIP\Search\Dev_Tools\get_alias_details( 'vip-456-post-all' ) );
		$this->assertSame( [], \Automattic\VIP\Search\Dev_Tools\get_alias_details( 'vip-456-post-1' ) );
	}

	public function test__get_alias_indexes_skips_regular_indexes() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'http_blocked', 'Blocked in tests' );
			}
		);

		$this->assertSame( [], \Automattic\VIP\Search\Dev_Tools\get_alias_indexes( 'vip-123-post-1' ) );
		$this->assertSame( [], \Automattic\VIP\Search\Dev_Tools\get_alias_indexes( 'vip-123-post-2,vip-123-post-all' ) );
		$this->assertSame( [], \Automattic\VIP\Search\Dev_Tools\get_alias_indexes( '' ) );
		$this->assertSame( 0, $requests, 'Only network alias names trigger a lookup' );
	}

	/**
	 * @dataProvider data_provider_endpoint_urls
	 */
	public function test__url_validation( $input, $expected ) {
		$val = \Automattic\VIP\Search\Dev_Tools\rest_endpoint_url_validate_callback( $input, new \WP_REST_Request( 'POST' ), 'url' );
		$this->assertEquals( $val, $expected, 'URL validation failed' );
	}

	/**
	 * @dataProvider get_body_index_cases
	 */
	public function test__query_body_index_validation( string $query, int $expected_status, ?string $expected_code = null ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$query = strtr( $query, [
			'{own}'     => 'vip-' . FILES_CLIENT_SITE_ID . '-post-' . get_current_blog_id(),
			'{foreign}' => 'vip-' . FILES_CLIENT_SITE_ID . '0-post-1',
		] );

		$this->assert_query_dispatch( $query, $expected_status, $expected_code );
	}

	public static function get_body_index_cases(): array {
		return [
			'local lookup in a nested query'               => [
				'{ "query": { "bool": { "filter": [{ "terms": { "tags": { "index": "{own}", "id": "1", "path": "tags" } } }] } } }',
				200,
			],
			'ordinary terms, index filter, and terms aggregation' => [
				<<<'JSON'
				{
					"query": {
						"bool": {
							"filter": [{"terms":{"index":["example"]}},{"term":{"_index":"other-index"}}]
						}
					},
					"aggs": {
						"terms": {
							"terms":{"field":"target_index","include":{"partition":0,"num_partitions":1}},
							"meta":{"index":"display label"}
						}
					}
				}
				JSON,
				200,
			],
			'aggregation named terms with lookup-shaped metadata is not a query' => [
				'{"aggs":{"terms":{"terms":{"field":"tags"},"meta":{"tags":{"index":"other-index"},"id":"1","path":"tags"}}}}',
				200,
			],
			'wrapper field in a match query is not an encoded query' => [
				'{"query":{"match":{"wrapper":{"query":"plain text"}}}}',
				200,
			],
			'ordinary terms field named wrapper is not an encoded query' => [
				'{"query":{"terms":{"wrapper":["alpha","beta"]}}}',
				200,
			],
			'foreign lookup in nested aggregation filter is rejected' => [
				'{"aggs":{"outer":{"terms":{"field":"tags"},"aggs":{"inner":{"filter":{"bool":{"must":[{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}]}}}}}}}',
				403,
			],
			'foreign lookup in keyed filters aggregation is rejected' => [
				'{"aggregations":{"named":{"filters":{"filters":{"candidate":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}}',
				403,
			],
			'foreign lookup in pinned organic query is rejected' => [
				'{"query":{"pinned":{"ids":["1"],"organic":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}',
				403,
			],
			'foreign lookup in rule organic query is rejected' => [
				'{"query":{"rule":{"ruleset_id":"rules","match_criteria":{},"organic":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}',
				403,
			],
			'foreign lookup in top-level knn filter is rejected' => [
				'{"knn":{"field":"vector","query_vector":[1],"k":1,"num_candidates":2,"filter":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}',
				403,
			],
			'foreign lookup in query knn filter is rejected' => [
				'{"query":{"knn":{"field":"vector","query_vector":[1],"num_candidates":2,"filter":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}',
				403,
			],
			'foreign lookup in top-level knn array filter is rejected' => [
				'{"knn":[{"field":"vector","query_vector":[1],"k":1,"num_candidates":2,"filter":[{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}]}]}',
				403,
			],
			'foreign lookup in adjacency matrix filter is rejected' => [
				'{"aggs":{"related":{"adjacency_matrix":{"filters":{"candidate":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}}',
				403,
			],
			'foreign lookup in significant terms background filter is rejected' => [
				'{"aggs":{"related":{"significant_terms":{"field":"tags","background_filter":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}',
				403,
			],
			'foreign lookup in significant text background filter is rejected' => [
				'{"aggs":{"related":{"significant_text":{"field":"text","background_filter":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}',
				403,
			],
			'foreign lookup in highlight query is rejected' => [
				'{"highlight":{"fields":{"text":{"highlight_query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}',
				403,
			],
			'foreign lookup in bool mustNot is rejected'   => [
				'{"query":{"bool":{"mustNot":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}',
				403,
			],
			'foreign lookup in global highlight query is rejected' => [
				'{"highlight":{"highlight_query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}},"fields":{"text":{}}}}',
				403,
			],
			'foreign lookup in ordered highlight fields is rejected' => [
				'{"highlight":{"fields":[{"text":{}},{"title":{"highlight_query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}]}}',
				403,
			],
			'local lookup in ordered highlight fields is forwarded' => [
				'{"highlight":{"fields":[{"wrapper":{"highlight_query":{"terms":{"tags":{"index":"{own}","id":"1","path":"tags"}}}}}]}}',
				200,
			],
			'foreign lookup in collapse inner hits highlight is rejected' => [
				'{"collapse":{"field":"group","inner_hits":[{"name":"group_hits","highlight":{"fields":{"text":{"highlight_query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}]}}',
				403,
			],
			'foreign lookup in nested sort filter is rejected' => [
				'{"sort":[{"items.rank":{"nested":{"path":"items","filter":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}]}',
				403,
			],
			'unknown search body section is rejected'      => [
				'{"unsupported_section":{}}',
				400,
				'rest_unsupported_query',
			],
			'unknown query clause in a recognized filter is rejected' => [
				'{"post_filter":{"unrecognized_query":{}}}',
				400,
				'rest_unsupported_query',
			],
			'unknown nested sort option is rejected'       => [
				'{"sort":[{"items.rank":{"nested":{"path":"items","unrecognized_option":{}}}}]}',
				400,
				'rest_unsupported_query',
			],
			'known nested sort filter is forwarded'        => [
				'{"sort":[{"items.rank":{"nested":{"path":"items","filter":{"term":{"items.active":true}}}}}]}',
				200,
			],
			'highlight field named wrapper is not an opaque query' => [
				'{"highlight":{"fields":{"wrapper":{"type":"plain"}}}}',
				200,
			],
			'foreign lookup in top hits highlight query is rejected' => [
				'{"aggs":{"hits":{"top_hits":{"highlight":{"fields":{"text":{"highlight_query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}}}}',
				403,
			],
			'foreign lookup in nested inner hits highlight query is rejected' => [
				'{"query":{"nested":{"path":"comments","query":{"match_all":{}},"inner_hits":{"highlight":{"fields":{"comments.text":{"highlight_query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}}}}}',
				403,
			],
			'inner hits highlight field named wrapper is not an opaque query' => [
				'{"query":{"nested":{"path":"comments","query":{"match_all":{}},"inner_hits":{"highlight":{"fields":{"wrapper":{"type":"plain"}}}}}}}',
				200,
			],
			'opaque wrapper in pinned organic query is rejected' => [
				'{"query":{"pinned":{"ids":["1"],"organic":{"wrapper":{"query":"e30="}}}}}',
				400,
				'rest_unsupported_query',
			],
			'retriever trees are rejected rather than skipped' => [
				'{"retriever":{"standard":{"query":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}',
				400,
				'rest_unsupported_query',
			],
			'raw JSON preserves large numbers and treats string colons as data' => [
				<<<'JSON'
				{"query":{"bool":{"filter":[{"term":{"label":"quote\": colon: path\\"}},{"term":{"number":9223372036854775809}}]}}}
				JSON,
				200,
			],
			'duplicate keys with equivalent JSON spellings' => [
				<<<'JSON'
				{"query":{"bool":{"filter":[{"term":{"label":"first","lab\u0065l":"second"}}]}}}
				JSON,
				400,
			],
			'lookup outside the environment in an aggregation filter' => [
				'{"aggs":{"filtered":{"filter":{"terms":{"tags":{"index":"{foreign}","id":"1","path":"tags"}}}}}}',
				403,
			],
			'lookup without an explicit index'             => [
				'{"query":{"terms":{"tags":{"id":"1","path":"tags"}}}}',
				403,
			],
			'lookup index expression'                      => [
				'{"query":{"terms":{"tags":{"index":"{own}*","id":"1","path":"tags"}}}}',
				403,
			],
			'lookup index is not a name'                   => [
				'{"query":{"terms":{"tags":{"index":["{own}"],"id":"1","path":"tags"}}}}',
				403,
			],
			'more-like-this like document'                 => [
				'{"query":{"more_like_this":{"like":{"_index":"other-index","_id":"1"}}}}',
				403,
			],
			'more-like-this unlike document'               => [
				'{"query":{"more_like_this":{"like":{"_index":"{own}","_id":"1"},"unlike":[{"_index":"other-index","_id":"2"}]}}}',
				403,
			],
			'more-like-this defaults to the searched index' => [
				'{"query":{"more_like_this":{"like":{"_id":"1"}}}}',
				200,
			],
			'indexed geo shape would default to an unchecked index' => [
				'{"query":{"geo_shape":{"location":{"indexed_shape":{"id":"1"}}}}}',
				403,
			],
			'indexed cartesian shape in an allowed index'  => [
				'{"query":{"shape":{"location":{"indexed_shape":{"index":"{own}","id":"1"}}}}}',
				200,
			],
			'percolate document outside the environment'   => [
				'{"query":{"percolate":{"field":"query","index":"other-index","id":"1"}}}',
				403,
			],
			'lookup runtime field outside the environment' => [
				'{"runtime_mappings":{"related":{"type":"lookup","target_index":"other-index","input_field":"id","target_field":"id","fetch_fields":["name"]}},"fields":["related"]}',
				403,
			],
			'opaque wrapper containing a benign match-all query' => [
				'{"query":{"wrapper":{"query":"eyJtYXRjaF9hbGwiOnt9fQ=="}}}',
				400,
				'rest_unsupported_query',
			],
			'second-level field collapse is forwarded'     => [
				'{"collapse":{"field":"group","inner_hits":{"name":"subgroups","collapse":{"field":"subgroup"}}}}',
				200,
			],
			'unknown aggregation type is rejected'         => [
				'{"aggs":{"example":{"unknown_aggregation":{}}}}',
				400,
				'rest_unsupported_query',
			],
			'query must be an object rather than a list'   => [
				'{"query":[]}',
				400,
				'rest_unsupported_query',
			],
			'malformed inner hit options are rejected'     => [
				'{"collapse":{"field":"group","inner_hits":[false]}}',
				400,
				'rest_unsupported_query',
			],
			'malformed ordered highlight fields are rejected' => [
				'{"highlight":{"fields":["title"]}}',
				400,
				'rest_unsupported_query',
			],
			'median absolute deviation aggregation is forwarded' => [
				'{"aggs":{"spread":{"median_absolute_deviation":{"field":"price"}}}}',
				200,
			],
			'nested query requires a single clause'        => [
				'{"query":{"nested":{"path":"items","query":[{"match_all":{}}]}}}',
				400,
				'rest_unsupported_query',
			],
			'empty highlight query is rejected'            => [
				'{"highlight":{"highlight_query":{},"fields":{"title":{}}}}',
				400,
				'rest_unsupported_query',
			],
			'rescore query cannot contain multiple clauses' => [
				'{"rescore":{"query":{"rescore_query":{"match_all":{},"match_none":{}}}}}',
				400,
				'rest_unsupported_query',
			],
			'collapse requires a field name'               => [
				'{"collapse":{"field":3}}',
				400,
				'rest_unsupported_query',
			],
			'ordinary phrase suggestion is forwarded'      => [
				'{"suggest":{"text":"test","title":{"phrase":{"field":"title"}}}}',
				200,
			],
			'opaque phrase collate templates are rejected' => [
				'{"suggest":{"text":"test","title":{"phrase":{"field":"title","collate":{"query":{"source":"{}"}}}}}}',
				400,
				'rest_unsupported_query',
			],
			'top metrics rejects an invalid nested sort filter' => [
				'{"aggs":{"latest":{"top_metrics":{"metrics":{"field":"items.price"},"sort":{"items.date":{"order":"desc","nested":{"path":"items","filter":false}}}}}}}',
				400,
				'rest_unsupported_query',
			],
			't-test rejects an invalid sample a filter'    => [
				'{"aggs":{"comparison":{"t_test":{"a":{"field":"price","filter":false},"b":{"field":"price","filter":{"match_all":{}}}}}}}',
				400,
				'rest_unsupported_query',
			],
			't-test rejects an invalid sample b filter'    => [
				'{"aggs":{"comparison":{"t_test":{"a":{"field":"price","filter":{"match_all":{}}},"b":{"field":"price","filter":false}}}}}',
				400,
				'rest_unsupported_query',
			],
			'top metrics forwards a field sort'            => [
				'{"aggs":{"latest":{"top_metrics":{"metrics":{"field":"price"},"sort":{"date":"desc"}}}}}',
				200,
			],
			't-test forwards ordinary sample filters'      => [
				'{"aggs":{"comparison":{"t_test":{"a":{"field":"price","filter":{"term":{"group":"a"}}},"b":{"field":"price","filter":{"term":{"group":"b"}}}}}}}',
				200,
			],
			'non-object JSON'                              => [ '[]', 400 ],
		];
	}

	/**
	 * @dataProvider get_body_lookup_site_roles
	 */
	public function test__query_body_lookup_checks_capability_on_target_site( ?string $target_role, int $expected_status ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}

		$current_site_id = get_current_blog_id();
		$user_id         = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$site_id         = self::factory()->blog->create();
		if ( null !== $target_role ) {
			add_user_to_blog( $site_id, $user_id, $target_role );
		}
		wp_set_current_user( $user_id );

		$index = 'vip-' . FILES_CLIENT_SITE_ID . "-post-{$site_id}-v2";
		$query = '{"query":{"terms":{"tags":{"index":"' . $index . '","id":"1","path":"tags"}}}}';
		$this->assert_query_dispatch( $query, $expected_status );
		$this->assertSame( $current_site_id, get_current_blog_id(), 'Checking a lookup must restore the request site.' );
	}

	public static function get_body_lookup_site_roles(): array {
		return [
			'not a member'              => [ null, 403 ],
			'member without capability' => [ 'subscriber', 403 ],
			'member with capability'    => [ 'administrator', 200 ],
		];
	}

	private function assert_query_dispatch( string $query, int $expected_status, ?string $expected_code = null ): void {
		require_once __DIR__ . '/../../search/includes/functions/ep-get-query-log.php';
		add_action( 'rest_api_init', '\\Automattic\\VIP\\Search\\Dev_Tools\\register_rest_routes' );
		do_action( 'rest_api_init' );
		add_filter( 'ep_pre_request_host', static fn () => 'https://elasticsearch.test' );

		// Observe the outgoing URL and body without connecting to Elasticsearch.
		$dispatched = [];
		add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( &$dispatched ) {
			$dispatched[] = [ $url, $args['body'] ];
			return [
				'headers'  => [],
				'body'     => '{}',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
			];
		}, 10, 3 );

		$index   = 'vip-' . FILES_CLIENT_SITE_ID . '-post-' . get_current_blog_id();
		$url     = "https://elasticsearch.test/{$index}/_search";
		$request = new \WP_REST_Request( 'POST', '/vip/v1/search/dev-tools' );
		$request->set_param( 'url', $url );
		$request->set_param( 'query', $query );
		$response = rest_do_request( $request );

		$this->assertSame( $expected_status, $response->get_status() );
		if ( 200 === $expected_status ) {
			$this->assertSame( [ [ $url, $query ] ], $dispatched );
		} else {
			$this->assertSame( $expected_code ?? ( 403 === $expected_status ? 'rest_forbidden_query_index' : 'rest_invalid_param' ), $response->get_data()['code'] );
			$this->assertSame( [], $dispatched, 'Rejected queries must not reach the HTTP transport.' );
		}
	}

	public function data_provider_queries() {
		$error = new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid JSON', 'query' ) );

		return [
			'valid JSON string'   => [ '{"query":{"match_all":{}}}', true ],
			'invalid JSON string' => [ '{"query":', $error ],
			'decoded object'      => [ [ 'query' => [ 'match_all' => [] ] ], $error ],
			'number'              => [ 123, $error ],
		];
	}

	/**
	 * @dataProvider data_provider_queries
	 */
	public function test__query_validation( $input, $expected ) {
		$val = \Automattic\VIP\Search\Dev_Tools\rest_endpoint_query_validate_callback( $input, new \WP_REST_Request( 'POST' ), 'query' );
		$this->assertEquals( $expected, $val, 'Query validation failed' );
	}
}

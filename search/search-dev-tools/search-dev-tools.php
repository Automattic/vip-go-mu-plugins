<?php
/**
 * Plugin Name: Search Dev Tools
 * Description: Developer tools for Enterprise Search
 * Version:     1.0.0
 * Author:      WordPress VIP
 * Author URI:  https://wpvip.com
 * License:     GPLv2 or later
 * Text Domain: vip-search
 * Domain Path: /lang/
 *
 * @package Automattic\VIP\Search
 */
// phpcs:disable WordPress.PHP.DisallowShortTernary.Found
namespace Automattic\VIP\Search\Dev_Tools;

use Automattic\VIP\Search\Search;
use Automattic\VIP\Search\Versioning;

add_action( 'rest_api_init', __NAMESPACE__ . '\register_rest_routes' );
add_action( 'admin_bar_menu', __NAMESPACE__ . '\admin_bar_node', PHP_INT_MAX );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\enqueue_assets', 11 );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_assets', 11 );
add_filter( 'js_do_concat', __NAMESPACE__ . '\skip_js_do_concat', 10, 2 );
add_action( 'wp_footer', __NAMESPACE__ . '\print_data', 5 ); // Must be below 20 (`wp_print_footer_scripts`)
add_action( 'admin_footer', __NAMESPACE__ . '\print_data', 5 );
add_action( 'ep_add_query_log', __NAMESPACE__ . '\record_cross_site' );

/**
 * Register Dev Tools Endpoint.
 *
 * @return void
 */
function register_rest_routes() {
	register_rest_route(
		'vip/v1',
		'search/dev-tools',
		[
			'methods'             => [
				'POST',
			],
			'callback'            => __NAMESPACE__ . '\rest_callback',
			'permission_callback' => __NAMESPACE__ . '\should_enable_search_dev_tools',
			'args'                => [
				'url'   => [
					'type'              => 'string',
					'required'          => true,
					'validate_callback' => __NAMESPACE__ . '\rest_endpoint_url_validate_callback',
					// Runs after validation, so the callback gets the URL's index names instead of the raw URL
					'sanitize_callback' => __NAMESPACE__ . '\get_search_url_indexes',
				],
				'query' => [
					'type'              => 'string',
					'required'          => true,
					'validate_callback' => __NAMESPACE__ . '\rest_endpoint_query_validate_callback',
				],
			],
		]
	);
}

/**
 * REST API wrapper to query the ES
 *
 * @param \WP_REST_Request $request
 * @return \WP_REST_Response|\WP_Error
 */
function rest_callback( \WP_REST_Request $request ) {
	// WordPress validates arguments before checking the route permission. Only check index
	// permissions here, once the caller is authorized to use Dev Tools.
	$index_error = validate_query_body_indexes( $request['query'] );
	if ( is_wp_error( $index_error ) ) {
		return $index_error;
	}

	$ep     = \ElasticPress\Elasticsearch::factory();
	$result = $ep->remote_request(
		$request['url'] . '/_search',
		[
			'body'   => $request['query'],
			'method' => 'POST',
		],
		[],
		'query'
	);

	if ( ! is_wp_error( $result ) ) {
		$body    = json_decode( wp_remote_retrieve_body( $result ) );
		$code    = wp_remote_retrieve_response_code( $result );
		$message = wp_remote_retrieve_response_message( $result );
		$result  = [
			'body'     => rest_response_body( $body, $code ),
			// Like the page's query log: the status marks a failure even when the body is JSON without an
			// `error` field (e.g. a gateway's `{"message":"Bad Gateway"}`).
			'response' => [
				'code'    => $code,
				'message' => $message,
			],
		];
	} else {
		$result = [
			'body' => $result->get_error_messages(),
		];
	}

	return rest_ensure_response( [ 'result' => $result ] );
}


/**
 * A capability-based check for whether Dev Tools should be enabled or not.
 * Also check for the existence of ep_get_query_log because the plugin won't work without it.
 *
 * @return boolean
 */
function should_enable_search_dev_tools(): bool {
	return ( current_user_can( get_dev_tools_cap() ) || ( function_exists( 'is_debug_mode_enabled' ) && is_debug_mode_enabled() ) ) && function_exists( 'ep_get_query_log' );
}

/**
 * Capability required to use Dev Tools.
 *
 * @return string
 */
function get_dev_tools_cap() {
	return apply_filters( 'vip_search_dev_tools_cap', 'manage_options' );
}

/**
 * Validate the request query - it must be a string containing valid JSON.
 *
 * A JSON request body can decode this param into a non-string, so check the type before decoding.
 *
 * @param mixed $value
 * @param WP_Rest_Request $request
 * @param string $param key
 * @return mixed true if valid, WP_Error if not.
 */
function rest_endpoint_query_validate_callback( $value, $request, $param ) {
	if ( is_string( $value ) ) {
		json_decode( $value );

		if ( JSON_ERROR_NONE === json_last_error() ) {
			return true;
		}
	}

	return new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid JSON', $param ) );
}

/**
 * Check the decoded body before forwarding the original JSON (including exact numeric literals).
 *
 * @param mixed $body Raw search body.
 * @return \WP_Error|null Error if the body is not allowed.
 */
function validate_query_body_indexes( $body ): ?\WP_Error {
	$query = is_string( $body ) ? json_decode( $body ) : null;
	if ( ! is_object( $query ) ) {
		return new \WP_Error( 'rest_invalid_param', 'query must be a JSON object', [ 'status' => 400 ] );
	}

	// PHP collapses duplicate names when decoding; reject any body the walk would only see in part.
	if ( count_json_member_separators( $body ) !== count_query_body_members( $query ) ) {
		return new \WP_Error( 'rest_invalid_param', 'query must not contain duplicate object keys', [ 'status' => 400 ] );
	}

	$index_pattern   = search_index_name_pattern();
	$allowed_indexes = [];
	$index_error     = null;
	foreach ( query_body_index_references( $query ) as $index ) {
		if ( $index instanceof \WP_Error ) {
			return $index;
		}
		if ( ! is_string( $index ) || ! preg_match( "#^$index_pattern$#D", $index ) || ( ! isset( $allowed_indexes[ $index ] ) && ! can_search_index( $index ) ) ) {
			$index_error = new \WP_Error(
				'rest_forbidden_query_index',
				'The query contains an index reference that is not allowed.',
				[ 'status' => 403 ]
			);
			break;
		}
		$allowed_indexes[ $index ] = true;
	}

	return $index_error;
}

/**
 * Report a search structure that cannot be inspected for index references.
 *
 * @return \WP_Error
 */
function unsupported_search_body_error(): \WP_Error {
	return new \WP_Error( 'rest_unsupported_query', 'The query contains an invalid or unsupported search structure.', [ 'status' => 400 ] );
}

/**
 * Count member separators outside JSON strings. The caller has already validated the JSON.
 *
 * @param string $body Raw JSON body.
 * @return int
 */
function count_json_member_separators( string $body ): int {
	$count     = 0;
	$in_string = false;
	$escaped   = false;

	for ( $i = 0, $length = strlen( $body ); $i < $length; ++$i ) {
		$character = $body[ $i ];
		if ( $escaped ) {
			$escaped = false;
		} elseif ( $in_string && '\\' === $character ) {
			$escaped = true;
		} elseif ( '"' === $character ) {
			$in_string = ! $in_string;
		} elseif ( ! $in_string && ':' === $character ) {
			++$count;
		}
	}

	return $count;
}

/**
 * Count JSON object members, including members inside nested arrays.
 *
 * @param array|object $node Part of the decoded search body.
 * @return int
 */
function count_query_body_members( $node ): int {
	$count = is_object( $node ) ? count( (array) $node ) : 0;
	foreach ( $node as $value ) {
		if ( is_object( $value ) || is_array( $value ) ) {
			$count += count_query_body_members( $value );
		}
	}

	return $count;
}

/**
 * Find secondary reads in Elasticsearch 7/8 search bodies at known query positions.
 * Aggregation names, metadata and field names are not query clauses.
 * This is defense in depth, not a substitute for backend authorization of secondary reads.
 *
 * @param object $body Decoded search body.
 * @return \Generator Index references or an error for unsupported syntax.
 */
function query_body_index_references( object $body ): \Generator {
	// Reject unsupported search sections instead of silently forwarding them to Elasticsearch.
	$sections = [
		'_source',
		'aggs',
		'aggregations',
		'collapse',
		'docvalue_fields',
		'explain',
		'fields',
		'from',
		'highlight',
		'indices_boost',
		'knn',
		'min_score',
		'post_filter',
		'profile',
		'query',
		'rescore',
		'runtime_mappings',
		'script_fields',
		'search_after',
		'seq_no_primary_term',
		'size',
		'slice',
		'sort',
		'stats',
		'stored_fields',
		'suggest',
		'terminate_after',
		'timeout',
		'track_scores',
		'track_total_hits',
		'version',
	];
	foreach ( array_keys( get_object_vars( $body ) ) as $name ) {
		if ( ! in_array( $name, $sections, true ) ) {
			yield unsupported_search_body_error();
			return;
		}
	}

	foreach ( [ 'query', 'post_filter' ] as $name ) {
		if ( property_exists( $body, $name ) ) {
			yield from query_node_index_references( $body->$name );
		}
	}

	foreach ( [ 'aggs', 'aggregations' ] as $name ) {
		if ( property_exists( $body, $name ) ) {
			yield from aggregation_index_references( $body->$name );
		}
	}

	if ( property_exists( $body, 'runtime_mappings' ) ) {
		if ( ! is_object( $body->runtime_mappings ) ) {
			yield unsupported_search_body_error();
			return;
		}
		yield from runtime_mapping_index_references( $body->runtime_mappings );
	}

	if ( property_exists( $body, 'knn' ) ) {
		yield from knn_index_references( $body->knn );
	}

	if ( property_exists( $body, 'highlight' ) ) {
		yield from highlight_index_references( $body->highlight );
	}

	if ( property_exists( $body, 'collapse' ) ) {
		if ( ! is_object( $body->collapse ) || ! is_string( $body->collapse->field ?? null ) ||
			array_diff( array_keys( get_object_vars( $body->collapse ) ), [ 'field', 'inner_hits', 'max_concurrent_group_searches' ] ) ) {
			yield unsupported_search_body_error();
			return;
		}
		if ( property_exists( $body->collapse, 'inner_hits' ) ) {
			yield from search_hit_index_references( $body->collapse->inner_hits, true );
		}
	}

	if ( property_exists( $body, 'sort' ) ) {
		yield from sort_index_references( $body->sort );
	}
	if ( property_exists( $body, 'rescore' ) ) {
		yield from rescore_index_references( $body->rescore );
	}
	if ( property_exists( $body, 'suggest' ) ) {
		yield from suggestion_index_references( $body->suggest );
	}
}

/**
 * Reject phrase collate queries because their templates cannot be inspected here.
 *
 * @param mixed $suggestions Suggest definitions.
 * @return \Generator Unsupported syntax errors.
 */
function suggestion_index_references( $suggestions ): \Generator {
	if ( ! is_object( $suggestions ) ) {
		yield unsupported_search_body_error();
		return;
	}

	foreach ( $suggestions as $name => $suggestion ) {
		if ( 'text' === $name && is_string( $suggestion ) ) {
			continue;
		}
		if ( ! is_object( $suggestion ) ||
			array_diff( array_keys( get_object_vars( $suggestion ) ), [ 'text', 'prefix', 'regex', 'term', 'phrase', 'completion' ] ) ||
			( property_exists( $suggestion, 'phrase' ) && ( ! is_object( $suggestion->phrase ) || property_exists( $suggestion->phrase, 'collate' ) ) ) ) {
			yield unsupported_search_body_error();
			return;
		}
	}
}

/**
 * Inspect nested filters on sort definitions, including chained nested sorts.
 *
 * @param mixed $sort Sort definition or list of definitions.
 * @return \Generator Index references.
 */
function sort_index_references( $sort ): \Generator {
	foreach ( is_array( $sort ) ? $sort : [ $sort ] as $definition ) {
		if ( is_string( $definition ) ) {
			continue;
		}
		if ( ! is_object( $definition ) ) {
			yield unsupported_search_body_error();
			return;
		}

		foreach ( $definition as $field ) {
			if ( is_string( $field ) ) {
				continue;
			}
			if ( ! is_object( $field ) ) {
				yield unsupported_search_body_error();
				return;
			}
			if ( property_exists( $field, 'nested_filter' ) ) {
				yield from query_node_index_references( $field->nested_filter );
			}

			$nested = $field->nested ?? null;
			while ( null !== $nested ) {
				if ( ! is_object( $nested ) || array_diff( array_keys( get_object_vars( $nested ) ), [ 'path', 'filter', 'max_children', 'nested' ] ) ) {
					yield unsupported_search_body_error();
					return;
				}

				if ( isset( $nested->filter ) ) {
					yield from query_node_index_references( $nested->filter );
				}

				$nested = $nested->nested ?? null;
			}
		}
	}
}

/**
 * Inspect options common to inner hits and the top_hits aggregation.
 *
 * @param mixed $hits Hit options, or a list of inner hit definitions.
 * @param bool  $allow_collapse Whether these hits can use second-level field collapse.
 * @return \Generator Index references.
 */
function search_hit_index_references( $hits, bool $allow_collapse = false ): \Generator {
	foreach ( is_array( $hits ) ? $hits : [ $hits ] as $hit ) {
		if ( ! is_object( $hit ) || array_diff( array_keys( get_object_vars( $hit ) ), [
			'_source',
			'docvalue_fields',
			'explain',
			'fields',
			'from',
			'highlight',
			'ignore_unmapped',
			'name',
			'script_fields',
			'seq_no_primary_term',
			'size',
			'sort',
			'stored_fields',
			'track_scores',
			'version',
		], $allow_collapse ? [ 'collapse' ] : [] ) ) {
			yield unsupported_search_body_error();
			return;
		}

		if ( property_exists( $hit, 'collapse' ) && ( ! is_object( $hit->collapse ) || ! is_string( $hit->collapse->field ?? null ) || count( get_object_vars( $hit->collapse ) ) !== 1 ) ) {
			yield unsupported_search_body_error();
			return;
		}

		if ( property_exists( $hit, 'highlight' ) ) {
			yield from highlight_index_references( $hit->highlight );
		}
		if ( property_exists( $hit, 'sort' ) ) {
			yield from sort_index_references( $hit->sort );
		}
	}
}

/**
 * Inspect rescore queries, accepting either a single rescore or a list.
 *
 * @param mixed $rescores Rescore definition or list of definitions.
 * @return \Generator Index references.
 */
function rescore_index_references( $rescores ): \Generator {
	foreach ( is_array( $rescores ) ? $rescores : [ $rescores ] as $rescore ) {
		if ( ! is_object( $rescore ) || ! is_object( $rescore->query ?? null ) ||
			array_diff( array_keys( get_object_vars( $rescore ) ), [ 'query', 'window_size' ] ) ||
			array_diff( array_keys( get_object_vars( $rescore->query ) ), [ 'rescore_query', 'query_weight', 'rescore_query_weight', 'score_mode' ] ) ) {
			yield unsupported_search_body_error();
			return;
		}
		yield from query_node_index_references( $rescore->query->rescore_query ?? null );
	}
}

/**
 * Inspect an actual query clause or an array of query clauses.
 *
 * @param mixed $node Query clause or array of clauses.
 * @param bool  $allow_list Whether this position accepts a list of clauses.
 * @return \Generator Index references.
 */
function query_node_index_references( $node, bool $allow_list = false ): \Generator {
	if ( $allow_list && is_array( $node ) ) {
		foreach ( $node as $clause ) {
			yield from query_node_index_references( $clause );
		}
		return;
	}

	if ( ! is_object( $node ) || 1 !== count( get_object_vars( $node ) ) ) {
		yield unsupported_search_body_error();
		return;
	}

	foreach ( $node as $name => $value ) {
		if ( ! is_object( $value ) ) {
			yield unsupported_search_body_error();
			return;
		}

		$options = compound_query_options( $name );
		if ( null !== $options ) {
			yield from compound_query_index_references( $name, $value, $options );
		} elseif ( in_array( $name, [ 'terms', 'more_like_this', 'geo_shape', 'shape', 'percolate', 'wrapper' ], true ) ) {
			yield from direct_query_body_index_references( $name, $value );
		} elseif ( ! is_supported_leaf_query_clause( $name ) ) {
			yield unsupported_search_body_error();
			return;
		}
	}
}

/**
 * Whether a query clause is supported and contains no subqueries or secondary reads.
 *
 * @param string $name Clause name.
 * @return bool
 */
function is_supported_leaf_query_clause( string $name ): bool {
	return in_array( $name, [
		'combined_fields',
		'common',
		'distance_feature',
		'exists',
		'fuzzy',
		'geo_bounding_box',
		'geo_distance',
		'geo_polygon',
		'geo_grid',
		'ids',
		'intervals',
		'match',
		'match_all',
		'match_bool_prefix',
		'match_none',
		'match_phrase',
		'match_phrase_prefix',
		'multi_match',
		'parent_id',
		'prefix',
		'query_string',
		'range',
		'rank_feature',
		'regexp',
		'script',
		'simple_query_string',
		'span_term',
		'term',
		'terms_set',
		'wildcard',
	], true );
}

/**
 * List the accepted non-query options for each compound clause.
 *
 * @param string $name Clause name.
 * @return array|null Options, or null if this is not a supported compound clause.
 */
function compound_query_options( string $name ): ?array {
	return match ( $name ) {
		'bool' => [ 'adjust_pure_negative', 'minimum_should_match', 'disable_coord' ],
		'boosting' => [ 'negative_boost' ],
		'constant_score' => [],
		'dis_max' => [ 'tie_breaker' ],
		'function_score' => [ 'boost_mode', 'score_mode', 'max_boost', 'min_score', 'weight', 'random_score', 'script_score', 'field_value_factor', 'gauss', 'linear', 'exp' ],
		'nested' => [ 'path', 'score_mode', 'ignore_unmapped' ],
		'has_child' => [ 'type', 'score_mode', 'min_children', 'max_children', 'ignore_unmapped' ],
		'has_parent' => [ 'parent_type', 'score', 'ignore_unmapped' ],
		'script_score' => [ 'script', 'min_score' ],
		'pinned' => [ 'ids', 'docs' ],
		'rule' => [ 'ruleset_id', 'ruleset_ids', 'match_criteria' ],
		'knn' => [ 'field', 'query_vector', 'query_vector_builder', 'k', 'num_candidates', 'similarity', 'rescore_vector', 'visit_percentage' ],
		'span_near' => [ 'slop', 'in_order', 'collect_payloads' ],
		'span_not' => [ 'dist', 'pre', 'post' ],
		'span_first' => [ 'end' ],
		'span_field_masking', 'field_masking_span' => [ 'field' ],
		'span_or', 'span_containing', 'span_within', 'span_multi' => [],
		default => null,
	};
}

/**
 * Descend only through query-bearing members, not arbitrary field names or metadata.
 *
 * @param string $type Clause type.
 * @param object $clause Compound query clause.
 * @param array  $options Accepted non-query options.
 * @return \Generator Index references.
 */
function compound_query_index_references( string $type, object $clause, array $options ): \Generator {
	$query_members = [ 'query', 'filter', 'must', 'must_not', 'mustNot', 'should', 'positive', 'negative', 'queries', 'clauses', 'include', 'exclude', 'match', 'big', 'little', 'organic' ];
	$list_members  = match ( $type ) {
		'bool' => [ 'must', 'must_not', 'mustNot', 'should', 'filter' ],
		'knn' => [ 'filter' ],
		'dis_max' => [ 'queries' ],
		'span_near', 'span_or' => [ 'clauses' ],
		default => [],
	};
	foreach ( $clause as $name => $value ) {
		if ( in_array( $name, $query_members, true ) ) {
			yield from query_node_index_references( $value, in_array( $name, $list_members, true ) );
		} elseif ( 'inner_hits' === $name ) {
			yield from search_hit_index_references( $value );
		} elseif ( 'functions' === $name && is_array( $value ) ) {
			foreach ( $value as $function ) {
				if ( ! is_object( $function ) || array_diff( array_keys( get_object_vars( $function ) ), $options, [ 'filter' ] ) ) {
					yield unsupported_search_body_error();
					return;
				}
				if ( property_exists( $function, 'filter' ) ) {
					yield from query_node_index_references( $function->filter );
				}
			}
		} elseif ( ! in_array( $name, $options, true ) && ! in_array( $name, [ '_name', 'boost' ], true ) ) {
			yield unsupported_search_body_error();
			return;
		}
	}
}

/**
 * Inspect filters in top-level kNN search definitions.
 *
 * @param mixed $knn kNN search definition or list of definitions.
 * @return \Generator Index references.
 */
function knn_index_references( $knn ): \Generator {
	foreach ( is_array( $knn ) ? $knn : [ $knn ] as $search ) {
		if ( ! is_object( $search ) ) {
			yield unsupported_search_body_error();
			return;
		}
		yield from compound_query_index_references( 'knn', $search, compound_query_options( 'knn' ) );
	}
}

/**
 * Inspect global and per-field highlight queries, without interpreting field names.
 *
 * @param mixed $highlight Highlight definition.
 * @return \Generator Index references.
 */
function highlight_index_references( $highlight ): \Generator {
	if ( ! is_object( $highlight ) ) {
		yield unsupported_search_body_error();
		return;
	}

	if ( property_exists( $highlight, 'highlight_query' ) ) {
		yield from query_node_index_references( $highlight->highlight_query );
	}

	if ( ! property_exists( $highlight, 'fields' ) ) {
		return;
	}

	$fields = $highlight->fields;
	foreach ( is_array( $fields ) ? $fields : [ $fields ] as $field_map ) {
		if ( ! is_object( $field_map ) ) {
			yield unsupported_search_body_error();
			return;
		}
		yield from highlight_field_index_references( $field_map );
	}
}

/**
 * Inspect options in one highlight field map.
 *
 * @param object $fields Highlight fields keyed by field name.
 * @return \Generator Index references.
 */
function highlight_field_index_references( object $fields ): \Generator {
	foreach ( $fields as $field ) {
		if ( ! is_object( $field ) ) {
			yield unsupported_search_body_error();
			return;
		}
		if ( property_exists( $field, 'highlight_query' ) ) {
			yield from query_node_index_references( $field->highlight_query );
		}
	}
}

/**
 * Traverse aggregation definitions while ignoring their names and metadata.
 *
 * @param mixed $aggregations Aggregation definitions.
 * @return \Generator Index references.
 */
function aggregation_index_references( $aggregations ): \Generator {
	if ( ! is_object( $aggregations ) ) {
		yield unsupported_search_body_error();
		return;
	}

	foreach ( $aggregations as $aggregation ) {
		if ( ! is_object( $aggregation ) ) {
			yield unsupported_search_body_error();
			return;
		}
		yield from aggregation_definition_index_references( $aggregation );
	}
}

/**
 * Inspect query-bearing members of one aggregation definition and its children.
 *
 * @param object $aggregation Aggregation definition.
 * @return \Generator Index references.
 */
function aggregation_definition_index_references( object $aggregation ): \Generator {
	$types           = array_diff( array_keys( get_object_vars( $aggregation ) ), [ 'aggs', 'aggregations', 'meta' ] );
	$supported_types = [
		'adjacency_matrix',
		'auto_date_histogram',
		'avg',
		'avg_bucket',
		'boxplot',
		'bucket_script',
		'bucket_selector',
		'bucket_sort',
		'cardinality',
		'children',
		'composite',
		'cumulative_cardinality',
		'cumulative_sum',
		'date_histogram',
		'date_range',
		'derivative',
		'diversified_sampler',
		'extended_stats',
		'extended_stats_bucket',
		'filter',
		'filters',
		'geo_bounds',
		'geo_centroid',
		'geo_distance',
		'geo_line',
		'geohash_grid',
		'geohex_grid',
		'geotile_grid',
		'global',
		'histogram',
		'ip_prefix',
		'ip_range',
		'matrix_stats',
		'max',
		'max_bucket',
		'median_absolute_deviation',
		'min',
		'min_bucket',
		'missing',
		'moving_fn',
		'moving_percentiles',
		'multi_terms',
		'nested',
		'normalize',
		'parent',
		'percentile_ranks',
		'percentiles',
		'percentiles_bucket',
		'range',
		'rare_terms',
		'rate',
		'reverse_nested',
		'random_sampler',
		'sampler',
		'scripted_metric',
		'serial_diff',
		'significant_terms',
		'significant_text',
		'stats',
		'stats_bucket',
		'string_stats',
		'sum',
		'sum_bucket',
		'terms',
		'top_hits',
		'top_metrics',
		't_test',
		'value_count',
		'variable_width_histogram',
		'weighted_avg',
	];
	if ( 1 !== count( $types ) || array_diff( $types, $supported_types ) || ! is_object( $aggregation->{reset( $types )} ) ) {
		yield unsupported_search_body_error();
		return;
	}

	yield from aggregation_filter_index_references( $aggregation );

	if ( isset( $aggregation->top_hits ) ) {
		yield from search_hit_index_references( $aggregation->top_hits );
	}

	if ( isset( $aggregation->top_metrics ) && property_exists( $aggregation->top_metrics, 'sort' ) ) {
		yield from sort_index_references( $aggregation->top_metrics->sort );
	}

	foreach ( [ 'aggs', 'aggregations' ] as $name ) {
		if ( isset( $aggregation->$name ) ) {
			yield from aggregation_index_references( $aggregation->$name );
		}
	}
}

/**
 * Inspect query filters at the known aggregation positions.
 *
 * @param object $aggregation Aggregation definition.
 * @return \Generator Index references.
 */
function aggregation_filter_index_references( object $aggregation ): \Generator {
	if ( isset( $aggregation->filter ) ) {
		yield from query_node_index_references( $aggregation->filter );
	}

	if ( is_object( $aggregation->adjacency_matrix->filters ?? null ) ) {
		yield from query_node_index_references( (array) $aggregation->adjacency_matrix->filters, true );
	}

	foreach ( [ 'significant_terms', 'significant_text' ] as $type ) {
		if ( isset( $aggregation->$type->background_filter ) ) {
			yield from query_node_index_references( $aggregation->$type->background_filter );
		}
	}

	if ( isset( $aggregation->filters->filters ) ) {
		$filters = $aggregation->filters->filters;
		yield from query_node_index_references( is_object( $filters ) ? (array) $filters : $filters, true );
	}

	if ( isset( $aggregation->t_test ) ) {
		foreach ( [ 'a', 'b' ] as $name ) {
			if ( ! property_exists( $aggregation->t_test, $name ) ) {
				continue;
			}

			$sample = $aggregation->t_test->$name;
			if ( ! is_object( $sample ) ) {
				yield unsupported_search_body_error();
				return;
			}

			if ( property_exists( $sample, 'filter' ) ) {
				yield from query_node_index_references( $sample->filter );
			}
		}
	}
}

/**
 * Find index references directly under a named search-body object.
 *
 * @param string|int $name Search-body member name.
 * @param object     $value Decoded JSON object.
 * @return \Generator Index references or an error for unsupported syntax.
 */
function direct_query_body_index_references( $name, object $value ): \Generator {
	switch ( $name ) {
		case 'terms':
			yield from terms_lookup_index_references( $value );
			break;

		case 'more_like_this':
			yield from more_like_this_index_references( $value );
			break;

		case 'geo_shape':
		case 'shape':
			yield from indexed_shape_index_references( $value );
			break;

		case 'percolate':
			if ( property_exists( $value, 'index' ) ) {
				yield $value->index;
			}
			break;

		case 'wrapper':
			// The nested query is encoded and not visible to the JSON walk.
			yield unsupported_search_body_error();
			break;

		default:
			break;
	}
}

/**
 * Find indexes in actual terms lookup clauses.
 *
 * @param object $terms Terms query body.
 * @return \Generator Index references.
 */
function terms_lookup_index_references( object $terms ): \Generator {
	foreach ( $terms as $lookup ) {
		// A terms lookup requires both an id and path. Do not confuse it with
		// options or metadata on an aggregation named "terms".
		if ( is_object( $lookup ) && isset( $lookup->id, $lookup->path ) ) {
			yield $lookup->index ?? null;
		}
	}
}

/**
 * Find indexes in more-like-this document references.
 *
 * @param object $query More-like-this query body.
 * @return \Generator Index references.
 */
function more_like_this_index_references( object $query ): \Generator {
	foreach ( [ $query->like ?? [], $query->unlike ?? [] ] as $items ) {
		foreach ( is_array( $items ) ? $items : [ $items ] as $item ) {
			if ( is_object( $item ) && property_exists( $item, '_index' ) ) {
				yield $item->_index;
			}
		}
	}
}

/**
 * Find indexes in indexed shape references.
 *
 * @param object $query Shape query body.
 * @return \Generator Index references.
 */
function indexed_shape_index_references( object $query ): \Generator {
	foreach ( $query as $field ) {
		if ( isset( $field->indexed_shape ) ) {
			// Without an explicit index, Elasticsearch looks up the shape in `shapes`.
			yield $field->indexed_shape->index ?? null;
		}
	}
}

/**
 * Find target indexes in runtime lookup mappings.
 *
 * @param object $mappings Runtime mappings.
 * @return \Generator Index references.
 */
function runtime_mapping_index_references( object $mappings ): \Generator {
	foreach ( $mappings as $field ) {
		if ( ! is_object( $field ) ) {
			yield unsupported_search_body_error();
			return;
		}
		if ( 'lookup' === ( $field->type ?? null ) ) {
			yield $field->target_index ?? null;
		}
	}
}

/**
 * Validate the request URL - we should only allow search URLs.
 *
 * @param mixed $value
 * @param WP_Rest_Request $request
 * @param string $param key
 * @return mixed true if valid, WP_Error if not.
 */
function rest_endpoint_url_validate_callback( $value, $request, $param ) {
	return null === get_search_url_indexes( $value )
		? new \WP_Error( 'rest_invalid_param', sprintf( '%s is not a valid allowed URL', $param ) )
		: true;
}

/**
 * Pattern for one literal index name in this environment, without anchors or delimiters.
 *
 * @return string
 */
function search_index_name_pattern(): string {
	return 'vip-' . preg_quote( (string) FILES_CLIENT_SITE_ID, '#' ) . '-[a-z0-9_-]+';
}

/**
 * Get the comma-separated index names from a URL whose path is exactly `/{index}[,{index}...]/_search`
 * with every index one the current user may search, or null for any other URL (e.g. with dot segments).
 *
 * @param mixed $url
 * @return string|null
 */
function get_search_url_indexes( $url ): ?string {
	$index = search_index_name_pattern();
	$path  = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PATH ) : null;

	if ( ! is_string( $path ) || ! preg_match( "#^/($index(?:,$index)*)/_search$#D", $path, $matches ) ) {
		return null;
	}

	foreach ( explode( ',', $matches[1] ) as $index_name ) {
		if ( ! can_search_index( $index_name ) ) {
			return null;
		}
	}

	return $matches[1];
}

/**
 * Whether the current user may search one of this environment's indexes: any of them as a super admin, otherwise
 * a site's own index (not a global index or network alias) of the current site, or of another site where they have
 * the Dev Tools capability.
 *
 * @param string $index_name Index name.
 * @return bool
 */
function can_search_index( string $index_name ): bool {
	$index_info = Versioning::parse_index_name( $index_name );
	$blog_id    = is_wp_error( $index_info ) ? 0 : ( $index_info['blog_id'] ?? 0 );
	if ( is_super_admin() || get_current_blog_id() === $blog_id ) {
		return true;
	}

	// Membership also keeps switch_to_blog() away from sites that don't exist
	if ( ! $blog_id || ! is_multisite() || ! is_user_member_of_blog( get_current_user_id(), $blog_id ) ) {
		return false;
	}

	switch_to_blog( $blog_id );
	$allowed = current_user_can( get_dev_tools_cap() );
	restore_current_blog();
	return $allowed;
}

/**
 * Add our scripts and styles.
 *
 * @return void
 */
function enqueue_assets() {
	if ( ! should_enable_search_dev_tools() ) {
		return;
	}

	$assets_dir = __DIR__ . '/build';
	$assets_url = plugin_dir_url( __FILE__ ) . 'build';

	wp_enqueue_script( 'vip-search-dev-tools', $assets_url . '/bundle.js', [], filemtime( $assets_dir . '/bundle.js' ), true );
	wp_enqueue_style( 'vip-search-dev-tools', $assets_url . '/bundle.css', [], filemtime( $assets_dir . '/bundle.css' ) );
}

/**
 * Print all the necessary data as a global that's used to populate the SearchContext.
 * Also print the portal mount point.
 *
 * @return void
 */
function print_data() {
	if ( ! should_enable_search_dev_tools() ) {
		return;
	}

	$queries = array_values(
		array_filter(
			ep_get_query_log(),
			function ( $query ) {
				return false !== stripos( $query['url'], '_search' );
			}
		)
	);

	$mapped_queries = array_map(
		function ( $query ) {
			// The happy path: we sanitize query response, and if a body is empty we populate an empty object
			if ( is_array( $query['request'] ) ) {
				$query['request']['body'] = sanitize_query_response( json_decode( $query['request']['body'] ) ?? (object) [] );
				// Network error.
			} elseif ( is_wp_error( $query['request'] ) ) {
				$query['request'] = [
					'body'     => [
						'took'  => intval( ( $query['time_finish'] - $query['time_start'] ) * 1000 ),
						'error' => $query['request'],
					],
					'response' => [
						'code'    => 'timeout',
						'message' => 'Request failure',
					],
				];
				// Handle any other weirdness by including catch all.
			} else {
				$query['request'] = [
					'body'     => [
						'took'  => intval( ( $query['time_finish'] - $query['time_start'] ) * 1000 ),
						'error' => 'Unknown error, please contact VIP for further investigation',
					],
					'response' => [
						'code'    => 'unknown',
						'message' => 'Request failure',
					],
				];
			}

			// Whether the search left its site, as noted while it ran (judged now only for anything logged before
			// Dev Tools was listening).
			$index_part          = (string) Search::instance()->get_index_name_for_url( $query['url'] );
			$query['cross_site'] = cross_site_decisions()[ query_log_key( $query ) ] ?? is_cross_site_request( $index_part );

			$query['args']['body'] = json_decode( $query['args']['body'], true );
			$query['args']['body'] = array_merge( [ 'profile' => false ], $query['args']['body'] );
			// We only want to show booleans (either true or false) or other values that would cast to boolean true (non-empty strings, arrays and non-0 ints),
			// Because the full list of core query arguments is > 60 elements long and it doesn't look good on the frontend.
			$query['query_args'] = array_filter(
				$query['query_args'],
				function ( $v ) {
					return is_bool( $v ) || ( ! is_bool( $v ) && $v );
				}
			);
			// Network alias queries: the indexes the alias reached, or a flag when they couldn't be looked up.
			return array_merge( $query, get_alias_details( $index_part ) );
		},
		$queries
	);

	$data = [
		'status'      => 'enabled',
		'queries'     => $mapped_queries,
		'information' => get_information(),
		'nonce'       => wp_create_nonce( 'wp_rest' ),
		'ajaxurl'     => rest_url( 'vip/v1/search/dev-tools' ),
	];

	// Compact, not pretty-printed: this holds every query's full request and response on each page view, and
	// indentation made it ~3x larger (189 KB vs 60 KB on a search page). Slashes stay unescaped for size;
	// JSON_HEX_TAG encodes `<` and `>` instead, so content like `</script>` in a post title can't close the tag.
	wp_print_inline_script_tag( sprintf( 'var VIPSearchDevTools = %s;', wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ) ) );
	?>
<div id="search-dev-tools-portal"></div>
	<?php
}

/**
 * General Search information shown in the Dev Tools info strip.
 * Each item has a stable `key` the frontend can rely on, a display `label` and a `value`.
 *
 * @param Search|null $search_instance Search instance; defaults to the global one (injectable for tests).
 * @return array[] Information items.
 */
function get_information( ?Search $search_instance = null ): array {
	$search_instance = $search_instance ?? Search::instance();
	$is_rate_limited = Search::is_rate_limited() || $search_instance->queue->is_indexing_ratelimited();
	if ( $is_rate_limited ) {
		$rate_limit   = [ 'search: ' . ( Search::is_rate_limited() ? sprintf( 'yes (%d of %d)', Search::get_query_count(), Search::$max_query_count ) : 'no' ) ];
		$rate_limit[] = 'indexing: ' . ( $search_instance->queue->is_indexing_ratelimited() ? 'yes' : 'no' );
	} else {
		$rate_limit = 'no';
	}

	$concurrent_requests = 0;
	if ( is_callable( [ $search_instance->concurrency_limiter, 'get_backend' ] ) ) {
		$concurrent_requests = $search_instance->concurrency_limiter->get_backend()->get_value();
	}

	return [
		[
			'key'     => 'es_version',
			'label'   => 'Elasticsearch',
			'value'   => get_current_elasticsearch_version(),
			'options' => [
				'collapsible' => false,
			],
		],
		[
			'key'     => 'rate_limited',
			'label'   => 'Rate limited',
			'value'   => $rate_limit,
			'options' => [
				'collapsible' => false,
			],
		],
		[
			'key'     => 'concurrent_requests',
			'label'   => 'Concurrent',
			'value'   => $concurrent_requests,
			'options' => [
				'collapsible' => false,
			],
		],
		[
			'key'     => 'post_types',
			'label'   => 'Post types',
			'value'   => array_values( \ElasticPress\Indexables::factory()->get( 'post' )->get_indexable_post_types() ),
			'options' => [
				'collapsible' => true,
			],
		],
		[
			'key'     => 'post_statuses',
			'label'   => 'Statuses',
			'value'   => array_values( \ElasticPress\Indexables::factory()->get( 'post' )->get_indexable_post_status() ),
			'options' => [
				'collapsible' => true,
			],
		],
		[
			'key'     => 'meta_allow_list',
			'label'   => 'Meta',
			'value'   => get_meta_for_all_indexable_post_types(),
			'options' => [
				'collapsible' => true,
			],
		],
	];
}

/**
 * Whether a search request left the current site: it named an index that isn't one of this site's own (the
 * network alias for `'sites' => 'all'`, or other sites' indexes). This reads the index ElasticPress actually
 * chose, so its scope rules (`sites`, `ep_search_scope`, network mode) aren't repeated here.
 *
 * @param string $index_part Index part of the request URL (see Search::get_index_name_for_url()).
 * @return bool Cross-site request.
 */
function is_cross_site_request( string $index_part ): bool {
	if ( '' === $index_part || ! is_multisite() ) {
		return false;
	}
	$own = array_map( fn ( $indexable ) => $indexable->get_index_name(), \ElasticPress\Indexables::factory()->get_all() );
	return (bool) array_diff( explode( ',', $index_part ), $own );
}

/**
 * Key tying a query log entry to the decision record_cross_site() noted for it.
 *
 * @param array $query Query log entry.
 * @return string Key.
 */
function query_log_key( array $query ): string {
	return ( $query['url'] ?? '' ) . '|' . ( $query['time_start'] ?? '' );
}

/**
 * Cross-site decisions noted while requests ran, keyed by query_log_key().
 *
 * @param array|null $query    Query log entry to note a decision for, or null to only read.
 * @param bool       $decision Decision for `$query`.
 * @return bool[] Decisions so far.
 */
function cross_site_decisions( ?array $query = null, bool $decision = false ): array {
	static $decisions = [];
	if ( null !== $query ) {
		$decisions[ query_log_key( $query ) ] = $decision;
	}
	return $decisions;
}

/**
 * On `ep_add_query_log`: note whether a search left its site while that site is still current. print_data()
 * runs in the footer, where a query made inside switch_to_blog() would be judged against the wrong site.
 *
 * @param array $query Query log entry.
 * @return void
 */
function record_cross_site( $query ): void {
	// Same condition as ElasticPress's query log: without the log there's nothing to show.
	$logging = ( defined( 'WP_DEBUG' ) && constant( 'WP_DEBUG' ) ) || ( defined( 'WP_EP_DEBUG' ) && constant( 'WP_EP_DEBUG' ) );
	if ( ! $logging || ! is_multisite() || ! is_array( $query ) || false === stripos( (string) ( $query['url'] ?? '' ), '_search' ) ) {
		return;
	}
	cross_site_decisions( $query, is_cross_site_request( (string) Search::instance()->get_index_name_for_url( $query['url'] ) ) );
}

/**
 * Whether an index part names a network alias (`vip-123-post-all`), which `'sites' => 'all'` queries search.
 *
 * @param string $index_part Index part of a request URL.
 * @return bool Network alias.
 */
function is_network_alias( string $index_part ): bool {
	return '' !== $index_part && ! str_contains( $index_part, ',' ) && str_ends_with( $index_part, '-all' );
}

/**
 * What to report about a query's network alias, so the UI never presents the alias itself as an index.
 *
 * @param string $index_part Index part of a request URL.
 * @return array `alias_indexes` with the indexes behind the alias, `alias_unresolved` when they couldn't be looked
 *               up, or nothing when the query didn't use a network alias.
 */
function get_alias_details( string $index_part ): array {
	if ( ! is_network_alias( $index_part ) ) {
		return [];
	}
	$indexes = get_alias_indexes( $index_part );
	return $indexes ? [ 'alias_indexes' => $indexes ] : [ 'alias_unresolved' => true ];
}

/**
 * Concrete indexes behind a network alias index (`vip-123-post-all`, used for `'sites' => 'all'`).
 * Only alias names trigger a lookup, once per request, and it is capped at VIP's global ES timeout (2s on web).
 * Not cached across requests on purpose: a dev tool should show the alias as it is right now, e.g. right after
 * `wp vip-search recreate-network-alias`.
 *
 * @param string $index_part Index part of a request URL.
 * @return string[] Sorted index names, or [] when this is not a network alias or the lookup fails.
 */
function get_alias_indexes( string $index_part ): array {
	static $cache = [];

	if ( ! is_network_alias( $index_part ) ) {
		return [];
	}

	if ( isset( $cache[ $index_part ] ) ) {
		return $cache[ $index_part ];
	}

	$indexes  = [];
	$response = \ElasticPress\Elasticsearch::factory()->remote_request( $index_part . '/_alias', [ 'method' => 'GET' ], [], 'get' );
	if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $body ) ) {
			$indexes = array_map( 'strval', array_keys( $body ) );
			sort( $indexes );
		}
	}

	$cache[ $index_part ] = $indexes;
	return $indexes;
}

/**
 * Register Admin Bar node/App mount point
 *
 * @param \WP_Admin_Bar $admin_bar
 * @return void
 */
function admin_bar_node( \WP_Admin_Bar $admin_bar ) {
	if ( ! should_enable_search_dev_tools() ) {
		return;
	}

	$admin_bar->add_menu(
		[
			'id'     => 'vip-search-dev-tools',
			'parent' => null,
			'group'  => null,
			'title'  => '',
			'href'   => '#',
			'meta'   => [
				'title' => 'Open VIP Search Dev Tools',
				'class' => 'vip-search-dev-tools-ab',
				'html'  => '<div id="vip-search-dev-tools-mount" data-widget-host="vip-search-dev-tools"></div>',
			],
		]
	);
}

/**
 * Skip nginx-http-concat and load as a separate file
 *
 * @param boolean $do_concat whether to concat current file.
 * @param string $handle registered script handle.
 * @return boolean
 */
function skip_js_do_concat( bool $do_concat, string $handle ): bool {
	if ( 'vip-search-dev-tools' === $handle ) {
		$do_concat = false;
	}
	return $do_concat;
}

/**
 * Run response body for the frontend. A proxy or gateway error page may not be JSON at all; report that
 * instead of failing on the decode, and pass any other JSON (a string or array message) through as is.
 *
 * @param mixed      $body Decoded Elasticsearch response body (null when it wasn't JSON).
 * @param int|string $code HTTP status.
 * @return mixed Body.
 */
function rest_response_body( $body, $code ) {
	if ( is_object( $body ) ) {
		return sanitize_query_response( $body );
	}
	if ( null === $body ) {
		return [ 'error' => sprintf( 'Elasticsearch returned a non-JSON response (HTTP %s).', $code ) ];
	}
	return $body;
}

/**
 * Prepare the query response body for the front-end:
 * remove the sensitive or not needed data
 *
 * @param object $response_body decoded JSON payload containing query result response.
 * @return object
 */
function sanitize_query_response( object $response_body ): object {
	if ( ! isset( $response_body->hits->hits ) ) {
		return $response_body;
	}

	foreach ( $response_body->hits->hits as &$hit ) {
		// Post content tends to be large, breaking the layout and decreasing usability.
		// TODO: There may be rare cases where it's needed though. Add conditional toggle for that.
		if ( isset( $hit->_source->post_content ) ) {
			$hit->_source->post_content = '#CONTENT TRUNCATED#';
		}
	}

	return $response_body;
}

/**
 * Get current Elasticsearch version information including ES7/ES8 migration context
 *
 * @return string ES version information with migration context
 */
function get_current_elasticsearch_version() {
	if ( ! method_exists( '\ElasticPress\Elasticsearch', 'get_elasticsearch_version' ) ) {
		return 'Version detection unavailable';
	}

	// Get the base ES version
	$base_version = \ElasticPress\Elasticsearch::factory()->get_elasticsearch_version() ?: 'Unknown';

	if ( defined( 'VIP_ELASTICSEARCH_MIGRATION_IN_PROGRESS' ) && constant( 'VIP_ELASTICSEARCH_MIGRATION_IN_PROGRESS' ) ) {
		$constant_value          = defined( 'VIP_ELASTICSEARCH_VERSION' ) ? constant( 'VIP_ELASTICSEARCH_VERSION' ) : 'Unknown';
		$is_testing_next_version = \Automattic\VIP\Search\Search::instance()->is_testing_next_version();
		return sprintf( '%s (Migration: %s)', $base_version, '8' === $constant_value || $is_testing_next_version ? 'Using ES8' : 'Using ES7' );
	}

	return $base_version;
}

/**
 * Safer way to get the correct meta keys for all post types.
 * This way of calling the filter should avoid potential TypeError fatals,
 * in case one of the filter type hints the $post to be a WP_Post instance.
 *
 * @return array meta keys in the allow list
 */
function get_meta_for_all_indexable_post_types(): array {
	$ret        = [];
	$post_types = \ElasticPress\Indexables::factory()->get( 'post' )->get_indexable_post_types();

	foreach ( $post_types as $post_type ) {
		$fake_post = new \WP_Post( (object) [ 'post_type' => $post_type ] );
		$ret[]     = Search::instance()->get_post_meta_allow_list( $fake_post );
	}

	// Flatten and return unique values.
	return array_values( array_unique( array_merge( [], ...$ret ) ) );
}

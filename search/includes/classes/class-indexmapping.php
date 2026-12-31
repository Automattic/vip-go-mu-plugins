<?php

namespace Automattic\VIP\Search;

use ElasticPress\Indexable;
use WP_Error;

/**
 * Inspect physical indices without relying on the cached HEAD or treating transport errors as absence.
 */
class IndexMapping {
	// Query fields shared by the ES 7 and 8 mappings. Never compare entire mappings: metadata grows dynamically.
	private const FIELDS = [
		'post'    => [ 'post_type.raw', 'post_title.raw', 'post_status' ],
		'term'    => [ 'taxonomy.raw', 'name.raw', 'name.sortable', 'slug.raw' ],
		'user'    => [ 'user_login.raw', 'display_name.raw', 'display_name.sortable' ],
		'comment' => [ 'comment_type.raw', 'comment_author.raw', 'comment_post_type.raw' ],
	];

	private $client;

	public function __construct( \ElasticPress\Elasticsearch $client ) {
		$this->client = $client;
	}

	/** @return array|WP_Error */
	public function inspect( Indexable $indexable, bool $verify_creation = false ) {
		$name = $indexable->get_index_name();
		$slug = $indexable->slug;
		// Keep responses bounded even on sites with thousands of meta fields.
		$paths = [ 'error', 'status', '*.settings.index.uuid', '*.settings.index.analysis', '*.aliases', '*.mappings._meta', '*.mappings.dynamic_templates', '*.mappings.date_detection' ];
		foreach ( self::FIELDS[ $slug ] ?? [] as $field ) {
			$paths[] = '*.mappings.properties.' . explode( '.', $field )[0];
		}
		$response = $this->client->remote_request( $name . '?filter_path=' . implode( ',', array_unique( $paths ) ), [ 'method' => 'GET' ], [], 'get_mapping' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$row  = [
			'index'     => $name,
			'indexable' => $slug,
			'status'    => 'missing',
			'reasons'   => [],
		];
		if ( 404 === $code && 'index_not_found_exception' === ( $body['error']['type'] ?? null ) && ( $body['error']['index'] ?? null ) === $name ) {
			return $row;
		}
		if ( 200 !== $code || empty( $body[ $name ]['settings']['index']['uuid'] ) ) {
			return new WP_Error( 'es-inspection-failed', sprintf( 'Cannot verify index %s (HTTP %d). Check Elasticsearch connectivity and permissions.', $name, $code ) );
		}

		$index          = $body[ $name ];
		$row['uuid']    = $index['settings']['index']['uuid'];
		$row['aliases'] = array_keys( $index['aliases'] ?? [] );
		$assessment     = self::classify( $slug, $index );
		if ( ! isset( self::FIELDS[ $slug ] ) || ( ! $verify_creation && 'compatible' === $assessment['status'] ) ) {
			return array_merge( $row, $assessment );
		}

		// Check the filtered definition for newly built targets even if the stock types match.
		$expected = apply_filters( 'ep_config_mapping', $indexable->generate_mapping(), $name );
		if ( ! is_array( $expected ) ) {
			return new WP_Error( 'es-invalid-mapping', "Cannot determine the expected mapping for $name." );
		}
		$assessment = self::classify( $slug, $index, $expected );
		if ( 'dynamic' === $assessment['status'] ) {
			// Samples can identify candidates, but cannot rule out custom fields elsewhere.
			$full = $this->client->remote_request( $name, [ 'method' => 'GET' ], [], 'get_mapping' );
			$data = json_decode( wp_remote_retrieve_body( $full ), true )[ $name ] ?? [];
			if ( 200 !== wp_remote_retrieve_response_code( $full ) || ( $data['settings']['index']['uuid'] ?? null ) !== $row['uuid'] ) {
				return new WP_Error( 'es-mapping-changed', "Could not verify the complete mapping for $name." );
			}
			if ( ! self::is_default_index( $data, $expected['settings'] ?? [] ) || ! empty( $data['aliases'] ) ) {
				$assessment['status']    = 'incompatible';
				$assessment['reasons'][] = 'Additional mapping, alias or index settings require review';
			}
		}

		return array_merge( $row, $assessment );
	}

	/** ES returns nested settings here. The health job uses dotted keys. */
	private static function flatten_settings( array $settings, string $prefix = 'index.' ): array {
		$flat = [];
		foreach ( $settings as $key => $value ) {
			if ( is_array( $value ) ) {
				$flat += self::flatten_settings( $value, $prefix . $key . '.' );
			} else {
				$flat[ $prefix . $key ] = $value;
			}
		}
		return $flat;
	}

	/** Permit defaults and exact site values that the hourly settings job can write. */
	private static function is_default_index( array $index, array $expected ): bool {
		$mapping = $index['mappings'] ?? [];
		if ( ! is_array( $mapping ) || [ 'properties' ] !== array_keys( $mapping ) || empty( $mapping['properties'] ) || ! is_array( $mapping['properties'] ) ) {
			return false;
		}
		$settings = self::flatten_settings( $index['settings']['index'] ?? [] );
		$allowed  = [
			'index.number_of_shards'   => '1',
			'index.number_of_replicas' => '1',
			'index.routing.allocation.include._tier_preference' => 'data_content',
		];
		$managed  = Health::limit_index_settings_to_keys( $expected, Health::INDEX_SETTINGS_HEALTH_AUTO_HEAL_KEYS );
		unset( $settings['index.uuid'], $settings['index.provided_name'], $settings['index.creation_date'], $settings['index.version.created'] );
		foreach ( $settings as $key => $value ) {
			if ( isset( $allowed[ $key ] ) && $allowed[ $key ] === $value ) {
				continue;
			}
			if ( ! isset( $managed[ $key ] ) || ! is_scalar( $managed[ $key ] ) || (string) $managed[ $key ] !== (string) $value ) {
				return false;
			}
		}
		return self::default_properties( $mapping['properties'] );
	}

	private static function default_properties( array $properties ): bool {
		foreach ( $properties as $field ) {
			if ( ! is_array( $field ) ) {
				return false;
			}
			if ( [ 'properties' ] === array_keys( $field ) && is_array( $field['properties'] ) && self::default_properties( $field['properties'] ) ) {
				continue;
			}
			if ( 1 === count( $field ) && in_array( $field['type'] ?? null, [ 'long', 'float', 'boolean', 'date' ], true ) ) {
				continue;
			}
			if ( ! self::default_string( $field ) ) {
				return false;
			}
		}
		return true;
	}

	private static function default_string( array $field ): bool {
		return 'text' === ( $field['type'] ?? null )
			&& 2 === count( $field ) && 1 === count( $field['fields'] ?? [] )
			&& 'keyword' === ( $field['fields']['keyword']['type'] ?? null )
			&& 256 === ( $field['fields']['keyword']['ignore_above'] ?? null )
			&& 2 === count( $field['fields']['keyword'] );
	}

	public static function classify( string $slug, array $index, ?array $expected = null ): array {
		if ( ! isset( self::FIELDS[ $slug ] ) ) {
			return [
				'status'  => 'unknown',
				'reasons' => [ 'Custom indexable' ],
			];
		}

		$mapping    = $index['mappings'] ?? [];
		$issues     = [];
		$dynamic    = empty( $mapping['_meta'] ) && empty( $mapping['dynamic_templates'] )
			&& ( $mapping['date_detection'] ?? true ) && empty( $index['settings']['index']['analysis'] );
		$wrong_type = false;
		foreach ( self::FIELDS[ $slug ] as $path ) {
			$parts  = explode( '.', $path );
			$field  = $mapping['properties'][ $parts[0] ] ?? [];
			$type   = isset( $parts[1] ) ? ( $field['fields'][ $parts[1] ]['type'] ?? null ) : ( $field['type'] ?? null );
			$wanted = 'keyword';
			if ( null !== $expected ) {
				$definition = $expected['mappings']['properties'][ $parts[0] ] ?? [];
				$wanted     = isset( $parts[1] ) ? ( $definition['fields'][ $parts[1] ]['type'] ?? null ) : ( $definition['type'] ?? null );
				if ( 'keyword' !== $wanted ) {
					$dynamic = false;
				}
			}
			if ( $wanted !== $type || null === $wanted ) {
				$issues[]   = $path . ( null === $type ? ' missing' : " has type $type" );
				$wrong_type = $wrong_type || ( null !== $wanted && null !== $type );
			}
			$dynamic = $dynamic && self::default_string( $field );
		}

		$status = 'compatible';
		if ( $issues ) {
			$status = $dynamic ? 'dynamic' : ( $wrong_type ? 'incompatible' : 'unknown' );
		}
		return [
			'status'  => $status,
			'reasons' => $issues,
		];
	}

	/** Re-read after a failed PUT too: another process may have won the create race. */
	public function create_missing( Indexable $indexable ) {
		$indexable->put_mapping();
		$result = $this->inspect( $indexable, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'compatible' === $result['status'] ) {
			return $result;
		}
		return new WP_Error( 'es-create-failed', sprintf( 'Could not verify the new mapping for %s (%s).', $result['index'], $result['status'] ) );
	}

	/** Count the actual refreshed documents, including the legitimate zero-document case. */
	public function verify_count( $name, $expected ) {
		foreach ( [
			'_refresh' => 'POST',
			'_count'   => 'GET',
		] as $path => $method ) {
			$response = $this->client->remote_request( "$name/$path", [ 'method' => $method ] );
			$body     = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 !== wp_remote_retrieve_response_code( $response ) || 0 !== ( $body['_shards']['failed'] ?? null ) ) {
				return new WP_Error( 'es-verification-failed', "Unable to verify $name/$path. Check the affected index before retrying." );
			}
		}
		if ( ! is_numeric( $expected ) || ( $body['count'] ?? null ) !== (int) $expected ) {
			return new WP_Error( 'es-count-mismatch', "Document count mismatch for $name. Check indexing errors before retrying." );
		}
		return true;
	}
}

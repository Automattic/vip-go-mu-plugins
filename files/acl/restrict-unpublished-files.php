<?php

/**
 * Restrict access to files/media attached to unpublished content.
 */

namespace Automattic\VIP\Files\Acl\Restrict_Unpublished_Files;

use const Automattic\VIP\Files\Acl\FILE_IS_PUBLIC;
use const Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED;
use const Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_ALLOWED;

const CACHE_GROUP                = 'vip-files-acl';
const COMPANION_META_KEYS        = [ 'source_image', 'animated_video', 'animated_video_poster' ];
const COMPANION_INDEX_KEY_PREFIX = '_vip_companion_';
// Periodically recheck metadata written outside WordPress hooks or missed by cache invalidation.
const COMPANION_DIRECTORY_TTL = 15 * MINUTE_IN_SECONDS;

/**
 * Given a path determine whether the file is private or public
 *
 * @param string $file_visibility one of Automattic\VIP\Files\Acl\(FILE_IS_PUBLIC | FILE_IS_PRIVATE_AND_ALLOWED | FILE_IS_PRIVATE_AND_DENIED).
 * @param string $file_path path to file to be checked for visibility.
 * @return string one of Automattic\VIP\Files\Acl\(FILE_IS_PUBLIC | FILE_IS_PRIVATE_AND_ALLOWED | FILE_IS_PRIVATE_AND_DENIED)
 */
function check_file_visibility( $file_visibility, $file_path ) {
	// Strip the `sites/ID` part for multisite URLs, because _wp_attached_file meta doesn't store it.
	if ( 0 === strpos( $file_path, 'sites/' ) ) {
		$file_path = preg_replace( '#^sites/\d+/#', '', $file_path );
	}

	// Reverse lookup for the attachment ID. An image can also be a file derived from an attachment's main file.
	$attachment_id = 'image' === wp_ext2type( pathinfo( $file_path, PATHINFO_EXTENSION ) )
		? get_attachment_id_from_image_path( $file_path )
		: get_attachment_id_from_file_path( $file_path );

	if ( ! $attachment_id ) {
		return FILE_IS_PUBLIC;
	}

	$attachment = get_post( $attachment_id );

	if ( ! $attachment || ! is_attachment_restricted( $attachment ) ) {
		return FILE_IS_PUBLIC;
	}

	// For files of a deleted parent, check access against the attachment itself.
	$parent_post          = get_post( $attachment->post_parent );
	$user_has_edit_access = current_user_can( 'edit_post', $parent_post ? $parent_post->ID : $attachment->ID );

	return $user_has_edit_access ? FILE_IS_PRIVATE_AND_ALLOWED : FILE_IS_PRIVATE_AND_DENIED;
}

/**
 * Whether an attachment's files are restricted: it inherits the status of a parent that isn't published,
 * or that was deleted.
 *
 * @param WP_Post $attachment Attachment.
 * @param int[]   $crop_ids   IDs of the cropped images already checked on the way to this attachment.
 * @return bool
 */
function is_attachment_restricted( $attachment, $crop_ids = [] ) {
	if ( 'inherit' !== $attachment->post_status || ! $attachment->post_parent ) {
		return false;
	}

	$parent_post = get_post( $attachment->post_parent );

	// A cropped image (custom logo, site icon) has the attachment it was cropped from as its parent, and follows it.
	// A loop of attachments stays restricted.
	if ( $parent_post && 'attachment' === $parent_post->post_type ) {
		$crop_ids[] = $attachment->ID;

		return in_array( $parent_post->ID, $crop_ids, true ) || is_attachment_restricted( $parent_post, $crop_ids );
	}

	return ! $parent_post || 'publish' !== $parent_post->post_status;
}

/**
 * Variant of core's attachment_url_to_postid() function
 *
 * The core function accepts the full URL and has extra logic for reversing the host / home_uri().
 *
 * In the contexts where this is used, we are only acting on the path, so we've simplified things
 * by only accepting a file path in this function.
 *
 * @param $path (string) The path to resolve.
 *
 * @return (int) The found attachment ID, or 0 on failure.
 */
function get_attachment_id_from_file_path( $path ) {
	global $wpdb;

	$cache_key     = get_path_cache_key( $path );
	$attachment_id = wp_cache_get( $cache_key, CACHE_GROUP );
	if ( false !== $attachment_id ) {
		return $attachment_id;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	$results = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
			$path
		)
	);

	$attachment_id = pick_attachment_id( $results, $path, true );
	if ( ! $attachment_id ) {
		$attachment_id = get_attachment_id_from_companion_path( $path );
	}

	$attachment_id = $attachment_id ?: ( $results[0]->post_id ?? 0 );

	wp_cache_set( $cache_key, $attachment_id, CACHE_GROUP, 5 * MINUTE_IN_SECONDS );

	return $attachment_id;
}

/**
 * Pick the attachment from rows whose `_wp_attached_file` matches a path.
 *
 * @param object[] $results Rows with `post_id` and `meta_value`.
 * @param string   $path    Path relative to the uploads directory.
 * @param bool     $exact   Whether to require an exact path match.
 * @return int|string The attachment ID, or 0 if no eligible row matches.
 */
function pick_attachment_id( $results, $path, $exact = false ) {
	foreach ( $results as $result ) {
		if ( $path === $result->meta_value ) {
			return $result->post_id;
		}
	}

	return $exact ? 0 : ( $results[0]->post_id ?? 0 );
}

/**
 * Find the attachment an image belongs to, as its main file or as a file derived from it.
 *
 * Next to the file in `_wp_attached_file`, core keeps the original of a scaled, rotated or converted
 * image, copies replaced in the image editor, and generated sizes. Their names are the same base name
 * plus suffixes, e.g. photo.jpg, photo-rotated.jpg, photo-rotated-e1700000000123-300x200.jpg.
 *
 * @param string $path Path relative to the uploads directory.
 * @return int|string The attachment ID, or 0 if the path isn't one of an attachment's files.
 */
function get_attachment_id_from_image_path( $path ) {
	global $wpdb;

	$cache_key     = get_path_cache_key( $path, 'image' );
	$attachment_id = wp_cache_get( $cache_key, CACHE_GROUP );
	if ( false !== $attachment_id ) {
		return $attachment_id;
	}

	// The main file is named after this file's name with core's suffixes stripped: first a size, then up to
	// three of edits, rotation, scaling, temporary thumbnails and PDF previews. Try each step, as a name can end
	// in such a suffix itself. A stem stripped of -e<n>, -rotated or -scaled only matches names that the next,
	// shorter stem's patterns already do, so it's skipped.
	$filename = wp_basename( $path );
	$dir      = substr( $path, 0, -strlen( $filename ) );
	$name     = pathinfo( $filename, PATHINFO_FILENAME );
	$stem     = preg_replace( '/-\d+x\d+$/', '', $name );
	$stems    = [ $name ];
	$strips   = 0;
	while ( $strips++ < 3 && preg_match( '/^(.+)-(e\d+|rotated|scaled|temp|pdf(?:-\d+)?)$/', $stem, $matches ) ) {
		if ( 'temp' === $matches[2] || 0 === strpos( $matches[2], 'pdf' ) ) {
			$stems[] = $stem;
		}
		$stem = $matches[1];
	}
	$stems[] = $stem;

	$patterns = [];
	foreach ( array_unique( $stems ) as $stem ) {
		$like = $wpdb->esc_like( $dir . $stem );
		array_push( $patterns, $like . '.%', $like . '-scaled%', $like . '-rotated%', $like . '-e%' );
	}
	$like_sql = implode( ' OR ', array_fill( 0, count( $patterns ), 'meta_value LIKE %s' ) );

	// One scan finds the attachment whose main file this is, and any main file it could be derived from.
	// Checking the directory first keeps the pattern checks to files in the same directory.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $like_sql only holds placeholders.
	$results = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT post_id, meta_value, meta_value = %s AS is_main FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND ( meta_value = %s OR $like_sql )",
			$path,
			$wpdb->esc_like( $dir ) . '%',
			$path,
			...$patterns
		)
	);
	// phpcs:enable

	$main_files    = [];
	$candidate_ids = [];
	foreach ( $results as $result ) {
		if ( $result->is_main ) {
			$main_files[] = $result;
		} else {
			$candidate_ids[] = $result->post_id;
		}
	}

	$attachment_id = pick_attachment_id( $main_files, $path, true );
	if ( ! $attachment_id ) {
		update_meta_cache( 'post', $candidate_ids );

		foreach ( $candidate_ids as $candidate_id ) {
			if ( in_array( $path, get_attachment_file_paths( $candidate_id ), true ) ) {
				$attachment_id = (int) $candidate_id;
				break;
			}
		}
	}

	if ( ! $attachment_id ) {
		$attachment_id = get_attachment_id_from_companion_path( $path );
	}

	$attachment_id = $attachment_id ?: ( $main_files[0]->post_id ?? 0 );

	wp_cache_set( $cache_key, $attachment_id, CACHE_GROUP, 5 * MINUTE_IN_SECONDS );

	return $attachment_id;
}

/**
 * Find a WordPress 7.1 media companion that doesn't share its attachment's filename stem.
 *
 * @param string $path Path relative to the uploads directory.
 * @return int Attachment ID, or 0 when no companion matches.
 */
function get_attachment_id_from_companion_path( $path ) {
	global $wpdb;

	$filename = wp_basename( $path );
	if ( '' === $filename ) {
		return 0;
	}

	// Keep recognizing source image formats even on core versions without their MIME mappings.
	$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	$filetype  = wp_check_filetype( $filename, wp_get_mime_types() );
	$mime_type = $filetype['type'] ?: '';
	if ( ! in_array( $extension, [ 'heic', 'heif', 'jxl' ], true ) && ! str_starts_with( $mime_type, 'image/' ) && ! str_starts_with( $mime_type, 'video/' ) ) {
		return 0;
	}

	$dir        = get_companion_directory( $path );
	$generation = ensure_companion_directory_indexed( $dir );
	$index_key  = get_companion_index_key( $path );

	// Once the directory is complete, all claimants are available through the index.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Callers cache the path resolution.
	$indexed_ids          = $wpdb->get_col(
		$wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = %s", $index_key )
	);
	$index_read_succeeded = ! $wpdb->last_error;
	$indexed_id           = $index_read_succeeded ? find_attachment_with_companion( $indexed_ids, $path ) : 0;
	if ( $index_read_succeeded && ! $wpdb->last_error && false !== $generation && wp_cache_get( get_companion_directory_cache_key( $dir ), CACHE_GROUP, true ) === $generation ) {
		return $indexed_id;
	}

	$escaped_dir  = $wpdb->esc_like( $dir );
	$stored_value = sprintf( 's:%d:"%s";', strlen( $filename ), $filename );

	// Lowest attachment ID wins regardless of which claimants have been indexed.
	// An indexed match bounds the search but cannot rule out older, unindexed claimants.
	// A filename match is only a prefilter: it may occur in an unrelated metadata field.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Both callers cache the resolved path, including misses.
	$candidate_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT metadata.post_id FROM $wpdb->postmeta AS attached
			STRAIGHT_JOIN $wpdb->postmeta AS metadata ON metadata.post_id = attached.post_id
			WHERE attached.meta_key = '_wp_attached_file' AND attached.meta_value LIKE %s
			AND attached.meta_value NOT LIKE %s AND attached.post_id < %d
			AND metadata.meta_key = '_wp_attachment_metadata' AND LOCATE( CAST( %s AS BINARY ), metadata.meta_value ) > 0",
			$escaped_dir . '%',
			$escaped_dir . '%/%',
			$indexed_id ?: PHP_INT_MAX,
			$stored_value
		)
	);

	$attachment_id = find_attachment_with_companion( $candidate_ids, $path );
	if ( $attachment_id ) {
		add_post_meta( $attachment_id, $index_key, 1, true );
	}

	return $attachment_id ?: $indexed_id;
}

/**
 * Get the upload-relative directory, including its trailing slash when present.
 *
 * @param string $path Upload-relative file path.
 * @return string
 */
function get_companion_directory( $path ) {
	return substr( $path, 0, -strlen( wp_basename( $path ) ) );
}

/**
 * Get the cache key for an upload directory's current index generation.
 *
 * @param string $dir Upload-relative directory.
 * @return string
 */
function get_companion_directory_cache_key( $dir ) {
	return 'companion-directory-' . md5( $dir );
}

/**
 * Forget directory completeness when a metadata hook cannot maintain the index.
 *
 * @param string $path Upload-relative companion path.
 */
function invalidate_companion_directory_index( $path ) {
	$dir = get_companion_directory( $path );
	wp_cache_delete( get_companion_directory_cache_key( $dir ), CACHE_GROUP );
}

/**
 * Index existing companion paths on the first lookup in an upload directory.
 *
 * @param string $dir Upload-relative directory with trailing slash, or empty for the root.
 * @return string|false Complete generation, or false when the legacy lookup is still needed.
 */
function ensure_companion_directory_indexed( $dir ) {
	global $wpdb;

	$directory_key = get_companion_directory_cache_key( $dir );
	$generation    = wp_cache_get( $directory_key, CACHE_GROUP );
	if ( false === $generation ) {
		// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- The directory TTL is 15 minutes.
		wp_cache_add( $directory_key, wp_generate_uuid4(), CACHE_GROUP, COMPANION_DIRECTORY_TTL );
		$generation = wp_cache_get( $directory_key, CACHE_GROUP, true );
		if ( false === $generation ) {
			return false;
		}
	}

	// A writer can retire the generation while the scan is running. A completed scan
	// must not make that generation current again.
	$complete_key = 'companion-directory-complete-' . $generation;
	if ( wp_cache_get( $complete_key, CACHE_GROUP ) ) {
		return $generation;
	}

	// Only one request scans this generation. Others retain the per-path lookup.
	if ( ! wp_cache_add( 'companion-directory-scan-' . $generation, 1, CACHE_GROUP, MINUTE_IN_SECONDS ) ) {
		return false;
	}

	$escaped_dir        = $wpdb->esc_like( $dir );
	$metadata_patterns  = array_map(
		static fn ( $key ) => '%' . $wpdb->esc_like( sprintf( 's:%d:"%s";', strlen( $key ), $key ) ) . '%',
		COMPANION_META_KEYS
	);
	$metadata_predicate = implode( ' OR ', array_fill( 0, count( $metadata_patterns ), 'metadata.meta_value LIKE %s' ) );
	$query_args         = array_merge( [ $escaped_dir . '%', $escaped_dir . '%/%' ], $metadata_patterns );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache successful directory scans, not candidate lists.
	$candidate_ids = $wpdb->get_col(
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The predicate consists only of fixed SQL and one placeholder per metadata key.
		$wpdb->prepare(
			"SELECT DISTINCT attached.post_id FROM $wpdb->postmeta AS attached
			STRAIGHT_JOIN $wpdb->postmeta AS metadata ON metadata.post_id = attached.post_id
			WHERE attached.meta_key = '_wp_attached_file' AND attached.meta_value LIKE %s
			AND attached.meta_value NOT LIKE %s AND metadata.meta_key = '_wp_attachment_metadata'
			AND ( $metadata_predicate )",
			$query_args
		)
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
	);
	if ( $wpdb->last_error ) {
		return false;
	}

	foreach ( array_chunk( $candidate_ids, 100 ) as $batch ) {
		update_meta_cache( 'post', $batch );
		if ( $wpdb->last_error ) {
			return false;
		}

		foreach ( $batch as $attachment_id ) {
			foreach ( get_attachment_companion_paths( $attachment_id ) as $path ) {
				if ( get_companion_directory( $path ) === $dir && ! ensure_companion_path_indexed( $attachment_id, $path ) ) {
					return false;
				}
			}
		}
	}

	if ( wp_cache_get( $directory_key, CACHE_GROUP, true ) !== $generation ) {
		return false;
	}

	// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- The directory TTL is 15 minutes.
	wp_cache_set( $complete_key, 1, CACHE_GROUP, COMPANION_DIRECTORY_TTL );
	return $generation;
}

/**
 * Ensure one attachment has an index entry for its companion path.
 *
 * @param int    $attachment_id Attachment ID.
 * @param string $path          Upload-relative companion path.
 * @return bool Whether the entry exists.
 */
function ensure_companion_path_indexed( $attachment_id, $path ) {
	$key = get_companion_index_key( $path );
	return metadata_exists( 'post', $attachment_id, $key )
		|| (bool) add_post_meta( $attachment_id, $key, 1, true )
		|| metadata_exists( 'post', $attachment_id, $key );
}

/**
 * Find the lowest-ID candidate that still lists the exact companion path.
 *
 * @param int[]  $candidate_ids Attachment IDs to check.
 * @param string $path          Path relative to the uploads directory.
 * @return int Attachment ID, or 0 when no candidate matches.
 */
function find_attachment_with_companion( $candidate_ids, $path ) {
	sort( $candidate_ids, SORT_NUMERIC );
	update_meta_cache( 'post', $candidate_ids );
	foreach ( $candidate_ids as $candidate_id ) {
		if ( in_array( $path, get_attachment_companion_paths( $candidate_id ), true ) ) {
			return (int) $candidate_id;
		}
	}

	return 0;
}

/**
 * Return exact upload-relative paths for the attachment's media companions.
 *
 * @param int $attachment_id Attachment ID.
 * @return string[]
 */
function get_attachment_companion_paths( $attachment_id ) {
	$file     = get_post_meta( $attachment_id, '_wp_attached_file', true );
	$metadata = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
	if ( ! is_string( $file ) || '' === $file || ! is_array( $metadata ) ) {
		return [];
	}

	$dir   = get_companion_directory( $file );
	$paths = [];
	foreach ( COMPANION_META_KEYS as $key ) {
		$name = $metadata[ $key ] ?? null;
		if ( is_string( $name ) && '' !== $name && wp_basename( $name ) === $name && ! str_contains( $name, '?' ) ) {
			$paths[] = $dir . $name;
		}
	}

	return array_unique( $paths );
}

/**
 * Paths of an attachment's files, relative to the uploads directory: its main file first, then its
 * original, copies replaced in the image editor, generated sizes and media companions.
 *
 * @param int $attachment_id Attachment ID.
 * @return string[]
 */
function get_attachment_file_paths( $attachment_id ) {
	$file = get_post_meta( $attachment_id, '_wp_attached_file', true );
	if ( ! $file || ! is_string( $file ) ) {
		return [];
	}

	$metadata     = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
	$metadata     = is_array( $metadata ) ? $metadata : [];
	$sizes        = $metadata['sizes'] ?? [];
	$backup_sizes = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );

	$names = array_merge(
		[ $file, $metadata['original_image'] ?? '' ],
		is_array( $sizes ) ? array_column( $sizes, 'file' ) : [],
		is_array( $backup_sizes ) ? array_column( $backup_sizes, 'file' ) : []
	);

	foreach ( COMPANION_META_KEYS as $key ) {
		$names[] = $metadata[ $key ] ?? '';
	}

	$dir   = get_companion_directory( $file );
	$paths = [];
	foreach ( $names as $name ) {
		// Skip VIP's dynamic sizes (photo.jpg?resize=...), which aren't files but can end up in the metadata.
		if ( is_string( $name ) && '' !== $name && false === strpos( $name, '?' ) ) {
			$paths[] = $dir . wp_basename( $name );
		}
	}

	return array_values( array_unique( $paths ) );
}

/**
 * Persistent post meta key for an exact companion path. Keep the key short enough
 * to fit entirely within the postmeta meta_key index prefix.
 *
 * @param string $path Path relative to the uploads directory.
 * @return string
 */
function get_companion_index_key( $path ) {
	return COMPANION_INDEX_KEY_PREFIX . md5( $path );
}

/**
 * Cache key for an attachment lookup by path.
 *
 * @param string $path Path relative to the uploads directory.
 * @param string $type `path` for the lookup by main file, `image` for the lookup of an image.
 * @return string
 */
function get_path_cache_key( $path, $type = 'path' ) {
	return $type . '_' . md5( $path ) . '_' . wp_cache_get_last_changed( CACHE_GROUP );
}

/**
 * PURGE all attachments for a given post.
 *
 * This is to allow us to propagate visibility changes ASAP to the edges
 * and also to allow us to cache public files for much longer (which comes
 * some performance benefits).
 *
 * @param array urls Array of URLs to be purged
 * @param int post_id The ID of the post for which we're purging URLs
 *
 * @return array An array of URLs to be purged
 */
function purge_attachments_for_post( $urls, $post_id ) {
	$post = get_post( $post_id );

	if ( empty( $post ) ) {
		return $urls;
	}

	// Cropped images follow the attachment they were cropped from (see is_attachment_restricted()), so add the
	// crops of the post's attachments, and their crops in turn. IDs already found end a loop of attachments.
	$attachment_ids = [];
	$parent_ids     = [ $post->ID ];
	while ( $parent_ids ) {
		$parent_ids     = array_diff( get_posts( [
			'post_parent__in'  => $parent_ids,
			'post_type'        => 'attachment',
			'posts_per_page'   => 250,            // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- set a reasonably high limit (instead of -1 as default)
			'orderby'          => 'ID',           // For performance (instead of date as default)
			'order'            => 'ASC',
			'fields'           => 'ids',
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
			'suppress_filters' => true,
		] ), $attachment_ids );
		$attachment_ids = array_merge( $attachment_ids, $parent_ids );
	}

	// The other files (original, edited copies, sizes) only need purging when they become private, as only
	// public answers are cached at the edges. Purging them on every update would evict them for nothing.
	$files_are_private = 'publish' !== $post->post_status;

	$derived_urls = [];
	foreach ( $attachment_ids as $attachment_id ) {
		$file_urls = get_attachment_file_urls( $attachment_id );
		if ( ! $file_urls ) {
			continue;
		}

		$urls[] = array_shift( $file_urls );
		if ( $files_are_private ) {
			$derived_urls = array_merge( $derived_urls, $file_urls );
		}
	}

	queue_derived_file_purges( $derived_urls );

	return $urls;
}

/**
 * Queue derived files' URLs to purge after everything else in the request.
 *
 * The cache manager purges a limited number of URLs per request, keeping the first ones queued. Handing
 * it these last, as it's about to send its purges, means that if it has to drop URLs, it drops these
 * before any page or main file, including other posts'.
 *
 * @param string[] $urls URLs to purge.
 * @param bool     $send Whether to hand the URLs queued so far to the cache manager.
 */
function queue_derived_file_purges( array $urls, $send = false ) {
	static $queued = [];

	$queued = array_merge( $queued, $urls );
	if ( ! $send ) {
		// Registered as URLs are queued, so they're sent whichever site the request queued them on.
		add_action( 'wpcom_vip_cache_pre_execute_purges', __NAMESPACE__ . '\send_derived_file_purges' );
		return;
	}

	foreach ( array_unique( $queued ) as $url ) {
		wpvip_purge_edge_cache_for_url( $url );
	}

	$queued = [];
}

/**
 * Hand the queued derived files' URLs to the cache manager, which is about to send its purges.
 */
function send_derived_file_purges() {
	queue_derived_file_purges( [], true );
}

/**
 * URLs of an attachment's files: its main file first, then its original, copies replaced in the image
 * editor, generated sizes and media companions.
 *
 * @param int $attachment_id Attachment ID.
 * @return string[]
 */
function get_attachment_file_urls( $attachment_id ) {
	$url = wp_get_attachment_url( $attachment_id );
	if ( ! $url ) {
		return [];
	}

	$urls = [ $url ];
	// The other files sit next to the attachment's main file.
	foreach ( array_slice( get_attachment_file_paths( $attachment_id ), 1 ) as $path ) {
		$urls[] = trailingslashit( dirname( $url ) ) . wp_basename( $path );
	}

	return $urls;
}

/**
 * PURGE an attachment's files if they're restricted.
 *
 * The cache manager only purges attachments whose files are public. So when an attachment is added or
 * attached to a post that isn't published, or its files change while it is, anything cached for its
 * files' URLs before that would stay cached.
 *
 * @param int $attachment_id Post ID. Posts that aren't attachments are skipped.
 */
function purge_restricted_attachment_files( $attachment_id ) {
	// Like the cache manager, skip imports, which can add more attachments than a request can purge.
	if ( defined( 'WP_IMPORTING' ) && true === WP_IMPORTING ) {
		return;
	}

	$attachment = get_post( $attachment_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type || ! is_attachment_restricted( $attachment ) ) {
		return;
	}

	$file_urls = get_attachment_file_urls( $attachment->ID );
	if ( ! $file_urls ) {
		return;
	}

	// The derived files go after everything else in the request, as when a post's attachments are purged.
	wpvip_purge_edge_cache_for_url( array_shift( $file_urls ) );
	queue_derived_file_purges( $file_urls );
}

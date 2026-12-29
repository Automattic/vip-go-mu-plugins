<?php

/**
 * Plugin Name: VIP Restricted Files
 * Description: Secure your content by restricting access to unpublished or private files.
 * Author: WordPress VIP
 * Author URI: https://wpvip.com
 * Version: 1.0
 */

namespace Automattic\VIP\Files\Acl;

const FILE_IS_PUBLIC              = 'FILE_IS_PUBLIC';
const FILE_IS_PRIVATE_AND_ALLOWED = 'FILE_IS_PRIVATE_AND_ALLOWED';
const FILE_IS_PRIVATE_AND_DENIED  = 'FILE_IS_PRIVATE_AND_DENIED';

// Meta hooks that run clear_path_cache(), including the ones before an update or delete.
const PATH_CACHE_HOOKS = [ 'added_post_meta', 'update_post_meta', 'updated_post_meta', 'delete_post_meta', 'deleted_post_meta' ];

// Attachment meta that lists its files.
const FILE_META_KEYS = [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ];

add_action( 'muplugins_loaded', __NAMESPACE__ . '\maybe_load_restrictions' );

function maybe_load_restrictions() {
	$is_files_acl_enabled            = defined( 'VIP_FILES_ACL_ENABLED' ) && true === constant( 'VIP_FILES_ACL_ENABLED' );
	$is_restrict_all_enabled         = get_option_as_bool_if_exists( 'vip_files_acl_restrict_all_enabled' );
	$is_restrict_unpublished_enabled = get_option_as_bool_if_exists( 'vip_files_acl_restrict_unpublished_enabled' );
	$no_option_set                   = null === $is_restrict_all_enabled && null === $is_restrict_unpublished_enabled;

	if ( ! $is_files_acl_enabled ) {
		// Throw warning if restrictions are enabled but ACL constant is not set.
		// This is probably a sign that options were copied between sites or someone missed a setup step.
		if ( $is_restrict_all_enabled || $is_restrict_unpublished_enabled ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			trigger_error( 'File ACL restrictions are enabled without server configs (missing `VIP_FILES_ACL_ENABLED` constant).', E_USER_WARNING );
		}

		return;
	}

	// Keep cached path lookups current and purge files as they become restricted on every site, since a request
	// can switch to a site that restricts unpublished files. The purges check the current site's settings.
	foreach ( PATH_CACHE_HOOKS as $hook ) {
		add_action( $hook, __NAMESPACE__ . '\clear_path_cache', 10, 3 );
	}
	// Purge attachments for posts for better cacheability
	add_filter( 'wpcom_vip_cache_purge_urls', __NAMESPACE__ . '\purge_attachments_for_post', 10, 2 );
	// Purge an attachment's files when it's saved or attached while they're restricted (clear_path_cache() does when they change)
	add_action( 'clean_post_cache', __NAMESPACE__ . '\purge_restricted_attachment_files' );
	add_action( 'clean_attachment_cache', __NAMESPACE__ . '\purge_restricted_attachment_files' );
	// Keep the files of a deleted unpublished post restricted
	add_action( 'before_delete_post', __NAMESPACE__ . '\keep_deleted_post_files_restricted', 10, 2 );

	if ( true === $is_restrict_all_enabled || ( $no_option_set && ( defined( 'VIP_GO_ENV' ) && 'production' !== VIP_GO_ENV ) ) ) {
		require_once __DIR__ . '/restrict-all-files.php';

		add_filter( 'vip_files_acl_file_visibility', __NAMESPACE__ . '\Restrict_All_Files\check_file_visibility', 10, 2 );
	} elseif ( true === $is_restrict_unpublished_enabled ) {
		require_once __DIR__ . '/restrict-unpublished-files.php';

		add_filter( 'vip_files_acl_file_visibility', __NAMESPACE__ . '\Restrict_Unpublished_Files\check_file_visibility', 10, 2 );
	}
}

/**
 * Load restrict-unpublished-files.php if the current site restricts access to unpublished files, as decided
 * in maybe_load_restrictions() for the site a request starts on.
 *
 * @return bool Whether the current site restricts access to unpublished files.
 */
function load_unpublished_restrictions() {
	if ( true !== get_option_as_bool_if_exists( 'vip_files_acl_restrict_unpublished_enabled' ) || true === get_option_as_bool_if_exists( 'vip_files_acl_restrict_all_enabled' ) ) {
		return false;
	}

	require_once __DIR__ . '/restrict-unpublished-files.php';

	return true;
}

/**
 * Add the URLs of a post's attachments to purge, if the current site restricts unpublished files.
 *
 * @see Restrict_Unpublished_Files\purge_attachments_for_post()
 *
 * @param array $urls    URLs to purge.
 * @param int   $post_id Post ID.
 * @return array
 */
function purge_attachments_for_post( $urls, $post_id ) {
	return load_unpublished_restrictions() ? Restrict_Unpublished_Files\purge_attachments_for_post( $urls, $post_id ) : $urls;
}

/**
 * PURGE an attachment's files if they're restricted on the current site.
 *
 * @see Restrict_Unpublished_Files\purge_restricted_attachment_files()
 *
 * @param int $post_id Post ID. Posts that aren't attachments are skipped.
 */
function purge_restricted_attachment_files( $post_id ) {
	if ( load_unpublished_restrictions() ) {
		Restrict_Unpublished_Files\purge_restricted_attachment_files( $post_id );
	}
}

/**
 * Keep the files of a deleted post that wasn't published restricted, if the current site restricts unpublished files.
 *
 * wp_delete_post() moves the post's attachments up to the post's own parent, usually none, which would make their
 * files public. Point them back at the post before its row is deleted: attachments of a deleted parent stay
 * restricted, the same as when a post is deleted without wp_delete_post().
 *
 * @param int      $post_id Post ID.
 * @param \WP_Post $post    Post object.
 */
function keep_deleted_post_files_restricted( $post_id, $post ) {
	global $wpdb;

	if ( 'publish' === $post->post_status || 'revision' === $post->post_type || ! load_unpublished_restrictions() ) {
		return;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must read the current parents, as wp_delete_post() does.
	$attachment_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_parent = %d AND post_type = 'attachment'", $post_id ) );
	if ( ! $attachment_ids ) {
		return;
	}

	// `delete_post` fires after the attachments are moved, right before the post's row is deleted.
	$restore = static function ( $deleted_post_id ) use ( $post_id, $attachment_ids, &$restore ) {
		global $wpdb;

		if ( (int) $deleted_post_id !== (int) $post_id ) {
			return;
		}

		remove_action( 'delete_post', $restore );

		$ids = implode( ',', array_map( 'intval', $attachment_ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer IDs; the cache is cleared below.
		$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->posts SET post_parent = %d WHERE ID IN ($ids)", $post_id ) );

		// Like wp_delete_post()'s own update, this changes nothing else, and the files were already restricted:
		// drop the cached posts in case one was cached unattached meanwhile, without clean_post_cache()'s purges.
		wp_cache_delete_multiple( $attachment_ids, 'posts' );
	};
	add_action( 'delete_post', $restore );
}

/**
 * Clear the cached attachment lookups for the files an attachment starts or stops using, and purge those files
 * if they're restricted.
 *
 * Otherwise a lookup cached before the change (as not found, or as an attachment that has since
 * moved or been deleted while another one still uses the path) would return an outdated result until it expires.
 *
 * The attachment's files are read from its stored meta: on the hooks before an update or delete, they're
 * the files it's about to stop using; on the hooks after an add or update, the ones it now uses.
 *
 * restrict-unpublished-files.php is loaded only once there's something to clear: some sites check whether
 * it's loaded at `muplugins_loaded` to tell if they restrict unpublished files.
 *
 * @param int|int[] $meta_id  Meta ID, or IDs when deleted.
 * @param int       $post_id  Post ID.
 * @param string    $meta_key Meta key.
 */
function clear_path_cache( $meta_id, $post_id, $meta_key ) {
	if ( ! in_array( $meta_key, FILE_META_KEYS, true ) ) {
		return;
	}

	require_once __DIR__ . '/restrict-unpublished-files.php';

	// The post ID is 0 when a key is deleted from every post at once.
	if ( ! $post_id ) {
		clear_path_cache_after_bulk_delete( (array) $meta_id );
		return;
	}

	// Reconcile only after core commits the change and invalidates its metadata cache.
	if ( ( '_wp_attached_file' === $meta_key || '_wp_attachment_metadata' === $meta_key )
		&& in_array( current_filter(), [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ], true )
	) {
		$companions = Restrict_Unpublished_Files\get_attachment_companion_paths( $post_id );
		$index_keys = array_map( Restrict_Unpublished_Files\get_companion_index_key( ... ), $companions );

		$deleted_keys = [];
		foreach ( array_keys( get_post_meta( $post_id ) ) as $key ) {
			if ( str_starts_with( $key, Restrict_Unpublished_Files\COMPANION_INDEX_KEY_PREFIX ) && ! in_array( $key, $index_keys, true ) && delete_post_meta( $post_id, $key ) ) {
				$deleted_keys[] = $key;
			}
		}

		// A concurrent update may have made a deleted key current again. Core clears
		// the post-meta cache on deletion, so read the current paths before repairing.
		if ( $deleted_keys ) {
			$companions = Restrict_Unpublished_Files\get_attachment_companion_paths( $post_id );
			foreach ( $companions as $path ) {
				if ( in_array( Restrict_Unpublished_Files\get_companion_index_key( $path ), $deleted_keys, true ) ) {
					Restrict_Unpublished_Files\invalidate_companion_directory_index( $path );
				}
			}
		}

		foreach ( $companions as $path ) {
			if ( ! Restrict_Unpublished_Files\ensure_companion_path_indexed( $post_id, $path ) ) {
				Restrict_Unpublished_Files\invalidate_companion_directory_index( $path );
			}
		}
	}

	wp_cache_delete_multiple( get_attachment_path_cache_keys( $post_id ), Restrict_Unpublished_Files\CACHE_GROUP );

	purge_restricted_attachment_files( $post_id );
}

/**
 * Clear the cached lookups for the files of every attachment in a bulk meta delete, once the meta is deleted.
 *
 * Nothing is purged: that's only done for files that are already restricted, which the edge doesn't cache,
 * and it could use up the request's purge limit.
 *
 * @param int[] $meta_ids IDs of the meta about to be deleted.
 */
function clear_path_cache_after_bulk_delete( $meta_ids ) {
	global $wpdb;

	$ids = implode( ',', array_map( 'intval', $meta_ids ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer IDs; reads the rows about to be deleted.
	$post_ids = $wpdb->get_col( "SELECT DISTINCT post_id FROM $wpdb->postmeta WHERE meta_id IN ($ids) AND post_id > 0" );
	if ( ! $post_ids ) {
		return;
	}

	$cache_keys = [];
	foreach ( array_chunk( $post_ids, 100 ) as $batch ) {
		update_meta_cache( 'post', $batch );
		foreach ( $batch as $attachment_id ) {
			$cache_keys[] = get_attachment_path_cache_keys( $attachment_id );
		}
	}

	$clear = static function ( $deleted_meta_ids ) use ( $meta_ids, $cache_keys, &$clear ) {
		if ( $deleted_meta_ids === $meta_ids ) {
			remove_action( 'deleted_post_meta', $clear );
			wp_cache_delete_multiple( array_merge( ...$cache_keys ), Restrict_Unpublished_Files\CACHE_GROUP );
		}
	};
	add_action( 'deleted_post_meta', $clear );
}

/**
 * Cache keys of the lookups for an attachment's files.
 *
 * @param int $attachment_id Attachment ID.
 * @return string[]
 */
function get_attachment_path_cache_keys( $attachment_id ) {
	// Every stored main file, and the files derived from it (original, edited copies, sizes and companions).
	$paths = array_merge( get_post_meta( $attachment_id, '_wp_attached_file', false ), Restrict_Unpublished_Files\get_attachment_file_paths( $attachment_id ) );

	$cache_keys = [];
	foreach ( array_filter( $paths, 'is_string' ) as $path ) {
		$cache_keys[] = Restrict_Unpublished_Files\get_path_cache_key( $path );
		$cache_keys[] = Restrict_Unpublished_Files\get_path_cache_key( $path, 'image' );
	}

	return $cache_keys;
}

/**
 * Get an option as a boolean if it exists. If it does not exist, return null.
 *
 * @param string $option_name The name of the option to get.
 *
 * @return boolean|null The option value as a boolean, or null if the option does not exist.
 */
function get_option_as_bool_if_exists( $option_name ) {
	$value = get_option( $option_name, null );

	if ( null === $value ) {
		return $value;
	}

	return in_array( $value, [
		true,
		'true',
		'yes',
		1,
		'1',
	], true );
}

/**
 * Check if the path is allowed for the current context.
 *
 * @param string $file_path Path to the file, minus the `/wp-content/uploads/` bit.
 *                          This is the second portion returned by `Pre_Wp_Utils\prepare_request()`.
 * @return bool True if the file path is valid for the current site, false otherwise.
 */
function is_valid_path_for_site( $file_path ) {
	$is_valid = true;

	if ( is_multisite() ) {
		// If main site, don't allow access to `/sites/` subdirectories.
		if ( is_main_network() && is_main_site() ) {
			$is_valid = ! str_starts_with( $file_path, 'sites/' );
		} else {
			// Check if the file path matches the current site ID's directory.
			$base_path = sprintf( 'sites/%d/', get_current_blog_id() );
			$is_valid  = str_starts_with( $file_path, $base_path );
		}
	}

	/**
	 * Filter the result of the path validation for the current site.
	 * Allows to override the logic used to determine if a file path is valid for the current site.
	 *
	 * @param bool   $is_valid  Whether the file path is valid for the current site.
	 * @param string $file_path Path to the file, minus the `/wp-content/uploads/` bit.
	 */
	return apply_filters( 'vip_files_acl_is_valid_path_for_site', $is_valid, $file_path );
}

/**
 * Sends the correct response code and headers based on the specified file availability.
 *
 * Note: the nginx module for using for the subrequest limits what status codes can be returned.
 *
 * Specifically, we can only send 2xx, 401, and 403. Everything else is sent to the client as a 500.
 *
 * Also note: for success responses, it's very important to not use 200 since that can be returned by
 * fatal errors as well which could result in leaking data.
 *
 * @param string $file_visibility One of the allowed visibility constants.
 * @param string $file_path Path to the file, minus the wp-content/uploads/ bits.
 */
function send_visibility_headers( $file_visibility, $file_path ) {
	// Default to throwing an error so we can catch unexpected problems more easily.
	$status_code = 500;
	$is_private  = null;

	switch ( $file_visibility ) {
		case FILE_IS_PUBLIC:
			$status_code = 202;
			$is_private  = false;
			break;

		case FILE_IS_PRIVATE_AND_ALLOWED:
			$status_code = 202;
			$is_private  = true;
			break;

		case FILE_IS_PRIVATE_AND_DENIED:
			$status_code = 403;
			$is_private  = true;
			break;

		default:
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			trigger_error( sprintf( 'Invalid file visibility (%s) ACL set for %s', $file_visibility, $file_path ), E_USER_WARNING );
			break;
	}

	http_response_code( $status_code );

	if ( null !== $is_private ) {
		$private_header_value = $is_private ? 'true' : 'false';
		header( sprintf( 'X-Private: %s', $private_header_value ) );
	}
}

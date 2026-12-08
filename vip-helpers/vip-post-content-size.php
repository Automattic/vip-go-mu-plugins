<?php
/**
 * Rejects post saves that add over 1 MB of embedded images, and logs any save over 1 MB.
 *
 * Images pasted into the editor can be saved as base64 data: URLs, which barely compress. A few of them push a
 * post past the object cache's 1 MB item limit, so every read of the post goes to the database.
 */

namespace Automattic\VIP\Post_Content_Size;

use function Automattic\VIP\Logstash\log2logstash;

add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\check_post_content_size', PHP_INT_MAX, 2 );
add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\check_post_content_size', PHP_INT_MAX, 2 );

/**
 * @param array $data    Slashed post data about to be saved.
 * @param array $postarr Sanitized post data; its ID is set when an existing post is updated.
 */
function check_post_content_size( $data, $postarr ) {
	// Skip saves an earlier filter cancelled by emptying $data.
	// Skip revisions: wp_save_post_revision() inserts them after the post itself is saved, and front-end reads don't load them.
	if ( ! isset( $data['post_content'] ) || 'revision' === $data['post_type'] ) {
		return $data;
	}

	$content = wp_unslash( $data['post_content'] );
	$bytes   = strlen( $content );
	if ( $bytes <= MB_IN_BYTES ) {
		return $data;
	}

	$image_bytes = embedded_image_bytes( $content );

	// Leave WP-CLI and the wp-admin importers alone: dying mid-import leaves the import half done.
	$importing = ( defined( 'WP_CLI' ) && WP_CLI ) || defined( 'WP_LOAD_IMPORTERS' );
	$blocked   = $image_bytes > MB_IN_BYTES && ! $importing;
	if ( $blocked && ! empty( $postarr['ID'] ) ) {
		// Saves that keep or shrink the stored embedded images pass, so editors can still edit, fix or trash the post.
		$blocked = $image_bytes > embedded_image_bytes( get_post_field( 'post_content', $postarr['ID'], 'raw' ) );
	}

	log2logstash( [
		'severity' => 'warning',
		'feature'  => 'post_content_size',
		'message'  => 'Post content over 1 MB',
		'extra'    => [
			'post_id'     => $postarr['ID'] ?? 0,
			'post_type'   => $data['post_type'],
			'bytes'       => $bytes,
			'image_bytes' => $image_bytes,
			'blocked'     => $blocked,
		],
	] );

	if ( $blocked ) {
		wp_die(
			esc_html( sprintf(
				'This content embeds %s of images as data: URLs, over the 1 MB limit. Upload the images to the Media Library and insert them from there.',
				size_format( $image_bytes )
			) ),
			'Content too large',
			[
				'response'  => 413,
				'back_link' => true,
			]
		);
	}

	return $data;
}

/**
 * Counts the bytes of data: URLs in image sources, where pasted images end up.
 */
function embedded_image_bytes( string $content ): int {
	$bytes     = 0;
	$processor = new \WP_HTML_Tag_Processor( $content );

	while ( $processor->next_tag( 'IMG' ) ) {
		$src = $processor->get_attribute( 'src' );
		// URL schemes are case-insensitive, and browsers trim whitespace around image sources.
		if ( is_string( $src ) && 0 === stripos( ltrim( $src ), 'data:' ) ) {
			$bytes += strlen( $src );
		}
	}

	return $bytes;
}

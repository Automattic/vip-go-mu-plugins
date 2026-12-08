<?php
/**
 * Rejects post saves that add over 1 MB of base64 data, and logs saves over 1 MB outside WP-CLI and imports.
 *
 * Images pasted into the editor can be saved as base64 data: URLs, which barely compress. A few of them push a
 * post past the object cache's 1 MB item limit, so every read of the post goes to the database.
 */

namespace Automattic\VIP\Performance;

use Automattic\VIP\Utils\Context;

use function Automattic\VIP\Logstash\log2logstash;

add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\check_post_content_size', PHP_INT_MAX, 2 );
add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\check_post_content_size', PHP_INT_MAX, 2 );

/**
 * @param array $data    Slashed post data about to be saved.
 * @param array $postarr Sanitized post data; its ID is set when an existing post is updated.
 */
function check_post_content_size( $data, $postarr ) {
	// Skip saves an earlier filter cancelled by emptying $data.
	// Skip revisions and Customizer changesets: front-end reads don't load them, and what they hold is checked when it's
	// saved to its own post, which can be compared with what's stored there.
	if ( ! isset( $data['post_content'] ) || in_array( $data['post_type'], [ 'revision', 'customize_changeset' ], true ) ) {
		return $data;
	}

	// Leave WP-CLI and the wp-admin importers alone: dying mid-import leaves the import half done, and a log entry per
	// imported post would use up the log quota that other features share.
	if ( Context::is_wp_cli() || defined( 'WP_LOAD_IMPORTERS' ) ) {
		return $data;
	}

	$content = wp_unslash( $data['post_content'] );
	$bytes   = strlen( $content );
	if ( $bytes <= MB_IN_BYTES ) {
		return $data;
	}

	$base64_bytes = embedded_base64_bytes( $content );
	$blocked      = $base64_bytes > MB_IN_BYTES;
	if ( $blocked && ! empty( $postarr['ID'] ) ) {
		// Saves that keep or shrink the stored base64 data pass, so editors can still edit, fix or trash the post.
		$blocked = $base64_bytes > embedded_base64_bytes( get_post_field( 'post_content', $postarr['ID'], 'raw' ) );
	}

	log2logstash( [
		'severity' => 'warning',
		'feature'  => 'post_content_size',
		'message'  => 'Post content over 1 MB',
		'extra'    => [
			'post_id'      => $postarr['ID'] ?? 0,
			'post_type'    => $data['post_type'],
			'bytes'        => $bytes,
			'base64_bytes' => $base64_bytes,
			'blocked'      => $blocked,
		],
	] );

	if ( $blocked ) {
		wp_die(
			esc_html( sprintf(
				'This content embeds %s of base64 data, such as pasted images, over the 1 MB limit. Upload the images to the Media Library and insert them from there.',
				size_format( $base64_bytes, 1 )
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
 * Counts the bytes of base64 data: URL payloads anywhere in the content: image sources, srcset, CSS, block attributes.
 *
 * Matches the ";base64," marker rather than the data: scheme, because kses strips only the scheme for users without
 * unfiltered_html and leaves the payload in place. Like data: URL decoders, matches the marker in any case and reads
 * the payload across whitespace, such as line-wrapped base64; the whitespace itself isn't counted.
 */
function embedded_base64_bytes( string $content ): int {
	$marker     = ';base64,';
	$alphabet   = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=';
	$whitespace = " \t\n\r\f";
	$bytes      = 0;
	$offset     = stripos( $content, $marker );

	while ( false !== $offset ) {
		$offset += strlen( $marker );
		do {
			$offset += strspn( $content, $whitespace, $offset );
			$length  = strspn( $content, $alphabet, $offset );
			$bytes  += $length;
			$offset += $length;
		} while ( $length > 0 );
		$offset = stripos( $content, $marker, $offset );
	}

	return $bytes;
}

<?php

namespace Automattic\VIP\Performance;

use WP_UnitTestCase;
use WPDieException;

class Test_VIP_Post_Content_Size extends WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();

		// Without unfiltered_html, kses strips only the data: scheme and keeps the base64 payload.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
	}

	private function embedded_image_content(): string {
		// Several images: core kses fails on a single tag near 1 MB and saves empty content.
		return str_repeat( '<p><img src="data:image/png;base64,' . str_repeat( 'A', 300 * KB_IN_BYTES ) . '"></p>', 4 );
	}

	public function test_rejects_save_that_embeds_images_over_limit(): void {
		$post_id = self::factory()->post->create();

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'Media Library' );

		wp_update_post( [
			'ID'           => $post_id,
			'post_content' => $this->embedded_image_content(),
		] );
	}

	public function test_rejects_uppercase_marker_with_line_wrapped_base64(): void {
		$post_id = self::factory()->post->create();
		// Data URL decoders accept the marker in any case and skip whitespace in the payload.
		$payload = chunk_split( str_repeat( 'A', 300 * KB_IN_BYTES ), 76, "\n" );

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'Media Library' );

		wp_update_post( [
			'ID'           => $post_id,
			'post_content' => str_repeat( '<p><img src="data:image/png;BASE64,' . $payload . '"></p>', 4 ),
		] );
	}

	public function test_allows_customizer_changeset_with_embedded_fonts(): void {
		// The Customizer saves every change as a new changeset, so it has no stored post to compare with.
		$css     = '@font-face { src: url(data:font/woff2;base64,' . str_repeat( 'A', 1200 * KB_IN_BYTES ) . '); }';
		$post_id = wp_insert_post( [
			'post_type'    => 'customize_changeset',
			'post_content' => wp_json_encode( [ 'custom_css' => [ 'value' => $css ] ] ),
		] );

		$this->assertGreaterThan( 0, $post_id );
	}

	public function test_allows_trashing_post_with_stored_embedded_images(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Store content the guard would reject, like a post saved before it existed.
		$wpdb->update( $wpdb->posts, [ 'post_content' => $this->embedded_image_content() ], [ 'ID' => $post_id ] );
		clean_post_cache( $post_id );

		wp_trash_post( $post_id );

		$this->assertSame( 'trash', get_post_status( $post_id ) );
	}
}

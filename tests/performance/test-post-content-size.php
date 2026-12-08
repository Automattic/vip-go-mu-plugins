<?php

namespace Automattic\VIP\Performance;

use WP_UnitTestCase;
use WPDieException;

class Test_VIP_Post_Content_Size extends WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();

		// Users without unfiltered_html get data: URLs stripped by kses; on multisite only super admins have it.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
	}

	private function embedded_image_content(): string {
		return '<img src="data:image/png;base64,' . str_repeat( 'A', MB_IN_BYTES ) . '">';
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

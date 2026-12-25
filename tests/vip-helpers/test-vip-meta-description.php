<?php

namespace Automattic\VIP\Tests;

use WP_UnitTestCase;

class VIP_Meta_Description_Test extends WP_UnitTestCase {
	public static function protected_description_sources(): array {
		return [
			'body'         => [ 'post', '', false ],
			'excerpt'      => [ 'post', 'Fixture excerpt', false ],
			'custom field' => [ 'page', 'Fixture excerpt', true ],
		];
	}

	/**
	 * @dataProvider protected_description_sources
	 * @expectedDeprecated wpcom_vip_meta_desc
	 * @expectedDeprecated wpcom_vip_get_meta_desc
	 */
	public function test_locked_post_emits_no_meta_description( string $post_type, string $excerpt, bool $use_custom_field ): void {
		$post_id = self::factory()->post->create( [
			'post_type'     => $post_type,
			'post_content'  => 'Fixture body',
			'post_excerpt'  => $excerpt,
			'post_password' => 'fixture password',
		] );
		$this->go_to( get_permalink( $post_id ) );

		if ( $use_custom_field ) {
			update_post_meta( $post_id, 'fixture_description', 'Fixture custom description' );
		}

		$settings_filter = static function ( $settings ) use ( $excerpt, $use_custom_field ) {
			$settings['use_excerpt']      = '' !== $excerpt;
			$settings['custom_field_key'] = $use_custom_field ? 'fixture_description' : '';
			return $settings;
		};
		add_filter( 'wpcom_vip_meta_desc_settings', $settings_filter );

		try {
			$this->expectOutputString( '' );
			wpcom_vip_meta_desc();
		} finally {
			remove_filter( 'wpcom_vip_meta_desc_settings', $settings_filter );
		}
	}

	/** @expectedDeprecated wpcom_vip_get_meta_desc */
	public function test_public_post_uses_excerpt(): void {
		$post_id = self::factory()->post->create( [
			'post_content' => 'Fixture body',
			'post_excerpt' => 'Fixture excerpt',
		] );
		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame( 'Fixture excerpt', wpcom_vip_get_meta_desc() );
	}

	/** @expectedDeprecated wpcom_vip_get_meta_desc */
	public function test_unlocked_post_uses_body(): void {
		$password = 'fixture password';
		$post_id  = self::factory()->post->create( [
			'post_content'  => 'Fixture body',
			'post_excerpt'  => '',
			'post_password' => $password,
		] );
		$this->go_to( get_permalink( $post_id ) );

		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher      = new \PasswordHash( 8, true );
		$cookie_name = 'wp-postpass_' . COOKIEHASH;

		// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Set a synthetic request cookie and restore the original value unchanged.
		$old_cookie = $_COOKIE[ $cookie_name ] ?? null;

		$_COOKIE[ $cookie_name ] = $hasher->HashPassword( $password );

		try {
			$this->assertSame( 'Fixture body', wpcom_vip_get_meta_desc() );
		} finally {
			if ( null === $old_cookie ) {
				unset( $_COOKIE[ $cookie_name ] );
			} else {
				$_COOKIE[ $cookie_name ] = $old_cookie;
			}
		}
		// phpcs:enable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * @expectedDeprecated wpcom_vip_meta_desc
	 * @expectedDeprecated wpcom_vip_get_meta_desc
	 */
	public function test_meta_description_escapes_attribute_value(): void {
		$post_id = self::factory()->post->create( [
			'post_content' => '',
			'post_excerpt' => '',
		] );
		$this->go_to( get_permalink( $post_id ) );

		$settings_filter = static function ( $settings ) {
			$settings['default_description'] = '"News & notes"';
			return $settings;
		};
		add_filter( 'wpcom_vip_meta_desc_settings', $settings_filter );

		try {
			$this->expectOutputRegex( '/<meta name="description" content="&quot;News &amp; notes&quot;"\s*\/?>/' );
			wpcom_vip_meta_desc();
		} finally {
			remove_filter( 'wpcom_vip_meta_desc_settings', $settings_filter );
		}
	}
}

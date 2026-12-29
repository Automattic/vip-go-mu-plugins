<?php

namespace Automattic\VIP\Files\Acl\Restrict_Unpublished_Files;

use Automattic\Test\Constant_Mocker;
use WP_UnitTestCase;

require_once __DIR__ . '/../../../files/acl/acl.php';
require_once __DIR__ . '/../../../files/acl/restrict-unpublished-files.php';

class VIP_Files_Acl_Restrict_Unpublished_Files_Test extends WP_UnitTestCase {
	/** @var int */
	private $original_current_user_id;

	public function setUp(): void {
		parent::setUp();

		$this->original_current_user_id = get_current_user_id();

		foreach ( \Automattic\VIP\Files\Acl\PATH_CACHE_HOOKS as $hook ) {
			add_action( $hook, 'Automattic\VIP\Files\Acl\clear_path_cache', 10, 3 );
		}
	}

	public function tearDown(): void {
		wp_set_current_user( $this->original_current_user_id );

		// Don't leave queued purges for other tests.
		queue_derived_file_purges( [], true );
		\WPCOM_VIP_Cache_Manager::instance()->clear_queued_purge_urls();

		parent::tearDown();
	}

	/**
	 * Insert an attachment for an uploads-relative path.
	 *
	 * The code under test only reads the attachment post and its `_wp_attached_file` meta,
	 * so no file is uploaded.
	 */
	private function create_attachment( string $file, int $parent_id = 0 ): int {
		return self::factory()->attachment->create_object( $file, $parent_id, [ 'post_mime_type' => 'image/jpeg' ] );
	}

	/**
	 * An image rotated on upload, then edited, with a generated size and a VIP dynamic size.
	 */
	private function create_edited_attachment( int $parent_id ): int {
		$attachment_id = $this->create_attachment( '2021/01/photo-rotated-e1700000000123.jpg', $parent_id );

		wp_update_attachment_metadata( $attachment_id, [
			'file'           => '2021/01/photo-rotated-e1700000000123.jpg',
			'original_image' => 'photo.jpg',
			'sizes'          => [
				'medium' => [ 'file' => 'photo-rotated-e1700000000123-300x200.jpg' ],
				'large'  => [ 'file' => 'photo-rotated-e1700000000123.jpg?resize=1024,683' ],
			],
		] );
		update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', [ 'full-orig' => [ 'file' => 'photo-rotated.jpg' ] ] );

		return $attachment_id;
	}

	public function test__check_file_visibility__attachment_not_found() {
		$expected_file_visibility = \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC;

		$file_visibility = false;
		$file_path       = '2021/01/kittens.jpg';

		$actual_file_visibility = check_file_visibility( $file_visibility, $file_path );

		$this->assertEquals( $expected_file_visibility, $actual_file_visibility );
	}

	public function test__check_file_visibility__attachment_without_post() {
		$expected_file_visibility = \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC;

		// post meta entry exists but points to non-existent post
		update_post_meta( PHP_INT_MAX, '_wp_attached_file', '2021/01/kittens.jpg' );

		$file_visibility = false;
		$file_path       = '2021/01/kittens.jpg';

		$actual_file_visibility = check_file_visibility( $file_visibility, $file_path );

		$this->assertEquals( $expected_file_visibility, $actual_file_visibility );
	}

	/**
	 * Only attachments inheriting their parent's status follow it, so a draft parent doesn't restrict them.
	 */
	public function test__check_file_visibility__attachment_not_inherit() {
		$expected_file_visibility = \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC;

		$post_id       = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment_id = $this->create_attachment( '2021/01/not-inherit.jpg', $post_id );

		// WordPress coerces any other attachment status except `private`, `trash` and `auto-draft` to `inherit`.
		wp_update_post( [
			'ID'          => $attachment_id,
			'post_status' => 'private',
		] );
		$this->assertSame( 'private', get_post_status( $attachment_id ) );

		$file_visibility = false;
		$file_path       = get_post_meta( $attachment_id, '_wp_attached_file', true );

		$actual_file_visibility = check_file_visibility( $file_visibility, $file_path );

		$this->assertEquals( $expected_file_visibility, $actual_file_visibility );
	}

	public function get_data__check_file_visibility__attachment_with_deleted_parent() {
		return [
			'without user'          => [ null, \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED ],
			'with user permissions' => [ 'editor', \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_ALLOWED ],
		];
	}

	/**
	 * An attachment with a dangling parent reference stays private, with access checked against the attachment itself.
	 *
	 * @dataProvider get_data__check_file_visibility__attachment_with_deleted_parent
	 */
	public function test__check_file_visibility__attachment_with_deleted_parent( $user_role, $expected_file_visibility ) {
		$post_id       = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment_id = $this->create_attachment( '2021/01/orphaned.jpg', $post_id );

		wp_delete_post( $post_id, true );
		$this->assertNull( get_post( $post_id ) );
		// Deletion reparents attachments, so explicitly recreate the dangling reference.
		wp_update_post( [
			'ID'          => $attachment_id,
			'post_parent' => $post_id,
		] );
		$this->assertSame( $post_id, get_post( $attachment_id )->post_parent );

		if ( $user_role ) {
			wp_set_current_user( $this->factory()->user->create( [ 'role' => $user_role ] ) );
		}

		$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );

		$actual_file_visibility = check_file_visibility( false, $file_path );

		$this->assertEquals( $expected_file_visibility, $actual_file_visibility );
	}

	/**
	 * Multisite file paths have a `sites/<id>/` prefix that `_wp_attached_file` doesn't store.
	 *
	 * The prefix is stripped by pattern, so this needs neither multisite nor a real subsite.
	 */
	public function test__check_file_visibility__strips_sites_path_prefix() {
		$expected_file_visibility = \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED;

		$post_id       = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment_id = $this->create_attachment( '2021/01/subsite.jpg', $post_id );

		$file_visibility = false;
		$file_path       = 'sites/2/' . get_post_meta( $attachment_id, '_wp_attached_file', true );

		// Only finding the attachment by the stripped path reaches the draft parent and denies access.
		$actual_file_visibility = check_file_visibility( $file_visibility, $file_path );

		$this->assertEquals( $expected_file_visibility, $actual_file_visibility );
	}

	public function get_data__check_file_visibility__attachment_with_parent() {
		return [
			'publish parent'                        => [ 'publish', null, \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC ],
			'draft parent and without user'         => [ 'draft', null, \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED ],
			// Contributors cannot edit other users' posts.
			'draft parent without user permissions' => [ 'draft', 'contributor', \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED ],
			'draft parent with user permissions'    => [ 'draft', 'editor', \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_ALLOWED ],
		];
	}

	/**
	 * @dataProvider get_data__check_file_visibility__attachment_with_parent
	 */
	public function test__check_file_visibility__attachment_with_parent( $parent_status, $user_role, $expected_file_visibility ) {
		$post_id       = $this->factory()->post->create( [ 'post_status' => $parent_status ] );
		$attachment_id = $this->create_attachment( '2021/01/attached.jpg', $post_id );

		if ( $user_role ) {
			wp_set_current_user( $this->factory()->user->create( [ 'role' => $user_role ] ) );
		}

		$file_visibility = false;
		$file_path       = get_post_meta( $attachment_id, '_wp_attached_file', true );

		$actual_file_visibility = check_file_visibility( $file_visibility, $file_path );

		$this->assertEquals( $expected_file_visibility, $actual_file_visibility );
	}

	public function test__check_file_visibility__path_cached_as_not_found_gets_attached() {
		$file_path  = '2021/01/reused.jpg';
		$moved_path = '2021/01/moved-here.jpg';

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $file_path ) );
		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $moved_path ) );

		$attachment_id = $this->create_attachment( $file_path, $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $file_path ) );

		update_attached_file( $attachment_id, $moved_path );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $moved_path ) );
	}

	public function get_data__check_file_visibility__attachment_stops_using_cached_path() {
		return [
			'attachment deleted' => [ fn( $id ) => wp_delete_attachment( $id, true ) ],
			'file moved'         => [ fn( $id ) => update_attached_file( $id, '2021/01/moved.jpg' ) ],
			// Calls delete_post_meta() without a value.
			'file removed'       => [ fn( $id ) => update_attached_file( $id, '' ) ],
		];
	}

	/**
	 * A path cached as one attachment is looked up again when that attachment stops using it.
	 *
	 * @dataProvider get_data__check_file_visibility__attachment_stops_using_cached_path
	 */
	public function test__check_file_visibility__attachment_stops_using_cached_path( callable $stop_using_path ) {
		$file_path = '2021/01/shared.jpg';
		$public_id = $this->create_attachment( $file_path, $this->factory()->post->create( [ 'post_status' => 'publish' ] ) );
		$this->create_attachment( $file_path, $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $file_path ) );

		$stop_using_path( $public_id );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $file_path ) );
	}

	public function test__get_attachment_id_from_file_path__attachment_not_found() {
		$attachment_path        = '/2020/12/not-an-attachment.pdf';
		$expected_attachment_id = 0;

		// Run the test.
		$actual_attachment_id = get_attachment_id_from_file_path( $attachment_path );

		$this->assertEquals( $expected_attachment_id, $actual_attachment_id );
	}

	public function test__get_attachment_id_from_file_path__attachment_only_one_result() {
		// Set up a test attachment.
		$expected_attachment_id = $this->create_attachment( '2021/01/only-one.jpg' );
		list( $attachment_src ) = wp_get_attachment_image_src( $expected_attachment_id, 'full' );
		$attachment_path        = wp_parse_url( $attachment_src, PHP_URL_PATH );
		$attachment_path        = $this->strip_wpcontent_uploads( $attachment_path );

		// Run the test.
		$actual_attachment_id = get_attachment_id_from_file_path( $attachment_path );

		$this->assertEquals( $expected_attachment_id, $actual_attachment_id );
	}

	/**
	 * Cover exact case matches and the first-candidate fallback.
	 */
	public function duplicate_path_cases(): array {
		return [
			'exact first'  => [ '2026/10/shared-file.jpg', 'first' ],
			'exact second' => [ '2026/10/SHARED-FILE.JPG', 'second' ],
			'no exact'     => [ '2026/10/Shared-File.jpg', 'fallback' ],
		];
	}

	/**
	 * Verify the real case-insensitive SQL returns both attachment candidates.
	 *
	 * @dataProvider duplicate_path_cases
	 */
	public function test_duplicate_attachment_path_selection( string $query_path, string $selection ): void {
		global $wpdb;
		$first_id  = self::factory()->post->create( [ 'post_type' => 'attachment' ] );
		$second_id = self::factory()->post->create( [ 'post_type' => 'attachment' ] );
		update_post_meta( $first_id, '_wp_attached_file', '2026/10/shared-file.jpg' );
		update_post_meta( $second_id, '_wp_attached_file', '2026/10/SHARED-FILE.JPG' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the production SQL fixture shape.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
			$query_path
		) );
		$this->assertCount( 2, $rows, 'The lookup must exercise multiple case-insensitive matches.' );
		$this->assertEqualsCanonicalizing( [ $first_id, $second_id ], array_map( static function ( $row ) {
			return (int) $row->post_id;
		}, $rows ) );
		$expected_id = 'fallback' === $selection ? (int) $rows[0]->post_id : ( 'second' === $selection ? $second_id : $first_id );
		$this->assertSame( $expected_id, (int) get_attachment_id_from_file_path( $query_path ) );
	}

	private function strip_wpcontent_uploads( $path ) {
		$upload_dir = wp_get_upload_dir();
		$base_path  = trailingslashit( wp_parse_url( $upload_dir['baseurl'], PHP_URL_PATH ) );
		return substr( $path, strlen( $base_path ) );
	}

	public function test__purge_attachments_for_post__invalid_post() {
		// Input and output are the same; no change
		$input_urls    = [
			'https://example.com',
		];
		$expected_urls = [
			'https://example.com',
		];

		// Set a highly unlikely post ID
		$test_post_id = PHP_INT_MAX;

		$actual_urls = purge_attachments_for_post( $input_urls, $test_post_id );

		$this->assertEquals( $expected_urls, $actual_urls );
	}

	public function test__purge_attachments_for_post__post_with_no_attachments() {
		// Input and output are the same; no change
		$input_urls    = [
			'https://example.com',
		];
		$expected_urls = [
			'https://example.com',
		];

		// No attachments for post
		$test_post_id = $this->factory()->post->create();

		$actual_urls = purge_attachments_for_post( $input_urls, $test_post_id );

		$this->assertEquals( $expected_urls, $actual_urls );
	}

	public function test__purge_attachments_for_post__post_with_some_attachments() {
		$input_urls = [
			'https://example.com',
		];

		$test_post_id    = $this->factory()->post->create();
		$attachment_id_1 = $this->create_attachment( '2021/01/purge-1.jpg', $test_post_id );
		$attachment_id_2 = $this->create_attachment( '2021/01/purge-2.jpg', $test_post_id );
		$attachment_id_3 = $this->create_attachment( '2021/01/purge-3.jpg', $test_post_id );

		// Output should include new attachment URLs
		$expected_urls = [
			'https://example.com',
			wp_get_attachment_url( $attachment_id_1 ),
			wp_get_attachment_url( $attachment_id_2 ),
			wp_get_attachment_url( $attachment_id_3 ),
		];

		$actual_urls = purge_attachments_for_post( $input_urls, $test_post_id );

		$this->assertEquals( $expected_urls, $actual_urls );
	}

	/**
	 * Derived files are purged after every main file in the request, and only for posts that aren't published.
	 */
	public function test__purge_attachments_for_post__derived_files_go_last() {
		$cache_manager = \WPCOM_VIP_Cache_Manager::instance();
		$cache_manager->clear_queued_purge_urls();

		$draft_id      = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$pending_id    = $this->factory()->post->create( [ 'post_status' => 'pending' ] );
		$published_id  = $this->factory()->post->create();
		$attachment_id = $this->create_edited_attachment( $draft_id );
		$base_url      = trailingslashit( dirname( wp_get_attachment_url( $attachment_id ) ) );
		foreach ( [
			'pending'   => $pending_id,
			'published' => $published_id,
		] as $name => $post_id ) {
			wp_update_attachment_metadata( $this->create_attachment( "2021/01/$name-rotated.jpg", $post_id ), [ 'original_image' => "$name.jpg" ] );
		}

		// As the cache manager does with the URLs for each post it purges.
		foreach ( [ $draft_id, $pending_id, $published_id ] as $post_id ) {
			foreach ( purge_attachments_for_post( [], $post_id ) as $url ) {
				$cache_manager->queue_purge_url( $url );
			}
		}

		$main_urls = [
			$base_url . 'photo-rotated-e1700000000123.jpg',
			$base_url . 'pending-rotated.jpg',
			$base_url . 'published-rotated.jpg',
		];
		$this->assertSame( $main_urls, $cache_manager->get_queued_purge_urls() );

		// The cache manager fires this as it's about to send its purges.
		do_action( 'wpcom_vip_cache_pre_execute_purges', $cache_manager->get_queued_purge_urls() );

		$derived_urls = [
			$base_url . 'photo.jpg',
			$base_url . 'photo-rotated-e1700000000123-300x200.jpg',
			$base_url . 'photo-rotated.jpg',
			$base_url . 'pending.jpg',
		];
		$this->assertSame( array_merge( $main_urls, $derived_urls ), $cache_manager->get_queued_purge_urls() );
	}

	public function get_data__check_file_visibility__names_ending_in_core_suffixes() {
		return [
			'original named with a size'  => [ 'banner-3000x1000-scaled.jpg', '_wp_attachment_metadata', [ 'original_image' => 'banner-3000x1000.jpg' ], 'banner-3000x1000.jpg' ],
			'original named with -pdf'    => [ 'team-pdf-scaled.jpg', '_wp_attachment_metadata', [ 'original_image' => 'team-pdf.jpg' ], 'team-pdf.jpg' ],
			'size of a name with -pdf'    => [ 'team-pdf-scaled.jpg', '_wp_attachment_metadata', [ 'sizes' => [ 'medium' => [ 'file' => 'team-pdf-300x200.jpg' ] ] ], 'team-pdf-300x200.jpg' ],
			'copy named with a size'      => [ 'hero-1600x900-e1700000000123.jpg', '_wp_attachment_backup_sizes', [ 'full-orig' => [ 'file' => 'hero-1600x900.jpg' ] ], 'hero-1600x900.jpg' ],
			'preview of a -pdf name'      => [ 'annual-report-pdf.pdf', '_wp_attachment_metadata', [ 'sizes' => [ 'full' => [ 'file' => 'annual-report-pdf-pdf.jpg' ] ] ], 'annual-report-pdf-pdf.jpg' ],
			'preview of an -e<n> name'    => [ 'invoice-e1.pdf', '_wp_attachment_metadata', [ 'sizes' => [ 'full' => [ 'file' => 'invoice-e1-pdf.jpg' ] ] ], 'invoice-e1-pdf.jpg' ],
			'thumbnail edited separately' => [ 'x-e1700000000123.jpg', '_wp_attachment_metadata', [ 'sizes' => [ 'thumbnail' => [ 'file' => 'x-e1700000000123-temp-150x150.jpg' ] ] ], 'x-e1700000000123-temp-150x150.jpg' ],
			// Core adds a number to a PDF preview's name when the name is taken.
			'size of a numbered preview'  => [ 'doc.pdf', '_wp_attachment_metadata', [ 'sizes' => [ 'thumbnail' => [ 'file' => 'doc-pdf-1-116x150.jpg' ] ] ], 'doc-pdf-1-116x150.jpg' ],
		];
	}

	/**
	 * A name stacked with suffixes mustn't grow the lookup query without bound.
	 */
	public function test__check_file_visibility__long_suffix_chain_keeps_query_small() {
		$queries = [];
		add_filter( 'query', function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		} );

		check_file_visibility( false, 'a' . str_repeat( '-pdf', 80 ) . '.jpg' );

		$lookup = (string) current( preg_grep( '/_wp_attached_file/', $queries ) );
		$this->assertLessThanOrEqual( 21, substr_count( $lookup, ' LIKE ' ) );
	}

	/**
	 * A file whose own name ends in something that looks like a core suffix still matches its attachment.
	 *
	 * @dataProvider get_data__check_file_visibility__names_ending_in_core_suffixes
	 */
	public function test__check_file_visibility__names_ending_in_core_suffixes( $main_file, $meta_key, $meta_value, $filename ) {
		$attachment_id = $this->create_attachment( '2021/01/' . $main_file, $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );
		update_post_meta( $attachment_id, $meta_key, $meta_value );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, '2021/01/' . $filename ) );
	}

	public function get_data__check_file_visibility__attachment_stops_listing_cached_derived_file() {
		return [
			'attachment deleted'    => [ fn( $id ) => wp_delete_attachment( $id, true ) ],
			'dropped from metadata' => [ fn( $id ) => wp_update_attachment_metadata( $id, [ 'sizes' => [] ] ) ],
		];
	}

	/**
	 * A derived file cached as one attachment is looked up again when that attachment stops listing it.
	 *
	 * @dataProvider get_data__check_file_visibility__attachment_stops_listing_cached_derived_file
	 */
	public function test__check_file_visibility__attachment_stops_listing_cached_derived_file( callable $stop_listing_file ) {
		$file_path = '2021/01/shared-300x200.jpg';
		$sizes     = [ 'medium' => [ 'file' => 'shared-300x200.jpg' ] ];
		$public_id = $this->create_attachment( '2021/01/shared.jpg', $this->factory()->post->create( [ 'post_status' => 'publish' ] ) );
		wp_update_attachment_metadata( $public_id, [ 'sizes' => $sizes ] );
		wp_update_attachment_metadata( $this->create_attachment( '2021/01/shared.jpg', $this->factory()->post->create( [ 'post_status' => 'draft' ] ) ), [ 'sizes' => $sizes ] );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $file_path ) );

		$stop_listing_file( $public_id );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $file_path ) );
	}

	public function get_data__check_file_visibility__derived_files() {
		return [
			'original'                     => [ 'photo.jpg', \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED ],
			'copy replaced by an edit'     => [ 'photo-rotated.jpg', \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED ],
			'generated size'               => [ 'photo-rotated-e1700000000123-300x200.jpg', \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED ],
			'same base, not in metadata'   => [ 'photo-rotated-e1700000000999.jpg', \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC ],
			'same base, not an image file' => [ 'photo.pdf', \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC ],
		];
	}

	/**
	 * Files core keeps next to an attachment's main file follow the attachment's visibility.
	 *
	 * @dataProvider get_data__check_file_visibility__derived_files
	 */
	public function test__check_file_visibility__derived_files( $filename, $expected_file_visibility ) {
		$this->create_edited_attachment( $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );

		$this->assertEquals( $expected_file_visibility, check_file_visibility( false, '2021/01/' . $filename ) );
	}

	public function get_data__check_file_visibility__media_companions() {
		return [
			'HEIC source' => [ 'converted.jpg', 'source_image', 'camera.heic' ],
			'MP4 video'   => [ 'animation.gif', 'animated_video', 'converted.mp4' ],
			'WebM video'  => [ 'animation.gif', 'animated_video', 'converted.webm' ],
			'JPEG poster' => [ 'animation.gif', 'animated_video_poster', 'poster.jpg' ],
			'PNG poster'  => [ 'animation.gif', 'animated_video_poster', 'poster.png' ],
			'JXL source'  => [ 'converted.jpg', 'source_image', 'camera.jxl' ],
		];
	}

	/**
	 * @dataProvider get_data__check_file_visibility__media_companions
	 */
	public function test__check_file_visibility__media_companions_follow_parent_status( $main_filename, $metadata_key, $companion_filename ) {
		$parent_id     = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$main_path     = '2021/01/' . $main_filename;
		$companion     = '2021/01/' . $companion_filename;
		$attachment_id = $this->create_attachment( $main_path, $parent_id );

		wp_update_attachment_metadata( $attachment_id, [
			'file'        => $main_path,
			$metadata_key => $companion_filename,
		] );

		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $companion ) );
		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, '2021/02/' . $companion_filename ) );

		wp_update_post( [
			'ID'          => $parent_id,
			'post_status' => 'publish',
		] );

		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $companion ) );
	}

	public function test__check_file_visibility__ignores_unrelated_metadata_in_same_directory() {
		$parent_id     = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment_id = $this->create_attachment( '2021/01/same-directory.gif', $parent_id );

		wp_update_attachment_metadata( $attachment_id, [ 'unrelated' => 'unlisted.mp4' ] );

		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, '2021/01/unlisted.mp4' ) );
	}

	public function test__check_file_visibility__companion_cache_follows_metadata_changes() {
		$parent_id     = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment_id = $this->create_attachment( '2021/01/late-companion.gif', $parent_id );
		$path          = '2021/01/late-video.mp4';

		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $path ) );

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video' => 'late-video.mp4' ] );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, get_companion_index_key( $path ) ) );
		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $path ) );

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video' => 'replacement-video.mp4' ] );
		$this->assertFalse( metadata_exists( 'post', $attachment_id, get_companion_index_key( $path ) ) );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, get_companion_index_key( '2021/01/replacement-video.mp4' ) ) );
		$this->assertSame( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $path ) );
	}

	public function test__companion_index__retains_effective_path_after_deleting_duplicate_metadata() {
		$attachment_id = $this->create_attachment( '2021/01/duplicate.gif' );
		$metadata      = [ 'animated_video' => 'duplicate.mp4' ];
		$index_key     = get_companion_index_key( '2021/01/duplicate.mp4' );

		wp_update_attachment_metadata( $attachment_id, $metadata );
		$duplicate_id = add_post_meta( $attachment_id, '_wp_attachment_metadata', $metadata );
		$this->assertTrue( delete_metadata_by_mid( 'post', $duplicate_id ) );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, $index_key ) );

		$this->assertTrue( delete_post_meta( $attachment_id, '_wp_attachment_metadata' ) );
		$this->assertFalse( metadata_exists( 'post', $attachment_id, $index_key ) );
	}

	public function test__get_attachment_file_paths__normalizes_legacy_companion_basename_without_indexing_it() {
		$attachment_id = $this->create_attachment( '2021/01/legacy.gif' );
		$path          = '2021/01/legacy-poster.jpg';

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video_poster' => 'old-directory/legacy-poster.jpg' ] );

		$this->assertSame( [ '2021/01/legacy.gif', $path ], get_attachment_file_paths( $attachment_id ) );
		$this->assertFalse( metadata_exists( 'post', $attachment_id, get_companion_index_key( $path ) ) );
	}

	public function test__get_attachment_id_from_file_path__prefers_oldest_companion_claim_even_if_unindexed() {
		$oldest_id = $this->create_attachment( '2021/01/first.gif' );
		$newest_id = $this->create_attachment( '2021/01/second.gif' );
		$metadata  = [ 'animated_video' => 'shared.mp4' ];
		$path      = '2021/01/shared.mp4';
		$index_key = get_companion_index_key( $path );

		wp_update_attachment_metadata( $oldest_id, $metadata );
		delete_post_meta( $oldest_id, $index_key );
		wp_update_attachment_metadata( $newest_id, $metadata );
		$this->assertTrue( metadata_exists( 'post', $newest_id, $index_key ) );

		$this->assertSame( $oldest_id, get_attachment_id_from_file_path( $path ) );
	}

	public function test__get_attachment_id_from_file_path__indexes_legacy_companion_on_lookup() {
		$attachment_id = $this->create_attachment( '2021/01/legacy-animation.gif' );
		$path          = '2021/01/legacy-companion.mp4';
		$index_key     = get_companion_index_key( $path );

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video' => 'legacy-companion.mp4' ] );
		// Model a pre-index upload without disabling metadata hooks for the rest of the test.
		delete_post_meta( $attachment_id, $index_key );
		$this->assertFalse( metadata_exists( 'post', $attachment_id, $index_key ) );

		$this->assertSame( $attachment_id, get_attachment_id_from_file_path( $path ) );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, $index_key ) );
	}

	public function test__companion_lookup__indexes_the_directory_once_for_distinct_paths() {
		$first_id    = $this->create_attachment( 'directory-index/first.gif' );
		$second_id   = $this->create_attachment( 'directory-index/second.gif' );
		$first_path  = 'directory-index/first-video.mp4';
		$second_path = 'directory-index/second-video.mp4';
		$second_key  = get_companion_index_key( $second_path );

		wp_update_attachment_metadata( $first_id, [ 'animated_video' => 'first-video.mp4' ] );
		wp_update_attachment_metadata( $second_id, [ 'animated_video' => 'second-video.mp4' ] );
		delete_post_meta( $first_id, get_companion_index_key( $first_path ) );
		delete_post_meta( $second_id, $second_key );
		$this->assertFalse( metadata_exists( 'post', $second_id, $second_key ) );

		$this->assertSame( $first_id, get_attachment_id_from_companion_path( $first_path ) );
		$this->assertTrue( metadata_exists( 'post', $second_id, $second_key ) );

		// Inspect query shape only during uncached lookups; neither may scan attachment metadata.
		$scans       = 0;
		$count_scans = static function ( $query ) use ( &$scans ) {
			if ( str_contains( $query, 'STRAIGHT_JOIN' ) && str_contains( $query, "metadata.meta_key = '_wp_attachment_metadata'" ) ) {
				++$scans;
			}
			return $query;
		};

		add_filter( 'query', $count_scans );
		try {
			$this->assertSame( $second_id, get_attachment_id_from_companion_path( $second_path ) );
			$this->assertSame( 0, get_attachment_id_from_companion_path( 'directory-index/missing.mp4' ) );
		} finally {
			remove_filter( 'query', $count_scans );
		}
		$this->assertSame( 0, $scans );
	}

	public function test__companion_lookup__rebuilds_after_a_metadata_hook_cannot_index() {
		$attachment_id = $this->create_attachment( 'directory-index-retry/image.gif' );
		$path          = 'directory-index-retry/late-video.mp4';
		$video_key     = get_companion_index_key( $path );
		$poster_key    = get_companion_index_key( 'directory-index-retry/late-poster.jpg' );

		$this->assertSame( 0, get_attachment_id_from_companion_path( $path ) );

		// Fail only the index writes, leaving the attachment metadata write intact.
		$fail_index_write = static fn ( $check, $id, $key ) => in_array( $key, [ $video_key, $poster_key ], true ) ? false : $check;
		add_filter( 'add_post_metadata', $fail_index_write, 10, 3 );
		try {
			wp_update_attachment_metadata( $attachment_id, [
				'animated_video'        => 'late-video.mp4',
				'animated_video_poster' => 'late-poster.jpg',
			] );
		} finally {
			remove_filter( 'add_post_metadata', $fail_index_write );
		}

		$this->assertFalse( metadata_exists( 'post', $attachment_id, $video_key ) );
		$this->assertFalse( metadata_exists( 'post', $attachment_id, $poster_key ) );
		$this->assertSame( $attachment_id, get_attachment_id_from_companion_path( $path ) );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, $video_key ) );
		// The per-path fallback would not have indexed the unrequested poster.
		$this->assertTrue( metadata_exists( 'post', $attachment_id, $poster_key ) );
	}

	public function test__companion_lookup__falls_back_when_a_complete_index_read_fails() {
		global $wpdb;

		$attachment_id = $this->create_attachment( 'directory-index-read-error/image.gif' );
		$path          = 'directory-index-read-error/video.mp4';
		$index_key     = get_companion_index_key( $path );

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video' => 'video.mp4' ] );
		$this->assertSame( 0, get_attachment_id_from_companion_path( 'directory-index-read-error/missing.mp4' ) );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, $index_key ) );

		// Fail only the indexed lookup; let the legacy query read real metadata.
		$index_query     = $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = %s", $index_key );
		$read_failed     = false;
		$fail_index_read = static function ( $query ) use ( $index_query, &$read_failed ) {
			if ( $index_query === $query ) {
				$read_failed = true;
				return 'SELECT vip_test_missing_index_column';
			}
			return $query;
		};

		$suppress_errors = $wpdb->suppress_errors();
		add_filter( 'query', $fail_index_read );
		try {
			$this->assertSame( $attachment_id, get_attachment_id_from_companion_path( $path ) );
		} finally {
			remove_filter( 'query', $fail_index_read );
			$wpdb->suppress_errors( $suppress_errors );
		}
		$this->assertTrue( $read_failed );
	}

	public function test__companion_lookup__uses_path_fallback_while_directory_scan_is_locked() {
		$dir           = 'directory-index-locked/';
		$attachment_id = $this->create_attachment( $dir . 'image.gif' );
		$video_path    = $dir . 'video.mp4';
		$poster_key    = get_companion_index_key( $dir . 'poster.jpg' );

		wp_update_attachment_metadata( $attachment_id, [
			'animated_video'        => 'video.mp4',
			'animated_video_poster' => 'poster.jpg',
		] );
		delete_post_meta( $attachment_id, get_companion_index_key( $video_path ) );
		delete_post_meta( $attachment_id, $poster_key );

		// Seed the cache state of a scan held by another request without depending on timing.
		$directory_key = get_companion_directory_cache_key( $dir );
		$scan_key      = 'companion-directory-scan-locked-test';
		wp_cache_set( $directory_key, 'locked-test', CACHE_GROUP );
		wp_cache_set( $scan_key, 1, CACHE_GROUP );
		try {
			$this->assertSame( $attachment_id, get_attachment_id_from_companion_path( $video_path ) );
			$this->assertFalse( metadata_exists( 'post', $attachment_id, $poster_key ) );
		} finally {
			wp_cache_delete( $scan_key, CACHE_GROUP );
			wp_cache_delete( $directory_key, CACHE_GROUP );
		}
	}

	public function test__companion_lookup__does_not_complete_an_invalidated_scan() {
		$dir           = 'directory-index-invalidated/';
		$attachment_id = $this->create_attachment( $dir . 'image.gif' );
		$path          = $dir . 'video.mp4';
		$directory_key = get_companion_directory_cache_key( $dir );
		$generation    = 'invalidated-test';
		$complete_key  = 'companion-directory-complete-' . $generation;

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video' => 'video.mp4' ] );
		delete_post_meta( $attachment_id, get_companion_index_key( $path ) );
		wp_cache_set( $directory_key, $generation, CACHE_GROUP );

		// Simulate a writer invalidating this generation while the directory query is in flight.
		$invalidate_scan = static function ( $query ) use ( $path ) {
			if ( str_starts_with( $query, 'SELECT DISTINCT attached.post_id' ) ) {
				invalidate_companion_directory_index( $path );
			}
			return $query;
		};

		add_filter( 'query', $invalidate_scan );
		try {
			$this->assertSame( $attachment_id, get_attachment_id_from_companion_path( $path ) );
			$this->assertFalse( wp_cache_get( $directory_key, CACHE_GROUP ) );
			$this->assertFalse( wp_cache_get( $complete_key, CACHE_GROUP ) );
		} finally {
			remove_filter( 'query', $invalidate_scan );
			wp_cache_delete( $directory_key, CACHE_GROUP );
			wp_cache_delete( $complete_key, CACHE_GROUP );
			wp_cache_delete( 'companion-directory-scan-' . $generation, CACHE_GROUP );
		}
	}

	public function test__companion_lookup__uses_path_fallback_after_directory_scan_fails() {
		global $wpdb;

		$dir           = 'directory-index-scan-error/';
		$attachment_id = $this->create_attachment( $dir . 'image.gif' );
		$path          = $dir . 'video.mp4';
		$directory_key = get_companion_directory_cache_key( $dir );
		$generation    = 'scan-error-test';
		$complete_key  = 'companion-directory-complete-' . $generation;

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video' => 'video.mp4' ] );
		delete_post_meta( $attachment_id, get_companion_index_key( $path ) );
		wp_cache_set( $directory_key, $generation, CACHE_GROUP );

		// Fail only the directory query; the per-path query still reads real metadata.
		$fail_scan = static function ( $query ) {
			if ( str_starts_with( $query, 'SELECT DISTINCT attached.post_id' ) ) {
				return 'SELECT vip_test_missing_directory_column';
			}
			return $query;
		};

		$suppress_errors = $wpdb->suppress_errors();
		add_filter( 'query', $fail_scan );
		try {
			$this->assertSame( $attachment_id, get_attachment_id_from_companion_path( $path ) );
			$this->assertFalse( wp_cache_get( $complete_key, CACHE_GROUP ) );
		} finally {
			remove_filter( 'query', $fail_scan );
			$wpdb->suppress_errors( $suppress_errors );
			wp_cache_delete( $directory_key, CACHE_GROUP );
			wp_cache_delete( $complete_key, CACHE_GROUP );
			wp_cache_delete( 'companion-directory-scan-' . $generation, CACHE_GROUP );
		}
	}

	public function test__attachment_path_lookup__exact_companion_precedes_case_variant_main_file() {
		$attachment_id = $this->create_attachment( '2021/01/case-animation.gif' );
		$variant_path  = '2021/01/Case-Poster.jpg';
		$variant_id    = $this->create_attachment( $variant_path );
		$path          = '2021/01/case-poster.jpg';

		wp_update_attachment_metadata( $attachment_id, [ 'animated_video_poster' => 'case-poster.jpg' ] );

		$this->assertSame( $attachment_id, get_attachment_id_from_image_path( $path ) );
		$this->assertSame( $attachment_id, get_attachment_id_from_file_path( $path ) );
		$this->assertSame( $variant_id, (int) get_attachment_id_from_image_path( $variant_path ) );
		$this->assertSame( $variant_id, (int) get_attachment_id_from_file_path( $variant_path ) );
	}

	public function test__check_file_visibility__derived_file_added_after_cached_lookup() {
		$file_path     = '2021/01/late-300x200.jpg';
		$attachment_id = $this->create_attachment( '2021/01/late.jpg', $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PUBLIC, check_file_visibility( false, $file_path ) );

		wp_update_attachment_metadata( $attachment_id, [
			'file'  => '2021/01/late.jpg',
			'sizes' => [ 'medium' => [ 'file' => 'late-300x200.jpg' ] ],
		] );

		$this->assertEquals( \Automattic\VIP\Files\Acl\FILE_IS_PRIVATE_AND_DENIED, check_file_visibility( false, $file_path ) );
	}

	/**
	 * Hook up the purge of restricted attachments' files on a site that restricts unpublished files, starting from
	 * an empty purge queue.
	 */
	private function hook_restricted_attachment_purges(): \WPCOM_VIP_Cache_Manager {
		Constant_Mocker::define( 'VIP_FILES_ACL_ENABLED', true );
		update_option( 'vip_files_acl_restrict_unpublished_enabled', 1 );
		\Automattic\VIP\Files\Acl\maybe_load_restrictions();

		$cache_manager = \WPCOM_VIP_Cache_Manager::instance();
		$cache_manager->clear_queued_purge_urls();

		return $cache_manager;
	}

	public function get_data__purge_restricted_attachment_files__attachment_added() {
		return [
			'to an unpublished post' => [ 'draft', true ],
			'to a published post'    => [ 'publish', false ],
		];
	}

	/**
	 * A new attachment's file is purged when it's restricted from the start.
	 *
	 * @dataProvider get_data__purge_restricted_attachment_files__attachment_added
	 */
	public function test__purge_restricted_attachment_files__attachment_added( $post_status, $expected_purge ) {
		$cache_manager = $this->hook_restricted_attachment_purges();

		$attachment_id = $this->create_attachment( '2021/01/added.jpg', $this->factory()->post->create( [ 'post_status' => $post_status ] ) );

		$this->assertSame( $expected_purge, in_array( wp_get_attachment_url( $attachment_id ), $cache_manager->get_queued_purge_urls(), true ) );
	}

	public function get_data__purge_restricted_attachment_files__attachment_attached() {
		return [
			// Inserting an unattached file into a post in the classic editor.
			'through wp_update_post()'  => [
				fn( $attachment_id, $post_id ) => wp_update_post( [
					'ID'          => $attachment_id,
					'post_parent' => $post_id,
				] ),
			],
			// The Media Library's attach action updates the database directly.
			'through the Media Library' => [
				function ( $attachment_id, $post_id ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- As wp_media_attach_action() does.
					$wpdb->update( $wpdb->posts, [ 'post_parent' => $post_id ], [ 'ID' => $attachment_id ] );
					clean_attachment_cache( $attachment_id );
				},
			],
		];
	}

	/**
	 * All of an attachment's files are purged when it's attached to an unpublished post, its derived files last.
	 *
	 * @dataProvider get_data__purge_restricted_attachment_files__attachment_attached
	 */
	public function test__purge_restricted_attachment_files__attachment_attached( callable $attach ) {
		$attachment_id = $this->create_edited_attachment( 0 );
		$cache_manager = $this->hook_restricted_attachment_purges();

		$attach( $attachment_id, $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );

		$file_urls = get_attachment_file_urls( $attachment_id );
		$this->assertCount( 4, $file_urls );
		$this->assertSame( [ $file_urls[0] ], array_values( array_unique( $cache_manager->get_queued_purge_urls() ) ) );

		// The cache manager fires this as it's about to send its purges.
		do_action( 'wpcom_vip_cache_pre_execute_purges', $cache_manager->get_queued_purge_urls() );

		$this->assertSame( $file_urls, array_values( array_unique( $cache_manager->get_queued_purge_urls() ) ) );
	}

	/**
	 * Files a restricted attachment starts listing after it's added, like its original, are purged too.
	 */
	public function test__purge_restricted_attachment_files__file_listed_later() {
		$attachment_id = $this->create_attachment( '2021/01/listed-later-rotated.jpg', $this->factory()->post->create( [ 'post_status' => 'draft' ] ) );
		$cache_manager = $this->hook_restricted_attachment_purges();

		wp_update_attachment_metadata( $attachment_id, [ 'original_image' => 'listed-later.jpg' ] );
		do_action( 'wpcom_vip_cache_pre_execute_purges', $cache_manager->get_queued_purge_urls() );

		$this->assertContains( trailingslashit( dirname( wp_get_attachment_url( $attachment_id ) ) ) . 'listed-later.jpg', $cache_manager->get_queued_purge_urls() );
	}

	public function test__purge_restricted_attachment_files__companions_listed_later() {
		$parent_id     = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment_id = $this->create_attachment( '2021/01/purge-companions.gif', $parent_id );
		$cache_manager = $this->hook_restricted_attachment_purges();

		wp_update_attachment_metadata( $attachment_id, [
			'source_image'          => 'purge-source.heic',
			'animated_video'        => 'purge-video.mp4',
			'animated_video_poster' => 'purge-poster.jpg',
		] );
		do_action( 'wpcom_vip_cache_pre_execute_purges', $cache_manager->get_queued_purge_urls() );

		$upload_url = trailingslashit( dirname( wp_get_attachment_url( $attachment_id ) ) );
		$purge_urls = $cache_manager->get_queued_purge_urls();
		$this->assertContains( $upload_url . 'purge-source.heic', $purge_urls );
		$this->assertContains( $upload_url . 'purge-video.mp4', $purge_urls );
		$this->assertContains( $upload_url . 'purge-poster.jpg', $purge_urls );
	}
}

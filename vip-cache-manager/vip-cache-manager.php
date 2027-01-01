<?php
/*
Plugin name: Cache Manager
Description: Purge a specific URL from the VIP Platform page cache
Author: Automattic
Author URI: http://automattic.com/
Version: 1.1
License: GPL version 2 or later - http://www.gnu.org/licenses/old-licenses/gpl-2.0.html
*/

// We have to use cURL for parallel requests, disabling cURL-related check
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_error
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_getinfo
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_init
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_close
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_select
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_exec
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_info_read
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_close

require_once __DIR__ . '/api.php';

class WPCOM_VIP_Cache_Manager {
	const MAX_PURGE_URLS         = 100;
	const MAX_PURGE_BATCH_URLS   = 4000;
	const MAX_BAN_URLS           = 10;
	const CACHE_PURGE_BATCH_SIZE = 2000;
	const SPECIAL_PURGE_PATHS    = [
		'origin'        => '/.vip/purge-all-origin',
		'uploads'       => '/.vip/purge-all-uploads',
		'static'        => '/.vip/purge-all-static-assets',
		'private_files' => '/.vip/purge-all-private-files',
	];

	// Post statuses that `queue_post_purge()` purges whenever a post's cache is cleaned.
	const PURGEABLE_POST_STATUSES = [ 'publish', 'inherit', 'trash' ];

	private $ban_urls          = array();
	private $purge_urls        = array();
	private $site_cache_purged = false;
	private $old_permalinks    = array();

	public static function instance() {
		static $instance = false;
		if ( ! $instance ) {
			$instance = new WPCOM_VIP_Cache_Manager();
		}
		return $instance;
	}

	public function __construct() {
		add_action( 'init', array( $this, 'init' ) );
	}

	public function init() {
		// Cache purging disabled, bail
		if ( defined( 'VIP_GO_DISABLE_CACHE_PURGING' ) && true === VIP_GO_DISABLE_CACHE_PURGING ) {
			return;
		}

		add_action( 'clean_post_cache', array( $this, 'queue_post_purge' ) );
		add_action( 'clean_term_cache', array( $this, 'queue_terms_purges' ), 10, 2 );
		// Fires before a term is updated, so a new slug doesn't leave the old URLs cached.
		add_action( 'edit_terms', array( $this, 'queue_terms_purges' ), 10, 2 );
		add_action( 'switch_theme', array( $this, 'purge_site_cache' ) );
		add_action( 'pre_post_update', array( $this, 'remember_old_permalink' ) );
		add_action( 'post_updated', array( $this, 'queue_old_permalink_purge' ) );
		add_action( 'transition_post_status', array( $this, 'queue_unpublished_post_purge' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'queue_deleted_post_purge' ), 10, 2 );

		add_action( 'admin_menu', array( $this, 'vip_purge_cache_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_dashboard_widget_assets' ) );

		// After other shutdown callbacks, which can still queue purges (e.g. deferred term counts),
		// but before the ones at PHP_INT_MAX that finish the response early.
		add_action( 'shutdown', array( $this, 'execute_purges' ), PHP_INT_MAX - 2 );
		add_action( 'admin_bar_menu', [ $this, 'admin_bar_callback' ], 100, 1 );
		add_action( 'wp_enqueue_scripts', [ $this, 'button_enqueue_scripts' ] );
		add_action( 'wp_ajax_vip_purge_page_cache', [ $this, 'ajax_vip_purge_page_cache' ] );
		add_action( 'wp_ajax_vip_cache_manager_dashboard_purge', array( $this, 'ajax_dashboard_widget_purge' ) );
	}

	public function get_queued_purge_urls() {
		return $this->purge_urls;
	}

	public function clear_queued_purge_urls() {
		$this->purge_urls = [];
	}

	/**
	 * Display a button to purge the cache for the specific URL and its assets
	 *
	 * @return void
	 */
	public function admin_bar_callback( WP_Admin_Bar $admin_bar ) {
		if ( ! is_admin() && $this->current_user_can_purge_cache( 'url' ) ) {
			$admin_bar->add_menu(
				[
					'id'     => 'vip-purge-page',
					'parent' => null,
					'group'  => null,
					'title'  => 'Purge Page Cache',
					'href'   => '#',
					'meta'   => [
						'title' => 'Purge page cache for this page and its assets',
					],
				]
			);
		}
	}

	/**
	 * Enqueue the button for users who have the needed caps.
	 *
	 * @return void
	 */
	public function button_enqueue_scripts() {
		if ( $this->current_user_can_purge_cache( 'url' ) ) {
			wp_enqueue_script( 'purge-page-cache-btn', plugins_url( '/js/admin-bar.js', __FILE__ ), [], '1.4', true );
			wp_localize_script( 'purge-page-cache-btn', 'VIPPagePurge', [
				'nonce'   => wp_create_nonce( 'purge-page' ),
				'ajaxurl' => add_query_arg( [ 'action' => 'vip_purge_page_cache' ], admin_url( 'admin-ajax.php' ) ),
				'maxUrls' => $this->get_max_purge_urls(),
			] );
		}
	}

	private function run_purge_action( string $action, array $context = array() ): array {
		$actions = $this->get_manual_purge_actions_config();

		if ( ! isset( $actions[ $action ] ) ) {
			return array(
				'success' => false,
				'message' => __( 'Unknown purge action.', 'vip-cache-manager' ),
				'stat'    => 'dashboard-unknown',
			);
		}

		$callback = array( $this, $actions[ $action ]['callback'] );
		$result   = null;
		$success  = true;
		$message  = '';

		if ( isset( $context['url'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Set internally for callback consumption.
			$_REQUEST['vip_cache_manager_url'] = $context['url'];
		}

		if ( is_callable( $callback ) ) {
			$result = call_user_func( $callback );
		}

		if ( is_wp_error( $result ) ) {
			$success = false;
			$message = $result->get_error_message();
		} elseif ( false === $result ) {
			$success = false;
		}

		if ( $success && empty( $message ) ) {
			$message = $actions[ $action ]['message'];
		} elseif ( ! $success && empty( $message ) ) {
			$message = __( 'Unable to queue cache purge.', 'vip-cache-manager' );
		}

		$pixel_data = array(
			'vip-cache-action'           => $actions[ $action ]['stat'],
			'vip-cache-url-purge-status' => $success ? 'success' : 'error',
		);

		if ( defined( 'VIP_GO_APP_ID' ) ) {
			$pixel_data['vip-cache-url-purge-by-site'] = VIP_GO_APP_ID;
		}

		\Automattic\VIP\Stats\send_pixel( $pixel_data );

		return array(
			'success' => $success,
			'message' => $message,
			'stat'    => $actions[ $action ]['stat'],
		);
	}

	private function get_manual_purge_actions_config(): array {
		return [
			'site'    => [
				'label'       => __( 'Purge the cache for the entire site', 'vip-cache-manager' ),
				'description' => __( 'Purge all WordPress responses from origin, deployed static asset files, site files uploaded to the VIP File System, and private file visibility metadata.', 'vip-cache-manager' ),
				'callback'    => 'purge_site_cache',
				'message'     => __( 'Purge queued for entire site.', 'vip-cache-manager' ),
				'host_wide'   => '/' === trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ),
				'stat'        => 'dashboard-site-purge',
			],
			'url'     => [
				'type'        => 'url',
				'label'       => __( 'Purge a specific URL', 'vip-cache-manager' ),
				'description' => __( 'Enter the full URL (including scheme) to purge a single page without affecting other cache content.', 'vip-cache-manager' ),
				'placeholder' => home_url( '/' ),
				'button'      => __( 'Purge URL', 'vip-cache-manager' ),
				'callback'    => 'purge_single_url',
				'message'     => __( 'Purge queued for URL.', 'vip-cache-manager' ),
				'stat'        => 'dashboard-url-purge',
			],
			'origin'  => [
				'label'       => __( 'Purge WordPress responses from origin', 'vip-cache-manager' ),
				'description' => __( 'Purge the site\'s cached WordPress responses without affecting other cached files such as uploads or deployed static asset files.', 'vip-cache-manager' ),
				'callback'    => 'purge_origin_cache',
				'message'     => __( 'Purge queued for origin responses.', 'vip-cache-manager' ),
				'host_wide'   => true,
				'stat'        => 'dashboard-origin-purge',
			],
			'uploads' => [
				'label'       => __( 'Purge uploaded files for the entire host', 'vip-cache-manager' ),
				'description' => __( 'Purge all cached VIP File System uploads on this host, including uploads from other sites that share the host.', 'vip-cache-manager' ),
				'callback'    => 'purge_uploads_cache',
				'message'     => __( 'Purge queued for uploaded files.', 'vip-cache-manager' ),
				'host_wide'   => true,
				'stat'        => 'dashboard-uploads-purge',
			],
			'static'  => [
				'label'       => __( 'Purge deployed static asset files', 'vip-cache-manager' ),
				'description' => __( 'Purge all cached static asset files such as CSS, JS, and images that were deployed as part of WordPress Core or the site\'s theme or plugins.', 'vip-cache-manager' ),
				'callback'    => 'purge_static_files_cache',
				'message'     => __( 'Purge queued for static asset files.', 'vip-cache-manager' ),
				'host_wide'   => true,
				'stat'        => 'dashboard-static-purge',
			],
			'private' => [
				'label'       => __( 'Purge files that are protected by Access-Controlled Files', 'vip-cache-manager' ),
				'description' => __( 'Purge the cache to reset the availability of files that are protected by Access-Controlled Files.', 'vip-cache-manager' ),
				'callback'    => 'purge_private_files_cache',
				'message'     => __( 'Purge queued for Access-controlled files.', 'vip-cache-manager' ),
				'host_wide'   => true,
				'stat'        => 'dashboard-private-files-purge',
			],
		];
	}

	private function get_permitted_manual_purge_actions(): array {
		return array_filter( $this->get_manual_purge_actions_config(), [ $this, 'has_manual_purge_permission' ], ARRAY_FILTER_USE_KEY );
	}

	private function filter_manual_purge_actions_by_scope( array $actions ): array {
		$scoped_actions = array_filter( $actions, [ $this, 'needs_purge_scope_check' ], ARRAY_FILTER_USE_KEY );
		if ( ! $scoped_actions ) {
			return $actions;
		}

		$check_site_prefix = isset( $scoped_actions['site'] ) && empty( $scoped_actions['site']['host_wide'] );
		$conflicts         = $this->get_purge_scope_conflicts( $check_site_prefix );
		foreach ( $scoped_actions as $scope => $config ) {
			$key = empty( $config['host_wide'] ) ? 'site' : 'host';
			if ( $conflicts[ $key ] ) {
				unset( $actions[ $scope ] );
			}
		}

		return $actions;
	}


	/**
	 * AJAX callback that performs basic security checks and payload validation and queues urls for the purge.
	 *
	 * @return void
	 */
	public function ajax_vip_purge_page_cache() {
		// phpcs:disable WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsRemoteFile -- OK to read php://input
		$req = json_decode( file_get_contents( 'php://input' ) );

		if ( json_last_error() ) {
			\Automattic\VIP\Stats\send_pixel( [
				'vip-cache-url-purge-status' => 'bad-payload',
			] );
			wp_send_json_error( [ 'error' => 'Malformed payload' ], 400 );
		}

		if ( ! $this->current_user_can_purge_cache( 'url' ) ) {
			\Automattic\VIP\Stats\send_pixel( [
				'vip-cache-url-purge-status' => 'deny-permissions',
			] );

			wp_send_json_error( [ 'error' => 'Unauthorized' ], 403 );
		}

		if ( ! ( isset( $req->nonce ) && wp_verify_nonce( $req->nonce, 'purge-page' ) ) ) {
			\Automattic\VIP\Stats\send_pixel( [
				'vip-cache-url-purge-status' => 'deny-nonce',
			] );

			wp_send_json_error( [ 'error' => 'Unauthorized' ], 403 );
		}

		$urls = isset( $req->urls ) && is_array( $req->urls ) ? $req->urls : [];
		if ( count( $urls ) > $this->get_max_purge_urls() ) {
			\Automattic\VIP\Stats\send_pixel( [
				'vip-cache-url-purge-status' => 'deny-too-many-urls',
			] );
			wp_send_json_error( [ 'error' => 'Too many URLs' ], 400 );
		}

		$urls = $this->filter_user_purgeable_urls( $urls );

		if ( empty( $urls ) ) {
			\Automattic\VIP\Stats\send_pixel( [
				'vip-cache-url-purge-status' => 'deny-no-urls',
			] );

			wp_send_json_error( [ 'error' => 'No URLs' ], 400 );
		}

		$page_purged  = false;
		$queued_count = 0;
		foreach ( $urls as $index => $url_to_purge ) {
			if ( ! $this->queue_purge_url( $url_to_purge ) ) {
				continue;
			}

			++$queued_count;
			if ( 0 === $index ) {
				$page_purged = true;
			}
		}

		$pixel_data = [
			'vip-cache-action'           => 'user-url-purge',
			'vip-cache-url-purge-status' => 'success',
		];
		if ( defined( 'VIP_GO_APP_ID' ) ) {
			$pixel_data['vip-cache-url-purge-by-site'] = VIP_GO_APP_ID;
		}
		\Automattic\VIP\Stats\send_pixel( $pixel_data );

		// Optimistically tell that the operation is successful and bail.
		wp_send_json_success(
			[
				'result'      => sprintf( '✅ %d URLS purged', $queued_count ),
				'page_purged' => $page_purged,
			]
		);
	}

	public function vip_purge_cache_page() {
		// Menu registration must not enumerate sites on unrelated admin pages.
		if ( empty( $this->get_permitted_manual_purge_actions() ) ) {
			return;
		}
		add_submenu_page(
			'vip-dashboard',
			__( 'Purge the VIP Platform page cache', 'textdomain' ),
			__( 'Purge Page Cache', 'textdomain' ),
			'manage_options',
			'vip-purge-cache',
			array( $this, 'render_dashboard_widget' )
		);
	}

	public function render_dashboard_widget() {
		$permitted_actions = $this->get_permitted_manual_purge_actions();
		$actions           = $this->filter_manual_purge_actions_by_scope( $permitted_actions );

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Purge Page Cache', 'vip-cache-manager' ) . '</h1>';

		if ( empty( $actions ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to manage the page cache.', 'vip-cache-manager' ) . '</p>';
		} else {
			$this->render_dashboard_widget_form( $actions, $actions !== $permitted_actions );
		}

		echo '</div>';
	}

	private function render_dashboard_widget_form( array $actions, bool $scope_is_restricted ) {
		if ( empty( $actions ) ) {
			return;
		}

		printf(
			'<form id="vip-cache-manager-dashboard-form" class="vip-cache-manager-dashboard-form" action="%s" method="post">',
			esc_url( admin_url( 'admin-ajax.php' ) )
		);

		printf(
			'<input type="hidden" name="nonce" value="%s" />',
			esc_attr( wp_create_nonce( 'vip_cache_manager_dashboard_purge' ) )
		);

		echo '<p><strong><label for="vip-cache-manager-dashboard-action">' . esc_html__( 'Purge action', 'vip-cache-manager' ) . '</label></strong></p>';
		echo '<p><select id="vip-cache-manager-dashboard-action" name="purge_action" class="widefat">';

		foreach ( $actions as $key => $config ) {
			printf(
				'<option value="%s" data-label="%s" data-description="%s">%s</option>',
				esc_attr( $key ),
				esc_attr( $config['label'] ?? '' ),
				esc_attr( $config['description'] ?? '' ),
				esc_html( $config['label'] )
			);
		}

		echo '</select></p>';

		$url_placeholder = isset( $actions['url']['placeholder'] ) ? $actions['url']['placeholder'] : home_url( '/' );

		echo '<div id="vip-cache-manager-dashboard-url-wrap">';
		printf(
			'<p><input type="url" id="vip-cache-manager-dashboard-url" name="url" class="large-text" placeholder="%s" /></p>',
			esc_attr( $url_placeholder )
		);
		echo '</div>';

		echo '<p id="vip-cache-manager-dashboard-description" class="description"></p>';

		if ( $scope_is_restricted ) {
			echo '<p class="description">' . esc_html__( 'Some purge actions are unavailable because their scope could include another site. Ask a network administrator to run those purges.', 'vip-cache-manager' ) . '</p>';
		}

		printf(
			'<p><button type="submit" class="button button-primary">%s</button></p>',
			esc_html__( 'Purge Page Cache', 'vip-cache-manager' )
		);

		echo '<p class="vip-cache-manager-dashboard-result" aria-live="polite"></p>';
		echo '</form>';

		echo '<p>Read more about <a href="https://docs.wpvip.com/caching/page-cache/purging/" target="_blank">WordPress VIP cache architecture<span class="dashicons dashicons-external" style="text-decoration: none;"></span></a> in our documentation.</p>';
	}


	public function enqueue_dashboard_widget_assets( $hook_suffix ) {
		if ( 'vip_page_vip-purge-cache' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script(
			'vip-cache-manager-dashboard-widget',
			plugins_url( '/js/dashboard-widget.js', __FILE__ ),
			array( 'wp-components', 'wp-element' ),
			'1.1',
			true
		);
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'vip-cache-manager-dashboard-widget-style',
			plugins_url( '/css/dashboard-widget.css', __FILE__ ),
			array( 'wp-components' ),
			'1.0'
		);

		wp_localize_script(
			'vip-cache-manager-dashboard-widget',
			'VIPCacheManagerDashboard',
			array(
				'ajaxurl'                     => admin_url( 'admin-ajax.php' ),
				'action'                      => 'vip_cache_manager_dashboard_purge',
				'urlKey'                      => 'url',
				'siteUrl'                     => home_url( '/' ),
				'confirmationTitle'           => __( 'Confirm cache purge', 'vip-cache-manager' ),
				'confirmationPrompt'          => __( 'Type the current site URL to confirm this cache purge action.', 'vip-cache-manager' ),
				'confirmationInputLabel'      => __( 'Site URL', 'vip-cache-manager' ),
				'confirmationMismatchMessage' => __( 'The entered URL does not match this site URL.', 'vip-cache-manager' ),
				'confirmationCancelLabel'     => __( 'Cancel', 'vip-cache-manager' ),
				'confirmationSubmitLabel'     => __( 'Confirm purge', 'vip-cache-manager' ),
			)
		);
	}

	public function ajax_dashboard_widget_purge() {
		// phpcs:disable WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsRemoteFile -- OK to read php://input
		$req = json_decode( file_get_contents( 'php://input' ) );

		if ( json_last_error() ) {
			wp_send_json_error( array( 'message' => __( 'Malformed payload.', 'vip-cache-manager' ) ), 400 );
		}

		$action = isset( $req->purge_action ) ? sanitize_key( $req->purge_action ) : '';

		if ( ! ( isset( $req->nonce ) && wp_verify_nonce( $req->nonce, 'vip_cache_manager_dashboard_purge' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'vip-cache-manager' ) ), 403 );
		}

		$url = isset( $req->url ) ? esc_url_raw( $req->url ) : '';

		$actions = $this->get_manual_purge_actions_config();
		if ( ! isset( $actions[ $action ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown purge action.', 'vip-cache-manager' ) ), 400 );
		}

		if ( ! $this->current_user_can_purge_cache( $action ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'vip-cache-manager' ) ), 403 );
		}

		$context = array();
		if ( isset( $actions[ $action ]['type'] ) && 'url' === $actions[ $action ]['type'] ) {
			if ( empty( $url ) ) {
				wp_send_json_error( array( 'message' => __( 'Enter a URL to purge.', 'vip-cache-manager' ) ), 400 );
			}
			$context['url'] = $url;
		}

		$result = $this->run_purge_action( $action, $context );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ), 400 );
	}

	public function curl_multi( $requests ) {
		$curl_multi = curl_multi_init();

		if ( $this->is_batch_mangle_mode() ) {
			$this->add_batch_mangle_handles( $curl_multi, $requests );
			$this->run_curl_multi( $curl_multi );
			return;
		}

		if ( $this->is_edge_api_mode() ) {
			$this->add_edge_api_handles( $curl_multi, $requests );
			$this->run_curl_multi( $curl_multi );
			return;
		}

		if ( $this->is_mangle_mode() ) {
			$this->add_mangle_handles( $curl_multi, $requests );
			$this->run_curl_multi( $curl_multi );
			return;
		}

		curl_multi_close( $curl_multi );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		trigger_error( 'vip-cache-manager: Unsupported PURGE_SERVER_TYPE configuration.' );
	}

	private function is_batch_mangle_mode(): bool {
		return $this->is_mangle_mode() && defined( 'PURGE_BATCH_SERVER_URL' );
	}

	private function is_edge_api_mode(): bool {
		return defined( 'EDGE_CACHE_PURGE_CLIENT_TOKEN' ) && defined( 'PURGE_SERVER_TYPE' ) && 'edge-api' === PURGE_SERVER_TYPE;
	}

	private function is_mangle_mode(): bool {
		return defined( 'PURGE_SERVER_TYPE' ) && 'mangle' === PURGE_SERVER_TYPE;
	}

	private function add_batch_mangle_handles( $curl_multi, $requests ): void {
		$req_chunks = array_chunk( $requests, self::CACHE_PURGE_BATCH_SIZE, true );

		foreach ( $req_chunks as $req_chunk ) {
			$req_array = array();
			foreach ( $req_chunk as $req ) {
				$req_array[] = array(
					'group' => 'vip-go',
					'scope' => 'global',
					'type'  => $req['method'],
					'uri'   => $req['host'] . $req['uri'],
				);
			}

			$data = wp_json_encode( $req_array );
			$curl = curl_init( constant( 'PURGE_BATCH_SERVER_URL' ) );

			curl_setopt( $curl, CURLOPT_HEADER, false );
			curl_setopt( $curl, CURLOPT_RETURNTRANSFER, true );
			curl_setopt( $curl, CURLOPT_TIMEOUT, 5 );
			curl_setopt( $curl, CURLOPT_POST, true );

			if ( 500 < strlen( $data ) ) {
				$compressed_data = gzencode( $data );
				curl_setopt( $curl, CURLOPT_HTTPHEADER, array( 'Content-Type: application/json', 'Content-Encoding: gzip' ) );
				curl_setopt( $curl, CURLOPT_POSTFIELDS, $compressed_data );
			} else {
				curl_setopt( $curl, CURLOPT_HTTPHEADER, array( 'Content-Type: application/json' ) );
				curl_setopt( $curl, CURLOPT_POSTFIELDS, $data );
			}

			curl_multi_add_handle( $curl_multi, $curl );
		}
	}

	private function add_edge_api_handles( $curl_multi, $requests ): void {
		$requests_by_host = array();
		foreach ( $requests as $req ) {
			$host = $req['host'];
			if ( ! isset( $requests_by_host[ $host ] ) ) {
				$requests_by_host[ $host ] = array();
			}
			$requests_by_host[ $host ][] = $req;
		}

		foreach ( $requests_by_host as $host => $host_requests ) {
			$req_chunks = array_chunk( $host_requests, self::CACHE_PURGE_BATCH_SIZE, true );
			foreach ( $req_chunks as $req_chunk ) {
				$req_array = array();
				foreach ( $req_chunk as $req ) {
					$req_array[] = array(
						'group' => 'vip-go',
						'scope' => 'global',
						'type'  => $req['method'],
						'uri'   => $req['uri'],
					);
				}

				$data = wp_json_encode( $req_array );
				$curl = curl_init( 'https://go-vip.net/.vip/edge-cache-purge' );

				curl_setopt( $curl, CURLOPT_HEADER, false );
				curl_setopt( $curl, CURLOPT_RETURNTRANSFER, true );
				curl_setopt( $curl, CURLOPT_TIMEOUT, 5 );
				curl_setopt( $curl, CURLOPT_POST, true );

				$headers = [
					sprintf( 'Host: %s', $host ),
					'Content-Type: application/json',
					sprintf( 'Authorization: bearer %s', EDGE_CACHE_PURGE_CLIENT_TOKEN ),
				];

				if ( 500 < strlen( $data ) ) {
					$compressed_data = gzencode( $data );
					$headers[]       = 'Content-Encoding: gzip';
					curl_setopt( $curl, CURLOPT_POSTFIELDS, $compressed_data );
				} else {
					curl_setopt( $curl, CURLOPT_POSTFIELDS, $data );
				}

				curl_setopt( $curl, CURLOPT_HTTPHEADER, $headers );
				curl_multi_add_handle( $curl_multi, $curl );
			}
		}
	}

	private function add_mangle_handles( $curl_multi, $requests ): void {
		foreach ( $requests as $req ) {
			$data = array(
				'group' => 'vip-go',
				'scope' => 'global',
				'type'  => $req['method'],
				'uri'   => $req['host'] . $req['uri'],
				'cb'    => 'nil',
			);
			$json = wp_json_encode( $data );
			$curl = curl_init();
			curl_setopt( $curl, CURLOPT_URL, constant( 'PURGE_SERVER_URL' ) );
			curl_setopt( $curl, CURLOPT_POST, true );
			curl_setopt( $curl, CURLOPT_POSTFIELDS, $json );
			curl_setopt( $curl, CURLOPT_HTTPHEADER, array(
				'Content-Type: application/json',
				'Content-Length: ' . strlen( $json ),
			) );
			curl_setopt( $curl, CURLOPT_TIMEOUT, 5 );
			curl_setopt( $curl, CURLOPT_RETURNTRANSFER, true );
			curl_multi_add_handle( $curl_multi, $curl );
		}
	}

	private function run_curl_multi( $curl_multi ): void {
		$running = true;

		while ( $running ) {
			do {
				$result = curl_multi_exec( $curl_multi, $running );
			} while ( CURLM_CALL_MULTI_PERFORM === $result );

			if ( CURLM_OK !== $result ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				trigger_error( 'curl_multi_exec() returned something different than CURLM_OK' );
			}

			curl_multi_select( $curl_multi, 0.2 );
		}

		// phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- assignment is OK here
		while ( $completed = curl_multi_info_read( $curl_multi ) ) {
			$info = curl_getinfo( $completed['handle'] );

			if ( ! $info['http_code'] && curl_error( $completed['handle'] ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped
				trigger_error( 'Error on: ' . $info['url'] . ' error: ' . curl_error( $completed['handle'] ) );
			}

			if ( '200' != $info['http_code'] ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped
				trigger_error( 'Request to ' . $info['url'] . ' returned HTTP code ' . $info['http_code'] );
			}

			curl_multi_remove_handle( $curl_multi, $completed['handle'] );
		}

		curl_multi_close( $curl_multi );
	}

	/**
	 * Instead of using this method directly, please use the API
	 * functions provided; see `api.php`.
	 *
	 * @access private Please do not use this method directly
	 * @param string $url A URL to PURGE
	 * @param string $method
	 *
	 * @return array
	 */
	public function build_purge_request( $url, $method ) {
		$requests = array();

		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['host'] ) ) {
			return $requests;
		}

		if ( 'BAN' === $method ) {
			$path = isset( $parsed['path'] ) ? $parsed['path'] : '/';
			$uri  = $path;
			if ( isset( $parsed['query'] ) ) {
				$uri .= '?' . $parsed['query'];
			}
		} else {
			$uri = '/';
			if ( isset( $parsed['path'] ) ) {
				$uri = $parsed['path'];
			}
			if ( isset( $parsed['query'] ) ) {
				$uri .= $parsed['query'];
			}
		}

		$requests[] = array(
			'host'   => $parsed['host'],
			'uri'    => $uri,
			'method' => $method,
		);

		return $requests;
	}

	public function execute_purges() {

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$this->ban_urls   = array_unique( $this->ban_urls );
		$this->purge_urls = array_unique( $this->purge_urls );

		if ( empty( $this->ban_urls ) && empty( $this->purge_urls ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		/**
		 * Before PURGE URLs are assembled for execution.
		 *
		 * @param array $this->purge_urls {
		 *     An array of URLs to be PURGEd
		 * }
		 */
		do_action( 'wpcom_vip_cache_pre_execute_purges', $this->purge_urls );

		/**
		 * Before BAN requests are assembled for execution.
		 *
		 * @param array $this->ban_urls {
		 *     An array of BAN requests
		 * }
		 */
		do_action( 'wpcom_vip_cache_pre_execute_bans', $this->ban_urls );

		$num_ban_urls   = count( $this->ban_urls );
		$num_purge_urls = count( $this->purge_urls );
		if ( $num_ban_urls > self::MAX_BAN_URLS ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			trigger_error( sprintf( 'vip-cache-manager: Trying to BAN too many URLs (total count %s); limiting count to %d', number_format( $num_ban_urls ), (int) self::MAX_BAN_URLS ), E_USER_WARNING );
			array_splice( $this->ban_urls, self::MAX_BAN_URLS );
		}

		$max_purge_urls = $this->get_max_purge_urls();
		if ( $num_purge_urls > $max_purge_urls ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			trigger_error( sprintf( 'vip-cache-manager: Trying to PURGE too many URLs (total count %s); limiting count to %s', number_format( $num_purge_urls ), number_format( $max_purge_urls ) ), E_USER_WARNING );
			array_splice( $this->purge_urls, $max_purge_urls );
		}

		$requests = array();
		foreach ( (array) $this->ban_urls as $url ) {
			$requests = array_merge( $requests, $this->build_purge_request( $url, 'BAN' ) );
		}

		foreach ( (array) $this->purge_urls as $url ) {
			$requests = array_merge( $requests, $this->build_purge_request( $url, 'PURGE' ) );
		}

		$this->ban_urls   = [];
		$this->purge_urls = [];

		if ( empty( $requests ) ) {
			return;
		}

		$this->curl_multi( $requests );
	}

	public function purge_site_cache(): bool {
		if ( $this->site_cache_purged ) {
			return false;
		}

		$this->ban_urls[]        = trailingslashit( home_url() );
		$this->site_cache_purged = true;

		return true;
	}

	/**
	 * Queue a purge for cached origin responses only.
	 */
	public function purge_origin_cache(): bool {
		return $this->queue_special_purge_url( self::SPECIAL_PURGE_PATHS['origin'] );
	}

	/**
	 * Queue a purge for cached uploads only.
	 */
	public function purge_uploads_cache(): bool {
		return $this->queue_special_purge_url( self::SPECIAL_PURGE_PATHS['uploads'] );
	}

	/**
	 * Queue a purge for cached static assets only.
	 */
	public function purge_static_files_cache(): bool {
		return $this->queue_special_purge_url( self::SPECIAL_PURGE_PATHS['static'] );
	}

	/**
	 * Queue a purge for cached private file visibility metadata.
	 */
	public function purge_private_files_cache(): bool {
		return $this->queue_special_purge_url( self::SPECIAL_PURGE_PATHS['private_files'] );
	}

	private function queue_special_purge_url( string $path ): bool {
		// The edge only matches these paths at the root of the host, so leave out any subdirectory in home_url().
		$home = wp_parse_url( home_url() );

		return $this->queue_purge_url( $home['scheme'] . '://' . $home['host'] . $path );
	}

	/**
	 * Queue a purge of a post's URLs.
	 *
	 * @param int|WP_Post $post_id       Post ID or object.
	 * @param bool        $was_published Whether the post just left the published state, so it's
	 *                                   purged even though its new status isn't purgeable.
	 * @return bool True if the post's URLs were queued.
	 */
	public function queue_post_purge( $post_id, $was_published = false ) {
		if ( $this->site_cache_purged ) {
			return false;
		}

		if ( defined( 'WP_IMPORTING' ) && true === WP_IMPORTING ) {
			return false;
		}

		$post = get_post( $post_id );
		if ( empty( $post ) ||
			'revision' === $post->post_type ||
			( ! $was_published && ! in_array( get_post_status( $post_id ), self::PURGEABLE_POST_STATUSES, true ) ) ) {
			return false;
		}

		// Callers can pass a post object, but the functions and filters below take the ID.
		$post_id = $post->ID;

		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}

		// Skip purge if it is a new attachment
		if ( 'attachment' === $post->post_type && $post->post_date === $post->post_modified ) {
			return false;
		}

		$post_purge_urls   = array();
		$post_purge_urls[] = get_permalink( $post_id );
		$post_purge_urls[] = home_url( '/' );

		// Don't just purge the attachment page, but also include the file itself
		if ( 'attachment' === $post->post_type ) {
			$this->purge_urls[] = wp_get_attachment_url( $post_id );
		}

		$taxonomies = get_object_taxonomies( $post, 'object' );

		foreach ( $taxonomies as $taxonomy ) {
			if ( true !== $taxonomy->public ) {
				continue;
			}
			$taxonomy_name = $taxonomy->name;
			$terms         = get_the_terms( $post_id, $taxonomy_name );
			if ( false === $terms ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$post_purge_urls = array_merge( $post_purge_urls, $this->get_purge_urls_for_term( $term ) );
			}
		}

		if ( 'post' === get_post_type( $post ) ) {
			$page_for_posts = get_option( 'page_for_posts' );
			if ( $page_for_posts ) {
				$post_purge_urls = array_merge( $post_purge_urls, [ get_permalink( $page_for_posts ) ] );
			}
		}

		// Purge the standard site feeds
		// @TODO Do we need to PURGE the comment feeds if the post_status is publish?
		$site_feeds      = array(
			get_bloginfo( 'rdf_url' ),
			get_bloginfo( 'rss_url' ),
			get_bloginfo( 'rss2_url' ),
			get_bloginfo( 'atom_url' ),
			get_bloginfo( 'comments_atom_url' ),
			get_bloginfo( 'comments_rss2_url' ),
			get_post_comments_feed_link( $post_id ),
		);
		$post_purge_urls = array_merge( $post_purge_urls, $site_feeds );

		/**
		 * Allows adding URLs to be PURGEd from cache when a given post ID is PURGEd
		 *
		 * Developers can hook this filter and check the post being purged in order
		 * to also purge related URLs, e.g. feeds.
		 *
		 * Related category archives, tag archives, generic feeds, etc, are already
		 * included to be purged (see code above).
		 *
		 * PLEASE NOTE: Your site benefits from the performance that our HTTP
		 * Reverse Proxy Caching provides, and purging URLs from that cache
		 * should be done cautiously. VIP may push back on use of this filter
		 * during initial code review and pre-deployment review where we
		 * see issues.
		 *
		 * @deprecated 1.1 Use `wpcom_vip_cache_purge_{post_type}_urls` instead
		 * @param array $this->purge_urls {
		 *     An array of URLs for you to add to
		 * }
		 * @param type  $post_id The ID of the post which is the primary reason for the purge
		 */

		$post_purge_urls = apply_filters( 'wpcom_vip_cache_purge_urls', $post_purge_urls, $post_id );

		$this->purge_urls = array_merge( $this->purge_urls, $post_purge_urls );

		/**
		 * Allows adding URLs to be PURGEd from cache when a given post ID is PURGEd
		 *
		 * Developers can hook this filter and check the post being purged in order
		 * to also purge related URLs, e.g. feeds.
		 *
		 * Related category archives, tag archives, generic feeds, etc, are already
		 * included to be purged (see code above).
		 *
		 * PLEASE NOTE: Your site benefits from the performance that our HTTP
		 * Reverse Proxy Caching provides, and purging URLs from that cache
		 * should be done cautiously. VIP may push back on use of this filter
		 * during initial code review and pre-deployment review where we
		 * see issues.
		 *
		 * @param array $this->purge_urls {
		 *     An array of URLs for you to add to
		 * }
		 * @param type  $post_id The ID of the post which is the primary reason for the purge
		 */
		$this->purge_urls = apply_filters( "wpcom_vip_cache_purge_{$post->post_type}_post_urls", $this->purge_urls, $post_id );

		$this->purge_urls = array_unique( $this->purge_urls );

		return true;
	}

	/**
	 * Queue a purge for a post that left the published state.
	 *
	 * `queue_post_purge()` skips posts whose status isn't purgeable, so without this, moving a
	 * published post to draft, private, pending or future would leave its URLs and files cached.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 */
	public function queue_unpublished_post_purge( $new_status, $old_status, $post ) {
		// Posts moving to a purgeable status were already queued through `clean_post_cache`.
		if ( 'publish' !== $old_status || in_array( $new_status, self::PURGEABLE_POST_STATUSES, true ) ) {
			return;
		}

		$this->queue_post_purge( $post->ID, true );
	}

	/**
	 * Queue a purge for a published post that is about to be deleted.
	 *
	 * `clean_post_cache` fires after the post is deleted, when `queue_post_purge()` can no longer
	 * build its URLs. Trashed posts aren't purged again: they were purged when they were trashed.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function queue_deleted_post_purge( $post_id, $post ) {
		if ( 'publish' === $post->post_status ) {
			$this->queue_post_purge( $post_id );
		}
	}

	/**
	 * Purge the cache for a terms
	 *
	 * @param object|int $term A WP Term object, or a term ID
	 * @return bool True on success
	 */
	public function queue_term_purge( $term ) {
		$term = get_term( $term );
		if ( is_wp_error( $term ) ) {
			return false;
		}
		if ( empty( $term ) ) {
			return false;
		}
		$term_ids = array( $term->term_id );
		$this->queue_terms_purges( $term_ids, $term->taxonomy );
	}

	/**
	 * Purge the cache for some terms
	 *
	 * Hooks the `clean_term_cache` action
	 *
	 * We do not respect requests to clear caches for the entire taxonomy,
	 * as this would be potentially hundreds or thousands of PURGE requests.
	 * That includes calls with no IDs, which `clean_term_cache()` makes when
	 * a term without children is deleted.
	 *
	 * @param array  $ids            An array of term IDs.
	 * @param string $taxonomy       Taxonomy slug.
	 * @param bool   $clean_taxonomy Whether or not to clean taxonomy-wide caches
	 */
	public function queue_terms_purges( $ids, $taxonomy ) {
		$taxonomy_object = get_taxonomy( $taxonomy );
		if ( empty( $ids ) || ! $taxonomy_object ) {
			return;
		}

		if ( false === $taxonomy_object->public
			&& false === $taxonomy_object->publicly_queryable
			&& false === $taxonomy_object->show_in_rest ) {
			return;
		}

		$get_term_args = array(
			'taxonomy'   => $taxonomy,
			'include'    => $ids,
			'hide_empty' => false,
		);
		$terms         = get_terms( $get_term_args );
		if ( is_wp_error( $terms ) ) {
			return;
		}
		$term_purge_urls = array();
		foreach ( $terms as $term ) {
			$term_purge_urls = array_merge( $term_purge_urls, $this->get_purge_urls_for_term( $term ) );
		}

		$this->purge_urls = array_merge( $this->purge_urls, $term_purge_urls );
		$this->purge_urls = array_unique( $this->purge_urls );
	}

	/**
	 * Get all URLs to be purged for a given term
	 *
	 * @param object $term A WP term object
	 *
	 * @return array An array of URLs to be purged
	 */
	protected function get_purge_urls_for_term( $term ) {
		// Belt and braces: get the term object,
		// in case something sent us a term ID
		$term = get_term( $term );

		if ( is_wp_error( $term ) || empty( $term ) ) {
			return array();
		}

		$term_purge_urls = array();

		/**
		 * Allows you to customise the URL suffix used to specify a page for
		 * paged term archives.
		 *
		 * Developers should hook this filter to provide a different page
		 * endpoint if they have custom or translated rewrite rules for
		 * paging in term archives:
		 *
		 * Standard:     example.com/category/news/page/2
		 * Non-standard: example.com/category/news/p/2
		 *
		 * The string should be formatted as for `sprintf`, with a `%d` in place
		 * of the page number.
		 *
		 * @param string sprintf formatted string, including `%d`
		 * }
		 */
		$paging_endpoint = apply_filters( 'wpcom_vip_cache_purge_urls_paging_endpoint', $GLOBALS['wp_rewrite']->pagination_base . '/%d/' );

		/**
		 * The maximum page to purge from each term archive when a post associated with
		 * that term is published.
		 *
		 * e.g. if the value is 3, the following pagination URLs will be purged for the
		 * news category archive:
		 *
		 * example.com/category/news/
		 * example.com/category/news/page/2
		 * example.com/category/news/page/3
		 *
		 * @access private Please do not hook this filter at the moment
		 * @param int The maximum page to purge from each term archive
		 * }
		 */
		$max_pages = apply_filters( 'wpcom_vip_cache_purge_urls_max_pages', 2, $term );

		// Set some limits on max and min values for pages
		$max_pages = max( 1, min( 5, $max_pages ) );

		$taxonomy_name   = $term->taxonomy;
		$maybe_purge_url = get_term_link( $term, $taxonomy_name );
		if ( is_wp_error( $maybe_purge_url ) ) {
			return array();
		}
		if ( $maybe_purge_url && is_string( $maybe_purge_url ) ) {
			$term_purge_urls[] = $maybe_purge_url;
			// Now add the pages for the archive we're clearing
			for ( $i = 2; $i <= $max_pages; $i++ ) {
				$maybe_purge_url_page = rtrim( $maybe_purge_url, '/' ) . '/' . ltrim( sprintf( $paging_endpoint, $i ), '/' );
				$term_purge_urls[]    = user_trailingslashit( $maybe_purge_url_page, 'paged' );
			}
		}
		$maybe_purge_feed_url = get_term_feed_link( $term->term_id, $taxonomy_name );
		if ( false !== $maybe_purge_feed_url ) {
			$term_purge_urls[] = $maybe_purge_feed_url;
		}

		/**
		 * Allows adding URLs to be PURGEd from cache when a given term_id is PURGEd.
		 *
		 * This is the taxonomy-agnostic version of the filter.
		 *
		 * Developers can hook this filter and check the term being purged in order
		 * to also purge related URLs, e.g. feeds.
		 *
		 * PLEASE NOTE: Your site benefits from the performance that our HTTP
		 * Reverse Proxy Caching provides, and purging URLs from that cache
		 * should be done cautiously. VIP may push back on use of this filter
		 * during initial code review and pre-deployment review where we
		 * see issues.
		 *
		 * @param array $term_purge_urls {
		 *     An array of URLs for you to add to
		 * }
		 * @param int    $term_id The ID of the term
		 */
		$term_purge_urls = apply_filters( 'wpcom_vip_cache_purge_term_urls', $term_purge_urls, $term->term_id );

		/**
		 * Allows adding URLs to be PURGEd from cache when a given term_id is PURGEd
		 *
		 * This is the taxonomy-specific version of the filter.
		 *
		 * Developers can hook this filter and check the term being purged in order
		 * to also purge related URLs, e.g. feeds.
		 *
		 * PLEASE NOTE: Your site benefits from the performance that our HTTP
		 * Reverse Proxy Caching provides, and purging URLs from that cache
		 * should be done cautiously. VIP may push back on use of this filter
		 * during initial code review and pre-deployment review where we
		 * see issues.
		 *
		 * @param array $term_purge_urls {
		 *     An array of URLs for you to add to
		 * }
		 * @param int  $term_id The ID of the term which is the primary reason for the purge
		 */
		$term_purge_urls = apply_filters( "wpcom_vip_cache_purge_{$taxonomy_name}_term_urls", $term_purge_urls, $term->term_id );

		return $term_purge_urls;
	}

	/**
	 * PURGE a single URL
	 *
	 * @param string $url The specific URL to purge the cache for
	 *
	 * @return bool True on success
	 */
	public function queue_purge_url( $url ) {
		$normalized_url = $this->normalize_purge_url( $url );
		$is_valid_url   = $this->is_valid_purge_url( $normalized_url );

		if ( false === $is_valid_url ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			trigger_error( sprintf( 'vip-cache-manager: Tried to PURGE invalid URL: %s', esc_html( $url ) ), E_USER_WARNING );
			return false;
		}

		$this->purge_urls[] = $normalized_url;
		return true;
	}

	private function purge_single_url() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified in ajax_dashboard_widget_purge().
		$url = isset( $_REQUEST['vip_cache_manager_url'] ) ? esc_url_raw( wp_unslash( $_REQUEST['vip_cache_manager_url'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( empty( $url ) || ! $this->is_valid_purge_url( $url ) || ! $this->is_user_purgeable_url( $url ) ) {
			return new \WP_Error( 'invalid_url', __( 'Enter a valid URL on this site to purge.', 'vip-cache-manager' ) );
		}

		return $this->queue_purge_url( $url );
	}

	/**
	 * Remember a published post's permalink before an update. It can't be rebuilt after: by
	 * `post_updated`, new terms are saved, and `%category%` permalinks are built from them.
	 *
	 * @param int $post_id Post ID.
	 */
	public function remember_old_permalink( $post_id ) {
		if ( 'publish' === get_post_status( $post_id ) ) {
			// Keeps the first one if the post is updated again during the update.
			$this->old_permalinks[ $post_id ] ??= get_permalink( $post_id );
		}
	}

	/**
	 * Schedule purge of old permalink in case it was changed during post update
	 * and only if the post's status was publish before the update
	 *
	 * @param int $post_ID The post ID of update post
	 *
	 * @return void
	 */
	public function queue_old_permalink_purge( $post_ID ) {
		$old_permalink = $this->old_permalinks[ $post_ID ] ?? false;
		unset( $this->old_permalinks[ $post_ID ] );

		if ( $old_permalink && get_permalink( $post_ID ) !== $old_permalink ) {
			$this->queue_purge_url( $old_permalink );
		}
	}

	protected function normalize_purge_url( $url ) {
		$normalized_url = esc_url_raw( $url );

		// Easy way to strip off query params and fragments since we don't have access to `http_build_url`.
		$query_index = mb_strpos( $normalized_url, '?' );
		if ( false !== $query_index ) {
			$normalized_url = mb_substr( $normalized_url, 0, $query_index );
		}

		$fragment_index = mb_strpos( $normalized_url, '#' );
		if ( false !== $fragment_index ) {
			$normalized_url = mb_substr( $normalized_url, 0, $fragment_index );
		}

		return $normalized_url;
	}

	protected function is_valid_purge_url( $url ) {
		return wp_http_validate_url( $url );
	}

	/**
	 * Whether a user may purge a URL: it must be on this site and outside the reserved `/.vip/` paths.
	 *
	 * @param mixed $url URL submitted by the user.
	 */
	private function is_user_purgeable_url( $url ): bool {
		return [] !== $this->filter_user_purgeable_urls( [ $url ] );
	}

	private function filter_user_purgeable_urls( array $urls ): array {
		$site = null;
		if ( $this->requires_site_scoped_purges() ) {
			$site = get_site();
			if ( ! $site ) {
				return [];
			}
		}

		$home      = wp_parse_url( home_url() );
		$home_host = strtolower( $home['host'] ?? '' );
		$home_path = trailingslashit( rawurldecode( $home['path'] ?? '/' ) );
		$is_mapped = $site && ( strtolower( $site->domain ) !== $home_host || trailingslashit( $site->path ) !== $home_path );

		$paths       = [];
		$alias_paths = [];
		foreach ( $urls as $key => $url ) {
			$route = $this->get_user_purge_route( $url, $home_host, null !== $site );
			if ( null === $route ) {
				unset( $urls[ $key ] );
				continue;
			}

			if ( ! $site ) {
				continue;
			}

			[ $host, $path ] = $route;
			if ( $home_host !== $host ) {
				$alias_paths[ $host ][ $key ] = $path;
			} elseif ( str_starts_with( trailingslashit( $path ), $home_path ) ) {
				$paths[ $key ] = $path;
			} else {
				unset( $urls[ $key ] );
			}
		}

		if ( ! $site ) {
			return $urls;
		}

		if ( $paths ) {
			$urls = $this->filter_home_purge_urls( $urls, $paths, $site, $home_host, $home_path, $is_mapped );
		}

		foreach ( $alias_paths as $host => $alias_urls ) {
			$ownership_by_path = [];
			foreach ( $alias_urls as $key => $path ) {
				if ( ! isset( $ownership_by_path[ $path ] ) ) {
					// A redirect allowlist only admits a candidate host; routing must confirm ownership.
					$target_site                = get_site_by_path( $host, $path );
					$ownership_by_path[ $path ] = $target_site && $site->blog_id === $target_site->blog_id;
				}

				if ( ! $ownership_by_path[ $path ] ) {
					unset( $urls[ $key ] );
				}
			}
		}

		if ( $is_mapped ) {
			return $urls;
		}

		$paths = array_intersect_key( $paths, $urls );
		foreach ( array_chunk( $paths, 50, true ) as $batch ) {
			if ( count( $batch ) > 1 && $this->batch_paths_have_only_current_site( $site, $batch ) ) {
				continue;
			}

			foreach ( $batch as $key => $path ) {
				$target_site = get_site_by_path( $site->domain, $path );
				if ( ! $target_site || $site->blog_id !== $target_site->blog_id ) {
					unset( $urls[ $key ] );
				}
			}
		}

		return $urls;
	}

	private function batch_paths_have_only_current_site( WP_Site $site, array $paths ): bool {
		// Defer to core when routing is customized or may prefer another domain.
		if (
			str_starts_with( $site->domain, 'www.' ) ||
			has_filter( 'pre_get_site_by_path' ) ||
			has_filter( 'site_by_path_segments_count' ) ||
			has_filter( 'pre_get_sites' ) ||
			has_filter( 'sites_pre_query' ) ||
			has_filter( 'sites_clauses' )
		) {
			return false;
		}

		$site_path  = trailingslashit( $site->path );
		$candidates = [ $site_path => true ];
		foreach ( $paths as $path ) {
			// Core drops falsey path segments. Use core for those paths.
			if ( in_array( '0', explode( '/', $path ), true ) ) {
				return false;
			}

			$prefix        = $site_path;
			$relative_path = trim( substr( $path, strlen( $site_path ) ), '/' );
			if ( '' === $relative_path ) {
				continue;
			}

			foreach ( explode( '/', $relative_path ) as $segment ) {
				$prefix .= $segment . '/';
				if ( strlen( $prefix ) > 400 || count( $candidates ) >= 500 ) {
					return false;
				}

				$candidates[ $prefix ] = true;
			}
		}

		// If a more specific site could own a path, resolve ownership through core.
		$site_ids = get_sites( [
			'domain'                 => $site->domain,
			'path__in'               => array_keys( $candidates ),
			'number'                 => 2,
			'fields'                 => 'ids',
			'update_site_meta_cache' => false,
		] );

		return [ (int) $site->blog_id ] === $site_ids;
	}

	private function filter_home_purge_urls( array $urls, array $paths, WP_Site $site, string $host, string $home_path, bool $is_mapped ): array {
		// A home-only mapping can own a URL that core routes to its registered parent.
		// Check for competing home paths once, even for sites on registered routes.
		$other_prefixes = [];
		$scan_complete  = true;
		foreach ( $this->get_other_site_paths( $host ) as $other_path ) {
			if ( null === $other_path ) {
				$scan_complete = false;
				break;
			}

			$other_path = rawurldecode( $other_path );
			if ( str_starts_with( $other_path, $home_path ) ) {
				$other_prefixes[ $other_path ] = true;
			}
		}

		if ( ! $is_mapped && ! $other_prefixes ) {
			return $urls;
		}

		$registered_routes = [];
		foreach ( $paths as $key => $path ) {
			if ( $is_mapped ) {
				$registered_routes[ $path ] ??= $this->allows_mapped_purge_route( $site, $host, $path, $home_path, $scan_complete );
				if ( ! $registered_routes[ $path ] ) {
					unset( $urls[ $key ] );
					continue;
				}
			}

			$prefix = trailingslashit( $path );
			while ( str_starts_with( $prefix, $home_path ) ) {
				if ( isset( $other_prefixes[ $prefix ] ) ) {
					unset( $urls[ $key ] );
					break;
				}

				if ( $prefix === $home_path ) {
					break;
				}
				$prefix = substr( $prefix, 0, strrpos( substr( $prefix, 0, -1 ), '/' ) + 1 );
			}
		}

		return $urls;
	}

	private function allows_mapped_purge_route( WP_Site $site, string $host, string $path, string $home_path, bool $scan_complete ): bool {
		$ordinary_lookup = true;
		$observe_route   = null;

		if ( $scan_complete && has_filter( 'pre_get_site_by_path' ) ) {
			// Observe whether the routing hook short-circuits core without running it twice.
			$ordinary_lookup = false;
			$observe_route   = static function ( $result, $domain, $request_path ) use ( $host, $path, &$ordinary_lookup ) {
				if ( $host === $domain && $path === $request_path ) {
					$ordinary_lookup = null === $result;
				}
				return $result;
			};
			add_filter( 'pre_get_site_by_path', $observe_route, PHP_INT_MAX, 3 );
		}

		try {
			$target = get_site_by_path( $host, $path );
		} finally {
			if ( null !== $observe_route ) {
				remove_filter( 'pre_get_site_by_path', $observe_route, PHP_INT_MAX );
			}
		}

		if ( $target && $site->blog_id === $target->blog_id ) {
			return true;
		}

		// Only a complete home-route scan can supplement an ordinary core lookup.
		if ( ! $scan_complete || ! $ordinary_lookup ) {
			return false;
		}

		if ( false === $target ) {
			return true;
		}

		// A mapped home may sit under a registered ancestor on the same host.
		$target_path = trailingslashit( $target->path );
		return strtolower( $target->domain ) === $host && $home_path !== $target_path && str_starts_with( $home_path, $target_path );
	}

	private function get_user_purge_route( $url, string $home_host, bool $site_scoped ): ?array {
		if ( ! is_string( $url ) ) {
			return null;
		}

		// Check the URL in the form it will be purged.
		$parsed = wp_parse_url( $this->normalize_purge_url( $url ) );
		$host   = strtolower( $parsed['host'] ?? '' );

		// This site's hosts: home, the hosts it allows redirects to (sites served from more than one domain,
		// e.g. one per language, add theirs), and the host the request came in on.
		/** This filter is documented in wp-includes/pluggable.php */
		$site_hosts   = (array) apply_filters( 'allowed_redirect_hosts', [ $home_host ], $host );
		$site_hosts[] = $home_host;
		$site_hosts[] = strtolower( $_SERVER['HTTP_HOST'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only compared against.
		if ( '' === $host || ! in_array( $host, $site_hosts, true ) ) {
			return null;
		}

		$path = rawurldecode( $parsed['path'] ?? '/' );

		// Paths under `/.vip/` are reserved for platform purges.
		if ( false !== stripos( $path, '/.vip/' ) ) {
			return null;
		}

		// Reject ambiguous paths rather than authorize a different path than the edge may use.
		if ( $site_scoped && preg_match( '~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f\x7f\x5c%]|//~', $path ) ) {
			return null;
		}

		return [ $host, $path ];
	}

	private function requires_site_scoped_purges(): bool {
		return is_multisite() && ! is_subdomain_install() && ! current_user_can( 'manage_network' );
	}

	private function has_manual_purge_permission( string $scope ): bool {
		return ( function_exists( 'is_proxied_automattician' ) && is_proxied_automattician() ) || $this->has_purge_permission( $scope );
	}

	private function get_max_purge_urls(): int {
		return defined( 'PURGE_BATCH_SERVER_URL' ) ? self::MAX_PURGE_BATCH_URLS : self::MAX_PURGE_URLS;
	}

	private function needs_purge_scope_check( ?string $scope ): bool {
		return null !== $scope && 'url' !== $scope && is_multisite() && ! current_user_can( 'manage_network' );
	}

	private function is_purge_scope_allowed( ?string $scope ): bool {
		if ( ! $this->needs_purge_scope_check( $scope ) ) {
			return true;
		}

		$actions = $this->get_manual_purge_actions_config();
		if ( ! isset( $actions[ $scope ] ) ) {
			return true;
		}

		$key = empty( $actions[ $scope ]['host_wide'] ) ? 'site' : 'host';
		return ! $this->get_purge_scope_conflicts( 'site' === $key )[ $key ];
	}

	private function get_purge_scope_conflicts( bool $check_site_prefix = true ): array {
		$home = wp_parse_url( home_url() );
		if ( empty( $home['host'] ) ) {
			return [
				'host' => true,
				'site' => true,
			];
		}

		$conflicts            = [
			'host' => false,
			'site' => false,
		];
		$host                 = strtolower( $home['host'] );
		$prefix               = trailingslashit( $home['path'] ?? '/' );
		$registered_conflicts = get_sites( [
			'domain'                 => $host,
			'site__not_in'           => [ get_current_blog_id() ],
			'number'                 => 1,
			'fields'                 => 'ids',
			'update_site_meta_cache' => false,
		] );
		if ( $registered_conflicts ) {
			$conflicts['host'] = true;
			if ( ! $check_site_prefix ) {
				return $conflicts;
			}

			if ( $this->has_registered_purge_prefix_conflict( $host, $prefix ) ) {
				$conflicts['site'] = true;
				return $conflicts;
			}
		}

		foreach ( $this->get_other_site_paths( $host ) as $other_path ) {
			if ( null === $other_path ) {
				// Fall back to registered routes only on the site's exact registered host.
				// A www variant is a mapped host too: the registered routes cannot rule
				// out another site's mapped home there when the scan is incomplete.
				$current_site = get_site();
				if ( ! $current_site || strtolower( $current_site->domain ) !== $host ) {
					return [
						'host' => true,
						'site' => true,
					];
				}

				break;
			}

			$conflicts['host'] = true;

			// A site purge matches the slash-terminated prefix sent to the edge.
			if ( str_starts_with( $other_path, $prefix ) ) {
				$conflicts['site'] = true;
				break;
			}

			if ( ! $check_site_prefix ) {
				break;
			}
		}

		return $conflicts;
	}

	private function has_registered_purge_prefix_conflict( string $host, string $prefix ): bool {
		global $wpdb;

		// Match the same slash-terminated, case-sensitive prefix as the purge.
		// Keep this an existence check; loading every site on the host is costly.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Site_Query cannot look up a literal path prefix. Read live routes for authorization.
		$match = $wpdb->get_var( $wpdb->prepare(
			"SELECT blog_id FROM $wpdb->blogs WHERE domain = %s AND blog_id != %d
			AND ( CAST(path AS BINARY) LIKE %s OR CAST(path AS BINARY) = %s ) LIMIT 1",
			$host,
			get_current_blog_id(),
			$wpdb->esc_like( $prefix ) . '%',
			untrailingslashit( $prefix )
		) );

		return null !== $match || '' !== $wpdb->last_error;
	}

	private function get_other_site_paths( string $host ): Generator {
		$scan_limit = 100;
		$query_args = [
			'site__not_in'           => [ get_current_blog_id() ],
			'number'                 => $scan_limit + 1,
			'update_site_meta_cache' => false,
		];

		// A mapped home can be on any registered domain. Report an incomplete
		// scan rather than switching through an entire large network.
		$other_site_ids = get_sites( [ 'fields' => 'ids' ] + $query_args );
		if ( count( $other_site_ids ) > $scan_limit ) {
			yield null;
			return;
		}

		foreach ( $other_site_ids as $site_id ) {
			$other_home = wp_parse_url( get_home_url( $site_id ) );
			if ( ! empty( $other_home['host'] ) && strtolower( $other_home['host'] ) === $host ) {
				yield trailingslashit( $other_home['path'] ?? '/' );
			}
		}
	}

	private function current_user_can_purge_cache( ?string $scope = null ): bool {
		return $this->is_purge_scope_allowed( $scope ) && $this->has_purge_permission( $scope );
	}

	private function has_purge_permission( ?string $scope ): bool {
		return apply_filters( 'vip_cache_manager_can_purge_cache', current_user_can( 'edit_others_posts' ), wp_get_current_user(), $scope );
	}
}

WPCOM_VIP_Cache_Manager::instance();

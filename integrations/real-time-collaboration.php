<?php

/**
 * Integration: Real-Time Collaboration.
 *
 * @package Automattic\VIP\Integrations
 */

namespace Automattic\VIP\Integrations;

/**
 * Loads Real-Time Collaboration VIP Integration.
 *
 * @private
 */
class RealTimeCollaborationIntegration extends Integration {
	/**
	 * Version of the vip-real-time-collaboration plugin to load.
	 * Used to control staged rollouts (e.g., staging gets new version first).
	 */
	const VIP_RTC_PLUGIN_VERSION = '0.6';

	/**
	 * Version of the Gutenberg plugin to load.
	 * Empty string means load from the unversioned 'gutenberg' folder.
	 * A version number (e.g., '1.0') loads from 'gutenberg-1.0' folder.
	 */
	const VIP_RTC_GUTENBERG_VERSION = '0.2-20261130';

	/**
	 * Version of the real-time-collaboration plugin to load when WordPress runs the WebSocket server.
	 * This plugin bundles its own Gutenberg.
	 */
	const WP_RTC_PLUGIN_VERSION = '0.2';

	/**
	 * Record wp-admin page views in Tracks for this integration.
	 *
	 * @var bool
	 */
	protected bool $enable_admin_page_tracking = true;

	public function is_loaded(): bool {
		// Check for the existence of the plugin version constant defined in the main plugin file.
		return defined( 'VIP_REAL_TIME_COLLABORATION__LOADED' ) || ( $this->uses_wordpress_runtime() && defined( 'WP_RTC_VERSION' ) );
	}

	/**
	 * Check if WordPress runs the WebSocket server, instead of Node.js.
	 */
	private function uses_wordpress_runtime(): bool {
		// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The configuration value is lowercase.
		return 'wordpress' === ( $this->get_env_config()['web_socket_runtime'] ?? null );
	}

	/**
	 * Check if the Gutenberg plugin is active.
	 */
	private function is_gutenberg_plugin_active(): bool {
		if ( defined( 'IS_GUTENBERG_PLUGIN' ) && constant( 'IS_GUTENBERG_PLUGIN' ) ) {
			return true;
		}

		$plugin_file = 'gutenberg/gutenberg.php';
		$is_active   = in_array( $plugin_file, (array) get_option( 'active_plugins', [] ), true );
		if ( ! $is_active && is_multisite() ) {
			$network_active_plugins = (array) get_site_option( 'active_sitewide_plugins', [] );
			$is_active              = isset( $network_active_plugins[ $plugin_file ] );
		}

		return $is_active;
	}

	/**
	 * Check if all requirements are met to load the integration.
	 */
	private function can_load(): bool {
		// Check required configuration constants
		if ( ! defined( 'VIP_RTC_WS_AUTH_SECRET' ) || ! defined( 'VIP_RTC_WS_URL' ) ) {
			return false;
		}

		// Check Gutenberg requirements
		if ( $this->is_gutenberg_plugin_active() ) {
			return false;
		}

		return true;
	}

	/**
	 * Get the path to the Gutenberg plugin.
	 *
	 * @return string|false The path to the Gutenberg plugin, or false if not found.
	 */
	private function get_gutenberg_path(): string|false {
		// Empty string means use the unversioned folder
		if ( self::VIP_RTC_GUTENBERG_VERSION === '' ) {
			$gutenberg_folder = 'gutenberg';
		} else {
			$gutenberg_folder = 'gutenberg-' . self::VIP_RTC_GUTENBERG_VERSION;
		}

		$gutenberg_path = WPVIP_MU_PLUGIN_DIR . '/vip-integrations/' . $gutenberg_folder . '/gutenberg.php';
		if ( ! file_exists( $gutenberg_path ) ) {
			return false;
		}

		return $gutenberg_path;
	}

	/**
	 * Get the path to the RTC plugin.
	 *
	 * @return string|false The path to the RTC plugin, or false if not found.
	 */
	private function get_plugin_path(): string|false {
		$plugin_directory = 'vip-real-time-collaboration-' . self::VIP_RTC_PLUGIN_VERSION;

		$load_path = WPVIP_MU_PLUGIN_DIR . '/vip-integrations/' . $plugin_directory . '/vip-real-time-collaboration.php';
		if ( ! file_exists( $load_path ) ) {
			return false;
		}

		return $load_path;
	}

	/**
	 * Loads the real-time-collaboration plugin and its VIP adapter.
	 */
	private function load_wordpress_runtime(): void {
		$load_path    = WPVIP_MU_PLUGIN_DIR . '/vip-integrations/real-time-collaboration-' . self::WP_RTC_PLUGIN_VERSION . '/real-time-collaboration.php';
		$adapter_path = __DIR__ . '/wp-rtc-adapter.php';

		// Deploys are non-atomic, so this file can arrive before the files it loads.
		if ( ! file_exists( $load_path ) || ! file_exists( $adapter_path ) ) {
			$this->is_active = false;
			return;
		}

		if ( $this->is_gutenberg_plugin_active() ) {
			$this->skip_wordpress_runtime( __( 'Real-time collaboration did not load because the Gutenberg plugin is active.', 'vip' ) );
			return;
		}

		$required_wp_version = get_file_data( $load_path, [ 'wp' => 'Requires at least' ] )['wp'];
		if ( ! is_wp_version_compatible( $required_wp_version ) ) {
			/* translators: %s: Required WordPress version. */
			$this->skip_wordpress_runtime( sprintf( __( 'Real-time collaboration did not load because it requires WordPress %s or later.', 'vip' ), $required_wp_version ) );
			return;
		}

		require_once $adapter_path;
		register_wp_rtc_adapter();
		require_once $load_path;
	}

	/**
	 * Deactivates the integration and tells administrators and the daemon log why.
	 *
	 * @param string $reason Why the plugin did not load.
	 */
	private function skip_wordpress_runtime( string $reason ): void {
		$this->is_active = false;

		add_action( 'admin_notices', function () use ( $reason ) {
			if ( current_user_can( 'manage_options' ) ) {
				wp_admin_notice( esc_html( $reason ), [ 'type' => 'error' ] );
			}
		} );

		// Without the plugin, the daemon's WP-CLI command does not exist and its own error does not say why.
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) {
			\WP_CLI::warning( $reason );
		}
	}

	/**
	 * Loads the plugin.
	 *
	 * This is called after the integration is activated and configured.
	 */
	public function load(): void {
		/*
		* Wait until plugins_loaded to give precedence to the plugin in the customer repo.
		* Use priority 1 to ensure we load before any plugins hook into plugins_loaded.
		*/
		add_action('plugins_loaded', function () {
			/**
			 * Return if the integration is already loaded.
			 *
			 * In activate() method we do make sure to not activate the integration if its already loaded
			 * but still adding it here as a safety measure i.e. if load() is called directly.
			 */
			if ( $this->is_loaded() ) {
				return;
			}

			if ( $this->uses_wordpress_runtime() ) {
				$this->load_wordpress_runtime();
				return;
			}

			if ( ! $this->can_load() ) {
				$this->is_active = false;
				return;
			}

			$gutenberg_path = $this->get_gutenberg_path();
			$load_path      = $this->get_plugin_path();

			if ( false === $gutenberg_path || false === $load_path ) {
				$this->is_active = false;
				return;
			}

			/**
			 * Load the custom build of Gutenberg from vip-integrations
			 * and the configured version of the vip-real-time-collaboration plugin.
			 */
			require_once $gutenberg_path;
			require_once $load_path;
		}, 1);
	}

	/**
	 * Configure Real-Time Collaboration for VIP Platform.
	 *
	 * This is called after the integration is activated but before the plugin is loaded.
	 */
	public function configure(): void {
		$env_config = $this->get_env_config();

		// Set up WebSocket URL constant
		if ( isset( $env_config['web_socket_url'] ) && ! defined( 'VIP_RTC_WS_URL' ) ) {
			define( 'VIP_RTC_WS_URL', $env_config['web_socket_url'] );
		}

		// Sites with their own copy of the plugin's example adapter read the URL.
		// The other constants are only for the Node.js server.
		if ( $this->uses_wordpress_runtime() ) {
			return;
		}

		// Set up WebSocket authentication secret constant
		if ( isset( $env_config['web_socket_auth_secret'] ) && ! defined( 'VIP_RTC_WS_AUTH_SECRET' ) ) {
			define( 'VIP_RTC_WS_AUTH_SECRET', $env_config['web_socket_auth_secret'] );
		}

		// Always enable WebSocket multiplexing. Older RTC plugin versions use it only when this
		// constant is true, so the environment integration config can no longer turn it off.
		if ( ! defined( 'VIP_RTC_WS_MULTIPLEXING_ENABLED' ) ) {
			define( 'VIP_RTC_WS_MULTIPLEXING_ENABLED', true );
		}
	}
}

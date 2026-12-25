<?php

/**
 * Test: Real-Time Collaboration Integration.
 *
 * @package Automattic\VIP\Integrations
 */

namespace Automattic\VIP\Integrations;

use WP_CLI;
use WP_UnitTestCase;
use Automattic\Test\Constant_Mocker;

use function Automattic\Test\Utils\get_class_method_as_public;

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

class Real_Time_Collaboration_Integration_Test extends WP_UnitTestCase {
	private string $slug = 'real-time-collaboration';

	public function setUp(): void {
		parent::setUp();

		// Start without an active Gutenberg plugin; the transaction rollback restores both options.
		update_option( 'active_plugins', [] );
		update_site_option( 'active_sitewide_plugins', [] );
	}

	/**
	 * @dataProvider data_configure_constants
	 */
	public function test_configure_defines_websocket_constants( array $env_config, string $constant, $expected ): void {
		$integration = new RealTimeCollaborationIntegration( $this->slug );
		$integration->activate( [ 'config' => $env_config ] );

		$integration->configure();

		$this->assertTrue( defined( $constant ) );
		$this->assertSame( $expected, constant( $constant ) );
	}

	public static function data_configure_constants(): array {
		return [
			'websocket auth secret'           => [ [ 'web_socket_auth_secret' => 'test-secret-key' ], 'VIP_RTC_WS_AUTH_SECRET', 'test-secret-key' ],
			'websocket url'                   => [ [ 'web_socket_url' => 'wss://test.example.com/_ws' ], 'VIP_RTC_WS_URL', 'wss://test.example.com/_ws' ],
			'websocket multiplexing disabled' => [ [ 'web_socket_multiplexing_enabled' => false ], 'VIP_RTC_WS_MULTIPLEXING_ENABLED', true ],
		];
	}

	public function test_configure_does_not_redefine_existing_constants(): void {
		Constant_Mocker::define( 'VIP_RTC_WS_AUTH_SECRET', 'existing-secret' );
		Constant_Mocker::define( 'VIP_RTC_WS_URL', 'wss://existing.example.com/_ws' );
		Constant_Mocker::define( 'VIP_RTC_WS_MULTIPLEXING_ENABLED', false );

		$integration = new RealTimeCollaborationIntegration( $this->slug );
		$integration->activate( [
			'config' => [
				'web_socket_auth_secret'          => 'new-secret',
				'web_socket_url'                  => 'wss://new.example.com/_ws',
				'web_socket_multiplexing_enabled' => true,
			],
		] );

		$integration->configure();

		$this->assertEquals( 'existing-secret', constant( 'VIP_RTC_WS_AUTH_SECRET' ) );
		$this->assertEquals( 'wss://existing.example.com/_ws', constant( 'VIP_RTC_WS_URL' ) );
		$this->assertFalse( constant( 'VIP_RTC_WS_MULTIPLEXING_ENABLED' ) );
	}

	public function test_configure_handles_missing_config_values(): void {
		$integration = new RealTimeCollaborationIntegration( $this->slug );
		$integration->activate( [ 'config' => [] ] );

		$integration->configure();

		$this->assertFalse( defined( 'VIP_RTC_WS_AUTH_SECRET' ) );
		$this->assertFalse( defined( 'VIP_RTC_WS_URL' ) );
		$this->assertTrue( constant( 'VIP_RTC_WS_MULTIPLEXING_ENABLED' ) );
	}

	public function data_can_load_constants(): array {
		return [
			'all requirements met'               => [ [ 'VIP_RTC_WS_AUTH_SECRET', 'VIP_RTC_WS_URL' ], true ],
			'ws auth secret missing'             => [ [ 'VIP_RTC_WS_URL' ], false ],
			'ws url missing'                     => [ [ 'VIP_RTC_WS_AUTH_SECRET' ], false ],
			'both ws constants missing'          => [ [], false ],
			'gutenberg plugin constant'          => [ [ 'VIP_RTC_WS_AUTH_SECRET', 'VIP_RTC_WS_URL', 'IS_GUTENBERG_PLUGIN' ], false ],
			'gutenberg plugin activated'         => [ [ 'VIP_RTC_WS_AUTH_SECRET', 'VIP_RTC_WS_URL' ], false, [ 'gutenberg/gutenberg.php' ] ],
			'gutenberg plugin network activated' => [ [ 'VIP_RTC_WS_AUTH_SECRET', 'VIP_RTC_WS_URL' ], false, [], [ 'gutenberg/gutenberg.php' => 1 ] ],
		];
	}

	/**
	 * @dataProvider data_can_load_constants
	 */
	public function test_can_load_checks_required_constants( array $constants, bool $expected, array $active_plugins = [], array $network_active_plugins = [] ): void {
		if ( [] !== $network_active_plugins ) {
			// Network activation is only available in multisite.
			$this->skipWithoutMultisite();
		}

		$values = [
			'VIP_RTC_WS_AUTH_SECRET' => 'test-secret',
			'VIP_RTC_WS_URL'         => 'wss://test.example.com',
			'IS_GUTENBERG_PLUGIN'    => true,
		];
		foreach ( $constants as $constant ) {
			Constant_Mocker::define( $constant, $values[ $constant ] );
		}
		update_option( 'active_plugins', $active_plugins );
		update_site_option( 'active_sitewide_plugins', $network_active_plugins );

		$rtc_integration = new RealTimeCollaborationIntegration( $this->slug );
		$can_load        = get_class_method_as_public( RealTimeCollaborationIntegration::class, 'can_load' );

		$this->assertSame( $expected, $can_load->invoke( $rtc_integration ) );
	}

	/**
	 * Available plugin fixtures must load only when both required settings are present and the files exist.
	 *
	 * Use a native namespace constant so installed extension files cannot satisfy this fixture.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_required_configuration_guards_real_available_plugins(): void {
		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Temporary plugin fixtures.
		$root = get_temp_dir() . 'vip-rtc-' . wp_generate_password( 12, false );
		\define( __NAMESPACE__ . '\\WPVIP_MU_PLUGIN_DIR', $root );
		foreach ( [ 'missing secret', 'missing url', 'missing files', 'valid' ] as $variant ) {
			Constant_Mocker::clear();
			$gutenberg = $root . '/vip-integrations/gutenberg-' . RealTimeCollaborationIntegration::VIP_RTC_GUTENBERG_VERSION;
			$rtc       = $root . '/vip-integrations/vip-real-time-collaboration-' . RealTimeCollaborationIntegration::VIP_RTC_PLUGIN_VERSION;
			mkdir( $gutenberg, 0700, true );
			mkdir( $rtc, 0700, true );
			if ( 'missing files' !== $variant ) {
				file_put_contents( $gutenberg . '/gutenberg.php', '<?php $GLOBALS["vip_rtc_fixture_loads"][] = "gutenberg";' );
				file_put_contents( $rtc . '/vip-real-time-collaboration.php', '<?php $GLOBALS["vip_rtc_fixture_loads"][] = "rtc";' );
			}
			if ( 'missing secret' !== $variant ) {
				Constant_Mocker::define( 'VIP_RTC_WS_AUTH_SECRET', 'test-secret' );
			}
			if ( 'missing url' !== $variant ) {
				Constant_Mocker::define( 'VIP_RTC_WS_URL', 'wss://example.com' );
			}
			$GLOBALS['vip_rtc_fixture_loads'] = [];
			$integration                      = new RealTimeCollaborationIntegration( $this->slug );
			$integration->activate();
			$this->assertTrue( $integration->is_active(), $variant );
			$hooks = isset( $GLOBALS['wp_filter']['plugins_loaded'] ) ? clone $GLOBALS['wp_filter']['plugins_loaded'] : null;
			try {
				$this->assertSame( 'missing secret' !== $variant && 'missing url' !== $variant, get_class_method_as_public( RealTimeCollaborationIntegration::class, 'can_load' )->invoke( $integration ), $variant );
				$integration->load();
				do_action( 'plugins_loaded' );
				$this->assertSame( 'valid' === $variant ? [ 'gutenberg', 'rtc' ] : [], $GLOBALS['vip_rtc_fixture_loads'], $variant );
				$this->assertSame( 'valid' === $variant, $integration->is_active(), $variant );
			} finally {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore exact hook state between fixture variants.
				if ( null === $hooks ) {
					unset( $GLOBALS['wp_filter']['plugins_loaded'] );
				} else {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the cloned hook after the fixture.
					$GLOBALS['wp_filter']['plugins_loaded'] = $hooks;
				}
				unset( $GLOBALS['vip_rtc_fixture_loads'] );
				if ( 'missing files' !== $variant ) {
					wp_delete_file( $gutenberg . '/gutenberg.php' );
					wp_delete_file( $rtc . '/vip-real-time-collaboration.php' );
				}
				rmdir( $gutenberg );
				rmdir( $rtc );
				rmdir( $root . '/vip-integrations' );
				rmdir( $root );
			}
		}
		// phpcs:enable WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
	}

	public function test_configure_skips_nodejs_constants_for_the_wordpress_runtime(): void {
		$integration = new RealTimeCollaborationIntegration( $this->slug );
		$integration->activate( [
			'config' => [
				'web_socket_runtime'     => 'wordpress',
				'web_socket_auth_secret' => 'test-secret',
				'web_socket_url'         => 'wss://test.example.com/_ws',
			],
		] );

		$integration->configure();

		$this->assertSame( 'wss://test.example.com/_ws', constant( 'VIP_RTC_WS_URL' ) );
		$this->assertFalse( defined( 'VIP_RTC_WS_AUTH_SECRET' ) );
		$this->assertFalse( defined( 'VIP_RTC_WS_MULTIPLEXING_ENABLED' ) );
	}

	public static function data_runtimes(): array {
		$wordpress = [ 'web_socket_runtime' => 'wordpress' ];

		return [
			// A multisite gets no WebSocket URL, so this is its complete configuration.
			'wordpress'                   => [ $wordpress, [], [ 'wp-rtc' ] ],
			'nodejs'                      => [
				[
					'web_socket_runtime'     => 'nodejs',
					'web_socket_auth_secret' => 'test-secret',
					'web_socket_url'         => 'wss://test.example.com/_ws',
				],
				[],
				[ 'gutenberg', 'rtc' ],
			],
			'wordpress, already loaded'   => [ $wordpress, [ 'constant' => 'WP_RTC_VERSION' ], [] ],
			'wordpress, nodejs plugin'    => [ $wordpress, [ 'constant' => 'VIP_REAL_TIME_COLLABORATION__LOADED' ], [] ],
			'wordpress, missing files'    => [ $wordpress, [ 'missing' => true ], [], false ],
			'wordpress, Gutenberg active' => [ $wordpress, [ 'constant' => 'IS_GUTENBERG_PLUGIN' ], [], false, 'Real-time collaboration did not load because the Gutenberg plugin is active.' ],
			'wordpress, old WP in WP-CLI' => [
				$wordpress,
				[
					'requires' => '99.0',
					'wp_cli'   => true,
				],
				[],
				false,
				'Real-time collaboration did not load because it requires WordPress 99.0 or later.',
			],
		];
	}

	/**
	 * @dataProvider data_runtimes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_runtime_selects_the_plugin( array $env_config, array $setup, array $expected_loads, bool $expected_active = true, string $expected_reason = '' ): void {
		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Temporary plugin fixtures.
		$root = get_temp_dir() . 'vip-rtc-' . wp_generate_password( 12, false );
		\define( __NAMESPACE__ . '\\WPVIP_MU_PLUGIN_DIR', $root );
		$plugins = [
			'gutenberg-' . RealTimeCollaborationIntegration::VIP_RTC_GUTENBERG_VERSION . '/gutenberg.php' => 'gutenberg',
			'vip-real-time-collaboration-' . RealTimeCollaborationIntegration::VIP_RTC_PLUGIN_VERSION . '/vip-real-time-collaboration.php' => 'rtc',
		];
		if ( ! isset( $setup['missing'] ) ) {
			$plugins[ 'real-time-collaboration-' . RealTimeCollaborationIntegration::WP_RTC_PLUGIN_VERSION . '/real-time-collaboration.php' ] = 'wp-rtc';
		}
		foreach ( $plugins as $file => $name ) {
			mkdir( dirname( "$root/vip-integrations/$file" ), 0700, true );
			file_put_contents( "$root/vip-integrations/$file", "<?php\n/*\n * Requires at least: " . ( $setup['requires'] ?? '6.0' ) . "\n */\n\$GLOBALS['vip_rtc_fixture_loads'][] = '$name';" );
		}
		// phpcs:enable WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents

		$GLOBALS['vip_rtc_fixture_loads'] = [];
		$logger                           = new class() {
			public array $warnings = [];

			public function warning( string $message ): void {
				$this->warnings[] = $message;
			}
		};
		WP_CLI::set_logger( $logger );

		$integration = new RealTimeCollaborationIntegration( $this->slug );
		$integration->activate( [ 'config' => $env_config ] );
		$integration->configure();
		remove_all_actions( 'plugins_loaded' );
		$integration->load();
		// A copy in the site's own code loads after the integration is activated.
		if ( isset( $setup['constant'] ) ) {
			Constant_Mocker::define( $setup['constant'], true );
		}
		if ( isset( $setup['wp_cli'] ) ) {
			Constant_Mocker::define( 'WP_CLI', true );
		}
		remove_all_actions( 'admin_notices' );
		do_action( 'plugins_loaded' );
		$this->rmdir( $root );
		$this->delete_folders( $root );

		$this->assertSame( $expected_loads, $GLOBALS['vip_rtc_fixture_loads'] );
		$this->assertSame( [ 'wp-rtc' ] === $expected_loads, has_filter( 'wp_rtc_websocket_url' ) );
		$this->assertSame( $expected_active, $integration->is_active() );

		$this->assertSame( isset( $setup['wp_cli'] ) ? [ $expected_reason ] : [], $logger->warnings );

		$this->assertSame( '', get_echo( 'do_action', [ 'admin_notices' ] ), 'Only administrators see the reason.' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( $expected_reason, wp_strip_all_tags( get_echo( 'do_action', [ 'admin_notices' ] ), true ) );
	}
}

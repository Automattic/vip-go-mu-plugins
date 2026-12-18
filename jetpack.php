<?php
/**
 * Plugin Name: Jetpack
 * Plugin URI: https://jetpack.com
 * Description: Security, performance, and marketing tools made by WordPress experts. Jetpack keeps your site protected so you can focus on more important things.
 * Author: Automattic
 * Version: 16.5.1
 * Author URI: https://jetpack.com
 * License: GPL2+
 * Text Domain: jetpack
 * Requires at least: 7.1
 * Requires PHP: 7.4
 *
 * @package automattic/jetpack
 */

// Choose an appropriate default Jetpack version, ensuring that older WordPress versions
// are not using a too modern Jetpack version that is not compatible with it
function vip_default_jetpack_version() {
	global $wp_version;

	if ( version_compare( $wp_version, '6.7', '<' ) ) {
		// WordPress 6.6.x
		return '14.5';
	} elseif ( version_compare( $wp_version, '6.8', '<' ) ) {
		// WordPress 6.7.x
		return '15.4';
	} elseif ( version_compare( $wp_version, '6.9', '<' ) ) {
		// WordPress 6.8.x
		return '15.7';
	} elseif ( version_compare( $wp_version, '7.0', '<' ) ) {
		// WordPress 6.9 and newer, before 7.0.
		return '16.1';
	} elseif ( version_compare( $wp_version, '7.1', '<' ) ) {
		// WordPress 7.0.x. Not 16.5: the jetpack-16.5 folder holds 16.5.1, which requires WordPress 7.1.
		return '16.4';
	} else {
		// WordPress 7.1 and newer.
		return '16.5';
	}
}

// Set the default Jetpack version if it's not already defined
if ( ! defined( 'VIP_JETPACK_DEFAULT_VERSION' ) ) {
	define( 'VIP_JETPACK_DEFAULT_VERSION', vip_default_jetpack_version() );
}

// Bump up the batch size to reduce the number of queries run to build a Jetpack sitemap.
if ( ! defined( 'JP_SITEMAP_BATCH_SIZE' ) ) {
	define( 'JP_SITEMAP_BATCH_SIZE', 200 );
}

add_filter( 'jetpack_client_verify_ssl_certs', '__return_true' );

/**
 * Decide whether we need to enable JP safe/staging mode, or prevent it.
 *
 * Mainly used to help prevent a site from accidentally taking over the connection
 * of another site. Happens if the database is copied over and the "auth" keys are then shared.
 * Jetpack 13.6+ stops Sync, SSO and Stats in safe mode; older versions did so in staging mode.
 *
 * @see https://jetpack.com/support/safe-mode/
 * @see https://jetpack.com/support/staging-sites/
 */
function vip_toggle_jetpack_staging_mode() {
	$is_vip_site         = defined( 'WPCOM_IS_VIP_ENV' ) && constant( 'WPCOM_IS_VIP_ENV' );
	$is_maintenance_mode = defined( 'WPCOM_VIP_SITE_MAINTENANCE_MODE' ) && WPCOM_VIP_SITE_MAINTENANCE_MODE;
	$is_production_site  = defined( 'VIP_GO_APP_ENVIRONMENT' ) && 'production' === VIP_GO_APP_ENVIRONMENT;

	// Specifically targeting data syncs here, we want to prevent Jetpack from contacting the site and potentially causing an identity crisis.
	$in_non_production_maintenance = $is_vip_site && $is_maintenance_mode && ! $is_production_site;
	if ( $in_non_production_maintenance ) {
		add_filter( 'jetpack_is_in_safe_mode', '__return_true' );
	}

	// Non-VIP sites (likely local dev or custom staging) default to staging mode. By default, JP sets all non-production sites to staging,
	// but on VIP the preprod/develop sites should keep their own real connections, since staging breaks SSO and stops data from being passed to WPcom.
	$is_staging = ! $is_vip_site || $in_non_production_maintenance;
	add_filter( 'jetpack_is_staging_site', $is_staging ? '__return_true' : '__return_false' );
}

/**
 * Add JP broken connection debug headers
 *
 * NOTE - this _must_ come _before_ jetpack/jetpack.php is loaded, b/c the signature verification is
 * performed in __construct() of the Jetpack class, so hooking after it has been loaded is too late
 *
 * $error is a WP_Error (always) and contains a "signature_details" data property with this structure:
 * The error_code has one of the following values:
 * - malformed_token
 * - malformed_user_id
 * - unknown_token
 * - could_not_sign
 * - invalid_nonce
 * - signature_mismatch
 */
function vip_jetpack_token_send_signature_error_headers( $error ) {
	if ( ! vip_is_jetpack_request() || headers_sent() || ! is_wp_error( $error ) ) {
		return;
	}

	$error_data = $error->get_error_data();

	if ( ! isset( $error_data['signature_details'] ) ) {
		return;
	}

	header( sprintf(
		'X-Jetpack-Signature-Error: %s',
		$error->get_error_code()
	) );

	header( sprintf(
		'X-Jetpack-Signature-Error-Message: %s',
		$error->get_error_message()
	) );

	header( sprintf(
		'X-Jetpack-Signature-Error-Details: %s',
		base64_encode( wp_json_encode( $error_data['signature_details'] ) )
	) );
}

add_action( 'jetpack_verify_signature_error', 'vip_jetpack_token_send_signature_error_headers' );

// Default plan object for all VIP sites.
define( 'VIP_JETPACK_DEFAULT_PLAN', array(
	'product_id'         => 'vip',
	'product_slug'       => 'vip',
	'product_name_short' => 'VIP',
	'product_variation'  => 'vip',
	'supports'           => array(
		'videopress',
		'akismet',
		'vaultpress',
		'seo-tools',
		'google-analytics',
		'wordads',
		'search',
	),
	'features'           => array(
		'active'    => array(
			'premium-themes',
			'google-analytics',
			'security-settings',
			'advanced-seo',
			'upload-video-files',
			'video-hosting',
			'send-a-message',
			'whatsapp-button',
			'social-previews',
			'donations',
			'core/audio',
			'republicize',
			'premium-content/container',
			'akismet',
			'vaultpress-backups',
			'vaultpress-backup-archive',
			'vaultpress-storage-space',
			'vaultpress-automated-restores',
			'vaultpress-security-scanning',
			'polldaddy',
			'simple-payments',
			'support',
			'wordads-jetpack',
		),
		'available' => array(
			'security-settings'             => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'advanced-seo'                  => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'upload-video-files'            => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'akismet'                       => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'send-a-message'                => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'whatsapp-button'               => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'social-previews'               => array(
				'jetpack_free',
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'google-analytics'              => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'video-hosting'                 => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'wordads-jetpack'               => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'vaultpress-backups'            => array(
				'jetpack_premium',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'vaultpress-backup-archive'     => array(
				'jetpack_premium',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'vaultpress-storage-space'      => array(
				'jetpack_premium',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'vaultpress-automated-restores' => array(
				'jetpack_premium',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'simple-payments'               => array(
				'jetpack_premium',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_business_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
			),
			'calendly'                      => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'opentable'                     => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'donations'                     => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'core/video'                    => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'core/cover'                    => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
			),
			'core/audio'                    => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'republicize'                   => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'premium-content/container'     => array(
				'jetpack_premium',
				'jetpack_business',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'support'                       => array(
				'jetpack_premium',
				'jetpack_personal',
				'jetpack_premium_monthly',
				'jetpack_business_monthly',
				'jetpack_personal_monthly',
				'jetpack_security_daily',
				'jetpack_security_daily_monthly',
				'jetpack_security_realtime',
				'jetpack_security_realtime_monthly',
				'jetpack_complete_monthly',
				'jetpack_security_t1_yearly',
				'jetpack_security_t1_monthly',
				'jetpack_security_t2_yearly',
				'jetpack_security_t2_monthly',
			),
			'premium-themes'                => array(
				'jetpack_business',
				'jetpack_business_monthly',
			),
			'vaultpress-security-scanning'  => array(
				'jetpack_business',
				'jetpack_business_monthly',
			),
			'polldaddy'                     => array(
				'jetpack_business',
				'jetpack_business_monthly',
			),
		),
	),
) );

/**
 * Prevent the jetpack_active_plan from missing.
 * All VIP sites should always have a valid Jetpack plan.
 */
add_filter( 'default_option_jetpack_active_plan', function ( $default_value ) {
	if ( true === WPCOM_IS_VIP_ENV && defined( 'VIP_JETPACK_DEFAULT_PLAN' ) ) {
		$default_value = VIP_JETPACK_DEFAULT_PLAN;
	}

	return $default_value;
} );

/** Return an incompatibility reason before any plugin code is included. */
function vip_jetpack_compatibility_error( $path ): string {
	// Hosted sites use the platform mapping; local checkouts may lack its pinned versions.
	if ( ! is_local_env() ) {
		return '';
	}
	global $wp_version;

	$requirements = get_file_data( $path, [
		'wp'  => 'Requires at least',
		'php' => 'Requires PHP',
	] );
	if ( $requirements['wp'] && version_compare( $wp_version, $requirements['wp'], '<' ) ) {
		return 'requires WordPress ' . $requirements['wp'] . ' or newer';
	}
	if ( $requirements['php'] && version_compare( PHP_VERSION, $requirements['php'], '<' ) ) {
		return 'requires PHP ' . $requirements['php'] . ' or newer';
	}
	return '';
}

/**
 * Load the jetpack plugin according to several defines:
 * - If VIP_JETPACK_SKIP_LOAD is true, Jetpack will not be loaded
 * - If WPCOM_VIP_JETPACK_LOCAL is true, Jetpack will be loaded from client-mu-plugins
 * - If VIP_JETPACK_PINNED_VERSION is defined, it will try to load this specific version
 * - Finally, it will try to load VIP_JETPACK_DEFAULT_VERSION as the fallback
 */
function vip_jetpack_load() {
	if ( defined( 'VIP_JETPACK_LOADED_VERSION' ) ) {
		return;
	}

	if ( defined( 'VIP_JETPACK_SKIP_LOAD' ) && VIP_JETPACK_SKIP_LOAD ) {
		define( 'VIP_JETPACK_LOADED_VERSION', 'none' );
		return;
	}

	$jetpack_to_test = array();

	if ( defined( 'WPCOM_VIP_JETPACK_LOCAL' ) && WPCOM_VIP_JETPACK_LOCAL ) {
		$jetpack_to_test[] = 'local';
	}

	if ( defined( 'VIP_JETPACK_PINNED_VERSION' ) ) {
		$jetpack_to_test[] = VIP_JETPACK_PINNED_VERSION;
	}

	$jetpack_to_test[] = VIP_JETPACK_DEFAULT_VERSION;

	// Because the versioned jetpack folders will live outside this repository, we want
	// to have a backup to unversioned "jetpack" folder
	$jetpack_to_test[] = '';

	$incompatible = [];

	// Walk through all candidates and load the first compatible one.
	foreach ( $jetpack_to_test as $version ) {
		if ( 'local' === $version ) {
			$path = WPCOM_VIP_CLIENT_MU_PLUGIN_DIR . '/jetpack/jetpack.php';
		} elseif ( '' === $version ) {
			$path = WPVIP_MU_PLUGIN_DIR . '/jetpack/jetpack.php';
		} else {
			$path = WPVIP_MU_PLUGIN_DIR . "/jetpack-$version/jetpack.php";
		}

		if ( file_exists( $path ) ) {
			$compatibility_error = vip_jetpack_compatibility_error( $path );
			if ( $compatibility_error ) {
				$incompatible[] = $path . ' ' . $compatibility_error;
				continue;
			}
			// In a rare edge case, the plugin could be present in `active_plugins` option,
			// That would lead to Jetpack Autoloader Guard trying to load autoloaders for `jetpack` and `jetpack-$version`
			// This in turn would lead to a fatal error, when jetpack and jetpack-$version are the same version.
			add_filter( 'option_active_plugins', function ( $option ) {
				if ( ! is_array( $option ) ) {
					return $option;
				}

				foreach ( $option as $i => $plugin ) {
					if ( str_ends_with( $plugin, '/jetpack.php' ) ) {
						unset( $option[ $i ] );
						break;
					}
				}
				return $option;
			} );

			if ( is_multisite() ) {
				// The same edge case as above, but for when Jetpack is network activated.
				add_filter( 'site_option_active_sitewide_plugins', function ( $option ) {
					if ( ! is_array( $option ) ) {
						return $option;
					}

					foreach ( $option as $plugin => $i ) {
						if ( str_ends_with( $plugin, '/jetpack.php' ) ) {
							unset( $option[ $plugin ] );
							break;
						}
					}
					return $option;
				} );
			}

			require_once $path;
			if ( class_exists( 'Jetpack' ) ) {
				define( 'VIP_JETPACK_LOADED_VERSION', $version );
			} else {
				trigger_error( 'Jetpack could not be loaded and initialized due to a bootstrapping issue.', E_USER_WARNING );
			}

			// We should break even if we failed to load Jetpack, because some constants like JETPACK_VERSION were probably already set
			break;

			// Trigger a E_USER_WARNING in non-production environments if the pinned version could not be loaded.
		} elseif ( ! file_exists( $path ) && defined( 'VIP_JETPACK_PINNED_VERSION' ) && wp_in( constant( 'VIP_JETPACK_PINNED_VERSION' ), $path ) ) {
			if ( ! defined( 'VIP_GO_APP_ENVIRONMENT' ) || 'production' !== constant( 'VIP_GO_APP_ENVIRONMENT' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				trigger_error( 'Jetpack loading error: ' . constant( 'VIP_JETPACK_PINNED_VERSION' ) . ' could not be loaded, loading ' . constant( 'VIP_JETPACK_DEFAULT_VERSION' ) . ' instead.', E_USER_WARNING );
			}
		}
	}

	if ( ! defined( 'VIP_JETPACK_LOADED_VERSION' ) && $incompatible ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Runtime diagnostic, not HTML.
		trigger_error( 'Jetpack was not loaded: ' . implode( '; ', $incompatible ) . '. Install a compatible Jetpack version or use a supported WordPress version.', E_USER_WARNING );
	}

	/**
	 * Enables object caching for the response sent by Instagram when querying for Instagram image HTML.
	 *
	 * This cannot be included inside Jetpack because it ships with caching disabled by default.
	 * By enabling caching it's possible to save time in uncached page renders.
	 *
	 * We need Jetpack to be loaded as this has been deprecated in version 9.1, and if the filter is
	 * added in that version or newer, a warning is shown on every WordPress request
	 */
	if ( defined( 'JETPACK__VERSION' ) && version_compare( JETPACK__VERSION, '9.1', '<' ) ) {
		add_filter( 'instagram_cache_oembed_api_response_body', '__return_true' );
	}

	if ( defined( 'VIP_JETPACK_LOADED_VERSION' ) && 'none' !== VIP_JETPACK_LOADED_VERSION ) {
		// Configure the staging mode flag before we load the plugin, preventing any load order issues.
		vip_toggle_jetpack_staging_mode();

		require_once __DIR__ . '/vip-jetpack/vip-jetpack.php';
	}
}

if ( ! defined( 'WP_INSTALLING' ) ) {
	vip_jetpack_load();
}

// The Jetpack connection owner's account stays when Jetpack is skipped or can't load, so keep its protections either way.
require_once __DIR__ . '/vip-jetpack/connection-pilot/class-jetpack-connection-attendant.php';
Automattic\VIP\Jetpack\Connection_Pilot\Attendant::instance();

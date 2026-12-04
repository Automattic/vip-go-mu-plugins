<?php
/**
 * Integration: Encypher Provenance.
 *
 * @package Automattic\VIP\Integrations
 */

namespace Automattic\VIP\Integrations;

// Deploys are non-atomic, so this file can arrive before the trait it uses. Without the trait, skip
// declaring the class, which leaves the integration unregistered until the deploy finishes.
if ( ! file_exists( __DIR__ . '/bundled-plugin-loader.php' ) ) {
	return;
}

require_once __DIR__ . '/bundled-plugin-loader.php';

/**
 * Loads the Encypher Provenance integration, a partner plugin from Encypher Corporation.
 *
 * VIP chooses when each Encypher Provenance release ships, so this loads one exact version and
 * never the latest folder present. Shipping a new release means adding its folder to
 * vip-integrations/ and bumping VERSION; rolling back means reverting that bump.
 *
 * @private
 */
class EncypherProvenanceIntegration extends Integration {
	use LoadsLatestBundledPlugin;

	/**
	 * The Encypher Provenance release to load, from vip-integrations/encypher-provenance-<VERSION>/.
	 */
	const VERSION = '2.6.5';

	public function is_loaded(): bool {
		// Defined at the top of the plugin's entry file.
		return defined( 'ENCYPHER_PROVENANCE_VERSION' );
	}

	public function configure(): void {
		// Encypher Provenance is site-scoped: on multisite, each network site has its own API key and
		// organization, and a network site without them gets an empty config, which the plugin
		// reports to administrators and refuses to sign with.
		if ( ! defined( 'VIP_ENCYPHER_PROVENANCE_CONFIG' ) ) {
			define( 'VIP_ENCYPHER_PROVENANCE_CONFIG', is_multisite() ? $this->get_network_site_config() : $this->get_env_config() );
		}
	}

	public function load(): void {
		$this->load_latest_bundled_plugin( 'encypher-provenance.php' );
	}

	/**
	 * Get the folder of the pinned release.
	 *
	 * Despite the name, which the shared loader requires, this returns only the pinned VERSION. It
	 * returns null when that folder is missing, so the integration fails closed instead of falling
	 * back to another release.
	 *
	 * @return string|null The pinned release's directory, or null when it is not bundled.
	 */
	public function get_latest_version(): ?string {
		$directory = 'encypher-provenance-' . static::VERSION;

		return is_dir( WPVIP_MU_PLUGIN_DIR . '/vip-integrations/' . $directory ) ? $directory : null;
	}
}

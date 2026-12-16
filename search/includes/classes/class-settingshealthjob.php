<?php

namespace Automattic\VIP\Search;

use Automattic\VIP\Search\Health;
use Automattic\VIP\Utils\Alerts;
use ElasticPress\Indexable;
use WP_Error;

require_once __DIR__ . '/class-health.php';

class SettingsHealthJob {

	/**
	 * The name of the scheduled cron event to run the health check
	 */
	const CRON_EVENT_NAME = 'vip_search_settings_health';

	/**
	 * The name of the scheduled cron event to build the new index version out to meet minimum shard requirements
	 */
	const CRON_EVENT_BUILD_NAME = 'vip_search_build_new_index_version';

	/**
	 * The name of the option lock when an new index version is already being built
	 */
	const BUILD_LOCK_NAME = 'vip_search_cron_new_version_building_lock';

	/**
	 * The name of the option to store the last ID processed by the re-building job.
	 */
	const LAST_PROCESSED_ID_OPTION = 'vip_search_cron_last_processed_id';

	/**
	 * The name of the transient to store whether a re-building job is in progress.
	 */
	const BUILD_IN_PROGRESS_TRANSIENT = 'vip_search_cron_new_version_building_now';

	/**
	 * Instance of the Health class
	 *
	 * Useful for overriding in tests via dependency injection
	 *
	 * @var Health
	 */
	public $health;

	/**
	 * Instance of Search class
	 *
	 * Useful for overriding (dependency injection) for tests
	 *
	 * @var \Automattic\VIP\Search\Search
	 */
	public $search;

	/**
	 * Instance of \ElasticPress\Indexables
	 *
	 * Useful for overriding (dependency injection) for tests
	 *
	 * @var \ElasticPress\Indexables
	 */
	public $indexables;

	/**
	 * Force disable for the specific env ids
	 *
	 * @var int[]
	 */
	public $health_check_disabled_sites = array();

	public function __construct( \Automattic\VIP\Search\Search $search ) {
		$this->search     = $search;
		$this->health     = new Health( $search );
		$this->indexables = \ElasticPress\Indexables::factory();
	}

	/**
	 * Initialize the job class
	 *
	 * @access  public
	 */
	public function init() {
		// We always add this action so that the job can unregister itself if it no longer should be running
		add_action( self::CRON_EVENT_NAME, [ $this, 'check_settings_health' ] );

		add_action( self::CRON_EVENT_BUILD_NAME, [ $this, 'build_new_index' ], 10, 2 );

		add_action( 'ep_cli_post_bulk_index', [ $this, 'update_last_processed_id' ] );

		// Clean-up last processed ID option
		add_action( 'ep_wp_cli_pre_index', [ $this, 'delete_last_processed_id' ], 10, 2 );
		add_action( 'ep_wp_cli_after_index', [ $this, 'delete_last_processed_id' ] ); // 1 arg: always clears, even for a resumed build

		if ( $this->is_enabled() ) {
			$this->schedule_job();
		} else {
			$this->disable_job();
		}
	}

	/**
	 * Schedule settings health check job
	 */
	public function schedule_job() {
		if ( ! wp_next_scheduled( self::CRON_EVENT_NAME ) ) {
			wp_schedule_event( time(), 'hourly', self::CRON_EVENT_NAME );
		}
	}

	/**
	 * Disable health check job
	 */
	public function disable_job() {
		if ( wp_next_scheduled( self::CRON_EVENT_NAME ) ) {
			wp_clear_scheduled_hook( self::CRON_EVENT_NAME );
			wp_clear_scheduled_hook( self::CRON_EVENT_BUILD_NAME );
		}
	}

	/**
	 * Check settings health
	 */
	public function check_settings_health() {

		\Automattic\VIP\Logstash\log2logstash(
			[
				'severity' => 'info',
				'feature'  => 'search_health_job',
				'message'  => 'Checking index settings health',
				'blog_id'  => get_current_blog_id(),
				'extra'    => [
					'homeurl' => home_url(),
				],
			]
		);

		$unhealthy_indexables = $this->health->get_index_settings_health_for_all_indexables();

		if ( ! empty( $unhealthy_indexables ) ) {
			$this->process_indexables_settings_health_results( $unhealthy_indexables );
		}
	}

	public function process_indexables_settings_health_results( $results ) {
		// If the whole thing failed, error
		if ( is_wp_error( $results ) ) {
			$message = sprintf(
				'Application %s: Error while validating index settings for %s: %s',
				FILES_CLIENT_SITE_ID,
				home_url(),
				$results->get_error_message()
			);

			$this->send_alert( '#vip-go-es-alerts', $message, 2 );

			return;
		}

		foreach ( $results as $indexable_slug => $versions ) {
			if ( is_wp_error( $versions ) ) {
				if ( 'es_index_settings_failed' === $versions->get_error_code() ) {
					// Elasticsearch errors are already logged per request, and an outage would make every site's run alert, so only log
					\Automattic\VIP\Logstash\log2logstash(
						array(
							'severity' => 'warning',
							'feature'  => 'search_health_job',
							'message'  => $versions->get_error_message(),
							'extra'    => [
								'homeurl'   => home_url(),
								'indexable' => $indexable_slug,
							],
						)
					);
				} else {
					$message = sprintf(
						'Application %s: Error while validating index settings for indexable %s on %s: %s',
						FILES_CLIENT_SITE_ID,
						$indexable_slug,
						home_url(),
						$versions->get_error_message()
					);

					$this->send_alert( '#vip-go-es-alerts', $message, 2 );
				}

				continue;
			}

			// Each individual entry in $versions is an array of results, one per index version
			foreach ( $versions as $result ) {
				// Only alert if inconsistencies found
				if ( empty( $result['diff'] ) ) {
					continue;
				}

				if ( isset( $result['diff']['index.number_of_shards'] ) && 1 === count( $result['diff'] )
					&& false !== get_option( self::BUILD_LOCK_NAME ) ) {
					// Don't keep alerting if it's an active index in process of being re-built.
					continue;
				}

				$message = sprintf(
					'Application %s: Index settings inconsistencies found for %s: (indexable: %s, index_version: %d, index_name: %s, diff: %s)',
					FILES_CLIENT_SITE_ID,
					home_url(),
					$indexable_slug,
					$result['index_version'],
					$result['index_name'],
					var_export( $result['diff'], true )     // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				);

				$this->send_alert( '#vip-go-es-alerts', $message, 2, "{$indexable_slug}" );
			}
		}

		$this->heal_index_settings( $results );
	}

	public function heal_index_settings( $unhealthy_indexables ) {
		foreach ( $unhealthy_indexables as $indexable_slug => $versions ) {
			if ( is_wp_error( $versions ) ) {
				continue;
			}

			/** @var Indexable|bool|WP_Error */
			$indexable = $this->indexables->is_active( $indexable_slug ) ? $this->indexables->get( $indexable_slug ) : false;

			if ( is_wp_error( $indexable ) || ! $indexable ) {
				$error_message = is_wp_error( $indexable ) ? /** @var WP_Error $indexable */ $indexable->get_error_message() : 'Indexable not found';
				$message       = sprintf(
					'Application %s: Failed to load indexable %s when healing index settings on %s: %s',
					FILES_CLIENT_SITE_ID,
					$indexable_slug,
					home_url(),
					$error_message
				);

				$this->send_alert( '#vip-go-es-alerts', $message, 2 );

				continue;
			}

			// Each individual entry in $versions is an array of results, one per index version.
			foreach ( $versions as $result ) {
				if ( empty( $result['diff'] ) ) {
					continue;
				}

				// Check if index needs to be re-built in the background.
				if ( isset( $result['diff']['index.number_of_shards'] ) ) {
					$this->maybe_process_build( $indexable );
				}

				$diff = $this->health::limit_index_settings_to_keys( $result['diff'], $this->health::INDEX_SETTINGS_HEALTH_AUTO_HEAL_KEYS );
				if ( empty( $diff ) ) {
					continue;
				}

				$options = array();
				if ( isset( $result['index_version'] ) ) {
					$options['index_version'] = $result['index_version'];
				}

				$result = $this->health->heal_index_settings_for_indexable( $indexable, $options );
				if ( is_wp_error( $result['result'] ) || false === $result['result'] ) {
					$message = sprintf(
						'Application %s: Failed to heal index settings for indexable %s and index version %d on %s: %s',
						FILES_CLIENT_SITE_ID,
						$indexable_slug,
						$result['index_version'],
						home_url(),
						is_wp_error( $result['result'] ) ? $result['result']->get_error_message() : 'Unknown error',
					);

					$this->send_alert( '#vip-go-es-alerts', $message, 2 );
				}
			}
		}
	}

	/**
	 * Send an alert
	 *
	 * @param string $channel IRC / Slack channel to send message to
	 * @param string $message The message to send
	 * @param int $level Alert level
	 * @param string $type content type
	 *
	 * @return bool Bool indicating if sending succeeded, failed or skipped
	 */
	public function send_alert( $channel, $message, $level, $type = '' ) {
		// We only want to send an alert if a consistency check didn't correct itself in two intervals.
		if ( $type ) {
			$cache_key = "healthcheck_alert_seen:{$type}";
			if ( false === wp_cache_get( $cache_key, Cache::CACHE_GROUP_KEY ) ) {
				$cron_interval = 1 * \HOUR_IN_SECONDS;
				// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
				wp_cache_set( $cache_key, 1, Cache::CACHE_GROUP_KEY, round( $cron_interval * 1.5 ) );
				return false;
			}

			wp_cache_delete( $cache_key, Cache::CACHE_GROUP_KEY );
		}

		return Alerts::chat( $channel, $message, $level );
	}

	/**
	 * Store last processed post ID into option during bulk indexing operation.
	 *
	 * @param array $objects Objects being indexed
	 *
	 * @return void
	 */
	public function update_last_processed_id( $objects ) {
		if ( ! wp_doing_cron() ) {
			return;
		}

		update_option( self::LAST_PROCESSED_ID_OPTION, array_key_last( $objects ) );
		set_transient( self::BUILD_IN_PROGRESS_TRANSIENT, true, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Delete last processed post ID as part of clean-up.
	 *
	 * @param array $args       CLI positional args, when called from a CLI index hook.
	 * @param array $assoc_args CLI associative args, when called from ep_wp_cli_pre_index.
	 *
	 * @return void
	 */
	public function delete_last_processed_id( $args = [], $assoc_args = [] ) {
		// A resumed build (upper-limit-object-id set) keeps its resume point until its first batch replaces it,
		// so a run that dies before then can still be resumed.
		if ( ! wp_doing_cron() || ! empty( $assoc_args['upper-limit-object-id'] ) ) {
			return;
		}

		if ( false !== get_option( self::LAST_PROCESSED_ID_OPTION ) ) {
			delete_option( self::LAST_PROCESSED_ID_OPTION );
			delete_transient( self::BUILD_IN_PROGRESS_TRANSIENT );
		}
	}

	/**
	 * Determine whether to schedule an event to build new index as part of auto healing or resume
	 * it from where it left off (if the process has unexpectedly died).
	 *
	 * @param object $indexable The Indexable we want to rebuild.
	 */
	public function maybe_process_build( $indexable ) {
		$build_index_lock = get_option( self::BUILD_LOCK_NAME );
		if ( false !== $build_index_lock ) {
			// There's an on-going build in process, so we need to check how to process it.
			$process_build = $this->check_process_build();
			switch ( $process_build ) {
				case 'resume':
					// Indexing process was interrupted, let's restart it with the
					$last_processed_id = get_option( self::LAST_PROCESSED_ID_OPTION );
					if ( ! wp_next_scheduled( self::CRON_EVENT_BUILD_NAME, [ $indexable->slug, $last_processed_id ] ) ) {
						wp_schedule_single_event( time() + 30, self::CRON_EVENT_BUILD_NAME, [ $indexable->slug, $last_processed_id ] );
					}
					break;
				case 'swap':
					$this->alert_to_swap_index_versions( $indexable );
					break;
				case 'in-progress':
				default:
					return;
			}
		} else {
			$current_versions = $this->search->versioning->get_versions( $indexable );
			if ( count( $current_versions ) > 1 ) {
				// Do not schedule new index build if index version limit is reached (2 versions per Indexable).
				$message = sprintf(
					'Application %s: Cannot automatically build new %s index on %s to meet shard requirements. Please ensure there is less than 2 index versions.',
					FILES_CLIENT_SITE_ID,
					$indexable->slug,
					home_url()
				);
				$this->send_alert( '#vip-go-es-alerts', $message, 2 );
			} elseif ( ! wp_next_scheduled( self::CRON_EVENT_BUILD_NAME, [ $indexable->slug ] ) ) {
				wp_schedule_single_event( time() + 30, self::CRON_EVENT_BUILD_NAME, [ $indexable->slug ] );
			}
		}
	}

	/**
	 * Build new index or resume index building in progress as part of auto healing to ensure shard requirements are met.
	 *
	 * @param string $indexable_slug The slug of the Indexable we want to rebuild.
	 * @param int|bool $last_processed_id The ID of the last indexed object. Defaults false.
	 */
	public function build_new_index( $indexable_slug, $last_processed_id = false ) {
		if ( false === $last_processed_id ) {
			add_option( self::BUILD_LOCK_NAME, time() ); // Set lock for starting build.
		}

		$indexable = $this->indexables->is_active( $indexable_slug ) ? $this->indexables->get( $indexable_slug ) : false;
		if ( ! $indexable ) {
			$indexable = new WP_Error( 'indexable-not-found', sprintf( 'Indexable %s not found - is the feature active?', $indexable_slug ) );
		}
		if ( is_wp_error( $indexable ) ) {
			$message = sprintf(
				'Application %s: An error occurred during build of new %s index on %s for shard requirements: %s',
				FILES_CLIENT_SITE_ID,
				$indexable_slug,
				home_url(),
				$indexable->get_error_message()
			);
			$this->send_alert( '#vip-go-es-alerts', $message, 2 );

			return;
		}

		if ( false === $last_processed_id ) {
			// Only create new index version if it is a new build.
			$new_version = $this->search->versioning->add_version( $indexable );
			if ( is_wp_error( $new_version ) ) {
				$message = sprintf(
					'Application %s: An error occurred during adding new %s index on %s for shard requirements: %s',
					FILES_CLIENT_SITE_ID,
					$indexable_slug,
					home_url(),
					$new_version->get_error_message()
				);
				$this->send_alert( '#vip-go-es-alerts', $message, 2 );

				return;
			}
		}

		$current_versions = $this->search->versioning->get_versions( $indexable );
		if ( count( $current_versions ) > 1 ) {
			$new_version = $this->search->versioning->set_current_version_number( $indexable, 'next' );
			if ( is_wp_error( $new_version ) ) {
				$message = sprintf(
					'Application %s: An error occurred during setting new %s index on %s for shard requirements: %s',
					FILES_CLIENT_SITE_ID,
					$indexable_slug,
					home_url(),
					$new_version->get_error_message()
				);
				$this->send_alert( '#vip-go-es-alerts', $message, 2 );
	
				return;
			}
		} else {
			// If we're in a weird state where we have 1 version or less, we should not be attempting to build a new index.
			// Instead, let's clean-up the locks and return. If we don't do this, we'll end up in a loop.
			$this->clean_up();

			return;
		}

		// Do the indexing.
		$cmd        = new \ElasticPress\Command();
		$args       = [];
		$assoc_args = [
			'yes'        => true,
			'indexables' => $indexable_slug,
		];
		if ( $last_processed_id ) {
			$assoc_args['upper-limit-object-id'] = (int) $last_processed_id;
		}
		$cmd->sync( $args, $assoc_args );

		update_option( self::LAST_PROCESSED_ID_OPTION, 'Indexing completed' );

		\Automattic\VIP\Logstash\log2logstash(
			array(
				'severity' => 'info',
				'feature'  => 'search_versioning',
				'message'  => 'Built new index to meet shard requirements',
				'extra'    => [
					'homeurl'   => home_url(),
					'indexable' => $indexable->slug,
					'new_index' => $this->search->versioning->get_inactive_version_number( $indexable ),
					'container' => gethostname(),
				],
			)
		);
	}

	/**
	 * Check the in-process build and determine how to handle it.
	 *
	 * @return string|bool Returns the next step: 'in-progress', 'resume', or 'swap'.
	 *
	 */
	protected function check_process_build() {
		$last_processed_id = get_option( self::LAST_PROCESSED_ID_OPTION );
		if ( 'Indexing completed' === $last_processed_id ) {
			return 'swap';
		}
		$in_progress = get_transient( self::BUILD_IN_PROGRESS_TRANSIENT );
		if ( false !== $in_progress ) {
			return 'in-progress';
		} elseif ( is_numeric( $last_processed_id ) ) {
			return 'resume';
		}

		return false;
	}

	/**
	 * Alert to activate new index version and delete old one.
	 *
	 * @param object $Indexable Indexable object we want to swap out
	 */
	public function alert_to_swap_index_versions( $indexable ) {
		$old_version = $this->search->versioning->get_active_version_number( $indexable );
		$new_version = $this->search->versioning->get_inactive_version_number( $indexable );
		if ( is_wp_error( $new_version ) ) {
			$message = sprintf(
				'Application %s: An error occurred locating the newly built index on %s for shard requirements (%s)',
				FILES_CLIENT_SITE_ID,
				$indexable->slug,
				home_url(),
				$new_version->get_error_message()
			);
			$this->send_alert( '#vip-go-es-alerts', $message, 2 );

			return;
		}

		$message = sprintf(
			'Application %s: New index built to meet shard requirements. Please activate %s index to new version "%d" from "%d" for %s. Index health must be validated with `wp vip-search health validate-counts`.',
			FILES_CLIENT_SITE_ID,
			$indexable->slug,
			$new_version,
			$old_version,
			home_url(),
		);
		$this->send_alert( '#vip-go-es-alerts', $message, 2 );

		$this->clean_up();
	}

	/**
	 * Clean-up after the build process is complete.
	 * 
	 * @return void
	 */
	public function clean_up() {
		$this->delete_last_processed_id();
		delete_option( self::BUILD_LOCK_NAME );
	}

	/**
	 * Is settings health check job enabled
	 *
	 * @return bool True if job is enabled. Else, false
	 */
	public function is_enabled() {
		if ( defined( 'DISABLE_VIP_SEARCH_HEALTHCHECKS' ) && true === constant( 'DISABLE_VIP_SEARCH_HEALTHCHECKS' ) ) {
			return false;
		}

		if ( defined( 'VIP_GO_APP_ID' ) && in_array( constant( 'VIP_GO_APP_ID' ), $this->health_check_disabled_sites, true ) ) {
			return false;
		}

		$enabled_environments = apply_filters( 'vip_search_healthchecks_enabled_environments', array( 'production' ) );

		$enabled = in_array( constant( 'VIP_GO_ENV' ), $enabled_environments, true );

		/**
		 * Filter whether to enable VIP search healthcheck
		 *
		 * @param bool $enable True to enable the healthcheck cron job
		 */
		return apply_filters( 'enable_vip_search_healthchecks', $enabled );
	}
}

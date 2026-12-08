<?php

namespace Automattic\VIP\Search\Queue;

use Automattic\VIP\Search\Queue;
use Automattic\WP\Cron_Control\Events_Store;
use ElasticPress\Indexables;
use WP_Error;

class Cron {
	/**
	 * The name of the cron event to run the index processing
	 */
	const PROCESSOR_CRON_EVENT_NAME = 'vip_search_queue_processor';

	/**
	 * How many objects to re-index at a time in a single cron job
	 */
	const PROCESSOR_MAX_OBJECTS_PER_CRON_EVENT = 500;

	/**
	 * The name of the recurring cron event that checks for any unscheduled or deadlocked jobs
	 */
	const SWEEPER_CRON_EVENT_NAME = 'vip_search_queue_sweeper';

	/**
	 * Custom cron interval name for the "sweeper"
	 */
	const SWEEPER_CRON_INTERVAL_NAME = 'vip_search_queue_sweeper_interval';

	/**
	 * Custom cron interval value
	 */
	const SWEEPER_CRON_INTERVAL = 1 * \MINUTE_IN_SECONDS;

	/**
	 * The lock to prevent multiple instances of the sweeper from running
	 */
	const SWEEPER_CRON_LOCK = 'vip_search_queue_sweeper_lock';

	/**
	 * The name of the cron event for processing term updates
	 */
	const TERM_UPDATE_CRON_EVENT_NAME = 'vip_search_term_update';

	/**
	 * The number of objects queued per batch for term updates
	 */
	const TERM_UPDATE_BATCH_SIZE = 25000;

	/**
	 * Queue priority for posts requeued after a term change: after edits queued while indexing is ratelimited (5), so they
	 * don't wait behind a large term, and before other bulk work (15)
	 */
	const TERM_UPDATE_PRIORITY = 10;

	/**
	 * The maximum number if processor jobs allowed at one time
	 */
	const MAX_PROCESSOR_JOB_COUNT = 3;

	/**
	 * Instance of Automattic\VIP\Search\Queue that created this Cron instance
	 * @var Queue
	 */
	public $queue;

	/**
	 * Initialize the job class
	 *
	 * @access public
	 */
	public function init() {
		// We always add this action so that the job can unregister itself if it no longer should be running
		add_action( self::PROCESSOR_CRON_EVENT_NAME, [ $this, 'process_jobs' ] );
		add_action( self::SWEEPER_CRON_EVENT_NAME, [ $this, 'sweep_jobs' ] );
		add_action( self::TERM_UPDATE_CRON_EVENT_NAME, [ $this, 'queue_posts_for_term_taxonomy_id' ] );

		add_filter( 'a8c_cron_control_concurrent_event_whitelist', [ $this, 'configure_concurrency' ] );

		if ( ! $this->is_enabled() ) {
			return;
		}

		// Add the custom cron schedule
		// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_filter( 'cron_schedules', [ $this, 'filter_cron_schedules' ] );

		// Hook into init actions(except for init) to ensure cron-control has already been loaded
		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			add_action( 'wp_loaded', [ $this, 'schedule_sweeper_job' ], 0 );
		} else {
			add_action( 'admin_init', [ $this, 'schedule_sweeper_job' ], 0 );
		}
	}

	public function get_max_concurrent_processor_job_count() {
		if ( defined( 'VIP_GO_ENV' ) && constant( 'VIP_GO_ENV' ) !== 'production' ) {
			return 1;
		}

		$allowed_total_concurrency = (int) ceil( constant( 'Automattic\\WP\\Cron_Control\\JOB_CONCURRENCY_LIMIT' ) / 4 );
		return min( self::MAX_PROCESSOR_JOB_COUNT, $allowed_total_concurrency );
	}

	/**
	 * Make job processing = indexing of documents run concurrently. This should help with handling spikes
	 * of bulk reindexing as well as keep cron's option used for queued jobs small, by processing them faster.
	 *
	 * Also, we want to make sure to only take up to 25% of available cron concurrency capacity, so that other
	 * cron jobs can still be processed without a big impact.
	 */
	public function configure_concurrency( $whitelist ) {
		$whitelist[ self::PROCESSOR_CRON_EVENT_NAME ] = $this->get_max_concurrent_processor_job_count();

		return $whitelist;
	}

	/**
	 * Schedule sweeper job
	 *
	 * This event checks for any queued items that haven't yet been scheduled, and any that are deadlocked
	 */
	public function schedule_sweeper_job() {
		if ( ! wp_next_scheduled( self::SWEEPER_CRON_EVENT_NAME ) ) {
			wp_schedule_event( time(), self::SWEEPER_CRON_INTERVAL_NAME, self::SWEEPER_CRON_EVENT_NAME );
		}
	}

	/**
	 * Disable recurring sweeper job
	 */
	public function disable_sweeper_job() {
		if ( wp_next_scheduled( self::SWEEPER_CRON_EVENT_NAME ) ) {
			wp_clear_scheduled_hook( self::SWEEPER_CRON_EVENT_NAME );
		}
	}

	/**
	 * Filter `cron_schedules` output
	 *
	 * Add the custom interval to WP cron schedule
	 *
	 * @param array $schedule
	 *
	 * @return mixed
	 */
	public function filter_cron_schedules( $schedule ) {
		if ( isset( $schedule[ self::SWEEPER_CRON_INTERVAL_NAME ] ) ) {
			return $schedule;
		}

		$schedule[ self::SWEEPER_CRON_INTERVAL_NAME ] = [
			'interval' => self::SWEEPER_CRON_INTERVAL,
			'display'  => __( 'VIP Search index queue job creator time interval' ),
		];

		return $schedule;
	}

	/**
	 * Process a batch of jobs via cron
	 *
	 * This is the cron hook for indexing a batch of objects
	 *
	 * @param array $options Exact job IDs and checkout marker, or a legacy option or ID range
	 */
	public function process_jobs( $options ) {
		if ( isset( $options['job_ids'] ) ) {
			if ( empty( $options['claim'] ) || ! is_string( $options['claim'] )
				|| ! is_string( $options['job_ids'] ) || ! preg_match( '/^[0-9]+(?:,[0-9]+)*$/D', $options['job_ids'] ) ) {
				return;
			}

			$this->queue->process_claimed_jobs( explode( ',', $options['job_ids'] ), $options['claim'] );
			return;
		}

		// Events scheduled before the rollout may still reference a non-autoloaded option or an ID range.
		if ( ! empty( $options['option'] ) ) {
			$job_ids = get_option( $options['option'] );
			delete_option( $options['option'] );

			if ( ! is_array( $job_ids ) ) {
				$this->queue->logger->log( 'warning', 'search_queue', 'Missing or invalid legacy search batch option', [ 'homeurl' => home_url() ] );
				return;
			}

			$jobs = $this->queue->get_jobs_by_ids( $job_ids );
		} elseif ( isset( $options['min_id'], $options['max_id'] ) ) {
			$jobs = $this->queue->get_jobs_by_range( $options['min_id'], $options['max_id'] );
		} else {
			return;
		}

		if ( empty( $jobs ) ) {
			return;
		}

		$this->queue->process_jobs( $jobs );
	}

	/**
	 * Given a term taxonomy id, queue all posts for reindexing that match it
	 *
	 * @param int $term_taxonomy_id The term taxonomy id you want to index
	 */
	public function queue_posts_for_term_taxonomy_id( $term_taxonomy_id ) {
		$indexable = Indexables::factory()->get( 'post' );

		// Only proceed if indexable post types and statuses are defined correctly
		if ( empty( $indexable->get_indexable_post_types() ) || empty( $indexable->get_indexable_post_status() ) ) {
			return;
		}

		// Indexing's own query: it matches the posts that indexing would, and pages by post ID instead of an offset
		$args = array( 'per_page' => self::TERM_UPDATE_BATCH_SIZE );

		// Runs after customers' indexing filters, which may replace tax_query or rebuild the args, so the query stays on this
		// term instead of queueing the whole site, and returns IDs
		$term_only = static function ( $args ) use ( $term_taxonomy_id ) {
			$term = array(
				'field' => 'term_taxonomy_id',
				'terms' => $term_taxonomy_id,
			);

			// An empty clause would match nothing, so only nest a filter's own tax_query
			if ( ! empty( $args['tax_query'] ) ) {
				$term = array(
					'relation' => 'AND',
					$args['tax_query'],
					$term,
				);
			}

			$args['tax_query'] = array( $term ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			$args['fields']    = 'ids';

			return $args;
		};
		add_filter( 'ep_index_posts_args', $term_only, PHP_INT_MAX );

		while ( true ) {
			$post_ids = $indexable->query_db( $args )['objects'];

			// Each page has lower post IDs than the last, so the cursor is the page's lowest. Without paging by ID (a filter
			// set post__in, an offset or ep_indexing_advanced_pagination) the same page comes back: stop instead of queueing
			// it forever. If a filter changed the order, pages still don't overlap, so this ends after the term's posts.
			if ( ! $post_ids || min( $post_ids ) >= ( $args['ep_indexing_last_processed_object_id'] ?? PHP_INT_MAX ) ) {
				break;
			}

			$this->queue->queue_objects( $post_ids, 'post', array( 'priority' => self::TERM_UPDATE_PRIORITY ) );

			// Copy this page's jobs to the inactive index versions now, rather than keep every queued post in memory until
			// shutdown, and drop the local object cache's copy of each post's last index time
			\Automattic\VIP\Search\Search::instance()->versioning->action__shutdown();
			vip_reset_local_object_cache();

			$args['ep_indexing_last_processed_object_id'] = min( $post_ids );
		}

		remove_filter( 'ep_index_posts_args', $term_only, PHP_INT_MAX );
	}

	/**
	 * Find objects that need to be processed (in a batch) and schedule an event to process them
	 *
	 * This is intended to be a "sweep" of any objects that may have been missed - as stuff gets queued,
	 * we schedule vip_search_queue_processor events immediately, but this helps find anything that fell through
	 * the cracks (fatal error or something) as well as identify deadlocks
	 */
	public function sweep_jobs() {
		// Check if job has been disabled
		if ( ! $this->is_enabled() ) {
			$this->disable_sweeper_job();
		}

		if ( true !== wp_cache_add( self::SWEEPER_CRON_LOCK, time(), 'vip', 5 * MINUTE_IN_SECONDS ) ) {
			// Bail if it's already running.
			return;
		}

		$this->queue->free_deadlocked_jobs();

		$job_count     = $this->get_processor_job_count();
		$max_job_count = $this->get_max_concurrent_processor_job_count();

		while ( ! is_wp_error( $job_count ) && $job_count < $max_job_count ) {
			$schedule_success = $this->schedule_batch_job();

			// A WP_Error means the event couldn't be scheduled due to concurrency limit.
			// FALSE means an empty queue, so there's nothing to do here anymore.
			if ( is_wp_error( $schedule_success ) || false === $schedule_success ) {
				break;
			}

			$job_count = $this->get_processor_job_count();
		}

		wp_cache_delete( self::SWEEPER_CRON_LOCK, 'vip' );
	}

	/**
	 * Get the number of processor jobs already scheduled.
	 *
	 * @return int|WP_Error - count of jobs or error if we failed to fetch the current number.
	 */
	public function get_processor_job_count() {
		// If cron control isn't available, only schedule one job
		if ( ! class_exists( Events_Store::class ) ) {
			return new \WP_Error( 'vip-search-cron-no-events-store', 'Automattic\\WP\\Cron_Control\\Events_Store is not defined' );
		}

		global $wpdb;

		/** @var Events_Store */
		$event_store = Events_Store::instance();
		$table_name  = $event_store->get_table_name();

		$current_processor_job_count = $wpdb->get_var( "SELECT COUNT(*) FROM $table_name WHERE action = 'vip_search_queue_processor' AND status != 'complete'" ); // Cannot prepare table name. @codingStandardsIgnoreLine

		// If null, only schedule one job
		if ( is_null( $current_processor_job_count ) ) {
			return new \WP_Error( 'vip-search-cron-processor-count', 'Could not find the current search queue processor count' );
		}

		return intval( $current_processor_job_count );
	}

	/**
	 * Checkout items from queue and schedule a job to process them.
	 *
	 * @return boolean|WP_Error true if scheduling went well, false if there are no items to schedule, error otherwise
	 */
	public function schedule_batch_job() {
		// Find jobs to process
		$jobs = $this->queue->checkout_jobs( self::PROCESSOR_MAX_OBJECTS_PER_CRON_EVENT );

		if ( empty( $jobs ) ) {
			return false;
		}

		// The checkout marker also distinguishes retries of the same IDs for cron's duplicate check.
		$batch = [
			'job_ids' => implode( ',', wp_list_pluck( $jobs, 'job_id' ) ),
			'claim'   => $jobs[0]->start_time,
		];

		$scheduled = wp_schedule_single_event( time(), self::PROCESSOR_CRON_EVENT_NAME, [ $batch ], true );
		if ( is_wp_error( $scheduled ) ) {
			$this->queue->logger->log( 'warning', 'search_queue', 'Failed to schedule search batch', [
				'code'  => $scheduled->get_error_code(),
				'count' => count( $jobs ),
			] );
		}

		return $scheduled;
	}

	/**
	 * Keep the first jobs in priority order. Reserve space for the argument names and checkout marker
	 * within Cron Control's ~1,797 compressed bytes per event. Leave the rest available for the next checkout.
	 */
	public static function limit_batch_size( array $jobs ): array {
		$count = count( $jobs );
		while ( $count > 1 ) {
			$ids = implode( ',', wp_list_pluck( $jobs, 'job_id' ) );
			if ( strlen( $ids ) <= 1600 ) {
				break;
			}

			$compressed = gzdeflate( $ids );
			if ( false !== $compressed && strlen( $compressed ) <= 1600 ) {
				break;
			}

			$count = intdiv( $count, 2 );
			$jobs  = array_slice( $jobs, 0, $count );
		}

		return $jobs;
	}

	public function schedule_queue_posts_for_term_taxonomy_id( $term_taxonomy_id ) {
		wp_schedule_single_event( time(), self::TERM_UPDATE_CRON_EVENT_NAME, array( $term_taxonomy_id ) );
	}

	/**
	 * Are the cron jobs enabled
	 *
	 * @return bool True if job is enabled. Else, false
	 */
	public function is_enabled() {
		return true;
	}
}

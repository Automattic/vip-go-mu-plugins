<?php

namespace Automattic\VIP\Search\Queue;

use Automattic\VIP\Search\Queue;
use Automattic\VIP\Search\Queue\Cron;
use Automattic\VIP\Search\Search;
use PHPUnit\Framework\MockObject\MockObject;
use WP_UnitTestCase;

require_once __DIR__ . '/../trait-es-http-mock.php';
require_once __DIR__ . '/../trait-search-test-bootstrap.php';

class Cron_Test extends WP_UnitTestCase {
	use \Automattic\VIP\Search\ES_HTTP_Mock;
	use \Automattic\VIP\Search\Search_Test_Bootstrap;

	/** @var Search */
	private $es;

	/** @var Queue */
	private $queue;

	/** @var Cron */
	private $cron;

	public static function wpSetUpBeforeClass(): void {
		self::create_queue_table();
	}

	public static function wpTearDownAfterClass(): void {
		self::drop_queue_table();
	}

	public function setUp(): void {
		parent::setUp();

		$this->es = $this->boot_search( [
			'VIP_ELASTICSEARCH_ENDPOINTS'      => array( 'https://elasticsearch:9200' ),
			'VIP_SEARCH_ENABLE_ASYNC_INDEXING' => true,
			'VIP_GO_ENV'                       => 'production',
		] );
		$this->add_es_http_mock();

		$this->queue = $this->es->queue;

		$this->queue->empty_queue();

		$this->cron = $this->queue->cron;
	}

	public function tearDown(): void {
		$this->remove_es_http_mock();
		parent::tearDown();
	}

	public function test_schedule_and_disable_sweeper_job() {
		// Make sure it's not already scheduled
		$this->cron->disable_sweeper_job();

		$this->assertFalse( wp_next_scheduled( Cron::SWEEPER_CRON_EVENT_NAME ), 'Existing cron event, wp_clear_scheduled_hook() failed' );

		// wp_schedule_event() fails unless the cron_schedules filter registered the custom interval
		$this->cron->schedule_sweeper_job();

		$event = wp_get_scheduled_event( Cron::SWEEPER_CRON_EVENT_NAME );
		$this->assertNotFalse( $event, 'After Cron::schedule_sweeper_job(), job was not found' );
		$this->assertSame( Cron::SWEEPER_CRON_INTERVAL, $event->interval, 'The job does not use the sweeper interval' );

		$this->cron->disable_sweeper_job();

		$this->assertFalse( wp_next_scheduled( Cron::SWEEPER_CRON_EVENT_NAME ), 'After Cron:disable_sweeper_job(), job was still found' );
	}

	public function test_process_jobs() {
		$mock_queue = $this->getMockBuilder( Queue::class )
			->onlyMethods( [ 'get_jobs_by_range', 'process_jobs' ] )
			->getMock();

		$options = [
			'min_id' => 1,
			'max_id' => 2,
		];

		$mock_jobs = array(
			(object) array(
				'job_id'      => 1,
				'object_id'   => 1,
				'object_type' => 'post',
			),
			(object) array(
				'job_id'      => 2,
				'object_id'   => 2,
				'object_type' => 'user',
			),
		);

		// Should call Queue::get_jobs_by_range() with the right job_ids
		$mock_queue->expects( $this->once() )
			->method( 'get_jobs_by_range' )
			->with( 1, 2 )
			->will( $this->returnValue( $mock_jobs ) );

		// Then it should process those jobs
		$mock_queue->expects( $this->once() )
			->method( 'process_jobs' )
			->with( $mock_jobs )
			->will( $this->returnValue( true ) );

		$original_queue    = $this->cron->queue;
		$this->cron->queue = $mock_queue;

		$this->cron->process_jobs( $options );

		// Restore original Queue to not affect other tests
		$this->cron->queue = $original_queue;
	}

	public function test_process_scheduled_direct_batch() {
		global $wpdb;

		$post_ids = self::factory()->post->create_many( 3, array( 'post_status' => 'publish' ) );
		$this->queue->empty_queue();
		// Leave a delayed job between the two eligible IDs.
		$this->queue->queue_objects( [ $post_ids[0], $post_ids[2], $post_ids[1] ] );
		$delayed = $this->queue->get_next_job_for_object( $post_ids[2], 'post' );
		$this->queue->update_job( $delayed->job_id, [ 'start_time' => '2099-01-01 00:00:00' ] );
		$job_ids = array();
		foreach ( array_slice( $post_ids, 0, 2 ) as $post_id ) {
			$job_ids[] = $this->queue->get_next_job_for_object( $post_id, 'post' )->job_id;
		}
		$this->assertTrue( $this->cron->schedule_batch_job() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertNull( $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'vip:esqp\_%'" ) );
		$claim = $this->queue->get_jobs_by_ids( $job_ids )[0]->start_time;
		$event = wp_get_scheduled_event( Cron::PROCESSOR_CRON_EVENT_NAME, [
			[
				'job_ids' => implode( ',', $job_ids ),
				'claim'   => $claim,
			],
		] );
		$this->assertNotFalse( $event );
		$this->assertEqualsWithDelta( time(), $event->timestamp, 1, 'The batch should be scheduled to run immediately' );

		$indexed_ids = array();
		$responder   = static function ( $args, $url ) use ( &$indexed_ids ) {
			if ( false !== strpos( $url, '/_bulk' ) ) {
				$lines      = preg_split( '/\n+/', trim( $args['body'] ) );
				$line_count = count( $lines );
				for ( $offset = 0; $offset < $line_count; $offset += 2 ) {
					$indexed_ids[] = json_decode( $lines[ $offset ], true )['index']['_id'];
				}
			}
			return self::es_response();
		};

		$this->with_es_http( $responder, function () use ( $event, $post_ids, $job_ids, &$indexed_ids ) {
			do_action_ref_array( $event->hook, $event->args );
			$this->assertSame( array_slice( $post_ids, 0, 2 ), array_values( array_unique( $indexed_ids ) ) );
			$this->assertSame( array(), $this->queue->get_jobs_by_ids( $job_ids ) );
			$this->assertNotNull( $this->queue->get_next_job_for_object( $post_ids[2], 'post' ) );
		} );
	}

	public function test_process_legacy_option_batch(): void {
		$this->queue->queue_object( 987654 );
		$jobs   = $this->queue->checkout_jobs();
		$ids    = wp_list_pluck( $jobs, 'job_id' );
		$option = 'vip:esqp_' . wp_generate_uuid4();
		add_option( $option, $ids, '', false );

		$this->cron->process_jobs( [ 'option' => $option ] );
		$this->assertFalse( get_option( $option ) );
		$this->assertSame( [], $this->queue->get_jobs_by_ids( $ids ) );
	}

	public function test_invalid_direct_batch_leaves_job_scheduled(): void {
		$this->queue->queue_object( 987654 );
		$job = $this->queue->checkout_jobs()[0];
		$this->cron->process_jobs( [
			'job_ids' => $job->job_id . ',',
			'claim'   => $job->start_time,
		] );
		$this->assertSame( 'scheduled', $this->queue->get_jobs_by_ids( [ $job->job_id ] )[0]->status );
	}

	public function test_missing_legacy_batch_option_logs_warning(): void {
		$this->queue->logger = $this->createMock( \Automattic\VIP\Logstash\Logger::class );
		$this->queue->logger->expects( $this->once() )->method( 'log' )->with(
			'warning', 'search_queue', 'Missing or invalid legacy search batch option', [ 'homeurl' => home_url() ]
		);
		$this->cron->process_jobs( [ 'option' => 'vip:esqp_missing' ] );
	}

	public function test_schedule_batch_job_reports_scheduling_error(): void {
		$this->queue->queue_object( 987654 );
		$this->queue->logger = $this->createMock( \Automattic\VIP\Logstash\Logger::class );
		$this->queue->logger->expects( $this->once() )->method( 'log' )->with(
			'warning', 'search_queue', 'Failed to schedule search batch', [
				'code'  => 'test_schedule_failure',
				'count' => 1,
			]
		);
		$error = new \WP_Error( 'test_schedule_failure' );
		$fail  = static fn() => $error;
		add_filter( 'pre_schedule_event', $fail, 1 );
		try {
			$this->assertSame( $error, $this->cron->schedule_batch_job() );
		} finally {
			remove_filter( 'pre_schedule_event', $fail, 1 );
		}
	}

	public function test_direct_batch_skips_reclaimed_and_running_jobs(): void {
		$this->queue->queue_objects( [ 987651, 987652, 987653 ] );
		$jobs = $this->queue->checkout_jobs();
		$ids  = wp_list_pluck( $jobs, 'job_id' );
		$args = [
			'job_ids' => implode( ',', $ids ),
			'claim'   => $jobs[0]->start_time,
		];

		$this->queue->update_job( $ids[0], [ 'start_time' => '1969-12-31 23:59:59' ] );
		$this->queue->update_job( $ids[1], [ 'status' => 'running' ] );
		$this->cron->process_jobs( $args );
		$this->cron->process_jobs( $args );
		$this->assertEqualsCanonicalizing( [ 'scheduled', 'running' ], wp_list_pluck( $this->queue->get_jobs_by_ids( $ids ), 'status' ) );
	}

	public function test_recheckout_schedules_a_distinct_event_and_ignores_the_old_one(): void {
		$this->queue->queue_object( 987654 );
		$id = $this->queue->get_next_job_for_object( 987654, 'post' )->job_id;
		$this->assertTrue( $this->cron->schedule_batch_job() );
		$first = $this->queue->get_jobs_by_ids( [ $id ] )[0];
		$this->queue->update_job( $id, [ 'scheduled_time' => '2000-01-01 00:00:00' ] );
		$this->queue->free_deadlocked_jobs();

		$this->assertTrue( $this->cron->schedule_batch_job() );
		$retry = $this->queue->get_jobs_by_ids( [ $id ] )[0];
		$this->assertNotSame( $first->start_time, $retry->start_time );
		$this->cron->process_jobs( [
			'job_ids' => $id,
			'claim'   => $first->start_time,
		] );
		$this->assertEquals( [ $retry ], $this->queue->get_jobs_by_ids( [ $id ] ) );
		$this->cron->process_jobs( [
			'job_ids' => $id,
			'claim'   => $retry->start_time,
		] );
		$this->assertSame( [], $this->queue->get_jobs_by_ids( [ $id ] ) );
	}

	public function test_slow_worker_does_not_delete_a_running_retry(): void {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->queue->empty_queue();
		$this->queue->queue_object( $post_id );
		$job = $this->queue->checkout_jobs()[0];

		$responder = function ( $args, $url ) use ( $job ) {
			if ( false !== strpos( $url, '/_bulk' ) ) {
				// Another worker took over while the bulk request was in flight.
				$this->queue->update_job( $job->job_id, [ 'start_time' => '1969-12-31 23:59:59' ] );
			}
			return self::es_response();
		};
		$args      = [
			'job_ids' => $job->job_id,
			'claim'   => $job->start_time,
		];
		$this->with_es_http( $responder, fn() => $this->cron->process_jobs( $args ) );

		$this->assertSame( [ 'running' ], wp_list_pluck( $this->queue->get_jobs_by_ids( [ $job->job_id ] ), 'status' ) );
	}

	public function test_direct_batch_schedules_full_batch_of_sparse_ids(): void {
		global $wpdb;

		// Make the list large even after compression, with one extra job beyond the normal checkout limit.
		$limit = Cron::PROCESSOR_MAX_OBJECTS_PER_CRON_EVENT;
		$ids   = [];
		$rows  = [];
		for ( $i = 0; $i <= $limit; ++$i ) {
			$id     = crc32( (string) $i );
			$ids[]  = $id;
			$rows[] = $wpdb->prepare( "(%d, %d, 'post', 'queued')", $id, $i + 1 );
		}
		$table  = $this->queue->schema->get_table_name();
		$values = implode( ',', $rows );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared fixture rows.
		$this->assertSame( $limit + 1, $wpdb->query( "INSERT INTO {$table} (job_id, object_id, object_type, status) VALUES {$values}" ) );
		sort( $ids, SORT_NUMERIC );
		$last = array_pop( $ids );

		$this->assertTrue( $this->cron->schedule_batch_job() );
		$claim = $this->queue->get_jobs_by_ids( [ $ids[0] ] )[0]->start_time;
		$batch = [
			'job_ids' => implode( ',', $ids ),
			'claim'   => $claim,
		];
		$this->assertNotFalse( wp_get_scheduled_event( Cron::PROCESSOR_CRON_EVENT_NAME, [ $batch ] ) );
		$this->assertSame( 'queued', $this->queue->get_jobs_by_ids( [ $last ] )[0]->status );
	}

	public function test_schedule_batch_job__keeps_batch_of_event_scheduled_with_error() {
		$this->queue->queue_object( 987654 );
		$job_id = $this->queue->get_next_job_for_object( 987654, 'post' )->job_id;

		// Save the event, then report a scheduling error for the same arguments.
		$report_error = function ( $pre, $event ) use ( &$report_error ) {
			remove_filter( 'pre_schedule_event', $report_error );
			wp_schedule_single_event( $event->timestamp, $event->hook, $event->args );
			return new \WP_Error( 'duplicate_event' );
		};
		add_filter( 'pre_schedule_event', $report_error, 10, 2 );

		$this->assertTrue( $this->cron->schedule_batch_job() );
		$batch = [
			'job_ids' => $job_id,
			'claim'   => $this->queue->get_jobs_by_ids( [ $job_id ] )[0]->start_time,
		];
		$event = wp_get_scheduled_event( Cron::PROCESSOR_CRON_EVENT_NAME, [ $batch ] );
		$this->assertNotFalse( $event );
		do_action_ref_array( $event->hook, $event->args );
		$this->assertSame( [], $this->queue->get_jobs_by_ids( [ $job_id ] ) );
	}

	public function schedule_batch_job__scheduling_limits_data() {
		return [
			[
				[ 0, 1, 2, 3, 4, 5 ],
				3,
			],
			[
				[ new \WP_Error( 'not-good' ) ],
				0,
			],
			[
				[ 0, 1, new \WP_Error( 'not-good' ) ],
				2,
			],
		];
	}

	/**
	 * @dataProvider schedule_batch_job__scheduling_limits_data
	 */
	public function test_schedule_batch_job__scheduling_limits( $job_counts, $expected_schedule_count ) {
		/** @var Cron&MockObject */
		$partially_mocked_cron = $this->getMockBuilder( Cron::class )
			->onlyMethods( [ 'get_processor_job_count', 'schedule_batch_job', 'get_max_concurrent_processor_job_count' ] )
			->getMock();

		$partially_mocked_cron->queue = $this->createMock( \Automattic\VIP\Search\Queue::class );

		$partially_mocked_cron->expects( $this->exactly( $expected_schedule_count ) )
			->method( 'schedule_batch_job' )
			->willReturn( true );

		$partially_mocked_cron->method( 'get_processor_job_count' )
			->willReturnOnConsecutiveCalls( ...$job_counts );
		$partially_mocked_cron->method( 'get_max_concurrent_processor_job_count' )
			->willReturn( 3 );

		$partially_mocked_cron->sweep_jobs();
	}

	public function configure_concurrency_data() {
		return [
			'min 1'               => [
				1,
				[ 'vip_search_queue_processor' => 1 ],
			],
			'max 25 %'            => [
				10,
				[ 'vip_search_queue_processor' => 3 ],
			],
			'max of 3 takes over' => [
				30,
				[ 'vip_search_queue_processor' => 3 ],
			],
		];
	}

	/**
	 * @dataProvider configure_concurrency_data
	 */
	public function test_configure_concurrency( $cron_limit, $expected ) {
		define( 'Automattic\WP\Cron_Control\JOB_CONCURRENCY_LIMIT', $cron_limit );

		$result = $this->cron->configure_concurrency( [] );

		$this->assertEquals( $expected, $result );
	}
}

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

	public function test_process_scheduled_option_batch() {
		global $wpdb;

		$post_ids = self::factory()->post->create_many( 3, array( 'post_status' => 'publish' ) );
		$this->queue->empty_queue();
		$this->queue->queue_objects( array_slice( $post_ids, 0, 2 ) );
		$job_ids = array();
		foreach ( array_slice( $post_ids, 0, 2 ) as $post_id ) {
			$job_ids[] = $this->queue->get_next_job_for_object( $post_id, 'post' )->job_id;
		}
		$this->assertTrue( $this->cron->schedule_batch_job() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$option = $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'vip:esqp\_%'" );
		$this->assertSame( $job_ids, get_option( $option ) );
		$event = wp_get_scheduled_event( Cron::PROCESSOR_CRON_EVENT_NAME, array( array( 'option' => $option ) ) );
		$this->assertNotFalse( $event );
		$this->assertEqualsWithDelta( time(), $event->timestamp, 1, 'The batch should be scheduled to run immediately' );

		// This extra job must remain queued after the stored batch is consumed.
		$this->queue->queue_object( $post_ids[2] );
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

		$this->with_es_http( $responder, function () use ( $event, $post_ids, $job_ids, $option, &$indexed_ids ) {
			do_action_ref_array( $event->hook, $event->args );
			$this->assertSame( array_slice( $post_ids, 0, 2 ), array_values( array_unique( $indexed_ids ) ) );
			$this->assertSame( array(), $this->queue->get_jobs_by_ids( $job_ids ) );
			$this->assertNotNull( $this->queue->get_next_job_for_object( $post_ids[2], 'post' ) );
			$this->assertFalse( get_option( $option ) );
		} );
	}

	public function test_schedule_batch_job__keeps_batch_of_event_scheduled_with_error() {
		$this->queue->queue_object( 1 );
		$job_id = $this->queue->get_next_job_for_object( 1, 'post' )->job_id;

		// Schedules the event but reports an error, as a callback returning null after Cron Control's does
		$report_error = function ( $pre, $event ) use ( &$report_error, &$event_args ) {
			remove_filter( 'pre_schedule_event', $report_error );
			wp_schedule_single_event( $event->timestamp, $event->hook, $event->args );
			$event_args = $event->args;
			return new \WP_Error( 'duplicate_event' );
		};
		add_filter( 'pre_schedule_event', $report_error, 10, 2 );

		$this->assertTrue( $this->cron->schedule_batch_job() );
		$this->assertSame( array( $job_id ), get_option( $event_args[0]['option'] ) );
	}

	public function test_schedule_batch_job__deletes_batch_of_event_not_scheduled() {
		$this->queue->queue_object( 1 );

		add_filter( 'pre_schedule_event', function ( $pre, $event ) use ( &$event_args ) {
			$event_args = $event->args;
			return new \WP_Error( 'could_not_set' );
		}, 10, 2 );

		$this->assertWPError( $this->cron->schedule_batch_job() );
		$this->assertFalse( get_option( $event_args[0]['option'] ) );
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

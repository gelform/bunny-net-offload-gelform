<?php
/**
 * Tests that the recurring queue job is restored when it is missing.
 *
 * Regression: it was scheduled on activation only, so once WordPress had dropped it,
 * a sync that didn't finish in its first run never continued.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Queue_Schedule extends BNOG_Unit_Test_Case {

	const HOOK = 'bnog_process_queue';

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Run only the plugin's own init callback, if it is registered.
	 */
	private function load_page() {
		$callback = array( bunny_net_offload_gelform(), 'ensure_queue_scheduled' );

		if ( false !== has_action( 'init', $callback ) ) {
			call_user_func( $callback );
		}
	}

	/**
	 * Scheduled queue runs, as timestamp => schedule (false for a single run).
	 *
	 * @return array
	 */
	private function scheduled_runs() {
		$runs = array();

		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( isset( $hooks[ self::HOOK ] ) ? $hooks[ self::HOOK ] : array() as $event ) {
				$runs[ $timestamp ] = $event['schedule'];
			}
		}

		return $runs;
	}

	/**
	 * The same two calls as wp-cron.php, while the plugin's schedule is unknown.
	 */
	public function test_restores_the_job_after_cron_ran_without_the_plugin() {
		$due = time() - 5;
		wp_schedule_event( $due, 'every_minute', self::HOOK );

		add_filter( 'cron_schedules', '__return_empty_array', PHP_INT_MAX );
		$result = wp_reschedule_event( $due, 'every_minute', self::HOOK, array(), true );
		wp_unschedule_event( $due, self::HOOK );
		remove_filter( 'cron_schedules', '__return_empty_array', PHP_INT_MAX );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_schedule', $result->get_error_code() );
		$this->assertSame( array(), $this->scheduled_runs() );

		$this->load_page();

		$this->assertSame( array( 'every_minute' ), array_values( $this->scheduled_runs() ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( self::HOOK ), 'A waiting sync should continue right away.' );
	}

	public function test_a_pending_single_run_does_not_count_as_the_job() {
		$now = time();
		wp_schedule_single_event( $now, self::HOOK );

		$this->load_page();
		$this->load_page();

		$runs = $this->scheduled_runs();
		$this->assertSame( array( false, 'every_minute' ), array_values( $runs ) );
		$this->assertGreaterThanOrEqual( $now + MINUTE_IN_SECONDS, array_keys( $runs )[1] );
	}

	public function test_an_existing_job_is_left_alone() {
		// The single run comes first, so it is what wp_get_scheduled_event() returns.
		wp_schedule_single_event( time(), self::HOOK );
		wp_schedule_event( time() + 30, 'every_minute', self::HOOK );
		$before = get_option( 'cron' );

		$this->load_page();

		$this->assertSame( $before, get_option( 'cron' ) );
	}

	public function test_nothing_is_scheduled_until_the_plugin_is_configured() {
		update_option( 'bnog_config', array( 'max_width' => 2048 ) );

		$this->load_page();

		$this->assertSame( array(), $this->scheduled_runs() );
	}

	public function test_deactivation_removes_the_restored_job() {
		wp_schedule_single_event( time(), self::HOOK );
		$this->load_page();
		$this->assertCount( 2, $this->scheduled_runs() );

		bunny_net_offload_gelform()->deactivate();

		$this->assertSame( array(), $this->scheduled_runs() );
	}

	public function test_restoring_the_job_does_not_start_an_old_queue() {
		$status = array(
			'running' => false,
			'total'   => 1,
		);
		$queue  = array( self::factory()->attachment->create_object( 'old.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) ) );
		update_option( 'bnog_sync_status', $status );
		update_option( 'bnog_upload_queue', $queue );

		$this->load_page();
		$this->assertContains( 'every_minute', $this->scheduled_runs() );
		do_action( self::HOOK );

		$this->assertSame( $queue, get_option( 'bnog_upload_queue' ) );
		$this->assertSame( $status, get_option( 'bnog_sync_status' ) );
		$this->assertSame( array(), $this->http_requests );
	}
}

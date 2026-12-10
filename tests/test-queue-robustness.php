<?php
/**
 * Tests that the sync queue survives killed and overlapping runs, and that the
 * admin screen reports what is really going on.
 *
 * A thrown Error stands in for PHP being killed (memory or time limit): either way,
 * nothing after the upload in sync_attachment() and process_queue() runs.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Queue_Robustness extends BNOG_Unit_Test_Case {

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Second database connection, standing in for another request.
	 *
	 * @var wpdb|null
	 */
	private $other_db;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'storage_region' => 'DE' ) );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/robust*' ) );
		unset( $_POST['nonce'] );
		if ( $this->other_db ) {
			$this->other_db->close(); // Also frees its lock.
			$this->other_db = null;
		}
		parent::tear_down();
	}

	/**
	 * Media handler instance.
	 *
	 * @return BNOG_Media_Handler
	 */
	private function handler() {
		return bunny_net_offload_gelform()->media_handler;
	}

	/**
	 * Create an image attachment that is old enough for the queue not to wait for its sizes.
	 *
	 * @param string $file       File name.
	 * @param bool   $with_local Whether the local file exists.
	 * @return int Attachment ID.
	 */
	private function create_image( $file, $with_local = true ) {
		if ( $with_local ) {
			copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/' . $file );
		}

		$attachment_id = self::factory()->attachment->create_object(
			'2026/12/' . $file,
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2020-01-01 00:00:00',
				'post_date_gmt'  => '2020-01-01 00:00:00',
			)
		);

		// A new attachment is left alone for a while, whatever its date.
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );

		return $attachment_id;
	}

	/**
	 * Start a sync, without running the queue yet.
	 *
	 * @param int[] $attachment_ids Queue contents.
	 */
	private function start_sync( $attachment_ids ) {
		update_option( BNOG_Media_Handler::QUEUE_OPTION, $attachment_ids );
		update_option(
			'bnog_sync_status',
			array(
				'running' => true,
				'errors'  => 0,
				'sync_id' => 'first-sync',
			)
		);
	}

	/**
	 * Run the queue like a cron request, which a simulated kill may end.
	 *
	 * @param float $age How long ago the request started, in seconds.
	 * @return bool Whether the run ended normally.
	 */
	private function run_cron( $age = 0 ) {
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - $age;

		try {
			$this->handler()->process_queue();
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
			return false;
		}

		return true;
	}

	/**
	 * Die while uploading files matching a pattern.
	 *
	 * @param string $pattern Regex for the file name.
	 */
	private function kill_uploads_of( $pattern ) {
		$this->http_response_code = function ( $url ) use ( $pattern ) {
			if ( preg_match( $pattern, basename( $url ) ) ) {
				throw new Error( 'killed' );
			}
			return 200;
		};
	}

	/**
	 * Call a MySQL lock function with the name of the queue lock, as another request would.
	 *
	 * @param string $function SQL function call, with %s for the lock name.
	 * @return string|null
	 */
	private function other_request( $function ) {
		if ( ! $this->other_db ) {
			$this->other_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		}
		return $this->other_db->get_var( $this->other_db->prepare( "SELECT $function", $this->invoke_private( $this->handler(), 'get_queue_lock_name' ) ) );
	}

	/**
	 * Render the settings page.
	 *
	 * @return string HTML.
	 */
	private function render_settings() {
		ob_start();
		$this->invoke_private( bunny_net_offload_gelform()->admin, 'render_configured_screen', bunny_net_offload_gelform()->get_config() );
		return ob_get_clean();
	}

	/**
	 * The attempt used to be recorded only after the upload, so an item that killed PHP
	 * stayed first in the queue with 0 attempts.
	 */
	public function test_item_that_kills_php_does_not_block_the_queue() {
		$bad  = $this->create_image( 'robust-bad.jpg' );
		$good = $this->create_image( 'robust-good.jpg' );
		$this->start_sync( array( $bad, $good ) );
		$this->kill_uploads_of( '/^robust-bad/' );

		for ( $run = 1; $run <= 8; $run++ ) {
			$this->run_cron();
		}

		$this->assertCount( 1, $this->requested_urls( 'PUT', 'robust-good' ) );
		// Killed first in its run 3 times, and once behind robust-good, which isn't held against it.
		$this->assertCount( BNOG_Media_Handler::MAX_ATTEMPTS + 1, $this->requested_urls( 'PUT', 'robust-bad' ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['gave_up'] );
		$this->assertEmpty( $status['attempts'] );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
	}

	/**
	 * With time for one file per run, each run is killed on its second one. Those files
	 * are healthy, so none may be given up on.
	 */
	public function test_files_killed_behind_a_slow_one_are_not_given_up_on() {
		$ids = array();
		for ( $i = 0; $i < 16; $i++ ) {
			$ids[] = $this->create_image( "robust-$i.jpg" );
		}
		$this->start_sync( $ids );

		$uploads                  = 0;
		$this->http_response_code = function () use ( &$uploads ) {
			if ( ++$uploads > 1 ) {
				throw new Error( 'killed' );
			}
			return 200;
		};

		for ( $run = 1; $run <= 16; $run++ ) {
			$uploads = 0;
			$this->run_cron();
		}

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertArrayNotHasKey( 'gave_up', $status );
		$this->assertSame( 0, $status['errors'] );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
	}

	/**
	 * If every file kills PHP, the sync must pause like it does for upload errors.
	 */
	public function test_killed_runs_count_towards_the_pause() {
		$this->start_sync( array( $this->create_image( 'robust-1.jpg' ), $this->create_image( 'robust-2.jpg' ) ) );
		$status           = get_option( 'bnog_sync_status' );
		$status['errors'] = BNOG_Media_Handler::MAX_ERRORS - 2;
		update_option( 'bnog_sync_status', $status );
		$this->kill_uploads_of( '/^robust/' );

		$this->run_cron();
		$this->run_cron();
		$this->assertSame( BNOG_Media_Handler::MAX_ERRORS - 1, get_option( 'bnog_sync_status' )['errors'] );
		$this->assertCount( 2, $this->requested_urls( 'PUT' ) );

		// The second kill reaches the limit: this run pauses before trying another file.
		$this->assertTrue( $this->run_cron() );
		$this->assertCount( 2, $this->requested_urls( 'PUT' ) );

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertStringContainsString( 'memory or time limit', $status['paused_reason'] );
	}

	/**
	 * The upload that was under way when the new sync started used to take the image
	 * off the new queue, so it was never resized.
	 *
	 * @testWith [200]
	 *           [403]
	 *
	 * @param int $code HTTP status of the upload.
	 */
	public function test_sync_restarted_during_an_upload_is_left_alone( $code ) {
		$id         = $this->create_image( 'robust.jpg' );
		$new_status = array(
			'running'            => true,
			'errors'             => 7,
			'sync_id'            => 'second-sync',
			'resize_before_sync' => true,
		);
		$this->configure_plugin( array( 'max_width' => 300, 'max_height' => 300 ) );
		$this->start_sync( array( $id ) );

		$this->http_response_code = function () use ( $id, $code, $new_status ) {
			update_option( 'bnog_sync_status', $new_status );
			update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $id ) );
			return $code;
		};
		$this->run_cron();

		$this->assertSame( array( $id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertSame( $new_status, get_option( 'bnog_sync_status' ) );

		$this->http_response_code = 200;
		$this->run_cron();

		$this->assertSame( 300, wp_getimagesize( $this->dir . '/robust.jpg' )[0] );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	/**
	 * The same with the real buttons, in both orders: each must start a sync with its own ID.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $resize_last Whether Resize and Compress is the second sync.
	 */
	public function test_buttons_start_distinct_syncs( $resize_last ) {
		$id      = $this->create_image( 'robust.jpg' );
		$buttons = array(
			array( $this->handler(), 'ajax_sync_media' ),
			array( bunny_net_offload_gelform()->admin, 'ajax_resize_compress_files' ),
		);
		if ( ! $resize_last ) {
			$buttons = array_reverse( $buttons );
		}

		$this->click( $buttons[0] );
		$new_status               = null;
		$this->http_response_code = function () use ( $buttons, &$new_status ) {
			$this->click( array( $this->handler(), 'ajax_cancel_sync' ) );
			$this->click( $buttons[1] );
			$new_status = get_option( 'bnog_sync_status' );
			return 200;
		};
		$this->run_cron();

		$this->assertTrue( $new_status['running'] );
		$this->assertSame( $resize_last, $new_status['resize_before_sync'] );
		$this->assertSame( $new_status, get_option( 'bnog_sync_status' ) );
		$this->assertSame( array( $id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	/**
	 * Without a working lock, a run that starts during a slow upload takes it for killed.
	 * The upload's success must still count, or healthy files end up pausing the sync.
	 */
	public function test_slow_uploads_taken_for_killed_do_not_pause_the_sync() {
		$ids = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = $this->create_image( "robust-$i.jpg" );
		}
		$this->start_sync( $ids );
		$status           = get_option( 'bnog_sync_status' );
		$status['errors'] = BNOG_Media_Handler::MAX_ERRORS - 2;
		update_option( 'bnog_sync_status', $status );

		$this->http_response_code = function () {
			$this->invoke_private( $this->handler(), 'recover_interrupted_item' );
			return 200;
		};

		// Each run has time for one file.
		foreach ( $ids as $id ) {
			$this->run_cron( HOUR_IN_SECONDS );
		}

		$status = get_option( 'bnog_sync_status' );
		$this->assertArrayNotHasKey( 'paused_reason', $status );
		$this->assertSame( 0, $status['errors'] );
		$this->assertEmpty( $status['attempts'] );
		$this->assertFalse( $status['running'] );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertCount( 4, $this->requested_urls( 'PUT' ) );
	}

	public function data_runs_that_took_over() {
		return array(
			'success, other item' => array( 200, false ),
			'success, same item'  => array( 200, true ),
			'failure, other item' => array( 403, false ),
			'failure, same item'  => array( 403, true ),
		);
	}

	/**
	 * Another run took over during the upload and counted the attempt.
	 *
	 * @dataProvider data_runs_that_took_over
	 *
	 * @param int  $code      HTTP status of the upload.
	 * @param bool $same_item Whether the other run is trying the same item again.
	 */
	public function test_result_of_an_upload_after_another_run_took_over( $code, $same_item ) {
		$id    = $this->create_image( 'robust-1.jpg' );
		$other = $this->create_image( 'robust-2.jpg' );
		$this->start_sync( array( $id, $other ) );

		$taken_over              = get_option( 'bnog_sync_status' );
		$taken_over['errors']    = 1;
		$taken_over['attempts']  = array( $id => 1 );
		$taken_over['in_flight'] = array(
			'id'    => $same_item ? $id : $other,
			'first' => true,
			'token' => 'other-run',
		);

		$this->http_response_code = function () use ( $code, $taken_over, $id, $other ) {
			update_option( 'bnog_sync_status', $taken_over );
			update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $other, $id ) );
			return $code;
		};
		$this->run_cron( HOUR_IN_SECONDS );

		if ( 403 === $code ) {
			$this->assertSame( $taken_over, get_option( 'bnog_sync_status' ) );
			$this->assertSame( array( $other, $id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
			return;
		}

		$expected             = $taken_over;
		$expected['errors']   = 0;
		$expected['attempts'] = array();
		if ( $same_item ) {
			unset( $expected['in_flight'] );
		}
		$this->assertSame( $expected, get_option( 'bnog_sync_status' ) );
		$this->assertSame( array( $other ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	public function test_success_after_a_killed_attempt_clears_the_attempts() {
		$id = $this->create_image( 'robust.jpg' );
		$this->start_sync( array( $id ) );
		$this->kill_uploads_of( '/^robust/' );
		$this->run_cron();
		$this->run_cron();
		$this->assertSame( array( $id => 1 ), get_option( 'bnog_sync_status' )['attempts'] );

		$this->http_response_code = 200;
		$this->run_cron();

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertEmpty( $status['attempts'] );
		$this->assertArrayNotHasKey( 'gave_up', $status );
		$this->assertNotEmpty( get_post_meta( $id, '_bnog_synced', true ) );
	}

	/**
	 * An image killed while being re-synced may be half converted, so it must not
	 * still count as synced once the queue gave up on it.
	 */
	public function test_resync_that_kills_php_leaves_the_image_unsynced() {
		$id = $this->create_image( 'robust.jpg' );
		update_post_meta( $id, '_bnog_synced', true );
		update_post_meta( $id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/robust.jpg' );
		$this->kill_uploads_of( '/^robust/' );

		try {
			$this->handler()->sync_attachment( $id, true );
			$this->fail( 'The upload should have been killed.' );
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}

		$this->assertSame( 1, $this->handler()->get_unsynced_count() );

		// The retry still knows that the old files may be cached.
		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $id, true ) );
		$this->assertCount( 1, $this->requested_urls( 'POST', '/purge' ) );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
	}

	/**
	 * Overlapping runs tried the same file several times at once, using up its attempts.
	 */
	public function test_run_does_nothing_while_another_is_busy() {
		$this->start_sync( array( $this->create_image( 'robust.jpg' ) ) );
		$status = get_option( 'bnog_sync_status' );

		$this->assertSame( '1', $this->other_request( 'GET_LOCK( %s, 0 )' ) );
		$this->run_cron();
		$this->assertEmpty( $this->requested_urls( 'PUT' ) );
		$this->assertSame( $status, get_option( 'bnog_sync_status' ) );

		$this->other_request( 'RELEASE_LOCK( %s )' );
		$this->run_cron();
		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
	}

	public function test_lock_is_held_during_an_upload_and_released_afterwards() {
		$this->start_sync( array( $this->create_image( 'robust.jpg' ) ) );

		$free                     = array();
		$this->http_response_code = function () use ( &$free ) {
			$free[] = $this->other_request( 'IS_FREE_LOCK( %s )' );
			throw new Error( 'killed' );
		};

		$this->assertFalse( $this->run_cron() );
		$this->assertSame( array( '0' ), $free );
		$this->assertSame( '1', $this->other_request( 'IS_FREE_LOCK( %s )' ) );
	}

	public function data_lost_lock() {
		return array(
			'still free'           => array( false, 2 ),
			'taken by another run' => array( true, 1 ),
		);
	}

	/**
	 * If wpdb reconnects during a long upload, MySQL has freed the lock.
	 *
	 * @dataProvider data_lost_lock
	 *
	 * @param bool $taken   Whether another run takes the lock.
	 * @param int  $uploads Expected number of uploads.
	 */
	public function test_lock_lost_during_an_upload( $taken, $uploads ) {
		$this->start_sync( array( $this->create_image( 'robust-1.jpg' ), $this->create_image( 'robust-2.jpg' ) ) );

		$free_at_second           = null;
		$this->http_response_code = function ( $url ) use ( $taken, &$free_at_second ) {
			if ( 'robust-2.jpg' === basename( $url ) ) {
				$free_at_second = $this->other_request( 'IS_FREE_LOCK( %s )' );
				return 200;
			}

			$this->invoke_private( $this->handler(), 'release_queue_lock' );
			if ( $taken ) {
				$this->other_request( 'GET_LOCK( %s, 0 )' );
			}
			return 200;
		};

		$this->run_cron();

		$this->assertCount( $uploads, $this->requested_urls( 'PUT' ) );
		$this->assertSame( $taken ? null : '0', $free_at_second );
	}

	/**
	 * Some database setups don't support GET_LOCK().
	 *
	 * @testWith ["NULL"]
	 *           ["bnog_no_such_function()"]
	 *
	 * @param string $sql What the lock query is replaced with.
	 */
	public function test_queue_runs_without_lock_support( $sql ) {
		$this->start_sync( array( $this->create_image( 'robust.jpg' ) ) );

		$replace = function ( $query ) use ( $sql ) {
			return preg_match( '/(GET|RELEASE)_LOCK/', $query ) ? "SELECT $sql" : $query;
		};
		add_filter( 'query', $replace );
		$this->run_cron();
		remove_filter( 'query', $replace );

		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	/**
	 * Kill a real PHP process during an upload. That runs no cleanup code at all.
	 */
	public function test_killed_process_does_not_block_the_next_run() {
		if ( '\\' === DIRECTORY_SEPARATOR || ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'Needs proc_open() and signals.' );
		}

		$this->start_sync( array( $this->create_image( 'robust.jpg' ) ) );

		$log     = wp_tempnam( 'robust-log' );
		$process = proc_open(
			'exec ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/includes/busy-queue-run.php' ) . ' ' . escapeshellarg( $this->dir . '/robust.jpg' ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', $log, 'w' ),
			),
			$pipes
		);

		try {
			stream_set_blocking( $pipes[1], false );
			$output   = '';
			$deadline = microtime( true ) + 30;
			while ( false === strpos( $output, 'UPLOADING' ) && ! feof( $pipes[1] ) && microtime( true ) < $deadline ) {
				$output .= stream_get_contents( $pipes[1] );
				usleep( 20000 );
			}
			$this->assertStringContainsString( 'UPLOADING', $output, file_get_contents( $log ) );

			$this->run_cron();
			$this->assertEmpty( $this->requested_urls( 'PUT' ), 'The other process is still busy.' );
		} finally {
			proc_terminate( $process, 9 );
			fclose( $pipes[1] );
			proc_close( $process );
			unlink( $log );
		}

		// MySQL needs a moment to notice that the connection is gone.
		$deadline = microtime( true ) + 10;
		do {
			usleep( 20000 );
			$this->run_cron();
		} while ( ! $this->requested_urls( 'PUT' ) && microtime( true ) < $deadline );

		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
	}

	/**
	 * Slow uploads used to run on until the batch of 10 was done. A request that is
	 * already over its budget still handles one item, or the queue might never move.
	 */
	public function test_time_budget_is_checked_after_each_item() {
		$ids = array( $this->create_image( 'robust-1.jpg' ), $this->create_image( 'robust-2.jpg' ), $this->create_image( 'robust-3.jpg' ) );
		$this->start_sync( $ids );

		$this->run_cron( HOUR_IN_SECONDS );

		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( $ids[1], $ids[2] ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertTrue( get_option( 'bnog_sync_status' )['running'] );
	}

	/**
	 * The metadata used to be saved after the last size, while each PNG is deleted as
	 * soon as it is converted.
	 */
	public function test_interrupted_png_conversion_keeps_sizes_pointing_at_existing_files() {
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );

		$sizes = array();
		foreach ( array( 'thumbnail' => 150, 'card' => 150, 'medium' => 300, 'large' => 350 ) as $name => $px ) {
			$file = "robust-{$px}x{$px}.png";
			imagepng( imagecreatetruecolor( $px, $px ), $this->dir . '/' . $file );
			$sizes[ $name ] = array(
				'file'      => $file,
				'width'     => $px,
				'height'    => $px,
				'mime-type' => 'image/png',
			);
		}
		imagepng( imagecreatetruecolor( 400, 400 ), $this->dir . '/robust.png' );

		$id = self::factory()->attachment->create_object( '2026/12/robust.png', 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata(
			$id,
			array(
				'file'   => '2026/12/robust.png',
				'width'  => 400,
				'height' => 400,
				'sizes'  => $sizes,
			)
		);

		// "card" shares the first file and comes after the size that dies.
		foreach ( array( '/^robust-150x150/', '/^robust-300x300/' ) as $pattern ) {
			$this->kill_uploads_of( $pattern );

			try {
				$this->handler()->sync_attachment( $id, true );
				$this->fail( 'The upload should have been killed.' );
			} catch ( Error $e ) {
				$this->assertSame( 'killed', $e->getMessage() );
			}

			foreach ( wp_get_attachment_metadata( $id )['sizes'] as $name => $size ) {
				$this->assertFileExists( $this->dir . '/' . $size['file'], "$name, $pattern" );
				$this->assertSame( wp_check_filetype( $size['file'] )['type'], $size['mime-type'], $name );
			}
		}

		// The next attempt finishes the job.
		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $id, true ) );

		foreach ( wp_get_attachment_metadata( $id )['sizes'] as $name => $size ) {
			$this->assertStringEndsWith( '.jpg', $size['file'], $name );
			$this->assertStringEndsWith( '/' . $size['file'], get_post_meta( $id, '_bnog_cdn_url_' . $name, true ), $name );
		}
	}

	/**
	 * Hooks of wp_update_post() used to run before the metadata was saved.
	 */
	public function test_main_png_conversion_killed_in_a_hook_keeps_metadata_correct() {
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		imagepng( imagecreatetruecolor( 400, 400 ), $this->dir . '/robust.png' );
		$id = self::factory()->attachment->create_object( '2026/12/robust.png', 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata(
			$id,
			array(
				'file'   => '2026/12/robust.png',
				'width'  => 400,
				'height' => 400,
			)
		);

		$kill = function () {
			throw new Error( 'killed' );
		};
		add_action( 'edit_attachment', $kill );
		try {
			$this->handler()->sync_attachment( $id, true );
			$this->fail( 'The sync should have been killed.' );
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}
		remove_action( 'edit_attachment', $kill );

		$this->assertFileExists( $this->dir . '/robust.png' ); // References still need it.
		$this->assertSame( '2026/12/robust.jpg', get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( '2026/12/robust.jpg', wp_get_attachment_metadata( $id )['file'] );
	}

	/**
	 * The notices tell the user to start a new sync, which needs something to sync.
	 */
	public function test_sync_notices_disappear_when_nothing_is_waiting() {
		$id = $this->create_image( 'robust.jpg' );
		delete_option( BNOG_Media_Handler::QUEUE_OPTION );
		update_option(
			'bnog_sync_status',
			array(
				'running'       => false,
				'paused_reason' => 'Paused for a reason',
				'gave_up'       => 1,
			)
		);

		$html = $this->render_settings();
		$this->assertStringContainsString( 'Paused for a reason', $html );
		$this->assertStringContainsString( 'gave up on 1 file', $html );
		$this->assertStringContainsString( 'id="bnog-sync-btn"', $html );

		wp_delete_attachment( $id, true );

		$html = $this->render_settings();
		$this->assertStringNotContainsString( 'Paused for a reason', $html );
		$this->assertStringNotContainsString( 'gave up on', $html );
	}

	/**
	 * Click "Delete Local Files".
	 *
	 * @return array Decoded JSON response.
	 */
	private function click_delete_local() {
		return $this->click( array( bunny_net_offload_gelform()->admin, 'ajax_delete_local_files' ) );
	}

	/**
	 * Call an AJAX handler as an administrator.
	 *
	 * @param callable $handler AJAX handler.
	 * @return array Decoded JSON response.
	 */
	private function click( $handler ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nonce'] = wp_create_nonce( 'bnog_admin_nonce' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new WPDieException( 'ajax response sent' );
				};
			}
		);

		ob_start();
		try {
			call_user_func( $handler );
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$output = ob_get_clean();
		}

		return json_decode( $output, true );
	}

	public function test_delete_local_files_queues_only_attachments_with_a_local_file() {
		$local = $this->create_image( 'robust-local.jpg' );
		$gone  = $this->create_image( 'robust-gone.jpg', false );
		update_post_meta( $local, '_bnog_synced', true );
		update_post_meta( $gone, '_bnog_synced', true );

		$response = $this->click_delete_local();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 1, $response['data']['total'] );
		$this->assertStringContainsString( 'Processing 1 file.', $response['data']['message'] );
		$this->assertSame( array( $local ), get_option( 'bnog_delete_local_queue' ) );
	}

	public function test_delete_local_files_does_not_start_when_there_is_nothing_to_delete() {
		update_post_meta( $this->create_image( 'robust-gone.jpg', false ), '_bnog_synced', true );

		$response = $this->click_delete_local();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 0, $response['data']['total'] );
		$this->assertStringContainsString( 'no local copies', $response['data']['message'] );
		$this->assertEmpty( get_option( 'bnog_delete_local_queue' ) );
		$this->assertFalse( wp_next_scheduled( 'bnog_process_delete_local_queue' ) );
	}

	/**
	 * The next batch used to be scheduled at the end, so a killed batch ended the job
	 * while it still counted as running, and the button refused to start it again.
	 */
	public function test_delete_local_files_continues_after_a_killed_batch() {
		$ids = array();
		foreach ( array( 'bad', 'missing', 'good' ) as $name ) {
			$id = $this->create_image( "robust-$name.jpg" );
			update_post_meta( $id, '_bnog_synced', true );
			$ids[] = $id;
		}
		$this->click_delete_local();

		// Cron unschedules an event before running it.
		wp_clear_scheduled_hook( 'bnog_process_delete_local_queue' );
		$this->http_response_code = function ( $url ) {
			if ( 'robust-bad.jpg' === basename( $url ) ) {
				throw new Error( 'killed' );
			}
			return 'robust-missing.jpg' === basename( $url ) ? 404 : 200;
		};

		try {
			$this->handler()->process_delete_local_queue();
			$this->fail( 'The batch should have been killed.' );
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}

		$this->assertNotFalse( wp_next_scheduled( 'bnog_process_delete_local_queue' ) );
		$this->assertSame( array( $ids[1], $ids[2] ), get_option( 'bnog_delete_local_queue' ) );

		wp_clear_scheduled_hook( 'bnog_process_delete_local_queue' );
		$this->handler()->process_delete_local_queue();

		$this->assertFileExists( $this->dir . '/robust-bad.jpg', 'Never verified.' );
		$this->assertFileExists( $this->dir . '/robust-missing.jpg', 'Not on the CDN.' );
		$this->assertFileDoesNotExist( $this->dir . '/robust-good.jpg' );
		$this->assertFalse( get_option( 'bnog_delete_local_status' )['running'] );
		$this->assertFalse( wp_next_scheduled( 'bnog_process_delete_local_queue' ) );
	}

	public function test_interrupted_delete_local_job_can_be_started_again() {
		$this->configure_plugin( array( 'storage_region' => 'DE', 'keep_local_files' => false ) );
		$id = $this->create_image( 'robust.jpg' );
		update_post_meta( $id, '_bnog_synced', true );
		$button = 'id="bnog-delete-local-btn"';

		$this->assertTrue( $this->click_delete_local()['success'] );
		$this->assertStringNotContainsString( $button, $this->render_settings() );
		$this->assertFalse( $this->click_delete_local()['success'], 'Already in progress.' );

		// Marked as running, but nothing will continue it.
		wp_clear_scheduled_hook( 'bnog_process_delete_local_queue' );

		$this->assertStringContainsString( $button, $this->render_settings() );
		$this->assertTrue( $this->click_delete_local()['success'] );
		$this->assertNotFalse( wp_next_scheduled( 'bnog_process_delete_local_queue' ) );
	}

	/**
	 * Queue a synced image for Delete Local Files, with its current version on the CDN.
	 *
	 * @return int Attachment ID.
	 */
	private function queue_local_delete() {
		$id = $this->create_image( 'robust.jpg' );
		$this->assertTrue( $this->handler()->sync_attachment( $id ) );
		$this->assertSame( 1, $this->click_delete_local()['data']['total'] );
		$this->http_requests = array();

		return $id;
	}

	/**
	 * The old version is still on the CDN at the same URL, so finding a file there
	 * doesn't prove that the new one was uploaded.
	 */
	public function test_delete_local_files_keeps_an_image_whose_new_version_was_not_uploaded() {
		$id = $this->queue_local_delete();

		// Replaced in place, as media replacement plugins do, but the upload fails.
		copy( DIR_TESTDATA . '/images/2004-07-22-DSC_0008.jpg', $this->dir . '/robust.jpg' );
		$this->http_response_code = function ( $url, $args ) {
			return 'PUT' === $args['method'] ? 403 : 200;
		};
		$this->handler()->process_thumbnails( array( 'file' => '2026/12/robust.jpg' ), $id );
		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );

		$this->handler()->process_delete_local_queue();

		$this->assertFileEquals( DIR_TESTDATA . '/images/2004-07-22-DSC_0008.jpg', $this->dir . '/robust.jpg' );
		$this->assertSame( 1, get_option( 'bnog_delete_local_status' )['skipped'] );
	}

	public function test_delete_local_files_keeps_an_image_whose_resize_was_killed() {
		$id = $this->queue_local_delete();
		$this->configure_plugin( array( 'max_width' => 300, 'max_height' => 300 ) );
		$this->start_sync( array( $id ) );
		update_option( 'bnog_sync_status', array( 'resize_before_sync' => true ) + get_option( 'bnog_sync_status' ) );

		$this->kill_uploads_of( '/^robust/' );
		$this->assertFalse( $this->run_cron() );

		$this->http_response_code = 200;
		$this->handler()->process_delete_local_queue();
		$this->assertFileExists( $this->dir . '/robust.jpg' );

		// The retry uploads the resized file.
		$this->http_requests = array();
		$this->run_cron();
		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
		$uploaded = wp_list_filter( $this->http_requests, array( 'method' => 'PUT' ) );
		$this->assertSame( 300, getimagesizefromstring( reset( $uploaded )['body'] )[0] );
	}

	/**
	 * Another request starts to change the image while its files are checked on the CDN.
	 */
	public function test_delete_local_files_notices_a_change_during_the_checks() {
		$id = $this->queue_local_delete();

		$this->http_response_code = function () use ( $id ) {
			global $wpdb;
			$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_bnog_synced' ) ); // Not in this request's cache.
			return 200;
		};
		$this->handler()->process_delete_local_queue();

		$this->assertNotEmpty( $this->requested_urls( 'HEAD' ) );
		$this->assertFileExists( $this->dir . '/robust.jpg' );
	}
}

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

	const LOCK_OPTION = 'bnog_queue_lock';

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'storage_region' => 'DE' ) );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/robust*' ) );
		unset( $_POST['nonce'] );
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

		return self::factory()->attachment->create_object(
			'2026/12/' . $file,
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2020-01-01 00:00:00',
				'post_date_gmt'  => '2020-01-01 00:00:00',
			)
		);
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
	 * Write the lock row as another process would.
	 *
	 * @param float $expires Expiry timestamp.
	 * @return string Lock value.
	 */
	private function write_lock( $expires ) {
		global $wpdb;
		$value = sprintf( '%.6F', $expires );
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK_OPTION,
				'option_value' => $value,
				'autoload'     => 'no',
			)
		);
		return $value;
	}

	/**
	 * Read the lock row.
	 *
	 * @return string|null
	 */
	private function read_lock() {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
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

		$this->assertFalse( $this->run_cron() );
		$this->assertSame( array( $good, $bad ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );

		for ( $run = 2; $run <= 6; $run++ ) {
			$this->run_cron();
		}

		$this->assertCount( 1, $this->requested_urls( 'PUT', 'robust-good' ) );
		$this->assertCount( BNOG_Media_Handler::MAX_ATTEMPTS, $this->requested_urls( 'PUT', 'robust-bad' ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['gave_up'] );
		$this->assertEmpty( $status['attempts'] );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
	}

	public function test_success_after_a_killed_attempt_clears_the_attempts() {
		$id = $this->create_image( 'robust.jpg' );
		$this->start_sync( array( $id ) );
		$this->kill_uploads_of( '/^robust/' );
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
	public function test_overlapping_run_does_nothing() {
		$first  = $this->create_image( 'robust-1.jpg' );
		$second = $this->create_image( 'robust-2.jpg' );
		$this->start_sync( array( $first, $second ) );

		$nested                   = false;
		$this->http_response_code = function () use ( &$nested ) {
			if ( ! $nested ) {
				$nested = true;
				$this->handler()->process_queue();
				$nested = false;
			}
			return 403;
		};

		$this->run_cron();

		$this->assertCount( 2, $this->requested_urls( 'PUT' ) );
		$this->assertSame( 2, get_option( 'bnog_sync_status' )['errors'] );
		$this->assertSame(
			array(
				$first  => 1,
				$second => 1,
			),
			get_option( 'bnog_sync_status' )['attempts']
		);
		$this->assertNull( $this->read_lock(), 'The lock must be released.' );
	}

	public function test_lock_of_a_killed_run_expires() {
		$this->start_sync( array( $this->create_image( 'robust.jpg' ) ) );

		$lock = $this->write_lock( microtime( true ) + 60 );
		$this->run_cron();
		$this->assertEmpty( $this->requested_urls( 'PUT' ) );
		$this->assertSame( $lock, $this->read_lock() );

		$this->write_lock( microtime( true ) - 1 );
		$this->run_cron();
		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
		$this->assertNull( $this->read_lock() );
	}

	/**
	 * A run that outlived its lock must leave the queue, and the lock, to the run that took over.
	 */
	public function test_run_stops_when_another_run_took_over_its_lock() {
		$this->start_sync( array( $this->create_image( 'robust-1.jpg' ), $this->create_image( 'robust-2.jpg' ) ) );

		$lock                     = '';
		$this->http_response_code = function () use ( &$lock ) {
			$lock = $this->write_lock( microtime( true ) + 1000 );
			return 200;
		};

		$this->run_cron();

		$this->assertCount( 1, $this->requested_urls( 'PUT' ) );
		$this->assertSame( $lock, $this->read_lock() );
	}

	/**
	 * An image with many sizes can take longer to upload than the lock lasts.
	 */
	public function test_lock_is_renewed_for_each_file() {
		$id = $this->create_image( 'robust.jpg' );
		copy( $this->dir . '/robust.jpg', $this->dir . '/robust-150x150.jpg' );
		copy( $this->dir . '/robust.jpg', $this->dir . '/robust-300x200.jpg' );
		wp_update_attachment_metadata(
			$id,
			array(
				'file'  => '2026/12/robust.jpg',
				'sizes' => array(
					'thumbnail' => array( 'file' => 'robust-150x150.jpg' ),
					'medium'    => array( 'file' => 'robust-300x200.jpg' ),
				),
			)
		);
		$this->start_sync( array( $id ) );

		$locks                    = array();
		$this->http_response_code = function () use ( &$locks ) {
			$locks[] = $this->read_lock();
			return 200;
		};

		$this->run_cron();

		$this->assertCount( 3, array_unique( array_filter( $locks ) ) );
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
			bunny_net_offload_gelform()->admin->ajax_delete_local_files();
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
}

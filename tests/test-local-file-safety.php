<?php
/**
 * Tests that local files are only deleted once they are safely on the CDN.
 *
 * Regression: with keep_local_files off, sync_attachment() deleted the full-size
 * original of a -scaled image, which is never uploaded, and deleted thumbnails
 * whose upload had failed.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Local_File_Safety extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';
	const CDN     = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';

	const MAIN     = 'safety-scaled.jpg';
	const ORIGINAL = 'safety.jpg';
	const THUMB    = 'safety-150x150.jpg';
	const MEDIUM   = 'safety-300x200.jpg';

	const ALL_FILES = array( self::MAIN, self::ORIGINAL, self::THUMB, self::MEDIUM );

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'keep_local_files' => false ) );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
		foreach ( self::ALL_FILES as $file ) {
			copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/' . $file );
		}
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/safety*' ) );
		parent::tear_down();
	}

	/**
	 * Metadata of a -scaled image with two sizes.
	 *
	 * @return array
	 */
	private function metadata() {
		return array(
			'file'           => '2026/12/' . self::MAIN,
			'original_image' => self::ORIGINAL,
			'sizes'          => array(
				'thumbnail' => array( 'file' => self::THUMB ),
				'medium'    => array( 'file' => self::MEDIUM ),
			),
		);
	}

	/**
	 * Create the attachment record for the test files.
	 *
	 * @return int Attachment ID.
	 */
	private function create_attachment() {
		$attachment_id = self::factory()->attachment->create_object(
			'2026/12/' . self::MAIN,
			0,
			array( 'post_mime_type' => 'image/jpeg' )
		);
		wp_update_attachment_metadata( $attachment_id, $this->metadata() );
		$this->end_wait( $attachment_id );

		return $attachment_id;
	}

	/**
	 * Create an attachment record without metadata, that the queue no longer waits for.
	 *
	 * @param string $file File name.
	 * @return int Attachment ID.
	 */
	private function create_bare_attachment( $file ) {
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . $file, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->end_wait( $attachment_id );

		return $attachment_id;
	}

	/**
	 * Let the time pass during which the queue leaves an attachment alone.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function end_wait( $attachment_id ) {
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );
	}

	/**
	 * Create a synced PNG attachment with one size, and turn PNG conversion on.
	 *
	 * @return int Attachment ID.
	 */
	private function create_png_attachment() {
		$this->configure_plugin(
			array(
				'keep_local_files'   => true,
				'convert_png_to_jpg' => true,
			)
		);

		imagepng( imagecreatetruecolor( 200, 200 ), $this->dir . '/safety-png.png' );
		imagepng( imagecreatetruecolor( 150, 150 ), $this->dir . '/safety-png-150x150.png' );

		$attachment_id = self::factory()->attachment->create_object( '2026/12/safety-png.png', 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'file'   => '2026/12/safety-png.png',
				'width'  => 200,
				'height' => 200,
				'sizes'  => array( 'thumbnail' => array( 'file' => 'safety-png-150x150.png' ) ),
			)
		);
		update_post_meta( $attachment_id, '_bnog_synced', true );
		update_post_meta( $attachment_id, '_bnog_cdn_url', self::CDN . 'safety-png.png' );

		return $attachment_id;
	}

	/**
	 * Change an option's row as another request would: this request's cache doesn't notice.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 */
	private function write_option_row( $option, $value ) {
		global $wpdb;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $value ) ), array( 'option_name' => $option ) );
	}

	/**
	 * Read an option's row from the database.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	private function read_option_row( $option ) {
		global $wpdb;
		return maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) ) );
	}

	/**
	 * Render the settings page of a connected site.
	 *
	 * @param array $status     Sync status.
	 * @param array $queue      Sync queue.
	 * @param bool  $keep_local Value of keep_local_files.
	 * @return string HTML.
	 */
	private function render_settings( $status, $queue = array(), $keep_local = true ) {
		$this->configure_plugin(
			array(
				'keep_local_files' => $keep_local,
				'storage_region'   => 'DE',
			)
		);
		update_option( 'bnog_sync_status', $status );
		update_option( BNOG_Media_Handler::QUEUE_OPTION, $queue );

		ob_start();
		$this->invoke_private( bunny_net_offload_gelform()->admin, 'render_configured_screen', bunny_net_offload_gelform()->get_config() );
		return ob_get_clean();
	}

	/**
	 * Answer requests for one file with an error (4xx: the uploader doesn't retry those).
	 *
	 * @param string $file File name.
	 * @param int    $code HTTP status.
	 */
	private function fail_requests_for( $file, $code = 403 ) {
		$this->http_response_code = function ( $url ) use ( $file, $code ) {
			return basename( $url ) === $file ? $code : 200;
		};
	}

	/**
	 * The test files that still exist locally.
	 *
	 * @return string[]
	 */
	private function local_files() {
		return array_values(
			array_filter(
				self::ALL_FILES,
				function ( $file ) {
					return file_exists( $this->dir . '/' . $file );
				}
			)
		);
	}

	/**
	 * Run the queue as a bulk sync does.
	 *
	 * @param int[] $attachment_ids Queue contents.
	 * @param int   $errors         Error count so far.
	 */
	private function run_queue( $attachment_ids, $errors = 0 ) {
		update_option( BNOG_Media_Handler::QUEUE_OPTION, $attachment_ids );
		update_option(
			'bnog_sync_status',
			array(
				'running' => true,
				'errors'  => $errors,
			)
		);
		// The time budget counts from the start of the request: here, the whole test run.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );

		$this->handler()->process_queue();
	}

	/**
	 * Media handler instance.
	 *
	 * @return BNOG_Media_Handler
	 */
	private function handler() {
		return bunny_net_offload_gelform()->media_handler;
	}

	public function test_sync_deletes_uploaded_files_and_keeps_original() {
		$attachment_id = $this->create_attachment();

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertEqualsCanonicalizing(
			array( self::STORAGE . self::MAIN, self::STORAGE . self::THUMB, self::STORAGE . self::MEDIUM ),
			$this->requested_urls( 'PUT' )
		);
		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	/**
	 * The original's remote path may belong to another attachment (photo.jpg next
	 * to photo-scaled.jpg), so deleting the scaled image must not touch it.
	 */
	public function test_delete_leaves_original_path_in_storage_alone() {
		$attachment_id = $this->create_attachment();

		$this->handler()->handle_delete( $attachment_id );

		$this->assertContains( self::STORAGE . self::MAIN, $this->requested_urls( 'DELETE' ) );
		$this->assertNotContains( self::STORAGE . self::ORIGINAL, $this->requested_urls( 'DELETE' ) );
	}

	public function data_uploaded_files() {
		return array(
			'main file' => array( self::MAIN ),
			'thumbnail' => array( self::THUMB ),
		);
	}

	/**
	 * A failed re-sync keeps every local file and shows the attachment as waiting
	 * to sync again. The retry completes the job and still purges the edge cache.
	 *
	 * @dataProvider data_uploaded_files
	 *
	 * @param string $file File whose upload fails.
	 */
	public function test_failed_resync_keeps_files_and_retry_completes( $file ) {
		$attachment_id = $this->create_attachment();
		update_post_meta( $attachment_id, '_bnog_synced', true );
		update_post_meta( $attachment_id, '_bnog_cdn_url', self::CDN . self::MAIN );
		$this->fail_requests_for( $file );

		$result = $this->handler()->sync_attachment( $attachment_id );

		$this->assertWPError( $result );
		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );

		$this->http_response_code = 200;
		$this->http_requests      = array();

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assertContains( self::STORAGE . $file, $this->requested_urls( 'PUT' ) );
		$this->assertCount( 1, $this->requested_urls( 'POST', '/purge' ) );
		// Visitors got the local copy of a failed size, and cached pages may still link to it.
		$this->assertSame( self::THUMB === $file ? array( self::ORIGINAL, self::THUMB ) : array( self::ORIGINAL ), $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
	}

	/**
	 * With keep_local_files on nothing is at risk, but the thumbnail must be retried.
	 */
	public function test_failed_thumbnail_with_keep_local_files_leaves_attachment_unsynced() {
		$this->configure_plugin( array( 'keep_local_files' => true ) );
		$attachment_id = $this->create_attachment();
		$this->fail_requests_for( self::THUMB );

		$this->assertWPError( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	/**
	 * If process_thumbnails() deleted the main file while a thumbnail failed, the
	 * next sync would give up with "file_not_found" and never upload the thumbnail.
	 * Starts from a synced attachment, as when thumbnails are regenerated.
	 */
	public function test_process_thumbnails_failure_is_completed_by_next_sync() {
		$attachment_id = $this->create_attachment();
		update_post_meta( $attachment_id, '_bnog_synced', true );
		$this->fail_requests_for( self::THUMB );

		$this->handler()->process_thumbnails( $this->metadata(), $attachment_id );

		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );

		// WordPress saves the new metadata after the filter, so the queue waits a moment.
		$this->http_response_code = 200;
		$this->run_queue( array( $attachment_id ) );
		$this->assertSame( self::ALL_FILES, $this->local_files() );

		$this->end_wait( $attachment_id );
		$this->run_queue( array( $attachment_id ) );

		// Cached pages may link to the local copy of the size that failed.
		$this->assertSame( array( self::ORIGINAL, self::THUMB ), $this->local_files() );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertSame( self::CDN . self::THUMB, get_post_meta( $attachment_id, '_bnog_cdn_url_thumbnail', true ) );
	}

	/**
	 * Two sizes with the same dimensions share one file. Deleting it after the first
	 * size left the second without a CDN URL.
	 */
	public function test_process_thumbnails_sets_cdn_url_for_sizes_sharing_a_file() {
		$attachment_id             = $this->create_attachment();
		$metadata                  = $this->metadata();
		$metadata['sizes']['card'] = array( 'file' => self::THUMB );

		$this->handler()->process_thumbnails( $metadata, $attachment_id );

		$this->assertSame( self::CDN . self::THUMB, get_post_meta( $attachment_id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( self::CDN . self::THUMB, get_post_meta( $attachment_id, '_bnog_cdn_url_card', true ) );
		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
	}

	/**
	 * A failing item used to be retried back to back until the sync paused at 50 errors.
	 */
	public function test_queue_attempts_a_failing_item_once_per_run() {
		$attachment_id = $this->create_attachment();
		$this->fail_requests_for( self::MAIN );

		$this->run_queue( array( $attachment_id ) );

		$this->assertCount( 1, $this->requested_urls( 'PUT', self::MAIN ) );
		$this->assertSame( array( $attachment_id ), array_values( get_option( BNOG_Media_Handler::QUEUE_OPTION ) ) );
		$status = get_option( 'bnog_sync_status' );
		$this->assertTrue( $status['running'] );
		$this->assertSame( 1, $status['errors'] );

		// The next cron run tries it again.
		$this->http_response_code = 200;
		$this->handler()->process_queue();

		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	/**
	 * Failures at the front of the queue must not keep later batches from running.
	 */
	public function test_queue_reaches_items_behind_a_full_batch_of_failures() {
		$failing = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$failing[] = $this->create_attachment();
		}
		$missing = $this->create_bare_attachment( 'safety-missing.jpg' );
		$this->fail_requests_for( self::MAIN );

		$this->run_queue( array_merge( $failing, array( $missing ) ) );

		$this->assertCount( 10, $this->requested_urls( 'PUT', self::MAIN ) );
		$this->assertEqualsCanonicalizing( $failing, get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	/**
	 * The sync pauses after 50 consecutive errors, so a success starts the count again.
	 */
	public function test_queue_success_resets_error_count() {
		$succeeding = $this->create_attachment();
		$failing    = $this->create_bare_attachment( self::ORIGINAL );
		$this->fail_requests_for( self::ORIGINAL );

		$this->run_queue( array( $succeeding, $failing ), 49 );

		$status = get_option( 'bnog_sync_status' );
		$this->assertSame( 1, $status['errors'] );
		$this->assertTrue( $status['running'] );
		$this->assertArrayNotHasKey( 'paused_reason', $status );
	}

	/**
	 * The "delete local files" tool checks each file on the CDN first.
	 */
	public function test_delete_local_tool_keeps_files_missing_from_cdn() {
		$attachment_id = $this->create_attachment();
		update_post_meta( $attachment_id, '_bnog_synced', true );

		$this->fail_requests_for( self::THUMB, 404 );
		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertSame( self::ALL_FILES, $this->local_files() );

		// Every URL answers 200, including the original's: that could be another attachment's file.
		$this->http_response_code = 200;
		$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
	}

	/**
	 * Without a limit per file, each new upload reset the error count and the failing
	 * file kept the sync running forever.
	 */
	public function test_sync_ends_despite_a_permanent_failure_and_new_uploads() {
		$failing = $this->create_attachment();
		$this->fail_requests_for( self::MAIN );

		$this->run_queue( array( $failing ) );
		for ( $run = 2; $run <= BNOG_Media_Handler::MAX_ATTEMPTS; $run++ ) {
			$this->assertTrue( get_option( 'bnog_sync_status' )['running'] );

			copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/' . self::ORIGINAL );
			$this->handler()->add_to_queue( $this->create_bare_attachment( self::ORIGINAL ) );
			$this->handler()->process_queue();
		}

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['gave_up'] );
		$this->assertArrayNotHasKey( 'paused_reason', $status );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertCount( BNOG_Media_Handler::MAX_ATTEMPTS, $this->requested_urls( 'PUT', self::MAIN ) );
		$this->assertSame( '', get_post_meta( $failing, '_bnog_synced', true ) );

		// A new sync starts counting again.
		$this->run_queue( array( $failing ) );
		$this->assertTrue( get_option( 'bnog_sync_status' )['running'] );
		$this->assertContains( $failing, get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	/**
	 * A file that is missing locally never contacts Bunny, so it says nothing about an outage.
	 */
	public function test_skipped_file_does_not_reset_error_count() {
		$missing = $this->create_bare_attachment( 'safety-missing.jpg' );
		$failing = $this->create_attachment();
		$this->fail_requests_for( self::MAIN );

		$this->run_queue( array( $missing, $failing ), 49 );

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertNotEmpty( $status['paused_reason'] );
	}

	public function data_new_uploads() {
		return array(
			'image'                      => array( 'image/jpeg', 'now' ),
			'image imported from a blog' => array( 'image/jpeg', '2015-01-01 00:00:00' ),
			'PDF'                        => array( 'application/pdf', 'now' ),
		);
	}

	/**
	 * Uploading and deleting the main file before WordPress made the sizes from it
	 * would leave the attachment without any. An import keeps the original date.
	 *
	 * @dataProvider data_new_uploads
	 *
	 * @param string $mime_type MIME type.
	 * @param string $date      Attachment date.
	 */
	public function test_queue_waits_for_sizes_of_a_new_upload( $mime_type, $date ) {
		$this->configure_plugin(
			array(
				'keep_local_files' => false,
				'sync_all_files'   => true,
			)
		);
		$date = gmdate( 'Y-m-d H:i:s', strtotime( $date ) );
		$new  = self::factory()->attachment->create_object(
			'2026/12/' . self::ORIGINAL,
			0,
			array(
				'post_mime_type' => $mime_type,
				'post_date'      => $date,
				'post_date_gmt'  => $date,
			)
		);
		$metadata = array(
			'file'   => '2026/12/' . self::ORIGINAL,
			'width'  => 640,
			'height' => 480,
			'sizes'  => array(),
		);

		// WordPress saves the metadata before making the first size, and after each one.
		foreach ( array( null, array(), array( 'medium' => array( 'file' => self::MEDIUM ) ) ) as $sizes ) {
			if ( null !== $sizes ) {
				$metadata['sizes'] = $sizes;
				wp_update_attachment_metadata( $new, $metadata );
			}

			$this->run_queue( array( $new ) );

			$this->assertEmpty( $this->http_requests );
			$this->assertContains( self::ORIGINAL, $this->local_files() );
			$this->assertContains( $new, get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
			$this->assertSame(
				array(
					'running' => true,
					'errors'  => 0,
				),
				get_option( 'bnog_sync_status' )
			);
		}

		// The sizes are done: they are uploaded, and the next run ends the sync.
		$metadata['sizes']['thumbnail'] = array( 'file' => self::THUMB );
		wp_update_attachment_metadata( $new, apply_filters( 'wp_generate_attachment_metadata', $metadata, $new, 'create' ) );
		$this->handler()->process_queue();

		$this->assertCount( 3, $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( self::MAIN ), $this->local_files() );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	public function test_queue_syncs_image_without_metadata_once_wait_is_over() {
		$old = $this->create_bare_attachment( self::ORIGINAL );

		$this->run_queue( array( $old ) );

		$this->assertSame( array( self::STORAGE . self::ORIGINAL ), $this->requested_urls( 'PUT' ) );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	public function data_converted_files() {
		return array(
			'main file' => array( '/safety-png\.jpg$/' ),
			'thumbnail' => array( '/safety-png-150x150.*\.jpg$/' ), // WordPress may add a suffix.
		);
	}

	/**
	 * After PNG-to-JPEG conversion content points at a .jpg. If that isn't on the CDN,
	 * the attachment must not count as synced, even with local files kept and even
	 * when the retry, which no longer converts anything, fails too.
	 *
	 * @dataProvider data_converted_files
	 *
	 * @param string $pattern Matches the URL whose upload fails.
	 */
	public function test_failed_upload_of_converted_file_leaves_attachment_unsynced( $pattern ) {
		$attachment_id = $this->create_png_attachment();

		$this->http_response_code = function ( $url ) use ( $pattern ) {
			return preg_match( $pattern, $url ) ? 403 : 200;
		};

		foreach ( array( 'conversion', 'retry' ) as $attempt ) {
			$this->assertWPError( $this->handler()->sync_attachment( $attachment_id, true ), $attempt );
			$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ), $attempt );
		}

		$this->http_response_code = 200;

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id, true ) );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	public function data_upload_results() {
		return array(
			'upload succeeds' => array( 200 ),
			'upload fails'    => array( 403 ),
		);
	}

	/**
	 * get_option() is cached per request, so the queue could undo a Stop made meanwhile.
	 *
	 * @dataProvider data_upload_results
	 *
	 * @param int $code HTTP status of the upload.
	 */
	public function test_stop_from_another_request_during_an_upload_is_kept( $code ) {
		$first  = $this->create_attachment();
		$second = $this->create_bare_attachment( self::ORIGINAL );

		$this->http_response_code = function () use ( $code ) {
			$this->write_option_row( BNOG_Media_Handler::QUEUE_OPTION, array() );
			$this->write_option_row(
				'bnog_sync_status',
				array(
					'running' => false,
					'errors'  => 7,
				)
			);
			return $code;
		};

		$this->run_queue( array( $first, $second ), 7 );

		$this->assertSame(
			array(
				'running' => false,
				'errors'  => 7,
			),
			$this->read_option_row( 'bnog_sync_status' )
		);
		$this->assertSame( array(), $this->read_option_row( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertEmpty( $this->requested_urls( 'PUT', self::ORIGINAL ) );
	}

	/**
	 * An upload queued by another request must not be lost when the queue is written back.
	 */
	public function test_item_queued_by_another_request_during_an_upload_is_kept() {
		$first  = $this->create_attachment();
		$second = $this->create_bare_attachment( self::ORIGINAL );

		$this->http_response_code = function ( $url ) use ( $first, $second ) {
			if ( basename( $url ) === self::MAIN ) {
				$this->write_option_row( BNOG_Media_Handler::QUEUE_OPTION, array( $first, $second ) );
			}
			return 200;
		};

		$this->run_queue( array( $first ) );

		$this->assertCount( 1, $this->requested_urls( 'PUT', '/' . self::ORIGINAL ) );
		$this->assertSame( array(), $this->read_option_row( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	public function test_status_tab_shows_paused_reason_and_files_given_up_on() {
		$this->create_attachment(); // Waiting to sync.

		$html = $this->render_settings(
			array(
				'running'       => false,
				'paused_reason' => 'Paused <b>now</b>',
				'gave_up'       => 2,
			)
		);

		$this->assertStringContainsString( 'Paused &lt;b&gt;now&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'gave up on 2 files', $html );
		$this->assertStringNotContainsString( 'gave up on', $this->render_settings( array( 'running' => false ) ) );
	}

	/**
	 * Every running sync can be stopped, from each place that shows it.
	 */
	public function test_running_sync_has_stop_buttons_with_unique_ids() {
		$status = array( 'running' => true );
		$button = '<button type="button" class="button button-small bnog-stop-bulk-btn"';

		$this->assertSame( 0, substr_count( $this->render_settings( array( 'running' => false ) ), $button ) );
		$this->assertSame( 1, substr_count( $this->render_settings( $status, array( 1 ), false ), $button ) );

		$html = $this->render_settings( $status + array( 'resize_before_sync' => true ), array( 1 ) );
		$this->assertSame( 2, substr_count( $html, $button ) );

		preg_match_all( '/\sid="([^"]+)"/', $html, $ids );
		$this->assertSame( array_unique( $ids[1] ), $ids[1] );
	}

	/**
	 * The settings must not promise that full-size originals are offloaded or deleted.
	 */
	public function test_settings_say_that_originals_stay() {
		$html = $this->render_settings( array(), array(), false );

		$this->assertStringNotContainsString( 'Keep original files', $html );
		$this->assertSame( 2, substr_count( $html, 'are not uploaded and always stay on your server' ) );
	}
}

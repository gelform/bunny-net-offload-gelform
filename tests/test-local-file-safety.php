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
		foreach ( self::ALL_FILES as $file ) {
			if ( file_exists( $this->dir . '/' . $file ) ) {
				unlink( $this->dir . '/' . $file );
			}
		}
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

		return $attachment_id;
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
		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
	}

	/**
	 * With keep_local_files on nothing is at risk: a failed thumbnail doesn't fail the sync.
	 */
	public function test_sync_with_keep_local_files_is_unchanged() {
		$this->configure_plugin( array( 'keep_local_files' => true ) );
		$attachment_id = $this->create_attachment();
		$this->fail_requests_for( self::THUMB );

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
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

		$this->http_response_code = 200;
		$this->run_queue( array( $attachment_id ) );

		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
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
		$missing = self::factory()->attachment->create_object( '2026/12/safety-missing.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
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
		$failing    = self::factory()->attachment->create_object( '2026/12/' . self::ORIGINAL, 0, array( 'post_mime_type' => 'image/jpeg' ) );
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

		$this->fail_requests_for( self::THUMB, 404 );
		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertSame( self::ALL_FILES, $this->local_files() );

		// Every URL answers 200, including the original's: that could be another attachment's file.
		$this->http_response_code = 200;
		$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
	}
}

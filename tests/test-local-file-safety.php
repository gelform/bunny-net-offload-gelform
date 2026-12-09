<?php
/**
 * Tests that local files are only deleted once they are safely on the CDN.
 *
 * Regression: with keep_local_files off, sync_attachment() deleted the full-size
 * original of a -scaled image without ever uploading it, and deleted thumbnails
 * whose upload had failed.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Local_File_Safety extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';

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
	 * Storage URLs of all test files.
	 *
	 * @return string[]
	 */
	private function all_storage_urls() {
		return array_map(
			function ( $file ) {
				return self::STORAGE . $file;
			},
			self::ALL_FILES
		);
	}

	/**
	 * Media handler instance.
	 *
	 * @return BNOG_Media_Handler
	 */
	private function handler() {
		return bunny_net_offload_gelform()->media_handler;
	}

	public function test_sync_uploads_every_file_including_original_before_deleting() {
		$attachment_id = $this->create_attachment();

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertEqualsCanonicalizing( $this->all_storage_urls(), $this->requested_urls( 'PUT' ) );
		$this->assertSame( array(), $this->local_files() );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	public function data_secondary_files() {
		return array(
			'original'  => array( self::ORIGINAL ),
			'thumbnail' => array( self::THUMB ),
		);
	}

	/**
	 * A failed upload keeps the local files, reports an error so the queue retries,
	 * and leaves the attachment unsynced; the retry then completes the job.
	 *
	 * @dataProvider data_secondary_files
	 *
	 * @param string $file File whose upload fails.
	 */
	public function test_sync_keeps_local_files_when_an_upload_fails_and_retry_completes( $file ) {
		$attachment_id = $this->create_attachment();
		$this->fail_requests_for( $file );

		$result = $this->handler()->sync_attachment( $attachment_id );

		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertWPError( $result );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );

		$this->http_response_code = 200;
		$this->http_requests      = array();

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assertContains( self::STORAGE . $file, $this->requested_urls( 'PUT' ) );
		$this->assertSame( array(), $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
	}

	/**
	 * With keep_local_files on nothing is at risk: the original isn't uploaded and
	 * a failed thumbnail doesn't fail the sync.
	 */
	public function test_sync_with_keep_local_files_is_unchanged() {
		$this->configure_plugin( array( 'keep_local_files' => true ) );
		$attachment_id = $this->create_attachment();
		$this->fail_requests_for( self::THUMB );

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertNotContains( self::STORAGE . self::ORIGINAL, $this->requested_urls( 'PUT' ) );
		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	public function test_delete_removes_original_from_storage() {
		$attachment_id = $this->create_attachment();

		$this->handler()->handle_delete( $attachment_id );

		$this->assertEqualsCanonicalizing( $this->all_storage_urls(), $this->requested_urls( 'DELETE' ) );
	}

	/**
	 * On upload, deleting the main file while a thumbnail failed would make the
	 * queued sync give up with "file_not_found" and never upload the thumbnail.
	 */
	public function test_process_thumbnails_failure_can_be_completed_by_queued_sync() {
		$attachment_id = $this->create_attachment();
		$this->fail_requests_for( self::THUMB );

		$this->handler()->process_thumbnails( $this->metadata(), $attachment_id );

		$this->assertSame( self::ALL_FILES, $this->local_files() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertContains( $attachment_id, get_option( BNOG_Media_Handler::QUEUE_OPTION ) );

		$this->http_response_code = 200;

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assertSame( array(), $this->local_files() );
	}

	/**
	 * process_thumbnails() doesn't upload the original, so it must not delete it.
	 */
	public function test_process_thumbnails_success_deletes_only_uploaded_files() {
		$attachment_id = $this->create_attachment();

		$this->handler()->process_thumbnails( $this->metadata(), $attachment_id );

		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	/**
	 * The "delete local files" tool checks each file on the CDN first.
	 */
	public function test_delete_local_tool_keeps_files_missing_from_cdn() {
		$attachment_id = $this->create_attachment();

		$this->fail_requests_for( self::THUMB, 404 );
		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertSame( self::ALL_FILES, $this->local_files() );

		$this->fail_requests_for( self::ORIGINAL, 404 );
		$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertSame( array( self::ORIGINAL ), $this->local_files() );
	}
}

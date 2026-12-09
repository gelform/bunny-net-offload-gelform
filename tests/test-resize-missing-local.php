<?php
/**
 * Tests that Resize and Compress Files leaves CDN-only images alone.
 *
 * Regression: the button queued every image attachment, including those whose
 * files exist only on the CDN, and the sync then marked these properly synced
 * attachments as skipped with file_not_found.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Resize_Missing_Local extends BNOG_Unit_Test_Case {

	const CDN = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';

	/**
	 * Local files created by a test, removed in tear_down.
	 *
	 * @var string[]
	 */
	private $created_files = array();

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nonce'] = wp_create_nonce( 'bnog_admin_nonce' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );
	}

	public function tear_down() {
		foreach ( $this->created_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		unset( $_POST['nonce'] );
		parent::tear_down();
	}

	/**
	 * Make wp_die() throw, so a test continues after wp_send_json_*().
	 *
	 * @return callable
	 */
	public function ajax_die_handler() {
		return function () {
			throw new WPDieException( 'ajax response sent' );
		};
	}

	/**
	 * Create an image attachment, with or without its local file.
	 *
	 * @param string $file       File name in uploads/2026/12.
	 * @param bool   $with_local Whether the local file exists.
	 * @param bool   $synced     Whether the attachment is synced to the CDN.
	 * @return int Attachment ID.
	 */
	private function create_image( $file, $with_local, $synced = true ) {
		if ( $with_local ) {
			$dir = wp_upload_dir()['basedir'] . '/2026/12';
			wp_mkdir_p( $dir );
			copy( DIR_TESTDATA . '/images/canola.jpg', $dir . '/' . $file );
			$this->created_files[] = $dir . '/' . $file;
		}

		$attachment_id = self::factory()->attachment->create_object(
			'2026/12/' . $file,
			0,
			array( 'post_mime_type' => 'image/jpeg' )
		);

		if ( $synced ) {
			update_post_meta( $attachment_id, '_bnog_synced', true );
			update_post_meta( $attachment_id, '_bnog_cdn_url', self::CDN . $file );
		}

		return $attachment_id;
	}

	/**
	 * Click "Resize and Compress Files".
	 *
	 * @return array Decoded JSON response.
	 */
	private function click_resize() {
		ob_start();
		try {
			bunny_net_offload_gelform()->admin->ajax_resize_compress_files();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$output = ob_get_clean();
		}

		return json_decode( $output, true );
	}

	public function test_queues_only_images_with_a_local_file_and_reports_the_rest() {
		$local    = $this->create_image( 'resize-local.jpg', true );
		$unsynced = $this->create_image( 'resize-unsynced.jpg', true, false );
		$this->create_image( 'resize-cdn-1.jpg', false );
		$this->create_image( 'resize-cdn-2.jpg', false );

		// Creating the attachments queued them already; start clean so only the click counts.
		delete_option( 'bnog_upload_queue' );
		wp_clear_scheduled_hook( 'bnog_process_queue' );

		$response = $this->click_resize();

		$this->assertTrue( $response['success'] );
		$this->assertEqualsCanonicalizing( array( $local, $unsynced ), get_option( 'bnog_upload_queue' ) );
		$this->assertNotFalse( wp_next_scheduled( 'bnog_process_queue' ) );
		$this->assertSame( 2, get_option( 'bnog_sync_status' )['total'] );
		$this->assertSame( 2, $response['data']['total'] );
		$this->assertSame( 2, $response['data']['skipped'] );
		$this->assertStringContainsString( 'Processing 2 images.', $response['data']['message'] );
		$this->assertStringContainsString( '2 images were skipped because they have no local copy.', $response['data']['message'] );
	}

	public function test_message_uses_singular_forms() {
		$this->create_image( 'resize-local.jpg', true );
		$this->create_image( 'resize-cdn.jpg', false );

		$message = $this->click_resize()['data']['message'];

		$this->assertStringContainsString( 'Processing 1 image.', $message );
		$this->assertStringContainsString( '1 image was skipped because it has no local copy.', $message );
	}

	public function test_message_does_not_mention_skipped_images_when_there_are_none() {
		$this->create_image( 'resize-local.jpg', true );

		$response = $this->click_resize();

		$this->assertSame( 0, $response['data']['skipped'] );
		$this->assertStringNotContainsString( 'skipped', $response['data']['message'] );
	}

	public function test_does_not_start_a_run_when_no_image_has_a_local_file() {
		$this->create_image( 'resize-cdn-1.jpg', false );
		$this->create_image( 'resize-cdn-2.jpg', false );
		wp_clear_scheduled_hook( 'bnog_process_queue' );

		$response = $this->click_resize();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 0, $response['data']['total'] );
		$this->assertSame( 2, $response['data']['skipped'] );
		$this->assertStringContainsString( 'nothing to process', $response['data']['message'] );
		$this->assertEmpty( get_option( 'bnog_upload_queue' ) );
		$this->assertEmpty( get_option( 'bnog_sync_status' ) );
		$this->assertFalse( wp_next_scheduled( 'bnog_process_queue' ) );
	}

	/**
	 * Finding local files must not run one postmeta query per attachment.
	 */
	public function test_attachment_meta_is_loaded_in_bulk() {
		global $wpdb;

		for ( $i = 0; $i < 20; $i++ ) {
			$this->create_image( "resize-cdn-$i.jpg", false );
		}
		wp_cache_flush();

		$meta_queries = 0;
		$count        = function ( $query ) use ( &$meta_queries, $wpdb ) {
			if ( preg_match( "/^\s*SELECT .*FROM {$wpdb->postmeta}/s", $query ) ) {
				++$meta_queries;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$response = $this->click_resize();
		remove_filter( 'query', $count );

		$this->assertSame( 20, $response['data']['skipped'] );
		$this->assertSame( 1, $meta_queries );
	}

	public function test_sync_does_not_mark_a_synced_cdn_only_image_as_skipped() {
		$attachment_id = $this->create_image( 'resize-cdn.jpg', false );

		$this->assertSame( 'skipped', bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id, true ) );

		$this->assertFalse( metadata_exists( 'post', $attachment_id, '_bnog_sync_skipped' ) );
		$this->assertSame( '1', get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertSame( self::CDN . 'resize-cdn.jpg', get_post_meta( $attachment_id, '_bnog_cdn_url', true ) );
		$this->assertEmpty( $this->http_requests );
	}

	/**
	 * v1.0.15: a missing file that was never synced must not wait in the queue forever.
	 */
	public function test_sync_still_marks_a_never_synced_missing_file_as_skipped() {
		$attachment_id = $this->create_image( 'resize-gone.jpg', false, false );

		$this->assertSame( 'skipped', bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id ) );

		$this->assertSame( '1', get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertSame( 'file_not_found', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
	}
}

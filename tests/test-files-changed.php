<?php
/**
 * Tests for attachments whose files change after they were synced (#46), and for local
 * copies of sizes that visitors got while their upload failed (#47).
 *
 * Regression (#46): _bnog_synced stayed set until an upload was tried, so Delete Local
 * Files, which finds the previous version at the same CDN URL, could delete new files
 * that were never uploaded.
 *
 * Regression (#47): with keep_local_files off, the retry of a failed size deleted the
 * local copy that pages cached in the meantime linked to.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Files_Changed extends BNOG_Unit_Test_Case {

	const LOCAL   = 'http://example.org/wp-content/uploads/2026/12/';
	const CDN     = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';
	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';

	const MAIN  = 'changed-photo.jpg';
	const THUMB = 'changed-photo-150x150.jpg';
	const EXTRA = 'changed-photo-100x75.jpg'; // A size added by another plugin.

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/' . self::MAIN ); // 640x480.

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/changed-*' ) );
		$_REQUEST = array();
		parent::tear_down();
	}

	private function handler() {
		return bunny_net_offload_gelform()->media_handler;
	}

	/**
	 * Create an attachment with its sizes and sync it.
	 *
	 * @return int Attachment ID.
	 */
	private function create_synced_attachment() {
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );

		remove_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10 );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		add_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10, 3 );

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );

		update_option( BNOG_Media_Handler::QUEUE_OPTION, array() );
		wp_clear_scheduled_hook( 'bnog_finish_browser_upload', array( $attachment_id ) );
		$this->http_requests = array();

		return $attachment_id;
	}

	private function is_synced( $attachment_id ) {
		wp_cache_delete( $attachment_id, 'post_meta' );

		return (bool) get_post_meta( $attachment_id, '_bnog_synced', true );
	}

	/**
	 * Add a size as plugins do that make their own crops.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function add_extra_size( $attachment_id ) {
		$editor = wp_get_image_editor( $this->dir . '/' . self::MAIN );
		$editor->resize( 100, 75, true );
		$editor->save( $this->dir . '/' . self::EXTRA );

		$metadata                   = wp_get_attachment_metadata( $attachment_id, true );
		$metadata['sizes']['extra'] = array(
			'file'      => self::EXTRA,
			'width'     => 100,
			'height'    => 75,
			'mime-type' => 'image/jpeg',
		);
		wp_update_attachment_metadata( $attachment_id, $metadata );
	}

	/**
	 * Assert that an attachment waits to be synced again, and is not deleted locally meanwhile.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function assert_waits_for_sync( $attachment_id ) {
		$this->assertFalse( $this->is_synced( $attachment_id ) );
		$this->assertContains( $attachment_id, get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( 'bnog_finish_browser_upload', array( $attachment_id ) ) );
		$this->assertGreaterThan( time(), (int) get_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, true ) );

		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertFileExists( get_attached_file( $attachment_id ) );
	}

	/**
	 * Run the event that syncs it once WordPress is done with the files.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function run_scheduled_sync( $attachment_id ) {
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );
		do_action( 'bnog_finish_browser_upload', $attachment_id );
	}

	public function test_size_added_by_another_plugin_is_synced_before_local_files_are_deleted() {
		$attachment_id = $this->create_synced_attachment();

		$this->add_extra_size( $attachment_id );

		$this->assert_waits_for_sync( $attachment_id );
		$this->assertFileExists( $this->dir . '/' . self::EXTRA );

		$this->run_scheduled_sync( $attachment_id );

		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertContains( self::STORAGE . self::EXTRA, $this->requested_urls( 'PUT' ) );
		$this->assertSame( self::CDN . self::EXTRA, get_post_meta( $attachment_id, '_bnog_cdn_url_extra', true ) );
	}

	/**
	 * Regenerating writes the sizes at the same names: the CDN has the previous version.
	 */
	public function test_regenerating_sizes_unsyncs_before_files_are_written() {
		$attachment_id = $this->create_synced_attachment();
		$synced_while_writing = array();
		add_filter(
			'image_make_intermediate_size',
			function ( $file ) use ( $attachment_id, &$synced_while_writing ) {
				$synced_while_writing[] = $this->is_synced( $attachment_id );
				return $file;
			}
		);

		// Here the new sizes fail to upload.
		$this->http_response_code = 403;
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );

		$this->assertNotEmpty( $synced_while_writing );
		$this->assertNotContains( true, $synced_while_writing );
		$this->assert_waits_for_sync( $attachment_id );
	}

	/**
	 * When the sizes upload fine, the metadata WordPress saves afterwards changes nothing.
	 */
	public function test_regenerated_sizes_that_were_uploaded_stay_synced() {
		$attachment_id = $this->create_synced_attachment();

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );

		$this->assertContains( self::STORAGE . self::THUMB, $this->requested_urls( 'PUT' ) );
		$this->assertTrue( $this->is_synced( $attachment_id ) );
	}

	public function test_edited_image_is_unsynced_before_it_is_saved() {
		$attachment_id = $this->create_synced_attachment();
		$synced_while_saving = null;
		add_filter(
			'wp_save_image_editor_file',
			function ( $override ) use ( $attachment_id, &$synced_while_saving ) {
				$synced_while_saving = $this->is_synced( $attachment_id );
				return $override;
			},
			100
		);

		$_REQUEST = array(
			'do'      => 'save',
			'history' => '[{"r":90}]',
			'target'  => 'all',
			'context' => '',
		);
		$result = wp_save_image( $attachment_id );

		$this->assertTrue( empty( $result->error ), isset( $result->error ) ? $result->error : '' );
		$this->assertFalse( $synced_while_saving );
		$this->assertNotSame( self::MAIN, wp_basename( get_attached_file( $attachment_id ) ) );
		$this->assert_waits_for_sync( $attachment_id );

		$this->run_scheduled_sync( $attachment_id );

		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertContains( self::STORAGE . wp_basename( get_attached_file( $attachment_id ) ), $this->requested_urls( 'PUT' ) );
	}

	public function test_replaced_main_file_unsyncs() {
		$attachment_id = $this->create_synced_attachment();
		copy( $this->dir . '/' . self::MAIN, $this->dir . '/changed-other.jpg' );

		update_attached_file( $attachment_id, $this->dir . '/changed-other.jpg' );

		$this->assert_waits_for_sync( $attachment_id );
	}

	/**
	 * Another plugin optimizes the file in place and records its new size.
	 */
	public function test_file_with_other_size_in_metadata_unsyncs() {
		$attachment_id = $this->create_synced_attachment();
		$metadata      = wp_get_attachment_metadata( $attachment_id, true );

		$metadata['sizes']['thumbnail']['filesize'] = $metadata['sizes']['thumbnail']['filesize'] - 100;
		wp_update_attachment_metadata( $attachment_id, $metadata );

		$this->assert_waits_for_sync( $attachment_id );
	}

	/**
	 * Saving metadata without other files (e.g. after editing the caption) is not a change.
	 */
	public function test_metadata_with_the_same_files_leaves_attachment_synced() {
		$attachment_id = $this->create_synced_attachment();
		$metadata      = wp_get_attachment_metadata( $attachment_id, true );

		$metadata['image_meta']['caption'] = 'Changed';
		unset( $metadata['sizes']['medium'] );
		wp_update_attachment_metadata( $attachment_id, $metadata );
		update_attached_file( $attachment_id, get_attached_file( $attachment_id ) );

		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	/**
	 * Files that change while a sync uploads them: the sync uploaded the previous version.
	 */
	public function test_sync_does_not_finish_if_files_change_during_it() {
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		remove_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10 );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		add_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10, 3 );

		// Another request changes them while the thumbnail is uploaded.
		$this->http_response_code = function ( $url, $args ) use ( $attachment_id ) {
			if ( 'PUT' === $args['method'] && self::STORAGE . self::THUMB === $url ) {
				update_post_meta( $attachment_id, BNOG_Media_Handler::FILES_VERSION_META, 'other request' );
			}
			return 200;
		};

		$result = $this->handler()->sync_attachment( $attachment_id );

		$this->assertWPError( $result );
		$this->assertContains( 'bnog_files_changed', $result->get_error_codes() );
		$this->assertFalse( $this->is_synced( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . self::MAIN );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );

		// The same in the path that uploads new sizes.
		$this->http_response_code = function ( $url, $args ) use ( $attachment_id ) {
			if ( 'PUT' === $args['method'] && self::STORAGE . self::THUMB === $url ) {
				update_post_meta( $attachment_id, BNOG_Media_Handler::FILES_VERSION_META, 'yet another request' );
			}
			return 200;
		};

		$this->handler()->process_thumbnails( wp_get_attachment_metadata( $attachment_id ), $attachment_id );

		$this->assertFalse( $this->is_synced( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . self::MAIN );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
	}

	/**
	 * Converting a PNG during Resize & re-sync changes the files too, but uploads them.
	 */
	public function test_changes_made_by_the_sync_itself_leave_it_synced() {
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		imagepng( imagecreatetruecolor( 640, 480 ), $this->dir . '/changed-png.png' );
		$attachment_id = self::factory()->attachment->create_object( '2026/12/changed-png.png', 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array() );

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id, true ) );

		$this->assertSame( 'changed-png.jpg', wp_basename( get_attached_file( $attachment_id ) ) );
		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
	}

	public function data_keep_local_files() {
		return array(
			'offload only'     => array( false ),
			'keep local files' => array( true ),
		);
	}

	/**
	 * Pages cached while a size failed link to its local copy, which must keep working.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_local_copy_of_failed_size_stays_after_retry( $keep_local_files ) {
		$this->configure_plugin( array( 'keep_local_files' => $keep_local_files ) );
		set_transient( 'bnog_cdn_available', 1 );
		bunny_net_offload_gelform()->url_rewriter->setup_filters();
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->http_response_code = function ( $url ) {
			return self::STORAGE . self::THUMB === $url ? 403 : 200;
		};

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );

		// A page cached now has the local URL.
		$this->assertSame( self::LOCAL . self::THUMB, wp_get_attachment_image_url( $attachment_id, 'thumbnail' ) );

		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		bunny_net_offload_gelform()->url_rewriter->clear_failed_files_cache();

		$this->assertSame( self::CDN . self::THUMB, wp_get_attachment_image_url( $attachment_id, 'thumbnail' ) );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertSame( array( '2026/12/' . self::THUMB ), get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META ) );
		if ( ! $keep_local_files ) {
			$this->assertFileDoesNotExist( $this->dir . '/' . self::MAIN );
		}

		// Neither a later upload of the same files nor Delete Local Files removes it.
		$this->handler()->process_thumbnails( wp_get_attachment_metadata( $attachment_id ), $attachment_id );
		$this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertFileDoesNotExist( $this->dir . '/' . self::MAIN );
		$this->assertSame( array( '2026/12/' . self::THUMB ), get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META ) );
	}

	/**
	 * Sizes that never failed are deleted as before.
	 */
	public function test_sizes_that_never_failed_are_not_kept() {
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );

		$this->assertSame( array(), glob( $this->dir . '/changed-*' ) );
		$this->assertSame( array(), get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META ) );
	}
}

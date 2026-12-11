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

		// Cron jobs count their time from the start of the request.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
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
		delete_option( BNOG_Media_Handler::STATUS_OPTION );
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
		$this->assertTrue( get_option( BNOG_Media_Handler::STATUS_OPTION )['running'] );
		$this->assertFalse( wp_next_scheduled( 'bnog_finish_browser_upload', array( $attachment_id ) ) );
		$this->assertGreaterThan( time(), (int) get_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, true ) );

		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		$this->assertFileExists( get_attached_file( $attachment_id ) );
	}

	/**
	 * Run the queue job once WordPress is done with the files.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function run_queue( $attachment_id ) {
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$this->handler()->process_queue();
	}

	public function test_size_added_by_another_plugin_is_synced_before_local_files_are_deleted() {
		$attachment_id = $this->create_synced_attachment();

		$this->add_extra_size( $attachment_id );

		$this->assert_waits_for_sync( $attachment_id );
		$this->assertFileExists( $this->dir . '/' . self::EXTRA );

		$this->run_queue( $attachment_id );

		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertContains( self::STORAGE . self::EXTRA, $this->requested_urls( 'PUT' ) );
		$this->assertSame( self::CDN . self::EXTRA, get_post_meta( $attachment_id, '_bnog_cdn_url_extra', true ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertFalse( get_option( BNOG_Media_Handler::STATUS_OPTION )['running'] );
	}

	/**
	 * Changes during a sync join it instead of starting another one.
	 */
	public function test_change_during_a_running_sync_joins_it() {
		$attachment_id = $this->create_synced_attachment();
		$status        = array(
			'running' => true,
			'total'   => 5,
			'errors'  => 2,
			'sync_id' => 'running sync',
		);
		update_option( BNOG_Media_Handler::STATUS_OPTION, $status );
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( 999 ) );

		$this->add_extra_size( $attachment_id );
		update_attached_file( $attachment_id, $this->dir . '/' . self::EXTRA ); // A second change.

		$this->assertSame( array( 999, $attachment_id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertEquals( array_merge( $status, array( 'total' => 6 ) ), get_option( BNOG_Media_Handler::STATUS_OPTION ) );
	}

	/**
	 * Bunny is probably down: the attachment waits for the next Start Sync.
	 */
	public function test_change_does_not_resume_a_paused_sync() {
		$attachment_id = $this->create_synced_attachment();
		$status        = array(
			'running'       => false,
			'errors'        => BNOG_Media_Handler::MAX_ERRORS,
			'paused_reason' => 'Too many errors.',
		);
		update_option( BNOG_Media_Handler::STATUS_OPTION, $status );

		$this->add_extra_size( $attachment_id );

		$this->assertSame( array( $attachment_id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertSame( $status, get_option( BNOG_Media_Handler::STATUS_OPTION ) );
	}

	/**
	 * Start Sync finds unsynced attachments of synced types. A changed file of a type no
	 * longer synced (sync_all_files was on) must not be dropped from the queue.
	 */
	public function test_start_sync_keeps_changed_attachments_in_the_queue() {
		$attachment_id = $this->create_synced_attachment();
		update_option( BNOG_Media_Handler::STATUS_OPTION, array( 'running' => false, 'paused_reason' => 'Too many errors.' ) );
		copy( $this->dir . '/' . self::MAIN, $this->dir . '/changed-doc.pdf' );
		$pdf_id = self::factory()->attachment->create_object( '2026/12/changed-doc.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		update_post_meta( $pdf_id, '_bnog_synced', true );
		update_post_meta( $pdf_id, '_bnog_cdn_url', self::CDN . 'changed-doc.pdf' );

		copy( $this->dir . '/' . self::MAIN, $this->dir . '/changed-doc-2.pdf' );
		update_attached_file( $pdf_id, $this->dir . '/changed-doc-2.pdf' );
		delete_post_meta( $attachment_id, '_bnog_synced' ); // Found by the query.

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nonce'] = wp_create_nonce( 'bnog_admin_nonce' );
		$die            = function () {
			return function () {
				throw new WPDieException( 'done' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die );
		ob_start();
		try {
			$this->handler()->ajax_sync_media();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die );
			unset( $_POST['nonce'] );
		}

		$this->assertEqualsCanonicalizing( array( $pdf_id, $attachment_id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertSame( 2, get_option( BNOG_Media_Handler::STATUS_OPTION )['total'] );
	}

	/**
	 * Regenerating writes the sizes at the same names: the CDN has the previous version.
	 */
	public function test_regenerating_sizes_unsyncs_before_files_are_written() {
		$attachment_id = $this->create_synced_attachment();
		$synced_while_writing = array();
		add_filter(
			'intermediate_image_sizes_advanced',
			function ( $sizes ) use ( $attachment_id, &$synced_while_writing ) {
				$synced_while_writing[] = $this->is_synced( $attachment_id );
				return $sizes;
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

		// Nothing is left for the queue: no second upload.
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->http_requests = array();
		$this->run_queue( $attachment_id );
		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
	}

	/**
	 * A failed upload of new sizes leaves them to the queue, also where the metadata is
	 * first saved after the upload (PDF previews).
	 */
	public function test_new_sizes_that_failed_to_upload_are_queued() {
		$attachment_id = $this->create_synced_attachment();
		$editor        = wp_get_image_editor( $this->dir . '/' . self::MAIN );
		$editor->resize( 100, 75, true );
		$editor->save( $this->dir . '/' . self::EXTRA );
		$metadata                   = wp_get_attachment_metadata( $attachment_id, true );
		$metadata['sizes']['extra'] = array( 'file' => self::EXTRA );
		$this->http_response_code   = function ( $url ) {
			return self::STORAGE . self::EXTRA === $url ? 403 : 200;
		};

		wp_update_attachment_metadata( $attachment_id, apply_filters( 'wp_generate_attachment_metadata', $metadata, $attachment_id, 'create' ) );

		$this->assert_waits_for_sync( $attachment_id );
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

		$this->run_queue( $attachment_id );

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

	public function data_upload_paths() {
		return array(
			'sync'             => array( 'sync' ),
			'new sizes'        => array( 'generate' ),
		);
	}

	/**
	 * A change between the last check and marking the attachment synced.
	 *
	 * @dataProvider data_upload_paths
	 *
	 * @param string $how What uploads the files.
	 */
	public function test_change_while_marking_synced_is_not_lost( $how ) {
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		remove_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10 );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		add_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10, 3 );

		// Another request changes the files just as the flag is written.
		$change = function ( $meta_id, $object_id, $meta_key ) use ( $attachment_id ) {
			if ( $object_id === $attachment_id && '_bnog_synced' === $meta_key ) {
				update_post_meta( $attachment_id, BNOG_Media_Handler::FILES_VERSION_META, wp_generate_uuid4() );
			}
		};
		add_action( 'added_post_meta', $change, 10, 3 );
		add_action( 'updated_post_meta', $change, 10, 3 );

		if ( 'sync' === $how ) {
			$result = $this->handler()->sync_attachment( $attachment_id );
			$this->assertWPError( $result );
			$this->assertContains( BNOG_Media_Handler::FILES_CHANGED, $result->get_error_codes() );
		} else {
			$this->handler()->process_thumbnails( wp_get_attachment_metadata( $attachment_id ), $attachment_id );
		}

		remove_action( 'added_post_meta', $change, 10 );
		remove_action( 'updated_post_meta', $change, 10 );

		$this->assertFalse( $this->is_synced( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . self::MAIN );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
	}

	/**
	 * The queue syncs it again later, without counting a failed attempt.
	 */
	public function test_queue_does_not_count_changed_files_as_a_failure() {
		$attachment_id = $this->create_synced_attachment();
		$this->add_extra_size( $attachment_id );
		$this->http_response_code = function ( $url, $args ) use ( $attachment_id ) {
			if ( 'PUT' === $args['method'] && self::STORAGE . self::EXTRA === $url ) {
				update_post_meta( $attachment_id, BNOG_Media_Handler::FILES_VERSION_META, 'other request' );
			}
			return 200;
		};

		$this->run_queue( $attachment_id );

		$status = get_option( BNOG_Media_Handler::STATUS_OPTION );
		$this->assertTrue( $status['running'] );
		$this->assertArrayNotHasKey( 'attempts', $status );
		$this->assertArrayNotHasKey( 'in_flight', $status );
		$this->assertSame( 0, $status['errors'] );
		$this->assertSame( array( $attachment_id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );

		$this->http_response_code = 200;
		$this->run_queue( $attachment_id );

		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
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
	 * Create an attachment whose thumbnail fails to upload with its other files.
	 *
	 * @return int Attachment ID.
	 */
	private function create_attachment_with_failed_thumbnail() {
		$attachment_id            = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->http_response_code = function ( $url ) {
			return self::STORAGE . self::THUMB === $url ? 403 : 200;
		};

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		$this->http_response_code = 200;

		return $attachment_id;
	}

	/**
	 * Names of the files kept for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	private function kept_files( $attachment_id ) {
		return array_column( get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META ), 'file' );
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
		$attachment_id = $this->create_attachment_with_failed_thumbnail();

		// A page cached now has the local URL.
		$this->assertSame( self::LOCAL . self::THUMB, wp_get_attachment_image_url( $attachment_id, 'thumbnail' ) );

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		bunny_net_offload_gelform()->url_rewriter->clear_failed_files_cache();

		$this->assertSame( self::CDN . self::THUMB, wp_get_attachment_image_url( $attachment_id, 'thumbnail' ) );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertSame( array( '2026/12/' . self::THUMB ), $this->kept_files( $attachment_id ) );
		$row = get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META, true );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, $row['until'], 5 );
		$this->assertNotFalse( wp_next_scheduled( 'bnog_expire_kept_files' ) );
		$this->assertSame( 1, $this->handler()->get_kept_file_count() );

		if ( $keep_local_files ) {
			// Delete Local Files deletes the others.
			$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );
		} else {
			// A later upload of the same files.
			$this->handler()->process_thumbnails( wp_get_attachment_metadata( $attachment_id ), $attachment_id );
			$this->assertContains( self::STORAGE . self::THUMB, $this->requested_urls( 'PUT' ) );
		}

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertFileDoesNotExist( $this->dir . '/' . self::MAIN );
		$this->assertSame( array( '2026/12/' . self::THUMB ), $this->kept_files( $attachment_id ) );
	}

	/**
	 * A translation sharing the files deletes them too, on its own sync and with Delete Local Files.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_attachment_sharing_the_files_keeps_them_too( $keep_local_files ) {
		$this->configure_plugin( array( 'keep_local_files' => $keep_local_files ) );
		$attachment_id = $this->create_attachment_with_failed_thumbnail();
		$translation   = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $translation, wp_get_attachment_metadata( $attachment_id, true ) );
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array() );

		// Without local files, this also syncs the translation, see sync_attachments_sharing_deleted_file().
		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		if ( $keep_local_files ) {
			$this->assertTrue( $this->handler()->sync_attachment( $translation ) );
			$this->invoke_private( $this->handler(), 'delete_local_attachment_files', $translation );
		} else {
			$this->assertTrue( $this->is_synced( $translation ) );
		}

		$this->assertFileDoesNotExist( $this->dir . '/' . self::MAIN );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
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

	/**
	 * Create an attachment synced with keep_local_files off whose thumbnail is kept.
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 * @return int Attachment ID.
	 */
	private function create_attachment_with_kept_thumbnail( $keep_local_files = false ) {
		$this->configure_plugin( array( 'keep_local_files' => $keep_local_files ) );
		$attachment_id = $this->create_attachment_with_failed_thumbnail();
		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assertSame( array( '2026/12/' . self::THUMB ), $this->kept_files( $attachment_id ) );
		$this->http_requests = array();

		return $attachment_id;
	}

	/**
	 * Let the time of an attachment's kept files run out.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function expire( $attachment_id ) {
		$row = get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META, true );
		$this->assertTrue( (bool) update_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META, array_merge( $row, array( 'until' => time() - 1 ) ), $row ) );
	}

	public function test_kept_file_stays_until_its_time_is_up() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
		$this->assertNotFalse( wp_next_scheduled( 'bnog_expire_kept_files' ) );

		$this->expire( $attachment_id );
		do_action( 'bnog_expire_kept_files' );

		$this->assertFileDoesNotExist( $this->dir . '/' . self::THUMB );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
		$this->assertContains( self::CDN . self::THUMB, $this->requested_urls( 'HEAD' ) );
		$this->assertFalse( wp_next_scheduled( 'bnog_expire_kept_files' ) );
	}

	public function test_lifetime_can_be_filtered() {
		add_filter(
			'bnog_kept_file_lifetime',
			function () {
				return DAY_IN_SECONDS;
			}
		);
		$attachment_id = $this->create_attachment_with_kept_thumbnail();

		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, get_post_meta( $attachment_id, BNOG_Media_Handler::KEPT_FILE_META, true )['until'], 5 );
	}

	/**
	 * With keep_local_files on, the file stays like all others.
	 */
	public function test_expired_file_stays_with_keep_local_files() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail( true );
		$this->expire( $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
	}

	/**
	 * A size dropped from the metadata, e.g. by regenerating thumbnails at other dimensions.
	 */
	public function test_file_no_longer_a_size_is_not_kept() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$metadata      = wp_get_attachment_metadata( $attachment_id, true );
		unset( $metadata['sizes']['thumbnail'] );
		update_post_meta( $attachment_id, '_wp_attachment_metadata', $metadata );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileDoesNotExist( $this->dir . '/' . self::THUMB );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
	}

	public function data_reasons_to_wait() {
		return array(
			'attachment waits for a sync' => array( 'unsynced' ),
			'not on the CDN'              => array( 'missing' ),
		);
	}

	/**
	 * @dataProvider data_reasons_to_wait
	 *
	 * @param string $reason What prevents the deletion.
	 */
	public function test_expired_file_waits_while_it_may_be_needed( $reason ) {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$this->expire( $attachment_id );
		if ( 'unsynced' === $reason ) {
			delete_post_meta( $attachment_id, '_bnog_synced' );
		} else {
			$this->http_response_code = 404;
		}

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
	}

	/**
	 * Another attachment, not a translation, lists the file.
	 */
	public function test_expired_file_used_by_another_attachment_stays() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		copy( $this->dir . '/' . self::THUMB, $this->dir . '/changed-other.jpg' );
		$other = self::factory()->attachment->create_object( '2026/12/changed-other.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $other, '_wp_attachment_metadata', array( 'file' => '2026/12/changed-other.jpg', 'sizes' => array( 'thumbnail' => array( 'file' => self::THUMB ) ) ) );
		$this->expire( $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
	}

	/**
	 * Under 1.0.27, every new upload stayed in the queue after it was synced. The first
	 * change must not sync those again, or keep IDs of deleted attachments.
	 */
	public function test_leftover_queue_is_not_synced_again_on_first_change() {
		$old           = $this->create_synced_attachment();
		$attachment_id = $this->create_synced_attachment();
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $old, 123456 ) );

		$this->add_extra_size( $attachment_id );

		$this->assertSame( array( $attachment_id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertSame( 1, get_option( BNOG_Media_Handler::STATUS_OPTION )['total'] );
		$this->assertSame( '', get_post_meta( 123456, '_bnog_synced', true ) );
	}

	/**
	 * A synced attachment that is still queued, in whatever way, isn't uploaded again.
	 */
	public function test_queue_skips_synced_attachment() {
		$attachment_id = $this->create_synced_attachment();
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $attachment_id ) );
		update_option( BNOG_Media_Handler::STATUS_OPTION, array( 'running' => true ) );

		$this->run_queue( $attachment_id );

		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
		$this->assertSame( array(), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertFalse( get_option( BNOG_Media_Handler::STATUS_OPTION )['running'] );
	}

	/**
	 * Resize and Compress Files syncs synced attachments again on purpose.
	 */
	public function test_resize_and_compress_still_syncs_synced_attachment() {
		$attachment_id = $this->create_synced_attachment();
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $attachment_id ) );
		update_option(
			BNOG_Media_Handler::STATUS_OPTION,
			array(
				'running'            => true,
				'resize_before_sync' => true,
			)
		);

		$this->run_queue( $attachment_id );

		$this->assertContains( self::STORAGE . self::MAIN, $this->requested_urls( 'PUT' ) );
	}

	/**
	 * Scaling a huge image can take over a minute. With local files off, a sync in the
	 * meantime would delete files WordPress is still working with.
	 */
	public function test_regenerating_waits_longer_than_a_minute() {
		$attachment_id = $this->create_synced_attachment();
		$this->configure_plugin( array( 'keep_local_files' => false ) );

		apply_filters( 'big_image_size_threshold', 2560, array( 640, 480 ), get_attached_file( $attachment_id ), $attachment_id );

		$wait_until = (int) get_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, true );
		$this->assertEqualsWithDelta( time() + BNOG_Media_Handler::NEW_IMAGE_WAIT, $wait_until, 5 );

		// Two minutes later, WordPress is still writing the sizes.
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, $wait_until - 2 * MINUTE_IN_SECONDS );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$this->handler()->process_queue();

		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
		$this->assertFileExists( get_attached_file( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
	}

	/**
	 * The Status tab keeps showing what the last sync gave up on.
	 */
	public function test_automatic_sync_keeps_files_given_up_on() {
		$attachment_id = $this->create_synced_attachment();
		update_option(
			BNOG_Media_Handler::STATUS_OPTION,
			array(
				'running' => false,
				'gave_up' => 3,
			)
		);

		$this->add_extra_size( $attachment_id );

		$status = get_option( BNOG_Media_Handler::STATUS_OPTION );
		$this->assertTrue( $status['running'] );
		$this->assertSame( 3, $status['gave_up'] );
	}

	/**
	 * Add a translation that shares an attachment's files and is synced.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int Translation's attachment ID.
	 */
	private function add_translation( $attachment_id ) {
		$translation = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $translation, '_wp_attachment_metadata', wp_get_attachment_metadata( $attachment_id, true ) );
		update_post_meta( $translation, '_bnog_synced', true );
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array() );

		return $translation;
	}

	public function data_changes_during_cdn_check() {
		return array(
			'upload of the size failed'  => array( 'failed', false ),
			'files changed'              => array( 'version', false ),
			'unsynced'                   => array( 'unsynced', false ),
			'translation failed to upload it' => array( 'failed', true ),
			'translation changed'        => array( 'version', true ),
		);
	}

	/**
	 * Checking the CDN takes a while. Anything that happens meanwhile can make the file needed again.
	 *
	 * @dataProvider data_changes_during_cdn_check
	 *
	 * @param string $change         What changes.
	 * @param bool   $in_translation Whether it happens to a translation sharing the files.
	 */
	public function test_expiry_keeps_file_that_is_needed_again_during_the_cdn_check( $change, $in_translation ) {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$translation   = $this->add_translation( $attachment_id );
		$this->expire( $attachment_id );
		$changed = $in_translation ? $translation : $attachment_id;

		$this->http_response_code = function ( $url, $args ) use ( $change, $changed ) {
			if ( 'HEAD' === $args['method'] ) {
				if ( 'failed' === $change ) {
					add_post_meta( $changed, BNOG_Media_Handler::FAILED_FILE_META, '2026/12/' . self::THUMB );
				} elseif ( 'version' === $change ) {
					update_post_meta( $changed, BNOG_Media_Handler::FILES_VERSION_META, 'other request' );
				} else {
					delete_post_meta( $changed, '_bnog_synced' );
				}
			}
			return 200;
		};

		do_action( 'bnog_expire_kept_files' );

		$this->assertNotEmpty( $this->requested_urls( 'HEAD' ) );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
	}

	/**
	 * "Restore image" after editing needs the file.
	 */
	public function test_expired_file_in_backup_sizes_stays() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', array( 'thumbnail-orig' => array( 'file' => self::THUMB ) ) );
		$this->expire( $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
	}

	public function test_expired_file_waits_for_unsynced_translation() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$translation   = $this->add_translation( $attachment_id );
		delete_post_meta( $translation, '_bnog_synced' );
		$this->expire( $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
	}

	public function test_expired_file_is_deleted_when_translation_is_synced() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$this->add_translation( $attachment_id );
		$this->expire( $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileDoesNotExist( $this->dir . '/' . self::THUMB );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
	}

	public function test_expired_file_waits_while_translation_keeps_it() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$translation   = $this->add_translation( $attachment_id );
		add_post_meta(
			$translation,
			BNOG_Media_Handler::KEPT_FILE_META,
			array(
				'file'  => '2026/12/' . self::THUMB,
				'until' => time() + DAY_IN_SECONDS,
			)
		);
		$this->expire( $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
	}

	/**
	 * A run that ran out of time goes on where it stopped, then starts over.
	 */
	public function test_expiry_goes_on_where_the_last_run_stopped() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$this->expire( $attachment_id );
		update_option( 'bnog_kept_files_cursor', $attachment_id );

		do_action( 'bnog_expire_kept_files' );

		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
		$this->assertFalse( get_option( 'bnog_kept_files_cursor' ) );

		do_action( 'bnog_expire_kept_files' );

		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
	}

	/**
	 * A cron request that a sync used up must not put the expiry off until the next day.
	 */
	public function test_expiry_without_time_left_goes_on_soon() {
		$attachment_id = $this->create_attachment_with_kept_thumbnail();
		$this->expire( $attachment_id );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 60;

		do_action( 'bnog_expire_kept_files' );

		$this->assertCount( 1, $this->kept_files( $attachment_id ) );
		$this->assertEqualsWithDelta( time() + 5 * MINUTE_IN_SECONDS, wp_next_scheduled( 'bnog_expire_kept_files' ), 5 );
	}

	/**
	 * Check Files must not run alongside a sync. The attachment is queued for the next one.
	 */
	public function test_change_during_check_files_does_not_start_a_sync() {
		$attachment_id = $this->create_synced_attachment();
		update_option( BNOG_Repair::STATUS_OPTION, array( 'running' => true ) );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, BNOG_Repair::CRON_HOOK );
		$this->assertTrue( bunny_net_offload_gelform()->repair->is_running() );

		$this->add_extra_size( $attachment_id );

		$this->assertFalse( $this->is_synced( $attachment_id ) );
		$this->assertSame( array( $attachment_id ), get_option( BNOG_Media_Handler::QUEUE_OPTION ) );
		$this->assertFalse( get_option( BNOG_Media_Handler::STATUS_OPTION ) );
		wp_clear_scheduled_hook( BNOG_Repair::CRON_HOOK );
	}

	/**
	 * Check Files records files it found missing on the CDN as failed. Once a sync
	 * uploads them, their local copies are kept like those of any failed size.
	 */
	public function test_files_requeued_by_check_files_are_kept_after_upload() {
		$attachment_id = $this->create_synced_attachment();
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		$this->invoke_private( bunny_net_offload_gelform()->repair, 'requeue', $attachment_id, array( $this->dir . '/' . self::THUMB ) );
		$this->assertFalse( $this->is_synced( $attachment_id ) );

		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $attachment_id ) );
		update_option( BNOG_Media_Handler::STATUS_OPTION, array( 'running' => true ) );
		$this->run_queue( $attachment_id );

		$this->assertTrue( $this->is_synced( $attachment_id ) );
		$this->assertSame( array(), get_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META ) );
		$this->assertSame( array( '2026/12/' . self::THUMB ), $this->kept_files( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertFileDoesNotExist( $this->dir . '/' . self::MAIN );
	}

	/**
	 * Make the replaced-file records of an attachment due.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function make_replaced_files_due( $attachment_id ) {
		foreach ( get_post_meta( $attachment_id, BNOG_Media_Handler::CONVERTED_PNG_META ) as $record ) {
			if ( isset( $record['delete_after'] ) ) {
				update_post_meta( $attachment_id, BNOG_Media_Handler::CONVERTED_PNG_META, array_merge( $record, array( 'delete_after' => time() - 1 ) ), $record );
			}
		}
	}

	/**
	 * A size that failed and was served locally, then converted to JPEG by Resize & re-sync.
	 * Cached pages link to the local PNG, so it stays as long as any kept file. Then the
	 * cleanup of replaced files deletes it, with its CDN copy.
	 */
	public function test_converted_size_served_locally_stays_until_it_is_no_longer_kept() {
		$this->configure_plugin(
			array(
				'keep_local_files'   => false,
				'convert_png_to_jpg' => true,
			)
		);
		$png   = 'changed-png-150x150.png';
		imagepng( imagecreatetruecolor( 640, 480 ), $this->dir . '/changed-png.png' );
		$attachment_id            = self::factory()->attachment->create_object( '2026/12/changed-png.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$this->http_response_code = function ( $url ) use ( $png ) {
			return self::STORAGE . $png === $url ? 403 : 200;
		};
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		$this->assertSame( array( '2026/12/' . $png ), get_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META ) );

		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id, true ) );

		$this->assertSame( 'changed-png.jpg', wp_basename( get_attached_file( $attachment_id ) ) );
		$this->assertFileExists( $this->dir . '/' . $png );
		$this->assertSame( array( '2026/12/' . $png ), $this->kept_files( $attachment_id ) );

		// Due, but still kept: both copies wait.
		$this->make_replaced_files_due( $attachment_id );
		$this->http_requests = array();
		$this->handler()->delete_replaced_files();
		$this->assertFileExists( $this->dir . '/' . $png );
		$this->assertSame( array(), $this->requested_urls( 'DELETE', $png ) );

		// The kept file's time is up. Its record decides, so the expiry leaves the file.
		$this->expire( $attachment_id );
		do_action( 'bnog_expire_kept_files' );
		$this->assertSame( array(), $this->kept_files( $attachment_id ) );
		$this->assertFileExists( $this->dir . '/' . $png );

		$this->make_replaced_files_due( $attachment_id );
		$this->handler()->delete_replaced_files();
		$this->assertFileDoesNotExist( $this->dir . '/' . $png );
		$this->assertSame( array( self::STORAGE . $png ), $this->requested_urls( 'DELETE', $png ) );
	}
}

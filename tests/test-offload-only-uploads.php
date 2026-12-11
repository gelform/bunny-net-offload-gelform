<?php
/**
 * Tests that with keep_local_files off, every file of a new upload reaches the CDN.
 *
 * Regressions: the main file was uploaded and deleted before the browser had sent the
 * sizes (WP 7.1+ block editor), sizes of AVIF images and PDFs were never uploaded, and
 * attachments sharing one file lost it when one of them was synced or deleted.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Offload_Only_Uploads extends BNOG_Unit_Test_Case {

	const CDN = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->configure( false );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
		add_filter( 'upload_dir', array( $this, 'use_test_folder' ) );
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/offload*' ) );
		$_SERVER['HTTP_HOST']      = WP_TESTS_DOMAIN;
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Upload to the folder of the test files, whatever today's date is.
	 *
	 * @param array $uploads Upload folder data.
	 * @return array
	 */
	public function use_test_folder( $uploads ) {
		$uploads['subdir'] = '/2026/12';
		$uploads['path']   = $uploads['basedir'] . '/2026/12';
		$uploads['url']    = $uploads['baseurl'] . '/2026/12';
		return $uploads;
	}

	/**
	 * Configure the plugin.
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 * @param bool $sync_all_files   Value of sync_all_files.
	 */
	private function configure( $keep_local_files, $sync_all_files = true ) {
		$this->configure_plugin(
			array(
				'keep_local_files' => $keep_local_files,
				'sync_all_files'   => $sync_all_files,
			)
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

	/**
	 * Names of the test files that exist locally.
	 *
	 * @return string[]
	 */
	private function local_files() {
		return array_map( 'basename', glob( $this->dir . '/offload*' ) );
	}

	/**
	 * Names of the files sent to or deleted from storage.
	 *
	 * @param string $method PUT or DELETE.
	 * @return string[]
	 */
	private function remote_files( $method = 'PUT' ) {
		return array_map( 'basename', $this->requested_urls( $method ) );
	}

	/**
	 * Create an attachment with a main file and one size.
	 *
	 * @param string $file      Main file name.
	 * @param string $thumb     Size file name.
	 * @param string $mime_type MIME type.
	 * @return int Attachment ID.
	 */
	private function create_attachment( $file = 'offload.jpg', $thumb = 'offload-150x150.jpg', $mime_type = 'image/jpeg' ) {
		file_put_contents( $this->dir . '/' . $file, 'main' );
		file_put_contents( $this->dir . '/' . $thumb, 'thumb' );

		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . $file, 0, array( 'post_mime_type' => $mime_type ) );
		wp_update_attachment_metadata( $attachment_id, $this->metadata( $file, $thumb ) );

		return $attachment_id;
	}

	/**
	 * Metadata with one size.
	 *
	 * @param string $file  Main file name.
	 * @param string $thumb Size file name.
	 * @return array
	 */
	private function metadata( $file = 'offload.jpg', $thumb = 'offload-150x150.jpg' ) {
		return array(
			'file'  => '2026/12/' . $file,
			'sizes' => array(
				'thumbnail' => array(
					'file'   => $thumb,
					'width'  => 150,
					'height' => 150,
				),
			),
		);
	}

	/**
	 * Send a REST request as the block editor does.
	 *
	 * @param string $path   Path after /wp/v2/media.
	 * @param array  $params Parameters.
	 * @param string $file   Name of the file to send, if any.
	 * @param int    $width  Width and height of the image to send.
	 * @return array Response data.
	 */
	private function rest( $path, $params, $file = '', $width = 0 ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/media' . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( $file ) {
			ob_start();
			imagejpeg( imagecreatetruecolor( $width, $width ) );
			$request->set_body( ob_get_clean() );
			$request->set_header( 'Content-Type', 'image/jpeg' );
			$request->set_header( 'Content-Disposition', 'attachment; filename=' . $file );
		}

		$response = rest_do_request( $request );
		$this->assertLessThan( 300, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Upload an image whose sizes the browser will make.
	 *
	 * @param int $width Width and height.
	 * @return int Attachment ID.
	 */
	private function start_browser_upload( $width = 400 ) {
		if ( ! method_exists( 'WP_REST_Attachments_Controller', 'finalize_item' ) ) {
			$this->markTestSkipped( 'Needs WordPress 7.1.' );
		}

		// Core only registers the endpoints in a secure context.
		$_SERVER['HTTP_HOST']      = 'localhost';
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		return $this->rest( '', array( 'generate_sub_sizes' => false ), 'offload.jpg', $width )['id'];
	}

	/**
	 * Run the queue as a bulk sync does.
	 *
	 * @param int $attachment_id Attachment in the queue.
	 */
	private function run_queue( $attachment_id ) {
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $attachment_id ) );
		update_option( 'bnog_sync_status', array( 'running' => true ) );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$this->handler()->process_queue();
	}

	/**
	 * Assert how long the sync leaves an attachment alone.
	 *
	 * @param int $seconds       Seconds from now.
	 * @param int $attachment_id Attachment ID.
	 */
	private function assert_wait( $seconds, $attachment_id ) {
		$this->assertEqualsWithDelta( time() + $seconds, (int) get_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, true ), 5 );
	}

	/**
	 * The URLs purged from the edge cache.
	 *
	 * @return string[]
	 */
	private function purged_urls() {
		return array_map(
			function ( $url ) {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				return $query['url'];
			},
			$this->requested_urls( 'POST', '/purge' )
		);
	}

	/**
	 * Let the time pass during which a sync leaves an attachment alone.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function end_wait( $attachment_id ) {
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );
	}

	public function data_keep_local_files() {
		return array(
			'offload only'     => array( false ),
			'keep local files' => array( true ),
		);
	}

	/**
	 * The URL rewriter sends every uploads URL to the CDN, synced or not.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_browser_upload_is_visible_before_it_is_finalized( $keep_local_files ) {
		$this->configure( $keep_local_files );
		bunny_net_offload_gelform()->url_rewriter->setup_filters();
		$id = $this->start_browser_upload();

		$html  = wp_get_attachment_image( $id, 'large' );
		$html .= apply_filters( 'the_content', '<img class="wp-image-' . $id . '" src="' . wp_upload_dir()['url'] . '/offload.jpg">' );

		$this->assertGreaterThanOrEqual( 2, preg_match_all( '/ src="([^"]+)"/', $html, $matches ) );
		$this->assertSame( array( self::CDN . 'offload.jpg' ), array_values( array_unique( $matches[1] ) ) );
		$this->assertSame( array( 'offload.jpg' ), $this->remote_files() );

		// Not done yet: nothing is deleted, and a sync running now leaves it alone.
		$this->assertSame( array( 'offload.jpg' ), $this->local_files() );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
		$this->assert_wait( BNOG_Media_Handler::NEW_IMAGE_WAIT, $id );
		$this->run_queue( $id );
		$this->assertCount( 1, $this->remote_files() );
	}

	/**
	 * The full-size original stays on the server only, as the settings page says.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_browser_upload_is_offloaded_when_finalized( $keep_local_files ) {
		$this->configure( $keep_local_files );
		$id                  = $this->start_browser_upload( 3000 );
		$this->http_requests = array();

		// Each file gives the browser more time.
		$this->end_wait( $id );
		$sizes = array( $this->rest( "/$id/sideload", array( 'image_size' => 'thumbnail' ), 'offload-150x150.jpg', 150 ) );
		$this->assert_wait( BNOG_Media_Handler::NEW_IMAGE_WAIT, $id );

		$sizes[] = $this->rest( "/$id/sideload", array( 'image_size' => 'scaled' ), 'offload-scaled.jpg', 2560 );
		$this->rest( "/$id/finalize", array( 'sub_sizes' => $sizes ) );

		$uploaded = array( 'offload-scaled.jpg', 'offload-150x150.jpg' );
		$this->assertSame( $uploaded, $this->remote_files() );
		$this->assertEqualsCanonicalizing( $keep_local_files ? array_merge( array( 'offload.jpg' ), $uploaded ) : array( 'offload.jpg' ), $this->local_files() );
		$this->assertSame( 'offload.jpg', wp_get_attachment_metadata( $id )['original_image'] );
		$this->assertSame( self::CDN . 'offload-scaled.jpg', get_post_meta( $id, '_bnog_cdn_url', true ) );
		$this->assertSame( self::CDN . 'offload-150x150.jpg', get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );

		// Only the original, uploaded at first, is removed from the CDN and its cache.
		$this->assertSame( array( 'offload.jpg' ), $this->remote_files( 'DELETE' ) );
		$this->assertSame( array( self::CDN . 'offload.jpg' ), $this->purged_urls() );

		// The fallback for abandoned uploads has nothing left to do.
		$this->http_requests = array();
		do_action( 'bnog_finish_browser_upload', $id );
		$this->assertEmpty( $this->http_requests );
	}

	public function test_finalizing_without_scaled_file_neither_deletes_nor_purges() {
		$id   = $this->start_browser_upload();
		$size = $this->rest( "/$id/sideload", array( 'image_size' => 'thumbnail' ), 'offload-150x150.jpg', 150 );
		$this->rest( "/$id/finalize", array( 'sub_sizes' => array( $size ) ) );

		$this->assertSame( array(), $this->local_files() );
		$this->assertEmpty( $this->remote_files( 'DELETE' ) );
		$this->assertEmpty( $this->purged_urls() );
		$this->assertFalse( metadata_exists( 'post', $id, BNOG_Media_Handler::EARLY_UPLOAD_META ) );
	}

	/**
	 * The browser is done, so a later sync must not take the main file for one to remove.
	 */
	public function test_finalizing_with_failed_size_forgets_early_upload() {
		$id                       = $this->start_browser_upload();
		$size                     = $this->rest( "/$id/sideload", array( 'image_size' => 'thumbnail' ), 'offload-150x150.jpg', 150 );
		$this->http_response_code = function ( $url ) {
			return 'offload-150x150.jpg' === basename( $url ) ? 403 : 200;
		};
		$this->rest( "/$id/finalize", array( 'sub_sizes' => array( $size ) ) );

		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
		$this->assertFalse( metadata_exists( 'post', $id, BNOG_Media_Handler::EARLY_UPLOAD_META ) );
	}

	public function data_reasons_to_keep_early_upload() {
		return array(
			'another attachment uses it' => array( 'shared' ),
			'no local copy'              => array( 'missing' ),
			'scaled file not uploaded'   => array( 'failed' ),
			'backup of edited image'     => array( 'backup' ),
			'not uploaded early'         => array( 'none' ),
		);
	}

	/**
	 * @dataProvider data_reasons_to_keep_early_upload
	 *
	 * @param string $reason Reason.
	 */
	public function test_replaced_main_file_stays_on_cdn( $reason ) {
		$this->configure( true );
		$id = $this->create_attachment( 'offload-scaled.jpg' );
		update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'offload.jpg' );

		if ( 'none' !== $reason ) {
			update_post_meta( $id, BNOG_Media_Handler::EARLY_UPLOAD_META, 'offload.jpg' );
		}
		if ( 'missing' !== $reason ) {
			file_put_contents( $this->dir . '/offload.jpg', 'original' );
		}
		if ( 'shared' === $reason ) {
			self::factory()->attachment->create_object( '2026/12/offload.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		}
		if ( 'backup' === $reason ) {
			update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => 'offload.jpg' ) ) );
		}
		if ( 'failed' === $reason ) {
			$this->http_response_code = 403;
		}

		$this->handler()->process_thumbnails( $this->metadata( 'offload-scaled.jpg' ) + array( 'original_image' => 'offload.jpg' ), $id, 'update' );

		$this->assertContains( 'offload-scaled.jpg', $this->remote_files() );
		$this->assertEmpty( $this->remote_files( 'DELETE' ) );

		// Deleting the attachment only leaves what another one uses.
		$this->http_response_code = 200;
		$this->http_requests      = array();
		wp_delete_attachment( $id, true );
		$removed = in_array( 'offload.jpg', $this->remote_files( 'DELETE' ), true );
		$this->assertSame( ! in_array( $reason, array( 'shared', 'none' ), true ), $removed );
		$this->assertSame( $removed, in_array( self::CDN . 'offload.jpg', $this->purged_urls(), true ) );
	}

	/**
	 * Portrait photos over 2560px are rotated and then scaled. Core then records the rotated
	 * file as the original, and the uploaded one nowhere.
	 */
	public function test_original_of_rotated_and_scaled_upload_is_removed_from_cdn() {
		$id    = $this->start_browser_upload( 3000 );
		$sizes = array(
			$this->rest( "/$id/sideload", array( 'image_size' => 'original' ), 'offload-rotated.jpg', 3000 ),
			$this->rest( "/$id/sideload", array( 'image_size' => 'scaled' ), 'offload-scaled.jpg', 2560 ),
		);
		$this->rest( "/$id/finalize", array( 'sub_sizes' => $sizes ) );

		$this->assertStringContainsString( 'rotated', wp_get_attachment_metadata( $id )['original_image'] );
		$this->assertSame( array( 'offload.jpg' ), $this->remote_files( 'DELETE' ) );
		$this->assertSame( array( self::CDN . 'offload.jpg' ), $this->purged_urls() );
		$this->assertContains( 'offload.jpg', $this->local_files() );
		$this->assertFalse( metadata_exists( 'post', $id, BNOG_Media_Handler::EARLY_UPLOAD_META ) );
	}

	/**
	 * A translation made meanwhile must not get the URL of the file being removed.
	 */
	public function test_original_is_removed_from_cdn_when_deleted_before_finalize() {
		$id = $this->start_browser_upload( 3000 );
		$this->rest( "/$id/sideload", array( 'image_size' => 'original' ), 'offload-rotated.jpg', 3000 );
		$this->rest( "/$id/sideload", array( 'image_size' => 'scaled' ), 'offload-scaled.jpg', 2560 );
		$translation = self::factory()->attachment->create_object( get_post_meta( $id, '_wp_attached_file', true ), 0, array( 'post_mime_type' => 'image/jpeg' ) );

		wp_delete_attachment( $id, true );

		$this->assertSame( array( 'offload.jpg' ), $this->remote_files( 'DELETE' ) );
		$this->assertContains( self::CDN . 'offload.jpg', $this->purged_urls() );
		$this->assertSame( '', get_post_meta( $translation, '_bnog_cdn_url', true ) );
	}

	/**
	 * Uploading the scaled file or removing the original can fail when finalizing.
	 *
	 * @testWith ["PUT"]
	 *           ["DELETE"]
	 *
	 * @param string $method Requests that fail.
	 */
	public function test_original_is_removed_from_cdn_by_later_sync( $method ) {
		$id                       = $this->start_browser_upload( 3000 );
		$size                     = $this->rest( "/$id/sideload", array( 'image_size' => 'scaled' ), 'offload-scaled.jpg', 2560 );
		$this->http_response_code = function ( $url, $args ) use ( $method ) {
			return $method === $args['method'] ? 403 : 200;
		};
		$this->configure( true );
		$this->rest( "/$id/finalize", array( 'sub_sizes' => array( $size ) ) );

		$this->http_response_code = 200;
		$this->http_requests      = array();
		$this->assertTrue( $this->handler()->sync_attachment( $id ) );

		$this->assertSame( array( 'offload.jpg' ), $this->remote_files( 'DELETE' ) );
		$this->assertContains( self::CDN . 'offload.jpg', $this->purged_urls() );

		// Nothing is left to remove with the attachment.
		$this->http_requests = array();
		wp_delete_attachment( $id, true );
		$this->assertSame( array( 'offload-scaled.jpg' ), $this->remote_files( 'DELETE' ) );
	}

	/**
	 * The tab was closed before the sizes were sent. If they come after all, they still
	 * reach the CDN, even when the first attempt fails.
	 */
	public function test_abandoned_browser_upload_is_offloaded_and_can_be_finalized_late() {
		$id    = $this->start_browser_upload();
		$event = array( 'bnog_finish_browser_upload', array( $id ) );
		$this->assertEqualsWithDelta( time() + BNOG_Media_Handler::NEW_IMAGE_WAIT, wp_next_scheduled( ...$event ), 5 );
		$this->http_requests = array();

		// The browser sent a file in the meantime: try again later.
		wp_clear_scheduled_hook( ...$event );
		update_post_meta( $id, BNOG_Media_Handler::WAIT_META, time() + 300 );
		do_action( 'bnog_finish_browser_upload', $id );
		$this->assertEmpty( $this->http_requests );
		$this->assertEqualsWithDelta( time() + 300, wp_next_scheduled( ...$event ), 5 );

		$this->end_wait( $id );
		do_action( 'bnog_finish_browser_upload', $id );

		$this->assertSame( array( 'offload.jpg' ), $this->remote_files() );
		$this->assertSame( array(), $this->local_files() );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );

		$size                     = $this->rest( "/$id/sideload", array( 'image_size' => 'thumbnail' ), 'offload-150x150.jpg', 150 );
		$this->http_response_code = 403;
		$this->rest( "/$id/finalize", array( 'sub_sizes' => array( $size ) ) );

		$this->assertSame( array( 'offload-150x150.jpg' ), $this->local_files() );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
		$this->assert_wait( MINUTE_IN_SECONDS, $id );

		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $id ) );

		// Visitors got the local copy while it failed. Cached pages may still link to it.
		$this->assertSame( array( 'offload-150x150.jpg' ), $this->local_files() );
		$this->assertSame( self::CDN . 'offload-150x150.jpg', get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
	}

	/**
	 * A sync includes AVIF images even with sync_all_files off, though uploads don't.
	 */
	public function test_browser_upload_of_avif_waits_and_is_completed_with_images_only() {
		$this->configure( false, false );
		$id = $this->create_attachment( 'offload.avif', 'offload-150x150.avif', 'image/avif' );
		$this->end_wait( $id );

		$request                       = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$request['generate_sub_sizes'] = false;
		do_action( 'rest_after_insert_attachment', get_post( $id ), $request, true );
		$this->handler()->process_thumbnails( array( 'file' => '2026/12/offload.avif' ), $id );

		$this->assertEmpty( $this->http_requests );
		$this->assert_wait( BNOG_Media_Handler::NEW_IMAGE_WAIT, $id );

		// A sync after the wait uploads the main file. The sizes must follow.
		wp_update_attachment_metadata( $id, array( 'file' => '2026/12/offload.avif' ) );
		$this->end_wait( $id );
		$this->run_queue( $id );
		$this->assertSame( array( 'offload-150x150.avif' ), $this->local_files() );

		$this->handler()->process_thumbnails( $this->metadata( 'offload.avif', 'offload-150x150.avif' ), $id, 'update' );
		$this->assertSame( array( 'offload.avif', 'offload-150x150.avif' ), $this->remote_files() );
		$this->assertSame( array(), $this->local_files() );
	}

	/**
	 * Create an animated GIF with the video files WP 7.1+ makes in the browser.
	 *
	 * @return array Attachment ID and metadata.
	 */
	private function create_animated_gif() {
		$id       = $this->create_attachment( 'offload.gif', 'offload-150x150.gif', 'image/gif' );
		$metadata = $this->metadata( 'offload.gif', 'offload-150x150.gif' ) + array(
			'animated_video'        => 'offload.mp4',
			'animated_video_poster' => 'offload-poster.jpg',
		);
		file_put_contents( $this->dir . '/offload.mp4', 'video' );
		file_put_contents( $this->dir . '/offload-poster.jpg', 'poster' );
		wp_update_attachment_metadata( $id, $metadata );

		return array( $id, $metadata );
	}

	public function data_ways_to_delete_local_files() {
		return array(
			'sync'                    => array( 'sync' ),
			'new upload'              => array( 'upload' ),
			'Delete Local Files tool' => array( 'tool' ),
		);
	}

	/**
	 * Upload an attachment and delete its local files.
	 *
	 * @param string $way      One of data_ways_to_delete_local_files().
	 * @param int    $id       Attachment ID.
	 * @param array  $metadata Attachment metadata.
	 */
	private function offload( $way, $id, $metadata ) {
		if ( 'sync' === $way ) {
			$this->assertTrue( $this->handler()->sync_attachment( $id ) );
		} elseif ( 'upload' === $way ) {
			$this->handler()->process_thumbnails( $metadata, $id );
		} else {
			$this->configure( true );
			$this->handler()->sync_attachment( $id );
			$this->configure( false );
			$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $id ) );
		}
	}

	/**
	 * Core builds their URLs from the folder of the GIF's URL, which is on the CDN.
	 *
	 * @dataProvider data_ways_to_delete_local_files
	 *
	 * @param string $way How the local files get deleted.
	 */
	public function test_video_files_of_animated_gif_are_offloaded_and_deleted( $way ) {
		list( $id, $metadata ) = $this->create_animated_gif();
		$files                 = array( 'offload.gif', 'offload-150x150.gif', 'offload.mp4', 'offload-poster.jpg' );

		$this->offload( $way, $id, $metadata );

		$this->assertSame( $files, $this->remote_files() );
		$this->assertSame( array(), $this->local_files() );
		$this->assertSame( $metadata, wp_get_attachment_metadata( $id, true ) );

		wp_delete_attachment( $id, true );
		$this->assertSame( $files, $this->remote_files( 'DELETE' ) );
	}

	/**
	 * @dataProvider data_ways_to_delete_local_files
	 *
	 * @param string $way How the local files would get deleted.
	 */
	public function test_failed_video_upload_keeps_local_files( $way ) {
		list( $id, $metadata )    = $this->create_animated_gif();
		$this->http_response_code = function ( $url ) {
			return 'offload.mp4' === basename( $url ) ? 403 : 200;
		};

		if ( 'tool' === $way ) {
			$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $id ) );
		} elseif ( 'sync' === $way ) {
			$this->assertWPError( $this->handler()->sync_attachment( $id ) );
		} else {
			$this->handler()->process_thumbnails( $metadata, $id );
		}

		$this->assertCount( 4, $this->local_files() );
		$this->assertSame( '', get_post_meta( $id, '_bnog_synced', true ) );
	}

	public function test_files_are_uploaded_once_and_sizes_without_file_are_skipped() {
		$id                          = $this->create_attachment();
		$metadata                    = $this->metadata();
		$metadata['sizes']['card']   = $metadata['sizes']['thumbnail'];
		$metadata['sizes']['full']   = array( 'file' => 'offload.jpg' );
		$metadata['sizes']['broken'] = array( 'file' => '' );
		$metadata['sizes']['none']   = array( 'width' => 10 );

		$this->handler()->process_thumbnails( $metadata, $id );

		$this->assertSame( array( 'offload.jpg', 'offload-150x150.jpg' ), $this->remote_files() );
		$this->assertSame( self::CDN . 'offload-150x150.jpg', get_post_meta( $id, '_bnog_cdn_url_card', true ) );
		$this->assertNotEmpty( get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertSame( array(), $this->local_files() );
	}

	public function test_no_wait_is_left_on_files_that_are_not_synced() {
		$missing = self::factory()->attachment->create_object( '2026/12/offload-missing.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->handler()->sync_attachment( $missing );
		$this->assertFalse( metadata_exists( 'post', $missing, BNOG_Media_Handler::WAIT_META ) );

		$this->configure( false, false );
		$pdf = $this->create_attachment( 'offload.pdf', 'offload-pdf.jpg', 'application/pdf' );
		$this->handler()->process_thumbnails( $this->metadata( 'offload.pdf', 'offload-pdf.jpg' ), $pdf );
		$this->assertFalse( metadata_exists( 'post', $pdf, BNOG_Media_Handler::WAIT_META ) );
	}

	public function test_upload_without_sizes_is_offloaded_at_once() {
		add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/offload.jpg' );
		$id = self::factory()->attachment->create_object( '2026/12/offload.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $this->dir . '/offload.jpg' ) );

		$this->assertSame( array( 'offload.jpg' ), $this->remote_files() );
		$this->assertSame( array(), $this->local_files() );
	}

	public function data_files_the_image_processor_skips() {
		return array(
			'AVIF' => array( 'offload.avif', 'offload-150x150.avif', 'image/avif' ),
			'PDF'  => array( 'offload.pdf', 'offload-pdf-150x150.jpg', 'application/pdf' ),
		);
	}

	/**
	 * @dataProvider data_files_the_image_processor_skips
	 *
	 * @param string $file      Main file name.
	 * @param string $thumb     Size file name.
	 * @param string $mime_type MIME type.
	 */
	public function test_sizes_of_avif_and_pdf_are_uploaded( $file, $thumb, $mime_type ) {
		$id = $this->create_attachment( $file, $thumb, $mime_type );

		$this->configure( false, false );
		$this->handler()->process_thumbnails( $this->metadata( $file, $thumb ), $id );
		$this->assertEmpty( $this->http_requests, 'sync_all_files is off' );

		$this->configure( false );
		$this->handler()->process_thumbnails( $this->metadata( $file, $thumb ), $id );

		$this->assertSame( array( $file, $thumb ), $this->remote_files() );
		$this->assertSame( array(), $this->local_files() );
		$this->assertSame( self::CDN . $thumb, get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
	}

	/**
	 * Media translation plugins create one attachment per language for the same file.
	 *
	 * @dataProvider data_ways_to_delete_local_files
	 *
	 * @param string $way How the first attachment's local files get deleted.
	 */
	public function test_attachments_sharing_a_file_all_get_cdn_urls( $way ) {
		$first  = $this->create_attachment();
		$second = $this->create_attachment();

		// A size that only the second one has.
		file_put_contents( $this->dir . '/offload-300x300.jpg', 'medium' );
		$metadata                    = $this->metadata();
		$metadata['sizes']['medium'] = array( 'file' => 'offload-300x300.jpg' );
		wp_update_attachment_metadata( $second, $metadata );

		$this->offload( $way, $first, $this->metadata() );

		// The queue still holds the second one.
		$this->assertSame( 'skipped', $this->handler()->sync_attachment( $second ) );

		$this->assertSame( array( 'offload.jpg', 'offload-150x150.jpg', 'offload-300x300.jpg' ), $this->remote_files() );
		$this->assertSame( array(), $this->local_files() );
		foreach ( array( $first, $second ) as $id ) {
			$this->assertSame( self::CDN . 'offload.jpg', get_post_meta( $id, '_bnog_cdn_url', true ) );
			$this->assertSame( self::CDN . 'offload-150x150.jpg', get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
			$this->assertSame( '', get_post_meta( $id, '_bnog_sync_skipped', true ) );
		}
		$this->assertSame( self::CDN . 'offload-300x300.jpg', get_post_meta( $second, '_bnog_cdn_url_medium', true ) );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
	}

	/**
	 * The translation was added after the file was offloaded.
	 */
	public function test_sync_of_later_attachment_takes_over_cdn_urls() {
		$first = $this->create_attachment();
		$this->handler()->sync_attachment( $first );
		$second = self::factory()->attachment->create_object( '2026/12/offload.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		$this->assertSame( 'skipped', $this->handler()->sync_attachment( $second ) );

		$this->assertSame( self::CDN . 'offload.jpg', get_post_meta( $second, '_bnog_cdn_url', true ) );
		$this->assertSame( '', get_post_meta( $second, '_bnog_sync_skipped', true ) );
	}

	/**
	 * Polylang and WPML keep a shared file by filtering wp_delete_file.
	 */
	public function test_shared_file_that_another_plugin_keeps_is_synced_per_attachment() {
		$first  = $this->create_attachment();
		$second = $this->create_attachment();
		add_filter( 'wp_delete_file', '__return_empty_string' );

		$this->assertTrue( $this->handler()->sync_attachment( $first ) );
		$this->assertCount( 2, $this->remote_files() );
		$this->assertTrue( $this->handler()->sync_attachment( $second ) );

		$this->assertSame( self::CDN . 'offload.jpg', get_post_meta( $second, '_bnog_cdn_url', true ) );
		$this->assertSame( array( 'offload-150x150.jpg', 'offload.jpg' ), $this->local_files() );
	}

	public function test_deleting_attachment_keeps_cdn_files_another_one_uses() {
		$first  = $this->create_attachment();
		$second = $this->create_attachment();
		$this->handler()->sync_attachment( $first );

		// The second one's own URLs are left alone.
		update_post_meta( $second, '_bnog_cdn_url', self::CDN . 'own.jpg' );

		wp_delete_attachment( $first, true );
		$this->assertEmpty( $this->remote_files( 'DELETE' ) );
		$this->assertEmpty( $this->purged_urls() );
		$this->assertSame( self::CDN . 'own.jpg', get_post_meta( $second, '_bnog_cdn_url', true ) );

		wp_delete_attachment( $second, true );
		$this->assertSame( array( 'offload.jpg', 'offload-150x150.jpg' ), $this->remote_files( 'DELETE' ) );
	}

	/**
	 * Scaling an image in the Media Library gives it a new main file, but it keeps its
	 * sizes, which its translation uses too.
	 */
	public function test_deleting_edited_attachment_keeps_sizes_its_translation_uses() {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$this->configure( true );
		imagejpeg( imagecreatetruecolor( 400, 400 ), $this->dir . '/offload.jpg' );
		$ids = array();
		foreach ( array( 'edited', 'translation' ) as $key ) {
			$ids[ $key ] = self::factory()->attachment->create_object( '2026/12/offload.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
			wp_update_attachment_metadata( $ids[ $key ], wp_generate_attachment_metadata( $ids[ $key ], $this->dir . '/offload.jpg' ) );
		}

		$_REQUEST = array(
			'do'      => 'scale',
			'fwidth'  => 350,
			'fheight' => 350,
		);
		$result   = wp_save_image( $ids['edited'] );
		$_REQUEST = array();
		$this->assertObjectNotHasProperty( 'error', $result );
		$edited_file = basename( get_attached_file( $ids['edited'] ) );
		$this->assertNotSame( 'offload.jpg', $edited_file );

		// A size only the edited one has.
		$metadata                  = wp_get_attachment_metadata( $ids['edited'] );
		$metadata['sizes']['card'] = array( 'file' => 'offload-90x90.jpg' );
		wp_update_attachment_metadata( $ids['edited'], $metadata );
		$this->http_requests = array();

		wp_delete_attachment( $ids['edited'], true );

		$this->assertEqualsCanonicalizing( array( $edited_file, 'offload-90x90.jpg' ), $this->remote_files( 'DELETE' ) );
		$this->assertCount( 1, $this->purged_urls() );

		$this->http_requests = array();
		wp_delete_attachment( $ids['translation'], true );
		$this->assertEqualsCanonicalizing( array( 'offload.jpg', 'offload-150x150.jpg', 'offload-300x300.jpg' ), $this->remote_files( 'DELETE' ) );
	}

	/**
	 * Its path would be the whole folder, which Bunny deletes with everything in it.
	 */
	public function test_deleting_attachment_ignores_sizes_without_file() {
		$id                          = $this->create_attachment();
		$metadata                    = $this->metadata();
		$metadata['sizes']['broken'] = array( 'file' => '' );
		wp_update_attachment_metadata( $id, $metadata );

		$this->handler()->handle_delete( $id );

		$this->assertSame( array( 'offload.jpg', 'offload-150x150.jpg' ), $this->remote_files( 'DELETE' ) );
	}

	public function data_other_records() {
		return array(
			'main file'               => array( '2026/12/offload-150x150.jpg', array(), array(), true ),
			'original image'          => array( '2026/12/other.jpg', array( 'original_image' => 'offload-150x150.jpg' ), array(), true ),
			'poster'                  => array( '2026/12/other.jpg', array( 'animated_video_poster' => 'offload-150x150.jpg' ), array(), true ),
			'backup of edited image'  => array( '2026/12/other.jpg', array(), array( 'thumbnail-orig' => array( 'file' => 'offload-150x150.jpg' ) ), true ),
			'same name, other folder' => array( '2026/12/sub/other.jpg', array( 'original_image' => 'offload-150x150.jpg' ), array(), false ),
			'other case'              => array( '2026/12/Offload-150x150.jpg', array(), array(), false ),
		);
	}

	/**
	 * @dataProvider data_other_records
	 *
	 * @param string $file     Attached file of another attachment.
	 * @param array  $metadata Its metadata.
	 * @param array  $backup   Its backup sizes.
	 * @param bool   $used     Whether it uses the first attachment's thumbnail.
	 */
	public function test_delete_checks_every_record_of_other_attachments( $file, $metadata, $backup, $used ) {
		$id    = $this->create_attachment();
		$other = self::factory()->attachment->create_object( $file, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $other, '_wp_attachment_metadata', $metadata );
		update_post_meta( $other, '_wp_attachment_backup_sizes', $backup );

		wp_delete_attachment( $id, true );

		$this->assertSame( $used ? array( 'offload.jpg' ) : array( 'offload.jpg', 'offload-150x150.jpg' ), $this->remote_files( 'DELETE' ) );
	}

	public function data_names() {
		return array(
			'common start'            => array( array( 'photo.jpg', 'photo-150x150.jpg' ), 'utf8mb4', true ),
			'nothing in common'       => array( array( 'photo.jpg', 'other.jpg' ), 'utf8mb4', true ),
			'characters LIKE escapes' => array( array( 'a_b%.jpg', 'a_b%-150x150.jpg' ), 'utf8mb4', true ),
			// Both letters start with the same byte.
			'half a character shared' => array( array( "\u{0444}.jpg", "\u{0445}.jpg" ), 'utf8mb4', true ),
			'accents'                 => array( array( "caf\u{e9}.jpg", "caf\u{e9}-150x150.jpg" ), 'utf8mb4', true ),
			'other database charset'  => array( array( "caf\u{e9}.jpg", "caf\u{e9}-150x150.jpg" ), 'latin1', false ),
		);
	}

	/**
	 * Names are found as main file and in serialized metadata, and compared as bytes
	 * where possible: Unicode rules take seconds in a large folder.
	 *
	 * @dataProvider data_names
	 *
	 * @param string[] $names   Filenames.
	 * @param string   $charset Database charset.
	 * @param bool     $binary  Whether bytes are compared.
	 */
	public function test_names_used_elsewhere_are_found( $names, $charset, $binary ) {
		global $wpdb;
		$id       = self::factory()->attachment->create_object( '2026/12/mine.jpg', 0 );
		$as_main  = self::factory()->attachment->create_object( '2026/12/' . $names[0], 0 );
		$as_size  = self::factory()->attachment->create_object( '2026/12/unrelated.jpg', 0 );
		$original = $wpdb->charset;
		wp_update_attachment_metadata( $as_size, array( 'sizes' => array( 'thumbnail' => array( 'file' => $names[1] ) ) ) );

		$wpdb->charset = $charset;
		$used          = $this->invoke_private( $this->handler(), 'get_filenames_used_elsewhere', $id, array_merge( $names, array( $names[0] . '.unused' ) ) );
		$query         = $wpdb->last_query;
		$wpdb->charset = $original;

		$this->assertSame( $names, array_values( $used ) );
		$this->assertSame( $binary, false !== strpos( $query, 'AS BINARY' ) );
	}

	public function data_failing_queries() {
		return array(
			'database error' => array( 'SELECT broken FROM nowhere' ),
			'not executed'   => array( '' ), // No error is recorded.
		);
	}

	/**
	 * @dataProvider data_failing_queries
	 *
	 * @param string $broken_query Query to run instead.
	 */
	public function test_nothing_is_deleted_from_cdn_if_other_attachments_cannot_be_checked( $broken_query ) {
		global $wpdb;
		$id = $this->create_attachment();

		add_filter(
			'query',
			function ( $query ) use ( $broken_query ) {
				return false !== strpos( $query, 'AS attached_file' ) ? $broken_query : $query;
			}
		);
		$suppress = $wpdb->suppress_errors();
		$this->handler()->handle_delete( $id );
		$wpdb->suppress_errors( $suppress );

		$this->assertEmpty( $this->remote_files( 'DELETE' ) );
	}

	/**
	 * The file is on the CDN, but the translation isn't synced yet.
	 */
	public function test_deleting_attachment_leaves_its_cdn_urls_to_unsynced_translation() {
		$first = $this->create_attachment();
		$this->handler()->sync_attachment( $first );
		$second = self::factory()->attachment->create_object( '2026/12/offload.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		// With its own file for one size.
		$metadata = $this->metadata( 'offload.jpg', 'offload-100x100.jpg' );
		wp_update_attachment_metadata( $second, $metadata );

		wp_delete_attachment( $first, true );
		$this->handler()->sync_attachment( $second );

		$this->assertSame( self::CDN . 'offload.jpg', get_post_meta( $second, '_bnog_cdn_url', true ) );
		$this->assertSame( '', get_post_meta( $second, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( '', get_post_meta( $second, '_bnog_sync_skipped', true ) );
	}

	/**
	 * The old name becomes free, so a new upload could take it.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_png_conversion_updates_cdn_urls_of_translation( $keep_local_files ) {
		$this->configure_plugin(
			array(
				'keep_local_files'   => $keep_local_files,
				'convert_png_to_jpg' => true,
			)
		);
		$ids = array( $this->create_attachment( 'offload.png', 'offload-150x150.png', 'image/png' ), $this->create_attachment( 'offload.png', 'offload-150x150.png', 'image/png' ) );
		imagepng( imagecreatetruecolor( 300, 300 ), $this->dir . '/offload.png' );
		imagepng( imagecreatetruecolor( 150, 150 ), $this->dir . '/offload-150x150.png' );
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_bnog_synced', true );
			update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'offload.png' );
			update_post_meta( $id, '_bnog_cdn_url_thumbnail', self::CDN . 'offload-150x150.png' );
		}

		$this->assertTrue( $this->handler()->sync_attachment( $ids[0], true ) );

		foreach ( $ids as $id ) {
			$this->assertSame( self::CDN . 'offload.jpg', get_post_meta( $id, '_bnog_cdn_url', true ) );
			$this->assertSame( self::CDN . wp_get_attachment_metadata( $id )['sizes']['thumbnail']['file'], get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
			$this->assertStringEndsWith( '.jpg', get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
		}
	}

	/**
	 * Syncing one deletes the file for both.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_queue_waits_for_attachments_sharing_the_file( $keep_local_files ) {
		$this->configure( $keep_local_files );
		$first = $this->create_attachment();
		$this->end_wait( $first );
		$this->create_attachment();

		$this->run_queue( $first );

		$this->assertCount( $keep_local_files ? 2 : 0, $this->remote_files() );
	}

	/**
	 * The database finds names that differ only in case, but they are different files.
	 */
	public function test_name_in_other_case_is_not_a_shared_file() {
		$this->handler()->sync_attachment( $this->create_attachment() );
		$other = self::factory()->attachment->create_object( '2026/12/Offload.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		$this->handler()->sync_attachment( $other );

		$this->assertSame( '', get_post_meta( $other, '_bnog_cdn_url', true ) );
		$this->assertSame( 'file_not_found', get_post_meta( $other, '_bnog_sync_skipped', true ) );
	}
}

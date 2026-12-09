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
	 * The full-size original is neither uploaded nor deleted, as the settings page says.
	 *
	 * @dataProvider data_keep_local_files
	 *
	 * @param bool $keep_local_files Value of keep_local_files.
	 */
	public function test_browser_upload_is_offloaded_when_finalized( $keep_local_files ) {
		$this->configure( $keep_local_files );
		$id = $this->start_browser_upload( 3000 );

		$sizes = array( $this->rest( "/$id/sideload", array( 'image_size' => 'thumbnail' ), 'offload-150x150.jpg', 150 ) );

		// A sync running meanwhile leaves it alone.
		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $id ) );
		update_option( 'bnog_sync_status', array( 'running' => true ) );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$this->handler()->process_queue();
		$this->assertEmpty( $this->http_requests );

		$sizes[] = $this->rest( "/$id/sideload", array( 'image_size' => 'scaled' ), 'offload-scaled.jpg', 2560 );
		$this->rest( "/$id/finalize", array( 'sub_sizes' => $sizes ) );

		$uploaded = array( 'offload-scaled.jpg', 'offload-150x150.jpg' );
		$this->assertSame( $uploaded, $this->remote_files() );
		$this->assertEqualsCanonicalizing( $keep_local_files ? array_merge( array( 'offload.jpg' ), $uploaded ) : array( 'offload.jpg' ), $this->local_files() );
		$this->assertSame( 'offload.jpg', wp_get_attachment_metadata( $id )['original_image'] );
		$this->assertSame( self::CDN . 'offload-scaled.jpg', get_post_meta( $id, '_bnog_cdn_url', true ) );
		$this->assertSame( self::CDN . 'offload-150x150.jpg', get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );

		// The fallback for abandoned uploads has nothing left to do.
		$this->http_requests = array();
		do_action( 'bnog_finish_browser_upload', $id );
		$this->assertEmpty( $this->http_requests );
	}

	/**
	 * The tab was closed before the sizes were sent. If they come after all, they still
	 * reach the CDN, even when the first attempt fails.
	 */
	public function test_abandoned_browser_upload_is_offloaded_and_can_be_finalized_late() {
		$id       = $this->start_browser_upload();
		$deadline = wp_next_scheduled( 'bnog_finish_browser_upload', array( $id ) );
		$this->assertEqualsWithDelta( time() + BNOG_Media_Handler::NEW_IMAGE_WAIT, $deadline, 5 );
		$this->assertEmpty( $this->http_requests );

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

		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $id ) );

		$this->assertSame( array(), $this->local_files() );
		$this->assertSame( self::CDN . 'offload-150x150.jpg', get_post_meta( $id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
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

	public function data_ways_to_delete_local_files() {
		return array(
			'sync'                    => array( 'sync' ),
			'new upload'              => array( 'upload' ),
			'Delete Local Files tool' => array( 'tool' ),
		);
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

		if ( 'sync' === $way ) {
			$this->assertTrue( $this->handler()->sync_attachment( $first ) );
		} elseif ( 'upload' === $way ) {
			$this->handler()->process_thumbnails( $this->metadata(), $first );
		} else {
			$this->configure( true );
			$this->handler()->sync_attachment( $first );
			$this->configure( false );
			$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $first ) );
		}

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

		wp_delete_attachment( $first, true );
		$this->assertEmpty( $this->remote_files( 'DELETE' ) );

		wp_delete_attachment( $second, true );
		$this->assertSame( array( 'offload.jpg', 'offload-150x150.jpg' ), $this->remote_files( 'DELETE' ) );
	}
}

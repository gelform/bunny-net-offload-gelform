<?php
/**
 * Tests for image sizes that fail to upload while local files are kept.
 *
 * Regression: the attachment was marked as synced as soon as its main file was on the
 * CDN, so the size was never uploaded, and its CDN URL didn't exist.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Retry_Failed_Sizes extends BNOG_Unit_Test_Case {

	const LOCAL   = 'http://example.org/wp-content/uploads/2026/12/';
	const CDN     = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';
	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';

	const MAIN   = 'retry-photo.jpg';
	const THUMB  = 'retry-photo-150x150.jpg';
	const MEDIUM = 'retry-photo-300x225.jpg';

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
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/retry-*' ) );
		parent::tear_down();
	}

	private function handler() {
		return bunny_net_offload_gelform()->media_handler;
	}

	/**
	 * Create the attachment and its sizes, without uploading anything.
	 *
	 * @return int Attachment ID.
	 */
	private function create_attachment() {
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . self::MAIN, 0, array( 'post_mime_type' => 'image/jpeg' ) );

		remove_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10 );
		$this->generate_sizes( $attachment_id );
		add_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10, 3 );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertFileExists( $this->dir . '/' . self::MEDIUM );

		return $attachment_id;
	}

	/**
	 * Make the sizes as WordPress does for new uploads and regenerated thumbnails.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function generate_sizes( $attachment_id ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
	}

	/**
	 * Fail uploads of one file. Everything else works, including requests to the CDN.
	 *
	 * @param string $file File name.
	 */
	private function fail_uploads_of( $file ) {
		$this->http_response_code = function ( $url ) use ( $file ) {
			return self::STORAGE . $file === $url ? 403 : 200;
		};
	}

	/**
	 * Start a sync of everything that is waiting, as the button does, and run it once.
	 *
	 * @param int $attachment_id Attachment that must be waiting.
	 */
	private function start_sync( $attachment_id ) {
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );

		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $attachment_id ) );
		update_option( BNOG_Media_Handler::STATUS_OPTION, array( 'running' => true ) );
		$this->run_queue( $attachment_id );
	}

	/**
	 * Run the queue once, after the time it leaves changed attachments alone.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function run_queue( $attachment_id ) {
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$this->handler()->process_queue();
	}

	public function data_uploads() {
		return array(
			'new upload'             => array( false, 'generate' ),
			'regenerated thumbnails' => array( true, 'generate' ),
			'first sync'             => array( false, 'sync' ),
			'resize and re-sync'     => array( true, 'sync' ),
		);
	}

	/**
	 * @dataProvider data_uploads
	 *
	 * @param bool   $synced_before Whether all files were uploaded before.
	 * @param string $how           What uploads the files.
	 */
	public function test_next_sync_uploads_failed_size( $synced_before, $how ) {
		$attachment_id = $this->create_attachment();
		if ( $synced_before ) {
			$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		}

		$this->fail_uploads_of( self::THUMB );
		if ( 'generate' === $how ) {
			$this->generate_sizes( $attachment_id );
		} else {
			$this->assertWPError( $this->handler()->sync_attachment( $attachment_id, $synced_before ) );
		}

		$this->assertSame( self::CDN . self::MAIN, get_post_meta( $attachment_id, '_bnog_cdn_url', true ) );
		$this->assertSame( 0, $this->handler()->get_synced_count() );

		$this->http_response_code = 200;
		$this->http_requests      = array();
		$this->start_sync( $attachment_id );

		$this->assertContains( self::STORAGE . self::THUMB, $this->requested_urls( 'PUT' ) );
		$this->assertCount( 1, $this->requested_urls( 'POST', '/purge' ) ); // The CDN may have cached a 404.
		$this->assertSame( self::CDN . self::THUMB, get_post_meta( $attachment_id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( 1, $this->handler()->get_synced_count() );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
		$this->assertSame( array(), get_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META ) );
	}

	public function test_sync_gives_up_on_size_that_keeps_failing() {
		$attachment_id = $this->create_attachment();
		$this->fail_uploads_of( self::THUMB );

		$this->start_sync( $attachment_id );
		for ( $run = 2; $run <= BNOG_Media_Handler::MAX_ATTEMPTS + 1; $run++ ) {
			$this->run_queue( $attachment_id );
		}

		$this->assertCount( BNOG_Media_Handler::MAX_ATTEMPTS, $this->requested_urls( 'PUT', self::THUMB ) );
		$status = get_option( BNOG_Media_Handler::STATUS_OPTION );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['gave_up'] );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
	}

	/**
	 * Sizes listed in the metadata but missing on disk can't be uploaded, ever.
	 */
	public function test_size_without_local_file_does_not_count_as_failed() {
		$attachment_id = $this->create_attachment();
		unlink( $this->dir . '/' . self::MEDIUM );
		$this->fail_uploads_of( self::THUMB );

		$this->start_sync( $attachment_id );
		$this->assertSame( array( '2026/12/' . self::THUMB ), get_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META ) );

		// Now only the missing file is left, in both upload paths.
		$this->http_response_code = 200;
		$this->run_queue( $attachment_id );

		$status = get_option( BNOG_Media_Handler::STATUS_OPTION );
		$this->assertFalse( $status['running'] );
		$this->assertArrayNotHasKey( 'gave_up', $status );
		$this->assertSame( 0, $this->handler()->get_unsynced_count() );

		$this->handler()->process_thumbnails( wp_get_attachment_metadata( $attachment_id ), $attachment_id );

		$this->assertSame( 0, $this->handler()->get_unsynced_count() );
		$this->assertEmpty( $this->requested_urls( 'PUT', self::MEDIUM ) );
	}

	public function test_failed_gif_video_leaves_attachment_waiting() {
		$attachment_id = $this->create_attachment();
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		copy( $this->dir . '/' . self::MAIN, $this->dir . '/retry-video.mp4' );
		wp_update_attachment_metadata( $attachment_id, $metadata + array( 'animated_video' => 'retry-video.mp4' ) );
		$this->fail_uploads_of( 'retry-video.mp4' );

		$this->assertWPError( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
	}

	/**
	 * The previous version of the size is still on the CDN, so checking there isn't enough.
	 */
	public function test_delete_local_files_keeps_regenerated_size_that_failed() {
		$attachment_id = $this->create_attachment();
		$this->handler()->sync_attachment( $attachment_id );
		$this->fail_uploads_of( self::THUMB );
		$this->generate_sizes( $attachment_id );

		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $attachment_id ) );

		$this->assertFileExists( $this->dir . '/' . self::MAIN );
		$this->assertFileExists( $this->dir . '/' . self::THUMB );
	}

	public function data_cdn_domains() {
		return array(
			'default domain' => array( '', self::CDN ),
			'custom domain'  => array( 'cdn.example.com', 'https://cdn.example.com/wp-content/uploads/2026/12/' ),
		);
	}

	/**
	 * Everything that outputs the failed size must use the local file until it is uploaded.
	 *
	 * @dataProvider data_cdn_domains
	 *
	 * @param string $custom_domain Custom CDN domain.
	 * @param string $cdn           URL of the folder on the CDN.
	 */
	public function test_visitors_get_local_copy_until_size_is_uploaded( $custom_domain, $cdn ) {
		$this->configure_plugin( array( 'custom_cdn_domain' => $custom_domain ) );
		set_transient( 'bnog_cdn_available', 1 );
		bunny_net_offload_gelform()->url_rewriter->setup_filters();

		$attachment_id = $this->create_attachment();
		$this->fail_uploads_of( self::MEDIUM );
		$this->handler()->sync_attachment( $attachment_id );

		$this->assert_size_urls( $attachment_id, self::LOCAL, $cdn );

		// On an https page, also if the uploads URL is http.
		$_SERVER['HTTPS'] = 'on';
		$src              = wp_get_attachment_image_url( $attachment_id, 'medium' );
		unset( $_SERVER['HTTPS'] );
		$this->assertSame( set_url_scheme( self::LOCAL, 'https' ) . self::MEDIUM, $src );

		// Without a local copy, the CDN is the better guess.
		rename( $this->dir . '/' . self::MEDIUM, $this->dir . '/retry-moved.jpg' );
		$this->assert_size_urls( $attachment_id, $cdn, $cdn );
		rename( $this->dir . '/retry-moved.jpg', $this->dir . '/' . self::MEDIUM );

		$this->http_response_code = 200;
		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );
		$this->assert_size_urls( $attachment_id, $cdn, $cdn );
	}

	/**
	 * Check the URLs of the medium size and of the main file wherever they are output.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $medium        Expected folder URL of the medium size.
	 * @param string $main          Expected folder URL of the main file.
	 */
	private function assert_size_urls( $attachment_id, $medium, $main ) {
		$medium .= self::MEDIUM;
		$main   .= self::MAIN;

		$this->assertSame( $medium, wp_get_attachment_image_url( $attachment_id, 'medium' ) );
		$this->assertSame( $main, wp_get_attachment_image_url( $attachment_id, 'full' ) );

		$js = wp_prepare_attachment_for_js( $attachment_id );
		$this->assertSame( $medium, $js['sizes']['medium']['url'] );
		$this->assertSame( $main, $js['url'] );

		$content = sprintf(
			'<img class="wp-image-%1$d" src="%2$s" width="300" height="225"> <a href="%2$s">Medium</a> <a href="%3$s">Full</a>',
			$attachment_id,
			self::LOCAL . self::MEDIUM,
			self::LOCAL . self::MAIN
		);

		foreach ( array( wp_get_attachment_image( $attachment_id, 'medium' ), apply_filters( 'the_content', $content ) ) as $html ) {
			$this->assertStringContainsString( 'src="' . $medium . '"', $html );
			$this->assertStringContainsString( 'srcset="', $html );
			$this->assertStringContainsString( $medium . ' 300w', $html );
			$this->assertStringContainsString( $main . ' 640w', $html );
		}

		$this->assertStringContainsString( 'href="' . $medium . '"', $html );
		$this->assertStringContainsString( 'href="' . $main . '"', $html );
	}
}

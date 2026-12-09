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
	const LARGER = 'retry-photo-400x300.jpg'; // The medium size, after changing its dimensions.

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

		$this->generate_sizes( $attachment_id, false );

		$this->assertFileExists( $this->dir . '/' . self::THUMB );
		$this->assertFileExists( $this->dir . '/' . self::MEDIUM );

		return $attachment_id;
	}

	/**
	 * Make the sizes as WordPress does for new uploads and regenerated thumbnails.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $upload        Whether the plugin uploads them.
	 */
	private function generate_sizes( $attachment_id, $upload = true ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		if ( ! $upload ) {
			remove_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10 );
		}
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, get_attached_file( $attachment_id ) ) );
		if ( ! $upload ) {
			add_filter( 'wp_generate_attachment_metadata', array( $this->handler(), 'process_thumbnails' ), 10, 3 );
		}
	}

	/**
	 * Upload all files of an attachment through one of the two code paths.
	 *
	 * @param string $how           'generate' or 'sync'.
	 * @param int    $attachment_id Attachment ID.
	 */
	private function upload( $how, $attachment_id ) {
		if ( 'generate' === $how ) {
			$this->handler()->process_thumbnails( wp_get_attachment_metadata( $attachment_id ), $attachment_id );
		} else {
			$this->handler()->sync_attachment( $attachment_id );
		}
	}

	/**
	 * Rewrite URLs as on a site with a working CDN.
	 *
	 * @param array $config Config values.
	 */
	private function rewrite_urls( $config = array() ) {
		$this->configure_plugin( $config );
		set_transient( 'bnog_cdn_available', 1 );
		bunny_net_offload_gelform()->url_rewriter->setup_filters();
	}

	/**
	 * Names of the files recorded as failed.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	private function failed_files( $attachment_id ) {
		return array_map( 'wp_basename', get_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META ) );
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

	public function data_upload_paths() {
		return array(
			'thumbnail generation' => array( 'generate' ),
			'sync'                 => array( 'sync' ),
		);
	}

	/**
	 * Core builds the video's URL from the folder of the GIF's URL, which is on the CDN.
	 *
	 * @dataProvider data_upload_paths
	 *
	 * @param string $how What uploads the files.
	 */
	public function test_failed_gif_video_is_served_locally_and_retried( $how ) {
		$this->rewrite_urls( array( 'sync_all_files' => false ) );
		$attachment_id = $this->create_attachment();
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		copy( $this->dir . '/' . self::MAIN, $this->dir . '/retry-video.mp4' );
		wp_update_attachment_metadata( $attachment_id, $metadata + array( 'animated_video' => 'retry-video.mp4' ) );
		$this->fail_uploads_of( 'retry-video.mp4' );

		$this->upload( $how, $attachment_id );

		$this->assertSame( 1, $this->handler()->get_unsynced_count() );
		$this->assertSame( array( 'retry-video.mp4' ), $this->failed_files( $attachment_id ) );
		$this->assertStringContainsString(
			'<video src="' . self::LOCAL . 'retry-video.mp4">',
			apply_filters( 'the_content', '<video src="' . self::CDN . 'retry-video.mp4"></video>' )
		);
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

	/**
	 * Media translation plugins create several attachments with the same files. Here the
	 * other one still counts as synced.
	 *
	 * @testWith ["retry-photo-150x150.jpg"]
	 *           ["retry-photo.jpg"]
	 *
	 * @param string $file File whose upload fails.
	 */
	public function test_delete_local_files_keeps_files_that_failed_for_a_translation( $file ) {
		$attachment_id = $this->create_attachment();
		$translation   = $this->create_attachment();
		$this->handler()->sync_attachment( $attachment_id );
		$this->handler()->sync_attachment( $translation );
		$this->fail_uploads_of( $file );
		$this->generate_sizes( $attachment_id );

		$this->assertSame( 'skipped', $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $translation ) );
		$this->assertFileExists( $this->dir . '/' . $file );

		$this->http_response_code = 200;
		$this->handler()->sync_attachment( $attachment_id );
		$this->assertTrue( $this->invoke_private( $this->handler(), 'delete_local_attachment_files', $translation ) );
	}

	public function data_errors_in_a_row() {
		return array(
			'main file uploaded'                => array( true, self::THUMB, 1 ),
			'nothing uploaded'                  => array( true, '', BNOG_Media_Handler::MAX_ERRORS ),
			'only sizes left, one uploaded'     => array( false, self::THUMB, 1 ),
			'only sizes left, nothing uploaded' => array( false, '', BNOG_Media_Handler::MAX_ERRORS ),
		);
	}

	/**
	 * Many images with, for example, an unreadable size must not pause every sync at the
	 * same place. An outage must.
	 *
	 * @dataProvider data_errors_in_a_row
	 *
	 * @param bool   $has_main_file Whether the main file exists locally.
	 * @param string $file          File whose upload fails, or empty for all.
	 * @param int    $errors        Expected number of errors in a row.
	 */
	public function test_only_syncs_without_any_upload_count_as_errors_in_a_row( $has_main_file, $file, $errors ) {
		$attachment_id = $this->create_attachment();
		if ( ! $has_main_file ) {
			update_post_meta( $attachment_id, '_bnog_cdn_url', self::CDN . self::MAIN );
			unlink( $this->dir . '/' . self::MAIN );
		}
		if ( $file ) {
			$this->fail_uploads_of( $file );
		} else {
			$this->http_response_code = 403;
		}

		update_option( BNOG_Media_Handler::QUEUE_OPTION, array( $attachment_id ) );
		update_option(
			BNOG_Media_Handler::STATUS_OPTION,
			array(
				'running' => true,
				'errors'  => BNOG_Media_Handler::MAX_ERRORS - 1,
			)
		);
		$this->run_queue( $attachment_id );

		$status = get_option( BNOG_Media_Handler::STATUS_OPTION );
		$this->assertSame( $errors, $status['errors'] );
		$this->assertSame( 1 === $errors, $status['running'] );
		$this->assertSame( array( $attachment_id => 1 ), $status['attempts'] );
	}

	/**
	 * Every page loads the list, so regenerating a library during an outage must not fill it.
	 */
	public function test_outage_leaves_list_of_failed_files_alone() {
		$attachment_id = $this->create_attachment();
		$this->fail_uploads_of( self::THUMB );
		$this->generate_sizes( $attachment_id );
		$this->http_response_code = 403;

		$this->generate_sizes( $attachment_id );

		$this->assertSame( array( self::THUMB ), $this->failed_files( $attachment_id ) );
	}

	public function test_number_of_failed_files_loaded_is_limited() {
		global $wpdb;
		$rows = array_fill( 0, BNOG_URL_Rewriter::MAX_FAILED_FILES + 1, "(1, '" . BNOG_Media_Handler::FAILED_FILE_META . "', UUID())" );
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $rows ) );

		$this->assertCount( BNOG_URL_Rewriter::MAX_FAILED_FILES, $this->invoke_private( bunny_net_offload_gelform()->url_rewriter, 'get_failed_files' ) );
	}

	/**
	 * Conversion renames the file in posts, also where they have its CDN URL.
	 *
	 * @testWith [""]
	 *           ["cdn.example.com"]
	 *
	 * @param string $custom_domain Custom CDN domain.
	 */
	public function test_cdn_urls_in_content_of_failed_converted_size_become_local( $custom_domain ) {
		$this->rewrite_urls(
			array(
				'convert_png_to_jpg' => true,
				'custom_cdn_domain'  => $custom_domain,
			)
		);
		imagepng( imagecreatetruecolor( 640, 480 ), $this->dir . '/retry-png.png' );
		$attachment_id = self::factory()->attachment->create_object( '2026/12/retry-png.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$this->generate_sizes( $attachment_id );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<a href="' . self::CDN . 'retry-png-150x150.png">1</a> <a href="https://cdn.example.com/wp-content/uploads/2026/12/retry-png-150x150.png?x=1">2</a> <a href="' . self::CDN . 'retry-png.png">3</a>' )
		);

		$this->http_response_code = function ( $url, $args ) {
			return 'PUT' === $args['method'] && false !== strpos( $url, 'retry-png-150x150' ) ? 403 : 200;
		};
		$this->assertWPError( $this->handler()->sync_attachment( $attachment_id, true ) );

		$thumb   = wp_get_attachment_metadata( $attachment_id )['sizes']['thumbnail']['file'];
		$content = get_post( $post_id )->post_content;
		$this->assertStringEndsWith( '.jpg', $thumb );
		$this->assertStringContainsString( self::CDN . $thumb, $content );

		$html = apply_filters( 'the_content', $content );
		$this->assertStringContainsString( 'href="' . self::LOCAL . $thumb . '">1', $html );
		$this->assertSame( (bool) $custom_domain, false !== strpos( $html, 'href="' . self::LOCAL . $thumb . '?x=1">2' ) );
		$this->assertStringContainsString( 'href="' . self::CDN . 'retry-png.jpg">3', $html );
	}

	public function data_other_hosts() {
		return array(
			'old domain'   => array( 'https://old.example.com' ),
			'relative URL' => array( '' ),
		);
	}

	/**
	 * Images with a wp-image class are rewritten on any host, also while a size is waiting.
	 *
	 * @dataProvider data_other_hosts
	 *
	 * @param string $host Scheme and host in the content.
	 */
	public function test_failed_size_does_not_stop_rewriting_of_urls_on_other_hosts( $host ) {
		$this->rewrite_urls();
		$attachment_id = $this->create_attachment();
		$this->fail_uploads_of( self::MEDIUM );
		$this->handler()->sync_attachment( $attachment_id );

		$urls = array(
			self::MAIN   => self::CDN . self::MAIN,
			self::THUMB  => self::CDN . self::THUMB,
			self::MEDIUM => self::LOCAL . self::MEDIUM,
		);

		foreach ( $urls as $file => $expected ) {
			$url = $host . '/wp-content/uploads/2026/12/' . $file;

			$html = apply_filters( 'the_content', '<img class="wp-image-' . $attachment_id . '" src="' . $url . '">' );
			$this->assertStringContainsString( ' src="' . $expected . '"', $html );
			if ( self::THUMB !== $file ) { // Cropped, so it has no srcset.
				$this->assertMatchesRegularExpression( '/ srcset="(?:[^"]*, )?' . preg_quote( $expected, '/' ) . ' \d+w/', $html );
			}
			$this->assertSame( $expected, apply_filters( 'theme_mod_header_image', $url ) );
		}

		// The same path on another site, without anything that ties it to the attachment.
		$external = '<a href="https://other.example.com/wp-content/uploads/2026/12/' . self::MEDIUM . '">Photo</a>';
		$this->assertStringContainsString( $external, apply_filters( 'the_content', $external ) );
	}

	/**
	 * After a failed main file, the CDN has at most the previous version of the image.
	 */
	public function test_relative_url_stays_local_if_main_file_failed() {
		$this->rewrite_urls();
		$attachment_id = $this->create_attachment();
		$this->handler()->sync_attachment( $attachment_id );
		update_option( 'medium_size_w', 400 );
		update_option( 'medium_size_h', 400 );
		$this->http_response_code = 403;
		$this->generate_sizes( $attachment_id );

		$src = ' src="/wp-content/uploads/2026/12/' . self::LARGER . '"';
		$this->assertStringContainsString( $src, apply_filters( 'the_content', '<img class="wp-image-' . $attachment_id . '"' . $src . '>' ) );
	}

	public function test_failed_file_is_recognised_in_encoded_url() {
		$this->rewrite_urls();
		$name = 'retry-fotó 1-150x150.jpg';
		copy( $this->dir . '/' . self::MAIN, $this->dir . '/' . $name );
		$attachment_id = $this->create_attachment();
		$metadata      = wp_get_attachment_metadata( $attachment_id );

		$metadata['sizes']['thumbnail']['file'] = $name;
		wp_update_attachment_metadata( $attachment_id, $metadata );

		$this->http_response_code = function ( $url ) {
			return false !== strpos( $url, '1-150x150.jpg' ) ? 403 : 200;
		};
		$this->handler()->sync_attachment( $attachment_id );

		$local = '<a href="' . self::LOCAL . rawurlencode( $name ) . '">Photo</a>';
		$cdn   = '<a href="' . self::CDN . rawurlencode( $name ) . '">Photo</a>';
		$this->assertStringContainsString( $local, apply_filters( 'the_content', $local ) );
		$this->assertStringContainsString( $local, apply_filters( 'the_content', $cdn ) );
	}

	public function data_visitors() {
		$data = array();

		foreach ( array( 'generate', 'sync' ) as $how ) {
			foreach ( array( 'first upload', 'uploaded before', 'new dimensions' ) as $history ) {
				$data[ "$how, $history" ]                = array( $how, $history, '', self::CDN );
				$data[ "$how, $history, custom domain" ] = array( $how, $history, 'cdn.example.com', 'https://cdn.example.com/wp-content/uploads/2026/12/' );
			}
		}

		return $data;
	}

	/**
	 * Everything that outputs the failed size must use the local file until it is uploaded.
	 *
	 * @dataProvider data_visitors
	 *
	 * @param string $how           What uploads the files.
	 * @param string $history       What happened before.
	 * @param string $custom_domain Custom CDN domain.
	 * @param string $cdn           URL of the folder on the CDN.
	 */
	public function test_visitors_get_local_copy_until_size_is_uploaded( $how, $history, $custom_domain, $cdn ) {
		$this->rewrite_urls( array( 'custom_cdn_domain' => $custom_domain ) );

		$attachment_id = $this->create_attachment();
		$medium        = self::MEDIUM;
		if ( 'first upload' !== $history ) {
			$this->upload( $how, $attachment_id );
		}
		if ( 'new dimensions' === $history ) {
			update_option( 'medium_size_w', 400 );
			update_option( 'medium_size_h', 400 );
			$this->generate_sizes( $attachment_id, false );
			$medium = self::LARGER;
		}
		$this->fail_uploads_of( $medium );
		$this->upload( $how, $attachment_id );

		$this->assert_size_urls( $attachment_id, self::LOCAL . $medium, $cdn );

		// On an https page, also if the uploads URL is http.
		$_SERVER['HTTPS'] = 'on';
		$src              = wp_get_attachment_image_url( $attachment_id, 'medium' );
		unset( $_SERVER['HTTPS'] );
		$this->assertSame( set_url_scheme( self::LOCAL, 'https' ) . $medium, $src );

		// Without a local copy, the CDN is the better guess.
		rename( $this->dir . '/' . $medium, $this->dir . '/retry-moved.jpg' );
		$this->assertSame( $cdn . $medium, wp_get_attachment_image_url( $attachment_id, 'medium' ) );
		rename( $this->dir . '/retry-moved.jpg', $this->dir . '/' . $medium );

		$this->http_response_code = 200;
		$this->upload( $how, $attachment_id );
		$this->assert_size_urls( $attachment_id, $cdn . $medium, $cdn );
	}

	/**
	 * Check the URLs of the medium size and of the main file wherever they are output.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $medium        Expected URL of the medium size.
	 * @param string $cdn           URL of the folder on the CDN.
	 */
	private function assert_size_urls( $attachment_id, $medium, $cdn ) {
		$main = $cdn . self::MAIN;
		$size = wp_get_attachment_metadata( $attachment_id )['sizes']['medium'];

		$this->assertSame( $medium, wp_get_attachment_image_url( $attachment_id, 'medium' ) );
		$this->assertSame( $medium, wp_get_attachment_image_url( $attachment_id, array( $size['width'], $size['height'] ) ) );
		$this->assertSame( $main, wp_get_attachment_image_url( $attachment_id, 'full' ) );

		$js = wp_prepare_attachment_for_js( $attachment_id );
		$this->assertSame( $medium, $js['sizes']['medium']['url'] );
		$this->assertSame( $main, $js['url'] );

		// Beaver Builder turns that into objects.
		$photo = apply_filters( 'fl_builder_photo_data', json_decode( wp_json_encode( $js ) ), null, '' );
		$this->assertSame( $medium, $photo->sizes->medium->url );
		$this->assertSame( $main, $photo->url );

		$content = sprintf(
			'<img class="wp-image-%1$d" src="%2$s" width="%4$d" height="%5$d"> <a href="%2$s">Medium</a> <a href="%3$s">Full</a>',
			$attachment_id,
			self::LOCAL . $size['file'],
			self::LOCAL . self::MAIN,
			$size['width'],
			$size['height']
		);

		foreach ( array( wp_get_attachment_image( $attachment_id, 'medium' ), apply_filters( 'the_content', $content ) ) as $html ) {
			$this->assertStringContainsString( 'src="' . $medium . '"', $html );
			$this->assertStringContainsString( $medium . ' ' . $size['width'] . 'w', $html );
			$this->assertStringContainsString( $main . ' 640w', $html );
		}

		$this->assertStringContainsString( 'href="' . $medium . '"', $html );
		$this->assertStringContainsString( 'href="' . $main . '"', $html );
	}
}

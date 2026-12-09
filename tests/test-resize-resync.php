<?php
/**
 * End-to-end tests for the "Resize and Compress Files" button.
 *
 * Runs the real path (upload, AJAX handler, queue, image editor, storage upload,
 * purge) against an in-memory Bunny: a storage zone plus an edge cache that keeps
 * serving what it cached until a matching purge arrives.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Resize_Resync extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/';
	const CDN     = 'https://test-zone.b-cdn.net/';

	/**
	 * Files in the fake storage zone: remote path => contents.
	 *
	 * @var string[]
	 */
	private $storage = array();

	/**
	 * Files cached at the fake edge: remote path => contents.
	 *
	 * @var string[]
	 */
	private $edge = array();

	public function set_up() {
		parent::set_up();
		$this->storage            = array();
		$this->edge               = array();
		$this->http_response_code = array( $this, 'fake_bunny' );
		$this->configure_plugin(
			array(
				'max_width'  => 2048,
				'max_height' => 2048,
			)
		);
	}

	public function tear_down() {
		$this->remove_added_uploads();
		unset( $_POST['nonce'] );
		parent::tear_down();
	}

	/**
	 * Apply storage writes and purges to the in-memory zone.
	 *
	 * @param string $url  Request URL.
	 * @param array  $args Request args.
	 * @return int HTTP status code.
	 */
	public function fake_bunny( $url, $args ) {
		if ( 0 === strpos( $url, self::STORAGE ) ) {
			$path = substr( $url, strlen( self::STORAGE ) );
			if ( 'PUT' === $args['method'] ) {
				$this->storage[ $path ] = $args['body'];
			} elseif ( 'DELETE' === $args['method'] ) {
				unset( $this->storage[ $path ] );
			}
		} elseif ( 0 === strpos( $url, BNOG_Bunny_API::API_BASE . '/purge?' ) ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$target = substr( $query['url'], strlen( self::CDN ) );
			foreach ( array_keys( $this->edge ) as $path ) {
				$matches = '*' === substr( $target, -1 )
					? 0 === strpos( $path, substr( $target, 0, -1 ) )
					: $path === $target;
				if ( $matches ) {
					unset( $this->edge[ $path ] );
				}
			}
		}

		return 200;
	}

	/**
	 * What a visitor gets for a CDN URL: the cached copy, else the stored file.
	 *
	 * @param string $url CDN URL.
	 * @return string File contents.
	 */
	private function visit( $url ) {
		$this->assertStringStartsWith( self::CDN, $url );
		$path = substr( $url, strlen( self::CDN ) );

		if ( ! isset( $this->edge[ $path ] ) ) {
			$this->assertArrayHasKey( $path, $this->storage, "$path is missing from storage" );
			$this->edge[ $path ] = $this->storage[ $path ];
		}

		return $this->edge[ $path ];
	}

	/**
	 * Upload a file, sync it and load every URL so the edge has it cached.
	 *
	 * @param string $file Source file.
	 * @return int Attachment ID.
	 */
	private function upload_sync_and_cache( $file ) {
		$attachment_id = self::factory()->attachment->create_upload_object( $file );
		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id ) );

		foreach ( $this->cdn_urls( $attachment_id ) as $url ) {
			$this->visit( $url );
		}

		return $attachment_id;
	}

	/**
	 * CDN URLs of the main file and every generated size.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[] Size name (or "full") => URL.
	 */
	private function cdn_urls( $attachment_id ) {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$urls     = array( 'full' => get_post_meta( $attachment_id, '_bnog_cdn_url', true ) );

		foreach ( array_keys( $metadata['sizes'] ) as $size ) {
			$urls[ $size ] = get_post_meta( $attachment_id, '_bnog_cdn_url_' . $size, true );
		}

		return $urls;
	}

	/**
	 * Click "Resize and Compress Files" as an admin, then run the queue.
	 *
	 * @param array $config Config overrides in effect for the run.
	 */
	private function resize_and_resync( $config ) {
		$this->configure_plugin( $config );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nonce'] = wp_create_nonce( 'bnog_admin_nonce' );

		$die = function () {
			return function () {
				throw new WPDieException( 'done' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die );

		ob_start();
		try {
			( new BNOG_Admin() )->ajax_resize_compress_files();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$response = json_decode( ob_get_clean(), true );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die );
		}

		$this->assertTrue( $response['success'] );
		$this->assertNotFalse( wp_next_scheduled( 'bnog_process_queue' ) );

		do_action( 'bnog_process_queue' );

		$this->assertSame( array(), get_option( 'bnog_upload_queue' ) );
		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 0, $status['errors'] );
	}

	/**
	 * Assert visitors get the current local file, at the size in the metadata,
	 * and within the limit, for the main image and every generated size.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $max           Maximum width and height.
	 */
	private function assert_visitors_get_resized_files( $attachment_id, $max ) {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$main     = get_attached_file( $attachment_id );

		foreach ( $this->cdn_urls( $attachment_id ) as $size => $url ) {
			$expected = 'full' === $size ? $metadata : $metadata['sizes'][ $size ];
			$local    = 'full' === $size ? $main : dirname( $main ) . '/' . $expected['file'];
			$served   = $this->visit( $url );
			$info     = getimagesizefromstring( $served );

			$this->assertSame( basename( $local ), basename( $url ), "$size URL" );
			$this->assertSame( md5_file( $local ), md5( $served ), "$size is stale at the edge" );
			$this->assertSame( array( $expected['width'], $expected['height'] ), array( $info[0], $info[1] ), "$size dimensions" );
			$this->assertLessThanOrEqual( $max, max( $info[0], $info[1] ), "$size was not resized" );
		}
	}

	public function test_resized_jpeg_and_sizes_replace_cached_copies() {
		$attachment_id = $this->upload_sync_and_cache( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertArrayHasKey( 'medium', wp_get_attachment_metadata( $attachment_id )['sizes'] );

		$this->resize_and_resync( array( 'max_width' => 200, 'max_height' => 200 ) );

		$this->assert_visitors_get_resized_files( $attachment_id, 200 );
	}

	public function test_resized_scaled_image_replaces_cached_copies() {
		$threshold = function () {
			return 500;
		};
		add_filter( 'big_image_size_threshold', $threshold );
		$attachment_id = $this->upload_sync_and_cache( DIR_TESTDATA . '/images/canola.jpg' );
		remove_filter( 'big_image_size_threshold', $threshold );
		$this->assertStringContainsString( '-scaled.jpg', get_attached_file( $attachment_id ) );

		$this->resize_and_resync( array( 'max_width' => 200, 'max_height' => 200 ) );

		$this->assert_visitors_get_resized_files( $attachment_id, 200 );
	}

	public function test_png_converted_to_jpeg_is_served_from_new_urls() {
		$png   = get_temp_dir() . 'bnog-opaque.png';
		$image = imagecreatetruecolor( 640, 480 );
		imagefilledrectangle( $image, 100, 100, 400, 300, imagecolorallocate( $image, 200, 80, 20 ) );
		imagepng( $image, $png );
		$attachment_id = $this->upload_sync_and_cache( $png );
		unlink( $png );

		$this->resize_and_resync( array( 'max_width' => 200, 'max_height' => 200, 'convert_png_to_jpg' => true ) );

		$this->assertSame( 'image/jpeg', get_post_mime_type( $attachment_id ) );
		$this->assertStringEndsWith( '.jpg', get_attached_file( $attachment_id ) );
		$this->assert_visitors_get_resized_files( $attachment_id, 200 );
	}
}

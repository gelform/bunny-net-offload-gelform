<?php
/**
 * Tests syncing attachments where several image sizes share one file.
 *
 * WordPress names size files by dimensions, so two registered sizes with the
 * same dimensions point at the same photo-WxH file.
 *
 * Regression: PNG-to-JPEG conversion deleted the shared PNG while handling the
 * first size, so the second was skipped and kept naming the deleted file.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Shared_Sizes extends BNOG_Unit_Test_Case {

	const CDN = 'https://test-zone.b-cdn.net/wp-content/uploads/';

	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		add_image_size( 'bnog_first', 360, 240, true );
		add_image_size( 'bnog_second', 360, 240, true );
		$this->configure_plugin();
	}

	public function tear_down() {
		remove_image_size( 'bnog_first' );
		remove_image_size( 'bnog_second' );
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Upload an opaque 900x600 PNG through WordPress, with conversion off, as on
	 * a site that enables it later. Forgets the requests made by the upload.
	 *
	 * @return int Attachment ID.
	 */
	private function upload_png() {
		$image = imagecreatetruecolor( 900, 600 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 255, 0, 0 ) );
		$temp = wp_tempnam( 'bnog-shared' );
		imagepng( $image, $temp );
		if ( PHP_VERSION_ID < 80000 ) { imagedestroy( $image ); } // No-op (and deprecated) since PHP 8.0.

		$attachment_id = media_handle_sideload(
			array(
				'name'     => 'bnog-shared.png',
				'tmp_name' => $temp,
			)
		);
		$this->assertIsInt( $attachment_id );

		$sizes = wp_get_attachment_metadata( $attachment_id )['sizes'];
		$this->assertStringEndsWith( '-360x240.png', $sizes['bnog_first']['file'] );
		$this->assertSame( $sizes['bnog_first']['file'], $sizes['bnog_second']['file'], 'Both sizes should share one file.' );

		$this->http_requests = array();

		return $attachment_id;
	}

	/**
	 * Assert that every size names an existing JPEG, with matching dimensions and CDN URL.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function assert_sizes_converted( $attachment_id ) {
		$dir        = dirname( get_attached_file( $attachment_id ) );
		$remote_dir = dirname( get_post_meta( $attachment_id, '_wp_attached_file', true ) );

		foreach ( wp_get_attachment_metadata( $attachment_id )['sizes'] as $name => $size ) {
			$this->assertStringEndsWith( '.jpg', $size['file'], $name );
			$this->assertFileExists( $dir . '/' . $size['file'], $name );
			$this->assertSame( 'image/jpeg', $size['mime-type'], $name );

			$actual = wp_getimagesize( $dir . '/' . $size['file'] );
			$this->assertSame( array( $actual[0], $actual[1] ), array( $size['width'], $size['height'] ), $name );

			$this->assertSame(
				self::CDN . $remote_dir . '/' . $size['file'],
				get_post_meta( $attachment_id, '_bnog_cdn_url_' . $name, true ),
				$name
			);
		}
	}

	/**
	 * Assert that the sync uploaded the main file and each distinct size file once.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function assert_each_file_uploaded_once( $attachment_id ) {
		$expected   = array_unique( wp_list_pluck( wp_get_attachment_metadata( $attachment_id )['sizes'], 'file' ) );
		$expected[] = basename( get_attached_file( $attachment_id ) );

		$this->assertEqualsCanonicalizing(
			array_values( $expected ),
			array_map( 'basename', $this->requested_urls( 'PUT' ) )
		);
	}

	public function test_png_conversion_updates_every_size_sharing_the_file() {
		$attachment_id = $this->upload_png();
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );

		add_filter( 'bnog_replaced_file_grace_period', '__return_zero' );

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id, true ) );

		$this->assert_sizes_converted( $attachment_id );
		$this->assert_each_file_uploaded_once( $attachment_id );
		$this->assertEmpty( $this->requested_urls( 'DELETE' ), 'Old PNGs stay on the CDN until the cleanup.' );

		// Each old PNG is deleted once, also the one the sizes share.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ); // As in a new cron request.
		bunny_net_offload_gelform()->media_handler->delete_replaced_files();
		$this->assertEqualsCanonicalizing(
			array( 'bnog-shared.png', 'bnog-shared-150x150.png', 'bnog-shared-300x200.png', 'bnog-shared-768x512.png', 'bnog-shared-360x240.png' ),
			array_map( 'basename', $this->requested_urls( 'DELETE' ) )
		);
	}

	/**
	 * A max width below the shared size also changes its dimensions.
	 */
	public function test_png_conversion_with_resize_updates_shared_dimensions() {
		$attachment_id = $this->upload_png();
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'max_width'          => 330,
			)
		);

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id, true ) );

		$this->assert_sizes_converted( $attachment_id );
		$sizes = wp_get_attachment_metadata( $attachment_id )['sizes'];
		$this->assertSame( 330, $sizes['bnog_first']['width'] );
		$this->assertSame( 330, $sizes['bnog_second']['width'] );
	}

	public function test_plain_sync_uploads_shared_file_once_and_keeps_metadata() {
		$attachment_id = $this->upload_png();
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		$cdn_url       = get_post_meta( $attachment_id, '_bnog_cdn_url_bnog_first', true );
		delete_post_meta( $attachment_id, '_bnog_cdn_url_bnog_first' );
		delete_post_meta( $attachment_id, '_bnog_cdn_url_bnog_second' );

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id ) );

		$this->assertSame( $metadata, wp_get_attachment_metadata( $attachment_id ) );
		$this->assertStringEndsWith( '-360x240.png', $cdn_url );
		$this->assertSame( $cdn_url, get_post_meta( $attachment_id, '_bnog_cdn_url_bnog_first', true ) );
		$this->assertSame( $cdn_url, get_post_meta( $attachment_id, '_bnog_cdn_url_bnog_second', true ) );
		$this->assert_each_file_uploaded_once( $attachment_id );
	}
}

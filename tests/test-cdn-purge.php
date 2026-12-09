<?php
/**
 * Tests that deleting or re-syncing an attachment purges its CDN edge cache (v1.0.22).
 *
 * Regression: deleting an attachment and re-uploading a file with the same name
 * served the old cached file from the pull zone until TTL expiry.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_CDN_Purge extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';
	const CDN     = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';

	/**
	 * Local files created by a test, removed in tear_down.
	 *
	 * @var string[]
	 */
	private $created_files = array();

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
	}

	public function tear_down() {
		foreach ( $this->created_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * Create an attachment record for uploads/2026/12/$file with the given metadata.
	 *
	 * @param string $file     Main file name (e.g. photo-scaled.jpg).
	 * @param array  $metadata Extra attachment metadata.
	 * @return int Attachment ID.
	 */
	private function create_attachment( $file, $metadata = array() ) {
		$attachment_id = self::factory()->attachment->create_object(
			'2026/12/' . $file,
			0,
			array( 'post_mime_type' => 'image/jpeg' )
		);

		wp_update_attachment_metadata( $attachment_id, array_merge( array( 'file' => '2026/12/' . $file ), $metadata ) );

		return $attachment_id;
	}

	/**
	 * The purge URLs sent, decoded from the url= query parameter.
	 *
	 * @return string[]
	 */
	private function purged_urls() {
		$urls = array();

		foreach ( $this->requested_urls( 'POST', BNOG_Bunny_API::API_BASE . '/purge' ) as $request_url ) {
			parse_str( (string) wp_parse_url( $request_url, PHP_URL_QUERY ), $query );
			$urls[] = $query['url'];
		}

		return $urls;
	}

	public function test_delete_removes_files_from_storage_and_purges_once_with_wildcard() {
		$attachment_id = $this->create_attachment(
			'photo.jpg',
			array(
				'sizes' => array(
					'thumbnail' => array( 'file' => 'photo-150x150.jpg' ),
					'medium'    => array( 'file' => 'photo-300x200.jpg' ),
				),
			)
		);
		update_post_meta( $attachment_id, '_bnog_synced', true );

		wp_delete_attachment( $attachment_id, true );

		$this->assertEqualsCanonicalizing(
			array( self::STORAGE . 'photo.jpg', self::STORAGE . 'photo-150x150.jpg', self::STORAGE . 'photo-300x200.jpg' ),
			$this->requested_urls( 'DELETE' )
		);
		$this->assertSame( array( self::CDN . 'photo*' ), $this->purged_urls() );
		$this->assertStringEndsWith( '&async=true', $this->requested_urls( 'POST', '/purge' )[0] );
	}

	/**
	 * For a -scaled image the wildcard is built from the original's stem, so it
	 * covers photo-scaled.jpg and photo-WxH.jpg alike.
	 */
	public function test_delete_of_scaled_image_purges_original_stem() {
		$attachment_id = $this->create_attachment( 'photo-scaled.jpg', array( 'original_image' => 'photo.jpg' ) );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( array( self::CDN . 'photo*' ), $this->purged_urls() );
	}

	/**
	 * A failing purge must not stop handle_delete() from finishing its cleanup.
	 * Calls the handler directly: wp_delete_attachment() removes the meta itself,
	 * which would hide an early return.
	 */
	public function test_delete_cleanup_continues_when_purge_fails() {
		$attachment_id = $this->create_attachment( 'photo.jpg' );
		update_post_meta( $attachment_id, '_bnog_synced', true );
		update_post_meta( $attachment_id, '_bnog_cdn_url', self::CDN . 'photo.jpg' );
		update_post_meta( $attachment_id, '_bnog_cdn_url_thumbnail', self::CDN . 'photo-150x150.jpg' );

		$this->http_response_code = function ( $url ) {
			return false !== strpos( $url, '/purge' ) ? 401 : 200;
		};

		bunny_net_offload_gelform()->media_handler->handle_delete( $attachment_id );

		$this->assertCount( 1, $this->purged_urls() );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_cdn_url', true ) );
		wp_cache_delete( $attachment_id, 'post_meta' ); // The size meta is removed with raw SQL.
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_cdn_url_thumbnail', true ) );
	}

	public function test_delete_when_not_configured_makes_no_requests() {
		delete_option( 'bnog_config' );
		$attachment_id = $this->create_attachment( 'photo.jpg' );

		wp_delete_attachment( $attachment_id, true );

		$this->assertEmpty( $this->http_requests );
	}

	/**
	 * Copy a real JPEG into uploads/2026/12 and create its attachment.
	 *
	 * @return int Attachment ID.
	 */
	private function create_attachment_with_file() {
		$dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $dir );
		copy( DIR_TESTDATA . '/images/canola.jpg', $dir . '/canola.jpg' );
		$this->created_files[] = $dir . '/canola.jpg';

		return $this->create_attachment( 'canola.jpg' );
	}

	public function test_first_sync_does_not_purge() {
		$attachment_id = $this->create_attachment_with_file();

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertSame( array( self::STORAGE . 'canola.jpg' ), $this->requested_urls( 'PUT' ) );
		$this->assertEmpty( $this->purged_urls() );
	}

	/**
	 * Resize & re-sync overwrites the same remote path, so the edge must be purged.
	 */
	public function test_resync_of_synced_attachment_purges() {
		$attachment_id = $this->create_attachment_with_file();
		update_post_meta( $attachment_id, '_bnog_synced', true );

		$this->assertTrue( $this->handler()->sync_attachment( $attachment_id ) );

		$this->assertSame( array( self::STORAGE . 'canola.jpg' ), $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( self::CDN . 'canola*' ), $this->purged_urls() );
	}

	/**
	 * Media handler instance.
	 *
	 * @return BNOG_Media_Handler
	 */
	private function handler() {
		return bunny_net_offload_gelform()->media_handler;
	}
}

<?php
/**
 * Tests that regenerating a synced attachment's metadata purges its CDN edge cache.
 *
 * Regression: thumbnail regeneration and in-place file replacement overwrite the
 * same remote paths, but the pull zone kept serving the old cached files.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Regenerate_Purge extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';
	const CDN     = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
	}

	public function tear_down() {
		foreach ( glob( wp_upload_dir()['basedir'] . '/2026/12/regen-*' ) as $file ) {
			unlink( $file );
		}
		parent::tear_down();
	}

	/**
	 * Put a file in uploads/2026/12 and create its attachment, without metadata.
	 *
	 * @param string $name      File name; must start with "regen-" to be cleaned up.
	 * @param string $mime_type MIME type.
	 * @return int Attachment ID.
	 */
	private function create_attachment( $name = 'regen-photo.jpg', $mime_type = 'image/jpeg' ) {
		$dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $dir );

		if ( 'image/jpeg' === $mime_type ) {
			copy( DIR_TESTDATA . '/images/canola.jpg', $dir . '/' . $name );
		} else {
			file_put_contents( $dir . '/' . $name, 'test' );
		}

		return self::factory()->attachment->create_object( '2026/12/' . $name, 0, array( 'post_mime_type' => $mime_type ) );
	}

	/**
	 * Generate and save metadata as core does, starting from a clean request log.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array The generated metadata.
	 */
	private function generate_metadata( $attachment_id ) {
		$this->http_requests = array();

		$file     = wp_get_original_image_path( $attachment_id );
		$metadata = wp_generate_attachment_metadata( $attachment_id, $file ? $file : get_attached_file( $attachment_id ) );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return $metadata;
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

	public function test_first_upload_does_not_purge() {
		$attachment_id = $this->create_attachment();

		$this->generate_metadata( $attachment_id );

		$this->assertContains( self::STORAGE . 'regen-photo.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertContains( self::STORAGE . 'regen-photo-150x150.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );
		$this->assertEmpty( $this->purged_urls() );
	}

	public function test_regenerating_synced_attachment_purges_once_after_uploads() {
		$attachment_id = $this->create_attachment();
		$this->generate_metadata( $attachment_id );

		$this->generate_metadata( $attachment_id );

		$this->assertContains( self::STORAGE . 'regen-photo.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertContains( self::STORAGE . 'regen-photo-150x150.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );

		// Purging before the last upload could re-cache an old file.
		$last_request = end( $this->http_requests );
		$this->assertStringContainsString( '/purge?', $last_request['url'] );
	}

	/**
	 * Sizes are named after the original (photo-150x150.jpg), not photo-scaled.jpg,
	 * so the wildcard must come from original_image in the metadata being filtered.
	 */
	public function test_regenerating_scaled_image_purges_original_stem() {
		add_filter(
			'big_image_size_threshold',
			function () {
				return 400;
			}
		);
		$attachment_id = $this->create_attachment();
		$this->generate_metadata( $attachment_id );

		$metadata = $this->generate_metadata( $attachment_id );

		$this->assertSame( 'regen-photo.jpg', $metadata['original_image'] );
		$this->assertContains( self::STORAGE . 'regen-photo-scaled.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );
	}

	/**
	 * Upload as -scaled, then regenerate without scaling. Core drops original_image
	 * from the metadata but leaves photo-scaled.jpg as the attached file.
	 *
	 * @return int Attachment ID.
	 */
	private function create_attachment_no_longer_scaled() {
		$threshold = function () {
			return 400;
		};

		add_filter( 'big_image_size_threshold', $threshold );
		$attachment_id = $this->create_attachment();
		$this->generate_metadata( $attachment_id );
		remove_filter( 'big_image_size_threshold', $threshold );

		$metadata = $this->generate_metadata( $attachment_id );

		$this->assertArrayNotHasKey( 'original_image', $metadata );
		$this->assertStringEndsWith( '/regen-photo-scaled.jpg', get_attached_file( $attachment_id ) );

		return $attachment_id;
	}

	public function test_regenerating_without_scaling_still_purges_original_stem() {
		$this->create_attachment_no_longer_scaled();

		$this->assertContains( self::STORAGE . 'regen-photo-150x150.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );
	}

	public function test_deleting_attachment_no_longer_scaled_purges_original_stem() {
		$attachment_id       = $this->create_attachment_no_longer_scaled();
		$this->http_requests = array();

		wp_delete_attachment( $attachment_id, true );

		$this->assertContains( self::STORAGE . 'regen-photo-150x150.jpg', $this->requested_urls( 'DELETE' ) );
		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );
	}

	public function test_deleting_rotated_image_without_original_image_purges_original_stem() {
		$attachment_id = $this->create_attachment( 'regen-photo-rotated.jpg' );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );
	}

	/**
	 * _bnog_synced is only set when the main file uploads, but sizes uploaded
	 * without it are on the CDN too.
	 */
	public function test_regenerating_purges_when_only_sizes_were_uploaded_before() {
		$attachment_id            = $this->create_attachment();
		$this->http_response_code = function ( $url ) {
			return self::STORAGE . 'regen-photo.jpg' === $url ? 401 : 200;
		};
		$this->generate_metadata( $attachment_id );
		$this->assertEmpty( $this->purged_urls() );
		$this->assertEmpty( get_post_meta( $attachment_id, '_bnog_synced', true ) );

		$this->http_response_code = 200;
		$this->generate_metadata( $attachment_id );

		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );
	}

	/**
	 * The sizes that did upload were overwritten, so the edge is stale for them.
	 */
	public function test_purges_when_only_some_uploads_succeed() {
		$attachment_id = $this->create_attachment();
		$this->generate_metadata( $attachment_id );

		$this->http_response_code = function ( $url ) {
			return self::STORAGE . 'regen-photo.jpg' === $url ? 401 : 200;
		};
		$this->generate_metadata( $attachment_id );

		$this->assertSame( array( self::CDN . 'regen-photo*' ), $this->purged_urls() );
	}

	public function test_does_not_purge_when_every_upload_fails() {
		$attachment_id = $this->create_attachment();
		$this->generate_metadata( $attachment_id );

		$this->http_response_code = 401;
		$this->generate_metadata( $attachment_id );

		$this->assertNotEmpty( $this->requested_urls( 'PUT' ) );
		$this->assertEmpty( $this->purged_urls() );
	}

	public function test_failed_purge_does_not_change_metadata() {
		$attachment_id = $this->create_attachment();
		$expected      = $this->generate_metadata( $attachment_id );

		$this->http_response_code = function ( $url ) {
			return false !== strpos( $url, '/purge' ) ? 401 : 200;
		};

		$this->assertSame( $expected, $this->generate_metadata( $attachment_id ) );
		$this->assertCount( 1, $this->purged_urls() );
	}

	public function test_regenerating_synced_non_image_purges_when_syncing_all_files() {
		$this->configure_plugin( array( 'sync_all_files' => true ) );
		$attachment_id = $this->create_attachment( 'regen-notes.txt', 'text/plain' );

		$this->generate_metadata( $attachment_id );
		$this->assertSame( array( self::STORAGE . 'regen-notes.txt' ), $this->requested_urls( 'PUT' ) );
		$this->assertEmpty( $this->purged_urls() );

		$this->generate_metadata( $attachment_id );
		$this->assertSame( array( self::CDN . 'regen-notes*' ), $this->purged_urls() );
	}

	public function test_regenerating_non_image_makes_no_requests_when_syncing_images_only() {
		$attachment_id = $this->create_attachment( 'regen-notes.txt', 'text/plain' );
		update_post_meta( $attachment_id, '_bnog_synced', true );

		$this->generate_metadata( $attachment_id );

		$this->assertEmpty( $this->http_requests );
	}

	/**
	 * Core fires the filter a second time, with the 'update' context, when it adds
	 * missing sizes. WP 7.1+ does so for every new upload processed in the browser.
	 */
	public function test_adding_missing_sizes_does_not_purge() {
		add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
		$attachment_id = $this->create_attachment();
		$this->generate_metadata( $attachment_id );
		remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );

		$this->http_requests = array();
		wp_update_image_subsizes( $attachment_id );

		$this->assertContains( self::STORAGE . 'regen-photo-150x150.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertEmpty( $this->purged_urls() );
	}
}

<?php
/**
 * Tests for BNOG_URL_Rewriter.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_URL_Rewriter extends BNOG_Unit_Test_Case {

	/**
	 * URL rewriter instance.
	 *
	 * @var BNOG_URL_Rewriter
	 */
	private $rewriter;

	public function set_up() {
		parent::set_up();
		$this->rewriter = bunny_net_offload_gelform()->url_rewriter;
	}

	/**
	 * Test that Beaver Builder cache paths are excluded from rewriting.
	 */
	public function test_beaver_builder_cache_excluded() {
		$url = 'https://example.com/wp-content/cache/bb-plugin/some-image.jpg';

		// BB cache URLs should not be rewritten.
		$this->assertStringNotContainsString( 'cdn', $this->rewriter->local_url_to_cdn( $url ) );
	}

	/**
	 * Test that URLs with /cache/ path are excluded.
	 */
	public function test_cache_path_excluded() {
		$url = 'https://example.com/wp-content/cache/image.jpg';

		$result = $this->rewriter->local_url_to_cdn( $url );
		$this->assertSame( $url, $result );
	}

	/**
	 * Non-synced attachments keep their local URL even when a CDN is configured.
	 */
	public function test_non_synced_attachment_not_rewritten() {
		$this->configure_plugin();
		set_transient( 'bnog_cdn_available', 1 );

		$attachment_id = self::factory()->attachment->create_object( 'canola.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$local_url     = 'http://example.org/wp-content/uploads/canola.jpg';

		$this->assertSame( $local_url, $this->rewriter->filter_attachment_url( $local_url, $attachment_id ) );
	}

	/**
	 * Synced attachments are served from their stored CDN URL.
	 */
	public function test_synced_attachment_rewritten() {
		$this->configure_plugin();
		set_transient( 'bnog_cdn_available', 1 );

		$attachment_id = self::factory()->attachment->create_object( 'canola.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$cdn_url       = 'https://test-zone.b-cdn.net/wp-content/uploads/canola.jpg';
		update_post_meta( $attachment_id, '_bnog_cdn_url', $cdn_url );

		$this->assertSame( $cdn_url, $this->rewriter->filter_attachment_url( 'http://example.org/wp-content/uploads/canola.jpg', $attachment_id ) );
	}

	/**
	 * A custom CDN domain replaces the b-cdn.net host in the stored URL.
	 */
	public function test_synced_attachment_uses_custom_domain() {
		$this->configure_plugin( array( 'custom_cdn_domain' => 'cdn.example.com' ) );
		set_transient( 'bnog_cdn_available', 1 );

		$attachment_id = self::factory()->attachment->create_object( 'canola.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $attachment_id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/canola.jpg' );

		$this->assertSame(
			'https://cdn.example.com/wp-content/uploads/canola.jpg',
			$this->rewriter->filter_attachment_url( 'http://example.org/wp-content/uploads/canola.jpg', $attachment_id )
		);
	}

	/**
	 * With the CDN unreachable, synced attachments fall back to the local URL.
	 */
	public function test_synced_attachment_falls_back_when_cdn_unavailable() {
		$this->configure_plugin();
		$this->http_response_code = new WP_Error( 'http_request_failed', 'Connection timed out' );

		$attachment_id = self::factory()->attachment->create_object( 'canola.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $attachment_id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/canola.jpg' );
		$local_url = 'http://example.org/wp-content/uploads/canola.jpg';

		$this->assertSame( $local_url, $this->rewriter->filter_attachment_url( $local_url, $attachment_id ) );
	}

	/**
	 * Links in content are rewritten whole, whatever scheme they and the site use.
	 *
	 * Regression: an http:// link on an https site became http:https://….
	 *
	 * @dataProvider data_schemes
	 *
	 * @param string $site_scheme Scheme of the site.
	 * @param string $link_scheme Scheme of the link, with colon.
	 */
	public function test_links_in_content_with_any_scheme( $site_scheme, $link_scheme ) {
		$this->configure_plugin();
		set_transient( 'bnog_cdn_available', 1 );
		add_filter(
			'upload_dir',
			function ( $dir ) use ( $site_scheme ) {
				$dir['baseurl'] = set_url_scheme( $dir['baseurl'], $site_scheme );
				return $dir;
			}
		);

		$this->assertSame(
			'<a href="https://test-zone.b-cdn.net/wp-content/uploads/2015/11/photo.jpg">Photo</a>',
			$this->rewriter->filter_content( '<a href="' . $link_scheme . '//example.org/wp-content/uploads/2015/11/photo.jpg">Photo</a>' )
		);
	}

	public function data_schemes() {
		return array(
			'https site, http link'     => array( 'https', 'http:' ),
			'https site, https link'    => array( 'https', 'https:' ),
			'https site, no scheme'     => array( 'https', '' ),
			'http site, http link'      => array( 'http', 'http:' ),
			'http site, https link'     => array( 'http', 'https:' ),
			'http site, no scheme'      => array( 'http', '' ),
		);
	}
}

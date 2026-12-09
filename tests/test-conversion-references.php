<?php
/**
 * Tests that PNG-to-JPEG conversion only rewrites references to the converted file.
 *
 * Regression: the bare filename was replaced as a substring everywhere, so converting
 * 2026/12/photo.png also rewrote my-photo.png and 2020/01/photo.png, including other
 * attachments' _wp_attached_file, pointing them at files that don't exist.
 *
 * Every test converts a real PNG through sync_attachment().
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Conversion_References extends BNOG_Unit_Test_Case {

	const UPLOADS = 'http://example.org/wp-content/uploads/';

	/**
	 * Local files created by a test, removed in tear_down.
	 *
	 * @var string[]
	 */
	private $created_files = array();

	public function set_up() {
		parent::set_up();
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'custom_cdn_domain'  => 'cdn.example.com',
			)
		);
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
	 * Write an opaque PNG made by GD into uploads.
	 *
	 * @param string $relative Path relative to uploads.
	 */
	private function create_png( $relative ) {
		$path = wp_upload_dir()['basedir'] . '/' . $relative;
		wp_mkdir_p( dirname( $path ) );
		imagepng( imagecreatetruecolor( 20, 20 ), $path );
		$this->created_files[] = $path;
	}

	/**
	 * Create an attachment record, without a file.
	 *
	 * @param string $relative Path relative to uploads.
	 * @param array  $metadata Extra attachment metadata.
	 * @return int Attachment ID.
	 */
	private function create_attachment( $relative, $metadata = array() ) {
		$attachment_id = self::factory()->attachment->create_object( $relative, 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata( $attachment_id, array_merge( array( 'file' => $relative ), $metadata ) );

		return $attachment_id;
	}

	/**
	 * Create a PNG attachment and convert it with Resize & sync.
	 *
	 * @param string $relative Path relative to uploads.
	 * @param string $expected Expected path after the conversion.
	 * @param array  $metadata Extra attachment metadata.
	 * @return int Attachment ID.
	 */
	private function convert( $relative, $expected, $metadata = array() ) {
		$this->create_png( $relative );
		$attachment_id = $this->create_attachment( $relative, $metadata );

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id, true ) );
		$this->created_files[] = get_attached_file( $attachment_id );
		$this->assertSame( $expected, get_post_meta( $attachment_id, '_wp_attached_file', true ) );

		return $attachment_id;
	}

	/**
	 * Create a post whose content is stored exactly as given, with a primed cache.
	 *
	 * @param string $content Post content.
	 * @return int Post ID.
	 */
	private function create_post( $content ) {
		global $wpdb;

		$post_id = self::factory()->post->create( array( 'post_date' => '2020-01-01 00:00:00' ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
		$this->assertSame( $content, get_post( $post_id )->post_content );

		return $post_id;
	}

	/**
	 * Convert a file and check what happens to one string, as post content and as post meta.
	 *
	 * @param string $relative Path relative to uploads.
	 * @param string $new      Expected path after the conversion.
	 * @param string $before   Stored value.
	 * @param string $after    Expected value.
	 */
	private function assert_rewrite( $relative, $new, $before, $after ) {
		$post_id = $this->create_post( $before );
		add_post_meta( $post_id, 'custom_value', wp_slash( $before ) );
		$this->assertSame( $before, get_post_meta( $post_id, 'custom_value', true ) );

		$this->convert( $relative, $new );

		$this->assertSame( $after, get_post( $post_id )->post_content );
		$this->assertSame( $after, get_post_meta( $post_id, 'custom_value', true ) );
	}

	public function test_other_attachments_are_untouched() {
		$others = array( '2026/12/my-photo.png', '2020/01/photo.png', 'photo.png', 'old/2026/12/photo.png' );
		$ids    = array();
		foreach ( $others as $other ) {
			$ids[ $other ] = $this->create_attachment( $other );
		}

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );

		foreach ( $ids as $other => $id ) {
			$this->assertSame( $other, get_post_meta( $id, '_wp_attached_file', true ) );
			$this->assertSame( $other, wp_get_attachment_metadata( $id )['file'] );
		}
	}

	/**
	 * Two attachment records can share one file (e.g. translated media).
	 */
	public function test_attached_file_of_another_attachment_sharing_the_path_is_untouched() {
		$other = $this->create_attachment( '2026/12/photo.png' );

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );

		$this->assertSame( '2026/12/photo.png', get_post_meta( $other, '_wp_attached_file', true ) );
	}

	/**
	 * @dataProvider data_matching_references
	 */
	public function test_reference_to_converted_file_is_rewritten( $before ) {
		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', $before, str_replace( 'photo.png', 'photo.jpg', $before ) );
	}

	public function data_matching_references() {
		return array(
			'absolute'             => array( '<img src="http://example.org/wp-content/uploads/2026/12/photo.png" />' ),
			'https'                => array( '<img src="https://example.org/wp-content/uploads/2026/12/photo.png" />' ),
			'www'                  => array( '<img src="https://www.example.org/wp-content/uploads/2026/12/photo.png" />' ),
			'protocol-relative'    => array( '<img src="//example.org/wp-content/uploads/2026/12/photo.png" />' ),
			'root-relative'        => array( "<img src='/wp-content/uploads/2026/12/photo.png' />" ),
			'document-relative'    => array( '<img src="../wp-content/uploads/2026/12/photo.png" />' ),
			'Bunny CDN'            => array( '<img src="https://test-zone.b-cdn.net/wp-content/uploads/2026/12/photo.png" />' ),
			'custom CDN domain'    => array( '<img src="https://cdn.example.com/wp-content/uploads/2026/12/photo.png" />' ),
			'JSON-escaped slashes' => array( '<!-- wp:acme/hero {"url":"http:\/\/example.org\/wp-content\/uploads\/2026\/12\/photo.png","path":"C:\\\\dir"} /-->' ),
			'JSON root-relative'   => array( '{"url":"\/wp-content\/uploads\/2026\/12\/photo.png"}' ),
			'JSON-encoded HTML'    => array( '{"html":"\u003cimg src=\u0022/wp-content/uploads/2026/12/photo.png\u0022\u003e"}' ),
			'query string'         => array( 'http://example.org/wp-content/uploads/2026/12/photo.png?ver=2' ),
			'CSS url'              => array( 'background:url(/wp-content/uploads/2026/12/photo.png)' ),
			'srcset, repeated'     => array( 'srcset="/wp-content/uploads/2026/12/photo.png 1x,/wp-content/uploads/2026/12/photo.png 2x"' ),
			'end of a sentence'    => array( 'See http://example.org/wp-content/uploads/2026/12/photo.png.' ),
		);
	}

	/**
	 * @dataProvider data_other_references
	 */
	public function test_reference_to_another_file_is_untouched( $value ) {
		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', $value, $value );
	}

	public function data_other_references() {
		return array(
			'longer name'        => array( self::UPLOADS . '2026/12/my-photo.png' ),
			'other month'        => array( self::UPLOADS . '2020/01/photo.png' ),
			'nested folder'      => array( self::UPLOADS . 'sites/3/2026/12/photo.png' ),
			'longer extension'   => array( self::UPLOADS . '2026/12/photo.png.webp' ),
			'other folder'       => array( '/wp-content/old-uploads/2026/12/photo.png' ),
			'other install'      => array( 'http://example.org/blog/wp-content/uploads/2026/12/photo.png' ),
			'other site'         => array( 'https://example.net/wp-content/uploads/2026/12/photo.png' ),
			'other site, suffix' => array( 'https://notexample.org/wp-content/uploads/2026/12/photo.png' ),
			'plain text'         => array( 'Save it as photo.png first.' ),
		);
	}

	/**
	 * Without year/month folders the relative path is just the filename.
	 */
	public function test_without_year_month_folders() {
		$template = '<img src="' . self::UPLOADS . '%s"><img src="/wp-content/uploads/%s">'
			. '<img src="' . self::UPLOADS . 'my-photo.png"><img src="' . self::UPLOADS . '2020/01/photo.png"><img src="/theme/photo.png"> photo.png';

		$this->assert_rewrite(
			'photo.png',
			'photo.jpg',
			sprintf( $template, 'photo.png', 'photo.png' ),
			sprintf( $template, 'photo.jpg', 'photo.jpg' )
		);
	}

	/**
	 * @dataProvider data_bare_paths
	 */
	public function test_meta_holding_only_the_relative_path( $relative, $new ) {
		$post_id = self::factory()->post->create();
		add_post_meta( $post_id, 'image_path', $relative );
		add_post_meta( $post_id, 'other_path', '2020/01/photo.png' );

		$this->convert( $relative, $new );

		$this->assertSame( $new, get_post_meta( $post_id, 'image_path', true ) );
		$this->assertSame( '2020/01/photo.png', get_post_meta( $post_id, 'other_path', true ) );
	}

	public function data_bare_paths() {
		return array(
			'year/month folders' => array( '2026/12/photo.png', '2026/12/photo.jpg' ),
			'no folders'         => array( 'photo.png', 'photo.jpg' ),
		);
	}

	public function test_meta_holding_the_server_path() {
		$basedir = wp_upload_dir()['basedir'];

		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', $basedir . '/2026/12/photo.png', $basedir . '/2026/12/photo.jpg' );
	}

	/**
	 * Non-ASCII names are stored raw, percent-encoded (either case) or JSON-escaped.
	 */
	public function test_encoded_filenames() {
		$template = self::UPLOADS . '2026/12/%s ' . self::UPLOADS . '2026/12/%s ' . self::UPLOADS . '2026/12/%s "\/wp-content\/uploads\/2026\/12\/%s"';

		// The new name gets a suffix because the .jpg is taken.
		$this->create_png( '2026/12/фото.jpg' );

		$encoded = '%D1%84%D0%BE%D1%82%D0%BE';
		$escaped = '\u0444\u043e\u0442\u043e';

		$this->assert_rewrite(
			'2026/12/фото.png',
			'2026/12/фото-1.jpg',
			sprintf( $template, 'фото.png', $encoded . '.png', strtolower( $encoded ) . '.png', $escaped . '.png' ),
			sprintf( $template, 'фото-1.jpg', $encoded . '-1.jpg', strtolower( $encoded ) . '-1.jpg', $escaped . '-1.jpg' )
		);
	}

	public function test_underscores_are_not_wildcards() {
		$this->assert_rewrite(
			'2026/12/my_photo.png',
			'2026/12/my_photo.jpg',
			self::UPLOADS . '2026/12/my_photo.png ' . self::UPLOADS . '2026/12/my-photo.png',
			self::UPLOADS . '2026/12/my_photo.jpg ' . self::UPLOADS . '2026/12/my-photo.png'
		);
	}

	public function test_thumbnail_references() {
		$template = '<img src="' . self::UPLOADS . '2026/12/%s"><img src="' . self::UPLOADS . '2020/01/photo-10x10.png">';
		$post_id  = $this->create_post( sprintf( $template, 'photo-10x10.png' ) );
		$this->create_png( '2026/12/photo-10x10.png' );

		$attachment_id = $this->convert(
			'2026/12/photo.png',
			'2026/12/photo.jpg',
			array( 'sizes' => array( 'thumbnail' => array( 'file' => 'photo-10x10.png' ) ) )
		);

		// WordPress may add a suffix to names that look like a thumbnail.
		$new_thumb             = wp_get_attachment_metadata( $attachment_id )['sizes']['thumbnail']['file'];
		$this->created_files[] = wp_upload_dir()['basedir'] . '/2026/12/' . $new_thumb;

		$this->assertStringEndsWith( '.jpg', $new_thumb );
		$this->assertSame( sprintf( $template, $new_thumb ), get_post( $post_id )->post_content );
	}

	/**
	 * The write bypasses wp_update_post(): no kses, revision, or new modified date.
	 */
	public function test_content_is_written_without_side_effects() {
		$template = '<script>var a = "\\\\d \\" $1";</script><img src="' . self::UPLOADS . '2026/12/%s" onclick="x()">';
		$post_id  = $this->create_post( sprintf( $template, 'photo.png' ) );
		$modified = get_post( $post_id )->post_modified_gmt;

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );

		$this->assertSame( sprintf( $template, 'photo.jpg' ), get_post( $post_id )->post_content );
		$this->assertSame( $modified, get_post( $post_id )->post_modified_gmt );
		$this->assertSame( '2020-01-01 00:00:00', $modified );
		$this->assertEmpty( wp_get_post_revisions( $post_id ) );
	}
}

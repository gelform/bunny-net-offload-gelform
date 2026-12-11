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
		wp_upload_dir( null, false, true ); // The cached directories outlive the test's options.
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
	 * Metadata with two sizes: one that gets converted, and one whose file is another's.
	 *
	 * @return array
	 */
	private function metadata_with_sizes() {
		$size = array(
			'file'      => 'photo-10x10.png',
			'width'     => 10,
			'height'    => 10,
			'mime-type' => 'image/png',
		);

		return array(
			'width'  => 20,
			'height' => 20,
			'sizes'  => array(
				'thumbnail' => $size,
				'other'     => array_merge( $size, array( 'file' => 'other-10x10.png' ) ),
			),
		);
	}

	/**
	 * Media translation plugins create one attachment per language for the same file.
	 * Converting one deletes the PNGs, so the others must follow.
	 */
	public function test_attachment_sharing_the_file_follows_the_conversion() {
		// The conversion also resizes both files.
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'max_width'          => 8,
				'max_height'         => 8,
			)
		);
		$other = $this->create_attachment( '2026/12/photo.png', $this->metadata_with_sizes() );
		// Equal to the old or new name for the database collation, but another file.
		$uppercase = $this->create_attachment( '2026/12/PHOTO.png', $this->metadata_with_sizes() );
		$upper_jpg = $this->create_attachment( '2026/12/PHOTO.jpg', $this->metadata_with_sizes() );
		$unrelated = $this->create_attachment( '2026/12/my-photo.png', $this->metadata_with_sizes() );
		$this->create_png( '2026/12/photo-10x10.png' );
		get_post( $other );

		// Not photo.jpg: PHOTO.jpg reserves that name.
		$converted = $this->convert( '2026/12/photo.png', '2026/12/photo-1.jpg', $this->metadata_with_sizes() );

		$metadata              = wp_get_attachment_metadata( $other );
		$thumb                 = wp_get_attachment_metadata( $converted )['sizes']['thumbnail']['file'];
		$dir                   = wp_upload_dir()['basedir'] . '/2026/12/';
		$this->created_files[] = $dir . $thumb;

		$this->assertSame( '2026/12/photo-1.jpg', get_post_meta( $other, '_wp_attached_file', true ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $other ) );
		$this->assertSame( '2026/12/photo-1.jpg', $metadata['file'] );
		$this->assertFileExists( get_attached_file( $other ) );
		$this->assertStringEndsWith( '.jpg', $thumb );
		$this->assertSame( $thumb, $metadata['sizes']['thumbnail']['file'] );
		$this->assertSame( 'image/jpeg', $metadata['sizes']['thumbnail']['mime-type'] );
		$this->assertFileExists( $dir . $metadata['sizes']['thumbnail']['file'] );
		$this->assertSame( array( 8, 8 ), array( $metadata['width'], $metadata['height'] ) );
		$this->assertSame( array( 8, 8 ), array( $metadata['sizes']['thumbnail']['width'], $metadata['sizes']['thumbnail']['height'] ) );
		$this->assertSame( $this->metadata_with_sizes()['sizes']['other'], $metadata['sizes']['other'] );

		foreach ( array( $uppercase => '2026/12/PHOTO.png', $upper_jpg => '2026/12/PHOTO.jpg', $unrelated => '2026/12/my-photo.png' ) as $id => $file ) {
			$this->assertSame( $file, get_post_meta( $id, '_wp_attached_file', true ) );
			$this->assertSame( array_merge( array( 'file' => $file ), $this->metadata_with_sizes() ), wp_get_attachment_metadata( $id ) );
			$this->assertSame( 'image/png', get_post_mime_type( $id ) );
		}

		// Syncing the second attachment afterwards uploads the same files.
		$this->http_requests = array();
		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $other, true ) );
		$this->assertSame( '', get_post_meta( $other, '_bnog_sync_skipped', true ) );
		$this->assertSame( array( 'photo-1.jpg', $thumb ), array_map( 'basename', $this->requested_urls( 'PUT' ) ) );
		foreach ( array( '_bnog_cdn_url', '_bnog_cdn_url_thumbnail' ) as $key ) {
			$this->assertStringEndsWith( '.jpg', get_post_meta( $other, $key, true ) );
			$this->assertSame( get_post_meta( $converted, $key, true ), get_post_meta( $other, $key, true ) );
		}
	}

	/**
	 * The block comment and the markup must change together, or the editor reports
	 * invalid content.
	 */
	public function test_cover_block_on_an_old_domain() {
		$url      = 'https://old.example.net/wp-content/uploads/2026/12/%1$s';
		$template = '<!-- wp:cover {"url":"' . $url . '","id":5,"dimRatio":50} --><div class="wp-block-cover">'
			. '<img class="wp-block-cover__image-background wp-image-5" alt="" src="' . $url . '" data-object-fit="cover"/></div><!-- /wp:cover -->';

		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', sprintf( $template, 'photo.png' ), sprintf( $template, 'photo.jpg' ) );
	}

	/**
	 * Change where uploads are served from, and optionally the folder they are in.
	 *
	 * @param string $baseurl   Uploads URL.
	 * @param string $subfolder Subfolder of the uploads directory.
	 */
	private function move_uploads( $baseurl, $subfolder = '' ) {
		add_filter(
			'upload_dir',
			function ( $dirs ) use ( $baseurl, $subfolder ) {
				$dirs['baseurl']  = $baseurl;
				$dirs['basedir'] .= $subfolder;
				return $dirs;
			}
		);
	}

	/**
	 * With upload_url_path on another host, older content still uses the site's own.
	 */
	public function test_uploads_on_another_host() {
		update_option( 'upload_url_path', 'https://media.example.net/files' );
		wp_upload_dir( null, false, true ); // Refresh the cached directories.
		$template = 'https://media.example.net/files/2026/12/%1$s ' . self::UPLOADS . '2026/12/%1$s https://media.example.net/files/2020/01/photo.png';

		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', sprintf( $template, 'photo.png' ), sprintf( $template, 'photo.jpg' ) );
	}

	/**
	 * /2026/12/photo.png alone is too loose, so here the host is required.
	 */
	public function test_uploads_at_the_root_of_a_host() {
		$this->move_uploads( 'https://media.example.net' );
		$template = 'https://media.example.net/2026/12/%1$s ' . self::UPLOADS . '2026/12/%1$s '
			. 'https://example.com/2026/12/photo.png https://old-media.example.net/2026/12/photo.png /2026/12/photo.png';

		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', sprintf( $template, 'photo.png' ), sprintf( $template, 'photo.jpg' ) );
	}

	/**
	 * Multisite: uploads/2026/12/photo.png is the main site's file, except on the CDN.
	 */
	public function test_uploads_of_another_site_in_the_network() {
		$this->move_uploads( self::UPLOADS . 'sites/3', '/sites/3' );
		$template = self::UPLOADS . 'sites/3/2026/12/%1$s https://old.example.net/wp-content/uploads/sites/3/2026/12/%1$s '
			. 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/%1$s https://cdn.example.com/wp-content/uploads/2026/12/%1$s '
			. self::UPLOADS . 'sites/4/2026/12/photo.png ' . self::UPLOADS . '2026/12/photo.png';

		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', sprintf( $template, 'photo.png' ), sprintf( $template, 'photo.jpg' ) );
	}

	/**
	 * A name of another length would corrupt the string lengths.
	 */
	public function test_serialized_strings_are_untouched() {
		$serialized = serialize( array( 'url' => self::UPLOADS . '2026/12/photo.png' ) );

		// As meta, add_post_meta() serializes the string again.
		$this->assert_rewrite( '2026/12/photo.png', '2026/12/photo.jpg', $serialized, $serialized );
	}

	public function test_regex_error_leaves_the_text_alone_and_is_logged() {
		$log     = wp_tempnam( 'bnog-log' );
		$text    = self::UPLOADS . '2026/12/photo.png';
		$jit     = ini_set( 'pcre.jit', '0' );
		$limit   = ini_set( 'pcre.backtrack_limit', '1' );
		$old_log = ini_set( 'error_log', $log );

		try {
			// A name not used elsewhere: PHP caches compiled patterns, including their JIT code.
			$handler      = bunny_net_offload_gelform()->media_handler;
			$replacements = $this->invoke_private( $handler, 'get_reference_replacements', '2026/12/regex-error.png', 'regex-error.jpg' );
			$result       = $this->invoke_private( $handler, 'replace_references', $text, $replacements );
		} finally {
			ini_set( 'error_log', $old_log );
			ini_set( 'pcre.backtrack_limit', $limit );
			ini_set( 'pcre.jit', $jit );
			$logged = file_get_contents( $log );
			unlink( $log );
		}

		$this->assertNull( $result ); // Callers then change nothing and keep the PNG.
		$this->assertStringContainsString( 'regex error ' . PREG_BACKTRACK_LIMIT_ERROR, $logged );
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
			'URL-encoded'          => array( 'link="url:http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png|title:a"' ),
			'URL-encoded, lower'   => array( 'url:https%3a%2f%2fwww.example.org%2fwp-content%2fuploads%2f2026%2f12%2fphoto.png%7ctitle:a' ),
			'URL-encoded JSON'     => array( '%5B%7B%22image%22%3A%22http%3A%5C%2F%5C%2Fexample.org%5C%2Fwp-content%5C%2Fuploads%5C%2F2026%5C%2F12%5C%2Fphoto.png%22%7D%5D' ),
			'URL-encoded path'     => array( '%22%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png%26a%3D1' ),
			'URL-encoded, newline' => array( 'http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png%0Ahttp%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png%0D%0A' ),
			'URL-encoded, tab'     => array( 'http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png%09a' ),
			'URL-encoded, plus'    => array( 'srcset%3D%22http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png+300w%22' ),
			'end of a comment'     => array( '<!--http://example.org/wp-content/uploads/2026/12/photo.png-->' ),
			'after JSON newline'   => array( '{"css":"a\n\/wp-content\/uploads\/2026\/12\/photo.png\nwp-content\/uploads\/2026\/12\/photo.png\n"}' ),
			'old domain, link'     => array( '<a href="https://old.example.net/wp-content/uploads/2026/12/photo.png">x</a>' ),
			'old domain, encoded'  => array( 'url:http%3A%2F%2Fold.example.net%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png|' ),
			'old subfolder'        => array( 'http://example.org/blog/wp-content/uploads/2026/12/photo.png' ),
			'Elementor data'       => array( '[{"id":"a1","settings":{"image":{"url":"https:\/\/old.example.net\/wp-content\/uploads\/2026\/12\/photo.png","id":5}},"elements":[]}]' ),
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
			'other content'      => array( '/old-wp-content/uploads/2026/12/photo.png' ),
			'theme'              => array( 'http://example.org/wp-content/themes/a/2026/12/photo.png' ),
			'hyphens'            => array( self::UPLOADS . '2026/12/photo.png--old' ),
			'encoded, longer'    => array( 'url:http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fmy-photo.png|' ),
			'encoded, month'     => array( 'url:http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2020%2F01%2Fphoto.png|' ),
			'encoded, suffix'    => array( 'http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png%2Dold' ),
			'encoded, folder'    => array( 'http%3A%2F%2Fexample.org%2Fwp-content%2Fuploads%2F2026%2F12%2Fphoto.png%2Fa' ),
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
		// A folder that is in neither the uploads URL nor the CDN path.
		$this->move_uploads( 'https://example.org/files', '/custom' );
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

	/**
	 * serialize_block() stores "--" as \u002d\u002d.
	 */
	public function test_escaped_hyphens_in_block_attributes() {
		$base = 'https://example.org/my--files';
		$this->move_uploads( $base );
		$block = function ( $url ) {
			return array(
				'blockName'    => 'acme/hero',
				'attrs'        => array( 'url' => $url ),
				'innerContent' => array(),
			);
		};

		$plain  = $this->create_post( serialize_block( $block( $base . '/2026/12/photo.png' ) ) );
		$hyphen = $this->create_post( serialize_block( $block( $base . '/2026/12/my--photo.png' ) ) );
		$this->assertStringContainsString( 'my\u002d\u002dfiles', get_post( $plain )->post_content );

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );
		$this->convert( '2026/12/my--photo.png', '2026/12/my-photo.jpg' ); // WordPress collapses the hyphens.

		$this->assertSame( serialize_block( $block( $base . '/2026/12/photo.jpg' ) ), get_post( $plain )->post_content );
		$this->assertStringContainsString( '/my\u002dphoto.jpg"', get_post( $hyphen )->post_content );
		$this->assertSame( $base . '/2026/12/my-photo.jpg', parse_blocks( get_post( $hyphen )->post_content )[0]['attrs']['url'] );
	}

	/**
	 * Change a row right before a matching query runs, as a concurrent save would.
	 *
	 * @param string   $start Start of the query to intercept.
	 * @param callable $save  Performs the save. Receives the number of earlier saves.
	 */
	private function save_before_query( $start, $save ) {
		$count  = 0;
		$saving = false;
		add_filter(
			'query',
			function ( $query ) use ( $start, $save, &$count, &$saving ) {
				if ( ! $saving && 0 === strpos( $query, $start ) ) {
					$saving = true;
					$save( $count++ );
					$saving = false;
				}
				return $query;
			}
		);
	}

	public function test_concurrent_content_save_is_kept() {
		global $wpdb;

		$template = '%s <img src="' . self::UPLOADS . '2026/12/%s">';
		$post_id  = $this->create_post( sprintf( $template, 'Title', 'photo.png' ) );

		// Differs only in case, which the database collation ignores.
		$this->save_before_query(
			"UPDATE {$wpdb->posts} SET post_content",
			function ( $count ) use ( $wpdb, $template, $post_id ) {
				if ( 0 === $count ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d", sprintf( $template, 'TITLE', 'photo.png' ), $post_id ) );
				}
			}
		);

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );

		$this->assertSame( sprintf( $template, 'TITLE', 'photo.jpg' ), get_post( $post_id )->post_content );
	}

	public function test_content_that_keeps_changing_is_left_alone() {
		global $wpdb;

		$template = 'Save %d <img src="' . self::UPLOADS . '2026/12/photo.png">';
		$post_id  = $this->create_post( sprintf( $template, 0 ) );
		$saves    = 0;

		$this->save_before_query(
			"UPDATE {$wpdb->posts} SET post_content",
			function ( $count ) use ( $wpdb, $template, $post_id, &$saves ) {
				$saves = $count + 1;
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d", sprintf( $template, $saves ), $post_id ) );
			}
		);

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );
		clean_post_cache( $post_id );

		$this->assertSame( 3, $saves );
		$this->assertSame( sprintf( $template, 3 ), get_post( $post_id )->post_content );
	}

	/**
	 * Meta is read again right before it is written, not when the candidates are listed.
	 */
	public function test_meta_saved_after_the_search_is_kept() {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$meta_id = add_post_meta( $post_id, 'html', 'old ' . self::UPLOADS . '2026/12/photo.png' );

		$this->save_before_query(
			"SELECT * FROM {$wpdb->postmeta} WHERE meta_id = {$meta_id}",
			function ( $count ) use ( $wpdb, $meta_id ) {
				if ( 0 === $count ) {
					$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'new ' . self::UPLOADS . '2026/12/photo.png' ), array( 'meta_id' => $meta_id ) );
				}
			}
		);

		$this->convert( '2026/12/photo.png', '2026/12/photo.jpg' );

		$this->assertSame( 'new ' . self::UPLOADS . '2026/12/photo.jpg', get_post_meta( $post_id, 'html', true ) );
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

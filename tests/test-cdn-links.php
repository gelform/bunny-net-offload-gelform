<?php
/**
 * Links go to the CDN only for files the plugin recorded as uploaded (#50).
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_CDN_Links extends BNOG_Unit_Test_Case {

	const CDN = 'https://test-zone.b-cdn.net/wp-content/uploads/bnoglinks/';

	/**
	 * Uploads folder of the test files.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Uploads URL of the test files.
	 *
	 * @var string
	 */
	private $url;

	/**
	 * @var BNOG_URL_Rewriter
	 */
	private $rewriter;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
		set_transient( 'bnog_cdn_available', 1 );

		$upload_dir = wp_upload_dir();
		$this->dir  = $upload_dir['basedir'] . '/bnoglinks';
		$this->url  = $upload_dir['baseurl'] . '/bnoglinks/';
		wp_mkdir_p( $this->dir );

		$this->rewriter = bunny_net_offload_gelform()->url_rewriter;
	}

	public function tear_down() {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			unlink( $file );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		parent::tear_down();
	}

	/**
	 * Create local files.
	 *
	 * @param string ...$names File names.
	 */
	private function make_files( ...$names ) {
		foreach ( $names as $name ) {
			file_put_contents( $this->dir . '/' . $name, 'x' );
		}
	}

	/**
	 * Create an attachment with the given files recorded as uploaded.
	 *
	 * @param string   $main  Main file name.
	 * @param string[] $sizes Size name => file name, of the sizes that were uploaded.
	 * @return int Attachment ID.
	 */
	private function make_synced_attachment( $main, $sizes = array() ) {
		$id = self::factory()->attachment->create_object( 'bnoglinks/' . $main, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_bnog_cdn_url', self::CDN . $main );
		update_post_meta( $id, '_bnog_synced', true );
		foreach ( $sizes as $size => $file ) {
			update_post_meta( $id, '_bnog_cdn_url_' . $size, self::CDN . $file );
		}
		return $id;
	}

	private function link( $name ) {
		return '<a href="' . $this->url . $name . '">x</a>';
	}

	/**
	 * A file in uploads that isn't an attachment is served locally.
	 */
	public function test_unrecorded_local_file_stays_local() {
		$this->make_files( 'not-attachment.jpg' );

		$content = $this->link( 'not-attachment.jpg' );

		$this->assertSame( $content, $this->rewriter->filter_content( $content ) );
	}

	/**
	 * A file recorded as uploaded goes to the CDN, with or without its local copy.
	 *
	 * @dataProvider data_keep_local
	 *
	 * @param bool $local Whether the local file is there.
	 */
	public function test_recorded_file_goes_to_cdn( $local ) {
		if ( $local ) {
			$this->make_files( 'photo.jpg' );
		}
		$this->make_synced_attachment( 'photo.jpg' );

		$this->assertSame( '<a href="' . self::CDN . 'photo.jpg">x</a>', $this->rewriter->filter_content( $this->link( 'photo.jpg' ) ) );
	}

	public function data_keep_local() {
		return array(
			'local copy kept'    => array( true ),
			'local copy deleted' => array( false ),
		);
	}

	/**
	 * A size that was never uploaded is served locally, the others from the CDN.
	 */
	public function test_size_never_uploaded_stays_local() {
		$this->make_files( 'photo.jpg', 'photo-300x200.jpg', 'photo-1024x683.jpg' );
		$this->make_synced_attachment( 'photo.jpg', array( 'medium' => 'photo-300x200.jpg' ) );

		$content = $this->link( 'photo.jpg' ) . $this->link( 'photo-300x200.jpg' ) . $this->link( 'photo-1024x683.jpg' );

		$this->assertSame(
			'<a href="' . self::CDN . 'photo.jpg">x</a><a href="' . self::CDN . 'photo-300x200.jpg">x</a>' . $this->link( 'photo-1024x683.jpg' ),
			$this->rewriter->filter_content( $content )
		);
	}

	/**
	 * An img tag of a synced attachment: its srcset keeps sizes that aren't on the CDN local.
	 */
	public function test_img_tag_srcset_keeps_unrecorded_size_local() {
		$this->make_files( 'photo.jpg', 'photo-300x200.jpg', 'photo-1024x683.jpg' );
		$id = $this->make_synced_attachment( 'photo.jpg', array( 'medium' => 'photo-300x200.jpg' ) );

		$content = '<img class="wp-image-' . $id . '" src="' . $this->url . 'photo.jpg" srcset="' . $this->url . 'photo-300x200.jpg 300w, ' . $this->url . 'photo-1024x683.jpg 1024w">';

		$this->assertSame(
			'<img class="wp-image-' . $id . '" src="' . self::CDN . 'photo.jpg" srcset="' . self::CDN . 'photo-300x200.jpg 300w, ' . $this->url . 'photo-1024x683.jpg 1024w">',
			$this->rewriter->filter_content( $content )
		);
	}

	/**
	 * Sources from wp_calculate_image_srcset: the same rule.
	 */
	public function test_srcset_sources_keep_unrecorded_size_local() {
		$this->make_files( 'photo.jpg', 'photo-300x200.jpg', 'photo-1024x683.jpg' );
		$id   = $this->make_synced_attachment( 'photo.jpg', array( 'medium' => 'photo-300x200.jpg' ) );
		$meta = array(
			'sizes' => array(
				'medium' => array( 'file' => 'photo-300x200.jpg' ),
				'large'  => array( 'file' => 'photo-1024x683.jpg' ),
			),
		);

		$sources = $this->rewriter->filter_srcset(
			array(
				300  => array( 'url' => $this->url . 'photo-300x200.jpg' ),
				1024 => array( 'url' => $this->url . 'photo-1024x683.jpg' ),
			),
			array( 1024, 683 ),
			$this->url . 'photo.jpg',
			$meta,
			$id
		);

		$this->assertSame( self::CDN . 'photo-300x200.jpg', $sources[300]['url'] );
		$this->assertSame( $this->url . 'photo-1024x683.jpg', $sources[1024]['url'] );
	}

	/**
	 * Without a local copy, the CDN is the only place that may have the file: keep the
	 * old behaviour for files uploaded before records were complete.
	 */
	public function test_unrecorded_missing_file_goes_to_cdn() {
		$this->assertSame( '<a href="' . self::CDN . 'gone.jpg">x</a>', $this->rewriter->filter_content( $this->link( 'gone.jpg' ) ) );
	}

	/**
	 * Encoded names are looked up decoded, as they are stored.
	 */
	public function test_encoded_name_is_found() {
		$this->make_files( 'my photo.jpg' );
		$this->make_synced_attachment( 'my photo.jpg' );

		$this->assertSame( '<a href="' . self::CDN . 'my%20photo.jpg">x</a>', $this->rewriter->filter_content( $this->link( 'my%20photo.jpg' ) ) );
	}

	/**
	 * The database ignores case; the check doesn't.
	 */
	public function test_name_differing_in_case_is_not_found() {
		$this->make_files( 'Photo.jpg' );
		$this->make_synced_attachment( 'photo.jpg' );

		$content = $this->link( 'Photo.jpg' );

		$this->assertSame( $content, $this->rewriter->filter_content( $content ) );
	}

	/**
	 * A custom CDN domain is used for recorded files.
	 */
	public function test_custom_domain() {
		$this->configure_plugin( array( 'custom_cdn_domain' => 'cdn.example.com' ) );
		set_transient( 'bnog_cdn_available', 1 );
		$this->make_files( 'photo.jpg', 'other.jpg' );
		$this->make_synced_attachment( 'photo.jpg' );

		$this->assertSame(
			'<a href="https://cdn.example.com/wp-content/uploads/bnoglinks/photo.jpg">x</a>' . $this->link( 'other.jpg' ),
			$this->rewriter->filter_content( $this->link( 'photo.jpg' ) . $this->link( 'other.jpg' ) )
		);
	}

	/**
	 * All links of the content are looked up with one query, and a second page view
	 * uses the object cache.
	 */
	public function test_links_are_looked_up_in_one_query() {
		global $wpdb;

		$this->make_files( 'a.jpg', 'b.jpg', 'c.jpg', 'd.jpg' );
		$this->make_synced_attachment( 'a.jpg' );
		$this->make_synced_attachment( 'b.jpg' );
		$content = $this->link( 'a.jpg' ) . $this->link( 'b.jpg' ) . $this->link( 'c.jpg' ) . $this->link( 'd.jpg' );
		// Loaded once per request, whatever the content.
		$this->rewriter->get_effective_cdn_url();
		$this->invoke_private( $this->rewriter, 'get_failed_files' );

		$queries  = $wpdb->num_queries;
		$expected = '<a href="' . self::CDN . 'a.jpg">x</a><a href="' . self::CDN . 'b.jpg">x</a>' . $this->link( 'c.jpg' ) . $this->link( 'd.jpg' );
		$this->assertSame( $expected, $this->rewriter->filter_content( $content ) );
		$this->assertSame( 1, $wpdb->num_queries - $queries );

		// Another request: the in-memory lookups are gone, the object cache isn't.
		$this->set_private_cdn_files( array() );
		$queries = $wpdb->num_queries;
		$this->assertSame( $expected, $this->rewriter->filter_content( $content ) );
		$this->assertSame( 0, $wpdb->num_queries - $queries );
	}

	/**
	 * A file uploaded or deleted after a lookup is seen at once, also through the object cache.
	 */
	public function test_cached_lookup_follows_uploads_and_deletes() {
		$this->make_files( 'photo.jpg' );
		$id      = self::factory()->attachment->create_object( 'bnoglinks/photo.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$content = $this->link( 'photo.jpg' );
		$on_cdn  = '<a href="' . self::CDN . 'photo.jpg">x</a>';

		$this->assertSame( $content, $this->rewriter->filter_content( $content ) );

		update_post_meta( $id, '_bnog_cdn_url_medium', self::CDN . 'photo.jpg' );
		$this->assertSame( $on_cdn, $this->rewriter->filter_content( $content ) );

		// handle_delete() removes size records with a query that fires no meta hooks.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE '\\_bnog\\_cdn\\_url\\_%%'", $id ) );
		clean_post_cache( $id );
		$this->set_private_cdn_files( array() );
		$this->assertSame( $content, $this->rewriter->filter_content( $content ) );
	}

	/**
	 * A size that failed to upload is served locally even though an older version is recorded.
	 */
	public function test_failed_size_stays_local() {
		$this->make_files( 'photo.jpg', 'photo-300x200.jpg' );
		$id = $this->make_synced_attachment( 'photo.jpg', array( 'medium' => 'photo-300x200.jpg' ) );
		add_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META, 'bnoglinks/photo-300x200.jpg' );
		$this->reset_plugin_caches();
		set_transient( 'bnog_cdn_available', 1 );

		$this->assertSame(
			'<a href="' . self::CDN . 'photo.jpg">x</a>' . $this->link( 'photo-300x200.jpg' ),
			$this->rewriter->filter_content( $this->link( 'photo.jpg' ) . $this->link( 'photo-300x200.jpg' ) )
		);
	}

	/**
	 * Excluded paths stay local even when recorded.
	 */
	public function test_excluded_path_stays_local() {
		$url = $this->url . 'cache/photo.jpg';
		update_post_meta( self::factory()->post->create(), '_bnog_cdn_url', self::CDN . 'cache/photo.jpg' );

		$this->assertSame( $url, $this->rewriter->local_url_to_cdn( $url ) );
	}

	/**
	 * Set the rewriter's in-memory lookups.
	 *
	 * @param array $value Value.
	 */
	private function set_private_cdn_files( $value ) {
		$property = new ReflectionProperty( $this->rewriter, 'cdn_files' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $this->rewriter, $value );
	}
}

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
		$this->rewriter->setup_filters(); // The plugin wasn't configured at init.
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

		update_post_meta( $id, '_bnog_synced', true );
		update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'photo.jpg' );
		$this->assertSame( $on_cdn, $this->rewriter->filter_content( $content ) );

		// A changed record: photo.jpg is no longer recorded.
		update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'photo-new.jpg' );
		$this->set_private_cdn_files( array() );
		$this->assertSame( $content, $this->rewriter->filter_content( $content ) );

		update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'photo.jpg' );
		$this->set_private_cdn_files( array() );
		$this->assertSame( $on_cdn, $this->rewriter->filter_content( $content ) );

		// handle_delete() removes records with a query that fires no meta hooks; the
		// attachment is deleted after it.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE '\\_bnog\\_cdn\\_url%%'", $id ) );
		do_action( 'deleted_post', $id, get_post( $id ) );
		$this->set_private_cdn_files( array() );
		$this->assertSame( $content, $this->rewriter->filter_content( $content ) );
	}

	/**
	 * A sync adds records by the thousand: that doesn't make other lookups stale.
	 */
	public function test_new_record_keeps_other_lookups() {
		global $wpdb;

		$this->make_files( 'kept.jpg', 'later.jpg' );
		$this->make_synced_attachment( 'kept.jpg' );
		$later = self::factory()->attachment->create_object( 'bnoglinks/later.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->invoke_private( $this->rewriter, 'get_failed_files' );
		$content = $this->link( 'kept.jpg' ) . $this->link( 'later.jpg' );
		$this->assertSame( '<a href="' . self::CDN . 'kept.jpg">x</a>' . $this->link( 'later.jpg' ), $this->rewriter->filter_content( $content ) );

		update_post_meta( $later, '_bnog_cdn_url', self::CDN . 'later.jpg' );
		update_post_meta( $later, '_bnog_synced', true );

		// Another request, served from the object cache.
		$this->set_private_cdn_files( array() );
		$queries = $wpdb->num_queries;
		$this->assertSame( '<a href="' . self::CDN . 'kept.jpg">x</a><a href="' . self::CDN . 'later.jpg">x</a>', $this->rewriter->filter_content( $content ) );
		$this->assertSame( 0, $wpdb->num_queries - $queries );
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
	 * Create a synced image attachment with sizes, as WordPress and a sync would.
	 *
	 * @param string   $stem     File name without extension.
	 * @param string[] $uploaded Sizes that were uploaded.
	 * @return int Attachment ID.
	 */
	private function make_image( $stem, $uploaded = array( 'medium', 'large' ) ) {
		$sizes = array(
			'medium' => array( 'file' => $stem . '-300x200.jpg', 'width' => 300, 'height' => 200, 'mime-type' => 'image/jpeg' ),
			'large'  => array( 'file' => $stem . '-1024x683.jpg', 'width' => 1024, 'height' => 683, 'mime-type' => 'image/jpeg' ),
		);
		$this->make_files( $stem . '.jpg', $sizes['medium']['file'], $sizes['large']['file'] );

		$id = $this->make_synced_attachment( $stem . '.jpg' );
		wp_update_attachment_metadata(
			$id,
			array(
				'width'  => 1536,
				'height' => 1024,
				'file'   => 'bnoglinks/' . $stem . '.jpg',
				'sizes'  => $sizes,
			)
		);
		foreach ( $uploaded as $size ) {
			update_post_meta( $id, '_bnog_cdn_url_' . $size, self::CDN . $sizes[ $size ]['file'] );
		}

		return $id;
	}

	/**
	 * Forget every lookup, in memory and in the object cache.
	 */
	private function forget_lookups() {
		$this->rewriter->clear_cdn_files_cache();
	}

	/**
	 * A fully synced image needs no query of the plugin's.
	 */
	public function test_image_of_synced_attachment_needs_no_query() {
		global $wpdb;

		$id = $this->make_image( 'synced' );
		wp_get_attachment_image( $id, 'medium' ); // Loads caches of core and of the plugin's settings.
		$this->forget_lookups();

		$queries = $wpdb->num_queries;
		$html    = wp_get_attachment_image( $id, 'medium' );

		$this->assertSame( 0, $wpdb->num_queries - $queries );
		$this->assertStringContainsString( 'src="' . self::CDN . 'synced-300x200.jpg"', $html );
		$this->assertStringContainsString( self::CDN . 'synced-1024x683.jpg 1024w', $html );
		$this->assertStringNotContainsString( $this->url, $html );
	}

	/**
	 * A size without a record isn't sent to the CDN by the src filter, and neither by srcset.
	 */
	public function test_image_of_size_never_uploaded_stays_local() {
		$id   = $this->make_image( 'nosize', array() );
		$html = wp_get_attachment_image( $id, 'medium' );

		$this->assertStringContainsString( 'src="' . $this->url . 'nosize-300x200.jpg"', $html );
		$this->assertStringNotContainsString( self::CDN . 'nosize-', $html );
		$this->assertStringContainsString( self::CDN . 'nosize.jpg 1536w', $html );
	}

	/**
	 * The full size is the main file, which has its own record.
	 */
	public function test_full_size_uses_main_record() {
		$id = $this->make_image( 'full', array() );

		$this->assertSame( self::CDN . 'full.jpg', wp_get_attachment_image_src( $id, 'full' )[0] );
	}

	/**
	 * A content block with several images and a link is filtered with one query when core
	 * loaded the images' meta (the_content), and two when not (one for that meta).
	 *
	 * @dataProvider data_meta_primed
	 *
	 * @param bool $primed      Whether core loaded the attachments' meta.
	 * @param int  $max_queries Most queries expected.
	 */
	public function test_content_with_several_images_needs_one_query( $primed, $max_queries ) {
		global $wpdb;

		$content = '';
		$ids     = array();
		foreach ( array( 'one', 'two', 'three' ) as $stem ) {
			$id      = $this->make_image( $stem, array( 'medium' ) );
			$ids[]   = $id;
			$content .= '<img class="wp-image-' . $id . '" src="' . $this->url . $stem . '-300x200.jpg" srcset="' . $this->url . $stem . '-300x200.jpg 300w, ' . $this->url . $stem . '-1024x683.jpg 1024w">';
		}
		$this->make_files( 'loose.jpg' );
		$content .= $this->link( 'loose.jpg' ) . $this->link( 'one.jpg' );

		$this->rewriter->filter_content( $content ); // Loads the plugin's settings.
		$this->forget_lookups();
		if ( $primed ) {
			update_meta_cache( 'post', $ids );
		} else {
			wp_cache_delete_multiple( $ids, 'post_meta' );
		}

		$queries  = $wpdb->num_queries;
		$filtered = $this->rewriter->filter_content( $content );

		$this->assertLessThanOrEqual( $max_queries, $wpdb->num_queries - $queries );
		foreach ( array( 'one', 'two', 'three' ) as $stem ) {
			$this->assertStringContainsString( 'src="' . self::CDN . $stem . '-300x200.jpg" srcset="' . self::CDN . $stem . '-300x200.jpg 300w, ' . $this->url . $stem . '-1024x683.jpg 1024w"', $filtered );
		}
		$this->assertStringContainsString( $this->link( 'loose.jpg' ) . '<a href="' . self::CDN . 'one.jpg">', $filtered );
	}

	public function data_meta_primed() {
		return array(
			'meta loaded by core' => array( true, 1 ),
			'meta not loaded'     => array( false, 2 ),
		);
	}

	/**
	 * An image linked to its full size needs no query: the link belongs to the image's
	 * attachment. The original of a -scaled image was never uploaded.
	 */
	public function test_linked_image_needs_no_query() {
		global $wpdb;

		$id = $this->make_image( 'linked', array( 'medium' ) );
		$this->make_files( 'linked-scaled.jpg' );
		update_post_meta( $id, '_wp_attached_file', 'bnoglinks/linked-scaled.jpg' );
		update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'linked-scaled.jpg' );
		$metadata                   = wp_get_attachment_metadata( $id );
		$metadata['file']           = 'bnoglinks/linked-scaled.jpg';
		$metadata['original_image'] = 'linked.jpg';
		wp_update_attachment_metadata( $id, $metadata );

		$content = '<a href="' . $this->url . 'linked-scaled.jpg"><img class="wp-image-' . $id . '" src="' . $this->url . 'linked-300x200.jpg"></a>' . $this->link( 'linked.jpg' );

		$this->rewriter->filter_content( $content ); // Loads the plugin's settings.
		$this->forget_lookups();
		update_meta_cache( 'post', array( $id ) );

		$queries  = $wpdb->num_queries;
		$filtered = $this->rewriter->filter_content( $content );

		$this->assertSame( 0, $wpdb->num_queries - $queries );
		$this->assertSame(
			'<a href="' . self::CDN . 'linked-scaled.jpg"><img class="wp-image-' . $id . '" src="' . self::CDN . 'linked-300x200.jpg"></a>' . $this->link( 'linked.jpg' ),
			$filtered
		);
	}

	/**
	 * Sizes of a rotated image are named after the original.
	 *
	 * @dataProvider data_rotated_main_files
	 *
	 * @param string $main Main file name.
	 */
	public function test_size_link_of_rotated_image_finds_its_attachment( $main ) {
		$id = $this->make_image( 'turned', array( 'medium' ) );
		update_post_meta( $id, '_wp_attached_file', 'bnoglinks/' . $main );

		$this->assertSame( '<a href="' . self::CDN . 'turned-300x200.jpg">x</a>', $this->rewriter->filter_content( $this->link( 'turned-300x200.jpg' ) ) );
	}

	public function data_rotated_main_files() {
		return array(
			'rotated'        => array( 'turned-rotated.jpg' ),
			'scaled-rotated' => array( 'turned-scaled-rotated.jpg' ),
		);
	}

	/**
	 * A lookup that started before a sync recorded the file doesn't overwrite the record's "yes".
	 */
	public function test_late_no_does_not_overwrite_new_record() {
		$this->make_files( 'race.jpg' );
		$id = self::factory()->attachment->create_object( 'bnoglinks/race.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->invoke_private( $this->rewriter, 'get_failed_files' );

		// The sync records the file while the page's query is running.
		add_filter(
			'query',
			function ( $query ) use ( $id ) {
				static $done = false;
				if ( ! $done && false !== strpos( $query, 'STRAIGHT_JOIN' ) ) {
					$done = true;
					update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'race.jpg' );
					// The query saw the table before that.
					return str_replace( "a.meta_key = '_wp_attached_file'", "a.meta_key = 'none'", $query );
				}
				return $query;
			}
		);

		$this->assertSame( $this->link( 'race.jpg' ), $this->rewriter->filter_content( $this->link( 'race.jpg' ) ) );

		// Another request, from the object cache.
		$this->set_private_cdn_files( array() );
		$this->assertSame( '<a href="' . self::CDN . 'race.jpg">x</a>', $this->rewriter->filter_content( $this->link( 'race.jpg' ) ) );
	}

	/**
	 * A link without attachment context finds the attachment of a size by its main file.
	 */
	public function test_size_link_without_context_finds_its_attachment() {
		$this->make_image( 'ctx', array( 'medium' ) );
		$id = $this->make_image( 'scaledimg', array( 'medium' ) );
		update_post_meta( $id, '_wp_attached_file', 'bnoglinks/scaledimg-scaled.jpg' );
		update_post_meta( $id, '_bnog_cdn_url', self::CDN . 'scaledimg-scaled.jpg' );

		$this->assertSame(
			'<a href="' . self::CDN . 'ctx-300x200.jpg">x</a>' . $this->link( 'ctx-1024x683.jpg' ) . '<a href="' . self::CDN . 'scaledimg-300x200.jpg">x</a>',
			$this->rewriter->filter_content( $this->link( 'ctx-300x200.jpg' ) . $this->link( 'ctx-1024x683.jpg' ) . $this->link( 'scaledimg-300x200.jpg' ) )
		);
	}

	/**
	 * While an attachment is being synced again, a file that is only on the CDN still
	 * goes there, also with a relative src (#46, keep_local_files off), and a new size
	 * that is here stays local.
	 */
	public function test_unsynced_attachment_in_content() {
		$this->make_files( 'resync-1024x683.jpg' );
		$id = $this->make_synced_attachment( 'resync.jpg', array( 'medium' => 'resync-300x200.jpg' ) );
		delete_post_meta( $id, '_bnog_synced' );

		$content = '<img class="wp-image-' . $id . '" src="/wp-content/uploads/bnoglinks/resync-300x200.jpg"><img class="wp-image-' . $id . '" src="' . $this->url . 'resync-1024x683.jpg">';

		$this->assertSame(
			'<img class="wp-image-' . $id . '" src="' . self::CDN . 'resync-300x200.jpg"><img class="wp-image-' . $id . '" src="' . $this->url . 'resync-1024x683.jpg">',
			$this->rewriter->filter_content( $content )
		);
	}

	/**
	 * Files outside uploads: those that are here stay local, others go to the CDN as before.
	 */
	public function test_site_url_outside_uploads() {
		$this->assertFileExists( ABSPATH . 'wp-includes/images/w-logo-blue.png' );

		$here = site_url( '/wp-includes/images/w-logo-blue.png' );
		$this->assertSame( $here, $this->rewriter->local_url_to_cdn( $here ) );
		$this->assertSame( 'https://test-zone.b-cdn.net/wp-includes/images/missing.png', $this->rewriter->local_url_to_cdn( site_url( '/wp-includes/images/missing.png' ) ) );
	}

	/**
	 * A single URL is decoded once: a name with a literal %20 is found, and found once.
	 */
	public function test_single_url_is_decoded_once() {
		global $wpdb;

		$this->make_files( 'literal%20name.jpg' );
		$this->make_synced_attachment( 'literal%20name.jpg' );
		$url = $this->url . 'literal%2520name.jpg';

		$this->assertSame( self::CDN . 'literal%2520name.jpg', $this->rewriter->local_url_to_cdn( $url ) );

		$queries = $wpdb->num_queries;
		$this->rewriter->local_url_to_cdn( $url );
		$this->assertSame( 0, $wpdb->num_queries - $queries );
	}

	/**
	 * Paths with a null byte or ../ are left alone, without looking at the disk.
	 *
	 * @dataProvider data_unsafe_paths
	 *
	 * @param string $name Name in the URL.
	 */
	public function test_unsafe_paths_are_left_alone( $name ) {
		$url = $this->url . $name;

		$this->assertSame( $url, $this->rewriter->local_url_to_cdn( $url ) );
		$this->assertSame( $this->link( $name ), $this->rewriter->filter_content( $this->link( $name ) ) );
	}

	public function data_unsafe_paths() {
		return array(
			'null byte'      => array( 'photo%00.jpg' ),
			'parent folder'  => array( '../../../wp-config.jpg' ),
			'encoded parent' => array( '%2E%2E/%2E%2E/photo.jpg' ),
		);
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

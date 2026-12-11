<?php
/**
 * Tests for files whose name on disk is in another Unicode form than the stored one.
 *
 * Regression (#51): a file named in decomposed form (NFD, as macOS often writes them)
 * while the database has the composed form (NFC), or the other way round, counted as
 * missing on file systems that compare bytes, such as ext4. The sync marked it
 * skipped, so it was never offloaded.
 *
 * macOS (APFS) finds a file by either form, so there the stored path exists already and
 * nothing is renamed. Tests check the requested CDN paths, which must use the stored
 * name everywhere, and check the names on disk only where the file system compares bytes.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_NFD_Filenames extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';
	const CDN     = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';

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

		if ( $this->names_are_bytes() && ! class_exists( 'Normalizer' ) ) {
			$this->markTestSkipped( 'Needs the intl extension on a file system that compares names as bytes.' );
		}
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/nfd-*' ) );
		unset( $_POST['nonce'] );
		parent::tear_down();
	}

	/**
	 * A name in composed form.
	 *
	 * @param string $suffix Rest of the name.
	 * @return string
	 */
	private static function nfc( $suffix = '.jpg' ) {
		return "nfd-caf\u{e9}" . $suffix;
	}

	/**
	 * The same name in decomposed form.
	 *
	 * @param string $suffix Rest of the name.
	 * @return string
	 */
	private static function nfd( $suffix = '.jpg' ) {
		return "nfd-cafe\u{301}" . $suffix;
	}

	/**
	 * Whether the file system tells the two forms of a name apart, as ext4 does.
	 *
	 * @return bool
	 */
	private function names_are_bytes() {
		$probe = $this->dir . '/' . self::nfd( '-probe' );
		touch( $probe );
		$found = file_exists( $this->dir . '/' . self::nfc( '-probe' ) );
		unlink( $probe );

		return ! $found;
	}

	/**
	 * Names in the test folder, as bytes.
	 *
	 * @return string[]
	 */
	private function names_on_disk() {
		return array_values( preg_grep( '/^nfd-/', scandir( $this->dir ) ) );
	}

	/**
	 * Write a test image.
	 *
	 * @param string $name File name.
	 */
	private function put_file( $name ) {
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/' . $name );
	}

	/**
	 * Create an image attachment.
	 *
	 * @param string   $name  Stored main file name.
	 * @param string[] $sizes Stored size file names, by size name.
	 * @return int Attachment ID.
	 */
	private function create_attachment( $name, $sizes = array() ) {
		$attachment_id = self::factory()->attachment->create_object( '2026/12/' . $name, 0, array( 'post_mime_type' => 'image/jpeg' ) );

		$metadata = array(
			'file'  => '2026/12/' . $name,
			'sizes' => array(),
		);
		foreach ( $sizes as $size => $file ) {
			$metadata['sizes'][ $size ] = array( 'file' => $file );
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );
		update_post_meta( $attachment_id, BNOG_Media_Handler::WAIT_META, time() - 1 );

		return $attachment_id;
	}

	public function test_syncs_a_decomposed_file_under_its_composed_name() {
		$this->put_file( self::nfd() );
		$this->put_file( self::nfd( '-150x150.jpg' ) );
		$attachment_id = $this->create_attachment( self::nfc(), array( 'thumbnail' => self::nfc( '-150x150.jpg' ) ) );

		$result = bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id );

		$this->assertTrue( $result );
		$this->assertEqualsCanonicalizing(
			array( self::STORAGE . self::nfc(), self::STORAGE . self::nfc( '-150x150.jpg' ) ),
			$this->requested_urls( 'PUT' )
		);
		$this->assertSame( self::CDN . self::nfc(), get_post_meta( $attachment_id, '_bnog_cdn_url', true ) );
		$this->assertSame( self::CDN . self::nfc( '-150x150.jpg' ), get_post_meta( $attachment_id, '_bnog_cdn_url_thumbnail', true ) );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
		$this->assertTrue( (bool) get_post_meta( $attachment_id, '_bnog_synced', true ) );

		// Where the forms are different files, the site's own URLs need the stored name too.
		if ( $this->names_are_bytes() ) {
			$this->assertEqualsCanonicalizing( array( self::nfc(), self::nfc( '-150x150.jpg' ) ), $this->names_on_disk() );
		}
	}

	public function test_syncs_a_composed_file_under_its_decomposed_name() {
		$this->put_file( self::nfc() );
		$attachment_id = $this->create_attachment( self::nfd() );

		$result = bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id );

		$this->assertTrue( $result );
		$this->assertSame( array( self::STORAGE . self::nfd() ), $this->requested_urls( 'PUT' ) );
		$this->assertSame( self::CDN . self::nfd(), get_post_meta( $attachment_id, '_bnog_cdn_url', true ) );

		if ( $this->names_are_bytes() ) {
			$this->assertSame( array( self::nfd() ), $this->names_on_disk() );
		}
	}

	public function test_deletes_both_files_after_upload_without_keep_local_files() {
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		$this->put_file( self::nfd() );
		$this->put_file( self::nfd( '-150x150.jpg' ) );
		$attachment_id = $this->create_attachment( self::nfc(), array( 'thumbnail' => self::nfc( '-150x150.jpg' ) ) );

		$result = bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id );

		$this->assertTrue( $result );
		$this->assertCount( 2, $this->requested_urls( 'PUT' ) );
		$this->assertSame( array(), $this->names_on_disk() );
	}

	public function test_uploads_sizes_left_after_the_main_file_was_offloaded() {
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		$this->put_file( self::nfd( '-150x150.jpg' ) );
		$attachment_id = $this->create_attachment( self::nfc(), array( 'thumbnail' => self::nfc( '-150x150.jpg' ) ) );
		update_post_meta( $attachment_id, '_bnog_cdn_url', self::CDN . self::nfc() );

		$result = bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id );

		$this->assertTrue( $result );
		$this->assertSame( array( self::STORAGE . self::nfc( '-150x150.jpg' ) ), $this->requested_urls( 'PUT' ) );
		$this->assertSame( array(), $this->names_on_disk() );
	}

	public function test_keeps_a_name_another_attachment_uses() {
		if ( ! $this->names_are_bytes() ) {
			$this->markTestSkipped( 'This file system finds a file by either form of its name, so the case cannot occur.' );
		}

		$this->put_file( self::nfd() );
		$attachment_id = $this->create_attachment( self::nfc() );
		$this->create_attachment( self::nfd() );

		$result = bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id );

		$this->assertWPError( $result );
		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
		$this->assertSame( array( self::nfd() ), $this->names_on_disk() );
		// Not missing, so not given up on for good.
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
		$this->assertSame( '', get_post_meta( $attachment_id, '_bnog_synced', true ) );
	}

	public function test_still_skips_a_file_missing_in_both_forms() {
		$attachment_id = $this->create_attachment( self::nfc() );

		$result = bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id );

		$this->assertSame( 'skipped', $result );
		$this->assertSame( 'file_not_found', get_post_meta( $attachment_id, '_bnog_sync_skipped', true ) );
		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
	}

	public function test_start_sync_retries_attachments_skipped_while_their_file_is_there() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nonce'] = wp_create_nonce( 'bnog_admin_nonce' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new WPDieException( 'ajax response sent' );
				};
			}
		);

		// Skipped by an earlier version.
		$this->put_file( self::nfd() );
		$found   = $this->create_attachment( self::nfc() );
		$missing = $this->create_attachment( self::nfc( '-gone.jpg' ) );
		foreach ( array( $found, $missing ) as $attachment_id ) {
			update_post_meta( $attachment_id, '_bnog_synced', true );
			update_post_meta( $attachment_id, '_bnog_sync_skipped', 'file_not_found' );
		}
		delete_option( 'bnog_upload_queue' );

		ob_start();
		try {
			bunny_net_offload_gelform()->media_handler->ajax_sync_media();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			ob_end_clean();
		}

		$this->assertSame( array( $found ), get_option( 'bnog_upload_queue' ) );
		$this->assertSame( '', get_post_meta( $found, '_bnog_sync_skipped', true ) );
		$this->assertSame( 'file_not_found', get_post_meta( $missing, '_bnog_sync_skipped', true ) );
		$this->assertTrue( (bool) get_post_meta( $missing, '_bnog_synced', true ) );
	}
}

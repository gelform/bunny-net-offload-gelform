<?php
/**
 * Tests that a new upload never takes the filename of an attachment whose
 * files exist only on the CDN.
 *
 * Regression: wp_unique_filename() only looks at the disk, so once local files
 * were removed, a second photo.jpg in the same month overwrote the first one's
 * CDN object, and deleting either attachment broke the other.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Filename_Collision extends BNOG_Unit_Test_Case {

	/**
	 * Absolute path of uploads/2026/12, without trailing slash.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'keep_local_files' => false ) );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
	}

	public function tear_down() {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Create an attachment record with no file on disk, as after offloading.
	 *
	 * @param string $file     Path relative to uploads.
	 * @param array  $metadata Extra attachment metadata.
	 * @return int Attachment ID.
	 */
	private function create_offloaded( $file, $metadata = array() ) {
		$attachment_id = self::factory()->attachment->create_object( $file, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $attachment_id, array_merge( array( 'file' => $file ), $metadata ) );

		return $attachment_id;
	}

	/**
	 * Upload a copy of a test image through wp_handle_sideload() and create its attachment.
	 *
	 * @param string $name   Filename to upload as.
	 * @param string $source Test image to copy.
	 * @return int Attachment ID.
	 */
	private function upload( $name, $source = 'canola.jpg' ) {
		$tmp = wp_tempnam( $name );
		copy( DIR_TESTDATA . '/images/' . $source, $tmp );

		$attachment_id = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			),
			0
		);
		$this->assertNotWPError( $attachment_id );

		return $attachment_id;
	}

	public function test_second_upload_does_not_overwrite_offloaded_attachment() {
		$first  = $this->upload( 'photo.jpg' );
		$this->assertFileDoesNotExist( get_attached_file( $first ) );
		$second = $this->upload( 'photo.jpg' );

		$this->assertSame( 'photo.jpg', basename( get_attached_file( $first ) ) );
		$this->assertSame( 'photo-1.jpg', basename( get_attached_file( $second ) ) );

		$puts = $this->requested_urls( 'PUT' );
		$this->assertNotEmpty( $puts );
		$this->assertSame( array_unique( $puts ), $puts, 'No CDN object may be written twice.' );

		// Deleting one attachment leaves the other's objects alone.
		wp_delete_attachment( $second, true );
		$this->assertEmpty( $this->requested_urls( 'DELETE', '/photo.jpg' ) );
	}

	public function test_name_is_reused_after_the_attachment_is_deleted() {
		wp_delete_attachment( $this->upload( 'photo.jpg' ), true );

		$this->assertSame( 'photo.jpg', basename( get_attached_file( $this->upload( 'photo.jpg' ) ) ) );
	}

	public function test_png_converted_to_jpeg_does_not_take_an_offloaded_name() {
		$this->configure_plugin(
			array(
				'keep_local_files'   => false,
				'convert_png_to_jpg' => true,
			)
		);
		$this->upload( 'photo.jpg' );

		$png = wp_tempnam( 'photo.png' );
		wp_get_image_editor( DIR_TESTDATA . '/images/canola.jpg' )->save( $png . '.png', 'image/png' );
		rename( $png . '.png', $png );
		$second = media_handle_sideload(
			array(
				'name'     => 'photo.png',
				'tmp_name' => $png,
			),
			0
		);

		$this->assertNotWPError( $second );
		$this->assertSame( 'photo-1.jpg', basename( get_attached_file( $second ) ) );
		$this->assertStringEndsWith( '/photo-1.jpg', get_post( $second )->guid );
	}

	/**
	 * @dataProvider data_names
	 *
	 * @param string[] $existing Offloaded main files, relative to uploads.
	 * @param string   $name     Requested name.
	 * @param string   $expected Name that should be given.
	 */
	public function test_names( $existing, $name, $expected ) {
		foreach ( $existing as $file ) {
			$this->create_offloaded( $file );
		}

		$this->assertSame( $expected, wp_unique_filename( $this->dir, $name ) );
		$this->assertEmpty( $this->http_requests );
	}

	public function data_names() {
		return array(
			'skips every taken number'            => array( array( '2026/12/photo.jpg', '2026/12/photo-1.jpg' ), 'photo.jpg', 'photo-2.jpg' ),
			'original of a -scaled file'          => array( array( '2026/12/photo-scaled.jpg' ), 'photo.jpg', 'photo-1.jpg' ),
			'original of an edited image'         => array( array( '2026/12/photo-e1765300000123.jpg' ), 'photo.jpg', 'photo-1.jpg' ),
			'own sizes would hit an existing one' => array( array( '2026/12/photo-300x200.jpg' ), 'photo.jpg', 'photo-1.jpg' ),
			'numbered name with a -scaled file'   => array( array( '2026/12/photo.jpg', '2026/12/photo-1-scaled.jpg' ), 'photo.jpg', 'photo-2.jpg' ),
			'size-like name'                      => array( array( '2026/12/photo-300x200-1.jpg' ), 'photo-300x200.jpg', 'photo-300x200-2.jpg' ),
			'case differs'                        => array( array( '2026/12/Photo.JPG' ), 'photo.jpg', 'photo-1.jpg' ),
			'uppercase extension'                 => array( array( '2026/12/photo.jpg' ), 'photo.JPG', 'photo-1.jpg' ),
			'underscore is not a wildcard'        => array( array( '2026/12/myXphoto.jpg' ), 'my_photo.jpg', 'my_photo.jpg' ),
			'underscore name is matched'          => array( array( '2026/12/my_photo.jpg' ), 'my_photo.jpg', 'my_photo-1.jpg' ),
			'not an image'                        => array( array( '2026/12/report.pdf' ), 'report.pdf', 'report-1.pdf' ),
			'other extension'                     => array( array( '2026/12/photo.png' ), 'photo.jpg', 'photo.jpg' ),
			'other month'                         => array( array( '2026/11/photo.jpg' ), 'photo.jpg', 'photo.jpg' ),
			'subfolder and uploads root'          => array( array( '2026/12/sub/photo.jpg', 'photo.jpg' ), 'photo.jpg', 'photo.jpg' ),
			'longer name with the same start'     => array( array( '2026/12/photo-banner.jpg', '2026/12/photos.jpg' ), 'photo.jpg', 'photo.jpg' ),
		);
	}

	/**
	 * Names stored only in attachment metadata: a size converted from PNG, and a PDF preview.
	 */
	public function test_generated_size_names_are_taken() {
		$this->create_offloaded( '2026/12/photo.jpg', array( 'sizes' => array( 'medium' => array( 'file' => 'photo-300x200-1.jpg' ) ) ) );
		$this->create_offloaded( '2026/12/report.pdf', array( 'sizes' => array( 'full' => array( 'file' => 'report-pdf.jpg' ) ) ) );

		$this->assertSame( 'photo-300x200-2.jpg', wp_unique_filename( $this->dir, 'photo-300x200.jpg' ) );
		$this->assertSame( 'report-pdf-1.jpg', wp_unique_filename( $this->dir, 'report-pdf.jpg' ) );
	}

	/**
	 * Files on disk and offloaded names are counted together.
	 */
	public function test_continues_core_numbering_and_skips_files_on_disk() {
		touch( $this->dir . '/photo.jpg' );
		$this->create_offloaded( '2026/12/photo-1.jpg' );
		touch( $this->dir . '/photo-2.jpg' );
		touch( $this->dir . '/photo-3-300x200.jpg' );

		$this->assertSame( 'photo-4.jpg', wp_unique_filename( $this->dir, 'photo.jpg' ) );
	}

	/**
	 * With JPEGs converted to WebP, photo.jpg and photo.webp would share size names.
	 */
	public function test_checks_alternate_extensions_of_converted_formats() {
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);
		$this->create_offloaded( '2026/12/photo.jpg' );

		$this->assertSame( 'photo-1.webp', wp_unique_filename( $this->dir, 'photo.webp' ) );
	}

	public function test_uploads_root_without_month_folders() {
		$this->create_offloaded( 'photo.jpg' );

		$this->assertSame( 'photo-1.jpg', wp_unique_filename( wp_upload_dir()['basedir'], 'photo.jpg' ) );
	}

	public function test_trashed_attachment_keeps_its_name() {
		$attachment_id = $this->create_offloaded( '2026/12/photo.jpg' );
		wp_update_post(
			array(
				'ID'          => $attachment_id,
				'post_status' => 'trash',
			)
		);

		$this->assertSame( 'photo-1.jpg', wp_unique_filename( $this->dir, 'photo.jpg' ) );
	}

	public function test_leaves_other_cases_alone() {
		global $wpdb;
		$this->create_offloaded( '2026/12/photo.jpg' );
		$keep = function ( $dir, $name ) {
			return $name;
		};

		$queries = $wpdb->num_queries;
		$this->assertSame( 'photo.jpg', wp_unique_filename( get_temp_dir() . 'bnog-none/2026/12', 'photo.jpg' ) );
		$this->assertSame( 'photo.jpg', wp_unique_filename( wp_upload_dir()['basedir'] . '-other/2026/12', 'photo.jpg' ) );
		$this->assertSame( 'photo.jpg', wp_unique_filename( $this->dir, 'photo.jpg', $keep ) );
		$this->assertSame( $queries, $wpdb->num_queries );

		delete_option( 'bnog_config' );
		$this->assertSame( 'photo.jpg', wp_unique_filename( $this->dir, 'photo.jpg' ) );
	}

	public function test_runs_one_query_however_many_names_are_taken() {
		global $wpdb;
		$this->create_offloaded( '2026/12/photo.jpg' );
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->create_offloaded( "2026/12/photo-{$i}.jpg" );
		}

		$queries = $wpdb->num_queries;
		$this->assertSame( 'photo-21.jpg', wp_unique_filename( $this->dir, 'photo.jpg' ) );
		$this->assertSame( 1, $wpdb->num_queries - $queries );
	}
}

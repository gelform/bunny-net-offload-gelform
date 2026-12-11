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

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';

/**
 * Image editor that "renders" any PDF as a test photo, so PDF previews can be
 * tested without Imagick and Ghostscript.
 */
class BNOG_Fake_PDF_Editor extends WP_Image_Editor_GD {

	public static function supports_mime_type( $mime_type ) {
		return 'application/pdf' === $mime_type || parent::supports_mime_type( $mime_type );
	}

	public function load() {
		$file = $this->file;

		if ( '.pdf' === substr( $file, -4 ) ) {
			$this->file = DIR_TESTDATA . '/images/canola.jpg';
		}

		$loaded     = parent::load();
		$this->file = $file;

		return $loaded;
	}
}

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
	 * @param string $file      Path relative to uploads.
	 * @param array  $metadata  Extra attachment metadata.
	 * @param string $mime_type MIME type.
	 * @return int Attachment ID.
	 */
	private function create_offloaded( $file, $metadata = array(), $mime_type = 'image/jpeg' ) {
		$attachment_id = self::factory()->attachment->create_object( $file, 0, array( 'post_mime_type' => $mime_type ) );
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
		$first = $this->upload( 'photo.jpg' );
		$this->assertFileDoesNotExist( get_attached_file( $first ) );
		$first_puts = $this->requested_urls( 'PUT' );
		$second     = $this->upload( 'photo.jpg' );

		$this->assertSame( 'photo.jpg', basename( get_attached_file( $first ) ) );
		$this->assertSame( 'photo-1.jpg', basename( get_attached_file( $second ) ) );

		$puts = $this->requested_urls( 'PUT' );
		$this->assertNotEmpty( $puts );
		$this->assertSame( array_unique( $puts ), $puts, 'No CDN object may be written twice.' );

		// Deleting one attachment leaves the other's objects alone.
		wp_delete_attachment( $second, true );
		$this->assertGreaterThan( 1, count( $first_puts ), 'The first upload should include sizes.' );
		$this->assertNotEmpty( $this->requested_urls( 'DELETE' ) );
		$this->assertEmpty( array_intersect( $this->requested_urls( 'DELETE' ), $first_puts ) );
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
	 * Names that can't be told from the main file.
	 *
	 * @dataProvider data_metadata_names
	 *
	 * @param string $main     Main file of the offloaded attachment.
	 * @param array  $metadata Its metadata.
	 * @param string $name     Requested name.
	 * @param string $expected Name that should be given.
	 */
	public function test_names_in_metadata_are_taken( $main, $metadata, $name, $expected ) {
		$this->create_offloaded( '2026/12/' . $main, $metadata );

		$this->assertSame( $expected, wp_unique_filename( $this->dir, $name ) );
	}

	public function data_metadata_names() {
		$sizes = function ( $file ) {
			return array( 'sizes' => array( 'medium' => array( 'file' => $file ) ) );
		};

		return array(
			'size left as PNG after conversion'    => array( 'photo.jpg', $sizes( 'photo-300x300.png' ), 'photo.png', 'photo-1.png' ),
			'size of a numbered main file'         => array( 'photo-1.jpg', $sizes( 'photo-300x300.jpg' ), 'photo.jpg', 'photo-2.jpg' ),
			'size converted from PNG'              => array( 'photo.jpg', $sizes( 'photo-300x200-1.jpg' ), 'photo-300x200.jpg', 'photo-300x200-2.jpg' ),
			'original of a converted -scaled file' => array( 'big-scaled-1.jpg', array( 'original_image' => 'big.png' ), 'big.png', 'big-1.png' ),
		);
	}

	/**
	 * Files named after their attachment's main file plus a suffix.
	 *
	 * @dataProvider data_suffixed_names
	 *
	 * @param string $main      Main file of the offloaded attachment.
	 * @param string $mime_type Its MIME type.
	 * @param array  $metadata  Its metadata.
	 * @param string $name      Requested name.
	 * @param string $expected  Name that should be given.
	 */
	public function test_suffixed_names_in_metadata_are_taken( $main, $mime_type, $metadata, $name, $expected ) {

		$this->create_offloaded( '2026/12/' . $main, $metadata, $mime_type );

		$this->assertSame( $expected, wp_unique_filename( $this->dir, $name ) );
	}

	public function data_suffixed_names() {
		$preview = function ( $stem ) {
			return array(
				'sizes' => array(
					'full'      => array( 'file' => "{$stem}-pdf.jpg" ),
					'thumbnail' => array( 'file' => "{$stem}-pdf-116x150.jpg" ),
				),
			);
		};
		$gif     = array(
			'animated_video'        => 'anim-video.mp4',
			'animated_video_poster' => 'anim-poster.jpg',
		);

		return array(
			'PDF preview'                   => array( 'report.pdf', 'application/pdf', $preview( 'report' ), 'report-pdf.jpg', 'report-pdf-1.jpg' ),
			'preview of a numbered PDF'     => array( 'report-1.pdf', 'application/pdf', $preview( 'report-1' ), 'report-1-pdf.jpg', 'report-1-pdf-1.jpg' ),
			'preview of a hyphenated PDF'   => array( 'annual-report.pdf', 'application/pdf', $preview( 'annual-report' ), 'annual-report-pdf.jpg', 'annual-report-pdf-1.jpg' ),
			'GIF poster'                    => array( 'anim.gif', 'image/gif', $gif, 'anim-poster.jpg', 'anim-poster-1.jpg' ),
			'GIF video'                     => array( 'anim.gif', 'image/gif', $gif, 'anim-video.mp4', 'anim-video-1.mp4' ),
			'suffix the attachment lacks'   => array( 'report.pdf', 'application/pdf', $preview( 'report' ), 'report-summary.jpg', 'report-summary.jpg' ),
			'main file in a subfolder'      => array( 'report-pdf-files/report.pdf', 'application/pdf', $preview( 'report' ), 'report-pdf.jpg', 'report-pdf.jpg' ),
		);
	}

	/**
	 * An image uploaded under the name of an offloaded PDF's preview gets another name.
	 */
	public function test_upload_does_not_overwrite_offloaded_pdf_preview() {
		$this->configure_plugin(
			array(
				'sync_all_files'   => true,
				'keep_local_files' => false,
			)
		);
		add_filter(
			'wp_image_editors',
			function () {
				return array( 'BNOG_Fake_PDF_Editor' );
			}
		);
		file_put_contents( $this->dir . '/report.pdf', '%PDF-1.4' );
		$pdf = self::factory()->attachment->create_object( '2026/12/report.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		wp_update_attachment_metadata( $pdf, wp_generate_attachment_metadata( $pdf, $this->dir . '/report.pdf' ) );
		$this->assertSame( 'report-pdf.jpg', $this->size_files( $pdf )['full'] );
		$this->assertFileDoesNotExist( $this->dir . '/report-pdf.jpg' );

		$image = $this->upload( 'report-pdf.jpg' );

		$this->assertSame( 'report-pdf-1.jpg', basename( get_attached_file( $image ) ) );
		$puts = $this->requested_urls( 'PUT' );
		$this->assertSame( array_unique( $puts ), $puts, 'No CDN object may be written twice.' );
	}

	/**
	 * A plugin can keep a shared main file from being deleted, but not its sizes, so a
	 * PDF on disk doesn't mean its preview is. Only WordPress making the preview of
	 * that very PDF may reuse the name.
	 */
	public function test_preview_of_a_pdf_kept_on_disk_is_still_taken() {
		$this->configure_plugin(
			array(
				'sync_all_files'   => true,
				'keep_local_files' => false,
			)
		);
		add_filter(
			'wp_image_editors',
			function () {
				return array( 'BNOG_Fake_PDF_Editor' );
			}
		);
		add_filter(
			'wp_delete_file',
			function ( $file ) {
				return '.pdf' === substr( $file, -4 ) ? '' : $file;
			}
		);
		file_put_contents( $this->dir . '/report.pdf', '%PDF-1.4' );
		$pdf = self::factory()->attachment->create_object( '2026/12/report.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		wp_update_attachment_metadata( $pdf, wp_generate_attachment_metadata( $pdf, $this->dir . '/report.pdf' ) );
		$files = $this->size_files( $pdf );
		$this->assertFileExists( $this->dir . '/report.pdf' );
		$this->assertFileDoesNotExist( $this->dir . '/report-pdf.jpg' );

		$image = $this->upload( 'report-pdf.jpg' );

		$this->assertSame( 'report-pdf-1.jpg', basename( get_attached_file( $image ) ) );
		$puts = $this->requested_urls( 'PUT' );
		$this->assertSame( array_unique( $puts ), $puts, 'No CDN object may be written twice.' );

		// Regenerating the PDF's own preview keeps its name.
		$this->assertSame( $files, $this->regenerate( $pdf ) );
	}

	/**
	 * Only the name WordPress asks for right after opening the PDF to make its preview.
	 */
	public function test_pdf_preview_exception_is_one_shot() {
		$this->create_offloaded( '2026/12/report.pdf', array( 'sizes' => array( 'full' => array( 'file' => 'report-pdf.jpg' ) ) ), 'application/pdf' );
		$pdf   = $this->dir . '/report.pdf';
		$start = function () use ( $pdf ) {
			apply_filters( 'fallback_intermediate_image_sizes', array( 'thumbnail' ), array() );
			wp_get_image_editor_output_format( $pdf, 'application/pdf' );
		};

		$start();
		$this->assertSame( 'report-pdf.jpg', wp_unique_filename( $this->dir, 'report-pdf.jpg' ) );
		$this->assertSame( 'report-pdf-1.jpg', wp_unique_filename( $this->dir, 'report-pdf.jpg' ) );

		// WordPress couldn't open the PDF, so never asked.
		$start();
		apply_filters( 'wp_generate_attachment_metadata', array(), 0, 'create' );
		$this->assertSame( 'report-pdf-1.jpg', wp_unique_filename( $this->dir, 'report-pdf.jpg' ) );

		// A PDF opened for anything else.
		wp_get_image_editor_output_format( $pdf, 'application/pdf' );
		$this->assertSame( 'report-pdf-1.jpg', wp_unique_filename( $this->dir, 'report-pdf.jpg' ) );

		// Another PDF's preview.
		apply_filters( 'fallback_intermediate_image_sizes', array( 'thumbnail' ), array() );
		wp_get_image_editor_output_format( $this->dir . '/other.pdf', 'application/pdf' );
		$this->assertSame( 'report-pdf-1.jpg', wp_unique_filename( $this->dir, 'report-pdf.jpg' ) );
	}

	/**
	 * With JPEG mapped to WebP, a resized image is renamed after it is written.
	 */
	public function test_mapped_resize_does_not_take_an_offloaded_preview() {
		if ( ! WP_Image_Editor_GD::test() || ! WP_Image_Editor_GD::supports_mime_type( 'image/webp' ) ) {
			$this->markTestSkipped( 'GD does not support WebP here.' );
		}
		add_filter(
			'wp_image_editors',
			function () {
				return array( 'WP_Image_Editor_GD' );
			}
		);
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);
		$this->create_offloaded( '2026/12/report.pdf', array( 'sizes' => array( 'full' => array( 'file' => 'report-pdf.webp' ) ) ), 'application/pdf' );
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->dir . '/report-pdf.jpg' );

		$result = bunny_net_offload_gelform()->image_processor->process( $this->dir . '/report-pdf.jpg', array( 'max_width' => 300 ) );

		$this->assertSame( $this->dir . '/report-pdf-1.webp', $result );
	}

	/**
	 * After writing a file, only its exact name matters, not the names it derives from.
	 */
	public function test_exact_name_check() {
		$this->create_offloaded( '2026/12/photo.jpg', array( 'sizes' => array( 'thumbnail' => array( 'file' => 'photo-150x150.webp' ) ) ) );
		$handler = bunny_net_offload_gelform()->media_handler;

		$this->assertTrue( $handler->is_attachment_filename( $this->dir . '/photo-150x150.webp' ) );
		$this->assertTrue( $handler->is_attachment_filename( $this->dir . '/Photo.JPG' ) );
		$this->assertFalse( $handler->is_attachment_filename( $this->dir . '/photo.webp' ) );
		$this->assertFalse( $handler->is_attachment_filename( get_temp_dir() . 'photo.jpg' ) );
	}

	/**
	 * An edited PNG that was then converted keeps its original only in the backup sizes.
	 */
	public function test_backup_names_are_taken() {
		$attachment_id = $this->create_offloaded( '2026/12/photo-e1765300000123.jpg' );
		update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => 'photo.png' ) ) );

		$this->assertSame( 'photo-1.png', wp_unique_filename( $this->dir, 'photo.png' ) );
	}

	/**
	 * Regenerate an attachment's sizes like `wp media regenerate`: delete the old
	 * size files, then generate while the old metadata is still stored.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[] Size filenames.
	 */
	private function regenerate( $attachment_id ) {
		$file = get_attached_file( $attachment_id );

		foreach ( $this->size_files( $attachment_id ) as $size_file ) {
			wp_delete_file( dirname( $file ) . '/' . $size_file );
		}

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );

		return $this->size_files( $attachment_id );
	}

	/**
	 * Size filenames of an attachment, keyed by size name.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	private function size_files( $attachment_id ) {
		return wp_list_pluck( wp_get_attachment_metadata( $attachment_id )['sizes'], 'file' );
	}

	/**
	 * @dataProvider data_sync_all_files
	 *
	 * @param bool $sync_all Whether PDFs are synced to the CDN.
	 */
	public function test_pdf_preview_names_are_stable_across_regeneration( $sync_all ) {
		$this->configure_plugin( array( 'sync_all_files' => $sync_all ) );
		add_filter(
			'wp_image_editors',
			function () {
				return array( 'BNOG_Fake_PDF_Editor' );
			}
		);
		file_put_contents( $this->dir . '/report.pdf', '%PDF-1.4' );
		$attachment_id = self::factory()->attachment->create_object( '2026/12/report.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $this->dir . '/report.pdf' ) );

		$files = $this->size_files( $attachment_id );
		$this->assertSame( 'report-pdf.jpg', $files['full'] );
		$this->assertSame( $sync_all, (bool) get_post_meta( $attachment_id, '_bnog_synced', true ) );

		$this->assertSame( $files, $this->regenerate( $attachment_id ) );
		$this->assertSame( $files, $this->regenerate( $attachment_id ) );
	}

	public function data_sync_all_files() {
		return array(
			'local'  => array( false ),
			'synced' => array( true ),
		);
	}

	/**
	 * A transparent PNG whose cropped thumbnail is opaque: re-sync converts only the thumbnail.
	 */
	public function test_converted_names_are_stable_across_regeneration_and_resync() {
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		$image = imagecreatetruecolor( 900, 300 );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 255, 0, 0, 0 ) );
		imagefilledrectangle( $image, 0, 0, 200, 299, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagepng( $image, $this->dir . '/logo.png' );
		if ( PHP_VERSION_ID < 80000 ) { imagedestroy( $image ); } // No-op (and deprecated) since PHP 8.0.

		$attachment_id = self::factory()->attachment->create_object( '2026/12/logo.png', 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $this->dir . '/logo.png' ) );
		$handler   = bunny_net_offload_gelform()->media_handler;
		$generated = $this->size_files( $attachment_id );

		$this->assertTrue( $handler->sync_attachment( $attachment_id, true ) );
		$converted = $this->size_files( $attachment_id );
		$this->assertSame( 'logo-150x150-1.jpg', $converted['thumbnail'] );
		$this->assertSame( 'logo-300x100.png', $converted['medium'] );

		$this->assertSame( $generated, $this->regenerate( $attachment_id ) );
		$this->assertTrue( $handler->sync_attachment( $attachment_id, true ) );
		$this->assertSame( $converted, $this->size_files( $attachment_id ) );
		$this->assertSame( 'logo.png', basename( get_attached_file( $attachment_id ) ) );
	}

	/**
	 * WordPress 7.1+ uploads sizes made in the browser one by one for an existing
	 * attachment, and drops the number wp_unique_filename() adds to their names.
	 */
	public function test_size_sideloaded_for_its_own_attachment_keeps_its_name() {
		if ( ! method_exists( 'WP_REST_Attachments_Controller', 'sideload_item' ) ) {
			$this->markTestSkipped( 'Needs the REST sideload endpoint.' );
		}

		$attachment_id = $this->create_offloaded( '2026/12/photo.jpg', array( 'sizes' => array( 'medium' => array( 'file' => 'photo-300x225.jpg' ) ) ) );
		$editor        = wp_get_image_editor( DIR_TESTDATA . '/images/canola.jpg' );
		$editor->resize( 300, 300 );
		$size = $editor->save( get_temp_dir() . 'bnog-sideload.jpg' );

		$request = new WP_REST_Request( 'POST', "/wp/v2/media/{$attachment_id}/sideload" );
		$request->set_param( 'id', $attachment_id );
		$request->set_param( 'image_size', 'medium' );
		$request->set_param( 'convert_format', false );
		$request->set_header( 'Content-Type', 'image/jpeg' );
		$request->set_header( 'Content-Disposition', 'attachment; filename=photo-300x225.jpg' );
		$request->set_body( file_get_contents( $size['path'] ) );
		unlink( $size['path'] );

		$response = ( new WP_REST_Attachments_Controller( 'attachment' ) )->sideload_item( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'photo-300x225.jpg', $response->get_data()['file'] );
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

	public function test_query_count_does_not_grow_with_taken_names() {
		global $wpdb;
		$this->create_offloaded( '2026/12/photo.jpg' );
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->create_offloaded( "2026/12/photo-{$i}.jpg" );
		}

		$queries = $wpdb->num_queries;
		$this->assertSame( 'photo-21.jpg', wp_unique_filename( $this->dir, 'photo.jpg' ) );
		$this->assertSame( 2, $wpdb->num_queries - $queries );
	}
}

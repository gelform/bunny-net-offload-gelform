<?php
/**
 * Tests for compressing images that are already within the size limits,
 * and for EXIF orientation when process() re-saves a photo.
 *
 * @package BunnyNetOffloadGelform
 */

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';

// Image editors that fail while saving, each after writing part of the file.

// Returns an error, as when the encoder fails.
class BNOG_Failing_Image_Editor extends WP_Image_Editor_GD {
	public function save( $destfilename = null, $mime_type = null ) {
		file_put_contents( $destfilename, 'partial' );
		return new WP_Error( 'image_save_error', 'Image Editor Save Failed' );
	}
}

// Throws, as a third-party editor might.
class BNOG_Throwing_Image_Editor extends WP_Image_Editor_GD {
	public function save( $destfilename = null, $mime_type = null ) {
		file_put_contents( $destfilename, 'partial' );
		throw new RuntimeException( 'Encoder crashed' );
	}
}

// Reports success for an incomplete file, as GD can when the disk is full.
class BNOG_Truncating_Image_Editor extends WP_Image_Editor_GD {
	public function save( $destfilename = null, $mime_type = null ) {
		$saved = parent::save( $destfilename, $mime_type );
		file_put_contents( $saved['path'], substr( file_get_contents( $saved['path'] ), 0, -500 ) );
		return $saved;
	}
}

class BNOG_Test_Image_Compression extends BNOG_Unit_Test_Case {

	/**
	 * Image processor instance.
	 *
	 * @var BNOG_Image_Processor
	 */
	private $processor;

	/**
	 * Directory holding only the file under test, so leftovers are easy to spot.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->processor = new BNOG_Image_Processor();
		$this->dir       = get_temp_dir() . uniqid( 'bnog_compression_' );
		mkdir( $this->dir );
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
		parent::tear_down();
	}

	/**
	 * Copy a WordPress test image into the test directory.
	 *
	 * @param string $name Fixture file name.
	 * @param string $as   Optional. Name for the copy.
	 * @return string Path to the copy.
	 */
	private function fixture( $name, $as = '' ) {
		$file = $this->dir . '/' . ( $as ? $as : $name );
		copy( DIR_TESTDATA . '/images/' . $name, $file );
		return $file;
	}

	/**
	 * Use one image editor class, skipping the test if it can't handle the type.
	 *
	 * @param string $class Editor class.
	 * @param string $mime  MIME type the test needs.
	 */
	private function use_editor( $class, $mime = 'image/jpeg' ) {
		if ( ! call_user_func( array( $class, 'test' ) ) || ! call_user_func( array( $class, 'supports_mime_type' ), $mime ) ) {
			$this->markTestSkipped( "$class does not support $mime here." );
		}

		add_filter(
			'wp_image_editors',
			function () use ( $class ) {
				return array( $class );
			}
		);
	}

	/**
	 * Run process() and check it kept the path and left no other file behind.
	 *
	 * @param string $file    Image path.
	 * @param array  $options Processing options.
	 */
	private function process( $file, $options = array() ) {
		$this->assertSame( $file, $this->processor->process( $file, $options ) );
		$this->assertSame( array( $file ), glob( $this->dir . '/*' ), 'No temporary file may be left behind.' );
		clearstatcache();
	}

	/**
	 * Assert that process() leaves a file byte-identical.
	 *
	 * @param string $file    Image path.
	 * @param array  $options Processing options.
	 */
	private function assert_untouched( $file, $options = array() ) {
		$before = md5_file( $file );
		$this->process( $file, $options );
		$this->assertSame( $before, md5_file( $file ) );
	}

	/**
	 * Mean difference (0-255) between two images, compared as 24x24 thumbnails.
	 *
	 * @param resource|GdImage $a First image.
	 * @param resource|GdImage $b Second image.
	 * @return float
	 */
	private function image_difference( $a, $b ) {
		$thumbs = array();
		foreach ( array( $a, $b ) as $image ) {
			$thumb = imagecreatetruecolor( 24, 24 );
			imagecopyresampled( $thumb, $image, 0, 0, 0, 0, 24, 24, imagesx( $image ), imagesy( $image ) );
			$thumbs[] = $thumb;
		}

		$total = 0;
		for ( $x = 0; $x < 24; $x++ ) {
			for ( $y = 0; $y < 24; $y++ ) {
				$total += abs( ( imagecolorat( $thumbs[0], $x, $y ) >> 8 & 0xFF ) - ( imagecolorat( $thumbs[1], $x, $y ) >> 8 & 0xFF ) );
			}
		}

		return $total / ( 24 * 24 );
	}

	/**
	 * Assert that a processed photo is stored upright and no longer tagged as rotated.
	 *
	 * @param string $file    Processed file.
	 * @param string $fixture Original fixture.
	 * @param int    $angle   Counter-clockwise angle that makes the fixture upright.
	 */
	private function assert_upright( $file, $fixture, $angle ) {
		$exif = @exif_read_data( $file );
		$this->assertContains( isset( $exif['Orientation'] ) ? $exif['Orientation'] : 1, array( 0, 1 ) );

		$raw = imagecreatefromjpeg( DIR_TESTDATA . '/images/' . $fixture );
		$this->assertLessThan( 5, $this->image_difference( imagerotate( $raw, $angle, 0 ), imagecreatefromjpeg( $file ) ) );
	}

	public function data_editors() {
		return array(
			'GD'      => array( 'WP_Image_Editor_GD' ),
			'Imagick' => array( 'WP_Image_Editor_Imagick' ),
		);
	}

	public function data_compressible() {
		$cases = array();
		foreach ( $this->data_editors() as $name => $editor ) {
			$cases[ "$name JPEG" ]             = array( $editor[0], 'canola.jpg', 'canola.jpg', 'image/jpeg' );
			$cases[ "$name JPEG, .JPG" ]       = array( $editor[0], 'canola.jpg', 'CANOLA.JPG', 'image/jpeg' );
			$cases[ "$name WebP" ]             = array( $editor[0], 'webp-lossy.webp', 'photo.webp', 'image/webp' );
			$cases[ "$name transparent WebP" ] = array( $editor[0], 'webp-transparent.webp', 'logo.webp', 'image/webp' );
		}
		return $cases;
	}

	/**
	 * Images within the limits are compressed, and a second run changes nothing.
	 *
	 * WebP is less stable than JPEG: at very low quality, a few images save enough
	 * to be compressed twice before they settle.
	 *
	 * @dataProvider data_compressible
	 */
	public function test_compresses_within_limits( $editor, $fixture, $name, $mime ) {
		$this->use_editor( $editor, $mime );
		$file    = $this->fixture( $fixture, $name );
		$before  = filesize( $file );
		$size    = getimagesize( $file );
		$options = array(
			'jpeg_quality' => 20,
			'webp_quality' => 20,
		);

		$this->process( $file, $options );

		$this->assertLessThan( $before * 0.75, filesize( $file ) );
		$after = getimagesize( $file );
		$this->assertSame( array( $size[0], $size[1], $mime ), array( $after[0], $after[1], $after['mime'] ) );

		// "Resize and Compress Files" may run any number of times.
		$this->assert_untouched( $file, $options );
	}

	/**
	 * A resized image isn't compressed a second time by the next run.
	 */
	public function test_second_run_after_resize_changes_nothing() {
		$file    = $this->fixture( 'canola.jpg' );
		$options = array(
			'max_width'    => 300,
			'max_height'   => 300,
			'jpeg_quality' => 60,
		);

		$this->process( $file, $options );
		$this->assertSame( 300, getimagesize( $file )[0] );
		$this->assert_untouched( $file, $options );
	}

	public function test_transparent_webp_stays_transparent() {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		$file   = $this->fixture( 'webp-transparent.webp' );
		$alphas = function () use ( $file ) {
			$image = imagecreatefromwebp( $file );
			$count = 0;
			for ( $x = 0; $x < imagesx( $image ); $x += 10 ) {
				for ( $y = 0; $y < imagesy( $image ); $y += 10 ) {
					$count += ( imagecolorat( $image, $x, $y ) >> 24 & 0x7F ) > 64 ? 1 : 0;
				}
			}
			return $count;
		};
		$before = $alphas();
		$this->assertGreaterThan( 0, $before );

		$this->process( $file, array( 'webp_quality' => 20 ) );
		$this->assertEqualsWithDelta( $before, $alphas(), $before * 0.05 );
	}

	/**
	 * Re-encoding at a higher quality than the source would grow the file.
	 */
	public function test_never_makes_a_file_larger() {
		$this->assert_untouched( $this->fixture( 'waffles.jpg' ), array( 'jpeg_quality' => 100 ) );
	}

	public function data_left_alone() {
		return array(
			'PNG'                        => array( 'test-image.png', 'image.png' ),
			'GIF'                        => array( 'test-image.gif', 'image.gif' ),
			'lossless WebP'              => array( 'webp-lossless.webp', 'image.webp' ),
			'WebP with EXIF orientation' => array( 'test-image-rotated-90cw.webp', 'image.webp' ),
			'animated WebP'              => array( 'webp-animated.webp', 'image.webp' ),
			'PNG named .jpg'             => array( 'transparent.png', 'image.jpg' ),
		);
	}

	/**
	 * @dataProvider data_left_alone
	 */
	public function test_left_alone_within_limits( $fixture, $name ) {
		$this->assert_untouched(
			$this->fixture( $fixture, $name ),
			array(
				'jpeg_quality' => 5,
				'webp_quality' => 5,
			)
		);
	}

	/**
	 * Saving an animated WebP would keep only its first frame.
	 */
	public function test_animated_webp_over_limits_is_not_flattened() {
		$this->assert_untouched(
			$this->fixture( 'webp-animated.webp' ),
			array(
				'max_width'  => 50,
				'max_height' => 50,
			)
		);
	}

	/**
	 * A site-wide JPEG-to-WebP mapping must not put WebP data in a .jpg file.
	 */
	public function test_ignores_output_format_mapping() {
		$file = $this->fixture( 'canola.jpg' );
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);

		$this->process( $file, array( 'jpeg_quality' => 20 ) );

		$this->assertLessThan( 203156 / 2, filesize( $file ) );
		$this->assertSame( 'image/jpeg', getimagesize( $file )['mime'] );
		$this->assertSame( array( 'image/jpeg' => 'image/webp' ), apply_filters( 'image_editor_output_format', array(), '', '' ) );
	}

	public function data_broken_editors() {
		return array(
			'save error'       => array( 'BNOG_Failing_Image_Editor' ),
			'exception'        => array( 'BNOG_Throwing_Image_Editor' ),
			'truncated output' => array( 'BNOG_Truncating_Image_Editor' ),
		);
	}

	/**
	 * A failed compression keeps the original and lets the upload continue.
	 *
	 * @dataProvider data_broken_editors
	 */
	public function test_failed_compression_keeps_original( $editor ) {
		$this->use_editor( $editor );
		$this->configure_plugin( array( 'jpeg_quality' => 20 ) );
		$file   = $this->fixture( 'canola.jpg' );
		$upload = array(
			'file' => $file,
			'url'  => 'https://example.org/canola.jpg',
			'type' => 'image/jpeg',
		);

		$this->assert_untouched( $file );
		$this->assertSame( $upload, bunny_net_offload_gelform()->media_handler->handle_upload( $upload ) );
	}

	public function test_truncated_webp_is_rejected() {
		$this->use_editor( 'BNOG_Truncating_Image_Editor', 'image/webp' );
		$this->assert_untouched( $this->fixture( 'webp-lossy.webp' ), array( 'webp_quality' => 20 ) );
	}

	/**
	 * Photos that need rotating are left for WordPress to rotate.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_photo_that_needs_rotating_is_left_alone( $editor ) {
		$this->use_editor( $editor );
		$options = array( 'jpeg_quality' => 30 );

		$this->assert_untouched( $this->fixture( 'test-image-rotated-90ccw.jpg', 'photo.jpg' ), $options );
		$this->assert_untouched( $this->fixture( 'test-image-upside-down.jpg', 'photo.jpg' ), $options );
	}

	/**
	 * If a site turns off EXIF rotation, the orientation tag must survive.
	 *
	 * @requires extension exif
	 */
	public function test_keeps_orientation_tag_when_rotation_is_disabled() {
		add_filter( 'wp_image_maybe_exif_rotate', '__return_false' );
		$this->assert_untouched( $this->fixture( 'test-image-rotated-90ccw.jpg' ), array( 'jpeg_quality' => 30 ) );
	}

	/**
	 * Resizing keeps rotated photos upright, and the limits apply to the upright image.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_resizing_keeps_photo_upright( $editor ) {
		$this->use_editor( $editor );

		$cases = array(
			// max_width, max_height, expected size of the upright 1800x1200 photo.
			array( 600, 600, array( 600, 400 ) ),
			array( 900, 300, array( 450, 300 ) ),
			array( 1500, 2000, array( 1500, 1000 ) ), // Only too wide once upright.
		);

		foreach ( $cases as $case ) {
			$file = $this->fixture( 'test-image-rotated-90ccw.jpg' );
			$this->process(
				$file,
				array(
					'max_width'  => $case[0],
					'max_height' => $case[1],
				)
			);
			$this->assertSame( $case[2], array_slice( getimagesize( $file ), 0, 2 ) );
			$this->assert_upright( $file, 'test-image-rotated-90ccw.jpg', 270 );
		}
	}

	/**
	 * WordPress also rotates photos on upload: the two must not add up.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_uploaded_photo_is_rotated_once( $editor ) {
		$this->use_editor( $editor );
		$this->configure_plugin( array( 'jpeg_quality' => 30 ) );

		$id = media_handle_sideload(
			array(
				'name'     => 'photo.jpg',
				'tmp_name' => $this->fixture( 'test-image-rotated-90ccw.jpg' ),
			)
		);
		$this->assertIsInt( $id );

		$file     = get_attached_file( $id );
		$metadata = wp_get_attachment_metadata( $id );
		$this->assertSame( array( 1800, 1200 ), array( $metadata['width'], $metadata['height'] ) );
		$this->assert_upright( $file, 'test-image-rotated-90ccw.jpg', 270 );

		wp_delete_attachment( $id, true );
	}

	/**
	 * Raw metadata segments of a JPEG (APP1, APP2 and APP13), in file order.
	 *
	 * @param string $file JPEG path.
	 * @return array
	 */
	private function metadata_segments( $file ) {
		$data     = file_get_contents( $file );
		$segments = array();
		for ( $i = 2; "\xDA" !== $data[ $i + 1 ]; $i += $length ) {
			$length = 2 + unpack( 'n', substr( $data, $i + 2, 2 ) )[1];
			if ( in_array( $data[ $i + 1 ], array( "\xE1", "\xE2", "\xED" ), true ) ) {
				$segments[] = substr( $data, $i, $length );
			}
		}
		return $segments;
	}

	/**
	 * Only the colour profile segments of a JPEG.
	 *
	 * @param string $file JPEG path.
	 * @return array
	 */
	private function icc_segments( $file ) {
		return array_values(
			array_filter(
				$this->metadata_segments( $file ),
				function ( $segment ) {
					return 'ICC_PROFILE' === substr( $segment, 4, 11 );
				}
			)
		);
	}

	/**
	 * Build a JPEG segment.
	 *
	 * @param string $marker Marker byte.
	 * @param string $data   Segment data.
	 * @return string
	 */
	private function segment( $marker, $data ) {
		return "\xFF" . $marker . pack( 'n', strlen( $data ) + 2 ) . $data;
	}

	/**
	 * Copy a fixture, inserting bytes straight after its start-of-image marker.
	 *
	 * @param string $fixture Fixture file name.
	 * @param string $bytes   Bytes to insert.
	 * @return string Path to the copy.
	 */
	private function fixture_with( $fixture, $bytes ) {
		$file = $this->fixture( $fixture, 'image.jpg' );
		file_put_contents( $file, substr_replace( file_get_contents( $file ), $bytes, 2, 0 ) );
		return $file;
	}

	/**
	 * Compression runs before WordPress reads the title, caption and so on from the file.
	 *
	 * @dataProvider data_editors
	 */
	public function test_upload_still_imports_image_metadata( $editor ) {
		$this->use_editor( $editor );
		$this->configure_plugin( array( 'jpeg_quality' => 10 ) );

		foreach ( array( '2004-07-22-DSC_0007.jpg', 'IPTC-PhotometadataRef-Std2025.1.jpg' ) as $fixture ) {
			$original = DIR_TESTDATA . '/images/' . $fixture;
			$expected = wp_read_image_metadata( $original );
			$this->assertNotEmpty( $expected['title'] );
			$this->assertNotEmpty( $expected['credit'] . $expected['copyright'] );

			$id = media_handle_sideload(
				array(
					'name'     => 'photo.jpg',
					'tmp_name' => $this->fixture( $fixture ),
				)
			);
			$this->assertIsInt( $id );

			$file = get_attached_file( $id );
			clearstatcache();
			$this->assertLessThan( filesize( $original ) * 0.9, filesize( $file ), 'The upload should have been compressed.' );
			$this->assertSame( $expected, wp_get_attachment_metadata( $id )['image_meta'] + array( 'alt' => $expected['alt'] ) );
			$this->assertSame( $expected['title'], get_post( $id )->post_title );
			$this->assertSame( $expected['caption'], get_post( $id )->post_content );
			$this->assertSame( $expected['alt'], (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
			$this->assertSame( $this->icc_segments( $original ), $this->icc_segments( $file ) );

			wp_delete_attachment( $id, true );
		}
	}

	/**
	 * GD drops every metadata segment, so each is copied back once, byte for byte.
	 */
	public function test_gd_keeps_all_metadata_segments() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$icc      = $this->segment( "\xE2", "ICC_PROFILE\0\x01\x02" . str_repeat( 'a', 60000 ) )
			. $this->segment( "\xE2", "ICC_PROFILE\0\x02\x02" . str_repeat( 'b', 500 ) );
		$file     = $this->fixture_with( 'canola.jpg', $icc );
		$expected = $this->metadata_segments( $file );
		$this->assertCount( 2, $expected );

		$this->process( $file, array( 'jpeg_quality' => 20 ) );

		$this->assertLessThan( 203156 / 2, filesize( $file ) );
		$this->assertSame( $expected, $this->metadata_segments( $file ) );
		$this->assertNotFalse( imagecreatefromjpeg( $file ) );
		$this->assert_untouched( $file, array( 'jpeg_quality' => 20 ) );
	}

	/**
	 * Files that can't be re-encoded without losing something are left alone.
	 */
	public function test_jpeg_that_would_lose_content_is_left_alone() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$options = array( 'jpeg_quality' => 5 );

		// Several images in one file, such as a photo with an HDR gain map.
		$this->assert_untouched( $this->fixture_with( 'canola.jpg', $this->segment( "\xE2", "MPF\0data" ) ), $options );

		// Anything but a marker between segments (here, padding).
		$this->assert_untouched( $this->fixture_with( 'canola.jpg', $this->segment( "\xFE", 'comment' ) . "\xFF" ), $options );

		// These fixtures are tiny: a long comment, which GD drops, makes sure there are bytes to save.
		$comment = $this->segment( "\xFE", str_repeat( 'x', 60000 ) );

		// GD would convert CMYK to RGB.
		$this->assert_untouched( $this->fixture_with( 'test-image-cmyk.jpg', $comment ), $options );

		// GD saves greyscale as RGB, which the profile wouldn't fit.
		$icc = $this->segment( "\xE2", "ICC_PROFILE\0\x01\x01grey" );
		$this->assert_untouched( $this->fixture_with( 'test-image-grayscale.jpg', $icc . $comment ), $options );

		// Data after the image, such as the video of a motion photo.
		$file = $this->fixture( 'canola.jpg', 'image.jpg' );
		file_put_contents( $file, 'video', FILE_APPEND );
		$this->assert_untouched( $file, $options );
	}

	public function data_webp_metadata() {
		return array(
			'colour profile' => array( 'ICCP' ),
			'EXIF'           => array( 'EXIF' ),
			'XMP'            => array( 'XMP ' ),
		);
	}

	/**
	 * @dataProvider data_webp_metadata
	 */
	public function test_webp_with_metadata_is_left_alone( $type ) {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		$file = $this->fixture( 'webp-transparent.webp' );
		$data = file_get_contents( $file ) . $type . pack( 'V', 4 ) . 'data';
		$data = substr_replace( $data, pack( 'V', strlen( $data ) - 8 ), 4, 4 );
		file_put_contents( $file, $data );

		$this->assert_untouched( $file, array( 'webp_quality' => 20 ) );
	}

	/**
	 * The Media Library shows the file sizes stored in the attachment metadata.
	 */
	public function test_sync_updates_file_sizes_in_metadata() {
		$this->configure_plugin( array( 'jpeg_quality' => 100 ) );
		$id = media_handle_sideload(
			array(
				'name'     => 'photo.jpg',
				'tmp_name' => $this->fixture( 'canola.jpg' ),
			)
		);
		$this->assertIsInt( $id );
		$before = wp_get_attachment_metadata( $id );
		$this->assertNotEmpty( $before['sizes'] );

		$this->configure_plugin( array( 'jpeg_quality' => 20 ) );
		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $id, true ) );

		clearstatcache();
		$file  = get_attached_file( $id );
		$after = wp_get_attachment_metadata( $id );
		$this->assertLessThan( $before['filesize'], $after['filesize'] );
		$this->assertSame( filesize( $file ), $after['filesize'] );
		foreach ( $after['sizes'] as $name => $size ) {
			$this->assertLessThan( $before['sizes'][ $name ]['filesize'], $size['filesize'] );
			$this->assertSame( filesize( dirname( $file ) . '/' . $size['file'] ), $size['filesize'] );
		}

		wp_delete_attachment( $id, true );
	}

	/**
	 * PNG-to-JPEG conversion uses the configured quality, not the WordPress default.
	 *
	 * @dataProvider data_editors
	 */
	public function test_png_conversion_uses_jpeg_quality( $editor ) {
		$this->use_editor( $editor );
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		$sizes = array();

		foreach ( array( 30, 95 ) as $quality ) {
			$png = $this->dir . "/photo-$quality.png";
			imagepng( imagecreatefromjpeg( DIR_TESTDATA . '/images/canola.jpg' ), $png );

			$jpeg = $this->processor->process( $png, array( 'jpeg_quality' => $quality ) );
			$this->assertSame( $this->dir . "/photo-$quality.jpg", $jpeg );
			clearstatcache();
			$sizes[ $quality ] = filesize( $jpeg );

			$this->assert_untouched( $jpeg, array( 'jpeg_quality' => $quality ) );
			unlink( $jpeg );
		}

		$this->assertLessThan( $sizes[95] / 2, $sizes[30] );
		$this->assertSame( 82, apply_filters( 'wp_editor_set_quality', 82, 'image/jpeg', array() ), 'The quality filter must be removed.' );
		$this->assertSame( 82, apply_filters( 'jpeg_quality', 82, 'image_resize' ), 'The quality filter must be removed.' );
	}

	/**
	 * A fatal error skips finally blocks, so only a shutdown function can clean up.
	 *
	 * Not tested by running out of memory: PHP 7.4 in CI then exits without running
	 * any shutdown function, so the temporary file can be left behind.
	 */
	public function test_temporary_file_is_removed_after_a_fatal_error() {
		$file   = $this->fixture( 'canola.jpg' );
		$before = md5_file( $file );
		$script = $this->dir . '/fatal.php';
		file_put_contents(
			$script,
			'<?php
			define( "ABSPATH", __DIR__ );
			function wp_get_image_mime() { return "image/jpeg"; }
			function wp_getimagesize( $file ) { return getimagesize( $file ); }
			function wp_delete_file( $file ) { unlink( $file ); }
			function add_filter() {}
			class Dying_Editor {
				public function save( $file ) {
					file_put_contents( $file, "partial" );
					echo file_exists( $file ) ? "written" : "";
					eval( "function strlen() {}" ); // Fatal, and not catchable.
				}
			}
			require $argv[1];
			$method = new ReflectionMethod( "BNOG_Image_Processor", "compress" );
			if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
			$method->invoke( new BNOG_Image_Processor(), new Dying_Editor(), $argv[2], "image/jpeg" );
			echo "survived";'
		);

		exec(
			implode(
				' ',
				array_map(
					'escapeshellarg',
					array( PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', $script, dirname( __DIR__ ) . '/includes/class-image-processor.php', $file )
				)
			) . ' 2>&1',
			$lines,
			$status
		);
		$output = implode( "\n", $lines ) . "\nExit status: $status";
		unlink( $script );

		$this->assertStringContainsString( 'written', $output );
		$this->assertStringContainsString( 'Cannot redeclare', $output );
		$this->assertSame( array( $file ), glob( $this->dir . '/*' ), $output );
		$this->assertSame( $before, md5_file( $file ) );
	}
}

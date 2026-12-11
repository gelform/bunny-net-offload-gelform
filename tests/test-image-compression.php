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

// Saves fixed bytes, to stand in for what another editor would write.
class BNOG_Fixed_Output_Image_Editor extends WP_Image_Editor_GD {
	public static $output;

	public function save( $destfilename = null, $mime_type = null ) {
		file_put_contents( $destfilename, self::$output );
		return array( 'path' => $destfilename );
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
		array_map( 'unlink', glob( wp_upload_dir()['path'] . '/bnog-{mapped,free}*', GLOB_BRACE ) );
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

		// Application data that editors drop, such as Content Credentials or thermal images.
		$this->assert_untouched( $this->fixture_with( 'canola.jpg', $this->segment( "\xEB", 'data' ) ), $options );
		$this->assert_untouched( $this->fixture_with( 'canola.jpg', $this->segment( "\xE3", 'data' ) ), $options );

		// These fixtures are tiny: a long "Ducky" segment, which GD drops, makes sure there are bytes to save.
		$filler = $this->segment( "\xEC", 'Ducky' . str_repeat( 'x', 60000 ) );

		// GD would convert CMYK to RGB.
		$this->assert_untouched( $this->fixture_with( 'test-image-cmyk.jpg', $filler ), $options );

		// GD saves greyscale as RGB, which the profile wouldn't fit.
		$icc = $this->segment( "\xE2", "ICC_PROFILE\0\x01\x01grey" );
		$this->assert_untouched( $this->fixture_with( 'test-image-grayscale.jpg', $icc . $filler ), $options );

		// Data after the image, such as the video of a motion photo.
		$file = $this->fixture( 'canola.jpg', 'image.jpg' );
		file_put_contents( $file, 'video', FILE_APPEND );
		$this->assert_untouched( $file, $options );

		// A second image.
		$file = $this->fixture( 'canola.jpg', 'image.jpg' );
		file_put_contents( $file, file_get_contents( DIR_TESTDATA . '/images/waffles.jpg' ), FILE_APPEND );
		$this->assert_untouched( $file, $options );
	}

	public function test_webp_with_trailing_data_is_left_alone() {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		$file = $this->fixture( 'webp-lossy.webp' );
		file_put_contents( $file, 'more', FILE_APPEND );
		$this->assert_untouched( $file, array( 'webp_quality' => 20 ) );
	}

	/**
	 * Harmless segments don't prevent compression, and comments are kept.
	 */
	public function test_comment_is_kept() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$comment = $this->segment( "\xFE", 'Photo by the school' );
		$file    = $this->fixture_with( 'canola.jpg', $comment . $this->segment( "\xEC", 'Ducky' ) );

		$this->process( $file, array( 'jpeg_quality' => 20 ) );

		$this->assertLessThan( 203156 / 2, filesize( $file ) );
		$this->assertSame( 1, substr_count( file_get_contents( $file ), $comment ) );
		$this->assert_untouched( $file, array( 'jpeg_quality' => 20 ) );
	}

	/**
	 * Progressive images have several scans, each followed by more segments.
	 */
	public function test_progressive_jpeg_is_compressed() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$image = imagecreatefromjpeg( DIR_TESTDATA . '/images/canola.jpg' );
		imageinterlace( $image, true );
		$file = $this->dir . '/progressive.jpg';
		imagejpeg( $image, $file, 95 );
		$this->assertGreaterThan( 2, preg_match_all( '/\xFF\xDA/', file_get_contents( $file ) ) );
		$before = filesize( $file );

		$this->process( $file, array( 'jpeg_quality' => 20 ) );
		$this->assertLessThan( $before / 2, filesize( $file ) );
	}

	/**
	 * The end of the image is found past literal 0xFF bytes, restart markers and padding,
	 * wherever they fall in the chunks being read.
	 */
	public function test_finds_end_of_jpeg_image_data() {
		$file  = $this->dir . '/data.jpg';
		$start = "\xFF\xD8" . $this->segment( "\xDA", 'scan' );

		foreach ( array_merge( array( 0, 1 ), range( 65520, 65540 ) ) as $length ) {
			$data = $start . str_repeat( 'x', $length ) . "\xFF\x00\xFF\xD0\xFF\xD7\xFF\xFF\xD9";

			file_put_contents( $file, $data );
			$this->assertSame( array(), $this->invoke_private( $this->processor, 'get_jpeg_metadata', $file ), "Length $length" );

			file_put_contents( $file, $data . "\xFF\xD9" );
			$this->assertFalse( $this->invoke_private( $this->processor, 'get_jpeg_metadata', $file ), "Trailing data, length $length" );

			file_put_contents( $file, substr( $data, 0, -1 ) );
			$this->assertFalse( $this->invoke_private( $this->processor, 'get_jpeg_metadata', $file ), "Truncated, length $length" );
		}
	}

	/**
	 * An RGB photo of grey pixels, with the colour profile of a fixture.
	 *
	 * @return string Path to the file.
	 */
	private function grey_photo_with_rgb_profile() {
		$image = imagecreatefromjpeg( DIR_TESTDATA . '/images/canola.jpg' );
		imagefilter( $image, IMG_FILTER_GRAYSCALE );
		$file = $this->dir . '/image.jpg';
		imagejpeg( $image, $file, 95 );
		$icc = implode( '', $this->icc_segments( DIR_TESTDATA . '/images/waffles.jpg' ) );
		file_put_contents( $file, substr_replace( file_get_contents( $file ), $icc, 2, 0 ) );
		$this->assertSame( 3, getimagesize( $file )['channels'] );
		return $file;
	}

	/**
	 * Save a file with the current editor, without the plugin, to see what the editor does to it.
	 *
	 * @param string $file Image path.
	 * @return string Path to the saved file, outside the test directory.
	 */
	private function save_with_editor_only( $file ) {
		$editor = wp_get_image_editor( $file );
		$editor->set_quality( 20 );
		$saved = $editor->save( get_temp_dir() . uniqid( 'bnog_editor_' ) . '.jpg', 'image/jpeg' );
		$this->assertNotWPError( $saved );
		return $saved['path'];
	}

	/**
	 * A greyscale image can't use an RGB colour profile.
	 */
	public function test_result_with_other_channels_than_profile_is_discarded() {
		$this->use_editor( 'BNOG_Fixed_Output_Image_Editor' );
		$file = $this->grey_photo_with_rgb_profile();
		$icc  = implode( '', $this->icc_segments( $file ) );

		BNOG_Fixed_Output_Image_Editor::$output = substr_replace( file_get_contents( DIR_TESTDATA . '/images/test-square-150.jpg' ), $icc, 2, 0 );
		$this->assert_untouched( $file );
	}

	/**
	 * ImageMagick writes grey pixels as greyscale but keeps the RGB profile.
	 */
	public function test_imagick_grey_photo_with_rgb_profile_is_left_alone() {
		$this->use_editor( 'WP_Image_Editor_Imagick' );
		$file  = $this->grey_photo_with_rgb_profile();
		$saved = $this->save_with_editor_only( $file );
		$info  = getimagesize( $saved );
		$size  = filesize( $saved );
		unlink( $saved );
		$this->assertSame( 1, $info['channels'], 'Imagick is expected to write greyscale here.' );
		$this->assertLessThan( filesize( $file ) * 0.75, $size );

		$this->assert_untouched( $file, array( 'jpeg_quality' => 20 ) );
	}

	/**
	 * ImageMagick doesn't keep every segment of extended XMP.
	 */
	public function test_imagick_extended_xmp_is_left_alone() {
		$this->use_editor( 'WP_Image_Editor_Imagick' );
		$type  = "http://ns.adobe.com/xmp/extension/\0";
		$xmp   = $this->segment( "\xE1", $type . str_repeat( 'A', 32 ) . pack( 'NN', 2000, 0 ) . str_repeat( 'a', 1000 ) )
			. $this->segment( "\xE1", $type . str_repeat( 'A', 32 ) . pack( 'NN', 2000, 1000 ) . str_repeat( 'b', 1000 ) );
		$file  = $this->fixture_with( 'canola.jpg', $xmp );
		$saved = $this->save_with_editor_only( $file );
		$kept  = implode( '', $this->metadata_segments( $saved ) );
		$size  = filesize( $saved );
		unlink( $saved );
		$this->assertLessThan( strlen( $xmp ), strlen( $kept ), 'Imagick is expected to lose a segment here.' );
		$this->assertLessThan( filesize( $file ) * 0.75, $size );

		$this->assert_untouched( $file, array( 'jpeg_quality' => 20 ) );
	}

	public function test_extended_xmp_is_left_alone() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$xmp = $this->segment( "\xE1", "http://ns.adobe.com/xmp/extension/\0data" );
		$this->assert_untouched( $this->fixture_with( 'canola.jpg', $xmp ), array( 'jpeg_quality' => 20 ) );
	}

	/**
	 * An editor may split metadata differently, but not lose any.
	 */
	public function test_result_with_partial_metadata_is_discarded() {
		$this->use_editor( 'BNOG_Fixed_Output_Image_Editor' );
		$small = file_get_contents( DIR_TESTDATA . '/images/a2-small.jpg' );
		$small = str_replace( $this->metadata_segments( DIR_TESTDATA . '/images/a2-small.jpg' ), '', $small );
		$iptc  = "Photoshop 3.0\0";
		$parts = $this->segment( "\xED", $iptc . str_repeat( 'a', 1000 ) ) . $this->segment( "\xED", $iptc . str_repeat( 'b', 1000 ) );
		$file  = $this->fixture_with( 'canola.jpg', $parts );

		BNOG_Fixed_Output_Image_Editor::$output = substr_replace( $small, $this->segment( "\xED", $iptc . str_repeat( 'a', 1000 ) ), 2, 0 );
		$this->assert_untouched( $file );

		// The same data in one segment is fine.
		BNOG_Fixed_Output_Image_Editor::$output = substr_replace( $small, $this->segment( "\xED", $iptc . str_repeat( 'a', 1000 ) . str_repeat( 'b', 1000 ) ), 2, 0 );
		$this->process( $file );
		$this->assertSame( md5( BNOG_Fixed_Output_Image_Editor::$output ), md5_file( $file ) );
	}

	public function test_file_permissions_are_kept() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$file = $this->fixture( 'canola.jpg' );
		chmod( $file, 0640 );

		$this->process( $file, array( 'jpeg_quality' => 20 ) );

		$this->assertLessThan( 203156 / 2, filesize( $file ) );
		$this->assertSame( 0640, fileperms( $file ) & 0777 );
	}

	public function test_read_only_file_is_left_alone() {
		$file = $this->fixture( 'canola.jpg' );
		chmod( $file, 0444 );
		if ( is_writable( $file ) ) {
			$this->markTestSkipped( 'This user can write to read-only files.' );
		}
		$this->assert_untouched( $file, array( 'jpeg_quality' => 20 ) );
	}

	public function test_symlink_is_left_alone() {
		$target = get_temp_dir() . uniqid( 'bnog_target_' ) . '.jpg';
		copy( DIR_TESTDATA . '/images/canola.jpg', $target );
		$link = $this->dir . '/link.jpg';
		symlink( $target, $link );

		$this->assert_untouched( $link, array( 'jpeg_quality' => 20 ) );
		$this->assertTrue( is_link( $link ) );
		unlink( $target );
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
	 * Create an image in the test directory.
	 *
	 * @param string $name Filename; its extension sets the type.
	 * @return string Path to the file.
	 */
	private function photo( $name ) {
		$file  = $this->dir . '/' . $name;
		$save  = 'image' . str_replace( 'jpg', 'jpeg', strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) );
		$image = imagecreatefromjpeg( DIR_TESTDATA . '/images/canola.jpg' );
		$save( $image, $file );
		return $file;
	}

	public function data_resizable() {
		$cases = array();
		foreach ( $this->data_editors() as $name => $editor ) {
			foreach ( array( 'jpg', 'JPG', 'png', 'gif', 'webp' ) as $extension ) {
				$cases[ "$name $extension" ] = array( $editor[0], $extension );
			}
		}
		return $cases;
	}

	/**
	 * Resizing gives the same bytes as saving straight to the file, but in a new file with the same permissions.
	 *
	 * @dataProvider data_resizable
	 */
	public function test_resize_replaces_the_file_in_one_step( $class, $extension ) {
		$this->use_editor( $class, wp_check_filetype( "photo.$extension" )['type'] );
		$file = $this->photo( "photo.$extension" );
		chmod( $file, 0600 );

		$editor = wp_get_image_editor( $file );
		$editor->resize( 300, 300 );
		$editor->set_quality( 60 );
		$expected = $editor->save( get_temp_dir() . uniqid( 'bnog_editor_' ) . ".$extension" )['path'];
		$pixels   = md5_file( $expected );
		$size     = getimagesize( $expected );
		unlink( $expected );

		// A handle on the original still reads the original: it was replaced, not overwritten.
		$before = md5_file( $file );
		$handle = fopen( $file, 'rb' );
		$this->process(
			$file,
			array(
				'max_width'    => 300,
				'max_height'   => 300,
				'jpeg_quality' => 60,
				'webp_quality' => 60,
			)
		);
		$this->assertSame( $before, md5( stream_get_contents( $handle ) ) );
		fclose( $handle );

		$after = getimagesize( $file );
		$this->assertSame( array( 300, $size[1], $size['mime'] ), array( $after[0], $after[1], $after['mime'] ) );
		$this->assertSame( 0600, fileperms( $file ) & 0777 );

		// Imagick writes the time into PNG files.
		if ( 'WP_Image_Editor_GD' === $class || 'png' !== $extension ) {
			$this->assertSame( $pixels, md5_file( $file ) );
		}
	}

	public function data_broken_saves() {
		$cases = array();
		foreach ( $this->data_broken_editors() as $name => $editor ) {
			foreach ( array( 'jpg', 'png', 'gif', 'webp' ) as $extension ) {
				$cases[ "$name, $extension" ] = array( $editor[0], $extension, array() );
			}
			$cases[ "$name, PNG to JPEG" ]         = array( $editor[0], 'png', array( 'convert_png_to_jpg' => true ) );
			$cases[ "$name, PNG to JPEG, resized" ] = array( $editor[0], 'png', array( 'convert_png_to_jpg' => true, 'max_width' => 300 ) );
		}
		return $cases;
	}

	/**
	 * A failed save leaves the original as it was, and nothing else.
	 *
	 * @dataProvider data_broken_saves
	 */
	public function test_failed_save_keeps_original( $editor, $extension, $config ) {
		$this->use_editor( $editor, wp_check_filetype( "photo.$extension" )['type'] );
		$this->configure_plugin( $config ? $config : array( 'max_width' => 300 ) );
		$file   = $this->photo( "photo.$extension" );
		$before = md5_file( $file );

		$this->assertWPError( $this->processor->process( $file ) );
		$this->assertSame( array( $file ), glob( $this->dir . '/*' ) );
		$this->assertSame( $before, md5_file( $file ) );
	}

	public function test_result_with_wrong_type_or_dimensions_is_discarded() {
		$this->use_editor( 'BNOG_Fixed_Output_Image_Editor' );
		$file   = $this->photo( 'photo.jpg' );
		$before = md5_file( $file );

		ob_start();
		imagepng( imagecreatetruecolor( 300, 225 ) );
		$png  = ob_get_clean();
		$jpeg = file_get_contents( DIR_TESTDATA . '/images/test-square-150.jpg' );

		foreach ( array( $png, $jpeg ) as $output ) {
			BNOG_Fixed_Output_Image_Editor::$output = $output;
			$this->assertWPError( $this->processor->process( $file, array( 'max_width' => 300 ) ) );
			$this->assertSame( array( $file ), glob( $this->dir . '/*' ) );
			$this->assertSame( $before, md5_file( $file ) );
		}
	}

	/**
	 * A PNG can be cut between two chunks, which are then all complete.
	 */
	public function test_png_without_its_last_chunk_is_discarded() {
		$this->use_editor( 'BNOG_Fixed_Output_Image_Editor', 'image/png' );
		$file   = $this->photo( 'photo.png' );
		$before = md5_file( $file );
		ob_start();
		imagepng( imagecreatetruecolor( 300, 225 ) );
		$png = ob_get_clean();
		$this->assertSame( 'IEND', substr( $png, -8, 4 ) );

		BNOG_Fixed_Output_Image_Editor::$output = substr( $png, 0, -12 );
		$this->assertWPError( $this->processor->process( $file, array( 'max_width' => 300 ) ) );
		$this->assertSame( $before, md5_file( $file ) );

		BNOG_Fixed_Output_Image_Editor::$output = $png;
		$this->process( $file, array( 'max_width' => 300 ) );
		$this->assertSame( md5( $png ), md5_file( $file ) );
	}

	/**
	 * Cron may run as another user than the site. Only root can change the owner, so this tests the group.
	 */
	public function test_resize_keeps_group_and_permissions() {
		if ( ! function_exists( 'posix_getgroups' ) ) {
			$this->markTestSkipped( 'Needs the posix extension.' );
		}

		$file   = $this->photo( 'photo.jpg' );
		$groups = array_diff( posix_getgroups(), array( filegroup( $file ) ) );
		if ( ! $groups || ! @chgrp( $file, reset( $groups ) ) ) {
			$this->markTestSkipped( 'This user has no other group.' );
		}
		chmod( $file, 0660 );

		$this->process( $file, array( 'max_width' => 300 ) );

		$this->assertSame( 300, getimagesize( $file )[0] );
		$this->assertSame( reset( $groups ), filegroup( $file ) );
		$this->assertSame( 0660, fileperms( $file ) & 0777 );
	}

	public function data_taken_names() {
		return array(
			'on disk'         => array( true ),
			'only on the CDN' => array( false ),
		);
	}

	/**
	 * With JPEG mapped to WebP, resizing photo.jpg must not replace another attachment's photo.webp.
	 *
	 * @dataProvider data_taken_names
	 */
	public function test_mapped_resize_does_not_overwrite_another_image( $on_disk ) {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		$this->configure_plugin( array( 'max_width' => 300 ) );
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);
		$dir = wp_upload_dir()['path'];
		$ids = array();

		foreach ( array( 'bnog-mapped.jpg', 'bnog-mapped.webp', 'bnog-free.jpg' ) as $name ) {
			$file = $this->photo( $name );
			rename( $file, "$dir/$name" );
			$ids[ $name ] = self::factory()->attachment->create_object( "$dir/$name", 0, array( 'post_mime_type' => wp_check_filetype( $name )['type'] ) );
			wp_update_attachment_metadata( $ids[ $name ], array( 'file' => _wp_relative_upload_path( "$dir/$name" ) ) );
		}
		// A size of the image itself is no clash.
		copy( DIR_TESTDATA . '/images/webp-lossy.webp', "$dir/bnog-free-150x150.webp" );
		$other  = "$dir/bnog-mapped.webp";
		$before = md5_file( $other );
		if ( ! $on_disk ) {
			unlink( $other );
		}

		// The second run finds an image within the limits.
		foreach ( array( 1, 2 ) as $run ) {
			foreach ( array( 'bnog-mapped.jpg' => 'bnog-mapped-1.webp', 'bnog-free.jpg' => 'bnog-free.webp' ) as $name => $expected ) {
				$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $ids[ $name ], true ) );
				$this->assertSame( "$dir/$expected", get_attached_file( $ids[ $name ] ) );
				$this->assertSame( $expected, basename( wp_get_attachment_metadata( $ids[ $name ] )['file'] ) );
				$this->assertStringEndsWith( "/$expected", get_post_meta( $ids[ $name ], '_bnog_cdn_url', true ) );
				$this->assertSame( 300, wp_getimagesize( "$dir/$expected" )[0] );
			}
		}

		$this->assertSame( $on_disk, file_exists( $other ) );
		if ( $on_disk ) {
			$this->assertSame( $before, md5_file( $other ) );
		}
	}

	/**
	 * A size whose new name is taken gets a number too.
	 */
	public function test_mapped_resize_of_a_size_does_not_overwrite_another_file() {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);
		$size  = $this->photo( 'photo-640x480.jpg' );
		$other = $this->photo( 'photo-640x480.webp' );
		$hash  = md5_file( $other );

		$this->assertSame( $this->dir . '/photo-640x480-1.webp', $this->processor->process( $size, array( 'max_width' => 300 ) ) );
		$this->assertSame( $hash, md5_file( $other ) );
	}

	/**
	 * Without a target, the temporary file would go to the root of the disk.
	 */
	public function test_unresolvable_link_is_left_alone() {
		$link = $this->dir . '/link.jpg';
		symlink( $this->dir . '/missing.jpg', $link );
		$editor = $this->createMock( 'WP_Image_Editor_GD' );
		$editor->expects( $this->never() )->method( 'save' );

		$result = $this->invoke_private( $this->processor, 'save_image', $editor, $link, 'image/jpeg' );
		unlink( $link );

		$this->assertWPError( $result );
		$this->assertSame( 'unresolved_link', $result->get_error_code() );
	}

	public function test_folder_that_is_not_writable_is_reported() {
		$file   = $this->photo( 'photo.jpg' );
		$before = md5_file( $file );
		chmod( $this->dir, 0555 );
		if ( is_writable( $this->dir ) ) {
			chmod( $this->dir, 0755 );
			$this->markTestSkipped( 'This user can write to read-only folders.' );
		}

		$result = $this->processor->process( $file, array( 'max_width' => 300 ) );
		chmod( $this->dir, 0755 );

		$this->assertWPError( $result );
		$this->assertSame( 'folder_not_writable', $result->get_error_code() );
		$this->assertSame( $before, md5_file( $file ) );
	}

	/**
	 * An editor may keep content that compress() leaves alone: that doesn't make a resized file incomplete.
	 */
	public function test_resize_accepts_any_jpeg_metadata() {
		$this->use_editor( 'BNOG_Fixed_Output_Image_Editor' );
		$file   = $this->photo( 'photo.jpg' );
		$small  = imagescale( imagecreatefromjpeg( $file ), 300, 225 );
		$output = $this->dir . '/small.jpg';
		imagejpeg( $small, $output );

		$segments = $this->segment( "\xE2", "MPF\0data" ) . $this->segment( "\xE1", "http://ns.adobe.com/xmp/extension/\0data" ) . $this->segment( "\xEB", 'data' );
		BNOG_Fixed_Output_Image_Editor::$output = substr_replace( file_get_contents( $output ), $segments, 2, 0 );
		unlink( $output );

		$this->process( $file, array( 'max_width' => 300 ) );
		$this->assertSame( md5( BNOG_Fixed_Output_Image_Editor::$output ), md5_file( $file ) );
	}

	/**
	 * The canvas of a GIF can be larger than the image on it.
	 *
	 * @dataProvider data_editors
	 */
	public function test_resizes_gif_with_larger_canvas( $editor ) {
		$this->use_editor( $editor, 'image/gif' );
		$file = $this->photo( 'photo.gif' );
		file_put_contents( $file, substr_replace( file_get_contents( $file ), pack( 'vv', 801, 777 ), 6, 4 ) );
		$before = md5_file( $file );

		$this->process( $file, array( 'max_width' => 300 ) );
		$this->assertNotSame( $before, md5_file( $file ) );

		if ( 'WP_Image_Editor_Imagick' === $editor ) {
			$this->assertGreaterThan( 300, getimagesize( $file )[0], 'Imagick is expected to keep the canvas.' );
		}
	}

	public function data_mapped_formats() {
		$cases = array();
		foreach ( $this->data_editors() as $name => $editor ) {
			foreach ( array( 'webp', 'avif' ) as $format ) {
				$cases[ "$name $format" ] = array( $editor[0], $format );
			}
		}
		return $cases;
	}

	/**
	 * A site-wide format mapping still applies to resized and converted images.
	 *
	 * @dataProvider data_mapped_formats
	 */
	public function test_resize_follows_output_format_mapping( $editor, $format ) {
		$this->use_editor( $editor, "image/$format" );
		$this->configure_plugin( array( 'convert_png_to_jpg' => true, 'max_width' => 300 ) );
		add_filter(
			'image_editor_output_format',
			function () use ( $format ) {
				return array( 'image/jpeg' => "image/$format" );
			}
		);
		$jpeg = $this->photo( 'photo.jpg' );
		$png  = $this->photo( 'drawing.png' );

		$this->assertSame( $this->dir . "/photo.$format", $this->processor->process( $jpeg ) );
		$this->assertSame( $this->dir . "/drawing.$format", $this->processor->process( $png ) );

		// Without a caller to update references, the old files go, as for a converted PNG.
		$this->assertEqualsCanonicalizing( array( $this->dir . "/drawing.$format", $this->dir . "/photo.$format" ), glob( $this->dir . '/*' ) );
		$this->assertSame( "image/$format", wp_get_image_mime( $this->dir . "/photo.$format" ) );

		// An incomplete file has the new extension too, and must be removed as well.
		unlink( $this->dir . "/photo.$format" );
		$jpeg   = $this->photo( 'photo.jpg' );
		$before = md5_file( $jpeg );
		add_filter(
			'image_make_intermediate_size',
			function ( $file ) {
				file_put_contents( $file, substr( file_get_contents( $file ), 0, -500 ) );
				file_put_contents( $file . '.webp', 'made by another plugin' );
				return $file;
			}
		);
		$this->assertWPError( $this->processor->process( $jpeg ) );
		$this->assertSame( array( $this->dir . "/drawing.$format", $jpeg ), glob( $this->dir . '/*' ) );
		$this->assertSame( $before, md5_file( $jpeg ) );
	}

	/**
	 * Nothing reserves the name of a converted image while it is being written.
	 */
	public function test_conversion_never_overwrites_a_file_added_meanwhile() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		$png   = $this->photo( 'photo.png' );
		$other = $this->dir . '/photo.jpg';
		add_filter(
			'image_make_intermediate_size',
			function ( $file ) use ( $other ) {
				file_put_contents( $other, 'another upload' );
				return $file;
			}
		);

		$this->assertSame( $this->dir . '/photo-1.jpg', $this->processor->process( $png ) );
		$this->assertSame( 'another upload', file_get_contents( $other ) );
		$this->assertFileDoesNotExist( $png );
	}

	public function test_resize_respects_read_only_file() {
		$file = $this->photo( 'photo.jpg' );
		chmod( $file, 0444 );
		if ( is_writable( $file ) ) {
			$this->markTestSkipped( 'This user can write to read-only files.' );
		}
		$before = md5_file( $file );

		$this->assertWPError( $this->processor->process( $file, array( 'max_width' => 300 ) ) );
		$this->assertSame( array( $file ), glob( $this->dir . '/*' ) );
		$this->assertSame( $before, md5_file( $file ) );
	}

	public function test_resize_keeps_symlink() {
		mkdir( $this->dir . '-target' );
		$target = $this->dir . '-target/original.jpg';
		rename( $this->photo( 'photo.jpg' ), $target );
		$link = $this->dir . '/link.jpg';
		symlink( $target, $link );

		$this->process( $link, array( 'max_width' => 300 ) );

		$this->assertTrue( is_link( $link ) );
		$this->assertSame( 300, getimagesize( $target )[0] );
		$this->assertSame( array( $target ), glob( $this->dir . '-target/*' ) );
		unlink( $target );
		rmdir( $this->dir . '-target' );
	}

	/**
	 * A fatal error skips finally blocks, so only a shutdown function can clean up.
	 *
	 * Not tested by running out of memory: PHP 7.4 in CI then exits without running
	 * any shutdown function, so the temporary file can be left behind.
	 *
	 * @testWith ["compress"]
	 *           ["save_image"]
	 */
	public function test_temporary_file_is_removed_after_a_fatal_error( $method ) {
		$file   = $this->fixture( 'canola.jpg' );
		$before = md5_file( $file );
		$script = $this->dir . '/fatal.php';
		file_put_contents(
			$script,
			'<?php
			define( "ABSPATH", __DIR__ );
			function wp_get_image_mime() { return "image/jpeg"; }
			function wp_getimagesize( $file ) { return getimagesize( $file ); }
			function wp_is_writable( $file ) { return is_writable( $file ); }
			function wp_is_stream() { return false; }
			function wp_delete_file( $file ) { unlink( $file ); }
			function add_filter() {}
			class Dying_Editor {
				public function get_size() { return array( "width" => 1, "height" => 1 ); }
				public function save( $file ) {
					file_put_contents( $file, "partial" );
					echo file_exists( $file ) ? "written" : "";
					eval( "function strlen() {}" ); // Fatal, and not catchable.
				}
			}
			require $argv[1];
			$method = new ReflectionMethod( "BNOG_Image_Processor", $argv[3] );
			if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
			$method->invoke( new BNOG_Image_Processor(), new Dying_Editor(), $argv[2], "image/jpeg" );
			echo "survived";'
		);

		exec(
			implode(
				' ',
				array_map(
					'escapeshellarg',
					array( PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', $script, dirname( __DIR__ ) . '/includes/class-image-processor.php', $file, $method )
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

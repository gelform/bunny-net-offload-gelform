<?php
/**
 * Tests that resizing a JPEG keeps its metadata and colour profile, whichever editor
 * resizes it, and that a photo rotated upright is no longer tagged as rotated.
 *
 * @package BunnyNetOffloadGelform
 */

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';

class BNOG_Test_Resize_Metadata extends BNOG_Unit_Test_Case {

	/**
	 * Directory holding only the file under test.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->dir = get_temp_dir() . uniqid( 'bnog_resize_metadata_' );
		mkdir( $this->dir );
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
		parent::tear_down();
	}

	public function data_editors() {
		return array(
			'GD'      => array( 'WP_Image_Editor_GD' ),
			'Imagick' => array( 'WP_Image_Editor_Imagick' ),
		);
	}

	/**
	 * Use one image editor class, skipping the test if it can't handle JPEG.
	 *
	 * @param string $class Editor class.
	 */
	private function use_editor( $class ) {
		if ( ! call_user_func( array( $class, 'test' ) ) || ! call_user_func( array( $class, 'supports_mime_type' ), 'image/jpeg' ) ) {
			$this->markTestSkipped( "$class does not support JPEG here." );
		}

		add_filter(
			'wp_image_editors',
			function () use ( $class ) {
				return array( $class );
			}
		);
	}

	/**
	 * Copy a WordPress test image into the test directory, inserting bytes after its start-of-image marker.
	 *
	 * @param string $fixture Fixture file name.
	 * @param string $bytes   Optional. Bytes to insert.
	 * @return string Path to the copy.
	 */
	private function fixture( $fixture, $bytes = '' ) {
		$file = $this->dir . '/photo.jpg';
		file_put_contents( $file, substr_replace( file_get_contents( DIR_TESTDATA . '/images/' . $fixture ), $bytes, 2, 0 ) );
		return $file;
	}

	/**
	 * Resize an image to fit a square, checking it was replaced in place and left nothing behind.
	 *
	 * @param string $file  Image path.
	 * @param int    $limit Maximum width and height.
	 */
	private function resize( $file, $limit ) {
		$options = array(
			'max_width'  => $limit,
			'max_height' => $limit,
		);
		$this->assertSame( $file, ( new BNOG_Image_Processor() )->process( $file, $options ) );
		$this->assertSame( array( $file ), glob( $this->dir . '/*' ), 'No temporary file may be left behind.' );
		clearstatcache();

		$size = getimagesize( $file );
		$this->assertSame( $limit, max( $size[0], $size[1] ), 'The image should have been resized.' );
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
	 * A colour profile segment for a colour space.
	 *
	 * @param string $space 'RGB ', 'GRAY' or 'CMYK'.
	 * @return string
	 */
	private function profile( $space ) {
		return $this->segment( "\xE2", "ICC_PROFILE\0\x01\x01" . str_repeat( "\0", 16 ) . $space . str_repeat( 'p', 200 ) );
	}

	/**
	 * Raw APP1, APP2, APP13 and comment segments of a JPEG, in file order.
	 *
	 * @param string $file JPEG path.
	 * @return array
	 */
	private function metadata_segments( $file ) {
		$data     = file_get_contents( $file );
		$segments = array();
		for ( $i = 2; "\xDA" !== $data[ $i + 1 ]; $i += $length ) {
			$length = 2 + unpack( 'n', substr( $data, $i + 2, 2 ) )[1];
			if ( in_array( $data[ $i + 1 ], array( "\xE1", "\xE2", "\xED", "\xFE" ), true ) ) {
				$segments[] = substr( $data, $i, $length );
			}
		}
		return $segments;
	}

	/**
	 * EXIF, IPTC, XMP and the colour profile survive resizing: title, caption, copyright and so on.
	 *
	 * @dataProvider data_editors
	 */
	public function test_resized_photo_keeps_metadata( $editor ) {
		$this->use_editor( $editor );

		foreach ( array( 'IPTC-PhotometadataRef-Std2025.1.jpg', '2004-07-22-DSC_0007.jpg', 'waffles.jpg' ) as $fixture ) {
			$original = DIR_TESTDATA . '/images/' . $fixture;
			$expected = $this->metadata_segments( $original );
			$this->assertNotEmpty( $expected );

			$file = $this->fixture( $fixture );
			$this->resize( $file, 200 );

			// PHP warns about the XMP that comes first in one of them.
			$this->assertSame( @wp_read_image_metadata( $original ), @wp_read_image_metadata( $file ), $fixture );
			$this->assertSame( $expected, $this->metadata_segments( $file ), $fixture );
			$this->assertNotFalse( imagecreatefromjpeg( $file ) );
		}
	}

	/**
	 * A resized photo is turned upright, so it must no longer be tagged as rotated, in EXIF or XMP.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_rotated_photo_is_tagged_upright( $editor ) {
		$this->use_editor( $editor );
		$xmp  = $this->segment( "\xE1", "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><rdf:Description tiff:Orientation=\"6\" dc:x=\"6\"/><tiff:Orientation>6</tiff:Orientation></x:xmpmeta>" );
		$file = $this->fixture( 'test-image-rotated-90ccw.jpg' );

		// After the EXIF segment, which PHP expects to be the first APP1.
		$data = file_get_contents( $file );
		$exif = strpos( $data, "\xFF\xE1" );
		file_put_contents( $file, substr_replace( $data, $xmp, $exif + 2 + unpack( 'n', substr( $data, $exif + 2, 2 ) )[1], 0 ) );
		$this->assertSame( 6, exif_read_data( $file )['Orientation'] );

		$this->resize( $file, 600 );

		$this->assertSame( array( 600, 400 ), array_slice( getimagesize( $file ), 0, 2 ) );
		$exif = exif_read_data( $file );
		$this->assertSame( 1, $exif['Orientation'] );
		$this->assertSame( exif_read_data( DIR_TESTDATA . '/images/test-image-rotated-90ccw.jpg' )['XResolution'], $exif['XResolution'] );

		$data = file_get_contents( $file );
		$this->assertStringContainsString( 'tiff:Orientation="1" dc:x="6"', $data );
		$this->assertStringContainsString( '<tiff:Orientation>1</tiff:Orientation>', $data );

		// The pixels are upright: compare with the original turned by hand.
		$expected = imagescale( imagerotate( imagecreatefromjpeg( DIR_TESTDATA . '/images/test-image-rotated-90ccw.jpg' ), 270, 0 ), 600, 400 );
		$actual   = imagecreatefromjpeg( $file );
		$total    = 0;
		for ( $x = 5; $x < 600; $x += 10 ) {
			for ( $y = 5; $y < 400; $y += 10 ) {
				$total += abs( ( imagecolorat( $expected, $x, $y ) >> 8 & 0xFF ) - ( imagecolorat( $actual, $x, $y ) >> 8 & 0xFF ) );
			}
		}
		$this->assertLessThan( 10, $total / ( 60 * 40 ) );
	}

	/**
	 * If a site turns off EXIF rotation, a resized photo stays as stored and keeps its orientation tag.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_orientation_is_kept_when_rotation_is_disabled( $editor ) {
		$this->use_editor( $editor );
		add_filter( 'wp_image_maybe_exif_rotate', '__return_false' );
		$file = $this->fixture( 'test-image-rotated-90ccw.jpg' );

		$this->resize( $file, 600 );

		$this->assertSame( array( 400, 600 ), array_slice( getimagesize( $file ), 0, 2 ) );
		$this->assertSame( 6, exif_read_data( $file )['Orientation'] );
	}

	/**
	 * GD saves greyscale as RGB, which a grey colour profile doesn't fit. The rest is kept.
	 */
	public function test_profile_that_does_not_fit_is_left_out() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$comment = $this->segment( "\xFE", 'Photo by the school' );
		$file    = $this->fixture( 'test-image-grayscale.jpg', $this->profile( 'GRAY' ) . $comment );

		$this->resize( $file, 20 );

		$this->assertSame( 3, getimagesize( $file )['channels'] );
		$segments = $this->metadata_segments( $file );
		$this->assertNotContains( $this->profile( 'GRAY' ), $segments );
		$this->assertContains( $comment, $segments );
	}

	/**
	 * A profile that fits is kept, and the index of other images in the file is not, as they are gone.
	 *
	 * @dataProvider data_editors
	 */
	public function test_multi_picture_index_is_left_out( $editor ) {
		$this->use_editor( $editor );
		$expected = $this->metadata_segments( DIR_TESTDATA . '/images/waffles.jpg' );
		$file     = $this->fixture( 'waffles.jpg', $this->segment( "\xE2", "MPF\0index" ) );

		$this->resize( $file, 300 );

		$this->assertSame( $expected, $this->metadata_segments( $file ) );
		$this->assertStringContainsString( 'ICC_PROFILE', implode( '', $expected ) );
	}

	/**
	 * Build an EXIF segment with an orientation and a pixel size.
	 *
	 * @param bool $big_endian Byte order.
	 * @param int  $type       Type of the pixel size tags: 3 (SHORT) or 4 (LONG).
	 * @return string
	 */
	private function exif( $big_endian, $type ) {
		$s = $big_endian ? 'n' : 'v';
		$l = $big_endian ? 'N' : 'V';

		$entry = function ( $tag, $type, $value ) use ( $s, $l ) {
			return pack( $s, $tag ) . pack( $s, $type ) . pack( $l, 1 ) . ( 3 === $type ? pack( $s, $value ) . "\0\0" : pack( $l, $value ) );
		};

		// TIFF header, IFD0 at 8 with 2 entries (26 bytes + next IFD offset), EXIF IFD at 38.
		$tiff = ( $big_endian ? 'MM' : 'II' ) . pack( $s, 42 ) . pack( $l, 8 )
			. pack( $s, 2 ) . $entry( 0x0112, 3, 6 ) . $entry( 0x8769, 4, 38 ) . pack( $l, 0 )
			. pack( $s, 2 ) . $entry( 0xA002, $type, 1800 ) . $entry( 0xA003, $type, 1200 ) . pack( $l, 0 );

		return $this->segment( "\xE1", "Exif\0\0" . $tiff );
	}

	/**
	 * The orientation and pixel size are updated in place, in either byte order.
	 */
	public function test_exif_is_updated_in_place() {
		$processor = new BNOG_Image_Processor();
		$size      = array(
			'width'  => 400,
			'height' => 600,
		);

		foreach ( array( true, false ) as $big_endian ) {
			foreach ( array( 3, 4 ) as $type ) {
				$file = $this->dir . '/exif.jpg';
				foreach ( array( true, false ) as $upright ) {
					$segment = $this->invoke_private( $processor, 'update_exif', $this->exif( $big_endian, $type ), $size, $upright );
					$this->assertSame( strlen( $this->exif( $big_endian, $type ) ), strlen( $segment ) );

					file_put_contents( $file, substr_replace( file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ), $segment, 2, 0 ) );
					$exif = exif_read_data( $file );
					$this->assertSame( $upright ? 1 : 6, $exif['Orientation'] );
					$this->assertSame( array( 400, 600 ), array( $exif['ExifImageWidth'], $exif['ExifImageLength'] ) );
				}
			}
		}
	}

	/**
	 * EXIF whose orientation can't be reset is left out rather than turning the photo twice.
	 */
	public function test_unreadable_exif_is_dropped_only_when_turned_upright() {
		$processor = new BNOG_Image_Processor();
		$size      = array(
			'width'  => 1,
			'height' => 1,
		);

		foreach ( array( "Exif\0\0garbage", "Exif\0\0II*\0\xFF\xFF\0\0" ) as $data ) {
			$segment = $this->segment( "\xE1", $data );
			$this->assertFalse( $this->invoke_private( $processor, 'update_exif', $segment, $size, true ) );
			$this->assertSame( $segment, $this->invoke_private( $processor, 'update_exif', $segment, $size, false ) );
		}

		// An orientation stored as text can't be set.
		$segment = $this->segment( "\xE1", "Exif\0\0II*\0" . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvV', 0x0112, 2, 1 ) . "6\0\0\0" . pack( 'V', 0 ) );
		$this->assertFalse( $this->invoke_private( $processor, 'update_exif', $segment, $size, true ) );
	}
}

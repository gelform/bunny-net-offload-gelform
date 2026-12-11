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

// Leaves its output read-only, so the metadata can't be added.
class BNOG_Resize_Meta_Readonly_Editor extends WP_Image_Editor_GD {
	public function save( $destfilename = null, $mime_type = null ) {
		$saved = parent::save( $destfilename, $mime_type );
		chmod( $saved['path'], 0444 );
		return $saved;
	}
}

// Writes an EXIF segment of its own, as Imagick does.
class BNOG_Resize_Meta_Exif_Editor extends WP_Image_Editor_GD {
	public static $exif = '';

	public function save( $destfilename = null, $mime_type = null ) {
		$saved = parent::save( $destfilename, $mime_type );
		file_put_contents( $saved['path'], substr_replace( file_get_contents( $saved['path'] ), self::$exif, 2, 0 ) );
		return $saved;
	}
}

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
			$this->assertNotFalse( imagecreatefromjpeg( $file ) );

			// The IPTC reference image has locations in its XMP, which are removed.
			$segments = $this->metadata_segments( $file );
			if ( 'IPTC-PhotometadataRef-Std2025.1.jpg' === $fixture ) {
				$this->assertStringNotContainsString( ':GPS', implode( '', $segments ) );
				$this->assertStringContainsString( 'Location created1', implode( '', $segments ) );
				$expected = array_values( array_filter( $expected, array( $this, 'is_not_xmp' ) ) );
				$segments = array_values( array_filter( $segments, array( $this, 'is_not_xmp' ) ) );
			}
			$this->assertSame( $expected, $segments, $fixture );
		}
	}

	public function is_not_xmp( $segment ) {
		return false === strpos( $segment, 'http://ns.adobe.com/xap/1.0/' );
	}

	/**
	 * With the filter, nothing is removed.
	 *
	 * @dataProvider data_editors
	 */
	public function test_location_can_be_kept( $editor ) {
		$this->use_editor( $editor );
		add_filter( 'bnog_keep_location_metadata', '__return_true' );
		$file     = $this->fixture( 'canola.jpg', $this->exif( true, array( 'gps' => true ) ) . $this->gps_xmp() );
		$expected = $this->metadata_segments( $file );

		$this->resize( $file, 320 );

		$exif = exif_read_data( $file );
		$this->assertSame( array( '48/1', '12345/1000', '0/1' ), $exif['GPSLatitude'] );
		$this->assertSame( $expected[1], $this->metadata_segments( $file )[1] );
	}

	/**
	 * A resized photo is turned upright, so it must no longer be tagged as rotated, in EXIF or XMP.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_rotated_photo_is_tagged_upright( $editor ) {
		$this->use_editor( $editor );
		$xmp  = $this->segment( "\xE1", "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><rdf:Description xmlns:tiff=\"http://ns.adobe.com/tiff/1.0/\" xmlns:t='http://ns.adobe.com/tiff/1.0/' xmlns:o=\"urn:other\" tiff:Orientation=\"6\" o:Orientation=\"6\"/><t:Orientation>6</t:Orientation></x:xmpmeta>" );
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
		$this->assertStringContainsString( 'tiff:Orientation="1" o:Orientation="6"', $data );
		$this->assertStringContainsString( '<t:Orientation>1</t:Orientation>', $data );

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
	 * GD saves CMYK as RGB, which a CMYK colour profile doesn't fit.
	 */
	public function test_cmyk_profile_is_left_out_with_gd() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$file = $this->fixture( 'test-image-cmyk.jpg', $this->profile( 'CMYK' ) );
		$this->assertSame( 4, getimagesize( $file )['channels'] );

		$this->resize( $file, 20 );

		$this->assertSame( 3, getimagesize( $file )['channels'] );
		$this->assertSame( array(), array_filter( $this->metadata_segments( $file ), array( $this, 'is_profile' ) ) );
		$this->assertNotEmpty( array_filter( $this->metadata_segments( $file ), array( $this, 'is_exif' ) ) );
	}

	/**
	 * A photo with a gain map (Ultra HDR) or a video after it keeps its profile and EXIF. The index
	 * of the images and the XMP describing them are left out, as the editor drops those images.
	 *
	 * @dataProvider data_editors
	 */
	public function test_photo_with_gain_map_keeps_profile_and_exif( $editor ) {
		$this->use_editor( $editor );
		$icc      = implode( '', array_filter( $this->metadata_segments( DIR_TESTDATA . '/images/waffles.jpg' ), array( $this, 'is_profile' ) ) );
		$exif     = $this->exif( false );
		$comment  = $this->segment( "\xFE", 'Photo by the school' );
		$xmp      = $this->segment( "\xE1", "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><rdf:Description xmlns:hdrgm=\"http://ns.adobe.com/hdr-gain-map/1.0/\" hdrgm:Version=\"1.0\"/></x:xmpmeta>" );
		$mpf      = $this->segment( "\xE2", "MPF\0MM\0*\0\0\0\x08" );
		$iso      = $this->segment( "\xE2", "urn:iso:std:iso:ts:21496:-1\0\0\0\0\0" );
		$file     = $this->fixture( 'canola.jpg', $exif . $xmp . $icc . $mpf . $iso . $comment );
		$gain_map = file_get_contents( DIR_TESTDATA . '/images/test-image-grayscale.jpg' );
		file_put_contents( $file, $gain_map, FILE_APPEND );

		$this->resize( $file, 320 );

		$segments = $this->metadata_segments( $file );
		$this->assertSame( $icc, implode( '', array_filter( $segments, array( $this, 'is_profile' ) ) ) );
		$this->assertContains( $comment, $segments );
		$this->assertCount( 1, array_filter( $segments, array( $this, 'is_exif' ) ) );
		$this->assertStringNotContainsString( 'hdrgm', implode( '', $segments ) );
		$this->assertStringNotContainsString( "MPF\0", implode( '', $segments ) );
		$this->assertStringNotContainsString( '21496', implode( '', $segments ) );
		$this->assertSame( 1, exif_read_data( $file )['Orientation'], 'The photo was turned upright.' );
		$this->assertStringNotContainsString( $gain_map, file_get_contents( $file ) );
	}

	public function is_profile( $segment ) {
		return 'ICC_PROFILE' === substr( $segment, 4, 11 );
	}

	public function is_exif( $segment ) {
		return "Exif\0\0" === substr( $segment, 4, 6 );
	}

	/**
	 * Build an EXIF segment with an orientation, a pixel size and, optionally, a location.
	 *
	 * @param bool  $big_endian Byte order.
	 * @param array $options    'size_type': 3 (SHORT) or 4 (LONG) for the pixel size; 'ascii': orientation
	 *                          stored as text; 'gps': add a latitude and longitude.
	 * @return string
	 */
	private function exif( $big_endian, $options = array() ) {
		$options = $options + array(
			'size_type' => 3,
			'ascii'     => false,
			'gps'       => false,
		);
		$s       = $big_endian ? 'n' : 'v';
		$l       = $big_endian ? 'N' : 'V';

		$entry = function ( $tag, $type, $count, $value ) use ( $s, $l ) {
			return pack( $s, $tag ) . pack( $s, $type ) . pack( $l, $count ) . $value;
		};
		$short = function ( $value ) use ( $s ) {
			return pack( $s, $value ) . "\0\0";
		};
		$ifd = function ( $entries ) use ( $s, $l ) {
			return pack( $s, count( $entries ) ) . implode( '', $entries ) . pack( $l, 0 );
		};

		$count   = $options['gps'] ? 3 : 2;
		$exif_at = 8 + 2 + 12 * $count + 4;
		$gps_at  = $exif_at + 30;
		$data_at = $gps_at + 54;

		$ifd0 = array(
			$options['ascii'] ? $entry( 0x0112, 2, 2, "6\0\0\0" ) : $entry( 0x0112, 3, 1, $short( 6 ) ),
			$entry( 0x8769, 4, 1, pack( $l, $exif_at ) ),
		);
		if ( $options['gps'] ) {
			$ifd0[] = $entry( 0x8825, 4, 1, pack( $l, $gps_at ) );
		}

		$size = function ( $value ) use ( $options, $short, $l ) {
			return 3 === $options['size_type'] ? $short( $value ) : pack( $l, $value );
		};
		$tiff = ( $big_endian ? 'MM' : 'II' ) . pack( $s, 42 ) . pack( $l, 8 ) . $ifd( $ifd0 )
			. $ifd( array( $entry( 0xA002, $options['size_type'], 1, $size( 1800 ) ), $entry( 0xA003, $options['size_type'], 1, $size( 1200 ) ) ) );

		if ( $options['gps'] ) {
			$tiff .= $ifd(
				array(
					$entry( 1, 2, 2, "N\0\0\0" ),
					$entry( 2, 5, 3, pack( $l, $data_at ) ),
					$entry( 3, 2, 2, "E\0\0\0" ),
					$entry( 4, 5, 3, pack( $l, $data_at + 24 ) ),
				)
			);
			$tiff .= pack( "$l*", 48, 1, 12345, 1000, 0, 1, 16, 1, 54321, 1000, 0, 1 );
		}

		return $this->segment( "\xE1", "Exif\0\0" . $tiff );
	}

	/**
	 * An XMP segment with a title and a location, with "e" bound to the EXIF namespace.
	 *
	 * @return string
	 */
	private function gps_xmp() {
		return $this->segment(
			"\xE1",
			"http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x=\"adobe:ns:meta/\"><rdf:RDF xmlns:rdf=\"http://www.w3.org/1999/02/22-rdf-syntax-ns#\">"
			. "<rdf:Description xmlns:e=\"http://ns.adobe.com/exif/1.0/\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" e:GPSLatitude=\"48,12.345N\" e:GPSLongitude='16,54.321E' e:ExposureTime=\"1/60\">"
			. "<e:GPSAltitude>480/1</e:GPSAltitude><e:GPSAreaInformation/><dc:title>Kept</dc:title></rdf:Description></rdf:RDF></x:xmpmeta>"
		);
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
				$original = $this->exif( $big_endian, array( 'size_type' => $type ) );
				foreach ( array( true, false ) as $upright ) {
					$segment = $this->invoke_private( $processor, 'update_exif', $original, $size, $upright );
					$this->assertSame( strlen( $original ), strlen( $segment ) );

					$exif = $this->read_exif( $segment );
					$this->assertSame( $upright ? 1 : 6, $exif['Orientation'] );
					$this->assertSame( array( 400, 600 ), array( $exif['ExifImageWidth'], $exif['ExifImageLength'] ) );
				}
			}
		}
	}

	/**
	 * EXIF in a file, as PHP reads it.
	 *
	 * @param string $segment EXIF segment.
	 * @return array
	 */
	private function read_exif( $segment ) {
		$file = $this->dir . '/exif.jpg';
		file_put_contents( $file, substr_replace( file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ), $segment, 2, 0 ) );
		$exif = exif_read_data( $file );
		unlink( $file );
		return $exif;
	}

	/**
	 * The location is removed in place, values included, in either byte order. The rest still reads.
	 */
	public function test_exif_location_is_removed() {
		$processor = new BNOG_Image_Processor();
		$size      = array(
			'width'  => 400,
			'height' => 600,
		);

		foreach ( array( true, false ) as $big_endian ) {
			$original = $this->exif( $big_endian, array( 'gps' => true ) );
			$this->assertSame( array( '48/1', '12345/1000', '0/1' ), $this->read_exif( $original )['GPSLatitude'] );

			$segment = $this->invoke_private( $processor, 'update_exif', $original, $size, true, true );

			$this->assertSame( strlen( $original ), strlen( $segment ) );
			$this->assertStringNotContainsString( pack( $big_endian ? 'N' : 'V', 12345 ), $segment );
			$this->assertStringNotContainsString( pack( $big_endian ? 'N' : 'V', 54321 ), $segment );
			$this->assertStringNotContainsString( "N\0\0\0", substr( $segment, 10 + 8 ) );

			$exif = $this->read_exif( $segment );
			$this->assertSame( array(), preg_grep( '/^GPS/', array_keys( $exif ) ) );
			$this->assertSame( 1, $exif['Orientation'] );
			$this->assertSame( array( 400, 600 ), array( $exif['ExifImageWidth'], $exif['ExifImageLength'] ) );
		}
	}

	/**
	 * A resized photo goes to the CDN without the location in its EXIF or XMP.
	 *
	 * @dataProvider data_editors
	 */
	public function test_location_is_removed( $editor ) {
		$this->use_editor( $editor );
		$file = $this->fixture( 'canola.jpg', $this->exif( true, array( 'gps' => true ) ) . $this->gps_xmp() );

		$this->resize( $file, 320 );

		$this->assertSame( array(), preg_grep( '/^GPS/', array_keys( exif_read_data( $file ) ) ) );
		$this->assertSame( 1, exif_read_data( $file )['Orientation'], 'The photo was turned upright.' );
		$xmp = implode( '', array_filter( $this->metadata_segments( $file ), array( $this, 'is_not_exif' ) ) );
		$this->assertStringNotContainsString( 'GPS', $xmp );
		$this->assertStringContainsString( '<dc:title>Kept</dc:title>', $xmp );
		$this->assertStringContainsString( 'e:ExposureTime="1/60"', $xmp );
	}

	public function is_not_exif( $segment ) {
		return ! $this->is_exif( $segment );
	}

	/**
	 * EXIF or XMP whose location can't be removed is left out.
	 */
	public function test_unreadable_location_is_left_out() {
		$processor = new BNOG_Image_Processor();
		$size      = array(
			'width'  => 1,
			'height' => 1,
		);

		// The GPS IFD points past the end.
		$segment = $this->exif( false, array( 'gps' => true ) );
		$segment = substr( $segment, 0, -30 );
		$segment = substr_replace( $segment, pack( 'n', strlen( $segment ) - 2 ), 2, 2 );
		$this->assertFalse( $this->invoke_private( $processor, 'update_exif', $segment, $size, false, true ) );
		$this->assertIsString( $this->invoke_private( $processor, 'update_exif', $segment, $size, false, false ) );

		// A location under a prefix that isn't bound to the EXIF namespace.
		$xmp = $this->segment( "\xE1", "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><rdf:Description exif:GPSLatitude=\"1\"/></x:xmpmeta>" );
		$this->assertFalse( $this->invoke_private( $processor, 'update_xmp', $xmp, false, true ) );
		$this->assertSame( $xmp, $this->invoke_private( $processor, 'update_xmp', $xmp, false, false ) );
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
		$this->assertFalse( $this->invoke_private( $processor, 'update_exif', $this->exif( false, array( 'ascii' => true ) ), $size, true ) );
	}

	/**
	 * A photo turned upright whose orientation tag can't be reset loses its EXIF.
	 *
	 * @requires extension exif
	 */
	public function test_exif_that_cant_be_reset_is_left_out() {
		$this->use_editor( 'WP_Image_Editor_GD' );
		$file = $this->fixture( 'test-image-rotated-90ccw.jpg', $this->exif( false, array( 'ascii' => true ) ) );
		$this->assertEquals( 6, @exif_read_data( $file )['Orientation'] );

		$this->resize( $file, 600 );

		$this->assertSame( array( 600, 400 ), array_slice( getimagesize( $file ), 0, 2 ) );
		$this->assertSame( array(), array_filter( $this->metadata_segments( $file ), array( $this, 'is_exif' ) ) );
	}

	/**
	 * If so, the editor's own EXIF is used instead, as Imagick writes it with the orientation reset.
	 *
	 * @requires extension exif
	 */
	public function test_editors_own_exif_is_used_if_the_original_cant_be_reset() {
		$this->use_editor( 'BNOG_Resize_Meta_Exif_Editor' );
		BNOG_Resize_Meta_Exif_Editor::$exif = $this->invoke_private( new BNOG_Image_Processor(), 'update_exif', $this->exif( true, array( 'gps' => true ) ), array( 'width' => 1, 'height' => 1 ), true );
		$file = $this->fixture( 'test-image-rotated-90ccw.jpg', $this->exif( false, array( 'ascii' => true ) ) );

		$this->resize( $file, 600 );

		$exif = exif_read_data( $file );
		$this->assertSame( 1, $exif['Orientation'] );
		$this->assertSame( array( 600, 400 ), array( $exif['ExifImageWidth'], $exif['ExifImageLength'] ) );
		$this->assertSame( array(), preg_grep( '/^GPS/', array_keys( $exif ) ) );
	}

	/**
	 * If the metadata can't be written, the original is left alone.
	 */
	public function test_original_is_kept_if_metadata_cant_be_written() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root can write read-only files.' );
		}

		$this->use_editor( 'BNOG_Resize_Meta_Readonly_Editor' );
		$file   = $this->fixture( 'waffles.jpg' );
		$before = md5_file( $file );

		$result = ( new BNOG_Image_Processor() )->process( $file, array( 'max_width' => 300, 'max_height' => 300 ) );

		$this->assertWPError( $result );
		$this->assertSame( $before, md5_file( $file ) );
		$this->assertSame( array( $file ), glob( $this->dir . '/*' ) );
	}

	/**
	 * Output that can't be read is not used.
	 */
	public function test_unexpected_output_is_not_used() {
		$output = $this->dir . '/output.jpg';
		file_put_contents( $output, "\xFF\xD8garbage" );

		$this->assertFalse( $this->invoke_private( new BNOG_Image_Processor(), 'copy_jpeg_metadata', DIR_TESTDATA . '/images/waffles.jpg', $output, array( 'width' => 1, 'height' => 1 ), false ) );
		$this->assertSame( "\xFF\xD8garbage", file_get_contents( $output ) );
	}

	/**
	 * Locations in other namespaces, or in the default one, leave the whole XMP out.
	 *
	 * @dataProvider data_editors
	 */
	public function test_location_in_other_namespaces_leaves_xmp_out( $editor ) {
		$this->use_editor( $editor );
		$xmps = array(
			// As DJI drones write it.
			"<rdf:Description xmlns:drone-dji=\"http://www.dji.com/drone-dji/1.0/\" drone-dji:GpsLatitude=\"48.123\" drone-dji:GpsLongitude=\"16.54\" drone-dji:AbsoluteAltitude=\"+480\"/>",
			"<rdf:Description><GPSLatitude xmlns=\"http://ns.adobe.com/exif/1.0/\">48,12.345N</GPSLatitude></rdf:Description>",
		);

		foreach ( $xmps as $xmp ) {
			$file = $this->fixture( 'canola.jpg', $this->segment( "\xE1", "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>$xmp</x:xmpmeta>" ) . $this->segment( "\xFE", 'Kept' ) );

			$this->resize( $file, 320 );

			$this->assertSame( array( $this->segment( "\xFE", 'Kept' ) ), $this->metadata_segments( $file ), $xmp );
		}
	}

	/**
	 * A GPS pointer anywhere but once in the first IFD leaves the EXIF out.
	 */
	public function test_odd_gps_pointers_leave_exif_out() {
		$processor = new BNOG_Image_Processor();
		$size      = array(
			'width'  => 1,
			'height' => 1,
		);

		foreach ( array( true, false ) as $big_endian ) {
			$l = $big_endian ? 'N' : 'V';
			$s = $big_endian ? 'n' : 'v';

			// The orientation entry made into a second GPS pointer to the same IFD.
			$segment = $this->exif( $big_endian, array( 'gps' => true ) );
			$gps     = substr( $segment, 10 + 8 + 2 + 24, 12 );
			$twice   = substr_replace( $segment, $gps, 10 + 8 + 2, 12 );
			$this->assertFalse( $this->invoke_private( $processor, 'update_exif', $twice, $size, false, true ) );

			// A second IFD with a GPS pointer: point IFD0's next-IFD offset at the GPS-less EXIF IFD, rewritten as one.
			$segment = $this->exif( $big_endian );
			$exif_at = 8 + 2 + 24 + 4;
			$tiff    = substr( $segment, 10 );
			$tiff    = substr_replace( $tiff, pack( $l, $exif_at ), 8 + 2 + 24, 4 );
			$tiff    = substr_replace( $tiff, pack( $s, 0x8825 ), $exif_at + 2, 2 );
			$segment = substr( $segment, 0, 10 ) . $tiff;
			$this->assertFalse( $this->invoke_private( $processor, 'update_exif', $segment, $size, false, true ) );
			$this->assertIsString( $this->invoke_private( $processor, 'update_exif', $segment, $size, false, false ) );
		}
	}
}

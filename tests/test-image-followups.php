<?php
/**
 * Tests for images barely over the size limit, temporary files left after PHP was
 * killed, and the MIME type of images that a site maps to another format.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Image_Followups extends BNOG_Unit_Test_Case {

	/**
	 * Folder in uploads that holds only the files under test.
	 *
	 * @var string
	 */
	private $dir;

	public function set_up() {
		parent::set_up();
		$this->dir = wp_upload_dir()['basedir'] . '/' . uniqid( 'image-followups-' );
		mkdir( $this->dir );
	}

	public function tear_down() {
		foreach ( array_diff( scandir( $this->dir ), array( '.', '..' ) ) as $name ) {
			$path = $this->dir . '/' . $name;
			is_dir( $path ) && ! is_link( $path ) ? rmdir( $path ) : unlink( $path );
		}
		rmdir( $this->dir );
		parent::tear_down();
	}

	private function use_editor( $class, $mime = 'image/jpeg' ) {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';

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
	 * Create a 640x480 photo, or one of another size.
	 */
	private function photo( $name, $width = 640, $height = 480 ) {
		$file  = $this->dir . '/' . $name;
		$image = imagescale( imagecreatefromjpeg( DIR_TESTDATA . '/images/canola.jpg' ), $width, $height );
		'png' === pathinfo( $name, PATHINFO_EXTENSION ) ? imagepng( $image, $file ) : imagejpeg( $image, $file, 100 );
		clearstatcache();
		return $file;
	}

	private function process( $file, $options = array() ) {
		$result = ( new BNOG_Image_Processor() )->process( $file, $options );
		clearstatcache();
		return $result;
	}

	private function limit( $width, $height = null ) {
		return array( 'max_width' => $width, 'max_height' => $height ? $height : $width, 'jpeg_quality' => 60 );
	}

	public function data_editors() {
		return array(
			'GD'      => array( 'WP_Image_Editor_GD' ),
			'Imagick' => array( 'WP_Image_Editor_Imagick' ),
		);
	}

	/**
	 * @dataProvider data_editors
	 */
	public function test_image_1px_over_the_limit_is_compressed( $editor ) {
		$this->use_editor( $editor );

		foreach ( array( array( 501, 376 ), array( 376, 501 ), array( 501, 501 ) ) as $size ) {
			$file   = $this->photo( 'photo.jpg', $size[0], $size[1] );
			$before = filesize( $file );

			$this->assertSame( $file, $this->process( $file, $this->limit( 500 ) ) );
			$this->assertLessThan( $before, filesize( $file ) );
			$this->assertSame( $size, array_slice( getimagesize( $file ), 0, 2 ) );
		}

		// 2px over is resized.
		$file = $this->photo( 'photo.jpg', 502, 376 );
		$this->assertSame( $file, $this->process( $file, $this->limit( 500 ) ) );
		$this->assertSame( 500, getimagesize( $file )[0] );
	}

	/**
	 * 1px too wide, but so tall that the height changes by more.
	 */
	public function test_long_image_1px_over_the_limit_is_resized() {
		$file = $this->photo( 'photo.jpg', 101, 600 );
		$this->assertSame( $file, $this->process( $file, $this->limit( 100, 1000 ) ) );
		$this->assertSame( 100, getimagesize( $file )[0] );
	}

	/**
	 * @dataProvider data_editors
	 */
	public function test_png_1px_over_the_limit_is_converted( $editor ) {
		$this->use_editor( $editor );
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		$file = $this->photo( 'photo.png', 501, 376 );

		$this->assertSame( $this->dir . '/photo.jpg', $this->process( $file, $this->limit( 500 ) ) );
		$this->assertSame( 501, getimagesize( $this->dir . '/photo.jpg' )[0] );
		$this->assertFileDoesNotExist( $file );
	}

	/**
	 * The stored photo is 1200x1800 and the upright one 1800x1200. WordPress rotates it, as within the limits.
	 *
	 * @requires extension exif
	 * @dataProvider data_editors
	 */
	public function test_rotated_photo_1px_over_the_limit_is_left_alone( $editor ) {
		$this->use_editor( $editor );
		$file = $this->dir . '/photo.jpg';
		copy( DIR_TESTDATA . '/images/test-image-rotated-90ccw.jpg', $file );
		$before = md5_file( $file );

		$this->assertSame( $file, $this->process( $file, $this->limit( 1799, 1500 ) ) );
		$this->assertSame( $before, md5_file( $file ) );

		$this->assertSame( $file, $this->process( $file, $this->limit( 1500, 1799 ) ) );
		$this->assertSame( array( 1500, 1000 ), array_slice( getimagesize( $file ), 0, 2 ) );
	}

	public function test_other_resize_errors_are_reported() {
		$file   = $this->photo( 'photo.jpg' );
		$before = md5_file( $file );
		add_filter( 'image_resize_dimensions', '__return_false' );

		$result = $this->process( $file, $this->limit( 500 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'error_getting_dimensions', $result->get_error_code() );
		$this->assertSame( $before, md5_file( $file ) );
	}

	/**
	 * Create a file named like a temporary file.
	 *
	 * @param int    $name_age Age in the name, in seconds.
	 * @param int    $file_age Age of the file, in seconds.
	 * @param string $suffix   What follows the unique ID.
	 * @return string Path to the file.
	 */
	private function leftover( $name_age, $file_age, $suffix = '.jpg' ) {
		static $count = 0;
		$file = $this->dir . sprintf( '/bnog_%08x%05x', time() - $name_age, ++$count ) . $suffix;
		file_put_contents( $file, 'partial' );
		touch( $file, time() - $file_age );
		return $file;
	}

	public function test_old_temporary_files_are_deleted() {
		$old = array();
		foreach ( array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ) as $extension ) {
			$old[] = $this->leftover( 2 * DAY_IN_SECONDS, 2 * DAY_IN_SECONDS, ".$extension" );
		}
		// The pattern must fit what the plugin really writes.
		$written = '';
		add_filter(
			'image_make_intermediate_size',
			function ( $file ) use ( &$written ) {
				$written = $file;
				return $file;
			}
		);
		$photo = $this->photo( 'photo.jpg' );
		$this->process( $photo, $this->limit( 300 ) );
		$this->assertMatchesRegularExpression( '/^bnog_[0-9a-f]{13}\.jpg$/', basename( $written ) );
		$this->assertEqualsWithDelta( time(), hexdec( substr( basename( $written ), 5, 8 ) ), 60 );

		$this->assertSame( array( $photo ), glob( $this->dir . '/*' ) );
	}

	/**
	 * Only files that are really gone are logged.
	 */
	public function test_deleted_temporary_files_are_logged() {
		$old     = 2 * DAY_IN_SECONDS;
		$deleted = $this->leftover( $old, $old );
		$vetoed  = $this->leftover( $old, $old );
		add_filter(
			'wp_delete_file',
			function ( $file ) use ( $vetoed ) {
				return $file === $vetoed ? '' : $file;
			}
		);
		$photo    = $this->photo( 'photo.jpg' );
		$log      = $this->dir . '/test.log';
		$previous = ini_set( 'error_log', $log );

		try {
			$this->process( $photo, $this->limit( 300 ) );
		} finally {
			ini_set( 'error_log', (string) $previous );
		}

		$this->assertFileDoesNotExist( $deleted );
		$this->assertFileExists( $vetoed );
		$this->assertStringContainsString( "Deleted old temporary file: $deleted", file_get_contents( $log ) );
		$this->assertStringNotContainsString( $vetoed, file_get_contents( $log ) );
	}

	public function test_anything_else_is_kept() {
		$old  = 2 * DAY_IN_SECONDS;
		$keep = array(
			'new'                => $this->leftover( 60, 60 ),
			'name is new'        => $this->leftover( 60, $old ),
			'file is new'        => $this->leftover( $old, 60 ),
			'a size'             => $this->leftover( $old, $old, '-300x200.jpg' ),
			'by another plugin'  => $this->leftover( $old, $old, '.jpg.webp' ),
			'other type'         => $this->leftover( $old, $old, '.pdf' ),
			'uppercase'          => $this->leftover( $old, $old, '.JPG' ),
			'longer ID'          => $this->leftover( $old, $old, '0.jpg' ),
			'no extension'       => $this->leftover( $old, $old, '' ),
			'other prefix'       => $this->dir . '/my-bnog_' . sprintf( '%08x00000', time() - $old ) . '.jpg',
			'not hexadecimal'    => $this->dir . '/bnog_summer-photos.jpg',
			'link'               => $this->dir . '/bnog_' . sprintf( '%08x', time() - $old ) . 'fffff.jpg',
			'folder'             => $this->dir . '/bnog_' . sprintf( '%08x', time() - $old ) . 'eeeee.jpg',
		);
		touch( $keep['other prefix'], time() - $old );
		touch( $keep['not hexadecimal'], time() - $old );
		symlink( $keep['not hexadecimal'], $keep['link'] );
		mkdir( $keep['folder'] );
		touch( $keep['folder'], time() - $old );

		$this->process( $this->photo( 'photo.jpg' ), $this->limit( 300 ) );

		foreach ( $keep as $case => $file ) {
			$this->assertTrue( file_exists( $file ), $case );
		}
	}

	/**
	 * An import can keep the date of a file, and processes it before the attachment exists.
	 */
	public function test_image_being_processed_is_kept() {
		$file = $this->leftover( 2 * DAY_IN_SECONDS, 0 );
		rename( $this->photo( 'photo.jpg' ), $file );
		touch( $file, time() - 2 * DAY_IN_SECONDS );

		$this->assertSame( $file, $this->process( $file, $this->limit( 300 ) ) );
		$this->assertSame( 300, getimagesize( $file )[0] );
	}

	public function test_files_of_attachments_are_kept() {
		$old      = 2 * DAY_IN_SECONDS;
		$attached = $this->leftover( $old, $old );
		$original = $this->leftover( $old, $old );
		$size     = $this->leftover( $old, $old );
		$backup   = $this->leftover( $old, $old );
		$unused   = $this->leftover( $old, $old );

		// The attachment has the same name with another extension.
		$converted = $this->leftover( $old, $old );
		self::factory()->attachment->create_object( substr( $converted, 0, -3 ) . 'webp', 0, array( 'post_mime_type' => 'image/webp' ) );

		self::factory()->attachment->create_object( $attached, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$id = self::factory()->attachment->create_object( $this->photo( 'other.jpg' ), 0, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $id, array( 'original_image' => basename( $original ), 'sizes' => array( 'large' => array( 'file' => basename( $size ) ) ) ) );
		update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => basename( $backup ) ) ) );

		$photo = $this->photo( 'photo.jpg' );

		// If the query fails, everything counts as in use.
		$break = function ( $query ) {
			return false !== strpos( $query, "'_wp_attachment_backup_sizes'" ) ? 'SELECT broken FROM' : $query;
		};
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		$this->process( $photo, $this->limit( 400 ) );
		$GLOBALS['wpdb']->suppress_errors( false );
		remove_filter( 'query', $break );
		$this->assertFileExists( $unused );

		$this->process( $photo, $this->limit( 300 ) );
		$this->assertFileDoesNotExist( $unused );
		foreach ( array( $attached, $original, $size, $backup, $converted ) as $file ) {
			$this->assertFileExists( $file );
		}
	}

	/**
	 * The new type is recorded for the main file, its sizes and translations, also if the site maps formats.
	 *
	 * @testWith ["jpg", "webp", true]
	 *           ["png", "webp", true]
	 *           ["png", "jpg", false]
	 */
	public function test_sync_records_the_type_of_the_new_file( $from, $to, $mapped ) {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		$this->configure_plugin( array( 'max_width' => 300, 'max_height' => 300, 'convert_png_to_jpg' => true, 'keep_local_files' => true ) );
		$this->map_jpeg_to_webp( $mapped );
		$old_type = wp_check_filetype( "a.$from" )['type'];
		$new_type = wp_check_filetype( "a.$to" )['type'];
		$main     = $this->photo( "photo.$from" );
		$size     = $this->photo( "photo-400x300.$from", 400, 300 );
		$ids      = array();

		for ( $i = 0; $i < 2; $i++ ) {
			$ids[ $i ] = self::factory()->attachment->create_object( $main, 0, array( 'post_mime_type' => $old_type ) );
			wp_update_attachment_metadata(
				$ids[ $i ],
				array(
					'file'  => _wp_relative_upload_path( $main ),
					'sizes' => array( 'medium' => array( 'file' => basename( $size ), 'width' => 400, 'height' => 300, 'mime-type' => $old_type ) ),
				)
			);
		}

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $ids[0], true ) );

		$file = wp_get_attachment_metadata( $ids[0] )['sizes']['medium']['file'];
		$this->assertSame( $to, pathinfo( $file, PATHINFO_EXTENSION ) );

		foreach ( $ids as $id ) {
			$medium = wp_get_attachment_metadata( $id )['sizes']['medium'];
			$this->assertSame( $this->dir . "/photo.$to", get_attached_file( $id ) );
			$this->assertSame( $new_type, get_post_mime_type( $id ) );
			$this->assertSame( $file, $medium['file'] );
			$this->assertSame( $new_type, $medium['mime-type'] );
		}
		$this->assertFileDoesNotExist( $main );
		$this->assertFileDoesNotExist( $size );
	}

	public function test_upload_records_the_type_of_the_new_file() {
		$this->use_editor( 'WP_Image_Editor_GD', 'image/webp' );
		$this->configure_plugin( array( 'max_width' => 300 ) );
		$this->map_jpeg_to_webp( true );
		$file = $this->photo( 'photo.jpg' );

		$upload = bunny_net_offload_gelform()->media_handler->handle_upload( array( 'file' => $file, 'url' => 'https://example.org/photo.jpg', 'type' => 'image/jpeg' ) );

		$this->assertSame( array( 'file' => $this->dir . '/photo.webp', 'url' => 'https://example.org/photo.webp', 'type' => 'image/webp' ), $upload );
		$this->assertFileDoesNotExist( $file );
	}

	private function map_jpeg_to_webp( $mapped ) {
		add_filter(
			'image_editor_output_format',
			function () use ( $mapped ) {
				return $mapped ? array( 'image/jpeg' => 'image/webp' ) : array();
			}
		);
	}
}

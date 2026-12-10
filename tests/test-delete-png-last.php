<?php
/**
 * Tests that a PNG converted to JPEG is deleted only once nothing refers to it anymore.
 *
 * Regression: the PNG was deleted first. If PHP was killed while references were being
 * updated, the remaining ones pointed at the deleted file for good.
 *
 * A thrown Error stands in for PHP being killed (memory or time limit). References are
 * checked as they are stored, because post meta doesn't pass through the URL rewriter,
 * and as visitors get them.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Delete_PNG_Last extends BNOG_Unit_Test_Case {

	const URL = 'http://example.org/wp-content/uploads/2026/12/';

	const CONTENT_UPDATE = '/^UPDATE \S+posts SET post_content/';

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Names of the files that were uploaded successfully, as keys.
	 *
	 * @var array
	 */
	private $uploaded = array();

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );
		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
	}

	public function tear_down() {
		$this->delete_files();
		parent::tear_down();
	}

	private function delete_files() {
		array_map( 'unlink', glob( $this->dir . '/pnglast*' ) );
	}

	public function intercept_http( $preempt, $args, $url ) {
		$response = parent::intercept_http( $preempt, $args, $url );
		if ( 'PUT' === $args['method'] && 200 === $response['response']['code'] ) {
			$this->uploaded[ basename( $url ) ] = true;
		}
		return $response;
	}

	/**
	 * Create an image attachment with two sizes that share one file.
	 *
	 * @param bool   $with_files Whether to create the files. False for a translation that shares them.
	 * @param string $ext        'png' or 'jpg'.
	 * @return int Attachment ID.
	 */
	private function create_image( $with_files = true, $ext = 'png' ) {
		if ( $with_files ) {
			$save = 'png' === $ext ? 'imagepng' : 'imagejpeg';
			$save( imagecreatetruecolor( 40, 40 ), "$this->dir/pnglast.$ext" );
			$save( imagecreatetruecolor( 10, 10 ), "$this->dir/pnglast-10x10.$ext" );
		}

		$mime = 'png' === $ext ? 'image/png' : 'image/jpeg';
		$size = array(
			'file'      => "pnglast-10x10.$ext",
			'width'     => 10,
			'height'    => 10,
			'mime-type' => $mime,
		);
		$id   = self::factory()->attachment->create_object( "2026/12/pnglast.$ext", 0, array( 'post_mime_type' => $mime ) );
		wp_update_attachment_metadata(
			$id,
			array(
				'file'   => "2026/12/pnglast.$ext",
				'width'  => 40,
				'height' => 40,
				'sizes'  => array(
					'thumbnail' => $size,
					'small'     => $size,
				),
			)
		);
		delete_post_meta( $id, BNOG_Media_Handler::WAIT_META );

		return $id;
	}

	/**
	 * Create two posts that use both files, in their content and in post meta.
	 *
	 * @param string $ext Extension of the files.
	 * @return int[] Post IDs.
	 */
	private function create_posts( $ext = 'png' ) {
		$text = self::URL . "pnglast.$ext " . self::URL . "pnglast-10x10.$ext";
		$ids  = self::factory()->post->create_many( 2, array( 'post_content' => $text ) );

		foreach ( $ids as $id ) {
			add_post_meta( $id, 'image', $text );
		}

		return $ids;
	}

	private function start_sync( $ids, $resize = true ) {
		update_option( BNOG_Media_Handler::QUEUE_OPTION, $ids );
		update_option(
			'bnog_sync_status',
			array(
				'running'            => true,
				'errors'             => 0,
				'sync_id'            => wp_generate_uuid4(),
				'resize_before_sync' => $resize,
			)
		);
	}

	/**
	 * Run the queue like a cron request.
	 *
	 * @return bool Whether the run ended normally, rather than by a simulated kill.
	 */
	private function run_cron() {
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		wp_cache_flush();

		try {
			bunny_net_offload_gelform()->media_handler->process_queue();
			$finished = true;
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage(), $e );
			$finished = false;
		}

		wp_cache_flush();
		clearstatcache();

		return $finished;
	}

	/**
	 * Run the queue and die in a filter.
	 *
	 * @param string $pattern Regex for the filtered value.
	 * @param int    $nth     Die at this match.
	 * @param string $hook    Filter.
	 * @return bool Whether the run ended normally, because there were fewer matches.
	 */
	private function run_cron_killed_at( $pattern, $nth = 1, $hook = 'query' ) {
		$count = 0;
		$kill  = function ( $value ) use ( $pattern, $nth, &$count ) {
			if ( preg_match( $pattern, $value ) && ++$count === $nth ) {
				throw new Error( 'killed' );
			}
			return $value;
		};
		add_filter( $hook, $kill );
		$finished = $this->run_cron();
		remove_filter( $hook, $kill );

		return $finished;
	}

	/**
	 * Make queries fail.
	 *
	 * @param string $pattern Regex for the query.
	 * @param int    $times   How often.
	 */
	private function fail_query( $pattern, $times = PHP_INT_MAX ) {
		$GLOBALS['wpdb']->suppress_errors(); // WP_UnitTestCase turns them on again.
		add_filter(
			'query',
			function ( $query ) use ( $pattern, &$times ) {
				return preg_match( $pattern, $query ) && $times-- > 0 ? 'SELECT broken' : $query;
			}
		);
	}

	private function fail_uploads_of( $pattern ) {
		$this->http_response_code = function ( $url, $args ) use ( $pattern ) {
			return 'PUT' === $args['method'] && preg_match( $pattern, $url ) ? 403 : 200;
		};
	}

	private function count_records() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_bnog_converted_png'" );
	}

	/**
	 * All references as stored in the database.
	 *
	 * @param int[] $post_ids Posts.
	 * @return string[] URLs.
	 */
	private function get_stored_references( $post_ids ) {
		global $wpdb;
		$ids   = implode( ',', $post_ids );
		$texts = array_merge(
			$wpdb->get_col( "SELECT post_content FROM {$wpdb->posts} WHERE ID IN ($ids)" ),
			$wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($ids) AND meta_key = 'image'" )
		);
		$this->assertCount( 2 * count( $post_ids ), $texts );

		return explode( ' ', implode( ' ', $texts ) );
	}

	/**
	 * Check that every stored reference, and every file of the attachments, is on disk.
	 */
	private function assert_local_files_exist( $post_ids, $attachment_ids, $message = '' ) {
		foreach ( $this->get_stored_references( $post_ids ) as $url ) {
			$this->assertFileExists( $this->dir . '/' . basename( $url ), "$message: reference" );
		}
		foreach ( $attachment_ids as $id ) {
			$this->assertFileExists( get_attached_file( $id ), "$message: main file of $id" );
			foreach ( wp_get_attachment_metadata( $id )['sizes'] as $size ) {
				$this->assertFileExists( $this->dir . '/' . $size['file'], "$message: size of $id" );
			}
		}
	}

	/**
	 * Check that visitors can load every reference, with the CDN or (local files kept) without.
	 */
	private function assert_visitors_get_files( $post_ids, $message = '' ) {
		$rewriter = bunny_net_offload_gelform()->url_rewriter;
		$this->reset_plugin_caches();
		set_transient( 'bnog_cdn_available', 1 );

		foreach ( $this->get_stored_references( $post_ids ) as $url ) {
			$rendered = $rewriter->filter_content( $url );
			if ( 0 === strpos( $rendered, self::URL ) ) {
				$this->assertFileExists( $this->dir . '/' . basename( $rendered ), $message );
			} else {
				$this->assertArrayHasKey( basename( $rendered ), $this->uploaded, $message );
			}
		}
	}

	/**
	 * Check that attachments and references all use the same new files.
	 *
	 * @param int[]  $attachment_ids Attachments sharing the files.
	 * @param int[]  $post_ids       Posts.
	 * @param string $message        Message on failure.
	 * @param string $ext            Extension of the new files.
	 */
	private function assert_converted( $attachment_ids, $post_ids, $message = '', $ext = 'jpg' ) {
		$main = wp_basename( get_post_meta( $attachment_ids[0], '_wp_attached_file', true ) );
		$size = wp_get_attachment_metadata( $attachment_ids[0] )['sizes']['thumbnail']['file'];
		$this->assertMatchesRegularExpression( "/^pnglast(-\d)?\.$ext$/", $main, $message );
		$this->assertMatchesRegularExpression( "/^pnglast-10x10(-\d)?\.$ext$/", $size, $message );

		foreach ( $attachment_ids as $id ) {
			$metadata = wp_get_attachment_metadata( $id );
			$this->assertSame( "2026/12/$main", get_post_meta( $id, '_wp_attached_file', true ), "$message: $id" );
			$this->assertSame( "2026/12/$main", $metadata['file'], "$message: $id" );
			$this->assertSame( $size, $metadata['sizes']['thumbnail']['file'], "$message: $id" );
			$this->assertSame( $size, $metadata['sizes']['small']['file'], "$message: $id" );
			if ( 'jpg' === $ext ) {
				$this->assertSame( 'image/jpeg', get_post_mime_type( $id ), "$message: $id" );
				$this->assertSame( 'image/jpeg', $metadata['sizes']['small']['mime-type'], "$message: $id" );
			}
		}

		$this->assertSame(
			array( self::URL . $main, self::URL . $size ),
			array_values( array_unique( $this->get_stored_references( $post_ids ) ) ),
			$message
		);
		$this->assertSame( 0, $this->count_records(), $message );
	}

	/**
	 * Without a kill, the result is the same as in 1.0.26.
	 *
	 * @group same-as-1.0.26
	 * @testWith [true, ""]
	 *           [false, ""]
	 *           [true, "/pnglast/"]
	 *           [false, "/pnglast/"]
	 *           [true, "/pnglast-10x10/"]
	 *           [false, "/pnglast-10x10/"]
	 *
	 * @param bool   $keep_local_files Whether local files are kept.
	 * @param string $failing_uploads  Regex for the uploads that fail.
	 */
	public function test_conversion_without_a_kill( $keep_local_files, $failing_uploads ) {
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => $keep_local_files,
			)
		);
		if ( $failing_uploads ) {
			$this->fail_uploads_of( $failing_uploads );
		}
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		$this->start_sync( array( $ids[0] ) );

		for ( $run = 1; $run <= 4; $run++ ) {
			$this->assertTrue( $this->run_cron() );
			if ( '/pnglast/' === $failing_uploads ) {
				// The sync stops at the main file, before the sizes are converted.
				$this->assertSame( array( self::URL . 'pnglast.jpg', self::URL . 'pnglast-10x10.png' ), array_values( array_unique( $this->get_stored_references( $posts ) ) ) );
				$this->assertSame( array( $this->dir . '/pnglast-10x10.png' ), glob( $this->dir . '/pnglast*.png' ) );
				$this->assertSame( '2026/12/pnglast.jpg', get_post_meta( $ids[1], '_wp_attached_file', true ) );
			} else {
				$this->assert_converted( $ids, $posts );
				$this->assertSame( array(), glob( $this->dir . '/pnglast*.png' ) );
			}
		}

		$this->assertSame( $failing_uploads ? '' : '1', get_post_meta( $ids[0], '_bnog_synced', true ) );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );

		if ( $keep_local_files || $failing_uploads ) {
			$this->assert_local_files_exist( $posts, $ids );

			// The CDN can't be reached.
			$this->reset_plugin_caches();
			set_transient( 'bnog_cdn_available', 0 );
			$content = get_post( $posts[0] )->post_content;
			$this->assertSame( $content, bunny_net_offload_gelform()->url_rewriter->filter_content( $content ) );

			// The plugin is disconnected.
			update_option( 'bnog_config', array( 'keep_local_files' => $keep_local_files ) );
			$this->run_cron();
			$this->assert_visitors_get_files( $posts );
		} else {
			$this->assertSame( array(), glob( $this->dir . '/pnglast*' ) );
			$this->assert_visitors_get_files( $posts );
		}
	}

	/**
	 * Sites can map JPEG to another format. The original of a resized image then stays on
	 * disk, unlike a PNG that is converted.
	 *
	 * @group same-as-1.0.26
	 * @testWith ["jpg"]
	 *           ["png"]
	 *
	 * @param string $ext Extension of the original.
	 */
	public function test_mapped_format( $ext ) {
		if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
			$this->markTestSkipped( 'No WebP support.' );
		}
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'max_width'          => 8,
				'max_height'         => 8,
			)
		);
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);
		$posts = $this->create_posts( $ext );
		$ids   = array( $this->create_image( true, $ext ), $this->create_image( false, $ext ) );
		$this->start_sync( array( $ids[0] ) );

		$this->assertTrue( $this->run_cron() );

		$this->assert_converted( $ids, $posts, '', 'webp' );
		$this->assertSame( 'jpg' === $ext, file_exists( "$this->dir/pnglast.$ext" ) );
		$this->assertSame( 'jpg' === $ext, file_exists( "$this->dir/pnglast-10x10.$ext" ) );
		$this->assert_local_files_exist( $posts, $ids );
		$this->assert_visitors_get_files( $posts );
		$this->assertSame( '1', get_post_meta( $ids[0], '_bnog_synced', true ) );
	}

	/**
	 * Translation plugins can prevent the deletion of a file.
	 *
	 * @group same-as-1.0.26
	 */
	public function test_png_that_may_not_be_deleted() {
		$posts = $this->create_posts();
		$id    = $this->create_image();
		add_filter( 'wp_delete_file', '__return_empty_string' );
		$this->start_sync( array( $id ) );

		$this->assertTrue( $this->run_cron() );

		$this->assert_converted( array( $id ), $posts );
		$this->assertFileExists( $this->dir . '/pnglast.png' );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
	}

	/**
	 * Die before every single query of a sync in turn, and then before every deletion.
	 *
	 * @testWith [true, true]
	 *           [false, true]
	 *           [true, false]
	 *
	 * @param bool $keep_local_files Whether local files are kept.
	 * @param bool $resize_again     Whether the next sync resizes too.
	 */
	public function test_killed_at_any_point( $keep_local_files, $resize_again ) {
		global $wpdb;

		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => $keep_local_files,
			)
		);

		foreach ( array( 'query', 'wp_delete_file' ) as $hook ) {
			$kills = 0;
			for ( $nth = 1; $nth < 1000; $nth++ ) {
				$wpdb->query( 'SAVEPOINT pnglast' );
				$this->uploaded = array();
				$posts          = $this->create_posts();
				$ids            = array( $this->create_image(), $this->create_image( false ) );
				$this->start_sync( array( $ids[0] ) );

				$values = array();
				$record = function ( $value ) use ( &$values ) {
					$values[] = $value;
					return $value;
				};
				add_filter( $hook, $record, 5 );
				$finished = $this->run_cron_killed_at( '//', $nth, $hook );
				remove_filter( $hook, $record, 5 );
				$reached = count( $values ) >= $nth;
				$message = "killed at $hook $nth: " . ( $reached ? substr( preg_replace( '/\s+/', ' ', $values[ $nth - 1 ] ), 0, 300 ) : 'never' );

				// The image processor catches errors while it saves the JPEG, unlike a real kill.
				// Nothing has changed at that point.
				if ( $finished && $reached ) {
					$this->delete_files();
					$wpdb->query( 'ROLLBACK TO SAVEPOINT pnglast' );
					wp_cache_flush();
					continue;
				}
				++$kills;

				if ( $keep_local_files || ! get_post_meta( $ids[0], '_bnog_synced', true ) ) {
					$this->assert_local_files_exist( $posts, $ids, $message );
				}

				// Without resizing, an image that wasn't converted yet stays a PNG.
				$this->start_sync( array( $ids[0] ), $resize_again );
				$this->assertTrue( $this->run_cron(), $message );
				$this->assertSame( 0, $this->count_records(), $message );
				$this->assertSame( '1', get_post_meta( $ids[0], '_bnog_synced', true ), $message );
				$this->assert_visitors_get_files( $posts, $message );
				if ( $keep_local_files ) {
					$this->assert_local_files_exist( $posts, $ids, $message );
				}
				if ( $resize_again ) {
					$this->assert_converted( $ids, $posts, $message );
				}

				$this->delete_files();
				$wpdb->query( 'ROLLBACK TO SAVEPOINT pnglast' );
				wp_cache_flush();

				if ( $finished ) {
					break;
				}
			}
			$this->assertGreaterThan( 'query' === $hook ? 50 : 2, $kills );
			$this->assertLessThan( 1000, $nth );
		}
	}

	/**
	 * The PNG stays until a later sync, however often this fails.
	 */
	public function test_given_up_then_synced_without_resizing() {
		$posts = $this->create_posts();
		$id    = $this->create_image();
		$this->start_sync( array( $id ) );

		for ( $run = 1; $run <= BNOG_Media_Handler::MAX_ATTEMPTS; $run++ ) {
			$this->assertFalse( $this->run_cron_killed_at( '/^SELECT meta_id .*meta_value LIKE/s' ) );
			$this->assert_local_files_exist( $posts, array( $id ) );
		}
		$this->assertTrue( $this->run_cron() ); // Gives up.
		$this->assertSame( 1, get_option( 'bnog_sync_status' )['gave_up'] );
		$this->assertSame( '', get_post_meta( $id, '_bnog_synced', true ) );

		$this->start_sync( array( $id ), false );
		$this->assertTrue( $this->run_cron() );

		$this->assertSame( 0, $this->count_records() );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assert_local_files_exist( $posts, array( $id ) );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * A failed query returns no rows, like one without matches.
	 *
	 * @testWith ["/^SELECT post_id, meta_value .*_wp_attached_file. AND meta_value IN/s", 1]
	 *           ["/^SELECT post_id, meta_value .*_wp_attached_file. AND meta_value IN/s", 2]
	 *           ["/^SELECT post_id, meta_value .*_wp_attached_file. AND meta_value IN/s", 3]
	 *           ["/^SELECT ID .*post_content LIKE/s", 3]
	 *           ["/^SELECT meta_id .*meta_value LIKE/s", 3]
	 *
	 * @param string $pattern Regex for the query that fails.
	 * @param int    $times   How often. The first run tries 3 times to finish the main file.
	 */
	public function test_failed_search_is_repeated( $pattern, $times ) {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		$this->start_sync( array( $ids[0] ) );
		$this->fail_query( $pattern, $times );

		$this->assertTrue( $this->run_cron() );
		$this->assert_local_files_exist( $posts, $ids );
		$this->assertSame( $times < 3 ? '1' : '', get_post_meta( $ids[0], '_bnog_synced', true ) );

		$this->start_sync( array( $ids[0] ) );
		$this->assertTrue( $this->run_cron() );
		$this->assert_converted( $ids, $posts );
		$this->assertSame( array(), glob( $this->dir . '/pnglast*.png' ) );
		$this->assertSame( '1', get_post_meta( $ids[0], '_bnog_synced', true ) );
	}

	/**
	 * Trying again wouldn't help, so the sync goes on, but the PNG is still needed.
	 *
	 * @testWith ["/^UPDATE \\S+posts SET post_content/"]
	 *           ["/^UPDATE \\S+postmeta\\S* SET .meta_key. = .image./"]
	 *
	 * @param string $pattern Regex for the queries that fail.
	 */
	public function test_png_stays_if_a_reference_cannot_be_changed( $pattern ) {
		$posts = $this->create_posts();
		$id    = $this->create_image();
		$this->start_sync( array( $id ) );
		$this->fail_query( $pattern );

		$this->assertTrue( $this->run_cron() );

		$this->assert_local_files_exist( $posts, array( $id ) );
		$this->assertFileExists( $this->dir . '/pnglast.png' );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertSame( 0, $this->count_records() );
	}

	/**
	 * Kill a conversion while it updates references to the main file.
	 *
	 * @return array Attachment ID and post IDs.
	 */
	private function create_interrupted_conversion() {
		$posts = $this->create_posts();
		$id    = $this->create_image();
		$this->start_sync( array( $id ) );
		$this->assertFalse( $this->run_cron_killed_at( self::CONTENT_UPDATE, 2 ) );
		$this->assertSame( 1, $this->count_records() );

		return array( $id, $posts );
	}

	public function test_new_upload_does_not_get_the_name_meanwhile() {
		$this->create_interrupted_conversion();
		$this->assertSame( 'pnglast-1.png', wp_unique_filename( $this->dir, 'pnglast.png' ) );
	}

	/**
	 * Another file with the old name, e.g. uploaded by FTP, isn't the converted PNG.
	 */
	public function test_replaced_png_is_left_alone() {
		list( $id, $posts ) = $this->create_interrupted_conversion();
		imagepng( imagecreatetruecolor( 30, 30 ), $this->dir . '/pnglast.png' );

		$this->assertTrue( $this->run_cron() );

		$this->assertFileExists( $this->dir . '/pnglast.png' );
		$this->assert_local_files_exist( $posts, array( $id ) );
		$this->assertSame( 0, $this->count_records() );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
	}

	/**
	 * @testWith ["pnglast.png"]
	 *           ["pnglast.jpg"]
	 *
	 * @param string $name File that is gone.
	 */
	public function test_missing_files_do_not_block_the_sync( $name ) {
		list( $id ) = $this->create_interrupted_conversion();
		unlink( $this->dir . '/' . $name );

		$this->assertTrue( $this->run_cron() );

		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		if ( 'pnglast.jpg' === $name ) {
			$this->assertFileExists( $this->dir . '/pnglast.png' );
		}
	}

	/**
	 * The JPEG is gone and not in use anymore, so the remaining references keep the PNG.
	 */
	public function test_attachment_got_another_file_meanwhile() {
		list( $id ) = $this->create_interrupted_conversion();
		rename( $this->dir . '/pnglast.jpg', $this->dir . '/pnglast-new.jpg' );
		update_attached_file( $id, $this->dir . '/pnglast-new.jpg' );

		$this->assertTrue( $this->run_cron() );

		$this->assertFileExists( $this->dir . '/pnglast.png' );
		$this->assertSame( 0, $this->count_records() );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
	}

	/**
	 * Editing an image keeps the previous file as a backup.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $renamed Whether the attachment had its new name before PHP was killed.
	 */
	public function test_image_edited_meanwhile( $renamed ) {
		list( $id, $posts ) = $this->create_interrupted_conversion();
		$backup             = $renamed ? 'pnglast.jpg' : 'pnglast.png';

		copy( $this->dir . '/pnglast.jpg', $this->dir . '/pnglast-e1.jpg' );
		update_attached_file( $id, $this->dir . '/pnglast-e1.jpg' );
		update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => $backup ) ) );

		$this->assertTrue( $this->run_cron() );

		$this->assertFileExists( $this->dir . '/' . $backup );
		$this->assertSame( $renamed, ! file_exists( $this->dir . '/pnglast.png' ) );
		$this->assert_local_files_exist( $posts, array( $id ) );
		$this->assertSame( '2026/12/pnglast-e1.jpg', get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( 0, $this->count_records() );
	}

	/**
	 * Regenerating thumbnails uploads all files, and must not hide the unfinished work.
	 */
	public function test_thumbnails_regenerated_meanwhile() {
		list( $id, $posts ) = $this->create_interrupted_conversion();

		bunny_net_offload_gelform()->media_handler->process_thumbnails( wp_get_attachment_metadata( $id ), $id );

		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertSame( 0, $this->count_records() );
		$this->assertFileDoesNotExist( $this->dir . '/pnglast.png' );
		$this->assert_local_files_exist( $posts, array( $id ) );
	}

	/**
	 * The translation is synced first and takes the shared JPEG off the disk.
	 */
	public function test_translation_offloaded_meanwhile() {
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => false,
			)
		);
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		$this->start_sync( array( $ids[0] ) );
		$this->assertFalse( $this->run_cron_killed_at( self::CONTENT_UPDATE, 2 ) );

		$this->start_sync( array( $ids[1], $ids[0] ), false );
		$this->assertTrue( $this->run_cron() );

		$this->assertSame( 0, $this->count_records() );
		$this->assertSame( '1', get_post_meta( $ids[0], '_bnog_synced', true ) );
		$this->assertSame( array(), glob( $this->dir . '/pnglast*' ) );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * Nothing may be deleted while the attachment isn't synced.
	 */
	public function test_delete_local_files_meanwhile() {
		list( $id, $posts ) = $this->create_interrupted_conversion();
		update_option( 'bnog_delete_local_queue', array( $id ) );

		bunny_net_offload_gelform()->media_handler->process_delete_local_queue();

		$this->assert_local_files_exist( $posts, array( $id ) );
		$this->assertSame( 1, $this->count_records() );
	}
}

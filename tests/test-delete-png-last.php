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
	 * Names of the files on the CDN: uploaded successfully and not deleted since, as keys.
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
		} elseif ( 'DELETE' === $args['method'] && in_array( $response['response']['code'], array( 200, 404 ), true ) ) {
			unset( $this->uploaded[ basename( $url ) ] );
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

	/**
	 * Count records of unfinished or kept files, not of those only waiting for their CDN copy to go.
	 */
	private function count_records() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_bnog_converted_png' AND meta_value NOT LIKE '%delete_after%'" );
	}

	/**
	 * Records of an attachment whose references are still being updated.
	 *
	 * @param int $id Attachment ID.
	 * @return array[]
	 */
	private function get_unfinished_records( $id ) {
		return array_values(
			array_filter(
				get_post_meta( $id, '_bnog_converted_png' ),
				function ( $record ) {
					return ! $record['kept'] && ! isset( $record['delete_after'] );
				}
			)
		);
	}

	/**
	 * Records waiting for the CDN copy of their old file to be deleted.
	 *
	 * @return array[] Records by attachment ID and old name.
	 */
	private function get_pending_records() {
		global $wpdb;
		$pending = array();
		foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_bnog_converted_png'" ) as $row ) {
			$record = maybe_unserialize( $row->meta_value );
			if ( isset( $record['delete_after'] ) && ! $record['kept'] ) {
				$pending[ $row->post_id ][ $record['old'] ] = $record;
			}
		}
		return $pending;
	}

	/**
	 * Run the cleanup cron job, after the grace period if so asked.
	 *
	 * @param bool $due Whether the grace period is over.
	 */
	private function run_cleanup( $due = true ) {
		if ( $due ) {
			foreach ( $this->get_pending_records() as $id => $records ) {
				foreach ( $records as $record ) {
					update_post_meta( $id, '_bnog_converted_png', array_merge( $record, array( 'delete_after' => time() - 1 ) ), $record );
				}
			}
		}
		wp_cache_flush();
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ); // As in a new cron request.
		bunny_net_offload_gelform()->media_handler->delete_replaced_files();
		wp_cache_flush();
	}

	/**
	 * Put the original PNGs on the CDN, as a sync without resizing would, but without
	 * removing the local files or marking the attachments synced.
	 *
	 * @param int[] $ids Attachments sharing the files.
	 */
	private function put_pngs_on_cdn( $ids ) {
		$cdn = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/';
		$this->uploaded['pnglast.png']       = true;
		$this->uploaded['pnglast-10x10.png'] = true;
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_bnog_cdn_url', $cdn . 'pnglast.png' );
			update_post_meta( $id, '_bnog_cdn_url_thumbnail', $cdn . 'pnglast-10x10.png' );
			update_post_meta( $id, '_bnog_cdn_url_small', $cdn . 'pnglast-10x10.png' );
		}
	}

	/**
	 * Check that the PNGs left on the CDN are used by an attachment, or kept.
	 *
	 * @param int[]  $ids     Attachment IDs.
	 * @param string $message Message on failure.
	 */
	private function assert_only_used_pngs_on_cdn( $ids, $message = '' ) {
		$used = array();
		foreach ( $ids as $id ) {
			$metadata = wp_get_attachment_metadata( $id );
			$used     = array_merge(
				$used,
				array( wp_basename( get_attached_file( $id ) ) ),
				array_column( $metadata['sizes'], 'file' ),
				array_column( wp_list_filter( get_post_meta( $id, '_bnog_converted_png' ), array( 'kept' => true ) ), 'old' )
			);
		}
		$this->assertSame( array(), array_diff( preg_grep( '/\.png$/', array_keys( $this->uploaded ) ), $used ), $message );
	}

	/**
	 * Check that every CDN URL of the attachments names a file that is on the CDN.
	 *
	 * Visitors are sent there, whatever the content says.
	 *
	 * @param int[]  $ids     Attachment IDs.
	 * @param string $message Message on failure.
	 */
	private function assert_cdn_urls_valid( $ids, $message = '' ) {
		wp_cache_flush();
		foreach ( $ids as $id ) {
			foreach ( get_post_meta( $id ) as $key => $values ) {
				if ( 0 === strpos( $key, '_bnog_cdn_url' ) ) {
					$this->assertArrayHasKey( basename( $values[0] ), $this->uploaded, "$message: $key of $id" );
				}
			}
		}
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
		$this->assert_cdn_urls_valid( $attachment_ids, $message );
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
	 * Sites can map JPEG to another format. The original of a resized image is then replaced
	 * like a PNG that is converted: locally, and on the CDN if it was synced before.
	 *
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
		$this->start_sync( array( $ids[0] ), false );
		$this->assertTrue( $this->run_cron() );
		$this->assertArrayHasKey( "pnglast.$ext", $this->uploaded );
		$this->start_sync( array( $ids[0] ) );

		$this->assertTrue( $this->run_cron() );

		$this->assert_converted( $ids, $posts, '', 'webp' );
		$this->assertSame( array(), glob( "$this->dir/pnglast*.$ext" ) );
		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assert_local_files_exist( $posts, $ids );
		$this->assert_visitors_get_files( $posts );
		$this->assertSame( '1', get_post_meta( $ids[0], '_bnog_synced', true ) );

		$this->run_cleanup();

		$this->assertCount( 1, $this->requested_urls( 'DELETE', "/pnglast.$ext" ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', "/pnglast-10x10.$ext" ) );
		$this->assertSame( array(), preg_grep( "/\\.$ext$/", array_keys( $this->uploaded ) ) );
		$this->assert_cdn_urls_valid( $ids );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * A later sync finishes the update of the attachment's type, also when it wasn't a PNG.
	 */
	public function test_mapped_format_killed_before_the_type_is_updated() {
		if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
			$this->markTestSkipped( 'No WebP support.' );
		}
		$this->configure_plugin( array( 'max_width' => 8, 'max_height' => 8 ) );
		add_filter(
			'image_editor_output_format',
			function () {
				return array( 'image/jpeg' => 'image/webp' );
			}
		);
		$posts = $this->create_posts( 'jpg' );
		$id    = $this->create_image( true, 'jpg' );
		$this->start_sync( array( $id ) );

		$this->assertFalse( $this->run_cron_killed_at( "/^UPDATE \\S+posts\\S* SET .*post_mime_type\\S* = 'image\\/webp'/s" ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
		$this->assertTrue( $this->run_cron() );

		$this->assert_converted( array( $id ), $posts, '', 'webp' );
		$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
		$this->assertSame( array(), glob( "$this->dir/pnglast*.jpg" ) );
	}

	/**
	 * Convert the image and its translation after their PNGs were synced.
	 *
	 * @return array Attachment IDs and post IDs.
	 */
	private function convert_synced_image() {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		$this->start_sync( $ids, false );
		$this->assertTrue( $this->run_cron() );
		$this->assertSame( array( 'pnglast.png', 'pnglast-10x10.png' ), array_keys( $this->uploaded ) );
		$this->start_sync( array( $ids[0] ) );
		$this->assertTrue( $this->run_cron() );
		$this->assert_converted( $ids, $posts );

		return array( $ids, $posts );
	}

	/**
	 * PNGs already on the CDN are deleted there too, once nothing needs them, after a grace
	 * period for links from outside the database.
	 *
	 * Regression: they stayed on the CDN, even after the attachment was deleted.
	 */
	public function test_png_on_the_cdn_is_deleted_after_the_grace_period() {
		list( $ids, $posts ) = $this->convert_synced_image();
		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assertArrayHasKey( 'pnglast.png', $this->uploaded );
		$this->assertArrayHasKey( 'pnglast-10x10.png', $this->uploaded );
		$pending = $this->get_pending_records()[ $ids[0] ];
		$this->assertCount( 2, $pending );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, $pending['pnglast.png']['delete_after'], 5 );

		// The names stay reserved meanwhile.
		$this->assertSame( 'pnglast-1.png', wp_unique_filename( $this->dir, 'pnglast.png' ) );
		$this->assertSame( 'pnglast-10x10-1.png', wp_unique_filename( $this->dir, 'pnglast-10x10.png' ) );

		$this->run_cleanup( false );
		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assertCount( 2, $this->get_pending_records()[ $ids[0] ] );

		$this->run_cleanup();

		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );
		$this->assertCount( 1, $this->requested_urls( 'POST', 'pnglast.png' ) );
		$this->assertCount( 1, $this->requested_urls( 'POST', 'pnglast-10x10.png' ) );
		$this->assertEqualsCanonicalizing( array( wp_basename( get_attached_file( $ids[0] ) ), wp_get_attachment_metadata( $ids[0] )['sizes']['small']['file'] ), array_keys( $this->uploaded ) );
		$this->assertSame( array(), $this->get_pending_records() );
		$this->assertSame( array(), get_post_meta( $ids[0], '_bnog_converted_png' ) );
		$this->assert_cdn_urls_valid( $ids );
		$this->assert_visitors_get_files( $posts );
		$this->assertSame( 'pnglast.png', wp_unique_filename( $this->dir, 'pnglast.png' ) );
	}

	public function test_grace_period_is_filterable() {
		add_filter( 'bnog_replaced_file_grace_period', '__return_zero' );
		list( $ids, $posts ) = $this->convert_synced_image();

		$this->run_cleanup( false );

		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertSame( array(), $this->get_pending_records() );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * Deleting the attachment doesn't wait for the grace period.
	 */
	public function test_old_files_go_with_the_attachment() {
		list( $ids ) = $this->convert_synced_image();

		wp_delete_attachment( $ids[0], true );
		$this->assertSame( array(), $this->requested_urls( 'DELETE', '/pnglast.png' ) ); // The translation took the record.
		wp_delete_attachment( $ids[1], true );

		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );
		$this->assertSame( array(), preg_grep( '/^pnglast/', array_keys( $this->uploaded ) ) );
		$this->assertSame( array(), glob( $this->dir . '/pnglast*' ) );
	}

	/**
	 * What decided that the PNG could go is checked again when its CDN copy is due.
	 *
	 * @testWith ["unsynced", false]
	 *           ["translation's CDN URL", false]
	 *           ["failed search", false]
	 *           ["new reference", true]
	 *           ["structured reference", false]
	 *           ["another attachment", false]
	 *           ["local copy kept", false]
	 *
	 * @param string $change  What changed during the grace period.
	 * @param bool   $deleted Whether the PNG is deleted from the CDN.
	 */
	public function test_cleanup_checks_again( $change, $deleted ) {
		list( $ids, $posts ) = $this->convert_synced_image();
		$pending             = 1; // Of the main file's PNG. The size's goes, unless the whole attachment waits.
		$kept                = 0;
		$waits               = in_array( $change, array( 'unsynced', 'failed search' ), true );

		switch ( $change ) {
			case 'unsynced':
				delete_post_meta( $ids[0], '_bnog_synced' );
				break;
			case "translation's CDN URL":
				update_post_meta( $ids[1], '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/pnglast.png' );
				break;
			case 'failed search':
				$this->fail_query( '/^SELECT (1|ID) FROM \S+posts WHERE \(?post_content LIKE/' );
				break;
			case 'new reference':
				$posts[] = self::factory()->post->create( array( 'post_content' => self::URL . 'pnglast.png' ) );
				add_post_meta( end( $posts ), 'image', self::URL . 'pnglast.png' );
				$pending = 0;
				break;
			case 'structured reference':
				add_post_meta( $posts[0], '_fl_builder_data', array( self::URL . 'pnglast.png' ) );
				$pending = 0;
				$kept    = 1;
				break;
			case 'another attachment':
				self::factory()->attachment->create_object( '2026/12/pnglast.png', 0, array( 'post_mime_type' => 'image/png' ) );
				$pending = 0;
				break;
			case 'local copy kept':
				add_filter( 'wp_delete_file', '__return_empty_string' );
				imagepng( imagecreatetruecolor( 40, 40 ), $this->dir . '/pnglast.png' );
				$record = $this->get_pending_records()[ $ids[0] ]['pnglast.png'];
				update_post_meta( $ids[0], '_bnog_converted_png', array_merge( $record, array( 'hash' => md5_file( $this->dir . '/pnglast.png' ) ) ), $record );
				$pending = 0;
				$kept    = 1;
				break;
		}

		$this->run_cleanup();

		$remaining = $this->get_pending_records();
		$this->assertCount( (int) $deleted, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertCount( $waits ? 0 : 1, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );
		$this->assertCount( $waits ? 2 : $pending, $remaining ? $remaining[ $ids[0] ] : array() );
		$this->assertCount( $kept, wp_list_filter( get_post_meta( $ids[0], '_bnog_converted_png' ), array( 'kept' => true ) ) );
		$this->assert_cdn_urls_valid( $ids );
		$this->assert_visitors_get_files( $posts );
		if ( 'new reference' === $change ) {
			$this->assertSame( array( self::URL . 'pnglast.jpg' ), array_values( array_unique( $this->get_stored_references( array( end( $posts ) ) ) ) ) );
		}
	}

	/**
	 * A failed deletion is tried again at the next run, and a file that is already gone counts as deleted.
	 *
	 * @testWith [403]
	 *           [500]
	 *           [404]
	 *
	 * @param int $code Response to the deletion of a size.
	 */
	public function test_failed_cdn_deletion_is_repeated( $code ) {
		list( $ids, $posts ) = $this->convert_synced_image();
		$this->http_response_code = function ( $url, $args ) use ( $code ) {
			return 'DELETE' === $args['method'] && false !== strpos( $url, '/pnglast-10x10.png' ) ? $code : 200;
		};

		$this->run_cleanup();

		$this->assertArrayNotHasKey( 'pnglast.png', $this->uploaded );
		$this->assertSame( '1', get_post_meta( $ids[0], '_bnog_synced', true ) );
		if ( 404 === $code ) {
			$this->assertSame( array(), $this->get_pending_records() );
			return;
		}
		$this->assertSame( array( 'pnglast-10x10.png' ), array_keys( $this->get_pending_records()[ $ids[0] ] ) );
		$this->assertArrayHasKey( 'pnglast-10x10.png', $this->uploaded );
		$this->assert_visitors_get_files( $posts );

		// Tried again a day later, not at every run.
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $this->get_pending_records()[ $ids[0] ]['pnglast-10x10.png']['delete_after'], 5 );
		$this->run_cleanup( false );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );

		$this->http_response_code = 200;
		$this->run_cleanup();

		$this->assertCount( 2, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );
		$this->assertArrayNotHasKey( 'pnglast-10x10.png', $this->uploaded );
		$this->assertSame( array(), $this->get_pending_records() );
	}

	/**
	 * Files that have to wait are checked again a day later, so they can't use up every run.
	 *
	 * @testWith ["unsynced"]
	 *           ["translation's CDN URL"]
	 *           ["failed search"]
	 *
	 * @param string $change Why they wait.
	 */
	public function test_waiting_files_are_put_off_a_day( $change ) {
		list( $ids ) = $this->convert_synced_image();
		if ( 'unsynced' === $change ) {
			delete_post_meta( $ids[0], '_bnog_synced' );
		} elseif ( 'failed search' === $change ) {
			$this->fail_query( '/^SELECT 1 FROM \S+posts WHERE \(post_content LIKE/' );
		} else {
			update_post_meta( $ids[1], '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/pnglast.png' );
			update_post_meta( $ids[1], '_bnog_cdn_url_small', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/pnglast-10x10.png' );
		}

		$this->run_cleanup();

		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		foreach ( $this->get_pending_records()[ $ids[0] ] as $record ) {
			$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $record['delete_after'], 5 );
		}
	}

	/**
	 * An attachment's files are searched for together, and only updated if something was found.
	 */
	public function test_one_search_for_all_files_of_an_attachment() {
		list( $ids, $posts ) = $this->convert_synced_image();
		$searches            = array();
		add_filter(
			'query',
			function ( $query ) use ( &$searches ) {
				if ( preg_match( '/^SELECT (1|ID) FROM \S+posts WHERE \(?post_content LIKE/', $query, $matches ) ) {
					$searches[] = $matches[1];
				}
				return $query;
			}
		);

		$this->run_cleanup();

		$this->assertSame( array( '1' ), $searches );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * The storage refuses paths that could be a folder. Asking again won't change that.
	 */
	public function test_path_that_cannot_be_deleted_is_kept() {
		list( $ids ) = $this->convert_synced_image();
		$record      = $this->get_pending_records()[ $ids[0] ]['pnglast.png'];
		update_post_meta( $ids[0], '_bnog_converted_png', array_merge( $record, array( 'old' => 'pnglast#1.png' ) ), $record );

		$this->run_cleanup();

		$this->assertSame( array(), $this->requested_urls( 'DELETE', 'pnglast#1' ) );
		$this->assertSame( array( 'pnglast#1.png' ), array_column( wp_list_filter( get_post_meta( $ids[0], '_bnog_converted_png' ), array( 'kept' => true ) ), 'old' ) );
		$this->assertSame( array(), $this->get_pending_records() );
	}

	/**
	 * Check Files leaves records waiting for the cleanup alone, and doesn't count their PNGs as broken links.
	 */
	public function test_check_files_leaves_pending_records_alone() {
		list( $ids, $posts ) = $this->convert_synced_image();
		$records             = get_post_meta( $ids[0], '_bnog_converted_png' );
		$this->http_requests = array();

		$result = bunny_net_offload_gelform()->repair->check_attachment( $ids[0] );

		$this->assertSame( $records, get_post_meta( $ids[0], '_bnog_converted_png' ) );
		$this->assertEmpty( $result['records_fixed'] );
		$this->assertEmpty( $result['references_fixed'] );
		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * Check Files can't requeue while the cleanup holds the queue lock, so the cleanup waits for it.
	 */
	public function test_cleanup_waits_for_check_files() {
		list( $ids ) = $this->convert_synced_image();
		update_option( BNOG_Repair::STATUS_OPTION, array( 'running' => true ) );
		wp_schedule_single_event( time() + 60, BNOG_Repair::CRON_HOOK );

		$this->run_cleanup();

		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assertGreaterThan( time() + 30 * MINUTE_IN_SECONDS, wp_next_scheduled( BNOG_Media_Handler::DELETE_REPLACED_HOOK ) );
		$this->assertCount( 2, $this->get_pending_records()[ $ids[0] ] );

		wp_clear_scheduled_hook( BNOG_Repair::CRON_HOOK );
		$this->run_cleanup( false );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
	}

	/**
	 * A sync working on the records at the same time holds the lock: the cleanup comes back later.
	 */
	public function test_cleanup_waits_for_a_running_sync() {
		list( $ids ) = $this->convert_synced_image();
		$name        = $this->invoke_private( bunny_net_offload_gelform()->media_handler, 'get_queue_lock_name' );
		$other       = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) );

		$this->run_cleanup();
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		$other->close();

		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assertNotFalse( wp_next_scheduled( BNOG_Media_Handler::DELETE_REPLACED_HOOK ) );
		$this->assertCount( 2, $this->get_pending_records()[ $ids[0] ] );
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
				$this->put_pngs_on_cdn( $ids );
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
				$this->assert_cdn_urls_valid( $ids, $message );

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

				// Once due, the PNGs go from the CDN, unless still used.
				$this->run_cleanup();
				$this->assert_cdn_urls_valid( $ids, "$message, after the cleanup" );
				$this->assert_visitors_get_files( $posts, "$message, after the cleanup" );
				if ( $resize_again ) {
					$this->assertSame( array(), preg_grep( '/\.png$/', array_keys( $this->uploaded ) ), $message );
					$this->assertSame( array(), $this->get_pending_records(), $message );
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
	 * With no grace period, run the cleanup right after a sync of synced PNGs was killed at
	 * any query, and again after the next sync. It never deletes what visitors need.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $keep_local_files Whether local files are kept.
	 */
	public function test_cleanup_right_after_a_kill( $keep_local_files ) {
		global $wpdb;

		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => $keep_local_files,
			)
		);
		add_filter( 'bnog_replaced_file_grace_period', '__return_zero' );
		$kills = 0;

		for ( $nth = 1; $nth < 1000; $nth++ ) {
			$wpdb->query( 'SAVEPOINT pnglast' );
			$this->uploaded = array();
			$posts          = $this->create_posts();
			$ids            = array( $this->create_image(), $this->create_image( false ) );
			$this->put_pngs_on_cdn( $ids );
			foreach ( $ids as $id ) {
				update_post_meta( $id, '_bnog_synced', true );
			}
			$this->start_sync( array( $ids[0] ) );

			$values = array();
			$record = function ( $value ) use ( &$values ) {
				$values[] = $value;
				return $value;
			};
			add_filter( 'query', $record, 5 );
			$finished = $this->run_cron_killed_at( '//', $nth );
			remove_filter( 'query', $record, 5 );
			$reached = count( $values ) >= $nth;
			$message = "killed at $nth: " . ( $reached ? substr( preg_replace( '/\s+/', ' ', $values[ $nth - 1 ] ), 0, 300 ) : 'never' );

			// The image processor catches errors while it saves the JPEG, unlike a real kill.
			if ( $finished && $reached ) {
				$this->delete_files();
				$wpdb->query( 'ROLLBACK TO SAVEPOINT pnglast' );
				wp_cache_flush();
				continue;
			}

			if ( ! $finished ) {
				++$kills;

				// Between a kill and the next sync, links may already go to a JPEG that isn't
				// uploaded yet (a known issue). Then the cleanup must not delete anything at all.
				try {
					$this->assert_visitors_get_files( $posts );
					$broken = false;
				} catch ( \PHPUnit\Framework\AssertionFailedError $e ) {
					$broken = true;
				}
				$before = array_keys( $this->uploaded );
				$this->run_cleanup( false );
				if ( $broken ) {
					$this->assertSame( $before, array_keys( $this->uploaded ), "$message: deleted while links are broken" );
				} else {
					$this->assert_visitors_get_files( $posts, "$message, after the cleanup" );
				}
				$this->assert_cdn_urls_valid( $ids, "$message, after the cleanup" );

				$this->start_sync( array( $ids[0] ) );
				$this->assertTrue( $this->run_cron(), $message );
				$this->run_cleanup( false );
				$this->assert_cdn_urls_valid( $ids, "$message, at the end" );
				$this->assert_visitors_get_files( $posts, "$message, at the end" );
			}

			$this->delete_files();
			$wpdb->query( 'ROLLBACK TO SAVEPOINT pnglast' );
			wp_cache_flush();

			if ( $finished ) {
				break;
			}
		}
		$this->assertGreaterThan( 20, $kills );
		$this->assertLessThan( 1000, $nth );
	}

	/**
	 * Kill the cleanup itself at every query, then run it again.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $keep_local_files Whether local files are kept.
	 */
	public function test_cleanup_killed_at_any_point( $keep_local_files ) {
		global $wpdb;

		$kills = 0;

		for ( $nth = 1; $nth < 500; $nth++ ) {
			$wpdb->query( 'SAVEPOINT pnglast' );
			$this->uploaded      = array();
			$this->http_requests = array();
			list( $ids, $posts ) = $this->convert_synced_image();
			$this->configure_plugin(
				array(
					'convert_png_to_jpg' => true,
					'keep_local_files'   => $keep_local_files,
				)
			);
			foreach ( $this->get_pending_records() as $id => $records ) {
				foreach ( $records as $record ) {
					update_post_meta( $id, '_bnog_converted_png', array_merge( $record, array( 'delete_after' => time() - 1 ) ), $record );
				}
			}
			wp_cache_flush();

			$count = 0;
			$kill  = function ( $query ) use ( $nth, &$count ) {
				if ( ++$count === $nth ) {
					throw new Error( 'killed' );
				}
				return $query;
			};
			add_filter( 'query', $kill );
			$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
			try {
				bunny_net_offload_gelform()->media_handler->delete_replaced_files();
				$finished = true;
			} catch ( Error $e ) {
				$this->assertSame( 'killed', $e->getMessage(), $e );
				$finished = false;
			}
			remove_filter( 'query', $kill );
			wp_cache_flush();
			$message = "cleanup killed at $nth";

			$this->assert_cdn_urls_valid( $ids, $message );
			$this->assert_visitors_get_files( $posts, $message );

			$this->run_cleanup();
			$this->assert_cdn_urls_valid( $ids, "$message, at the end" );
			$this->assert_visitors_get_files( $posts, "$message, at the end" );
			$this->assertSame( array(), preg_grep( '/\.png$/', array_keys( $this->uploaded ) ), $message );
			$this->assertSame( array(), $this->get_pending_records(), $message );

			$kills += (int) ! $finished;
			$this->delete_files();
			$wpdb->query( 'ROLLBACK TO SAVEPOINT pnglast' );
			wp_cache_flush();

			if ( $finished ) {
				break;
			}
		}
		$this->assertGreaterThan( 5, $kills );
		$this->assertLessThan( 500, $nth );
	}

	/**
	 * Kill a sync of an image and its translation twice: before every query in turn, and
	 * somewhere in the next run. Set BNOG_ALL_KILLS to try every combination (slow).
	 *
	 * The two may end up with different JPEGs, but each must be complete.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $keep_local_files Whether local files are kept.
	 */
	public function test_killed_twice_with_translation_queued( $keep_local_files ) {
		global $wpdb;

		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => $keep_local_files,
			)
		);
		$kills = 0;

		for ( $first = 1; $first < 1000; $first++ ) {
			$seconds = getenv( 'BNOG_ALL_KILLS' ) ? range( 15, 250 ) : array( 1000, 15 + $first * 7 % 150 );

			foreach ( $seconds as $second ) {
				$wpdb->query( 'SAVEPOINT pnglast' );
				$this->uploaded = array();
				$posts          = $this->create_posts();
				$ids            = array( $this->create_image(), $this->create_image( false ) );
				$this->put_pngs_on_cdn( $ids );
				$this->start_sync( $ids );
				$message  = "killed at $first and $second";
				$finished = $this->run_cron_killed_at( '//', $first );

				if ( ! $finished ) {
					++$kills;
					if ( $keep_local_files ) {
						$this->assert_local_files_exist( $posts, $ids, $message );
					}
					$this->assert_cdn_urls_valid( $ids, $message );
					$this->run_cron_killed_at( '//', $second );
					if ( $keep_local_files ) {
						$this->assert_local_files_exist( $posts, $ids, "$message, after both" );
					}
					$this->assert_cdn_urls_valid( $ids, "$message, after both" );

					for ( $run = 1; $run <= 4; $run++ ) {
						$this->assertTrue( $this->run_cron(), $message );
					}

					foreach ( $ids as $id ) {
						$metadata = wp_get_attachment_metadata( $id );
						$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ), $message );
						$this->assertSame( '', get_post_meta( $id, '_bnog_sync_skipped', true ), $message );
						$this->assertSame( get_post_meta( $id, '_wp_attached_file', true ), $metadata['file'], $message );
						$this->assertArrayHasKey( wp_basename( $metadata['file'] ), $this->uploaded, $message );
						$this->assertArrayHasKey( $metadata['sizes']['thumbnail']['file'], $this->uploaded, $message );
						$this->assertSame( $metadata['sizes']['thumbnail']['file'], $metadata['sizes']['small']['file'], $message );
						$this->assertSame( array(), $this->get_unfinished_records( $id ), $message );
					}
					$this->assert_visitors_get_files( $posts, $message );
					if ( $keep_local_files ) {
						$this->assert_local_files_exist( $posts, $ids, "$message, at the end" );
					}

					$this->run_cleanup();
					$this->assert_cdn_urls_valid( $ids, "$message, after the cleanup" );
					$this->assert_visitors_get_files( $posts, "$message, after the cleanup" );
					$this->assert_only_used_pngs_on_cdn( $ids, $message );
				}

				$this->delete_files();
				$wpdb->query( 'ROLLBACK TO SAVEPOINT pnglast' );
				wp_cache_flush();
			}

			// Past the last query. Earlier, the image processor can catch the error.
			if ( $finished && $first > 100 ) {
				break;
			}
		}
		$this->assertGreaterThan( 100, $kills );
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
	 * @testWith ["/^SELECT post_id, meta_value .*_wp_attached_file. AND meta_value IN/s"]
	 *           ["/^SELECT ID .*post_content LIKE/s"]
	 *           ["/^SELECT meta_id .*meta_value LIKE/s"]
	 *
	 * @param string $pattern Regex for the query that fails.
	 */
	public function test_failed_search_is_repeated( $pattern ) {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		$this->start_sync( array( $ids[0] ) );
		$this->fail_query( $pattern, 1 ); // Not repeated in the same run.

		$this->assertTrue( $this->run_cron() );
		$this->assert_local_files_exist( $posts, $ids );
		$this->assertSame( '', get_post_meta( $ids[0], '_bnog_synced', true ) );
		$this->assertArrayHasKey( 'pnglast-10x10.png', $this->uploaded );
		$this->assertSame( 1, get_option( 'bnog_sync_status' )['errors'] );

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
	 *           ["/^SELECT post_content, SHA2/"]
	 *           ["/^SELECT \\* FROM \\S+postmeta WHERE meta_id/"]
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
		$this->assert_kept( $id, 2 );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * Check that PNGs were kept and uploaded, and that this doesn't hold up the sync.
	 *
	 * @param int $id    Attachment ID.
	 * @param int $count Expected number.
	 */
	private function assert_kept( $id, $count ) {
		$records = wp_list_filter( get_post_meta( $id, '_bnog_converted_png' ), array( 'kept' => true ) );
		$this->assertCount( $count, $records );
		foreach ( $records as $record ) {
			$this->assertTrue( $record['kept'] );
			$this->assertFileExists( $this->dir . '/' . $record['old'] );
			$this->assertArrayHasKey( $record['old'], $this->uploaded );
		}
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
	}

	/**
	 * Must not look like a post without references.
	 */
	public function test_regex_error_counts_as_failed() {
		$id      = self::factory()->post->create( array( 'post_content' => str_repeat( 'foobar ', 20 ) ) );
		$replace = array(
			'search'  => 'foobar',
			'replace' => 'x',
			'pattern' => '#(*NO_JIT)(?:\D+|<\d+>)*[!?]#', // Exceeds the backtrack limit.
		);

		$this->assertNull( $this->invoke_private( bunny_net_offload_gelform()->media_handler, 'update_post_content_references', $id, array( $replace ) ) );
	}

	/**
	 * The raw UPDATE bypasses the options API, which caches autoloaded options all together.
	 */
	public function test_updated_option_is_not_served_from_the_cache() {
		global $wpdb;
		update_option( 'test_html_option', 'old', true );
		$this->assertSame( 'old', get_option( 'test_html_option' ) );

		$result = $this->invoke_private(
			bunny_net_offload_gelform()->media_handler,
			'update_column_references',
			$wpdb->options,
			'option_value',
			'option_name',
			'test_html_option',
			function () {
				return 'new';
			},
			'option'
		);

		$this->assertTrue( $result );
		$this->assertSame( 'new', get_option( 'test_html_option' ) );
	}

	/**
	 * The translation then still uses the PNG.
	 */
	public function test_png_stays_if_a_translation_cannot_be_updated() {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		$this->start_sync( array( $ids[0] ) );
		$this->fail_query( "/^UPDATE \S+postmeta\S* SET .meta_value. = '2026.12.pnglast.jpg' WHERE .post_id. = $ids[1]/" );

		$this->assertTrue( $this->run_cron() );

		$this->assert_local_files_exist( $posts, $ids );
		$this->assert_kept( $ids[0], 2 );
	}

	/**
	 * It has its own main file after editing, so it isn't found by that.
	 */
	public function test_size_used_by_an_edited_translation_stays() {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		copy( $this->dir . '/pnglast.png', $this->dir . '/pnglast-e1.png' );
		update_attached_file( $ids[1], $this->dir . '/pnglast-e1.png' );
		$this->start_sync( array( $ids[0] ) );

		$this->assertTrue( $this->run_cron() );

		$this->assertFileDoesNotExist( $this->dir . '/pnglast.png' );
		$this->assert_local_files_exist( $posts, $ids );
		$this->assert_kept( $ids[0], 1 );
	}

	/**
	 * Arrays and objects aren't rewritten, such as the data of page builders.
	 *
	 * @return array[]
	 */
	public function data_structured_meta() {
		$url = self::URL . 'pnglast.png';
		return array(
			'object'            => array( array( 'node' => (object) array( 'photo_src' => $url ) ), 1 ),
			'JSON in an array'  => array( array( 'data' => wp_json_encode( array( 'src' => $url ) ) ), 1 ),
			'serialized string' => array( serialize( array( $url ) ), 1 ),
			'relative path'     => array( array( '2026/12/pnglast.png' ), 1 ),
			'another file'      => array( array( self::URL . 'my-pnglast.png', 'pnglast.png', '2020/01/pnglast.png' ), 0 ),
		);
	}

	/**
	 * @dataProvider data_structured_meta
	 *
	 * @param mixed $value Meta value.
	 * @param int   $kept  Number of PNGs that must stay.
	 */
	public function test_png_in_structured_meta_stays( $value, $kept ) {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		add_post_meta( $posts[0], '_fl_builder_data', wp_slash( $value ) );
		$this->start_sync( $ids );

		$this->assertTrue( $this->run_cron() );

		$this->assertEquals( $value, get_post_meta( $posts[0], '_fl_builder_data', true ) );
		$this->assertSame( (bool) $kept, file_exists( $this->dir . '/pnglast.png' ) );
		$this->assertFileDoesNotExist( $this->dir . '/pnglast-10x10.png' );
		$this->assertCount( 1, array_unique( array( get_attached_file( $ids[0] ), get_attached_file( $ids[1] ) ) ) );
		$this->assert_kept( $ids[0], $kept );
	}

	/**
	 * References in options and term meta. Arrays, such as widgets and theme mods, keep the PNG.
	 * Transients are deleted, so they regenerate.
	 *
	 * @return array[]
	 */
	public function data_options_and_term_meta() {
		$url = self::URL . 'pnglast.png';
		$new = self::URL . 'pnglast.jpg';
		return array(
			'plain string option'   => array( 'option', "<img src=\"$url\">", "<img src=\"$new\">", 0 ),
			'option with an array'  => array( 'option', array( 'url' => $url ), array( 'url' => $url ), 1 ),
			'theme mod'             => array( 'theme_mod', $url, $url, 1 ),
			'term meta'             => array( 'term_meta', $url, $new, 0 ),
			'term meta with array'  => array( 'term_meta', array( $url ), array( $url ), 1 ),
			'relative path in term' => array( 'term_meta', '2026/12/pnglast.png', '2026/12/pnglast.jpg', 0 ),
			'transient'             => array( 'transient', $url, false, 0 ),
			'plugin option'         => array( 'plugin_option', $url, $url, 0 ),
		);
	}

	/**
	 * Regression (#52): they were neither updated nor kept the PNG.
	 *
	 * @dataProvider data_options_and_term_meta
	 *
	 * @param string $where    Where the reference is stored.
	 * @param mixed  $value    Value stored.
	 * @param mixed  $expected Value after the sync.
	 * @param int    $kept     Number of PNGs that must stay.
	 */
	public function test_references_in_options_and_term_meta( $where, $value, $expected, $kept ) {
		$ids  = array( $this->create_image(), $this->create_image( false ) );
		$term = self::factory()->term->create();
		$get  = array(
			'option'        => function () {
				return get_option( 'test_html_option' );
			},
			'theme_mod'     => function () {
				return get_theme_mod( 'header_image' );
			},
			'term_meta'     => function () use ( $term ) {
				return get_term_meta( $term, 'image', true );
			},
			'transient'     => function () {
				return get_transient( 'bnog_test_html' );
			},
			'plugin_option' => function () {
				return get_option( 'bnog_test_file' );
			},
		);

		if ( 'option' === $where ) {
			update_option( 'test_html_option', $value );
		} elseif ( 'theme_mod' === $where ) {
			set_theme_mod( 'header_image', $value );
		} elseif ( 'term_meta' === $where ) {
			add_term_meta( $term, 'image', wp_slash( $value ) );
		} elseif ( 'transient' === $where ) {
			set_transient( 'bnog_test_html', $value );
		} else {
			update_option( 'bnog_test_file', $value );
		}
		$this->start_sync( $ids );

		$this->assertTrue( $this->run_cron() );

		// Read from the object cache too, which must not keep the old value.
		$this->assertSame( $expected, $get[ $where ]() );
		$this->reset_plugin_caches();
		wp_cache_flush();
		$this->assertSame( $expected, $get[ $where ]() );
		$this->assertSame( (bool) $kept, file_exists( $this->dir . '/pnglast.png' ) );
		$this->assert_kept( $ids[0], $kept );
	}

	/**
	 * A later sync uploads it without searching again, and a kept PNG goes with its attachment.
	 */
	public function test_kept_png_that_fails_to_upload() {
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => false,
			)
		);
		$posts = $this->create_posts();
		$id    = $this->create_image();
		add_post_meta( $posts[0], '_fl_builder_data', array( self::URL . 'pnglast.png' ) );
		$this->fail_uploads_of( '/pnglast\.png/' );
		$this->start_sync( array( $id ) );

		$this->assertTrue( $this->run_cron() );
		$this->assertSame( '', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertFileExists( $this->dir . '/pnglast.jpg' );

		$this->http_response_code = 200;
		$this->fail_query( '/^SELECT ID .*post_content LIKE/s' );
		$this->assertTrue( $this->run_cron() );
		$this->assert_kept( $id, 1 );
		$this->assertSame( array( $this->dir . '/pnglast.png' ), glob( $this->dir . '/pnglast*' ) );

		wp_delete_attachment( $id, true );
		$this->assertSame( array(), glob( $this->dir . '/pnglast*' ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
	}

	/**
	 * The page that needs the PNG can still show the image.
	 *
	 * Regression (#53): after editing, the deleted attachment has another main file than the
	 * translation, which wasn't found then.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $edited Whether the image was edited before it was deleted.
	 */
	public function test_kept_png_passes_to_the_translation( $edited ) {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		add_post_meta( $posts[0], '_fl_builder_data', array( self::URL . 'pnglast.png' ) );
		$this->start_sync( array( $ids[0] ) );
		$this->assertTrue( $this->run_cron() );
		$this->assert_kept( $ids[0], 1 );

		if ( $edited ) {
			copy( $this->dir . '/pnglast.jpg', $this->dir . '/pnglast-e1.jpg' );
			update_attached_file( $ids[0], $this->dir . '/pnglast-e1.jpg' );
			update_post_meta( $ids[0], '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => 'pnglast.jpg' ) ) );
		}

		wp_delete_attachment( $ids[0], true );
		$this->assertFileExists( $this->dir . '/pnglast.png' );
		$this->assertSame( array(), $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertCount( 1, wp_list_filter( get_post_meta( $ids[1], '_bnog_converted_png' ), array( 'old' => 'pnglast.png', 'kept' => true ) ) );

		wp_delete_attachment( $ids[1], true );
		$this->assertFileDoesNotExist( $this->dir . '/pnglast.png' );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
	}

	/**
	 * @testWith [true, "same"]
	 *           [false, "same"]
	 *           [true, "replaced"]
	 *           [true, "used"]
	 *
	 * @param bool   $connected Whether the plugin is still connected.
	 * @param string $png       What became of the PNG.
	 */
	public function test_attachment_deleted_meanwhile( $connected, $png ) {
		list( $id ) = $this->create_interrupted_conversion();
		if ( 'replaced' === $png ) {
			imagepng( imagecreatetruecolor( 30, 30 ), $this->dir . '/pnglast.png' );
		} elseif ( 'used' === $png ) {
			self::factory()->attachment->create_object( '2026/12/pnglast.png', 0, array( 'post_mime_type' => 'image/png' ) );
		}
		if ( ! $connected ) {
			update_option( 'bnog_config', array() );
		}

		wp_delete_attachment( $id, true );

		$this->assertSame( 'same' === $png ? array() : array( $this->dir . '/pnglast.png' ), glob( $this->dir . '/pnglast*' ) );
	}

	/**
	 * A search that always kills PHP must not keep the sizes from being uploaded.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $resize Whether the next sync resizes.
	 */
	public function test_sizes_are_uploaded_before_the_search( $resize ) {
		$this->create_interrupted_conversion();
		$this->assertSame( array(), $this->uploaded );
		$this->start_sync( get_option( BNOG_Media_Handler::QUEUE_OPTION ), $resize );

		$this->assertFalse( $this->run_cron_killed_at( '/^SELECT meta_id .*meta_value LIKE/s' ) );

		$this->assertSame( array( 'pnglast.jpg', 'pnglast-10x10.png' ), array_keys( $this->uploaded ) );
	}

	/**
	 * Otherwise the references would go to the JPEG of the first attempt, which isn't used.
	 */
	public function test_size_killed_twice() {
		$posts = $this->create_posts();
		$id    = $this->create_image();
		$this->start_sync( array( $id ) );
		$kill = function ( $metadata ) {
			if ( '.jpg' === substr( $metadata['sizes']['thumbnail']['file'], -4 ) ) {
				throw new Error( 'killed' );
			}
			return $metadata;
		};
		add_filter( 'wp_update_attachment_metadata', $kill );
		$this->assertFalse( $this->run_cron() );
		remove_filter( 'wp_update_attachment_metadata', $kill );
		$this->assertFalse( $this->run_cron_killed_at( self::CONTENT_UPDATE ) );
		$this->assertSame( 1, $this->count_records() );

		$this->assertTrue( $this->run_cron() );

		$this->assert_converted( array( $id ), $posts );
		$this->assert_visitors_get_files( $posts );
	}

	/**
	 * If no image can be searched, the problem is the site's, so the sync must pause.
	 */
	public function test_search_that_always_fails_pauses_the_sync() {
		$id = $this->create_image();
		$this->start_sync( array( $id ) );
		update_option( 'bnog_sync_status', array_merge( get_option( 'bnog_sync_status' ), array( 'errors' => BNOG_Media_Handler::MAX_ERRORS - 1 ) ) );
		$searches = 0;
		add_filter(
			'query',
			function ( $query ) use ( &$searches ) {
				$searches += preg_match( '/^SELECT ID .*post_content LIKE/s', $query );
				return $query;
			},
			5
		);
		$this->fail_query( '/^SELECT ID .*post_content LIKE/s' );

		$this->assertTrue( $this->run_cron() );

		$this->assertSame( 1, $searches );
		$this->assertNotEmpty( get_option( 'bnog_sync_status' )['paused_reason'] );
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

		$this->assert_kept( $id, 1 );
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
		$this->assert_kept( $id, $renamed ? 0 : 1 );
	}

	/**
	 * After editing and restoring an image, its backup sizes still list the original files.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $killed Whether PHP is killed during the conversion.
	 */
	public function test_png_in_own_backup_sizes_stays( $killed ) {
		$posts = $this->create_posts();
		$id    = $this->create_image();
		update_post_meta(
			$id,
			'_wp_attachment_backup_sizes',
			array(
				'full-orig'      => array( 'file' => 'pnglast.png' ),
				'thumbnail-orig' => array( 'file' => 'pnglast-10x10.png' ),
			)
		);
		$this->start_sync( array( $id ) );
		if ( $killed ) {
			$this->assertFalse( $this->run_cron_killed_at( self::CONTENT_UPDATE, 2 ) );
		}
		$this->assertTrue( $this->run_cron() );

		// The records survive the next sync, which uploads the PNGs again.
		for ( $sync = 1; $sync <= 2; $sync++ ) {
			$this->assert_kept( $id, 2 );
			$this->assertStringNotContainsString( '.png', implode( ' ', $this->get_stored_references( $posts ) ) );
			$this->assert_local_files_exist( $posts, array( $id ) );

			$this->uploaded = array();
			// The queue skips synced attachments, so as if its files had changed.
			delete_post_meta( $id, '_bnog_synced' );
			$this->start_sync( array( $id ), false );
			$this->assertTrue( $this->run_cron() );
		}

		wp_delete_attachment( $id, true );
		$this->assertSame( array(), glob( $this->dir . '/pnglast*' ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast.png' ) );
		$this->assertCount( 1, $this->requested_urls( 'DELETE', '/pnglast-10x10.png' ) );
	}

	/**
	 * The second pass after an interrupted conversion must not start a third.
	 */
	public function test_record_that_cannot_be_deleted_does_not_repeat_the_sync_forever() {
		list( $id ) = $this->create_interrupted_conversion();
		unlink( $this->dir . '/pnglast.png' ); // So the record is dropped.
		$this->fail_query( '/^DELETE /' );
		$uploads                  = 0;
		$this->http_response_code = function ( $url, $args ) use ( &$uploads ) {
			if ( 'PUT' === $args['method'] && '/pnglast.jpg' === substr( $url, -12 ) && ++$uploads > 5 ) {
				throw new Error( 'killed' );
			}
			return 200;
		};

		bunny_net_offload_gelform()->media_handler->sync_attachment( $id, true );

		$this->assertSame( 2, $uploads );
	}

	/**
	 * A translation that counts as synced must be synced again to finish the work it takes over.
	 */
	public function test_unfinished_work_passes_to_the_translation() {
		$posts = $this->create_posts();
		$ids   = array( $this->create_image(), $this->create_image( false ) );
		update_post_meta( $ids[1], '_bnog_synced', true );
		$this->start_sync( array( $ids[0] ) );
		$this->assertFalse( $this->run_cron_killed_at( self::CONTENT_UPDATE, 2 ) );

		// Translation plugins keep the shared files.
		add_filter( 'wp_delete_file', '__return_empty_string' );
		wp_delete_attachment( $ids[0], true );
		remove_filter( 'wp_delete_file', '__return_empty_string' );
		$this->assertSame( '', get_post_meta( $ids[1], '_bnog_synced', true ) );

		$this->start_sync( array( $ids[1] ), false );
		$this->assertTrue( $this->run_cron() );

		$this->assertSame( 0, $this->count_records() );
		$this->assertSame( '1', get_post_meta( $ids[1], '_bnog_synced', true ) );
		$this->assertFileDoesNotExist( $this->dir . '/pnglast.png' );
		$this->assert_local_files_exist( $posts, array( $ids[1] ) );
		$this->assert_visitors_get_files( $posts );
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

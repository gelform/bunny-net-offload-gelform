<?php
/**
 * Tests that reference updates after a PNG-to-JPEG conversion are finished if PHP is killed.
 *
 * Regression: nothing recorded an unfinished update, and the attachment already had its
 * JPEG name, so the remaining references pointed at the deleted PNG for good.
 *
 * A thrown Error stands in for PHP being killed (memory or time limit). Every test also
 * checks that visitors can load every reference, when it is written and after each run.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Resume_References extends BNOG_Unit_Test_Case {

	const URL = 'http://example.org/wp-content/uploads/2026/12/';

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

	/**
	 * URLs that visitors got for a reference although the file isn't there.
	 *
	 * @var string[]
	 */
	private $dead_urls = array();

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );

		add_filter(
			'query',
			function ( $query ) {
				if ( preg_match( '/^UPDATE \S+(posts|postmeta)\S* SET (post_content|.meta_key. = .image.)/', $query ) ) {
					$this->check_references( $query );
				}
				return $query;
			}
		);
	}

	/**
	 * Render the references in a text like a visitor's request, and note those that don't load.
	 *
	 * @param string $text Text.
	 */
	private function check_references( $text ) {
		set_transient( 'bnog_cdn_available', 1 );
		$rewriter = clone bunny_net_offload_gelform()->url_rewriter;
		$rewriter->clear_failed_files_cache();

		preg_match_all( '#' . self::URL . 'resume[\w-]*\.\w+#', $text, $matches );
		foreach ( array_unique( $matches[0] ) as $url ) {
			$rendered = $rewriter->filter_content( $url );
			$loads    = 0 === strpos( $rendered, self::URL )
				? file_exists( $this->dir . '/' . basename( $rendered ) )
				: isset( $this->uploaded[ basename( $rendered ) ] );
			if ( ! $loads ) {
				$this->dead_urls[] = $rendered;
			}
		}
	}

	public function assert_post_conditions() {
		parent::assert_post_conditions();
		$this->assertSame( array(), $this->dead_urls );
	}

	public function intercept_http( $preempt, $args, $url ) {
		$response = parent::intercept_http( $preempt, $args, $url );
		if ( 'PUT' === $args['method'] && 200 === $response['response']['code'] ) {
			$this->uploaded[ basename( $url ) ] = true;
		}
		return $response;
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/resume*' ) );
		parent::tear_down();
	}

	/**
	 * Create a PNG attachment with one size, whose files are on the CDN.
	 *
	 * @param bool $with_files Whether to create the files.
	 * @return int Attachment ID.
	 */
	private function create_png_attachment( $with_files = true ) {
		$this->uploaded += array(
			'resume.png'       => true,
			'resume-10x10.png' => true,
		);

		if ( $with_files ) {
			imagepng( imagecreatetruecolor( 40, 40 ), $this->dir . '/resume.png' );
			imagepng( imagecreatetruecolor( 10, 10 ), $this->dir . '/resume-10x10.png' );
		}

		$id = self::factory()->attachment->create_object( '2026/12/resume.png', 0, array( 'post_mime_type' => 'image/png' ) );
		wp_update_attachment_metadata(
			$id,
			array(
				'file'   => '2026/12/resume.png',
				'width'  => 40,
				'height' => 40,
				'sizes'  => array(
					'thumbnail' => array(
						'file'      => 'resume-10x10.png',
						'width'     => 10,
						'height'    => 10,
						'mime-type' => 'image/png',
					),
				),
			)
		);
		delete_post_meta( $id, BNOG_Media_Handler::WAIT_META );

		return $id;
	}

	/**
	 * Create posts that use both files, in their content and in post meta.
	 *
	 * @param int $count Number of posts.
	 * @return int[] Post IDs.
	 */
	private function create_posts( $count = 3 ) {
		$text = self::URL . 'resume.png ' . self::URL . 'resume-10x10.png';
		$ids  = self::factory()->post->create_many( $count, array( 'post_content' => $text ) );

		foreach ( $ids as $id ) {
			add_post_meta( $id, 'image', $text );
		}

		return $ids;
	}

	/**
	 * Check that every reference in the posts has the given filenames.
	 *
	 * @param int[]  $post_ids Post IDs.
	 * @param string $main     Main file.
	 * @param string $size     Size.
	 */
	private function assert_references( $post_ids, $main, $size ) {
		foreach ( $post_ids as $id ) {
			$this->assertSame( self::URL . $main . ' ' . self::URL . $size, get_post( $id )->post_content );
			$this->assertSame( self::URL . $main . ' ' . self::URL . $size, get_post_meta( $id, 'image', true ) );
		}
	}

	/**
	 * Number of unfinished reference updates.
	 *
	 * @return int
	 */
	private function count_pending() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_bnog_pending_rename'" );
	}

	/**
	 * Start Resize and Compress for some attachments, without running the queue yet.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	private function start_sync( $ids ) {
		update_option( BNOG_Media_Handler::QUEUE_OPTION, $ids );
		update_option(
			'bnog_sync_status',
			array(
				'running'            => true,
				'errors'             => 0,
				'sync_id'            => 'sync',
				'resize_before_sync' => true,
			)
		);
	}

	/**
	 * Run the queue like a cron request, which a simulated kill may end.
	 *
	 * @param float $age How long ago the request started, in seconds.
	 * @return bool Whether the run ended normally.
	 */
	private function run_cron( $age = 0 ) {
		global $wpdb;

		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - $age;
		wp_cache_flush();
		$finished = true;

		try {
			bunny_net_offload_gelform()->media_handler->process_queue();
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
			$finished = false;
		}

		$texts = array_merge(
			$wpdb->get_col( "SELECT DISTINCT post_content FROM {$wpdb->posts} WHERE post_type = 'post'" ),
			$wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'image'" )
		);
		$this->check_references( implode( ' ', $texts ) );

		return $finished;
	}

	/**
	 * Run the queue and die in a filter.
	 *
	 * @param string $hook    Filter.
	 * @param string $pattern Regex for the filtered value, as JSON unless it is a string.
	 * @param int    $nth     Die at this match.
	 */
	private function run_cron_killed_at( $hook, $pattern, $nth = 1 ) {
		$kill = $this->kill_at( $hook, $pattern, $nth );
		$this->assertFalse( $this->run_cron(), 'The run should have been killed.' );
		remove_filter( $hook, $kill, 5 );
	}

	/**
	 * Die in a filter.
	 *
	 * @param string $hook    Filter.
	 * @param string $pattern Regex for the filtered value, as JSON unless it is a string, or the URL of a request.
	 * @param int    $nth     Die at this match, 0 for every match.
	 * @return callable Callback, with priority 5.
	 */
	private function kill_at( $hook, $pattern, $nth = 0 ) {
		$kill = function ( $value, $args = null, $url = null ) use ( $hook, $pattern, $nth, &$count ) {
			$text = 'pre_http_request' === $hook ? $url : $value;
			if ( preg_match( $pattern, is_string( $text ) ? $text : wp_json_encode( $text ) ) && ( ! $nth || ++$count === $nth ) ) {
				throw new Error( 'killed' );
			}
			return $value;
		};
		add_filter( $hook, $kill, 5, 'pre_http_request' === $hook ? 3 : 1 );

		return $kill;
	}

	/**
	 * Make a query fail.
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

	/**
	 * Run the queue until everything is finished.
	 *
	 * @param float $age How long ago each request started, in seconds.
	 * @return int Number of runs.
	 */
	private function finish( $age = 0 ) {
		for ( $run = 0; $run < 100 && ( $this->count_pending() || get_option( 'bnog_sync_status' )['running'] ); $run++ ) {
			$this->assertTrue( $this->run_cron( $age ) );
		}
		$this->assertLessThan( 100, $run );

		return $run;
	}

	/**
	 * Check that attachments and references all use the same uploaded JPEGs.
	 *
	 * @param int[] $attachment_ids Attachments sharing the files.
	 * @param int[] $post_ids       Posts.
	 */
	private function assert_converted( $attachment_ids, $post_ids ) {
		wp_cache_flush();
		$main = wp_basename( get_post_meta( $attachment_ids[0], '_wp_attached_file', true ) );
		$size = wp_get_attachment_metadata( $attachment_ids[0] )['sizes']['thumbnail']['file'];

		$this->assertMatchesRegularExpression( '/^resume(-\d)?\.jpg$/', $main );
		$this->assertMatchesRegularExpression( '/^resume-10x10-\d\.jpg$/', $size );
		$this->assertArrayHasKey( $main, $this->uploaded );
		$this->assertArrayHasKey( $size, $this->uploaded );
		$this->assert_references( $post_ids, $main, $size );

		foreach ( $attachment_ids as $id ) {
			$metadata = wp_get_attachment_metadata( $id );
			$this->assertSame( "2026/12/$main", get_post_meta( $id, '_wp_attached_file', true ) );
			$this->assertSame( "2026/12/$main", $metadata['file'] );
			$this->assertSame( $size, $metadata['sizes']['thumbnail']['file'] );
			$this->assertSame( 'image/jpeg', $metadata['sizes']['thumbnail']['mime-type'] );
			$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
		}
	}

	/**
	 * Make each step of the search cover fewer rows.
	 *
	 * @param int $rows Number of rows.
	 */
	private function limit_steps( $rows ) {
		$full = BNOG_Media_Handler::SEARCH_ROWS;
		add_filter(
			'query',
			function ( $query ) use ( $rows, $full ) {
				return str_replace( array( 'COUNT(*) AS size', "LIMIT $full ) AS step" ), array( "IF( COUNT(*) = $rows, $full, COUNT(*) ) AS size", "LIMIT $rows ) AS step" ), $query );
			}
		);
	}

	public function data_kills() {
		$kills = array(
			'main: before the record'       => array( 'query', '/^INSERT .*_bnog_pending_rename/s', 1 ),
			'main: after the record'        => array( 'query', '/^SELECT post_id, meta_value .*_wp_attached_file/s', 1 ),
			'main: before its new path'     => array( 'update_attached_file', '/resume\.jpg$/', 1 ),
			'main: before its MIME type'    => array( 'query', '/^UPDATE .*post_mime_type/', 1 ),
			'main: before its metadata'     => array( 'wp_update_attachment_metadata', '/resume\.jpg/', 1 ),
			'translation: before new path'  => array( 'update_attached_file', '/resume\.jpg$/', 2 ),
			'translation: before MIME type' => array( 'query', '/^UPDATE .*post_mime_type/', 2 ),
			'translation: before metadata'  => array( 'wp_update_attachment_metadata', '/resume\.jpg/', 2 ),
			'main: before deleting the PNG' => array( 'wp_delete_file', '/resume\.png$/', 1 ),
			'main: PNG just deleted'        => array( 'update_attached_file', '/resume\.jpg$/', 3 ),
			'main: before the upload'       => array( 'pre_http_request', '/resume\.jpg$/', 1 ),
			'size: before its metadata'     => array( 'wp_update_attachment_metadata', '/resume-10x10-1\.jpg/', 1 ),
			'size: before translation'      => array( 'wp_update_attachment_metadata', '/resume-10x10-1\.jpg/', 2 ),
			'size: before deleting the PNG' => array( 'wp_delete_file', '/resume-10x10\.png$/', 1 ),
			'size: PNG just deleted'        => array( 'wp_update_attachment_metadata', '/resume-10x10-1\.jpg/', 3 ),
			'size: before the upload'       => array( 'pre_http_request', '/resume-10x10-1\.jpg$/', 1 ),
			'references: second post'       => array( 'query', '/^UPDATE \S+posts SET post_content/', 2 ),
			'references: post meta'         => array( 'query', '/^SELECT meta_id .*meta_value LIKE/s', 1 ),
			'references: size, second post' => array( 'query', '/^UPDATE \S+posts SET post_content/', 5 ),
		);

		foreach ( $kills as $name => $kill ) {
			yield $name => array_merge( $kill, array( true ) );
			yield "$name, local files off" => array_merge( $kill, array( false ) );
		}
	}

	/**
	 * @dataProvider data_kills
	 */
	public function test_killed_conversion_is_finished( $hook, $pattern, $nth, $keep_local_files ) {
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => $keep_local_files,
			)
		);
		$posts  = $this->create_posts();
		$id     = $this->create_png_attachment();
		$shared = $this->create_png_attachment( false ); // E.g. a translation.
		$this->start_sync( array( $id ) );

		$this->run_cron_killed_at( $hook, $pattern, $nth );
		$this->assertLessThanOrEqual( 2, $this->finish() );

		$this->assert_converted( array( $id, $shared ), $posts );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertSame( '', get_post_meta( $id, '_bnog_sync_skipped', true ) );
	}

	/**
	 * Stop empties the queue, so the attachment isn't synced again by itself.
	 */
	public function test_killed_update_is_finished_after_stop() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->run_cron_killed_at( 'query', '/^UPDATE \S+posts SET post_content/', 5 );
		$this->stop();

		$this->run_cron();

		$this->assertSame( 0, $this->count_pending() );
		$this->assert_converted( array( $id ), $posts );
	}

	/**
	 * Empty the queue, like the Stop button.
	 */
	private function stop() {
		delete_option( BNOG_Media_Handler::QUEUE_OPTION );
		update_option( 'bnog_sync_status', array( 'running' => false ) );
	}

	/**
	 * If the PNG was synced before, the old links still work through the CDN.
	 */
	public function test_references_wait_for_the_upload_after_stop() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->run_cron_killed_at( 'pre_http_request', '/resume\.jpg$/' );
		$this->stop();

		for ( $run = 1; $run <= 5; $run++ ) {
			$this->run_cron();
		}
		$this->assert_references( $posts, 'resume.png', 'resume-10x10.png' );
		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
		$this->assertSame( 1, $this->count_pending() );

		$this->start_sync( array( $id ) );
		$this->finish();
		$this->assert_converted( array( $id ), $posts );
	}

	/**
	 * The old name is right then, e.g. because PHP was killed before the attachment was updated.
	 */
	public function test_attachment_that_still_uses_the_png_is_left_alone() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->run_cron_killed_at( 'update_attached_file', '/resume\.jpg$/' );
		$this->assertSame( 1, $this->count_pending() );
		$this->stop();

		$this->run_cron();

		$this->assertSame( 0, $this->count_pending() );
		$this->assertSame( '2026/12/resume.png', get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( 'image/png', get_post_mime_type( $id ) );
		$this->assert_references( $posts, 'resume.png', 'resume-10x10.png' );
	}

	/**
	 * Fail uploads of some files.
	 *
	 * @param string $pattern Regex for the URL.
	 */
	private function fail_uploads_of( $pattern ) {
		$this->http_response_code = function ( $url, $args ) use ( $pattern ) {
			return 'PUT' === $args['method'] && preg_match( $pattern, $url ) ? 403 : 200;
		};
	}

	/**
	 * Nothing is recorded as failed then, so visitors would get the CDN URL of the JPEG.
	 */
	public function test_references_wait_if_the_main_file_fails() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->fail_uploads_of( '/resume/' );

		for ( $run = 1; $run <= 10; $run++ ) {
			$this->assertTrue( $this->run_cron( HOUR_IN_SECONDS ) );
		}

		$this->assert_references( $posts, 'resume.png', 'resume-10x10.png' );
		$this->assertSame( 1, $this->count_pending() );
		$this->assertCount( BNOG_Media_Handler::MAX_ATTEMPTS, $this->requested_urls( 'PUT' ) );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );

		$this->http_response_code = 200;
		$this->start_sync( array( $id ) );
		$this->finish();
		$this->assert_converted( array( $id ), $posts );
	}

	/**
	 * Visitors get the local copy of a size that failed, also if the PNG was never on the CDN.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $keep_local_files Whether local files are kept.
	 */
	public function test_size_that_fails_until_a_later_sync( $keep_local_files ) {
		$this->configure_plugin(
			array(
				'convert_png_to_jpg' => true,
				'keep_local_files'   => $keep_local_files,
			)
		);
		$posts          = $this->create_posts();
		$id             = $this->create_png_attachment();
		$shared         = $this->create_png_attachment( false );
		$this->uploaded = array();
		$this->start_sync( array( $id ) );
		$this->fail_uploads_of( '/resume-10x10/' );

		for ( $run = 1; $run <= BNOG_Media_Handler::MAX_ATTEMPTS + 2; $run++ ) {
			$this->run_cron();
			$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
			$this->assertSame( 0, $this->count_pending() );
			$this->assertSame( array( '2026/12/resume-10x10-1.jpg' ), get_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META ) );
			$this->assertFileExists( $this->dir . '/resume-10x10-1.jpg' );

			// The PNG didn't load before the first run either.
			if ( 1 === $run ) {
				$this->dead_urls = preg_grep( '/\.png$/', $this->dead_urls, PREG_GREP_INVERT );
			}
		}

		$status = get_option( 'bnog_sync_status' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['gave_up'] );
		$this->assertSame( 1, $status['errors'] ); // The main file was uploaded each time.
		$this->assertCount( BNOG_Media_Handler::MAX_ATTEMPTS, $this->requested_urls( 'PUT', 'resume-10x10' ) );
		$this->assertSame( '', get_post_meta( $id, '_bnog_synced', true ) );

		$this->http_response_code = 200;
		$this->start_sync( array( $id ) );
		$this->finish();

		$this->assert_converted( array( $id, $shared ), $posts );
		$this->assertSame( array(), get_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META ) );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
	}

	/**
	 * The URL rewriter loads a limited number of failed files, and uses the CDN for the others.
	 */
	public function test_references_wait_if_too_many_files_failed() {
		global $wpdb;

		$rows = array_fill( 0, BNOG_URL_Rewriter::MAX_FAILED_FILES, "(1, '" . BNOG_Media_Handler::FAILED_FILE_META . "', UUID())" );
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $rows ) );
		$posts = $this->create_posts();
		$this->start_sync( array( $this->create_png_attachment() ) );
		$this->fail_uploads_of( '/resume-10x10/' );

		for ( $run = 1; $run <= 5; $run++ ) {
			$this->run_cron();
		}
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10.png' );
		$this->assertSame( 1, $this->count_pending() );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = 1 AND meta_key = %s", BNOG_Media_Handler::FAILED_FILE_META ) );
		bunny_net_offload_gelform()->url_rewriter->clear_failed_files_cache(); // A new request.
		$this->run_cron();
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
	}

	public function test_killed_before_a_failed_size_is_recorded() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->fail_uploads_of( '/resume-10x10/' );
		$this->run_cron_killed_at( 'query', '/^INSERT .*_bnog_failed_file/s' );
		$this->stop();

		$this->run_cron();
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10.png' );

		$this->start_sync( array( $id ) );
		$this->run_cron();
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
		$this->assertSame( 0, $this->count_pending() );
	}

	/**
	 * Translation plugins can prevent the deletion of a file, so a PNG that still exists
	 * doesn't prove that the attachment uses it.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $killed Whether PHP is killed, or just runs out of time.
	 */
	public function test_png_that_is_not_deleted( $killed ) {
		$posts = $this->create_posts( 6 );
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		add_filter( 'wp_delete_file', '__return_empty_string' );

		if ( $killed ) {
			$this->run_cron_killed_at( 'query', '/^UPDATE \S+posts SET post_content/', 2 );
		} else {
			$this->limit_steps( 4 );
		}

		$this->finish( $killed ? 0 : HOUR_IN_SECONDS );
		$this->assertFileExists( $this->dir . '/resume.png' );
		$this->assert_converted( array( $id ), $posts );
	}

	/**
	 * It copies the old name, but is no new upload.
	 */
	public function test_translation_added_after_the_kill() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->run_cron_killed_at( 'update_attached_file', '/resume\.jpg$/' );

		$translation = $this->create_png_attachment( false );
		$this->start_sync( array( $id ) );
		$this->finish();

		$this->assert_converted( array( $id, $translation ), $posts );
	}

	/**
	 * A failed query doesn't prove that a newer attachment uses the old name.
	 */
	public function test_failed_check_for_newer_attachments_is_repeated() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->fail_query( '/^SELECT f\.meta_value AS attached_file/', 2 );

		$this->run_cron();
		$this->assertSame( 2, $this->count_pending() );

		$this->finish();
		$this->assert_converted( array( $id ), $posts );
	}

	/**
	 * A post that can't be saved must be tried again, but not keep the others from being updated.
	 *
	 * @testWith ["/^UPDATE \\S+posts SET post_content/"]
	 *           ["/^UPDATE \\S+postmeta\\S* SET .meta_key. = .image./"]
	 *
	 * @param string $pattern Regex for the queries that fail.
	 */
	public function test_failed_write_is_repeated( $pattern ) {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->fail_query( $pattern, 2 );

		$this->finish();
		$this->assert_converted( array( $id ), $posts );
	}

	public function test_post_that_can_never_be_saved() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->fail_query( "/^UPDATE \S+posts SET post_content .* WHERE ID = {$posts[0]} /s" );

		$this->finish();
		$this->assert_converted( array( $id ), array_slice( $posts, 1 ) );
		$this->assertStringContainsString( 'resume.png', get_post( $posts[0] )->post_content );
	}

	public function test_damaged_record_is_dropped() {
		$id = $this->create_png_attachment();
		add_post_meta( $id, BNOG_Media_Handler::RENAME_META, 'damaged' );
		add_post_meta( $id, BNOG_Media_Handler::RENAME_META, array( 'old_name' => 'resume.png' ) );

		$this->assertTrue( $this->run_cron() );
		$this->assertSame( 0, $this->count_pending() );
	}

	/**
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $local Whether the new upload's files are on this server, or only on the CDN.
	 */
	public function test_references_to_a_new_file_with_the_old_name_are_kept( $local ) {
		$this->create_posts();
		$id = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->run_cron_killed_at( 'query', '/^SELECT ID .*post_content LIKE/s', 2 ); // The size.

		$new   = $this->create_png_attachment( $local );
		$posts = $this->create_posts();
		$this->stop();
		$this->run_cron();

		$this->assert_references( $posts, 'resume.png', 'resume-10x10.png' );
		$this->assertSame( '2026/12/resume.png', get_post_meta( $new, '_wp_attached_file', true ) );
		$this->assertSame( 'resume-10x10.png', wp_get_attachment_metadata( $new )['sizes']['thumbnail']['file'] );
		$this->assertSame( 0, $this->count_pending() );
	}

	/**
	 * The remaining references would show the new image.
	 */
	public function test_old_name_is_reserved_until_the_update_is_finished() {
		$this->create_posts();
		$this->start_sync( array( $this->create_png_attachment() ) );
		// At the size: until it is converted, the attachment itself reserves the name.
		$this->run_cron_killed_at( 'query', '/^UPDATE \S+posts SET post_content/', 4 );

		$this->assertSame( 'resume-1.png', wp_unique_filename( $this->dir, 'resume.png' ) );

		$this->run_cron();
		$this->run_cron();
		$this->assertSame( 'resume.png', wp_unique_filename( $this->dir, 'resume.png' ) );
	}

	/**
	 * A slow search must not get the sync killed. Every run goes on where the last one stopped.
	 */
	public function test_search_that_takes_several_runs() {
		$posts = $this->create_posts( 6 );
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->limit_steps( 4 );

		$searches = array();
		add_filter(
			'query',
			function ( $query ) use ( &$searches ) {
				if ( preg_match( '/^SELECT (ID|meta_id) .* > (\d+) AND .* LIKE .*(resume\S*?png)/sU', $query, $matches ) ) {
					$searches[] = "$matches[1] $matches[2] $matches[3]";
				}
				return $query;
			}
		);

		// The time is always up after one step.
		$this->run_cron( HOUR_IN_SECONDS );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
		$this->assertSame( 2, $this->count_pending() );
		$this->assertCount( 1, $searches );

		$this->assertGreaterThan( BNOG_Media_Handler::MAX_ATTEMPTS * 2, $this->finish( HOUR_IN_SECONDS ) );
		$this->assert_converted( array( $id ), $posts );
		$this->assertSame( array_unique( $searches ), $searches );
	}

	/**
	 * That replaces the CDN URLs, which tell that the JPEGs were uploaded.
	 */
	public function test_image_edited_during_the_search() {
		$posts = $this->create_posts( 6 );
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->limit_steps( 4 );
		$this->run_cron( HOUR_IN_SECONDS );
		$this->run_cron( HOUR_IN_SECONDS );
		$this->assertGreaterThan( 0, $this->count_pending() );

		update_post_meta( $id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/resume-e1765300000123.jpg' );

		for ( $run = 1; $run <= 50; $run++ ) {
			$this->run_cron( HOUR_IN_SECONDS );
		}
		$this->assertSame( 0, $this->count_pending() );
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
	}

	/**
	 * More matches than one step updates.
	 */
	public function test_many_matches_in_one_step() {
		$posts = $this->create_posts( BNOG_Media_Handler::SEARCH_MATCHES + 5 );
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );

		$this->run_cron();

		$this->assertSame( 0, $this->count_pending() );
		$this->assert_converted( array( $id ), $posts );
	}

	/**
	 * @testWith ["/^UPDATE \\S+posts SET post_content/"]
	 *           ["/^SELECT meta_id .*meta_value LIKE/s"]
	 *           ["/^SELECT f\\.meta_value AS attached_file/"]
	 *
	 * @param string $pattern Regex for the query that kills PHP.
	 */
	public function test_update_that_always_kills_php_is_given_up_on( $pattern ) {
		$this->create_posts();
		$id = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->kill_at( 'query', $pattern );

		// Two files.
		for ( $run = 0; $run < BNOG_Media_Handler::MAX_ATTEMPTS * 2; $run++ ) {
			self::factory()->post->create(); // New posts are searched too, but don't count as progress.
			$this->assertFalse( $this->run_cron() );
		}

		$this->assertTrue( $this->run_cron() );
		$this->assertSame( 0, $this->count_pending() );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	/**
	 * Finishing a few references takes milliseconds, so the sync needn't wait a minute.
	 */
	public function test_queue_goes_on_in_the_same_run() {
		$this->create_posts();
		$this->start_sync( array( $this->create_png_attachment() ) );
		$this->run_cron_killed_at( 'query', '/^UPDATE \S+posts SET post_content/' );

		$this->run_cron();
		$this->assertSame( 0, $this->count_pending() );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
	}

	/**
	 * A failed query returns no rows, like one without matches.
	 *
	 * @testWith ["/^SELECT COUNT.*AS step$/s"]
	 *           ["/^SELECT ID .*post_content LIKE/s"]
	 *
	 * @param string $pattern Regex for the query that fails.
	 */
	public function test_failed_search_is_repeated( $pattern ) {
		global $wpdb;

		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );
		$this->fail_query( $pattern, 2 );

		$this->run_cron();
		$this->assertSame( 2, $this->count_pending() );

		$this->finish();
		$this->assert_converted( array( $id ), $posts );
	}
}

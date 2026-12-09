<?php
/**
 * Tests that reference updates after a PNG-to-JPEG conversion are finished if PHP is killed.
 *
 * Regression: nothing recorded an unfinished update, and the attachment already had its
 * JPEG name, so the remaining references pointed at the deleted PNG for good.
 *
 * A thrown Error stands in for PHP being killed (memory or time limit).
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

	public function set_up() {
		parent::set_up();
		$this->configure_plugin( array( 'convert_png_to_jpg' => true ) );

		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/resume*' ) );
		parent::tear_down();
	}

	/**
	 * Create a PNG attachment with one size.
	 *
	 * @param bool $with_files Whether to create the files.
	 * @return int Attachment ID.
	 */
	private function create_png_attachment( $with_files = true ) {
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
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - $age;
		wp_cache_flush();

		try {
			bunny_net_offload_gelform()->media_handler->process_queue();
		} catch ( Error $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
			return false;
		}

		return true;
	}

	/**
	 * Run the queue and die in a filter.
	 *
	 * @param string $hook    Filter.
	 * @param string $pattern Regex for the filtered value, as JSON unless it is a string.
	 * @param int    $nth     Die at this match.
	 */
	private function run_cron_killed_at( $hook, $pattern, $nth = 1 ) {
		$kill = function ( $value ) use ( $pattern, &$nth ) {
			if ( preg_match( $pattern, is_string( $value ) ? $value : wp_json_encode( $value ) ) && 0 === --$nth ) {
				throw new Error( 'killed' );
			}
			return $value;
		};

		add_filter( $hook, $kill );
		$this->assertFalse( $this->run_cron(), 'The run should have been killed.' );
		remove_filter( $hook, $kill );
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
		return array(
			'main file, second post'   => array( 'query', '/^UPDATE \S+posts SET post_content/', 2 ),
			'main file, post meta'     => array( 'query', '/^SELECT meta_id .*meta_value LIKE/s', 1 ),
			'size, second post'        => array( 'query', '/^UPDATE \S+posts SET post_content/', 5 ),
			'main PNG just deleted'    => array( 'update_attached_file', '/resume\.jpg$/', 1 ),
			'size PNG just deleted'    => array( 'wp_update_attachment_metadata', '/resume-10x10-1\.jpg/', 1 ),
			'before attachment update' => array( 'query', '/^SELECT post_id, meta_value .*_wp_attached_file/s', 1 ),
		);
	}

	/**
	 * @dataProvider data_kills
	 */
	public function test_killed_update_is_finished( $hook, $pattern, $nth ) {
		$posts  = $this->create_posts();
		$id     = $this->create_png_attachment();
		$shared = $this->create_png_attachment( false ); // E.g. a translation.
		$this->start_sync( array( $id ) );

		$this->run_cron_killed_at( $hook, $pattern, $nth );
		$this->assertSame( 1, $this->count_pending() );

		// The first run finishes the references, the second one the sync.
		$this->assertTrue( $this->run_cron() );
		$this->assertSame( 0, $this->count_pending() );
		$this->assertTrue( $this->run_cron() );

		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
		$this->assertSame( 0, $this->count_pending() );
		$this->assertFalse( get_option( 'bnog_sync_status' )['running'] );
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
		$this->assertSame( '', get_post_meta( $id, '_bnog_sync_skipped', true ) );

		foreach ( array( $id, $shared ) as $attachment_id ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			$this->assertSame( '2026/12/resume.jpg', get_post_meta( $attachment_id, '_wp_attached_file', true ) );
			$this->assertSame( '2026/12/resume.jpg', $metadata['file'] );
			$this->assertSame( 'resume-10x10-1.jpg', $metadata['sizes']['thumbnail']['file'] );
			$this->assertSame( 'image/jpeg', get_post_mime_type( $attachment_id ) );
		}
	}

	/**
	 * Stop empties the queue, so the attachment isn't synced again by itself.
	 */
	public function test_killed_update_is_finished_after_stop() {
		$posts = $this->create_posts();
		$this->start_sync( array( $this->create_png_attachment() ) );
		$this->run_cron_killed_at( 'query', '/^UPDATE \S+posts SET post_content/', 5 );

		delete_option( BNOG_Media_Handler::QUEUE_OPTION );
		update_option( 'bnog_sync_status', array( 'running' => false ) );
		$this->run_cron();

		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
		$this->assertSame( 0, $this->count_pending() );
	}

	/**
	 * The attachment still uses the PNG, and the next attempt converts it to another name.
	 */
	public function test_killed_before_the_png_is_deleted() {
		$posts = $this->create_posts();
		$id    = $this->create_png_attachment();
		$this->start_sync( array( $id ) );

		$this->run_cron_killed_at( 'wp_delete_file', '/resume\.png$/' );
		$this->assertSame( 1, $this->count_pending() );

		$this->run_cron();
		$this->assert_references( $posts, 'resume.png', 'resume-10x10.png' );
		$this->assertSame( '2026/12/resume.png', get_post_meta( $id, '_wp_attached_file', true ) );

		$this->run_cron();
		$this->assertSame( '2026/12/resume-1.jpg', get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assert_references( $posts, 'resume-1.jpg', 'resume-10x10-1.jpg' );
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
		delete_option( BNOG_Media_Handler::QUEUE_OPTION );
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
		$this->assertCount( 2, $searches );

		for ( $run = 1; $this->count_pending() && $run <= 100; $run++ ) {
			$this->assertTrue( $this->run_cron( HOUR_IN_SECONDS ) );
		}

		$this->assertSame( 0, $this->count_pending() );
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
		$this->assertGreaterThan( BNOG_Media_Handler::MAX_ATTEMPTS * 2, $run );
		$this->assertSame( array_unique( $searches ), $searches );
	}

	/**
	 * More matches than one step updates.
	 */
	public function test_many_matches_in_one_step() {
		$posts = $this->create_posts( BNOG_Media_Handler::SEARCH_MATCHES + 5 );
		$this->start_sync( array( $this->create_png_attachment() ) );

		$this->run_cron();

		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
		$this->assertSame( 0, $this->count_pending() );
	}

	/**
	 * @testWith ["/^UPDATE \\S+posts SET post_content/"]
	 *           ["/^SELECT meta_id .*meta_value LIKE/s"]
	 *
	 * @param string $pattern Regex for the query that kills PHP.
	 */
	public function test_update_that_always_kills_php_is_given_up_on( $pattern ) {
		$this->create_posts();
		$id = $this->create_png_attachment();
		$this->start_sync( array( $id ) );

		$kill = function ( $query ) use ( $pattern ) {
			if ( preg_match( $pattern, $query ) ) {
				throw new Error( 'killed' );
			}
			return $query;
		};
		add_filter( 'query', $kill );

		for ( $run = 0; $run <= BNOG_Media_Handler::MAX_ATTEMPTS; $run++ ) {
			self::factory()->post->create(); // New posts are searched too, but don't count as progress.
			$this->assertFalse( $this->run_cron() );
			$this->assertSame( 1, $this->count_pending() );
		}

		$this->assertTrue( $this->run_cron() );
		$this->assertSame( 0, $this->count_pending() );
		remove_filter( 'query', $kill );

		// The queue goes on.
		$this->run_cron();
		$this->assertSame( '1', get_post_meta( $id, '_bnog_synced', true ) );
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
		$this->start_sync( array( $this->create_png_attachment() ) );

		$fail = function ( $query ) use ( $pattern ) {
			return preg_match( $pattern, $query ) ? 'SELECT broken' : $query;
		};
		add_filter( 'query', $fail );
		$suppressed = $wpdb->suppress_errors();
		$this->run_cron();
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail );
		$this->assertSame( 2, $this->count_pending() );

		$this->run_cron();
		$this->assertSame( 0, $this->count_pending() );
		$this->assert_references( $posts, 'resume.jpg', 'resume-10x10-1.jpg' );
	}
}

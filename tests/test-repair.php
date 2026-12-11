<?php
/**
 * Tests for Check Files, which repairs what earlier versions left behind (#55).
 *
 * Earlier versions could mark an image synced while a size never reached the CDN, delete
 * local copies of files that were never uploaded, leave records and links pointing at a
 * PNG that a killed conversion had deleted, and record image/jpeg for images the site
 * maps to another format. The check must find these and repair what it can, without
 * ever deleting anything.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Repair extends BNOG_Unit_Test_Case {

	const URL = 'http://example.org/wp-content/uploads/2026/12/';

	/**
	 * Uploads subfolder holding the test files.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Filenames the fake CDN doesn't have, as keys.
	 *
	 * @var array
	 */
	private $not_on_cdn = array();

	/**
	 * Whether the fake CDN fails every request.
	 *
	 * @var bool
	 */
	private $cdn_down = false;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
		$this->dir = wp_upload_dir()['basedir'] . '/2026/12';
		wp_mkdir_p( $this->dir );

		$this->not_on_cdn         = array();
		$this->cdn_down           = false;
		$this->http_response_code = function ( $url, $args ) {
			if ( $this->cdn_down ) {
				return 503;
			}
			return 'HEAD' === $args['method'] && isset( $this->not_on_cdn[ basename( $url ) ] ) ? 404 : 200;
		};
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->dir . '/repair*' ) );
		delete_option( BNOG_Repair::STATUS_OPTION );
		wp_clear_scheduled_hook( BNOG_Repair::CRON_HOOK );
		parent::tear_down();
	}

	/**
	 * Create a synced image attachment with one size.
	 *
	 * @param array $args {
	 *     @type string $name     Main filename.
	 *     @type string $size     Filename of the size.
	 *     @type string $mime     Recorded MIME type of the attachment.
	 *     @type string $size_mime Recorded MIME type of the size.
	 *     @type string $guid     Filename it was uploaded as.
	 *     @type string[] $local  Files to create.
	 * }
	 * @return int Attachment ID.
	 */
	private function create_image( $args = array() ) {
		$args = array_merge(
			array(
				'name'      => 'repair.jpg',
				'size'      => 'repair-10x10.jpg',
				'mime'      => 'image/jpeg',
				'size_mime' => 'image/jpeg',
				'guid'      => null,
				'local'     => null,
			),
			$args
		);

		foreach ( null === $args['local'] ? array( $args['name'], $args['size'] ) : $args['local'] as $file ) {
			$this->create_file( $file );
		}

		$id = self::factory()->attachment->create_object(
			'2026/12/' . $args['name'],
			0,
			array(
				'post_mime_type' => $args['mime'],
				'guid'           => self::URL . ( $args['guid'] ? $args['guid'] : $args['name'] ),
			)
		);

		wp_update_attachment_metadata(
			$id,
			array(
				'file'   => '2026/12/' . $args['name'],
				'width'  => 40,
				'height' => 40,
				'sizes'  => array(
					'thumbnail' => array(
						'file'      => $args['size'],
						'width'     => 10,
						'height'    => 10,
						'mime-type' => $args['size_mime'],
					),
				),
			)
		);
		delete_post_meta( $id, BNOG_Media_Handler::WAIT_META );
		update_post_meta( $id, '_bnog_synced', true );
		update_post_meta( $id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/' . $args['name'] );

		return $id;
	}

	/**
	 * Create an image file of the type its extension says.
	 *
	 * @param string $name Filename in the test folder.
	 */
	private function create_file( $name ) {
		$save  = array(
			'png'  => 'imagepng',
			'jpg'  => 'imagejpeg',
			'webp' => 'imagewebp',
		);
		$image = imagecreatetruecolor( 10, 10 );
		$save[ pathinfo( $name, PATHINFO_EXTENSION ) ]( $image, "$this->dir/$name" );
	}

	private function check( $id ) {
		wp_cache_flush();
		return bunny_net_offload_gelform()->repair->check_attachment( $id );
	}

	private function reasons( $result ) {
		return array_column( $result['problems'], 'reason', 'file' );
	}

	private function is_synced( $id ) {
		wp_cache_delete( $id, 'post_meta' );
		return (bool) get_post_meta( $id, '_bnog_synced', true );
	}

	/**
	 * Run the queue like a cron request.
	 */
	private function run_cron() {
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		wp_cache_flush();
		bunny_net_offload_gelform()->repair->process_queue();
		wp_cache_flush();
	}

	/**
	 * Start a check of every synced attachment, as the Check Files button does.
	 *
	 * @param array $status Status values to add.
	 */
	private function start_check( $status = array() ) {
		update_option(
			BNOG_Repair::STATUS_OPTION,
			array_merge(
				array(
					'running'  => true,
					'check_id' => wp_generate_uuid4(),
					'total'    => 0,
					'last_id'  => 0,
				),
				$status
			)
		);
	}

	/**
	 * A size that failed to upload under v1.0.25 and earlier, while the image was marked synced.
	 */
	public function test_size_only_on_this_server_is_queued_for_upload() {
		$id = $this->create_image();
		$this->not_on_cdn['repair-10x10.jpg'] = true;

		$result = $this->check( $id );

		$this->assertTrue( $result['requeued'] );
		$this->assertSame( array(), $result['problems'] );
		$this->assertFalse( $this->is_synced( $id ), 'The next sync must upload it.' );
		$this->assertSame( array( '2026/12/repair-10x10.jpg' ), get_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META ), 'Visitors get the local copy until then.' );

		// The CDN was only asked, and nothing was deleted.
		$this->assertSame( array(), $this->requested_urls( 'DELETE' ) );
		$this->assertSame( array(), $this->requested_urls( 'PUT' ) );
		$this->assertFileExists( "$this->dir/repair-10x10.jpg" );
		$this->assertFileExists( "$this->dir/repair.jpg" );

		// The next sync uploads it, and the attachment counts as synced again.
		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $id ) );
		$this->assertContains( 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/repair-10x10.jpg', $this->requested_urls( 'PUT' ) );
		$this->assertTrue( $this->is_synced( $id ) );
		$this->assertSame( array(), get_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META ) );
	}

	public function test_files_on_the_cdn_are_left_alone() {
		$id = $this->create_image();

		$result = $this->check( $id );

		$this->assertSame( $this->new_result(), $result );
		$this->assertTrue( $this->is_synced( $id ) );
		$this->assertCount( 2, $this->requested_urls( 'HEAD' ) );
	}

	/**
	 * Stranded with local files off: deleted here, never uploaded.
	 */
	public function test_file_missing_everywhere_is_reported() {
		bunny_net_offload_gelform()->update_config( array( 'keep_local_files' => false ) );
		$id = $this->create_image( array( 'local' => array() ) );
		$this->not_on_cdn['repair-10x10.jpg'] = true;

		$result = $this->check( $id );

		$this->assertSame( array( 'repair-10x10.jpg' => 'missing' ), $this->reasons( $result ) );
		$this->assertFalse( $result['requeued'] );
		$this->assertTrue( $this->is_synced( $id ), 'A sync could do nothing about it.' );
	}

	public function test_missing_size_of_a_local_image_can_be_regenerated() {
		$id = $this->create_image( array( 'local' => array( 'repair.jpg' ) ) );
		$this->not_on_cdn['repair-10x10.jpg'] = true;

		$this->assertSame( array( 'repair-10x10.jpg' => 'missing_size' ), $this->reasons( $this->check( $id ) ) );
	}

	public function test_size_without_its_main_file_is_reported() {
		$id = $this->create_image( array( 'local' => array( 'repair-10x10.jpg' ) ) );
		delete_post_meta( $id, '_bnog_cdn_url' );
		$this->not_on_cdn['repair.jpg']       = true;
		$this->not_on_cdn['repair-10x10.jpg'] = true;

		$result = $this->check( $id );

		$this->assertSame(
			array(
				'repair.jpg'       => 'missing',
				'repair-10x10.jpg' => 'not_uploadable',
			),
			$this->reasons( $result )
		);
		$this->assertTrue( $this->is_synced( $id ) );
	}

	/**
	 * A timeout or server error says nothing about the file.
	 */
	public function test_unreachable_cdn_repairs_and_reports_nothing_as_missing() {
		$id             = $this->create_image();
		$this->cdn_down = true;

		$result = $this->check( $id );

		$this->assertTrue( $result['unchecked'] );
		$this->assertSame( array( '' => 'unchecked' ), $this->reasons( $result ) );
		$this->assertFalse( $result['requeued'] );
		$this->assertTrue( $this->is_synced( $id ) );
	}

	public function test_check_pauses_when_the_cdn_cant_be_reached() {
		$ids = array();
		for ( $i = 0; $i < BNOG_Repair::MAX_UNCHECKED_IN_ROW + 2; $i++ ) {
			$ids[] = $this->create_image();
		}
		$this->cdn_down = true;
		$this->start_check();

		$this->run_cron();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertFalse( $status['running'] );
		$this->assertNotEmpty( $status['paused_reason'] );
		$this->assertSame( BNOG_Repair::MAX_UNCHECKED_IN_ROW, $status['processed'] );
		$this->assertSame( $ids[ BNOG_Repair::MAX_UNCHECKED_IN_ROW - 1 ], $status['last_id'], 'The rest can be checked later.' );
		$this->assertCount( BNOG_Repair::MAX_UNCHECKED_IN_ROW, $this->requested_urls( 'HEAD' ), 'One request per image: the others would wait for the same timeout.' );
	}

	public function test_queue_runs_to_the_end_and_counts_results() {
		$ok      = $this->create_image();
		$missing = $this->create_image( array( 'name' => 'repair-b.jpg', 'size' => 'repair-b-10x10.jpg' ) );
		$this->not_on_cdn['repair-b-10x10.jpg'] = true;
		$this->start_check();

		$this->run_cron();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertFalse( $status['running'] );
		$this->assertNotEmpty( $status['finished'] );
		$this->assertSame( 2, $status['processed'] );
		$this->assertSame( 1, $status['requeued'] );
		$this->assertSame( $missing, $status['last_id'] );
		$this->assertArrayNotHasKey( 'problem_count', $status );
		$this->assertFalse( wp_next_scheduled( BNOG_Repair::CRON_HOOK ) );
	}

	public function test_stopped_check_does_nothing() {
		$this->create_image();
		$this->start_check( array( 'running' => false ) );

		$this->run_cron();

		$this->assertSame( array(), $this->http_requests );
		$this->assertSame( 0, get_option( BNOG_Repair::STATUS_OPTION )['last_id'] );
	}

	public function test_item_a_killed_run_was_checking_is_reported() {
		$killed = $this->create_image();
		$next   = $this->create_image( array( 'name' => 'repair-b.jpg', 'size' => 'repair-b-10x10.jpg' ) );
		$this->start_check( array( 'current' => $killed ) );

		$this->run_cron();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertSame( 2, $status['processed'] );
		$this->assertSame( $next, $status['last_id'] );
		$this->assertCount( 2, $this->requested_urls( 'HEAD' ), 'The killed one is not checked again.' );
		$this->assertSame(
			array(
				array(
					'id'     => $killed,
					'file'   => '',
					'reason' => 'interrupted',
				),
			),
			$status['problems']
		);
	}

	/**
	 * Before v1.0.27 a conversion on a site that maps JPEG to WebP recorded image/jpeg.
	 */
	public function test_mime_type_recorded_for_a_mapped_conversion_is_corrected() {
		$id = $this->create_image(
			array(
				'name' => 'repair.webp',
				'size' => 'repair-10x10.webp',
				'guid' => 'repair.png',
			)
		);

		$result = $this->check( $id );

		$this->assertTrue( $result['mime_fixed'] );
		$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
		$this->assertSame( 'image/webp', wp_get_attachment_metadata( $id, true )['sizes']['thumbnail']['mime-type'] );
		$this->assertTrue( $this->is_synced( $id ) );
	}

	/**
	 * WordPress keeps the uploaded type when it maps a JPEG to WebP itself.
	 */
	public function test_mime_type_wordpress_kept_is_left_alone() {
		$id = $this->create_image(
			array(
				'name'      => 'repair.webp',
				'size'      => 'repair-10x10.webp',
				'size_mime' => 'image/webp',
				'guid'      => 'repair.jpg',
			)
		);

		$result = $this->check( $id );

		$this->assertFalse( $result['mime_fixed'] );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
	}

	/**
	 * PHP was killed after a conversion deleted the PNG, before the attachment got the JPEG.
	 */
	public function test_record_naming_a_deleted_png_now_uses_its_jpeg() {
		$id   = $this->create_image(
			array(
				'name'      => 'repair.png',
				'size'      => 'repair-10x10.png',
				'mime'      => 'image/png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair.jpg', 'repair-10x10.png' ),
			)
		);
		$post = self::factory()->post->create( array( 'post_content' => '<img src="' . self::URL . 'repair.png">' ) );
		$this->not_on_cdn['repair.png'] = true;
		$this->not_on_cdn['repair.jpg'] = true;

		$result = $this->check( $id );

		$this->assertTrue( $result['records_fixed'] );
		$this->assertSame( array(), $result['problems'] );
		$this->assertSame( "$this->dir/repair.jpg", get_attached_file( $id ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
		$this->assertSame( '2026/12/repair.jpg', wp_get_attachment_metadata( $id, true )['file'] );
		$this->assertSame( 'repair-10x10.png', wp_get_attachment_metadata( $id, true )['sizes']['thumbnail']['file'], 'The size still exists.' );
		$this->assertSame( '<img src="' . self::URL . 'repair.jpg">', get_post( $post )->post_content );
		$this->assertSame( '', get_post_meta( $id, '_bnog_cdn_url', true ), 'It named the PNG.' );
		$this->assertSame( self::URL . 'repair.jpg', wp_get_attachment_url( $id ), 'The JPEG is served from here until it is uploaded.' );

		// The JPEG was never uploaded.
		$this->assertTrue( $result['requeued'] );
		$this->assertFalse( $this->is_synced( $id ) );
	}

	public function test_size_record_naming_a_deleted_png_now_uses_its_jpeg() {
		$id = $this->create_image(
			array(
				'size'      => 'repair-10x10.png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair.jpg', 'repair-10x10.jpg' ),
			)
		);
		$this->not_on_cdn['repair-10x10.png'] = true;

		$result = $this->check( $id );

		$this->assertTrue( $result['records_fixed'] );
		$size = wp_get_attachment_metadata( $id, true )['sizes']['thumbnail'];
		$this->assertSame( 'repair-10x10.jpg', $size['file'] );
		$this->assertSame( 'image/jpeg', $size['mime-type'] );
	}

	/**
	 * With local files off, the PNG may still be on the CDN: then the record works.
	 */
	public function test_record_of_a_png_on_the_cdn_is_left_alone() {
		$id = $this->create_image(
			array(
				'name'      => 'repair.png',
				'size'      => 'repair-10x10.png',
				'mime'      => 'image/png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair.jpg' ),
			)
		);

		$result = $this->check( $id );

		$this->assertFalse( $result['records_fixed'] );
		$this->assertSame( "$this->dir/repair.png", get_attached_file( $id ) );
		$this->assertFileExists( "$this->dir/repair.jpg" );
	}

	public function test_record_is_not_pointed_at_another_attachments_jpeg() {
		$id    = $this->create_image(
			array(
				'name'      => 'repair.png',
				'size'      => 'repair-10x10.png',
				'mime'      => 'image/png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair-10x10.png' ),
			)
		);
		$other = $this->create_image( array( 'size' => 'repair-other-10x10.jpg' ) );
		$this->not_on_cdn['repair.png'] = true;

		$result = $this->check( $id );

		$this->assertFalse( $result['records_fixed'] );
		$this->assertSame( "$this->dir/repair.png", get_attached_file( $id ) );
		$this->assertSame( array( 'repair.png' => 'missing' ), $this->reasons( $result ) );
		$this->assertSame( "$this->dir/repair.jpg", get_attached_file( $other ) );
	}

	/**
	 * PHP was killed after the attachment got the JPEG, before links to the PNG were updated.
	 */
	public function test_links_to_a_deleted_png_point_at_its_jpeg() {
		$id      = $this->create_image( array( 'guid' => 'repair.png' ) );
		$content = '<img class="wp-image-%1$d" src="' . self::URL . 'repair.png"><img class="wp-image-%1$d" src="' . self::URL . 'repair-10x10.png">';
		$post    = self::factory()->post->create( array( 'post_content' => sprintf( $content, $id ) ) );
		$this->not_on_cdn['repair.png']       = true;
		$this->not_on_cdn['repair-10x10.png'] = true;

		$result = $this->check( $id );

		$this->assertTrue( $result['references_fixed'] );
		$this->assertSame( array(), $result['problems'] );
		$this->assertSame( sprintf( str_replace( '.png', '.jpg', $content ), $id ), get_post( $post )->post_content );
		$this->assertTrue( $this->is_synced( $id ), 'Its files are all on the CDN.' );
	}

	/**
	 * After the conversion the name was free: a later, deleted photo.png may have its own links.
	 */
	public function test_links_that_cant_be_tied_to_the_image_are_reported() {
		$id       = $this->create_image( array( 'guid' => 'repair.png' ) );
		$other    = self::factory()->post->create( array( 'post_content' => '<img class="wp-image-999999" src="' . self::URL . 'repair.png">' ) );
		$in_meta  = self::factory()->post->create( array( 'post_content' => sprintf( '<img class="wp-image-%d" src="%srepair-10x10.png">', $id, self::URL ) ) );
		add_post_meta( $in_meta, 'image', self::URL . 'repair-10x10.png' );
		$this->not_on_cdn['repair.png']       = true;
		$this->not_on_cdn['repair-10x10.png'] = true;

		$result = $this->check( $id );

		$this->assertFalse( $result['references_fixed'] );
		$this->assertSame(
			array(
				'repair.png'       => 'references_unclear',
				'repair-10x10.png' => 'references_unclear',
			),
			$this->reasons( $result )
		);
		$this->assertStringContainsString( 'repair.png', get_post( $other )->post_content );
		$this->assertStringContainsString( 'repair-10x10.png', get_post( $in_meta )->post_content );
		$this->assertSame( self::URL . 'repair-10x10.png', get_post_meta( $in_meta, 'image', true ) );
	}

	/**
	 * Posts that use the JPEG and some other PNG are no reason to search or ask the CDN.
	 */
	public function test_other_pngs_beside_the_jpeg_are_no_reason_to_search() {
		$id = $this->create_image( array( 'guid' => 'repair.png' ) );
		self::factory()->post->create( array( 'post_content' => self::URL . 'repair.jpg ' . self::URL . 'logo.png' ) );

		$this->check( $id );

		$this->assertCount( 2, $this->requested_urls( 'HEAD' ), 'Only the two files of the attachment.' );
	}

	public function test_links_to_a_png_on_the_cdn_are_left_alone() {
		$id      = $this->create_image( array( 'guid' => 'repair.png' ) );
		$content = sprintf( '<img class="wp-image-%d" src="%srepair.png">', $id, self::URL );
		$post    = self::factory()->post->create( array( 'post_content' => $content ) );

		$result = $this->check( $id );

		$this->assertFalse( $result['references_fixed'] );
		$this->assertSame( $content, get_post( $post )->post_content );
	}

	/**
	 * Only images uploaded as PNG can have been converted: another PNG of the name is unrelated.
	 */
	public function test_links_to_a_png_are_left_alone_if_the_image_was_never_one() {
		$id      = $this->create_image();
		$content = sprintf( '<img class="wp-image-%d" src="%srepair.png">', $id, self::URL );
		$post    = self::factory()->post->create( array( 'post_content' => $content ) );
		$this->not_on_cdn['repair.png'] = true;

		$this->check( $id );

		$this->assertSame( $content, get_post( $post )->post_content );
	}

	public function test_without_links_nothing_is_searched_or_asked() {
		$id = $this->create_image( array( 'guid' => 'repair.png' ) );

		$result = $this->check( $id );

		$this->assertFalse( $result['references_fixed'] );
		$this->assertCount( 2, $this->requested_urls( 'HEAD' ), 'Only the two files of the attachment.' );
	}

	/**
	 * Final review of #63: PHP killed while links were updated left the attachment synced
	 * without CDN URLs, and Delete Local Files then removed the JPEG it serves.
	 */
	public function test_record_repair_killed_midway_leaves_the_attachment_to_the_sync() {
		$id = $this->create_image(
			array(
				'name'      => 'repair.png',
				'size'      => 'repair-10x10.png',
				'mime'      => 'image/png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair.jpg', 'repair-10x10.png' ),
			)
		);
		$this->not_on_cdn['repair.png'] = true;

		$kill = function ( $query ) {
			if ( false !== strpos( $query, 'repair.png' ) ) {
				throw new Error( 'Killed' );
			}
			return $query;
		};
		add_filter( 'query', $kill );

		try {
			$this->check( $id );
			$this->fail( 'The run should have been killed.' );
		} catch ( Error $e ) {
			$this->assertSame( 'Killed', $e->getMessage() );
		} finally {
			remove_filter( 'query', $kill );
		}

		$this->assertFalse( $this->is_synced( $id ) );
		$this->assertSame( 'skipped', $this->invoke_private( bunny_net_offload_gelform()->media_handler, 'delete_local_attachment_files', $id ) );
		$this->assertFileExists( "$this->dir/repair.jpg" );
	}

	/**
	 * Final review of #63: a sync may upload and delete a file between the check and the requeue.
	 */
	public function test_files_gone_since_the_check_are_not_requeued() {
		$id = $this->create_image();
		$this->not_on_cdn['repair-10x10.jpg'] = true;

		// The sync uploads and deletes it while the check waits for the queue lock.
		$sync = function ( $query ) {
			if ( false !== strpos( $query, 'IS_USED_LOCK' ) && file_exists( "$this->dir/repair-10x10.jpg" ) ) {
				unlink( "$this->dir/repair-10x10.jpg" );
			}
			return $query;
		};
		add_filter( 'query', $sync );

		try {
			$result = $this->check( $id );
		} finally {
			remove_filter( 'query', $sync );
		}

		$this->assertFalse( $result['requeued'] );
		$this->assertTrue( $this->is_synced( $id ) );
		$this->assertSame( array(), get_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META ) );
	}

	public function test_size_record_is_left_if_a_sync_couldnt_upload_it() {
		$id = $this->create_image(
			array(
				'size'      => 'repair-10x10.png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair-10x10.jpg' ),
			)
		);
		delete_post_meta( $id, '_bnog_cdn_url' );
		$this->not_on_cdn['repair-10x10.png'] = true;

		$result = $this->check( $id );

		$this->assertFalse( $result['records_fixed'] );
		$this->assertContains( 'not_uploadable', $this->reasons( $result ) );
		$this->assertSame( 'repair-10x10.png', wp_get_attachment_metadata( $id, true )['sizes']['thumbnail']['file'] );
		$this->assertTrue( $this->is_synced( $id ) );
	}

	/**
	 * Final review of #63: requeued, then cut off by the time budget, the attachment was never reported.
	 */
	public function test_attachment_requeued_before_the_time_budget_is_reported() {
		$first  = $this->create_image();
		$second = $this->create_image( array( 'name' => 'repair-b.jpg', 'size' => 'repair-b-10x10.jpg' ) );
		$this->start_check();

		$this->http_response_code = function ( $url ) {
			if ( 'repair-b.jpg' === basename( $url ) ) {
				usleep( 600000 );
				return 404;
			}
			return 200;
		};

		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - bunny_net_offload_gelform()->media_handler->get_time_budget() + 0.4;
		wp_cache_flush();
		bunny_net_offload_gelform()->repair->process_queue();
		wp_cache_flush();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertSame( $second, $status['last_id'] );
		$this->assertSame( 2, $status['processed'] );
		$this->assertSame( 1, $status['requeued'] );
		$this->assertSame( 0, $status['unchecked_in_row'] );
		$this->assertFalse( $this->is_synced( $second ) );
	}

	/**
	 * Review of #63: with the JPEG already on the CDN, the repaired attachment stayed synced
	 * without CDN URLs, so Delete Local Files would have removed the copies it serves.
	 */
	public function test_repaired_record_goes_back_to_the_sync_even_if_the_jpeg_is_on_the_cdn() {
		$id = $this->create_image(
			array(
				'name'      => 'repair.png',
				'size'      => 'repair-10x10.png',
				'mime'      => 'image/png',
				'size_mime' => 'image/png',
				'local'     => array( 'repair.jpg', 'repair-10x10.png' ),
			)
		);
		$this->not_on_cdn['repair.png'] = true;

		$result = $this->check( $id );

		$this->assertTrue( $result['records_fixed'] );
		$this->assertTrue( $result['requeued'] );
		$this->assertFalse( $this->is_synced( $id ) );
		$this->assertSame( array( '2026/12/repair.jpg' ), get_post_meta( $id, BNOG_Media_Handler::FAILED_FILE_META ) );

		// Delete Local Files leaves it alone until the sync has run.
		$this->assertSame( 'skipped', $this->invoke_private( bunny_net_offload_gelform()->media_handler, 'delete_local_attachment_files', $id ) );
		$this->assertFileExists( "$this->dir/repair.jpg" );
	}

	/**
	 * The edge may have cached the 404 the check got: the sync that uploads the file purges it.
	 */
	public function test_sync_after_a_repair_purges_the_edge_cache() {
		$id = $this->create_image(
			array(
				'name'  => 'repair.png',
				'mime'  => 'image/png',
				'local' => array( 'repair.jpg', 'repair-10x10.jpg' ),
			)
		);
		$this->not_on_cdn['repair.png'] = true;
		$this->not_on_cdn['repair.jpg'] = true;
		$this->check( $id );
		$this->http_requests = array();

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $id ) );

		$this->assertNotEmpty( $this->requested_urls( 'POST', 'purge?url=' ) );
	}

	public function test_names_are_encoded_in_the_cdn_url() {
		$id = $this->create_image(
			array(
				'name' => 'repair photo.jpg',
				'size' => 'repair photo-10x10.jpg',
			)
		);

		$this->check( $id );

		$this->assertContains( 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/repair%20photo.jpg', $this->requested_urls( 'HEAD' ) );
	}

	public function test_killed_runs_count_towards_pausing() {
		$this->create_image();
		$this->start_check(
			array(
				'current'          => 999999,
				'unchecked_in_row' => BNOG_Repair::MAX_UNCHECKED_IN_ROW - 1,
			)
		);

		$this->run_cron();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertFalse( $status['running'] );
		$this->assertNotEmpty( $status['paused_reason'] );
		$this->assertSame( array(), $this->http_requests );
	}

	/**
	 * Review of #63: a run that found another one busy left no event, and the check stalled.
	 */
	public function test_run_that_finds_another_busy_schedules_the_next() {
		global $wpdb;

		$this->create_image();
		$this->start_check();

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = $this->invoke_private( bunny_net_offload_gelform()->repair, 'get_lock_name' );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) ) );

		try {
			$this->run_cron();
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
			$other->close();
		}

		$this->assertSame( array(), $this->http_requests );
		$this->assertNotFalse( wp_next_scheduled( BNOG_Repair::CRON_HOOK ) );
	}

	/**
	 * An attachment that can't be finished in time is checked again by the next run.
	 */
	public function test_attachment_cut_short_by_the_time_budget_is_checked_again() {
		$first  = $this->create_image();
		$second = $this->create_image( array( 'name' => 'repair-b.jpg', 'size' => 'repair-b-10x10.jpg' ) );
		$this->start_check();

		$this->http_response_code = function ( $url ) {
			if ( 'repair-b.jpg' === basename( $url ) ) {
				usleep( 600000 );
			}
			return 200;
		};

		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - bunny_net_offload_gelform()->media_handler->get_time_budget() + 0.4;
		wp_cache_flush();
		bunny_net_offload_gelform()->repair->process_queue();
		wp_cache_flush();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertSame( $first, $status['last_id'] );
		$this->assertSame( 1, $status['processed'] );
		$this->assertArrayNotHasKey( 'current', $status );
		$this->assertNotContains( 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/repair-b-10x10.jpg', $this->requested_urls( 'HEAD' ) );
		$this->assertNotFalse( wp_next_scheduled( BNOG_Repair::CRON_HOOK ) );

		$this->run_cron();

		$status = get_option( BNOG_Repair::STATUS_OPTION );
		$this->assertSame( $second, $status['last_id'] );
		$this->assertSame( 2, $status['processed'] );
	}

	private function new_result() {
		return array(
			'requeued'         => false,
			'mime_fixed'       => false,
			'records_fixed'    => false,
			'references_fixed' => false,
			'unchecked'        => false,
			'problems'         => array(),
		);
	}
}

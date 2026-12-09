<?php
/**
 * Tests that image sizes without a filename never touch the folder they would be in.
 *
 * Regression: some plugins register sizes without a file (e.g. for SVG). Deleting such
 * an attachment sent a DELETE for its month's folder, which Bunny deletes recursively.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_CDN_Folder_Safety extends BNOG_Unit_Test_Case {

	const STORAGE = 'https://storage.bunnycdn.com/test-zone/wp-content/uploads/2026/12/';

	/**
	 * Local main file, removed in tear_down.
	 *
	 * @var string
	 */
	private $main_file;

	public function set_up() {
		parent::set_up();
		$this->main_file = wp_upload_dir()['basedir'] . '/2026/12/bnog-folder.jpg';
		wp_mkdir_p( dirname( $this->main_file ) );
		file_put_contents( $this->main_file, 'image' );
	}

	public function tear_down() {
		if ( file_exists( $this->main_file ) ) {
			unlink( $this->main_file );
		}
		parent::tear_down();
	}

	/**
	 * Create an attachment whose sizes have no usable filename.
	 *
	 * @return array Attachment ID and metadata.
	 */
	private function create_attachment() {
		$attachment_id = self::factory()->attachment->create_object( '2026/12/bnog-folder.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$metadata      = array(
			'file'  => '2026/12/bnog-folder.jpg',
			'sizes' => array(
				'thumbnail' => array( 'width' => 150, 'height' => 150 ),
				'medium'    => array( 'file' => '', 'width' => 300, 'height' => 300 ),
			),
		);
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return array( $attachment_id, $metadata );
	}

	public function test_deleting_an_attachment_only_deletes_its_files() {
		$this->configure_plugin();
		list( $attachment_id, $metadata ) = $this->create_attachment();

		// Core itself raises a warning for sizes without the key, so only keep the empty one.
		unset( $metadata['sizes']['thumbnail'] );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		wp_delete_attachment( $attachment_id, true );

		$this->assertSame( array( self::STORAGE . 'bnog-folder.jpg' ), $this->requested_urls( 'DELETE' ) );
	}

	/**
	 * @dataProvider data_keep_local_files
	 */
	public function test_sync_only_uploads_files( $keep_local_files ) {
		$this->configure_plugin( array( 'keep_local_files' => $keep_local_files ) );
		list( $attachment_id ) = $this->create_attachment();

		$this->assertTrue( bunny_net_offload_gelform()->media_handler->sync_attachment( $attachment_id ) );

		$this->assertSame( array( self::STORAGE . 'bnog-folder.jpg' ), $this->requested_urls( 'PUT' ) );
		$this->assertFalse( metadata_exists( 'post', $attachment_id, '_bnog_cdn_url_thumbnail' ) );
	}

	/**
	 * @dataProvider data_keep_local_files
	 */
	public function test_new_upload_only_uploads_files( $keep_local_files ) {
		$this->configure_plugin( array( 'keep_local_files' => $keep_local_files ) );
		list( $attachment_id, $metadata ) = $this->create_attachment();

		bunny_net_offload_gelform()->media_handler->process_thumbnails( $metadata, $attachment_id );

		$this->assertSame( array( self::STORAGE . 'bnog-folder.jpg' ), $this->requested_urls( 'PUT' ) );
	}

	public function data_keep_local_files() {
		return array(
			'kept'    => array( true ),
			'removed' => array( false ),
		);
	}

	public function test_delete_local_files_only_checks_files() {
		$this->configure_plugin( array( 'keep_local_files' => false ) );
		list( $attachment_id ) = $this->create_attachment();
		update_post_meta( $attachment_id, '_bnog_synced', true );
		update_post_meta( $attachment_id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/bnog-folder.jpg' );

		$this->invoke_private( bunny_net_offload_gelform()->media_handler, 'delete_local_attachment_files', $attachment_id );

		$this->assertNotEmpty( $this->http_requests );
		foreach ( $this->http_requests as $request ) {
			$this->assertStringEndsWith( '/bnog-folder.jpg', $request['url'] );
		}
		$this->assertFileDoesNotExist( $this->main_file );
	}

	/**
	 * @dataProvider data_folder_paths
	 */
	public function test_storage_refuses_to_delete_a_folder( $path ) {
		$this->configure_plugin();

		$result = bunny_net_offload_gelform()->storage->delete( $path );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_path', $result->get_error_code() );
		$this->assertEmpty( $this->http_requests );
	}

	/**
	 * Names WordPress allows must still be deleted.
	 *
	 * @dataProvider data_file_paths
	 */
	public function test_storage_deletes_files( $path ) {
		$this->configure_plugin();

		$this->assertTrue( bunny_net_offload_gelform()->storage->delete( $path ) );
		$this->assertSame( array( 'https://storage.bunnycdn.com/test-zone/' . $path ), $this->requested_urls( 'DELETE' ) );
	}

	public function data_file_paths() {
		return array(
			'image'         => array( 'wp-content/uploads/2026/12/photo-150x150.jpg' ),
			'several dots'  => array( 'wp-content/uploads/2026/12/photo..v1.2.jpg' ),
			'dotted folder' => array( 'wp-content/uploads/example.com/photo.jpg' ),
			'no folder'     => array( 'photo.jpg' ),
		);
	}

	public function data_folder_paths() {
		return array(
			'zone root'            => array( '' ),
			'slash'                => array( '/' ),
			'month'                => array( 'wp-content/uploads/2026/12/' ),
			'month without slash'  => array( 'wp-content/uploads/2026/12' ),
			'dotted name'          => array( 'wp-content/uploads/example.com/' ),
			'current folder'       => array( 'wp-content/uploads/2026/12/.' ),
			'parent folder'        => array( 'wp-content/uploads/2026/12/..' ),
			'fragment'             => array( 'wp-content/uploads/2026/12/#1-photo.jpg' ),
			'query'                => array( 'wp-content/uploads/2026/12/?photo.jpg' ),
			'path traversal'       => array( 'wp-content/uploads/2026/12/../photo.jpg' ),
			'encoded traversal'    => array( 'wp-content/uploads/2026/12/%2e%2e/photo.jpg' ),
		);
	}
}

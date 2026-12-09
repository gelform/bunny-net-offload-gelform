<?php
/**
 * Media Handler
 *
 * Hooks into WordPress media upload process to process and upload images to CDN.
 *
 * @package BunnyNetOffloadGelform
 * @since 1.0.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Media Handler class.
 *
 * @since 1.0.0
 */
class BNOG_Media_Handler {

    /**
     * Queue option name for background processing.
     *
     * @var string
     */
    const QUEUE_OPTION = 'bnog_upload_queue';

    /**
     * Sync status option name.
     *
     * @var string
     */
    const STATUS_OPTION = 'bnog_sync_status';

    /**
     * How often a sync tries to upload an attachment before giving up on it.
     *
     * @var int
     */
    const MAX_ATTEMPTS = 3;

    /**
     * How long the queue waits for WordPress to finish a new image's sizes, in seconds.
     *
     * @var int
     */
    const NEW_IMAGE_WAIT = 600;

    /**
     * Constructor.
     */
    public function __construct() {
        // Hook into upload process.
        add_filter( 'wp_handle_upload', array( $this, 'handle_upload' ), 10, 2 );

        // Keep new uploads off filenames that exist only on the CDN. Runs late so
        // it checks the name other plugins settled on.
        add_filter( 'wp_unique_filename', array( $this, 'avoid_offloaded_filename' ), 99, 6 );

        // Hook into attachment creation.
        add_action( 'add_attachment', array( $this, 'process_attachment' ), 10, 1 );

        // Process intermediate sizes.
        add_filter( 'wp_generate_attachment_metadata', array( $this, 'process_thumbnails' ), 10, 3 );

        // Handle attachment deletion.
        add_action( 'delete_attachment', array( $this, 'handle_delete' ), 10, 1 );

        // Background processing cron.
        add_action( 'bnog_process_queue', array( $this, 'process_queue' ) );
        add_action( 'bnog_process_delete_local_queue', array( $this, 'process_delete_local_queue' ) );

        // AJAX handlers for sync.
        add_action( 'wp_ajax_bnog_sync_media', array( $this, 'ajax_sync_media' ) );
        add_action( 'wp_ajax_bnog_get_sync_status', array( $this, 'ajax_get_sync_status' ) );
        add_action( 'wp_ajax_bnog_cancel_sync', array( $this, 'ajax_cancel_sync' ) );
    }

    /**
     * Handle file upload - process image before WordPress saves it.
     *
     * @param array  $upload Upload data array.
     * @param string $context Upload context.
     * @return array Modified upload data.
     */
    public function handle_upload( $upload, $context = 'upload' ) {
        // Skip if not configured.
        if ( ! bunny_net_offload_gelform()->is_configured() ) {
            return $upload;
        }

        // Skip if error in upload.
        if ( isset( $upload['error'] ) && $upload['error'] ) {
            return $upload;
        }

        // Skip non-images.
        if ( ! bunny_net_offload_gelform()->image_processor->is_processable_image( $upload['file'] ) ) {
            return $upload;
        }

        // Process the image (resize and compress).
        $processed = bunny_net_offload_gelform()->image_processor->process( $upload['file'] );

        if ( is_wp_error( $processed ) ) {
            bunny_net_offload_gelform()->log( 'Image processing failed: ' . $processed->get_error_message(), 'error' );
            // Continue with original file.
            return $upload;
        }

        // Update file path, URL, and MIME type if they changed (e.g. PNG to JPEG conversion).
        if ( $processed !== $upload['file'] ) {
            $old_file = $upload['file'];
            $upload['file'] = $processed;

            // If the extension changed, update the URL and MIME type.
            if ( pathinfo( $old_file, PATHINFO_EXTENSION ) !== pathinfo( $processed, PATHINFO_EXTENSION ) ) {
                // Use the actual resulting filename (may have -1, -2 suffix if collision occurred).
                $old_basename   = basename( $old_file );
                $new_basename   = basename( $processed );
                $upload['url']  = str_replace( $old_basename, $new_basename, $upload['url'] );
                $upload['type'] = 'image/jpeg';
            }
        }

        return $upload;
    }

    /**
     * Keep a new file from taking a name used by an existing attachment.
     *
     * wp_unique_filename() only looks at the disk, so it can't see attachments
     * whose local files were removed after offloading. (The
     * pre_wp_unique_filename_file_list filter doesn't help: core only compares
     * that list with -WxH, -scaled and -rotated names, never the name itself.)
     *
     * @param string        $filename      Filename that is unique on disk.
     * @param string        $ext           File extension (unused; $filename may have changed since).
     * @param string        $dir           Directory path.
     * @param callable|null $callback      Caller's own naming callback, if any.
     * @param string[]      $alt_filenames Names in other formats core also checked, keyed by extension (WP 5.8.1+).
     * @param int|string    $number        Number core added to the name, or an empty string (WP 5.8.1+).
     * @return string Filename that is also unused by any attachment.
     */
    public function avoid_offloaded_filename( $filename, $ext, $dir, $callback = null, $alt_filenames = array(), $number = '' ) {
        // Like core, leave the name to the caller when it supplies a callback.
        if ( ! bunny_net_offload_gelform()->is_configured() || ( $callback && is_callable( $callback ) ) ) {
            return $filename;
        }

        $base_dir = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
        $full_dir = trailingslashit( wp_normalize_path( $dir ) );

        // Attachment paths are stored relative to uploads.
        if ( 0 !== strpos( $full_dir, $base_dir ) ) {
            return $filename;
        }

        $dot  = strrpos( $filename, '.' );
        $ext  = false === $dot ? '' : substr( $filename, $dot );
        $name = false === $dot ? $filename : substr( $filename, 0, $dot );

        // Core always numbers names like photo-300x200 and photo-scaled. One without a
        // number was restored by the REST API while it adds a size to an existing
        // attachment (WP 7.1+), so the name already belongs to that attachment.
        if ( '' === $name || preg_match( '/-(?:\d+x\d+|scaled|rotated)$/', $name ) ) {
            return $filename;
        }

        // Continue core's numbering (photo-1 -> photo-2, not photo-1-1).
        $stem       = '' === $number ? $name : preg_replace( '/-' . (int) $number . '$/', '', $name );
        $extensions = array_unique( array_merge( array( $ext ), array_keys( (array) $alt_filenames ) ) );
        $taken      = $this->get_attachment_filenames( substr( $full_dir, strlen( $base_dir ) ), $stem );

        if ( ! $this->is_filename_taken( $name, $extensions, $taken ) ) {
            return $filename;
        }

        // The next numbers must be free on disk too.
        $files = is_dir( $dir ) ? scandir( $dir ) : array();
        $taken = $this->reserve_filenames( (array) $files, $stem, $taken );

        do {
            $number = (int) $number + 1;
            $name   = $stem . '-' . $number;
        } while ( $this->is_filename_taken( $name, $extensions, $taken ) );

        return $name . $ext;
    }

    /**
     * Get the filenames used by attachments in a folder that could clash with a name.
     *
     * Covers every numbered variant of the name at once. PDF previews
     * (report-pdf.jpg for report.pdf) are deliberately not looked up: core asks for
     * that name again whenever it regenerates the preview, without saying for which
     * attachment, so the PDF would clash with itself and be renamed each time.
     *
     * @param string $subdir Folder relative to uploads, with trailing slash (empty for uploads itself).
     * @param string $stem   Filename without number and extension.
     * @return array Lowercase filenames as keys.
     */
    private function get_attachment_filenames( $subdir, $stem ) {
        global $wpdb;

        // photo-300x200 can be a generated size of photo.jpg.
        $root = preg_replace( '/-\d+x\d+(?:-\d+)?$/', '', $stem );
        $path = $wpdb->esc_like( $subdir . $root );

        // Joining posts ignores meta left behind by deleted attachments. Any status
        // counts: a trashed attachment still owns its files.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
                WHERE pm.meta_key = '_wp_attached_file' AND ( pm.meta_value = %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s )",
                $subdir . $root,
                $path . '.%',
                $path . '-%'
            )
        );

        $files = array();

        foreach ( (array) $rows as $row ) {
            $file = substr( $row->meta_value, strlen( $subdir ) );

            // Skip files in subfolders.
            if ( false === strpos( $file, '/' ) ) {
                $files[ (int) $row->post_id ] = $file;
            }
        }

        $taken = $this->reserve_filenames( $files, $stem );

        // The main file doesn't tell every name: after PNG-to-JPEG conversion,
        // photo.jpg can still have a photo-300x300.png size or a photo.png original.
        // Read in chunks, since a common name can match much of a large library.
        foreach ( array_chunk( array_keys( $files ), 1000 ) as $post_ids ) {
            $ids_sql = implode( ',', $post_ids );

            // $ids_sql is integers only, cast above.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $values = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->postmeta}
                    WHERE post_id IN ({$ids_sql}) AND meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) AND meta_value LIKE %s",
                    '%"' . $wpdb->esc_like( $stem ) . '%'
                )
            );

            $names = array();

            foreach ( $values as $value ) {
                $value = maybe_unserialize( $value );

                if ( ! is_array( $value ) ) {
                    continue;
                }

                // Backup sizes are a plain list of sizes; metadata keeps them under 'sizes'.
                $sizes = isset( $value['sizes'] ) && is_array( $value['sizes'] ) ? $value['sizes'] : $value;

                foreach ( array_column( $sizes, 'file' ) as $name ) {
                    $names[] = $name;
                }

                if ( ! empty( $value['original_image'] ) ) {
                    $names[] = $value['original_image'];
                }
            }

            $taken = $this->reserve_filenames( array_filter( $names, 'is_string' ), $stem, $taken );
        }

        return $taken;
    }

    /**
     * Add filenames to a lookup of taken names.
     *
     * Also reserves the name each file derives from: photo-scaled.jpg, photo-300x200.jpg
     * and photo-e1765300000123.jpg (edited) all reserve photo.jpg, whose own
     * generated files could otherwise overwrite them.
     *
     * @param string[] $files Filenames.
     * @param string   $stem  Only keep this name and its numbered variants, in any extension.
     * @param array    $taken Lookup to add to.
     * @return array Lowercase filenames as keys.
     */
    private function reserve_filenames( $files, $stem, $taken = array() ) {
        $variant = '/^' . preg_quote( strtolower( $stem ), '/' ) . '(?:-\d+)?(?:\.[^.]+)?$/';

        foreach ( $files as $file ) {
            $file = strtolower( $file );

            do {
                if ( preg_match( $variant, $file ) ) {
                    $taken[ $file ] = true;
                }

                $file = preg_replace( '/-(?:\d+x\d+|scaled|rotated|e\d{13})(\.[^.]+)$/', '$1', $file, 1, $count );
            } while ( $count );
        }

        return $taken;
    }

    /**
     * Check a name against a lookup of taken names, in every given extension.
     *
     * @param string   $name       Filename without extension.
     * @param string[] $extensions Extensions, with leading dot.
     * @param array    $taken      Lowercase filenames as keys.
     * @return bool
     */
    private function is_filename_taken( $name, $extensions, $taken ) {
        foreach ( $extensions as $extension ) {
            if ( isset( $taken[ strtolower( $name . $extension ) ] ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Process attachment after it's added to database.
     *
     * @param int $attachment_id Attachment ID.
     */
    public function process_attachment( $attachment_id ) {
        // Skip if not configured.
        if ( ! bunny_net_offload_gelform()->is_configured() ) {
            return;
        }

        // Get attachment file path.
        $file_path = get_attached_file( $attachment_id );

        if ( ! $file_path || ! file_exists( $file_path ) ) {
            return;
        }

        // Check if this is an image or if sync_all_files is enabled.
        $is_image   = bunny_net_offload_gelform()->image_processor->is_processable_image( $file_path );
        $config     = bunny_net_offload_gelform()->get_config();
        $sync_all   = ! empty( $config['sync_all_files'] );

        // Skip non-images if sync_all_files is not enabled.
        if ( ! $is_image && ! $sync_all ) {
            return;
        }

        // Add to upload queue for background processing.
        $this->add_to_queue( $attachment_id );
    }

    /**
     * Process thumbnails after they're generated.
     *
     * @param array  $metadata      Attachment metadata.
     * @param int    $attachment_id Attachment ID.
     * @param string $context       'create' from wp_generate_attachment_metadata(), 'update'
     *                              from wp_update_image_subsizes() and the REST finalize endpoint.
     * @return array Modified metadata.
     */
    public function process_thumbnails( $metadata, $attachment_id, $context = 'create' ) {
        // Skip if not configured.
        if ( ! bunny_net_offload_gelform()->is_configured() ) {
            return $metadata;
        }

        // Get the main file path.
        $main_file = get_attached_file( $attachment_id );

        if ( ! $main_file || ! file_exists( $main_file ) ) {
            return $metadata;
        }

        // Check if this is an image or if sync_all_files is enabled.
        $is_image = bunny_net_offload_gelform()->image_processor->is_processable_image( $main_file );
        $config   = bunny_net_offload_gelform()->get_config();
        $sync_all = ! empty( $config['sync_all_files'] );

        // Skip non-images if sync_all_files is not enabled.
        if ( ! $is_image && ! $sync_all ) {
            return $metadata;
        }

        // Regenerating an attachment that is already on the CDN (thumbnail regeneration,
        // in-place file replacement) overwrites objects at the same remote paths, so the
        // edge cache must be purged afterwards. Not for 'update': it normally just adds
        // missing sizes, and WP 7.1+ fires it right after 'create' for uploads processed
        // in the browser. Known gap: wp_update_image_subsizes() rebuilds every size when
        // the stored metadata was empty, but has already saved the new metadata by the
        // time this filter runs, so that case can't be told apart here.
        //
        // _bnog_synced alone isn't enough: it stays unset when the main file failed to
        // upload but some sizes succeeded, so also look for _bnog_cdn_url(_{size}).
        $cdn_meta    = preg_grep( '/^_bnog_(synced$|cdn_url)/', array_keys( (array) get_post_meta( $attachment_id ) ) );
        $needs_purge = 'update' !== $context && ! empty( $cdn_meta );
        $uploaded    = false;
        $keep_local_files = ! empty( $config['keep_local_files'] );
        $uploaded_files   = array();
        $upload_failed    = false;

        // Upload main file.
        $remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $main_file );
        $cdn_url     = bunny_net_offload_gelform()->storage->upload( $main_file, $remote_path );

        if ( ! is_wp_error( $cdn_url ) ) {
            $uploaded = true;
            update_post_meta( $attachment_id, '_bnog_cdn_url', $cdn_url );
            $uploaded_files[] = $main_file;
        } else {
            $upload_failed = true;
            bunny_net_offload_gelform()->log( 'Failed to upload main file: ' . $cdn_url->get_error_message(), 'error' );
        }

        // Upload thumbnails (only for images).
        if ( $is_image && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            $upload_dir = dirname( $main_file );

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                $thumb_file = $upload_dir . '/' . $size_data['file'];

                if ( ! file_exists( $thumb_file ) ) {
                    continue;
                }

                $thumb_remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $thumb_file );
                $thumb_cdn_url     = bunny_net_offload_gelform()->storage->upload( $thumb_file, $thumb_remote_path );

                if ( ! is_wp_error( $thumb_cdn_url ) ) {
                    $uploaded = true;
                    update_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, $thumb_cdn_url );
                    $uploaded_files[] = $thumb_file;
                } else {
                    $upload_failed = true;
                }
            }
        }

        // Purge even if some uploads failed: the others were still overwritten.
        if ( $needs_purge && $uploaded ) {
            $this->purge_attachment_cache( $main_file, $metadata );
        }

        // The main file is not on the CDN, or local files are going to be deleted but
        // not all of them are on the CDN: keep them all and leave the attachment
        // unsynced, so the next sync uploads it again. sync_attachment() needs the
        // main file to do that.
        if ( is_wp_error( $cdn_url ) || ( $upload_failed && ! $keep_local_files ) ) {
            delete_post_meta( $attachment_id, '_bnog_synced' );
            return $metadata;
        }

        update_post_meta( $attachment_id, '_bnog_synced', true );

        // Optionally delete local files.
        if ( ! $keep_local_files ) {
            foreach ( $uploaded_files as $uploaded_file ) {
                wp_delete_file( $uploaded_file );
            }
        }

        return $metadata;
    }

    /**
     * Handle attachment deletion.
     *
     * @param int $attachment_id Attachment ID.
     */
    public function handle_delete( $attachment_id ) {
        // Skip if not configured.
        if ( ! bunny_net_offload_gelform()->is_configured() ) {
            return;
        }

        // Get attachment metadata.
        $metadata  = wp_get_attachment_metadata( $attachment_id );
        $main_file = get_attached_file( $attachment_id );

        if ( ! $main_file ) {
            return;
        }

        // Delete main file from CDN.
        $remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $main_file );
        bunny_net_offload_gelform()->storage->delete( $remote_path );

        // Delete thumbnails from CDN.
        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            $upload_dir = dirname( $main_file );

            foreach ( $metadata['sizes'] as $size_data ) {
                $thumb_file        = $upload_dir . '/' . $size_data['file'];
                $thumb_remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $thumb_file );
                bunny_net_offload_gelform()->storage->delete( $thumb_remote_path );
            }
        }

        // Deleting from storage doesn't clear the pull zone's edge cache. Without
        // a purge, a new upload with the same filename (common after delete +
        // re-upload) is served as the old cached file until TTL expiry.
        $this->purge_attachment_cache( $main_file, $metadata );

        // Clean up post meta.
        delete_post_meta( $attachment_id, '_bnog_cdn_url' );
        delete_post_meta( $attachment_id, '_bnog_synced' );

        // Delete all size-specific CDN URLs (only plugin-specific meta).
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
                $attachment_id,
                $wpdb->esc_like( '_bnog_cdn_url_' ) . '%'
            )
        );
    }

    /**
     * Purge every CDN URL belonging to an attachment from the pull zone's edge cache.
     *
     * Uses one wildcard purge on the filename stem (e.g. ".../2026/12/photo*"),
     * which covers the main file, -scaled, every -WxH size, and a PNG-to-JPEG
     * renamed copy. It may also purge unrelated files sharing the stem
     * (photo-banner.jpg); that only costs a cache miss. One async call per
     * attachment keeps bulk deletes from blocking on hundreds of API requests.
     * Failures are logged by the API class (WP_DEBUG only) and never block.
     *
     * @param string $main_file Local path of the attachment's main file.
     * @param array  $metadata  Attachment metadata.
     */
    private function purge_attachment_cache( $main_file, $metadata ) {
        $source = ! empty( $metadata['original_image'] ) ? $metadata['original_image'] : basename( $main_file );
        $stem   = pathinfo( $source, PATHINFO_FILENAME );

        // Regenerating without scaling drops original_image but keeps photo-scaled.jpg
        // as the main file, while the sizes are still named after photo.jpg.
        $stem = preg_replace( '/^(.+?)(-scaled|-rotated)+$/', '$1', $stem );

        if ( '' === $stem ) {
            return;
        }

        $storage     = bunny_net_offload_gelform()->storage;
        $remote_stem = $storage->path_to_remote_path( dirname( $main_file ) . '/' . $stem );
        $cdn_url     = $storage->get_cdn_url( $remote_stem );

        if ( $cdn_url ) {
            bunny_net_offload_gelform()->api->purge_url( $cdn_url . '*', true );
        }
    }

    /**
     * Add attachment to upload queue.
     *
     * @param int $attachment_id Attachment ID.
     */
    public function add_to_queue( $attachment_id ) {
        $queue   = $this->get_fresh_option( self::QUEUE_OPTION );
        $queue[] = $attachment_id;
        $queue   = array_unique( $queue );
        update_option( self::QUEUE_OPTION, $queue, false );
    }

    /**
     * Remove attachment from upload queue.
     *
     * @param int $attachment_id Attachment ID.
     */
    public function remove_from_queue( $attachment_id ) {
        $queue = $this->get_fresh_option( self::QUEUE_OPTION );
        $queue = array_diff( $queue, array( $attachment_id ) );
        update_option( self::QUEUE_OPTION, array_values( $queue ), false );
    }

    /**
     * Read the queue or sync status from the database, not from this request's cache.
     *
     * get_option() keeps the value it first read, so a long cron run would miss a Stop
     * or a new upload from another request, and undo it with its next write. Those
     * writes also turn autoload off, so alloptions rarely needs to be dropped here.
     *
     * @param string $option Option name.
     * @return array Option value.
     */
    private function get_fresh_option( $option ) {
        $alloptions = wp_load_alloptions();
        if ( isset( $alloptions[ $option ] ) ) {
            wp_cache_delete( 'alloptions', 'options' );
        }

        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( isset( $notoptions[ $option ] ) ) {
            wp_cache_delete( 'notoptions', 'options' );
        }

        wp_cache_delete( $option, 'options' );

        return get_option( $option, array() );
    }

    /**
     * Whether WordPress may still be creating a new image's sizes.
     *
     * Attachments are queued as soon as they're added. Syncing one now could delete
     * the main file before its sizes are made from it. WordPress saves the metadata
     * before the first size and again after each one, so missing sizes count too.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    private function is_awaiting_sizes( $attachment_id ) {
        if ( ! wp_attachment_is_image( $attachment_id ) ) {
            return false;
        }

        // Some images never get metadata or all sizes: only wait while they're new.
        if ( abs( time() - (int) get_post_time( 'U', true, $attachment_id ) ) >= self::NEW_IMAGE_WAIT ) {
            return false;
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( empty( $metadata ) ) {
            return true;
        }

        if ( empty( $metadata['width'] ) || empty( $metadata['height'] ) ) {
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';

        return ! empty( wp_get_missing_image_subsizes( $attachment_id ) );
    }

    /**
     * Process upload queue (cron job).
     */
    public function process_queue() {
        // Use REQUEST_TIME_FLOAT when available so the budget accounts for time
        // already spent in WP bootstrap before this callback ran.
        $start_time  = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
        $time_budget = $this->get_time_budget();
        $queue       = $this->get_fresh_option( self::QUEUE_OPTION );

        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( sprintf( '[Bunny.net Offload] process_queue fired. Queue size: %d, time budget: %.1fs.', count( $queue ), $time_budget ) );
        }

        if ( empty( $queue ) ) {
            // Clear running status when queue is empty.
            $status = $this->get_fresh_option( self::STATUS_OPTION );
            if ( ! empty( $status['running'] ) ) {
                $status['running'] = false;
                update_option( self::STATUS_OPTION, $status, false );
            }
            return;
        }

        // Check if sync has been stopped.
        $status = $this->get_fresh_option( self::STATUS_OPTION );
        if ( empty( $status['running'] ) ) {
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( '[Bunny.net Offload] process_queue: sync not running, skipping.' );
            }
            return;
        }

        $batches_run = 0;
        $handled     = array();

        // Run batches back-to-back until every item was handled, sync stopped, or time budget exhausted.
        // This auto-throttles for slow servers and uses the full cron tick on fast ones.
        do {
            // Refresh queue for this batch. Items that failed or had to wait in this run
            // stay queued for the next cron run instead of being retried straight away.
            $queue = array_diff( $this->get_fresh_option( self::QUEUE_OPTION ), $handled );
            if ( empty( $queue ) ) {
                break;
            }

            $batch = array_slice( $queue, 0, 10 );

            foreach ( $batch as $attachment_id ) {
                // Re-check running status each iteration so Stop takes effect mid-batch.
                $status = $this->get_fresh_option( self::STATUS_OPTION );
                if ( empty( $status['running'] ) ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                        error_log( '[Bunny.net Offload] process_queue: stopped mid-batch.' );
                    }
                    return;
                }

                $handled[] = $attachment_id;

                // Not an attempt or an error: it just stays queued.
                if ( $this->is_awaiting_sizes( $attachment_id ) ) {
                    continue;
                }

                $result = $this->sync_attachment( $attachment_id, ! empty( $status['resize_before_sync'] ) );

                // Only remove from queue if sync succeeded.
                if ( ! is_wp_error( $result ) ) {
                    $this->remove_from_queue( $attachment_id );

                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                        error_log( sprintf( '[Bunny.net Offload] Synced attachment %d OK.', $attachment_id ) );
                    }
                } else {
                    // Log the error (always, not gated on WP_DEBUG).
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log( sprintf( '[Bunny.net Offload] Failed to sync attachment %d: %s', $attachment_id, $result->get_error_message() ) );
                }

                // Stopped during the upload: write nothing back.
                $status = $this->get_fresh_option( self::STATUS_OPTION );
                if ( empty( $status['running'] ) ) {
                    return;
                }

                if ( ! is_wp_error( $result ) ) {
                    unset( $status['attempts'][ $attachment_id ] );

                    // Only an upload proves that Bunny works, not a skipped file.
                    if ( true === $result ) {
                        $status['errors'] = 0;
                    }

                    update_option( self::STATUS_OPTION, $status, false );
                    continue;
                }

                // Give up after a few attempts, so one bad file can't keep the sync
                // running. It stays unsynced, so the next sync tries it again.
                $attempts = isset( $status['attempts'][ $attachment_id ] ) ? $status['attempts'][ $attachment_id ] + 1 : 1;
                $give_up  = $attempts >= self::MAX_ATTEMPTS;

                if ( $give_up ) {
                    unset( $status['attempts'][ $attachment_id ] );
                    $status['gave_up'] = isset( $status['gave_up'] ) ? $status['gave_up'] + 1 : 1;
                } else {
                    $status['attempts'][ $attachment_id ] = $attempts;
                }

                // Track error count. If we've had too many consecutive errors, pause sync.
                $status['errors'] = isset( $status['errors'] ) ? $status['errors'] + 1 : 1;

                if ( $status['errors'] >= 50 ) {
                    $status['running']       = false;
                    $status['paused_reason'] = __( 'Sync paused due to too many errors. Check your file types and CDN configuration.', 'bunny-net-offload-gelform' );
                }

                update_option( self::STATUS_OPTION, $status, false );

                // Move failed item to end of queue to retry later.
                $this->remove_from_queue( $attachment_id );
                if ( ! $give_up ) {
                    $this->add_to_queue( $attachment_id );
                }

                if ( empty( $status['running'] ) ) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log( '[Bunny.net Offload] Sync paused: 50+ errors.' );
                    return;
                }
            }

            ++$batches_run;
            $elapsed         = microtime( true ) - $start_time;
            $remaining_queue = $this->get_fresh_option( self::QUEUE_OPTION );

            if ( empty( $remaining_queue ) ) {
                $status            = $this->get_fresh_option( self::STATUS_OPTION );
                $status['running'] = false;
                update_option( self::STATUS_OPTION, $status, false );
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( sprintf( '[Bunny.net Offload] Queue complete. Ran %d batch(es) in %.1fs.', $batches_run, $elapsed ) );
                return;
            }

            if ( $elapsed >= $time_budget ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( sprintf( '[Bunny.net Offload] Time budget reached: %.1fs elapsed (budget %.1fs), %d batch(es) processed, %d remaining.', $elapsed, $time_budget, $batches_run, count( $remaining_queue ) ) );
                return;
            }
        } while ( true );
    }

    /**
     * Determine how long process_queue() may run before yielding to the next cron tick.
     *
     * Reads PHP's max_execution_time and reserves headroom for shutdown work.
     * Returns at most 75% of max_execution_time, capped at 50s, and never
     * exceeding the configured limit (so very small limits scale down too).
     *
     * @return float Seconds available for the batch loop.
     */
    private function get_time_budget() {
        $max = (int) ini_get( 'max_execution_time' );

        // No limit (CLI typically). Cap at 50s so we don't hog a long-running cron.
        if ( $max <= 0 ) {
            return 50.0;
        }

        // 75% of the limit, capped at 50s. Always strictly less than $max so
        // headroom scales naturally for small limits.
        return min( 50.0, $max * 0.75 );
    }

    /**
     * Process delete local files queue (cron job).
     *
     * Deletes local files that are verified to exist on CDN.
     */
    public function process_delete_local_queue() {
        $queue = get_option( 'bnog_delete_local_queue', array() );

        if ( empty( $queue ) ) {
            // Clear running status when queue is empty.
            $status = get_option( 'bnog_delete_local_status', array() );
            if ( ! empty( $status['running'] ) ) {
                $status['running'] = false;
                update_option( 'bnog_delete_local_status', $status );
            }
            return;
        }

        // Process in batches of 10.
        $batch = array_slice( $queue, 0, 10 );

        foreach ( $batch as $attachment_id ) {
            $result = $this->delete_local_attachment_files( $attachment_id );

            // Remove from queue regardless of result.
            $this->remove_from_delete_local_queue( $attachment_id );

            // Update status.
            $status = get_option( 'bnog_delete_local_status', array() );
            $status['processed'] = isset( $status['processed'] ) ? $status['processed'] + 1 : 1;

            if ( true === $result ) {
                $status['deleted'] = isset( $status['deleted'] ) ? $status['deleted'] + 1 : 1;
            } elseif ( 'skipped' === $result ) {
                $status['skipped'] = isset( $status['skipped'] ) ? $status['skipped'] + 1 : 1;
            } else {
                $status['errors'] = isset( $status['errors'] ) ? $status['errors'] + 1 : 1;
            }

            update_option( 'bnog_delete_local_status', $status );
        }

        // Check if queue is now empty.
        $remaining_queue = get_option( 'bnog_delete_local_queue', array() );
        if ( empty( $remaining_queue ) ) {
            $status = get_option( 'bnog_delete_local_status', array() );
            $status['running'] = false;
            update_option( 'bnog_delete_local_status', $status );
        } else {
            // Schedule next batch (only if not already scheduled).
            if ( ! wp_next_scheduled( 'bnog_process_delete_local_queue' ) ) {
                wp_schedule_single_event( time() + 1, 'bnog_process_delete_local_queue' );
            }
        }
    }

    /**
     * Remove attachment from delete local queue.
     *
     * @param int $attachment_id Attachment ID.
     */
    private function remove_from_delete_local_queue( $attachment_id ) {
        $queue = get_option( 'bnog_delete_local_queue', array() );
        $queue = array_diff( $queue, array( $attachment_id ) );
        update_option( 'bnog_delete_local_queue', array_values( $queue ) );
    }

    /**
     * Delete local files for an attachment after verifying they exist on CDN.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool|string True on success, 'skipped' if not on CDN, false on error.
     */
    private function delete_local_attachment_files( $attachment_id ) {
        $main_file = get_attached_file( $attachment_id );

        if ( ! $main_file ) {
            return 'skipped';
        }

        // Check if main file exists locally - if not, nothing to delete.
        if ( ! file_exists( $main_file ) ) {
            return 'skipped';
        }

        // Verify file exists on CDN before deleting locally.
        $remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $main_file );
        if ( ! bunny_net_offload_gelform()->storage->exists( $remote_path ) ) {
            bunny_net_offload_gelform()->log(
                sprintf( 'Skipping local delete for attachment %d: not found on CDN', $attachment_id ),
                'warning'
            );
            return 'skipped';
        }

        // Get metadata for thumbnails.
        $metadata     = wp_get_attachment_metadata( $attachment_id );
        $thumb_files  = array();
        $all_verified = true;

        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            $upload_dir = dirname( $main_file );

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                $thumb_file = $upload_dir . '/' . $size_data['file'];

                if ( ! file_exists( $thumb_file ) ) {
                    continue;
                }

                // Verify thumbnail exists on CDN.
                $thumb_remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $thumb_file );
                if ( ! bunny_net_offload_gelform()->storage->exists( $thumb_remote_path ) ) {
                    $all_verified = false;
                    bunny_net_offload_gelform()->log(
                        sprintf( 'Thumbnail %s for attachment %d not found on CDN', $size_name, $attachment_id ),
                        'warning'
                    );
                } else {
                    $thumb_files[] = $thumb_file;
                }
            }
        }

        // Only delete if all files are verified on CDN.
        if ( ! $all_verified ) {
            return 'skipped';
        }

        // Delete main file.
        wp_delete_file( $main_file );

        // The full-size original of a -scaled image is never uploaded, so it stays. A file
        // at its CDN URL proves nothing: it may be another attachment with that name.

        // Delete thumbnail files.
        foreach ( $thumb_files as $thumb_file ) {
            if ( file_exists( $thumb_file ) ) {
                wp_delete_file( $thumb_file );
            }
        }

        bunny_net_offload_gelform()->log(
            sprintf( 'Deleted local files for attachment %d after CDN verification.', $attachment_id ),
            'info'
        );

        return true;
    }

    /**
     * Sync a single attachment to CDN.
     *
     * @param int  $attachment_id     Attachment ID.
     * @param bool $resize_before_sync Whether to resize/compress before syncing.
     * @return bool|string|WP_Error True on success, 'skipped' if there is no local file, WP_Error on failure.
     */
    public function sync_attachment( $attachment_id, $resize_before_sync = false ) {
        $main_file = get_attached_file( $attachment_id );

        if ( ! $main_file || ! file_exists( $main_file ) ) {
            // Already on the CDN with its local copy removed: nothing to do, and not a missing file.
            if ( get_post_meta( $attachment_id, '_bnog_synced', true ) && get_post_meta( $attachment_id, '_bnog_cdn_url', true ) ) {
                return 'skipped';
            }

            // Mark as synced anyway so it doesn't keep showing as "waiting to sync".
            // The file doesn't exist locally, so there's nothing to sync.
            update_post_meta( $attachment_id, '_bnog_synced', true );
            update_post_meta( $attachment_id, '_bnog_sync_skipped', 'file_not_found' );
            return 'skipped';
        }

        // A re-sync (e.g. Resize & re-sync) overwrites objects at the same remote
        // paths, so the edge cache must be purged afterwards. A failed sync removes
        // _bnog_synced, so _bnog_cdn_url also counts as already uploaded.
        $was_synced   = (bool) get_post_meta( $attachment_id, '_bnog_synced', true );
        $had_cdn_url  = (bool) get_post_meta( $attachment_id, '_bnog_cdn_url', true );
        $was_uploaded = $was_synced || $had_cdn_url;
        $is_retry     = $had_cdn_url && ! $was_synced;

        // Get config for keep_local_files option.
        $config           = bunny_net_offload_gelform()->get_config();
        $keep_local_files = ! empty( $config['keep_local_files'] );

        // Process image if resize option is enabled.
        if ( $resize_before_sync && bunny_net_offload_gelform()->image_processor->is_processable_image( $main_file ) ) {
            $processed = bunny_net_offload_gelform()->image_processor->process( $main_file );

            if ( is_wp_error( $processed ) ) {
                bunny_net_offload_gelform()->log( 'Image processing failed during sync: ' . $processed->get_error_message(), 'warning' );
                // Continue with original file.
            } else {
                // If the file path changed (e.g. PNG to JPEG conversion), update WordPress records.
                if ( $processed !== $main_file ) {
                    $old_file_basename = basename( $main_file );
                    $new_file_basename = basename( $processed );

                    update_attached_file( $attachment_id, $processed );
                    wp_update_post(
                        array(
                            'ID'             => $attachment_id,
                            'post_mime_type' => 'image/jpeg',
                        )
                    );

                    // Update the `file` field in attachment metadata so srcset and
                    // other core functions reference the new filename.
                    $metadata = wp_get_attachment_metadata( $attachment_id );
                    if ( is_array( $metadata ) && ! empty( $metadata['file'] ) ) {
                        $metadata['file'] = str_replace( $old_file_basename, $new_file_basename, $metadata['file'] );
                        wp_update_attachment_metadata( $attachment_id, $metadata );
                    }

                    // Update references in post content across the database.
                    $this->update_content_references( $old_file_basename, $new_file_basename );

                    $main_file = $processed;
                }
                // Update attachment metadata with new dimensions.
                $this->update_attachment_dimensions( $attachment_id, $main_file );
            }
        }

        // Upload main file.
        $remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $main_file );
        $cdn_url     = bunny_net_offload_gelform()->storage->upload( $main_file, $remote_path );

        if ( is_wp_error( $cdn_url ) ) {
            // Even with local files kept, content may already point at a converted file.
            delete_post_meta( $attachment_id, '_bnog_synced' );
            return $cdn_url;
        }

        update_post_meta( $attachment_id, '_bnog_cdn_url', $cdn_url );

        // Sync thumbnails.
        $metadata         = wp_get_attachment_metadata( $attachment_id );
        $metadata_updated = false;
        $thumb_files      = array();
        $synced_files     = array(); // Original size filename => first size name and its CDN URL.
        $upload_error     = null;

        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            $upload_dir = dirname( $main_file );

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                // Sizes with the same dimensions share one file. Reuse the first one's
                // result: a converted PNG no longer exists under its old name.
                if ( isset( $synced_files[ $size_data['file'] ] ) ) {
                    list( $first_size, $thumb_cdn_url ) = $synced_files[ $size_data['file'] ];

                    foreach ( array( 'file', 'mime-type', 'width', 'height' ) as $key ) {
                        if ( isset( $metadata['sizes'][ $first_size ][ $key ] ) ) {
                            $metadata['sizes'][ $size_name ][ $key ] = $metadata['sizes'][ $first_size ][ $key ];
                        }
                    }

                    if ( ! is_wp_error( $thumb_cdn_url ) ) {
                        update_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, $thumb_cdn_url );
                    }
                    continue;
                }

                $thumb_file = $upload_dir . '/' . $size_data['file'];

                if ( ! file_exists( $thumb_file ) ) {
                    continue;
                }

                // Track thumbnail files for potential deletion.
                $thumb_files[]   = $thumb_file;
                $thumb_converted = false;

                // Process thumbnail if resize option is enabled.
                if ( $resize_before_sync && bunny_net_offload_gelform()->image_processor->is_processable_image( $thumb_file ) ) {
                    $processed = bunny_net_offload_gelform()->image_processor->process( $thumb_file );

                    // Update thumbnail dimensions and path in metadata if processed.
                    if ( ! is_wp_error( $processed ) ) {
                        // If path changed (PNG to JPEG), update metadata filename and tracking.
                        if ( $processed !== $thumb_file ) {
                            $this->update_content_references( basename( $thumb_file ), basename( $processed ) );
                            $metadata['sizes'][ $size_name ]['file']      = basename( $processed );
                            $metadata['sizes'][ $size_name ]['mime-type'] = 'image/jpeg';
                            $thumb_files   = array_diff( $thumb_files, array( $thumb_file ) );
                            $thumb_files[] = $processed;
                            $thumb_file    = $processed;

                            $thumb_converted = true;
                        }

                        $thumb_size = wp_getimagesize( $thumb_file );
                        if ( $thumb_size ) {
                            $metadata['sizes'][ $size_name ]['width']  = $thumb_size[0];
                            $metadata['sizes'][ $size_name ]['height'] = $thumb_size[1];
                        }
                        $metadata_updated = true;
                    }
                }

                $thumb_remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $thumb_file );
                $thumb_cdn_url     = bunny_net_offload_gelform()->storage->upload( $thumb_file, $thumb_remote_path );

                if ( ! is_wp_error( $thumb_cdn_url ) ) {
                    update_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, $thumb_cdn_url );
                } elseif ( ! $keep_local_files || $thumb_converted || $is_retry ) {
                    // With local files kept, an old copy usually remains on the CDN. Not so
                    // for a file converted just now, or in the failed sync being retried.
                    $upload_error = $thumb_cdn_url;
                }

                $synced_files[ $size_data['file'] ] = array( $size_name, $thumb_cdn_url );
            }
        }

        // Save updated metadata if thumbnails were resized.
        if ( $metadata_updated ) {
            wp_update_attachment_metadata( $attachment_id, $metadata );
        }

        if ( $was_uploaded ) {
            $this->purge_attachment_cache( $main_file, $metadata );
        }

        // Delete nothing unless the main file and every thumbnail were uploaded.
        // Keeping the whole set makes a retry possible: without the main file, the
        // next sync would stop at "file_not_found" and strand whatever failed here.
        if ( $upload_error ) {
            delete_post_meta( $attachment_id, '_bnog_synced' );
            return $upload_error;
        }

        update_post_meta( $attachment_id, '_bnog_synced', true );

        // Delete local files if keep_local_files is disabled.
        if ( ! $keep_local_files ) {
            // Delete main file (may be -scaled version).
            if ( file_exists( $main_file ) ) {
                wp_delete_file( $main_file );
            }

            // The full-size original of a -scaled image (original_image) is not
            // uploaded here, so it stays on disk. That also keeps its filename reserved.

            // Delete thumbnail files.
            foreach ( $thumb_files as $thumb_file ) {
                if ( file_exists( $thumb_file ) ) {
                    wp_delete_file( $thumb_file );
                }
            }

            bunny_net_offload_gelform()->log(
                sprintf( 'Deleted local files for attachment %d after CDN sync.', $attachment_id ),
                'info'
            );
        }

        return true;
    }

    /**
     * Update attachment metadata with new dimensions after resize.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $file_path     Path to the resized file.
     */
    private function update_attachment_dimensions( $attachment_id, $file_path ) {
        if ( ! file_exists( $file_path ) ) {
            return;
        }

        // Get new dimensions from file.
        $image_size = wp_getimagesize( $file_path );

        if ( ! $image_size ) {
            return;
        }

        $new_width  = $image_size[0];
        $new_height = $image_size[1];

        // Get current metadata.
        $metadata = wp_get_attachment_metadata( $attachment_id );

        if ( ! is_array( $metadata ) ) {
            $metadata = array();
        }

        // Update dimensions.
        $metadata['width']  = $new_width;
        $metadata['height'] = $new_height;

        // Update the metadata in database.
        wp_update_attachment_metadata( $attachment_id, $metadata );

        bunny_net_offload_gelform()->log(
            sprintf(
                'Updated attachment %d metadata: %dx%d',
                $attachment_id,
                $new_width,
                $new_height
            ),
            'info'
        );
    }

    /**
     * Update filename references in post content when a file is renamed (e.g. PNG to JPEG).
     *
     * Replaces old filename with new filename in post_content across all posts.
     * Only matches the filename portion to avoid partial URL mismatches.
     *
     * @param string $old_basename Old filename (e.g. "image.png").
     * @param string $new_basename New filename (e.g. "image.jpg").
     */
    private function update_content_references( $old_basename, $new_basename ) {
        if ( $old_basename === $new_basename ) {
            return;
        }

        global $wpdb;

        $like = '%' . $wpdb->esc_like( $old_basename ) . '%';

        // Find the affected posts once, update exactly those, and clear their
        // object cache: the raw UPDATE bypasses WordPress, and a persistent object
        // cache would otherwise keep serving the old content. (A leading-wildcard
        // LIKE can't use an index, so it runs only once.)
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $post_ids = array_map(
            'intval',
            $wpdb->get_col(
                $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s", $like )
            )
        );
        $updated  = 0;

        if ( ! empty( $post_ids ) ) {
            $ids_sql = implode( ',', $post_ids );

            // $ids_sql is integers only, cast above.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE ID IN ({$ids_sql})",
                    $old_basename,
                    $new_basename
                )
            );

            foreach ( $post_ids as $post_id ) {
                clean_post_cache( $post_id );
            }
        }

        // Update postmeta values safely — avoid SQL REPLACE() on serialized data
        // which would corrupt serialization string lengths.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $meta_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_value LIKE %s AND meta_key NOT LIKE %s",
                $like,
                '_bnog_%'
            ),
            ARRAY_A
        );

        if ( ! empty( $meta_rows ) ) {
            foreach ( $meta_rows as $meta_row ) {
                $meta_id      = isset( $meta_row['meta_id'] ) ? (int) $meta_row['meta_id'] : 0;
                $raw_value    = isset( $meta_row['meta_value'] ) ? $meta_row['meta_value'] : '';
                $unserialized = maybe_unserialize( $raw_value );

                // Skip complex structures (arrays/objects) to avoid corrupting serialized data.
                if ( is_array( $unserialized ) || is_object( $unserialized ) ) {
                    continue;
                }

                $original_string = (string) $unserialized;
                $updated_string  = str_replace( $old_basename, $new_basename, $original_string );

                if ( $updated_string === $original_string ) {
                    continue;
                }

                // Goes through the metadata API: serializes, clears the meta cache,
                // and fires updated_post_meta. Unlike update_post_meta(), it does
                // not unslash, so the value is passed as-is.
                update_metadata_by_mid( 'post', $meta_id, $updated_string );
            }
        }

        if ( $updated && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( sprintf( '[Bunny.net Offload] Updated %d post(s) referencing %s -> %s', $updated, $old_basename, $new_basename ) );
        }
    }

    /**
     * AJAX handler for syncing existing media.
     */
    public function ajax_sync_media() {
        // Verify nonce with proper JSON error response.
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'bnog_admin_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'bunny-net-offload-gelform' ) ) );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bunny-net-offload-gelform' ) ) );
        }

        // Get resize option.
        $resize_before_sync = ! empty( $_POST['resize_before_sync'] );

        // Check if we should sync all files or just images.
        $config   = bunny_net_offload_gelform()->get_config();
        $sync_all = ! empty( $config['sync_all_files'] );

        // Get unsynced attachment IDs using direct SQL for better memory efficiency.
        global $wpdb;

        if ( $sync_all ) {
            // Get all unsynced attachments.
            $attachments = $wpdb->get_col(
                "SELECT p.ID FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_bnog_synced'
                WHERE p.post_type = 'attachment'
                AND p.post_status = 'inherit'
                AND pm.meta_id IS NULL"
            );
        } else {
            // Get only unsynced image attachments.
            $attachments = $wpdb->get_col(
                "SELECT p.ID FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_bnog_synced'
                WHERE p.post_type = 'attachment'
                AND p.post_status = 'inherit'
                AND p.post_mime_type LIKE 'image/%'
                AND pm.meta_id IS NULL"
            );
        }

        // Convert to integers.
        $attachments = array_map( 'intval', $attachments );

        if ( empty( $attachments ) ) {
            $already_synced_message = $sync_all
                ? __( 'All files are already synced.', 'bunny-net-offload-gelform' )
                : __( 'All images are already synced.', 'bunny-net-offload-gelform' );

            wp_send_json_success(
                array(
                    'message' => $already_synced_message,
                    'total'   => 0,
                )
            );
        }

        // Store sync status including resize option.
        update_option(
            'bnog_sync_status',
            array(
                'total'              => count( $attachments ),
                'processed'          => 0,
                'errors'             => 0,
                'running'            => true,
                'started'            => time(),
                'resize_before_sync' => $resize_before_sync,
            )
        );

        // Add all to queue.
        $queue = $attachments;
        update_option( self::QUEUE_OPTION, $queue );

        // Trigger immediate processing.
        wp_schedule_single_event( time(), 'bnog_process_queue' );

        if ( $sync_all ) {
            $message = $resize_before_sync
                ? __( 'Syncing %d files with image resizing. This will happen in the background.', 'bunny-net-offload-gelform' )
                : __( 'Syncing %d files. This will happen in the background.', 'bunny-net-offload-gelform' );
        } else {
            $message = $resize_before_sync
                ? __( 'Syncing %d images with resizing. This will happen in the background.', 'bunny-net-offload-gelform' )
                : __( 'Syncing %d images. This will happen in the background.', 'bunny-net-offload-gelform' );
        }

        wp_send_json_success(
            array(
                'message' => sprintf(
                    /* translators: %d: number of files */
                    $message,
                    count( $attachments )
                ),
                'total'   => count( $attachments ),
            )
        );
    }

    /**
     * AJAX handler to get sync status.
     */
    public function ajax_get_sync_status() {
        // Verify nonce with proper JSON error response.
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'bnog_admin_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'bunny-net-offload-gelform' ) ) );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bunny-net-offload-gelform' ) ) );
        }

        $status = get_option( 'bnog_sync_status', array() );
        $queue  = get_option( self::QUEUE_OPTION, array() );

        // Calculate processed count.
        $total     = isset( $status['total'] ) ? $status['total'] : 0;
        $remaining = count( $queue );
        $processed = $total - $remaining;

        // Count total synced.
        $synced_count = $this->get_synced_count();

        wp_send_json_success(
            array(
                'total'        => $total,
                'processed'    => $processed,
                'remaining'    => $remaining,
                'synced_count' => $synced_count,
                'running'      => ! empty( $status['running'] ) && $remaining > 0,
            )
        );
    }

    /**
     * AJAX handler to cancel sync.
     */
    public function ajax_cancel_sync() {
        // Verify nonce with proper JSON error response.
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'bnog_admin_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'bunny-net-offload-gelform' ) ) );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bunny-net-offload-gelform' ) ) );
        }

        // Clear queue.
        delete_option( self::QUEUE_OPTION );

        // Update status.
        $status            = $this->get_fresh_option( self::STATUS_OPTION );
        $status['running'] = false;
        update_option( self::STATUS_OPTION, $status, false );

        wp_send_json_success( array( 'message' => __( 'Sync cancelled.', 'bunny-net-offload-gelform' ) ) );
    }

    /**
     * Get count of synced files.
     *
     * @return int
     */
    public function get_synced_count() {
        global $wpdb;

        $count = $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_bnog_synced'"
        );

        return intval( $count );
    }

    /**
     * Get count of unsynced files.
     *
     * Uses direct SQL query for better performance on large media libraries.
     *
     * @return int
     */
    public function get_unsynced_count() {
        global $wpdb;

        // Check if we should count all files or just images.
        $config   = bunny_net_offload_gelform()->get_config();
        $sync_all = ! empty( $config['sync_all_files'] );

        // Build query to count attachments without _bnog_synced meta.
        if ( $sync_all ) {
            // Count all attachments not synced.
            $count = $wpdb->get_var(
                "SELECT COUNT(p.ID) FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_bnog_synced'
                WHERE p.post_type = 'attachment'
                AND p.post_status = 'inherit'
                AND pm.meta_id IS NULL"
            );
        } else {
            // Count only image attachments not synced.
            $count = $wpdb->get_var(
                "SELECT COUNT(p.ID) FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_bnog_synced'
                WHERE p.post_type = 'attachment'
                AND p.post_status = 'inherit'
                AND p.post_mime_type LIKE 'image/%'
                AND pm.meta_id IS NULL"
            );
        }

        return intval( $count );
    }

    /**
     * Get total image count.
     *
     * @return int
     */
    public function get_total_image_count() {
        $count = wp_count_posts( 'attachment' );
        $total = 0;

        // Get image mime types.
        $args = array(
            'post_type'      => 'attachment',
            'post_mime_type' => 'image',
            'post_status'    => 'inherit',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        );

        $attachments = get_posts( $args );

        return count( $attachments );
    }
}

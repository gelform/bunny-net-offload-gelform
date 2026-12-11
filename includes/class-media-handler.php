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
     * How long to wait for WordPress, or the browser, to finish a new upload's sizes, in seconds.
     *
     * @var int
     */
    const NEW_IMAGE_WAIT = 600;

    /**
     * How many errors in a row pause the sync.
     *
     * @var int
     */
    const MAX_ERRORS = 50;

    /**
     * Post meta: timestamp until which the sync leaves an attachment alone, because files
     * may still be made from its main file.
     *
     * @var string
     */
    const WAIT_META = '_bnog_wait_until';

    /**
     * Post meta: name of the main file uploaded before the browser finished processing it.
     * If another main file replaces it, it must not stay on the CDN: it is the unprocessed
     * original, possibly with the location where a photo was taken.
     *
     * @var string
     */
    const EARLY_UPLOAD_META = '_bnog_early_upload';

    /**
     * Post meta, one row per file: path in the uploads folder of a size that failed to
     * upload. Visitors get the local copy until a sync succeeds, see BNOG_URL_Rewriter.
     *
     * @var string
     */
    const FAILED_FILE_META = '_bnog_failed_file';

    /**
     * Post meta, one row per file: a size that was served from this server while it failed
     * to upload. Pages cached in that time still link to it, so it isn't deleted with the
     * other local files until 'until' (timestamp). 'file' is its path in the uploads folder.
     * See expire_kept_files().
     *
     * @var string
     */
    const KEPT_FILE_META = '_bnog_kept_file';

    /**
     * How long a kept file stays, in seconds, unless the bnog_kept_file_lifetime filter says otherwise.
     *
     * @var int
     */
    const KEPT_FILE_LIFETIME = 30 * DAY_IN_SECONDS;

    /**
     * Post meta: changes whenever an attachment's files change. A sync that started before
     * then must not mark the attachment as synced, or delete local files.
     *
     * @var string
     */
    const FILES_VERSION_META = '_bnog_files_version';

    /**
     * Post meta, one row per file: a file saved under a new name, such as a PNG converted
     * to JPEG or an image the site maps to another format. Named for the PNGs it was first
     * used for. Holds the names of the 'old' and 'new' file, and the 'hash' of the old one.
     *
     * While references are updated, the old file stays, so nothing breaks if PHP is killed.
     * Then the local copy is deleted, and the CDN copy is due for deletion at 'delete_after'
     * (see delete_replaced_files()). It is 'kept' if something still needs it.
     *
     * @var string
     */
    const CONVERTED_PNG_META = '_bnog_converted_png';

    /**
     * Cron hook that deletes the CDN copies of replaced files once they are due.
     *
     * @var string
     */
    const DELETE_REPLACED_HOOK = 'bnog_delete_replaced_files';

    /**
     * Error code if the references to a file saved under a new name could not be searched.
     *
     * @var string
     */
    const REFERENCES_NOT_UPDATED = 'bnog_references_not_updated';

    /**
     * Error code added to a failed sync that did upload some files.
     *
     * @var string
     */
    const PARTLY_UPLOADED = 'bnog_partly_uploaded';

    /**
     * Error code, and _bnog_sync_skipped reason, if a file was found under the other Unicode
     * form of its name, but another attachment uses the stored name.
     *
     * @var string
     */
    const NAME_IN_USE = 'bnog_name_in_use';

    /**
     * Error code if an attachment's files changed during its sync. Not a failed attempt:
     * the queue syncs it again.
     *
     * @var string
     */
    const FILES_CHANGED = 'bnog_files_changed';

    /**
     * Metadata keys naming the video an animated GIF was converted to in the browser, and
     * its poster image (WP 7.1+). Their URLs are built from the folder of the GIF's URL.
     *
     * @var string[]
     */
    const COMPANION_KEYS = array( 'animated_video', 'animated_video_poster' );

    /**
     * Attachments created in this request whose sizes will be made and sent by the browser.
     *
     * @var array Attachment IDs as keys.
     */
    private $browser_uploads = array();

    /**
     * Where WordPress is in making a PDF's preview: true once it decided to make one,
     * then the path of the PDF once it opens it, until it asks for the preview's name.
     *
     * @var bool|string|null
     */
    private $pdf_preview = null;

    /**
     * How many syncs are running in this request. They change files themselves (resizing,
     * PNG-to-JPEG) and upload the result, so that doesn't make an attachment unsynced.
     *
     * @var int
     */
    private $syncing = 0;

    /**
     * Files that process_thumbnails() just uploaded, per attachment ID, as returned by
     * get_files_in_metadata(). WordPress saves the metadata naming them only afterwards.
     *
     * @var array[]
     */
    private $just_uploaded = array();

    /**
     * Regex: a path separator in a stored reference, also JSON-escaped (\/) or URL-encoded (%2F).
     *
     * @var string
     */
    const REFERENCE_SLASH = '(?:[\\\\/]|%5[Cc]|%2[Ff])+';

    /**
     * Regex: a hyphen in a stored reference. Block attributes store "--" as \u002d\u002d.
     *
     * @var string
     */
    const REFERENCE_HYPHEN = '(?:-|\\\\u002[Dd])';

    /**
     * Constructor.
     */
    public function __construct() {
        // Hook into upload process.
        add_filter( 'wp_handle_upload', array( $this, 'handle_upload' ), 10, 2 );

        // Keep new uploads off filenames that exist only on the CDN. Runs late so
        // it checks the name other plugins settled on.
        add_filter( 'wp_unique_filename', array( $this, 'avoid_offloaded_filename' ), 99, 6 );
        add_filter( 'fallback_intermediate_image_sizes', array( $this, 'start_pdf_preview' ), PHP_INT_MAX );
        add_filter( 'image_editor_output_format', array( $this, 'note_pdf_preview_source' ), 10, 3 );
        add_filter( 'wp_generate_attachment_metadata', array( $this, 'end_pdf_preview' ), 1 );

        // Hook into attachment creation.
        add_action( 'add_attachment', array( $this, 'process_attachment' ), 10, 1 );

        // Recognise uploads processed in the browser (WP 7.1+), and finish abandoned ones.
        add_action( 'rest_after_insert_attachment', array( $this, 'detect_browser_upload' ), 10, 2 );
        add_action( 'added_post_meta', array( $this, 'extend_wait_on_sideload' ), 10, 3 );
        add_action( 'bnog_finish_browser_upload', array( $this, 'finish_browser_upload' ) );

        // Process intermediate sizes.
        add_filter( 'wp_generate_attachment_metadata', array( $this, 'process_thumbnails' ), 10, 3 );

        // An attachment whose files change no longer counts as synced, so that nothing
        // deletes the new files before they are uploaded. Before the files are written
        // where core has a hook for that (editing, regenerating), otherwise when they are
        // recorded. Late, to see what other plugins made of the values.
        add_filter( 'wp_save_image_editor_file', array( $this, 'before_image_edit_saved' ), 99, 5 );
        add_filter( 'big_image_size_threshold', array( $this, 'before_sizes_made' ), 99, 4 );
        add_filter( 'update_attached_file', array( $this, 'on_attached_file_update' ), 99, 2 );
        add_filter( 'wp_update_attachment_metadata', array( $this, 'on_metadata_update' ), 99, 2 );

        // Handle attachment deletion.
        add_action( 'delete_attachment', array( $this, 'handle_delete' ), 10, 1 );

        // Background processing cron.
        add_action( 'bnog_process_queue', array( $this, 'process_queue' ) );
        add_action( 'bnog_process_delete_local_queue', array( $this, 'process_delete_local_queue' ) );
        add_action( self::DELETE_REPLACED_HOOK, array( $this, 'delete_replaced_files' ) );
        add_action( 'init', array( $this, 'ensure_cleanup_scheduled' ) );
        add_action( 'bnog_expire_kept_files', array( $this, 'expire_kept_files' ) );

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
                $upload['type'] = wp_check_filetype( $processed, wp_get_mime_types() )['type'];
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
        // Only the first name asked for after opening the PDF can be its preview.
        $pdf               = is_string( $this->pdf_preview ) ? $this->pdf_preview : '';
        $this->pdf_preview = null;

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
        $taken      = $this->get_attachment_filenames( substr( $full_dir, strlen( $base_dir ) ), $stem, $pdf );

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
     * Note that WordPress is about to make a PDF's preview.
     *
     * wp_generate_attachment_metadata() applies this filter for PDFs only, then opens
     * the PDF and asks wp_unique_filename() for report-pdf.jpg, without saying for
     * which attachment. The PDF's own preview must not count as taken there, or every
     * regeneration would rename it.
     *
     * The REST API applies this filter too, to list missing sizes, so only count it
     * from wp_generate_attachment_metadata(). Core offers no hook at its start.
     *
     * @param string[] $sizes Image size names.
     * @return string[] Unchanged.
     */
    public function start_pdf_preview( $sizes ) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
        $callers = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' );

        $this->pdf_preview = in_array( 'wp_generate_attachment_metadata', $callers, true ) ? true : null;

        return $sizes;
    }

    /**
     * Remember which PDF WordPress opens to make its preview.
     *
     * @param array  $formats   Output format mapping.
     * @param string $filename  Path of the file being opened.
     * @param string $mime_type Its MIME type.
     * @return array Unchanged.
     */
    public function note_pdf_preview_source( $formats, $filename, $mime_type ) {
        if ( true === $this->pdf_preview && 'application/pdf' === $mime_type && is_string( $filename ) ) {
            $this->pdf_preview = wp_normalize_path( $filename );
        }

        return $formats;
    }

    /**
     * Forget the PDF if WordPress couldn't open it and so never asked for a preview name.
     *
     * @param array $metadata Attachment metadata.
     * @return array Unchanged.
     */
    public function end_pdf_preview( $metadata ) {
        $this->pdf_preview = null;

        return $metadata;
    }

    /**
     * Check whether another attachment uses this file name, or one derived from it, on disk or only on the CDN.
     *
     * For files that are renamed after they were written. Unlike wp_unique_filename(),
     * the files of the attachment being changed don't count.
     *
     * @param string $file_path     Absolute path.
     * @param int    $attachment_id Attachment whose own files don't count, or 0.
     * @return bool
     */
    public function is_attachment_filename( $file_path, $attachment_id = 0 ) {
        $base_dir = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
        $dir      = trailingslashit( wp_normalize_path( dirname( $file_path ) ) );
        $name     = wp_basename( $file_path );
        $dot      = strrpos( $name, '.' );

        if ( 0 !== strpos( $dir, $base_dir ) || ! $dot ) {
            return false;
        }

        $taken = $this->get_attachment_filenames( substr( $dir, strlen( $base_dir ) ), substr( $name, 0, $dot ), '', $attachment_id );

        return isset( $taken[ strtolower( $name ) ] );
    }

    /**
     * Get the filenames used by attachments in a folder that could clash with a name.
     *
     * Covers every numbered variant of the name at once.
     *
     * @param string $subdir  Folder relative to uploads, with trailing slash (empty for uploads itself).
     * @param string $stem    Filename without number and extension.
     * @param string $pdf     Normalized path of a PDF whose preview WordPress is making, or empty.
     * @param int    $exclude Attachment whose files don't count, or 0.
     * @return array Lowercase filenames as keys.
     */
    private function get_attachment_filenames( $subdir, $stem, $pdf = '', $exclude = 0 ) {
        global $wpdb;

        // photo-300x200 can be a generated size of photo.jpg.
        $root   = preg_replace( '/-\d+x\d+(?:-\d+)?$/', '', $stem );
        $path   = $wpdb->esc_like( $subdir . $root );
        $where  = array( 'pm.meta_value = %s', 'pm.meta_value LIKE %s', 'pm.meta_value LIKE %s' );
        $values = array( $subdir . $root, $path . '.%', $path . '-%' );

        // Some files are named after their attachment's main file plus a suffix: report.pdf
        // has the preview report-pdf.jpg, an animated GIF can have a poster like
        // anim-poster.jpg. So also find main files named like the start of the name.
        $prefix = $root;
        $hyphen = strrpos( $prefix, '-' );
        while ( $hyphen ) {
            $prefix   = substr( $prefix, 0, $hyphen );
            $where[]  = 'pm.meta_value LIKE %s';
            $values[] = $wpdb->esc_like( $subdir . $prefix ) . '.%';
            $hyphen   = strrpos( $prefix, '-' );
        }

        // Joining posts ignores meta left behind by deleted attachments. Any status
        // counts: a trashed attachment still owns its files.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
                WHERE pm.meta_key = '_wp_attached_file' AND ( " . implode( ' OR ', $where ) . ' )',
                $values
            )
        );

        $files   = array();
        $uploads = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );

        foreach ( (array) $rows as $row ) {
            $file = substr( $row->meta_value, strlen( $subdir ) );

            // Skip files in subfolders.
            if ( false !== strpos( $file, '/' ) || (int) $row->post_id === (int) $exclude ) {
                continue;
            }

            // The names of the PDF whose preview this is (and of attachments sharing its file).
            if ( $pdf && $pdf === $uploads . $row->meta_value && pathinfo( $file, PATHINFO_FILENAME ) . '-pdf' === $stem ) {
                continue;
            }

            $files[ (int) $row->post_id ] = $file;
        }

        $taken = $this->reserve_filenames( $files, $stem );

        // The main file doesn't tell every name: after PNG-to-JPEG conversion,
        // photo.jpg can still have a photo-300x300.png size or a photo.png original,
        // and a replaced photo.png may still be on the CDN.
        // Read in chunks, since a common name can match much of a large library.
        foreach ( array_chunk( array_keys( $files ), 1000 ) as $post_ids ) {
            $ids_sql = implode( ',', $post_ids );

            // $ids_sql is integers only, cast above.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $values = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->postmeta}
                    WHERE post_id IN ({$ids_sql}) AND meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes', %s ) AND meta_value LIKE %s",
                    self::CONVERTED_PNG_META,
                    '%"' . $wpdb->esc_like( $stem ) . '%'
                )
            );

            $names = array();

            foreach ( $values as $value ) {
                $value = maybe_unserialize( $value );
                $names = array_merge( $names, isset( $value['old'] ) ? array( $value['old'] ) : $this->get_filenames_in_metadata( $value ) );
            }

            $taken = $this->reserve_filenames( $names, $stem, $taken );
        }

        return $taken;
    }

    /**
     * Get the filenames in attachment metadata or backup sizes, except the main file.
     *
     * @param mixed $value Unserialized _wp_attachment_metadata or _wp_attachment_backup_sizes.
     * @return string[]
     */
    public function get_filenames_in_metadata( $value ) {
        if ( ! is_array( $value ) ) {
            return array();
        }

        // Backup sizes are a plain list of sizes; metadata keeps them under 'sizes'.
        $sizes = isset( $value['sizes'] ) && is_array( $value['sizes'] ) ? $value['sizes'] : $value;
        $names = array_column( $sizes, 'file' );

        foreach ( array_merge( array( 'original_image' ), self::COMPANION_KEYS ) as $key ) {
            if ( ! empty( $value[ $key ] ) ) {
                $names[] = $value[ $key ];
            }
        }

        return array_filter( $names, 'is_string' );
    }

    /**
     * Find out which files of an attachment other attachments use too.
     *
     * They can share sizes without sharing the main file: editing an image gives it a
     * new main file, while its translations keep the old one.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string[] $names         Filenames in the attachment's folder.
     * @return string[] The names another attachment in that folder uses.
     */
    public function get_filenames_used_elsewhere( $attachment_id, $names ) {
        $users = $this->get_attachments_using_files( $attachment_id, $names );

        // Callers delete what is unused, so assume the worst if the search failed.
        if ( null === $users ) {
            return array_values( $names );
        }

        return array_intersect( array_values( $names ), array_merge( array(), ...array_values( $users ) ) );
    }

    /**
     * Find the other attachments that use any of an attachment's files.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string[] $names         Filenames in the attachment's folder.
     * @return array|null Lists of the names each one uses, by attachment ID, or null if the search failed.
     */
    private function get_attachments_using_files( $attachment_id, $names ) {
        global $wpdb;

        $names  = array_values( $names );
        $folder = dirname( get_post_meta( $attachment_id, '_wp_attached_file', true ) );
        $prefix = '.' === $folder ? '' : $folder . '/';

        // The folder can hold tens of thousands of attachments, and comparing their metadata
        // by Unicode rules takes seconds. Compare bytes instead, unless the database uses
        // another charset and so stores other bytes than PHP has.
        $same_bytes = 0 === strpos( (string) $wpdb->charset, 'utf8' ) && 0 === strpos( (string) $wpdb->get_col_charset( $wpdb->postmeta, 'meta_value' ), 'utf8' );
        $value      = $same_bytes ? 'CAST( m.meta_value AS BINARY )' : 'm.meta_value';

        // What all names start with rules out most rows at once. Not half a character,
        // which would make the query invalid.
        $start = $names[0];
        foreach ( $names as $name ) {
            while ( 0 !== strpos( $name, $start ) || ! preg_match( '//u', $start ) ) {
                $start = (string) substr( $start, 0, -1 );
                if ( '' === $start ) {
                    break 2;
                }
            }
        }

        // _wp_attached_file is a plain path. The other two are serialized, with names in quotes.
        $paths = array();
        $likes = array();
        foreach ( $names as $name ) {
            $paths[] = $prefix . $name;
            $likes[] = '%"' . $wpdb->esc_like( $name ) . '"%';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->query(
            $wpdb->prepare(
                "SELECT f.post_id, f.meta_value AS attached_file, m.meta_key, m.meta_value FROM {$wpdb->postmeta} f
                INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = 'attachment'
                INNER JOIN {$wpdb->postmeta} m ON m.post_id = f.post_id AND m.meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' )
                WHERE f.meta_key = '_wp_attached_file' AND f.post_id <> %d AND f.meta_value LIKE %s
                AND ( {$value} IN ( " . implode( ', ', array_fill( 0, count( $paths ), '%s' ) ) . " )
                    OR ( {$value} LIKE %s AND ( " . implode( ' OR ', array_fill( 0, count( $likes ), "{$value} LIKE %s" ) ) . ' ) ) )',
                array_merge( array( $attachment_id, $wpdb->esc_like( $prefix ) . '%' ), $paths, array( '%"' . $wpdb->esc_like( $start ) . '%' ), $likes )
            )
        );

        // get_results() can't tell that the query failed: it returns an empty array then too.
        if ( false === $result ) {
            return null;
        }

        $users = array();

        foreach ( $wpdb->last_result as $row ) {
            // The same name in a subfolder is another file.
            if ( dirname( $row->attached_file ) !== $folder ) {
                continue;
            }

            $used = array_intersect(
                $names,
                '_wp_attached_file' === $row->meta_key
                    ? array( wp_basename( $row->meta_value ) )
                    : $this->get_filenames_in_metadata( maybe_unserialize( $row->meta_value ) )
            );

            if ( $used ) {
                $id           = (int) $row->post_id;
                $users[ $id ] = array_values( array_unique( array_merge( isset( $users[ $id ] ) ? $users[ $id ] : array(), $used ) ) );
            }
        }

        return $users;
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

        // Whatever its date: a sync running now must not delete the main file before
        // WordPress is done with it. process_thumbnails() ends the wait.
        $this->set_wait( $attachment_id, self::NEW_IMAGE_WAIT );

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
     * Remember that the browser will make the sizes of a new upload.
     *
     * WP 7.1+ then runs the wp_generate_attachment_metadata filter twice: right after
     * this action, without sizes, and from the finalize endpoint once the browser has
     * sent them. In between, a -scaled file can replace the main file, which then
     * becomes the full-size original.
     *
     * @param WP_Post         $attachment Attachment.
     * @param WP_REST_Request $request    Request.
     */
    public function detect_browser_upload( $attachment, $request ) {
        if ( false === $request['generate_sub_sizes'] ) {
            $this->browser_uploads[ $attachment->ID ] = true;
        }
    }

    /**
     * Give the browser more time after each file it sends for an attachment.
     *
     * @param int    $meta_id       Meta ID.
     * @param int    $attachment_id Attachment ID.
     * @param string $meta_key      Meta key. Core records each file under _wp_sideloaded_file.
     */
    public function extend_wait_on_sideload( $meta_id, $attachment_id, $meta_key ) {
        if ( '_wp_sideloaded_file' === $meta_key && bunny_net_offload_gelform()->is_configured() ) {
            $this->set_wait( $attachment_id, self::NEW_IMAGE_WAIT );
        }
    }

    /**
     * Offload a browser upload that was never finalized, e.g. because the tab was closed (cron job).
     *
     * @param int $attachment_id Attachment ID.
     */
    public function finish_browser_upload( $attachment_id ) {
        if ( ! bunny_net_offload_gelform()->is_configured() || 'attachment' !== get_post_type( $attachment_id ) || get_post_meta( $attachment_id, '_bnog_synced', true ) ) {
            return;
        }

        // The browser is still sending files, or finalized the upload just now.
        $wait_until = $this->get_wait_until( $attachment_id );
        if ( time() < $wait_until ) {
            wp_schedule_single_event( $wait_until, 'bnog_finish_browser_upload', array( $attachment_id ) );
            return;
        }

        // If this fails, the attachment stays unsynced for the next sync.
        $this->sync_attachment( $attachment_id );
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

        if ( ! $main_file ) {
            return $metadata;
        }

        // Skip non-images if sync_all_files is not enabled, unless the main file is on the
        // CDN already: then its sizes must follow.
        $storage = bunny_net_offload_gelform()->storage;
        $cdn_url = get_post_meta( $attachment_id, '_bnog_cdn_url', true );
        $offload = $cdn_url
            || bunny_net_offload_gelform()->get_config( 'sync_all_files' )
            || bunny_net_offload_gelform()->image_processor->is_processable_image( $main_file );

        // The sizes are still to come, with the finalize request. Upload the main file now,
        // since its URL already points at the CDN, but keep it here until then.
        if ( 'create' === $context && isset( $this->browser_uploads[ $attachment_id ] ) ) {
            $this->set_wait( $attachment_id, self::NEW_IMAGE_WAIT );

            if ( $offload ) {
                wp_schedule_single_event( time() + self::NEW_IMAGE_WAIT, 'bnog_finish_browser_upload', array( $attachment_id ) );
                update_post_meta( $attachment_id, self::EARLY_UPLOAD_META, wp_slash( wp_basename( $main_file ) ) );

                $cdn_url = $storage->upload( $main_file, $storage->path_to_remote_path( $main_file ) );
                if ( ! is_wp_error( $cdn_url ) ) {
                    update_post_meta( $attachment_id, '_bnog_cdn_url', $cdn_url );
                }
            }

            return $metadata;
        }

        // WordPress is done with the files, but saves this metadata only after the filter.
        // Until then, a sync would miss the new sizes. A successful upload ends the wait.
        $this->set_wait( $attachment_id, MINUTE_IN_SECONDS );

        if ( ! $offload ) {
            return $metadata;
        }

        // Regenerating an attachment that is already on the CDN (thumbnail regeneration,
        // in-place file replacement) overwrites objects at the same remote paths, so the
        // edge cache must be purged afterwards. Not for 'update': it normally just adds
        // missing sizes, and WP 7.1+ fires it for new uploads processed in the browser.
        // Known gap: wp_update_image_subsizes() rebuilds every size when the stored
        // metadata was empty, but has already saved the new metadata by the time this
        // filter runs, so that case can't be told apart here.
        //
        // _bnog_synced alone isn't enough: it stays unset when the main file failed to
        // upload but some sizes succeeded, so also look for _bnog_cdn_url(_{size}).
        $cdn_meta = preg_grep( '/^_bnog_(synced$|cdn_url)/', array_keys( (array) get_post_meta( $attachment_id ) ) );

        // Changes made while uploading, such as finishing a PNG conversion, are uploaded too.
        ++$this->syncing;
        try {
            $result = $this->upload_attachment_files( $attachment_id, $metadata, 'update' !== $context && ! empty( $cdn_meta ) );
        } finally {
            --$this->syncing;
        }
        // Uploaded and synced: nothing is left for the queue to do.
        if ( true === $result ) {
            $this->just_uploaded[ $attachment_id ] = $this->get_files_in_metadata( $metadata );
            $this->remove_from_queue( $attachment_id );
        }

        // The browser is done and kept the main file. A failed size doesn't change that.
        if ( 'skipped' !== $result && wp_basename( $main_file ) === get_post_meta( $attachment_id, self::EARLY_UPLOAD_META, true ) ) {
            delete_post_meta( $attachment_id, self::EARLY_UPLOAD_META );
        }

        return $metadata;
    }

    /**
     * Before the image editor writes a file (wp_save_image_editor_file filter).
     *
     * @param mixed           $override  Value to return instead of saving, passed through.
     * @param string          $filename  File to write.
     * @param WP_Image_Editor $image     Image editor.
     * @param string          $mime_type MIME type.
     * @param int             $post_id   Attachment ID.
     * @return mixed $override.
     */
    public function before_image_edit_saved( $override, $filename, $image, $mime_type, $post_id ) {
        // Making the other sizes can take long. Uploading them ends the wait.
        $this->files_changed( (int) $post_id, self::NEW_IMAGE_WAIT );

        return $override;
    }

    /**
     * Before WordPress writes the scaled image and sizes of an image, e.g. when its
     * thumbnails are regenerated or its file was replaced (big_image_size_threshold filter).
     *
     * @param int|false $threshold     Threshold, passed through.
     * @param array     $imagesize     Image dimensions.
     * @param string    $file          Image file.
     * @param int       $attachment_id Attachment ID.
     * @return int|false $threshold.
     */
    public function before_sizes_made( $threshold, $imagesize, $file, $attachment_id ) {
        // Scaling a huge image alone can take over a minute. Uploading the files ends the wait.
        if ( $attachment_id ) {
            $this->files_changed( (int) $attachment_id, self::NEW_IMAGE_WAIT );
        }

        return $threshold;
    }

    /**
     * When an attachment gets another main file (update_attached_file filter).
     *
     * @param string $file          New path of the main file.
     * @param int    $attachment_id Attachment ID.
     * @return string $file.
     */
    public function on_attached_file_update( $file, $attachment_id ) {
        if ( _wp_relative_upload_path( $file ) !== get_post_meta( $attachment_id, '_wp_attached_file', true ) ) {
            $this->files_changed( (int) $attachment_id );
        }

        return $file;
    }

    /**
     * When an attachment's metadata names files it didn't before, or other file sizes
     * (wp_update_attachment_metadata filter).
     *
     * Saving the metadata after a sync uploaded the files changes nothing.
     *
     * @param array|false $data          New metadata.
     * @param int         $attachment_id Attachment ID.
     * @return array|false $data.
     */
    public function on_metadata_update( $data, $attachment_id ) {
        $old_files = $this->get_files_in_metadata( wp_get_attachment_metadata( $attachment_id, true ) );
        if ( isset( $this->just_uploaded[ $attachment_id ] ) ) {
            $old_files = $this->just_uploaded[ $attachment_id ] + $old_files;
            unset( $this->just_uploaded[ $attachment_id ] );
        }

        foreach ( $this->get_files_in_metadata( $data ) as $name => $filesize ) {
            if ( ! array_key_exists( $name, $old_files ) || ( null !== $filesize && null !== $old_files[ $name ] && $filesize !== $old_files[ $name ] ) ) {
                $this->files_changed( (int) $attachment_id );
                break;
            }
        }

        return $data;
    }

    /**
     * Get the files that metadata names, except the full-size original, which isn't uploaded.
     *
     * @param array|false $metadata Attachment metadata.
     * @return array File names as keys, their sizes in bytes (or null if unknown) as values.
     */
    private function get_files_in_metadata( $metadata ) {
        $metadata = $this->add_companions_to_sizes( $metadata );
        $files    = array();

        if ( ! empty( $metadata['file'] ) && is_string( $metadata['file'] ) ) {
            $files[ wp_basename( $metadata['file'] ) ] = isset( $metadata['filesize'] ) ? (int) $metadata['filesize'] : null;
        }

        foreach ( $metadata['sizes'] as $size_data ) {
            if ( ! empty( $size_data['file'] ) && is_string( $size_data['file'] ) ) {
                $files[ $size_data['file'] ] = isset( $size_data['filesize'] ) ? (int) $size_data['filesize'] : null;
            }
        }

        return $files;
    }

    /**
     * Note that an attachment's files changed, or are about to.
     *
     * If it is on the CDN, it no longer counts as synced, and is synced again once
     * WordPress is done with it.
     *
     * @param int $attachment_id Attachment ID.
     * @param int $wait          Seconds the sync leaves it alone, for WordPress to finish.
     */
    private function files_changed( $attachment_id, $wait = MINUTE_IN_SECONDS ) {
        if ( $this->syncing || ! $attachment_id || ! bunny_net_offload_gelform()->is_configured() ) {
            return;
        }

        // Also for attachments that aren't synced yet: one may be in the middle of its sync.
        update_post_meta( $attachment_id, self::FILES_VERSION_META, wp_generate_uuid4() );

        if ( ! get_post_meta( $attachment_id, '_bnog_synced', true ) && ! get_post_meta( $attachment_id, '_bnog_cdn_url', true ) ) {
            return;
        }

        delete_post_meta( $attachment_id, '_bnog_synced' );

        // More files may follow, such as the other sizes. Never shorten a longer wait.
        if ( (int) get_post_meta( $attachment_id, self::WAIT_META, true ) < time() + $wait ) {
            $this->set_wait( $attachment_id, $wait );
        }

        $this->queue_for_sync( $attachment_id );
    }

    /**
     * Have the queue sync an attachment, as part of the running sync or a new one.
     *
     * Without that, nothing uploads files written by the image editor or by other plugins.
     * The queue job takes care of the wait, retries and overlapping runs.
     *
     * @param int $attachment_id Attachment ID.
     */
    private function queue_for_sync( $attachment_id ) {
        $status = $this->get_fresh_option( self::STATUS_OPTION );

        if ( ! empty( $status['running'] ) ) {
            if ( ! in_array( $attachment_id, $this->get_fresh_option( self::QUEUE_OPTION ), true ) ) {
                $this->add_to_queue( $attachment_id );
                $status['total'] = ( isset( $status['total'] ) ? (int) $status['total'] : 0 ) + 1;
                update_option( self::STATUS_OPTION, $status, false );
            }
            return;
        }

        // Earlier versions left every new upload in the queue, synced long since. A new sync
        // must not upload those again, or keep IDs of deleted attachments.
        $queue = array_values( array_unique( array_merge( $this->get_unsynced_in_queue(), array( $attachment_id ) ) ) );
        update_option( self::QUEUE_OPTION, $queue, false );

        // Too many errors: Bunny is probably down. The attachment waits for the next Start Sync.
        if ( ! empty( $status['paused_reason'] ) ) {
            return;
        }

        // Check Files must not run alongside a sync, see BNOG_Repair. It may also be what changed
        // the files. The next sync finds the attachment, as it isn't synced anymore.
        if ( ! empty( bunny_net_offload_gelform()->repair ) && bunny_net_offload_gelform()->repair->is_running() ) {
            return;
        }

        $new_status = array(
            'total'     => count( $queue ),
            'processed' => 0,
            'errors'    => 0,
            'running'   => true,
            'started'   => time(),
            'sync_id'   => wp_generate_uuid4(),
        );

        // The Status tab still lists what the last sync gave up on, until the next Start Sync.
        if ( ! empty( $status['gave_up'] ) ) {
            $new_status['gave_up'] = $status['gave_up'];
        }

        update_option( self::STATUS_OPTION, $new_status, false );
    }

    /**
     * Get the queued attachments that still exist and aren't synced.
     *
     * @return int[] Attachment IDs, in queue order.
     */
    private function get_unsynced_in_queue() {
        return array_values(
            array_filter(
                array_map( 'intval', $this->get_fresh_option( self::QUEUE_OPTION ) ),
                function ( $id ) {
                    return 'attachment' === get_post_type( $id ) && ! get_post_meta( $id, '_bnog_synced', true );
                }
            )
        );
    }

    /**
     * Get the current version of an attachment's files, also if another request changed it.
     *
     * @param int $attachment_id Attachment ID.
     * @return string
     */
    private function get_files_version( $attachment_id ) {
        wp_cache_delete( $attachment_id, 'post_meta' );

        return (string) get_post_meta( $attachment_id, self::FILES_VERSION_META, true );
    }

    /**
     * Get an error if an attachment's files changed since a sync started.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $version       Version of the files when the sync started.
     * @return WP_Error|null
     */
    private function check_files_unchanged( $attachment_id, $version ) {
        if ( $this->get_files_version( $attachment_id ) === $version ) {
            return null;
        }

        return new WP_Error( self::FILES_CHANGED, 'The files changed while they were uploaded.' );
    }

    /**
     * Leave out the files that must stay on this server, see KEPT_FILE_META.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string[] $files         Paths of local files.
     * @return string[] Paths of the files that may be deleted.
     */
    private function without_kept_files( $attachment_id, $files ) {
        // Attachments sharing the files, such as translations, delete them too.
        $kept = array();
        foreach ( array_merge( array( $attachment_id ), $this->get_attachments_sharing_file( $attachment_id ) ) as $id ) {
            $kept = array_merge( $kept, array_column( get_post_meta( $id, self::KEPT_FILE_META ), 'file' ) );
        }

        return array_filter(
            array_unique( $files ),
            function ( $file ) use ( $kept ) {
                return ! in_array( _wp_relative_upload_path( $file ), $kept, true );
            }
        );
    }

    /**
     * Make sure kept files are looked at once a day, while there are any.
     */
    public function schedule_kept_files_expiry() {
        if ( ! wp_next_scheduled( 'bnog_expire_kept_files' ) ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'bnog_expire_kept_files' );
        }
    }

    /**
     * Count the files kept on this server for cached pages.
     *
     * @return int
     */
    public function get_kept_file_count() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::KEPT_FILE_META ) );
    }

    /**
     * Stop keeping files whose time is up, or that are no longer sizes of their attachment (cron job).
     *
     * Whatever doesn't fit in the time available is done a few minutes later, from where it
     * stopped (bnog_kept_files_cursor: the last attachment ID looked at).
     */
    public function expire_kept_files() {
        global $wpdb;

        // Check Files may be recording failed files. Tomorrow will do.
        if ( $this->is_repair_running() ) {
            return;
        }

        // Often in the same cron request as process_queue() or delete_replaced_files(), so their
        // time counts too.
        $start  = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
        $budget = $this->get_time_budget();
        $cursor = (int) get_option( 'bnog_kept_files_cursor', 0 );

        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT 100", self::KEPT_FILE_META, $cursor ) );

            foreach ( array_map( 'intval', $ids ) as $attachment_id ) {
                // Go on in a few minutes, so a busy cron request (a sync) can't put this off for days.
                if ( microtime( true ) - $start >= $budget ) {
                    update_option( 'bnog_kept_files_cursor', $cursor, false );
                    wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'bnog_expire_kept_files' );
                    return;
                }

                $this->expire_attachment_kept_files( $attachment_id );
                $cursor = $attachment_id;
            }
        } while ( 100 === count( $ids ) );

        // All done: start from the beginning next time.
        delete_option( 'bnog_kept_files_cursor' );

        if ( ! $this->get_kept_file_count() ) {
            wp_clear_scheduled_hook( 'bnog_expire_kept_files' );
        }
    }

    /**
     * Stop keeping an attachment's files whose time is up, or that are no longer its sizes.
     *
     * With keep_local_files off they are deleted, once it is certain that nothing needs them.
     * Otherwise they stay, and a later run tries again.
     *
     * @param int $attachment_id Attachment ID.
     */
    private function expire_attachment_kept_files( $attachment_id ) {
        $listed     = array_keys( $this->get_files_in_metadata( wp_get_attachment_metadata( $attachment_id, true ) ) );
        $upload_dir = wp_get_upload_dir();

        foreach ( get_post_meta( $attachment_id, self::KEPT_FILE_META ) as $row ) {
            $name = wp_basename( $row['file'] );

            // Still a size, and pages cached in time may still link to it.
            if ( in_array( $name, $listed, true ) && time() < $row['until'] ) {
                continue;
            }

            $file   = $upload_dir['basedir'] . '/' . $row['file'];
            $delete = file_exists( $file ) && ! bunny_net_offload_gelform()->get_config( 'keep_local_files' );

            if ( $delete ) {
                // The checks take a while (a request to the CDN). Anything that changed in the
                // meantime, such as a new failed upload of this size, must keep the file.
                $owners   = array_merge( array( $attachment_id ), $this->get_attachments_sharing_file( $attachment_id ) );
                $versions = array_map( array( $this, 'get_files_version' ), $owners );
                $safe     = $this->may_delete_kept_file( $attachment_id, $file );

                // Not now: the attachment may be syncing, or Bunny may be unreachable.
                if ( null === $safe || ( $safe && ! $this->is_kept_file_unchanged( $owners, $versions, $row['file'] ) ) ) {
                    continue;
                }
                if ( $safe ) {
                    wp_delete_file( $file );
                }
            }

            delete_post_meta( $attachment_id, self::KEPT_FILE_META, wp_slash( $row ) );
        }
    }

    /**
     * Whether visitors may get a file from this server: it is kept for cached pages, or it
     * failed to upload and is served locally now, for an attachment or one sharing its files.
     *
     * Such a file stays when it is replaced by one with a new name, such as a converted PNG.
     * After a failed upload, set_failed_files() then keeps it once the new file is uploaded.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $file          Local path.
     * @return bool
     */
    private function is_served_locally( $attachment_id, $file ) {
        $relative = _wp_relative_upload_path( $file );

        foreach ( array_merge( array( $attachment_id ), $this->get_attachments_sharing_file( $attachment_id ) ) as $id ) {
            if ( in_array( $relative, get_post_meta( $id, self::FAILED_FILE_META ), true ) ) {
                return true;
            }
            foreach ( get_post_meta( $id, self::KEPT_FILE_META ) as $row ) {
                if ( $row['file'] === $relative && time() < $row['until'] ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the attachments with a kept file are still synced, without changes since
     * their versions were read, and without a failed upload of the file.
     *
     * @param int[]    $owners   Attachment IDs.
     * @param string[] $versions Their files versions, in the same order.
     * @param string   $file     Path of the file in the uploads folder.
     * @return bool
     */
    private function is_kept_file_unchanged( $owners, $versions, $file ) {
        foreach ( $owners as $key => $id ) {
            if ( ! $this->is_still_synced( $id )
                || $this->get_files_version( $id ) !== $versions[ $key ]
                || in_array( $file, get_post_meta( $id, self::FAILED_FILE_META ), true )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a kept file can be deleted now that it is no longer kept.
     *
     * @param int    $attachment_id Attachment the file is kept for.
     * @param string $file          Local path.
     * @return bool|null True if it may be deleted, false if it must stay, null to ask again later.
     */
    private function may_delete_kept_file( $attachment_id, $file ) {
        $name = wp_basename( $file );

        // Waiting for a sync, which deletes it after the upload anyway, or uploads it again.
        if ( ! $this->is_still_synced( $attachment_id ) || in_array( _wp_relative_upload_path( $file ), get_post_meta( $attachment_id, self::FAILED_FILE_META ), true ) ) {
            return null;
        }

        // "Restore image" after editing needs it.
        if ( in_array( $name, $this->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) ), true ) ) {
            return false;
        }

        // A file saved under a new name: its record decides, see delete_replaced_files().
        foreach ( array_merge( array( $attachment_id ), $this->get_attachments_sharing_file( $attachment_id ) ) as $id ) {
            if ( wp_list_filter( get_post_meta( $id, self::CONVERTED_PNG_META ), array( 'old' => $name ) ) ) {
                return false;
            }
        }

        // Other attachments may need it. Attachments sharing the files (translations) are
        // fine once they are synced too, unless they keep it themselves.
        $users = $this->get_attachments_using_files( $attachment_id, array( $name ) );
        if ( null === $users ) {
            return null;
        }
        $sharing = $this->get_attachments_sharing_file( $attachment_id );
        foreach ( array_keys( $users ) as $user_id ) {
            if ( ! in_array( (int) $user_id, $sharing, true ) ) {
                return false;
            }
            if ( ! $this->is_still_synced( $user_id ) ) {
                return null;
            }
            foreach ( get_post_meta( $user_id, self::KEPT_FILE_META ) as $row ) {
                if ( $row['file'] === _wp_relative_upload_path( $file ) && time() < $row['until'] ) {
                    return null;
                }
            }
        }

        // Without a copy on the CDN this is the only one. exists() can't tell that from an
        // outage, so ask again later.
        $storage = bunny_net_offload_gelform()->storage;
        if ( ! $storage->exists( $storage->path_to_remote_path( $file ) ) ) {
            return null;
        }

        return true;
    }

    /**
     * Once another main file is on the CDN, remove the one uploaded before the browser replaced it.
     *
     * If that isn't possible now, it is done when the attachment is deleted.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $main_file     Path of the main file that was uploaded.
     */
    private function remove_early_upload( $attachment_id, $main_file ) {
        $name = get_post_meta( $attachment_id, self::EARLY_UPLOAD_META, true );
        $file = dirname( $main_file ) . '/' . $name;

        // Never delete the only copy.
        if ( ! $name || $file === $main_file || ! file_exists( $file ) ) {
            return;
        }

        // It was replaced by editing the image, which can be undone, or another attachment uses it.
        if ( in_array( $name, $this->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) ), true )
            || $this->get_filenames_used_elsewhere( $attachment_id, array( $name ) )
        ) {
            return;
        }

        $storage     = bunny_net_offload_gelform()->storage;
        $remote_path = $storage->path_to_remote_path( $file );

        if ( ! is_wp_error( $storage->delete( $remote_path ) ) ) {
            bunny_net_offload_gelform()->api->purge_url( $storage->get_cdn_url( $remote_path ), true );
            delete_post_meta( $attachment_id, self::EARLY_UPLOAD_META );
        }
    }

    /**
     * Upload an attachment's main file and sizes as they are, and delete them locally if so configured.
     *
     * The main file may be on the CDN already, with its local copy removed. Sizes made
     * since then are still uploaded.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $metadata      Attachment metadata.
     * @param bool  $purge         Whether to purge the edge cache after uploading.
     * @return bool|string|WP_Error True on success, 'skipped' if there are no local files, WP_Error on failure.
     */
    private function upload_attachment_files( $attachment_id, $metadata, $purge ) {
        $storage          = bunny_net_offload_gelform()->storage;
        $keep_local_files = (bool) bunny_net_offload_gelform()->get_config( 'keep_local_files' );
        $main_file        = get_attached_file( $attachment_id );
        $has_main_file    = true === $this->use_stored_name( $attachment_id, $main_file, '_bnog_cdn_url' );
        $cdn_url          = get_post_meta( $attachment_id, '_bnog_cdn_url', true );
        $metadata         = $this->add_companions_to_sizes( $metadata );
        $cdn_urls         = array(); // Filename => CDN URL or WP_Error.
        $uploaded_files   = array();
        $failed_files     = array();
        $upload_error     = null;
        $files_version    = $this->get_files_version( $attachment_id );

        if ( ! $has_main_file && ! $cdn_url ) {
            return 'skipped';
        }

        // Upload main file.
        if ( $has_main_file ) {
            $cdn_url = $storage->upload( $main_file, $storage->path_to_remote_path( $main_file ) );

            $cdn_urls[ wp_basename( $main_file ) ] = $cdn_url;

            if ( ! is_wp_error( $cdn_url ) ) {
                update_post_meta( $attachment_id, '_bnog_cdn_url', $cdn_url );
                $uploaded_files[] = $main_file;
                $this->remove_early_upload( $attachment_id, $main_file );
            } else {
                $upload_error = $cdn_url;
                bunny_net_offload_gelform()->log( 'Failed to upload main file: ' . $cdn_url->get_error_message(), 'error' );
            }
        }

        // Upload thumbnails, whatever the type of the main file: PDFs have previews.
        foreach ( $metadata['sizes'] as $size_name => $size_data ) {
            // Plugins can add sizes without a file to types WordPress makes none for, such as SVG.
            if ( empty( $size_data['file'] ) ) {
                continue;
            }

            $thumb_file       = dirname( $main_file ) . '/' . $size_data['file'];
            $thumb_file_state = $this->use_stored_name( $attachment_id, $thumb_file, '_bnog_cdn_url_' . $size_name );

            if ( ! $thumb_file_state ) {
                continue;
            }

            // On disk under another name only: counts as failed, so nothing is deleted.
            if ( is_wp_error( $thumb_file_state ) ) {
                $cdn_urls[ $size_data['file'] ] = $thumb_file_state;
            }

            // Sizes with the same dimensions share one file.
            if ( ! isset( $cdn_urls[ $size_data['file'] ] ) ) {
                $cdn_urls[ $size_data['file'] ] = $storage->upload( $thumb_file, $storage->path_to_remote_path( $thumb_file ) );
            }

            $thumb_cdn_url = $cdn_urls[ $size_data['file'] ];

            if ( ! is_wp_error( $thumb_cdn_url ) ) {
                update_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, $thumb_cdn_url );
                $uploaded_files[] = $thumb_file;
            } else {
                $failed_files[] = $thumb_file;
                $upload_error   = $upload_error ? $upload_error : $thumb_cdn_url;
            }
        }

        // Not if the main file failed too: in an outage, regenerating all thumbnails would
        // record every size of the library.
        if ( ! is_wp_error( $cdn_url ) ) {
            $this->set_failed_files( $attachment_id, $failed_files );

            $reference_error = $this->finish_conversions( $attachment_id );
            $upload_error    = $upload_error ? $upload_error : $reference_error;
        }

        // Purge even if some uploads failed: the others were still overwritten.
        if ( $purge && $uploaded_files ) {
            $this->purge_attachment_cache( $main_file, $metadata );
        }

        $upload_error = $upload_error ? $upload_error : $this->check_files_unchanged( $attachment_id, $files_version );

        // Not all files are on the CDN: keep the local ones and leave the attachment
        // unsynced, so the next sync uploads it again.
        if ( $upload_error ) {
            delete_post_meta( $attachment_id, '_bnog_synced' );
            if ( $uploaded_files && self::REFERENCES_NOT_UPDATED !== $upload_error->get_error_code() ) {
                $upload_error->add( self::PARTLY_UPLOADED, 'Other files were uploaded.' );
            }
            return $upload_error;
        }

        // A change right before marking it synced is caught here, before anything is deleted.
        if ( ! $this->mark_synced( $attachment_id, $files_version ) ) {
            $error = new WP_Error( self::FILES_CHANGED, 'The files changed while they were uploaded.' );
            if ( $uploaded_files ) {
                $error->add( self::PARTLY_UPLOADED, 'Other files were uploaded.' );
            }
            return $error;
        }

        // Optionally delete local files.
        if ( ! $keep_local_files ) {
            foreach ( $this->without_kept_files( $attachment_id, $uploaded_files ) as $uploaded_file ) {
                wp_delete_file( $uploaded_file );
            }

            if ( $has_main_file ) {
                $this->sync_attachments_sharing_deleted_file( $attachment_id );
            }
        }

        return $uploaded_files ? true : 'skipped';
    }

    /**
     * List the video files of an animated GIF as sizes, so they are handled the same way.
     *
     * Not for saving: core keeps them under their own keys.
     *
     * @param array|false $metadata Attachment metadata.
     * @return array Metadata, always with a 'sizes' array.
     */
    private function add_companions_to_sizes( $metadata ) {
        $metadata          = is_array( $metadata ) ? $metadata : array();
        $metadata['sizes'] = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();

        foreach ( self::COMPANION_KEYS as $key ) {
            if ( ! empty( $metadata[ $key ] ) && is_string( $metadata[ $key ] ) ) {
                $metadata['sizes'][ $key ] = array( 'file' => $metadata[ $key ] );
            }
        }

        return $metadata;
    }

    /**
     * Find a file by the name WordPress stored, or by that name in the other Unicode form.
     *
     * Names copied from macOS are often decomposed (NFD, "e" plus an accent) while the
     * database has them composed (NFC, "é"), or the other way round. Most Linux file
     * systems compare bytes, so the stored path counts as missing there.
     *
     * @param string $file Path WordPress stored.
     * @return string The path that exists, or '' if there is none.
     */
    private function find_local_file( $file ) {
        if ( file_exists( $file ) ) {
            return $file;
        }

        // Without the intl extension, the other form can't be made.
        if ( ! $file || ! class_exists( 'Normalizer' ) ) {
            return '';
        }

        $name = wp_basename( $file );

        foreach ( array( Normalizer::FORM_C, Normalizer::FORM_D ) as $form ) {
            $other = Normalizer::normalize( $name, $form );

            if ( is_string( $other ) && $other !== $name && file_exists( dirname( $file ) . '/' . $other ) ) {
                return dirname( $file ) . '/' . $other;
            }
        }

        return '';
    }

    /**
     * Make sure a file of an attachment is on disk under the name WordPress stored.
     *
     * A file found only under the other Unicode form of its name is renamed. The site's
     * URLs and the CDN path both use the stored name, and so does every later step of a
     * sync, such as resizing and deleting local copies. If another attachment uses the
     * name on disk, the file gets the stored name as well, and keeps the other one.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $file          Path WordPress stored.
     * @param string $meta_key      Meta key of the file's CDN URL.
     * @return bool|WP_Error Whether the file exists under that path now. WP_Error if it
     *                       exists under the other form only, and can't be given the stored name.
     */
    private function use_stored_name( $attachment_id, $file, $meta_key ) {
        $found = $this->find_local_file( $file );

        if ( $found === $file || '' === $found ) {
            return '' !== $found;
        }

        // This attachment's file is on the CDN under the stored name already, so the one
        // on disk is another file, or an older version: uploading it would replace that copy.
        if ( get_post_meta( $attachment_id, $meta_key, true ) ) {
            return false;
        }

        $conflict = $this->check_name_users( $attachment_id, $file, $found );

        if ( is_wp_error( $conflict ) ) {
            return $conflict;
        }

        $keep_found = $conflict;

        // link() fails if the stored path exists by now, unlike rename(). Not all file systems support it.
        if ( @link( $found, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if ( ! $keep_found ) {
                wp_delete_file( $found );
            }
        } elseif ( ! file_exists( $file ) ) {
            if ( $keep_found ) {
                $temp = dirname( $file ) . '/' . uniqid( 'bnog_' ) . '.' . pathinfo( $file, PATHINFO_EXTENSION );
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
                if ( ! @copy( $found, $temp ) || ! @rename( $temp, $file ) ) {
                    wp_delete_file( $temp );
                }
            } else {
                @rename( $found, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
            }
        }

        clearstatcache();

        if ( ! file_exists( $file ) ) {
            bunny_net_offload_gelform()->log( sprintf( 'Could not give %s the name stored for attachment %d.', $found, $attachment_id ), 'warning' );
            return new WP_Error( 'bnog_rename_failed', 'The file is on disk under another Unicode form of its name, and could not be renamed.' );
        }

        bunny_net_offload_gelform()->log( sprintf( '%s %s to the name stored for attachment %d.', $keep_found ? 'Copied' : 'Renamed', $found, $attachment_id ), 'info' );

        return true;
    }

    /**
     * Check whether a file found under the other Unicode form of its name may get the stored one.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $file          Path WordPress stored.
     * @param string $found         Path of the file on disk.
     * @return bool|WP_Error Whether another attachment uses the name on disk, so the file
     *                       must keep it too. WP_Error if the stored name can't be used.
     */
    private function check_name_users( $attachment_id, $file, $found ) {
        $stored     = wp_basename( $file );
        $users      = $this->get_name_users( $attachment_id, array( $stored, wp_basename( $found ) ) );
        $keep_found = false;

        // Retried by the next Start Sync.
        if ( false === $users ) {
            return new WP_Error( 'bnog_rename_failed', 'Could not check whether other attachments use the file name.' );
        }

        foreach ( $users as $user ) {
            foreach ( $user['names'] as $name ) {
                if ( $this->lowercase_name( $name ) !== $this->lowercase_name( $stored ) ) {
                    $keep_found = true; // The name on disk, or a case variant of it.
                } elseif ( $name !== $stored || $user['on_cdn'] ) {
                    // A local file missing proves nothing: with local files deleted, the name
                    // can be on the CDN, with another attachment's file.
                    bunny_net_offload_gelform()->log( sprintf( 'Not renaming %s for attachment %d: attachment %d uses the name.', $found, $attachment_id, $user['id'] ), 'warning' );
                    return new WP_Error( self::NAME_IN_USE, 'Another attachment uses the file name.' );
                }
            }
        }

        return $keep_found;
    }

    /**
     * Lowercase a file name, for comparing names that a file system or CDN may treat as one.
     *
     * @param string $name File name.
     * @return string
     */
    private function lowercase_name( $name ) {
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
    }

    /**
     * Find the other attachments in an attachment's folder that use one of the given names.
     *
     * Names are compared in PHP, ignoring case: the database may compare them by a
     * collation that also equates the two Unicode forms.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string[] $names         File names in the attachment's folder.
     * @return array[]|false Each array( 'id' => int, 'names' => the matching names as that
     *                       attachment has them, 'on_cdn' => bool ). False if the query failed.
     */
    private function get_name_users( $attachment_id, $names ) {
        global $wpdb;

        $folder = dirname( get_post_meta( $attachment_id, '_wp_attached_file', true ) );
        $prefix = '.' === $folder ? '' : $folder . '/';
        $lower  = array_map( array( $this, 'lowercase_name' ), $names );

        // Rule out most rows by the longest run of ASCII characters, which both forms and
        // all case variants of a name share.
        $likes = array();
        foreach ( $lower as $name ) {
            preg_match_all( '/[\x20-\x7e]+/', $name, $runs );
            usort(
                $runs[0],
                function ( $a, $b ) {
                    return strlen( $b ) - strlen( $a );
                }
            );
            $likes[] = '%' . $wpdb->esc_like( $runs[0] ? $runs[0][0] : '' ) . '%';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->query(
            $wpdb->prepare(
                "SELECT f.post_id, f.meta_value AS attached_file, m.meta_key, m.meta_value FROM {$wpdb->postmeta} f
                INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = 'attachment'
                INNER JOIN {$wpdb->postmeta} m ON m.post_id = f.post_id AND m.meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_bnog_cdn_url' )
                WHERE f.meta_key = '_wp_attached_file' AND f.post_id <> %d AND f.meta_value LIKE %s
                AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} n WHERE n.post_id = f.post_id
                    AND n.meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' )
                    AND ( " . implode( ' OR ', array_fill( 0, count( $likes ), 'LOWER( n.meta_value ) LIKE %s' ) ) . ' ) )',
                array_merge( array( $attachment_id, $wpdb->esc_like( $prefix ) . '%' ), $likes )
            )
        );

        if ( false === $result ) {
            return false;
        }

        $users = array();

        foreach ( $wpdb->last_result as $row ) {
            // The same name in a subfolder is another file.
            if ( dirname( $row->attached_file ) !== $folder ) {
                continue;
            }

            $id = (int) $row->post_id;
            if ( ! isset( $users[ $id ] ) ) {
                $users[ $id ] = array(
                    'id'     => $id,
                    'names'  => array(),
                    'on_cdn' => false,
                );
            }

            if ( '_bnog_cdn_url' === $row->meta_key ) {
                $users[ $id ]['on_cdn'] = $users[ $id ]['on_cdn'] || '' !== $row->meta_value;
                continue;
            }

            $used = '_wp_attached_file' === $row->meta_key
                ? array( wp_basename( $row->meta_value ) )
                : $this->get_filenames_in_metadata( maybe_unserialize( $row->meta_value ) );

            foreach ( $used as $name ) {
                if ( in_array( $this->lowercase_name( $name ), $lower, true ) ) {
                    $users[ $id ]['names'][] = $name;
                }
            }
        }

        return array_values(
            array_filter(
                $users,
                function ( $user ) {
                    return (bool) $user['names'];
                }
            )
        );
    }

    /**
     * Record that an attachment is on the CDN, unless its files changed during the sync.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $files_version Version of the files when the sync started.
     * @return bool Whether it counts as synced.
     */
    private function mark_synced( $attachment_id, $files_version ) {
        update_post_meta( $attachment_id, '_bnog_synced', true );

        // Checked after setting it: a change in between would otherwise be overwritten.
        if ( $this->get_files_version( $attachment_id ) !== $files_version ) {
            delete_post_meta( $attachment_id, '_bnog_synced' );
            return false;
        }

        delete_post_meta( $attachment_id, '_bnog_sync_skipped' );
        delete_post_meta( $attachment_id, self::WAIT_META );

        return true;
    }

    /**
     * Record which sizes of an attachment failed to upload, replacing the previous record.
     *
     * Sizes that failed before and were uploaded now keep their local copy for a while, see
     * KEPT_FILE_META.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string[] $files         Paths of the local files.
     */
    private function set_failed_files( $attachment_id, $files ) {
        $previous = get_post_meta( $attachment_id, self::FAILED_FILE_META );
        $files    = array_unique( array_map( '_wp_relative_upload_path', $files ) );

        delete_post_meta( $attachment_id, self::FAILED_FILE_META );

        foreach ( $files as $file ) {
            add_post_meta( $attachment_id, self::FAILED_FILE_META, wp_slash( $file ) );
        }

        // Every existing file is uploaded, so the others that failed before are on the CDN
        // now. Pages cached while visitors got the local copy still link to that.
        $upload_dir = wp_get_upload_dir();
        $kept       = array_column( get_post_meta( $attachment_id, self::KEPT_FILE_META ), 'file' );
        foreach ( array_diff( $previous, $files, $kept ) as $file ) {
            if ( file_exists( $upload_dir['basedir'] . '/' . $file ) ) {
                $row = array(
                    'file'  => $file,
                    'until' => time() + (int) apply_filters( 'bnog_kept_file_lifetime', self::KEPT_FILE_LIFETIME ),
                );
                add_post_meta( $attachment_id, self::KEPT_FILE_META, wp_slash( $row ) );
            }
        }

        if ( get_post_meta( $attachment_id, self::KEPT_FILE_META ) ) {
            $this->schedule_kept_files_expiry();
        }

        bunny_net_offload_gelform()->url_rewriter->clear_failed_files_cache();
    }

    /**
     * Get the other attachments with the same main file.
     *
     * Media translation plugins create one attachment per language, all pointing at the
     * same files.
     *
     * @param int $attachment_id Attachment ID.
     * @return int[] Attachment IDs.
     */
    private function get_attachments_sharing_file( $attachment_id ) {
        global $wpdb;

        $file = get_post_meta( $attachment_id, '_wp_attached_file', true );

        if ( ! $file ) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
                WHERE pm.meta_key = '_wp_attached_file' AND pm.meta_value = %s AND pm.post_id <> %d",
                $file,
                $attachment_id
            )
        );

        $shared_ids = array();

        foreach ( $rows as $row ) {
            // Compare again in PHP: the database collation ignores case and accents.
            if ( $row->meta_value === $file ) {
                $shared_ids[] = (int) $row->post_id;
            }
        }

        return $shared_ids;
    }

    /**
     * After deleting an attachment's local main file, sync the others that used it.
     *
     * They take over its CDN URLs, see sync_attachment().
     *
     * @param int $attachment_id Attachment whose main file was deleted.
     */
    private function sync_attachments_sharing_deleted_file( $attachment_id ) {
        // Translation plugins can prevent the deletion of a shared file. Then the others
        // are synced like any attachment.
        if ( file_exists( get_attached_file( $attachment_id ) ) ) {
            return;
        }

        foreach ( $this->get_attachments_sharing_file( $attachment_id ) as $shared_id ) {
            $this->sync_attachment( $shared_id );
        }
    }

    /**
     * Copy the CDN URLs of an attachment to another one with the same main file.
     *
     * @param int $from_id Attachment ID to copy from.
     * @param int $to_id   Attachment ID to copy to.
     */
    private function copy_cdn_urls( $from_id, $to_id ) {
        $metadata = $this->add_companions_to_sizes( wp_get_attachment_metadata( $to_id, true ) );

        foreach ( preg_grep( '/^_bnog_cdn_url/', array_keys( (array) get_post_meta( $from_id ) ) ) as $meta_key ) {
            $cdn_url   = get_post_meta( $from_id, $meta_key, true );
            $size_name = substr( $meta_key, strlen( '_bnog_cdn_url_' ) );

            if ( '_bnog_cdn_url' === $meta_key ) {
                $file = wp_basename( get_post_meta( $to_id, '_wp_attached_file', true ) );
            } else {
                $file = empty( $metadata['sizes'][ $size_name ]['file'] ) ? '' : $metadata['sizes'][ $size_name ]['file'];
            }

            // The other attachment can have its own file for a size, and the main file's URL
            // is outdated while the browser is replacing it.
            if ( $file && wp_basename( $cdn_url ) !== $file ) {
                continue;
            }

            update_post_meta( $to_id, $meta_key, wp_slash( $cdn_url ) );
        }
    }

    /**
     * Handle attachment deletion.
     *
     * @param int $attachment_id Attachment ID.
     */
    public function handle_delete( $attachment_id ) {
        // WordPress doesn't know about replaced files that are still there.
        $converted = get_post_meta( $attachment_id, self::CONVERTED_PNG_META );
        foreach ( $converted as $key => $record ) {
            // The image is still there, e.g. as a translation, so references to the old file must work.
            // Found by the converted file, not the main file: this one may have been edited since.
            $users = $this->get_attachments_using_files( $attachment_id, array( $record['old'], $record['new'] ) );

            // Without knowing, the old file stays, on the CDN too.
            if ( null === $users ) {
                unset( $converted[ $key ] );
                continue;
            }

            $shared_id = key( $users );
            if ( $shared_id ) {
                add_post_meta( $shared_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
                if ( ! $record['kept'] && ! isset( $record['delete_after'] ) ) {
                    delete_post_meta( $shared_id, '_bnog_synced' ); // The next sync finishes it.
                }
                unset( $converted[ $key ] );
                continue;
            }

            $png = dirname( get_attached_file( $attachment_id ) ) . '/' . $record['old'];
            if ( $this->is_recorded_png( $png, $record ) ) {
                wp_delete_file( $png );
            }
        }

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

        // Attachments sharing the main file may not have been synced yet, and without this
        // one they couldn't tell that it is on the CDN.
        foreach ( $this->get_attachments_sharing_file( $attachment_id ) as $shared_id ) {
            if ( ! get_post_meta( $shared_id, '_bnog_cdn_url', true ) ) {
                $this->copy_cdn_urls( $attachment_id, $shared_id );
            }
        }

        // Sizes without a filename are left out: their path would be the whole folder,
        // which Bunny deletes with everything in it.
        $early = get_post_meta( $attachment_id, self::EARLY_UPLOAD_META, true );
        $names = array_column( $this->add_companions_to_sizes( $metadata )['sizes'], 'file' );
        $names = array_unique( array_filter( array_merge( array( wp_basename( $main_file ), $early ), $names, array_column( $converted, 'old' ) ) ) );

        // The CDN may hold the only copy of files another attachment still uses. They are
        // deleted with the last one.
        $names = array_diff( $names, $this->get_filenames_used_elsewhere( $attachment_id, $names ) );

        foreach ( $names as $name ) {
            $remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( dirname( $main_file ) . '/' . $name );
            bunny_net_offload_gelform()->storage->delete( $remote_path );
        }

        // Deleting from storage doesn't clear the pull zone's edge cache. Without
        // a purge, a new upload with the same filename (common after delete +
        // re-upload) is served as the old cached file until TTL expiry.
        if ( $names ) {
            $this->purge_attachment_cache( $main_file, $metadata );
        }

        // That purge goes by the current name, such as photo-rotated-1*.
        if ( $early && wp_basename( $main_file ) !== $early && in_array( $early, $names, true ) ) {
            $storage = bunny_net_offload_gelform()->storage;
            bunny_net_offload_gelform()->api->purge_url( $storage->get_cdn_url( $storage->path_to_remote_path( dirname( $main_file ) . '/' . $early ) ), true );
        }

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
     * Move attachment to the end or the front of the upload queue, if it is still queued.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $to_front      Whether to move it to the front.
     */
    private function move_in_queue( $attachment_id, $to_front = false ) {
        $queue = $this->get_fresh_option( self::QUEUE_OPTION );
        $item  = array( $attachment_id );
        $rest  = array_diff( $queue, $item );

        // Not if a Stop emptied the queue.
        if ( count( $rest ) < count( $queue ) ) {
            update_option( self::QUEUE_OPTION, $to_front ? array_merge( $item, $rest ) : array_merge( $rest, $item ), false );
        }
    }

    /**
     * Get the name of the lock that keeps queue runs from overlapping.
     *
     * MySQL locks are shared by the whole server, so the name must be unique to this site.
     *
     * @return string At most 64 characters.
     */
    private function get_queue_lock_name() {
        global $wpdb;

        return 'bnog_queue_' . md5( DB_NAME . '|' . $wpdb->prefix );
    }

    /**
     * Take the queue lock, or check that this request still has it.
     *
     * MySQL frees the lock when the connection ends, so a killed run can't leave it
     * behind. wpdb may also have reconnected during a long upload: then take it again.
     *
     * @return bool False if another run has the lock.
     */
    public function hold_queue_lock() {
        global $wpdb;

        $name       = $this->get_queue_lock_name();
        $suppressed = $wpdb->suppress_errors();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $held = $wpdb->get_var( $wpdb->prepare( 'SELECT IF( IS_USED_LOCK( %s ) = CONNECTION_ID(), 1, GET_LOCK( %s, 0 ) )', $name, $name ) );
        $wpdb->suppress_errors( $suppressed );

        // NULL: this database doesn't support locks, so do without.
        return null === $held || 1 === (int) $held;
    }

    /**
     * Release the queue lock, if this request has it.
     */
    public function release_queue_lock() {
        global $wpdb;

        $suppressed = $wpdb->suppress_errors();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->get_queue_lock_name() ) );
        $wpdb->suppress_errors( $suppressed );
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
    public function get_fresh_option( $option ) {
        $this->forget_cached_option( $option );

        return get_option( $option, array() );
    }

    /**
     * Drop an option from the object cache, so the next get_option() reads the database.
     *
     * @param string $option Option name.
     */
    private function forget_cached_option( $option ) {
        $alloptions = wp_load_alloptions();
        if ( isset( $alloptions[ $option ] ) ) {
            wp_cache_delete( 'alloptions', 'options' );
        }

        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( isset( $notoptions[ $option ] ) ) {
            wp_cache_delete( 'notoptions', 'options' );
        }

        wp_cache_delete( $option, 'options' );
    }

    /**
     * Make the sync leave an attachment alone for some time.
     *
     * @param int $attachment_id Attachment ID.
     * @param int $seconds       Seconds from now.
     */
    private function set_wait( $attachment_id, $seconds ) {
        // A sync only includes other types if sync_all_files is enabled.
        if ( bunny_net_offload_gelform()->get_config( 'sync_all_files' ) || 0 === strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
            update_post_meta( $attachment_id, self::WAIT_META, time() + $seconds );
        }
    }

    /**
     * Get the time until which the sync must leave an attachment alone.
     *
     * @param int $attachment_id Attachment ID.
     * @return int Timestamp, possibly in the past.
     */
    private function get_wait_until( $attachment_id ) {
        $attachment_ids = array( $attachment_id );

        // Syncing would delete the file for all attachments sharing it.
        if ( ! bunny_net_offload_gelform()->get_config( 'keep_local_files' ) ) {
            $attachment_ids = array_merge( $attachment_ids, $this->get_attachments_sharing_file( $attachment_id ) );
        }

        $wait_until = 0;
        foreach ( $attachment_ids as $id ) {
            $wait_until = max( $wait_until, (int) get_post_meta( $id, self::WAIT_META, true ) );
        }

        return $wait_until;
    }

    /**
     * Whether files may still be made from an attachment's main file.
     *
     * Attachments are queued as soon as they're added. Syncing one now could delete
     * the main file before its sizes are made from it.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    private function is_awaiting_sizes( $attachment_id ) {
        return time() < $this->get_wait_until( $attachment_id );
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

        // WordPress starts the next cron run after a minute, even if this one is still busy.
        if ( ! $this->hold_queue_lock() ) {
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( '[Bunny.net Offload] process_queue: another run is still busy, skipping.' );
            }
            return;
        }

        // A fatal error skips "finally", and a persistent connection would then keep the lock.
        register_shutdown_function(
            function () {
                $this->release_queue_lock();
            }
        );

        try {
            $this->process_queue_items( $start_time, $time_budget );
        } finally {
            $this->release_queue_lock();
        }
    }

    /**
     * Sync queued attachments until all were handled, the sync is stopped or time is up.
     *
     * @param float $start_time  When the request started.
     * @param float $time_budget Seconds available, counted from then.
     */
    private function process_queue_items( $start_time, $time_budget ) {
        if ( ! $this->recover_interrupted_item() ) {
            return;
        }

        $tried   = 0;
        $handled = array();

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

                // Always try one item: the request may have used up its time before it got here.
                $elapsed = microtime( true ) - $start_time;
                if ( $tried && $elapsed >= $time_budget ) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log( sprintf( '[Bunny.net Offload] Time budget reached: %.1fs elapsed (budget %.1fs), %d item(s) tried.', $elapsed, $time_budget, $tried ) );
                    return;
                }

                // The connection was lost and another run has started since.
                if ( ! $this->hold_queue_lock() ) {
                    return;
                }

                $handled[] = $attachment_id;

                // Not an attempt or an error: it just stays queued.
                if ( $this->is_awaiting_sizes( $attachment_id ) ) {
                    continue;
                }

                // Synced since it was queued, or left over by an earlier version, which kept
                // every new upload queued. A change would have removed the flag. Only Resize
                // and Compress Files syncs synced attachments again, on purpose.
                if ( empty( $status['resize_before_sync'] ) && $this->is_still_synced( $attachment_id ) ) {
                    $this->remove_from_queue( $attachment_id );
                    continue;
                }

                $status = $this->get_fresh_option( self::STATUS_OPTION );
                if ( empty( $status['running'] ) ) {
                    return;
                }

                // Note what is being synced, for the next run in case this one is killed.
                $in_flight = array(
                    'id'    => $attachment_id,
                    'first' => 0 === $tried,
                    'token' => wp_generate_uuid4(),
                );

                $sync_id             = isset( $status['sync_id'] ) ? $status['sync_id'] : '';
                $status['in_flight'] = $in_flight;
                update_option( self::STATUS_OPTION, $status, false );
                ++$tried;

                $result = $this->sync_attachment( $attachment_id, ! empty( $status['resize_before_sync'] ) );

                if ( is_wp_error( $result ) ) {
                    // Log the error (always, not gated on WP_DEBUG).
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log( sprintf( '[Bunny.net Offload] Failed to sync attachment %d: %s', $attachment_id, $result->get_error_message() ) );
                } elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log( sprintf( '[Bunny.net Offload] Synced attachment %d OK.', $attachment_id ) );
                }

                // Write nothing back if the sync was stopped during the upload, or a new one started.
                $status = $this->get_fresh_option( self::STATUS_OPTION );
                if ( empty( $status['running'] ) || $sync_id !== ( isset( $status['sync_id'] ) ? $status['sync_id'] : '' ) ) {
                    return;
                }

                // Without a working lock, another run may have taken this one for killed. It
                // then counted the attempt already, and may be syncing something else by now.
                $current = isset( $status['in_flight'] ) ? $status['in_flight'] : null;

                if ( is_wp_error( $result ) ) {
                    // Bunny works, so this doesn't continue a series of errors.
                    if ( in_array( self::PARTLY_UPLOADED, $result->get_error_codes(), true ) ) {
                        $status['errors'] = 0;
                    }

                    if ( $current !== $in_flight ) {
                        return;
                    }

                    // Not a failure: it stays queued for the new files, once their wait is over.
                    if ( in_array( self::FILES_CHANGED, $result->get_error_codes(), true ) ) {
                        unset( $status['in_flight'] );
                        update_option( self::STATUS_OPTION, $status, false );
                        $this->move_in_queue( $attachment_id );
                        continue;
                    }

                    if ( ! $this->record_failure( $status, $attachment_id ) ) {
                        return;
                    }
                    continue;
                }

                // A success counts in any case.
                if ( $current && $current['id'] === $attachment_id ) {
                    unset( $status['in_flight'] );
                }
                unset( $status['attempts'][ $attachment_id ] );

                // Only an upload proves that Bunny works, not a skipped file.
                if ( true === $result ) {
                    $status['errors'] = 0;
                }

                update_option( self::STATUS_OPTION, $status, false );
                $this->remove_from_queue( $attachment_id );
            }

            if ( empty( $this->get_fresh_option( self::QUEUE_OPTION ) ) ) {
                $status            = $this->get_fresh_option( self::STATUS_OPTION );
                $status['running'] = false;
                update_option( self::STATUS_OPTION, $status, false );
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( sprintf( '[Bunny.net Offload] Queue complete. Tried %d item(s) in %.1fs.', $tried, microtime( true ) - $start_time ) );
                return;
            }
        } while ( true );
    }

    /**
     * Deal with the item that the previous run was syncing when PHP was killed, if any.
     *
     * Only call this while holding the queue lock: otherwise that run may still be busy.
     *
     * @return bool Whether the sync continues.
     */
    private function recover_interrupted_item() {
        $status = $this->get_fresh_option( self::STATUS_OPTION );

        if ( empty( $status['running'] ) || empty( $status['in_flight'] ) ) {
            return ! empty( $status['running'] );
        }

        $attachment_id = $status['in_flight']['id'];

        if ( $status['in_flight']['first'] ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( sprintf( '[Bunny.net Offload] PHP was stopped while syncing attachment %d, probably at its memory or time limit.', $attachment_id ) );
            return $this->record_failure( $status, $attachment_id );
        }

        // Earlier items may have used up the time or memory: try it first, with a fresh request.
        $this->move_in_queue( $attachment_id, true );
        unset( $status['in_flight'] );
        update_option( self::STATUS_OPTION, $status, false );

        return true;
    }

    /**
     * Count a failed attempt, and move the item to the end of the queue or give up on it.
     *
     * @param array $status        Current sync status.
     * @param int   $attachment_id Attachment ID.
     * @return bool Whether the sync continues. False if there were too many errors in a row.
     */
    private function record_failure( $status, $attachment_id ) {
        unset( $status['in_flight'] );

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
        $pause            = $status['errors'] >= self::MAX_ERRORS;

        if ( $pause ) {
            $status['running']       = false;
            $status['paused_reason'] = __( 'Sync paused due to too many errors. Check your file types and CDN configuration, and whether your server\'s PHP memory or time limit is too low for your files.', 'bunny-net-offload-gelform' );
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( sprintf( '[Bunny.net Offload] Sync paused: %d errors in a row.', $status['errors'] ) );
        }

        update_option( self::STATUS_OPTION, $status, false );

        if ( $give_up ) {
            $this->remove_from_queue( $attachment_id );
        } else {
            $this->move_in_queue( $attachment_id );
        }

        return ! $pause;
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
    public function get_time_budget() {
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
        $queue = $this->get_fresh_option( 'bnog_delete_local_queue' );

        if ( empty( $queue ) ) {
            $this->finish_delete_local();
            return;
        }

        // Schedule the next batch first, so the job goes on even if this one is killed.
        if ( ! wp_next_scheduled( 'bnog_process_delete_local_queue' ) ) {
            wp_schedule_single_event( time() + 1, 'bnog_process_delete_local_queue' );
        }

        // Process in batches of 10.
        $batch = array_slice( $queue, 0, 10 );

        foreach ( $batch as $attachment_id ) {
            // Remove from queue regardless of result, and first: it must not kill every batch.
            $this->remove_from_delete_local_queue( $attachment_id );

            $result = $this->delete_local_attachment_files( $attachment_id );

            // Update status.
            $status = $this->get_fresh_option( 'bnog_delete_local_status' );
            $status['processed'] = isset( $status['processed'] ) ? $status['processed'] + 1 : 1;

            if ( true === $result ) {
                $status['deleted'] = isset( $status['deleted'] ) ? $status['deleted'] + 1 : 1;
            } elseif ( 'skipped' === $result ) {
                $status['skipped'] = isset( $status['skipped'] ) ? $status['skipped'] + 1 : 1;
            } else {
                $status['errors'] = isset( $status['errors'] ) ? $status['errors'] + 1 : 1;
            }

            update_option( 'bnog_delete_local_status', $status, false );
        }

        if ( empty( $this->get_fresh_option( 'bnog_delete_local_queue' ) ) ) {
            wp_clear_scheduled_hook( 'bnog_process_delete_local_queue' );
            $this->finish_delete_local();
        }
    }

    /**
     * Mark the delete local files job as no longer running.
     */
    private function finish_delete_local() {
        $status = $this->get_fresh_option( 'bnog_delete_local_status' );

        if ( ! empty( $status['running'] ) ) {
            $status['running'] = false;
            update_option( 'bnog_delete_local_status', $status, false );
        }
    }

    /**
     * Whether the delete local files job is in progress.
     *
     * Without a scheduled batch it was interrupted, and has to be started again.
     *
     * @return bool
     */
    public function is_deleting_local_files() {
        $status = get_option( 'bnog_delete_local_status', array() );

        return ! empty( $status['running'] )
            && ! empty( get_option( 'bnog_delete_local_queue', array() ) )
            && wp_next_scheduled( 'bnog_process_delete_local_queue' );
    }

    /**
     * Remove attachment from delete local queue.
     *
     * @param int $attachment_id Attachment ID.
     */
    private function remove_from_delete_local_queue( $attachment_id ) {
        $queue = $this->get_fresh_option( 'bnog_delete_local_queue' );
        $queue = array_diff( $queue, array( $attachment_id ) );
        update_option( 'bnog_delete_local_queue', array_values( $queue ), false );
    }

    /**
     * Whether an attachment counts as synced right now, also if another request changed that.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    private function is_still_synced( $attachment_id ) {
        wp_cache_delete( $attachment_id, 'post_meta' );

        return (bool) get_post_meta( $attachment_id, '_bnog_synced', true );
    }

    /**
     * Delete local files for an attachment after verifying they exist on CDN.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool|string True on success, 'skipped' if not synced or not on CDN, false on error.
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

        // It may have changed since it was queued. If uploading the new version failed,
        // the checks below would find the old one at the same URL.
        if ( ! $this->is_still_synced( $attachment_id ) ) {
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
        $metadata     = $this->add_companions_to_sizes( wp_get_attachment_metadata( $attachment_id ) );
        $thumb_files  = array();
        $all_verified = true;

        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            $upload_dir = dirname( $main_file );

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                // Some plugins add sizes without a file (e.g. for SVG).
                if ( empty( $size_data['file'] ) ) {
                    continue;
                }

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

        // Only delete if all files are verified on CDN, and didn't change during the checks.
        if ( ! $all_verified || ! $this->is_still_synced( $attachment_id ) ) {
            return 'skipped';
        }

        // An attachment sharing the files may have newer versions that failed to upload.
        foreach ( $this->get_attachments_sharing_file( $attachment_id ) as $shared_id ) {
            if ( ! $this->is_still_synced( $shared_id ) && get_post_meta( $shared_id, '_bnog_cdn_url', true ) ) {
                return 'skipped';
            }
        }

        // Delete main file.
        wp_delete_file( $main_file );

        // The full-size original of a -scaled image is never uploaded, so it stays. A file
        // at its CDN URL proves nothing: it may be another attachment with that name.

        // Delete thumbnail files.
        foreach ( $this->without_kept_files( $attachment_id, $thumb_files ) as $thumb_file ) {
            if ( file_exists( $thumb_file ) ) {
                wp_delete_file( $thumb_file );
            }
        }

        $this->sync_attachments_sharing_deleted_file( $attachment_id );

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
     * @param bool $repeated           Internal. Whether this is the second pass after an interrupted conversion.
     * @return bool|string|WP_Error True on success, 'skipped' if there is no local file, WP_Error on failure.
     */
    public function sync_attachment( $attachment_id, $resize_before_sync = false, $repeated = false ) {
        // The files it changes itself, by resizing or converting them, it also uploads.
        ++$this->syncing;
        try {
            return $this->sync_attachment_files( $attachment_id, $resize_before_sync, $repeated );
        } finally {
            --$this->syncing;
        }
    }

    /**
     * Sync a single attachment to CDN, see sync_attachment().
     *
     * @param int  $attachment_id      Attachment ID.
     * @param bool $resize_before_sync Whether to resize/compress before syncing.
     * @param bool $repeated           Whether this is the second pass after an interrupted conversion.
     * @return bool|string|WP_Error True on success, 'skipped' if there is no local file, WP_Error on failure.
     */
    private function sync_attachment_files( $attachment_id, $resize_before_sync, $repeated ) {
        $main_file     = get_attached_file( $attachment_id );
        $files_version = $this->get_files_version( $attachment_id );

        $main_file_state = $main_file ? $this->use_stored_name( $attachment_id, $main_file, '_bnog_cdn_url' ) : false;

        // A file only under the other Unicode form of its name, which can't get the stored
        // one, is handled as missing: if another attachment shares the stored name, that
        // name may be on the CDN with its file, which an upload would overwrite.
        if ( true !== $main_file_state ) {
            if ( $main_file && ! get_post_meta( $attachment_id, '_bnog_cdn_url', true ) ) {
                foreach ( $this->get_attachments_sharing_file( $attachment_id ) as $shared_id ) {
                    if ( get_post_meta( $shared_id, '_bnog_cdn_url', true ) ) {
                        $this->copy_cdn_urls( $shared_id, $attachment_id );
                        break;
                    }
                }
            }

            // Already on the CDN with its local copy removed: not a missing file. At most
            // some sizes are left to upload.
            if ( $main_file && get_post_meta( $attachment_id, '_bnog_cdn_url', true ) ) {
                return $this->upload_attachment_files( $attachment_id, wp_get_attachment_metadata( $attachment_id ), true );
            }

            // Mark as synced anyway so it doesn't keep showing as "waiting to sync".
            // The file doesn't exist locally, so there's nothing to sync.
            update_post_meta( $attachment_id, '_bnog_synced', true );
            update_post_meta( $attachment_id, '_bnog_sync_skipped', is_wp_error( $main_file_state ) ? $main_file_state->get_error_code() : 'file_not_found' );
            delete_post_meta( $attachment_id, self::WAIT_META );
            return 'skipped';
        }

        // A re-sync (e.g. Resize & re-sync) overwrites objects at the same remote
        // paths, so the edge cache must be purged afterwards. A failed sync removes
        // _bnog_synced, so _bnog_cdn_url also counts as already uploaded. So do files that
        // failed or that Check Files found missing: the edge may have cached their 404.
        $was_synced   = (bool) get_post_meta( $attachment_id, '_bnog_synced', true );
        $had_cdn_url  = (bool) get_post_meta( $attachment_id, '_bnog_cdn_url', true );
        $was_uploaded = $was_synced || $had_cdn_url || (bool) get_post_meta( $attachment_id, self::FAILED_FILE_META, true );

        // Get config for keep_local_files option.
        $config           = bunny_net_offload_gelform()->get_config();
        $keep_local_files = ! empty( $config['keep_local_files'] );

        // Processing changes the local files. If PHP is killed before they are all
        // uploaded, the attachment must not still count as synced.
        if ( $resize_before_sync ) {
            delete_post_meta( $attachment_id, '_bnog_synced' );
        }

        // An earlier attempt was interrupted after converting the main file. Attachments sharing a
        // size are found by their main file, so finish that before converting sizes. And as that
        // may be what kills PHP, first upload everything as it is.
        $unfinished      = array_filter(
            wp_list_filter( get_post_meta( $attachment_id, self::CONVERTED_PNG_META ), array( 'new' => wp_basename( $main_file ), 'kept' => false ) ),
            function ( $record ) {
                return ! isset( $record['delete_after'] );
            }
        );
        $resize_later    = $resize_before_sync && $unfinished && ! $repeated;
        $reference_error = null;
        if ( $resize_later ) {
            $resize_before_sync = false;
        }

        $process_options = array(
            'attachment_id' => $attachment_id,
            'on_converted'  => function ( $old_file, $new_file ) use ( $attachment_id ) {
                $record = array(
                    'old'  => wp_basename( $old_file ),
                    'new'  => wp_basename( $new_file ),
                    'hash' => md5_file( $old_file ),
                    'kept' => false,
                );
                // A record of an earlier attempt names a file that was never used.
                foreach ( wp_list_filter( get_post_meta( $attachment_id, self::CONVERTED_PNG_META ), array( 'old' => $record['old'] ) ) as $outdated ) {
                    delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $outdated ) );
                }
                add_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
            },
        );

        // Process image if resize option is enabled.
        if ( $resize_before_sync && bunny_net_offload_gelform()->image_processor->is_processable_image( $main_file ) ) {
            $processed = bunny_net_offload_gelform()->image_processor->process( $main_file, $process_options );

            if ( is_wp_error( $processed ) ) {
                bunny_net_offload_gelform()->log( 'Image processing failed during sync: ' . $processed->get_error_message(), 'warning' );
                // Continue with original file.
            } else {
                // If the file was saved under a new name (PNG to JPEG, or a mapped format), update WordPress records.
                if ( $processed !== $main_file ) {
                    $old_file_basename = basename( $main_file );
                    $new_file_basename = basename( $processed );

                    update_attached_file( $attachment_id, $processed );

                    // Update the `file` field in attachment metadata so srcset and
                    // other core functions reference the new filename. Do it before
                    // wp_update_post(): PHP may be killed in another plugin's hook.
                    $metadata = wp_get_attachment_metadata( $attachment_id );
                    if ( is_array( $metadata ) && ! empty( $metadata['file'] ) ) {
                        $metadata['file'] = str_replace( $old_file_basename, $new_file_basename, $metadata['file'] );
                        wp_update_attachment_metadata( $attachment_id, $metadata );
                    }

                    wp_update_post(
                        array(
                            'ID'             => $attachment_id,
                            // Not always JPEG: the site may map formats (image_editor_output_format).
                            'post_mime_type' => wp_check_filetype( $processed, wp_get_mime_types() )['type'],
                        )
                    );

                    // Update references in post content across the database.
                    $reference_error = $this->replace_file( $main_file, $processed, $attachment_id );
                    if ( $reference_error ) {
                        $resize_before_sync = false; // Upload the sizes as they are.
                    }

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
        $this->remove_early_upload( $attachment_id, $main_file );

        // Sync thumbnails.
        $metadata         = wp_get_attachment_metadata( $attachment_id );
        $metadata_updated = false;
        $thumb_files      = array();
        $synced_files     = array(); // Original size filename => CDN URL or WP_Error.
        $failed_files     = array();
        $upload_error     = null;

        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            $upload_dir = dirname( $main_file );

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                // Some plugins add sizes without a file (e.g. for SVG).
                if ( empty( $size_data['file'] ) ) {
                    continue;
                }

                // Sizes with the same dimensions share one file. Reuse the first one's
                // result: after a conversion, the old name in $size_data is outdated.
                if ( isset( $synced_files[ $size_data['file'] ] ) ) {
                    $thumb_cdn_url = $synced_files[ $size_data['file'] ];

                    if ( ! is_wp_error( $thumb_cdn_url ) ) {
                        update_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, $thumb_cdn_url );
                    }
                    continue;
                }

                $thumb_file       = $upload_dir . '/' . $size_data['file'];
                $thumb_file_state = $this->use_stored_name( $attachment_id, $thumb_file, '_bnog_cdn_url_' . $size_name );

                if ( ! $thumb_file_state ) {
                    continue;
                }

                // On disk under another name only: counts as failed, so nothing is deleted.
                if ( is_wp_error( $thumb_file_state ) ) {
                    $failed_files[]                     = $thumb_file;
                    $upload_error                       = $thumb_file_state;
                    $synced_files[ $size_data['file'] ] = $thumb_file_state;
                    continue;
                }

                // Track thumbnail files for potential deletion.
                $thumb_files[]   = $thumb_file;
                $thumb_converted = false;

                // Process thumbnail if resize option is enabled.
                if ( $resize_before_sync && bunny_net_offload_gelform()->image_processor->is_processable_image( $thumb_file ) ) {
                    $processed = bunny_net_offload_gelform()->image_processor->process( $thumb_file, $process_options );

                    // Update thumbnail dimensions and path in metadata if processed.
                    if ( ! is_wp_error( $processed ) ) {
                        $thumb_converted = $processed !== $thumb_file;
                        $new_size_data   = $thumb_converted ? array( 'file' => basename( $processed ), 'mime-type' => wp_check_filetype( $processed, wp_get_mime_types() )['type'] ) : array();

                        $thumb_size = wp_getimagesize( $processed );
                        if ( $thumb_size ) {
                            $new_size_data['width']  = $thumb_size[0];
                            $new_size_data['height'] = $thumb_size[1];
                        }
                        clearstatcache( true, $processed );
                        $new_size_data['filesize'] = filesize( $processed );

                        // Update every size that shares the file.
                        foreach ( $metadata['sizes'] as $other_name => $other_size ) {
                            if ( $other_size['file'] === $size_data['file'] ) {
                                $metadata['sizes'][ $other_name ] = array_merge( $other_size, $new_size_data );
                            }
                        }
                        $metadata_updated = true;

                        // If it was saved under a new name, update references and tracking.
                        if ( $thumb_converted ) {
                            // Save this before the old file is deleted, in case PHP is killed during this loop.
                            wp_update_attachment_metadata( $attachment_id, $metadata );
                            $reference_error = $this->replace_file( $thumb_file, $processed, $attachment_id );
                            if ( $reference_error ) {
                                $resize_before_sync = false; // Upload the other sizes as they are.
                            }

                            $thumb_files   = array_diff( $thumb_files, array( $thumb_file ) );
                            $thumb_files[] = $processed;
                            $thumb_file    = $processed;
                        }
                    }
                }

                $thumb_remote_path = bunny_net_offload_gelform()->storage->path_to_remote_path( $thumb_file );
                $thumb_cdn_url     = bunny_net_offload_gelform()->storage->upload( $thumb_file, $thumb_remote_path );

                if ( ! is_wp_error( $thumb_cdn_url ) ) {
                    update_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, $thumb_cdn_url );
                } else {
                    $failed_files[] = $thumb_file;
                    $upload_error   = $thumb_cdn_url;
                }

                $synced_files[ $size_data['file'] ] = $thumb_cdn_url;
            }
        }

        // Save updated metadata if thumbnails were resized.
        if ( $metadata_updated ) {
            wp_update_attachment_metadata( $attachment_id, $metadata );
        }

        // Upload the video files of an animated GIF, unprocessed.
        foreach ( self::COMPANION_KEYS as $key ) {
            $companion_file = empty( $metadata[ $key ] ) ? '' : dirname( $main_file ) . '/' . $metadata[ $key ];

            $companion_state = $companion_file ? $this->use_stored_name( $attachment_id, $companion_file, '_bnog_cdn_url_' . $key ) : false;

            if ( ! $companion_state ) {
                continue;
            }

            if ( is_wp_error( $companion_state ) ) {
                $failed_files[] = $companion_file;
                $upload_error   = $companion_state;
                continue;
            }

            $companion_url = bunny_net_offload_gelform()->storage->upload( $companion_file, bunny_net_offload_gelform()->storage->path_to_remote_path( $companion_file ) );

            if ( ! is_wp_error( $companion_url ) ) {
                update_post_meta( $attachment_id, '_bnog_cdn_url_' . $key, $companion_url );
                $thumb_files[] = $companion_file;
            } else {
                $failed_files[] = $companion_file;
                $upload_error   = $companion_url;
            }
        }

        $this->set_failed_files( $attachment_id, $failed_files );

        // Don't repeat a search that just failed.
        $reference_error = $reference_error ? $reference_error : $this->finish_conversions( $attachment_id );
        $upload_error    = $upload_error ? $upload_error : $reference_error;

        if ( $resize_later && ! $upload_error ) {
            return $this->sync_attachment( $attachment_id, true, true );
        }

        // After a file was saved under a new name, attachments sharing it still have the old URLs.
        foreach ( $this->get_attachments_sharing_file( $attachment_id ) as $shared_id ) {
            if ( get_post_meta( $shared_id, '_bnog_cdn_url', true ) ) {
                $this->copy_cdn_urls( $attachment_id, $shared_id );
            }
        }

        if ( $was_uploaded ) {
            $this->purge_attachment_cache( $main_file, $metadata );
        }

        $upload_error = $upload_error ? $upload_error : $this->check_files_unchanged( $attachment_id, $files_version );

        // Delete nothing unless the main file and every thumbnail were uploaded.
        // Keeping the whole set makes a retry possible: without the main file, the
        // next sync would stop at "file_not_found" and strand whatever failed here.
        if ( $upload_error ) {
            delete_post_meta( $attachment_id, '_bnog_synced' );
            if ( self::REFERENCES_NOT_UPDATED !== $upload_error->get_error_code() ) {
                $upload_error->add( self::PARTLY_UPLOADED, 'The main file was uploaded.' );
            }
            return $upload_error;
        }

        // A change right before marking it synced is caught here, before anything is deleted.
        if ( ! $this->mark_synced( $attachment_id, $files_version ) ) {
            $error = new WP_Error( self::FILES_CHANGED, 'The files changed while they were uploaded.' );
            $error->add( self::PARTLY_UPLOADED, 'The main file was uploaded.' );
            return $error;
        }

        // Delete local files if keep_local_files is disabled.
        if ( ! $keep_local_files ) {
            // Delete main file (may be -scaled version).
            if ( file_exists( $main_file ) ) {
                wp_delete_file( $main_file );
            }

            // The full-size original of a -scaled image (original_image) is not
            // uploaded here, so it stays on disk. That also keeps its filename reserved.

            // Delete thumbnail files.
            foreach ( $this->without_kept_files( $attachment_id, $thumb_files ) as $thumb_file ) {
                if ( file_exists( $thumb_file ) ) {
                    wp_delete_file( $thumb_file );
                }
            }

            $this->sync_attachments_sharing_deleted_file( $attachment_id );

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

        // Shown in the Media Library (WordPress 6.0+).
        clearstatcache( true, $file_path );
        $metadata['filesize'] = filesize( $file_path );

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
     * Update the references to a file that got a new name. If it was recorded as replaced and
     * nothing still needs it, delete it locally, and later from the CDN.
     *
     * @param string $old_file      Old file path.
     * @param string $new_file      New file path, in the same directory.
     * @param int    $attachment_id Attachment the file belongs to, which already has the new name.
     * @return WP_Error|null Error if this has to be repeated, see finish_conversions().
     */
    private function replace_file( $old_file, $new_file, $attachment_id ) {
        $updated = $this->update_content_references( $old_file, $new_file, $attachment_id );
        $error   = new WP_Error( self::REFERENCES_NOT_UPDATED, 'Could not update the references to a file saved under a new name.' );

        if ( null === $updated ) {
            return $error;
        }

        foreach ( get_post_meta( $attachment_id, self::CONVERTED_PNG_META ) as $record ) {
            if ( wp_basename( $old_file ) !== $record['old'] || wp_basename( $new_file ) !== $record['new'] ) {
                continue;
            }

            // Something still needs the old file, such as a translation with another main file, or
            // "Restore image" after the image was edited.
            $backups = $this->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) );
            if ( ! $updated || in_array( $record['old'], $backups, true ) || $this->get_filenames_used_elsewhere( $attachment_id, array( $record['old'] ) ) ) {
                return $this->keep_png( $attachment_id, $record ) ? null : $error;
            }

            // The CDN copy stays for a while: the new file isn't uploaded yet, and page caches,
            // shared links and tables this plugin doesn't search may still point at the old one.
            // The record keeps its name reserved, see get_attachment_filenames().
            $pending = array_merge( $record, array( 'delete_after' => time() + $this->get_grace_period() ) );
            if ( ! update_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $pending ), $record ) ) {
                return $error;
            }

            // Pages cached while visitors got the local copy still link to it. Deleted with the CDN copy.
            if ( ! $this->is_served_locally( $attachment_id, $old_file ) ) {
                wp_delete_file( $old_file );
            }
        }

        return null;
    }

    /**
     * Seconds the CDN copy of a replaced file stays after nothing in the database needs it.
     *
     * @return int
     */
    private function get_grace_period() {
        /**
         * Filters how long the CDN copy of a file saved under a new name stays, for links from
         * outside the database such as page caches and shared links.
         *
         * @param int $seconds Default 30 days.
         */
        return max( 0, (int) apply_filters( 'bnog_replaced_file_grace_period', 30 * DAY_IN_SECONDS ) );
    }

    /**
     * Record that a replaced file stays, until the attachment is deleted.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        Current record.
     * @return bool Whether it was saved.
     */
    private function keep_png( $attachment_id, $record ) {
        return (bool) update_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( array_merge( $record, array( 'kept' => true ) ) ), $record );
    }

    /**
     * Finish replacements of files saved under a new name that were interrupted, and upload
     * the old files that are still needed.
     *
     * Runs after the other uploads: if this is what kills PHP, the new files are at least on the CDN.
     *
     * @param int $attachment_id Attachment ID.
     * @return WP_Error|null Error if there is still work left, so the attachment must not count as synced.
     */
    private function finish_conversions( $attachment_id ) {
        $main_file = get_attached_file( $attachment_id );

        foreach ( get_post_meta( $attachment_id, self::CONVERTED_PNG_META ) as $record ) {
            $old_file = dirname( $main_file ) . '/' . $record['old'];
            $new_file = dirname( $main_file ) . '/' . $record['new'];

            $metadata = wp_get_attachment_metadata( $attachment_id, true );

            // Finished, but for the CDN copy, see delete_replaced_files().
            if ( isset( $record['delete_after'] ) ) {
                // The attachment has the name again, e.g. after regenerating thumbnails. The
                // CDN copy is overwritten with the new file.
                if ( in_array( $record['old'], array_merge( array( wp_basename( $main_file ) ), $this->get_filenames_in_metadata( $metadata ) ), true ) ) {
                    delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
                } elseif ( ! $record['kept'] && $this->is_recorded_png( $old_file, $record ) && ! $this->is_served_locally( $attachment_id, $old_file ) && ! $this->get_filenames_used_elsewhere( $attachment_id, array( $record['old'] ) ) ) {
                    wp_delete_file( $old_file ); // PHP was killed before it was deleted.
                }
                continue;
            }

            // PHP may have been killed between the updates of the attachment itself.
            if ( $main_file === $new_file && ! $record['kept'] ) {
                if ( ! empty( $metadata['file'] ) && wp_basename( $metadata['file'] ) === $record['old'] ) {
                    $metadata['file'] = _wp_relative_upload_path( $new_file );
                    wp_update_attachment_metadata( $attachment_id, $metadata );
                }
                $file_type = wp_check_filetype( $new_file, wp_get_mime_types() );
                if ( $file_type['type'] && get_post_mime_type( $attachment_id ) !== $file_type['type'] ) {
                    wp_update_post( array( 'ID' => $attachment_id, 'post_mime_type' => $file_type['type'] ) );
                }
                $this->update_attachment_dimensions( $attachment_id, $new_file );
            }

            $in_use  = array_merge( array( wp_basename( $main_file ) ), $this->get_filenames_in_metadata( $metadata ) );
            $backups = $this->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) );

            // PHP was killed before the attachment got the new name, or the old file is gone or
            // was replaced since. Whatever is there now stays.
            if ( in_array( $record['old'], $in_use, true ) || ! $this->is_recorded_png( $old_file, $record ) ) {
                delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
                continue;
            }

            if ( $record['kept'] ) {
                continue;
            }

            // The attachment may have got other files since. Then the old file is the better one to refer to.
            if ( ! in_array( $record['new'], array_merge( $in_use, $backups ), true ) ) {
                $this->keep_png( $attachment_id, $record );
                continue;
            }

            $error = $this->replace_file( $old_file, $new_file, $attachment_id );
            if ( $error ) {
                return $error;
            }
        }

        // Links in content go to the CDN, where the old file may never have been. One kept after its
        // local copy was deleted is only on the CDN, see delete_replaced_file().
        foreach ( wp_list_filter( get_post_meta( $attachment_id, self::CONVERTED_PNG_META ), array( 'kept' => true ) ) as $record ) {
            $old_file = dirname( $main_file ) . '/' . $record['old'];
            if ( isset( $record['delete_after'] ) ) {
                continue;
            }
            $cdn_url  = bunny_net_offload_gelform()->storage->upload( $old_file, bunny_net_offload_gelform()->storage->path_to_remote_path( $old_file ) );
            if ( is_wp_error( $cdn_url ) ) {
                return $cdn_url;
            }
        }

        return null;
    }

    /**
     * Whether a file is still the one that was saved under a new name, not another one with its name.
     *
     * @param string $file   File path.
     * @param array  $record Record of the conversion.
     * @return bool
     */
    private function is_recorded_png( $file, $record ) {
        return is_readable( $file ) && md5_file( $file ) === $record['hash'];
    }

    /**
     * Schedule the daily deletion of replaced files' CDN copies, if it is missing.
     */
    public function ensure_cleanup_scheduled() {
        if ( bunny_net_offload_gelform()->is_configured() && ! wp_next_scheduled( self::DELETE_REPLACED_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DELETE_REPLACED_HOOK );
        }
    }

    /**
     * Delete the CDN copies of replaced files that are due (cron job).
     *
     * Runs as long as the time budget allows, and continues in a few minutes if that isn't enough.
     * A file that has to wait is checked again a day later, so it can't hold up the others.
     */
    public function delete_replaced_files() {
        global $wpdb;

        if ( ! bunny_net_offload_gelform()->is_configured() ) {
            return;
        }

        // Check Files takes the queue lock for a moment per attachment it requeues, and pauses if
        // it can't too often. It ends, and leaves pending records alone, so this can wait.
        if ( $this->is_repair_running() ) {
            wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::DELETE_REPLACED_HOOK );
            return;
        }

        // A sync may be working on the same records.
        if ( ! $this->hold_queue_lock() ) {
            wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::DELETE_REPLACED_HOOK );
            return;
        }

        // Often in the same cron request as process_queue(), so its time counts too.
        $start  = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
        $budget = $this->get_time_budget();

        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
                    INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
                    WHERE pm.meta_key = %s AND pm.meta_value LIKE %s ORDER BY pm.meta_id",
                    self::CONVERTED_PNG_META,
                    '%' . $wpdb->esc_like( '"delete_after"' ) . '%'
                )
            );

            // An attachment's files are searched for together.
            $due = array();
            foreach ( $rows as $row ) {
                $record = maybe_unserialize( $row->meta_value );
                if ( is_array( $record ) && isset( $record['delete_after'] ) && empty( $record['kept'] ) && $record['delete_after'] <= time() ) {
                    $due[ (int) $row->post_id ][] = $record;
                }
            }

            foreach ( $due as $attachment_id => $records ) {
                // wpdb may have reconnected, which drops the lock.
                if ( microtime( true ) - $start > $budget || ! $this->hold_queue_lock() || $this->is_repair_running() ) {
                    wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::DELETE_REPLACED_HOOK );
                    break;
                }

                $this->delete_replaced_files_of( $attachment_id, $records );
            }
        } finally {
            $this->release_queue_lock();
        }
    }

    /**
     * Whether Check Files is running.
     *
     * @return bool
     */
    private function is_repair_running() {
        $repair = bunny_net_offload_gelform()->repair;

        return $repair && $repair->is_running();
    }

    /**
     * Delete the CDN copies of an attachment's replaced files, if nothing needs them any more.
     *
     * Everything that decided that their local copies could go is checked again, as it may
     * have changed since. When in doubt, a file waits a day.
     *
     * @param int     $attachment_id Attachment ID.
     * @param array[] $records       Its due records.
     */
    private function delete_replaced_files_of( $attachment_id, $records ) {
        $ready = array();
        foreach ( $records as $record ) {
            if ( $this->is_replaced_file_unused( $attachment_id, $record ) ) {
                $ready[] = $record;
            }
        }

        if ( ! $ready ) {
            return;
        }

        // References added since are updated too. Searching for each file means scanning
        // posts, meta and options every time, so first look for any of them at once.
        $dir   = dirname( get_attached_file( $attachment_id ) );
        $found = $this->has_content_references( $dir, array_column( $ready, 'old' ) );

        foreach ( $ready as $record ) {
            $old_file = $dir . '/' . $record['old'];

            if ( null === $found ) {
                $this->postpone_replaced_file( $attachment_id, $record );
                continue;
            }

            if ( $found ) {
                $updated = $this->update_content_references( $old_file, $dir . '/' . $record['new'], $attachment_id );
                if ( null === $updated ) {
                    $this->postpone_replaced_file( $attachment_id, $record );
                    continue;
                }
                if ( ! $updated ) {
                    $this->keep_png( $attachment_id, $record );
                    continue;
                }
            }

            // A path that can't be deleted never will be. Other errors are tried again later;
            // a file that is already gone counts as deleted.
            $storage     = bunny_net_offload_gelform()->storage;
            $remote_path = $storage->path_to_remote_path( $old_file );
            $deleted     = $storage->delete( $remote_path );
            if ( is_wp_error( $deleted ) ) {
                if ( 'invalid_path' === $deleted->get_error_code() ) {
                    $this->keep_png( $attachment_id, $record );
                } else {
                    $this->postpone_replaced_file( $attachment_id, $record );
                }
                continue;
            }

            bunny_net_offload_gelform()->api->purge_url( $storage->get_cdn_url( $remote_path ), true );
            delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
        }
    }

    /**
     * Check whether the CDN copy of a replaced file may go, apart from references in content.
     *
     * Records that settle it otherwise are dropped, kept, or put off for a day.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        Its record, with 'delete_after'.
     * @return bool Whether only references in content are left to check.
     */
    private function is_replaced_file_unused( $attachment_id, $record ) {
        $main_file = get_attached_file( $attachment_id );
        $old_file  = dirname( $main_file ) . '/' . $record['old'];
        $in_use    = array_merge( array( wp_basename( $main_file ) ), $this->get_filenames_in_metadata( wp_get_attachment_metadata( $attachment_id, true ) ) );
        $backups   = $this->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) );

        // The attachment uses the name again, e.g. after regenerating thumbnails: the CDN copy is its own.
        if ( ! $main_file || in_array( $record['old'], $in_use, true ) ) {
            delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
            return false;
        }

        // Another attachment uses it, and deletes it with itself.
        $users = $this->get_attachments_using_files( $attachment_id, array( $record['old'] ) );
        if ( null === $users ) {
            $this->postpone_replaced_file( $attachment_id, $record );
            return false;
        }
        if ( $users ) {
            delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
            return false;
        }

        // Cached pages may link to the local copy, see is_served_locally(). Both copies wait.
        if ( $this->is_served_locally( $attachment_id, $old_file ) ) {
            $this->postpone_replaced_file( $attachment_id, $record );
            return false;
        }

        // PHP was killed before the local copy was deleted, or another plugin kept it from being
        // deleted, for a reason of its own.
        if ( $this->is_recorded_png( $old_file, $record ) ) {
            wp_delete_file( $old_file );
            clearstatcache();
            if ( file_exists( $old_file ) ) {
                $this->keep_png( $attachment_id, $record );
                return false;
            }
        }

        // Another file has the name now, which nothing records: leave its CDN copy alone.
        if ( file_exists( $old_file ) ) {
            delete_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( $record ) );
            return false;
        }

        // "Restore image" needs it, or references would go to a file the attachment no longer has.
        if ( in_array( $record['old'], $backups, true ) || ! in_array( $record['new'], array_merge( $in_use, $backups ), true ) ) {
            $this->keep_png( $attachment_id, $record );
            return false;
        }

        // Visitors are sent to the CDN URLs of attachments. Those name the new file only once
        // it is uploaded, also for translations.
        if ( ! get_post_meta( $attachment_id, '_bnog_synced', true ) || $this->is_cdn_url_recorded( bunny_net_offload_gelform()->storage->path_to_remote_path( $old_file ) ) ) {
            $this->postpone_replaced_file( $attachment_id, $record );
            return false;
        }

        return true;
    }

    /**
     * Check a replaced file again a day later.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $record        Its record.
     */
    private function postpone_replaced_file( $attachment_id, $record ) {
        update_post_meta( $attachment_id, self::CONVERTED_PNG_META, wp_slash( array_merge( $record, array( 'delete_after' => time() + DAY_IN_SECONDS ) ) ), $record );
    }

    /**
     * Whether any post, meta or option may refer to some of an attachment's old files.
     *
     * Searches like update_content_references(), without the patterns that decide, so a
     * match may be a false one.
     *
     * @param string   $dir   Folder of the files.
     * @param string[] $names Filenames.
     * @return bool|null Null if searching failed.
     */
    private function has_content_references( $dir, $names ) {
        global $wpdb;

        $base_dir = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
        $likes    = array();

        foreach ( $names as $name ) {
            $file = wp_normalize_path( $dir . '/' . $name );
            if ( 0 !== strpos( $file, $base_dir ) ) {
                continue;
            }
            foreach ( $this->get_reference_replacements( substr( $file, strlen( $base_dir ) ), $name ) as $replacement ) {
                $likes[] = '%' . str_replace( '-', '%', $wpdb->esc_like( $replacement['search'] ) ) . '%';
            }
        }

        if ( ! $likes ) {
            return false;
        }

        $queries = array(
            array( "SELECT 1 FROM {$wpdb->posts} WHERE (%s) LIMIT 1", 'post_content', array() ),
            array( "SELECT 1 FROM {$wpdb->postmeta} WHERE (%s) AND meta_key NOT LIKE %%s AND meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata') LIMIT 1", 'meta_value', array( '_bnog_%' ) ),
            array( "SELECT 1 FROM {$wpdb->termmeta} WHERE (%s) LIMIT 1", 'meta_value', array() ),
            array( "SELECT 1 FROM {$wpdb->options} WHERE (%s) AND option_name NOT LIKE %%s LIMIT 1", 'option_value', array( $wpdb->esc_like( 'bnog_' ) . '%' ) ),
        );

        foreach ( $queries as list( $sql, $column, $args ) ) {
            $condition = implode( ' OR ', array_fill( 0, count( $likes ), "{$column} LIKE %s" ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
            $result = $wpdb->query( $wpdb->prepare( sprintf( $sql, $condition ), array_merge( $likes, $args ) ) );

            if ( false === $result ) {
                return null;
            }
            if ( $result ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any attachment's CDN URLs still name a file.
     *
     * @param string $remote_path Path of the file on the CDN.
     * @return bool True if they do, or if that could not be checked.
     */
    private function is_cdn_url_recorded( $remote_path ) {
        global $wpdb;

        // By path: the CDN domain may have changed since the URL was saved.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->query(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND meta_value LIKE %s LIMIT 1",
                $wpdb->esc_like( '_bnog_cdn_url' ) . '%',
                '%/' . $wpdb->esc_like( ltrim( $remote_path, '/' ) )
            )
        );

        return false === $result || 0 < $result;
    }

    /**
     * Update references to a file when it is renamed (e.g. PNG to JPEG): in post content,
     * post meta, term meta and options, and in the records of other attachments that share
     * the file.
     *
     * Only references to this exact file change: see get_reference_replacements().
     *
     * @param string $old_file      Old file path, inside the uploads directory.
     * @param string $new_file      New file path, in the same directory.
     * @param int    $attachment_id Attachment the file belongs to. The caller updates its records.
     * @return bool|null Whether all references were updated, or null if searching for them failed.
     */
    public function update_content_references( $old_file, $new_file, $attachment_id ) {
        if ( $old_file === $new_file ) {
            return true;
        }

        $upload_dir = wp_get_upload_dir();
        $base_dir   = trailingslashit( wp_normalize_path( $upload_dir['basedir'] ) );
        $old_file   = wp_normalize_path( $old_file );

        if ( 0 !== strpos( $old_file, $base_dir ) ) {
            return true;
        }

        global $wpdb;

        $old_relative = substr( $old_file, strlen( $base_dir ) );
        $old_basename = wp_basename( $old_relative );
        $new_basename = wp_basename( $new_file );
        $new_relative = substr( $old_relative, 0, -strlen( $old_basename ) ) . $new_basename;
        $replacements = $this->get_reference_replacements( $old_relative, $new_basename );

        if ( ! $this->update_shared_attachments( $attachment_id, $old_relative, $new_file ) ) {
            return null;
        }

        // The LIKEs only narrow down the candidates; the patterns decide. Hyphens
        // become wildcards because they may be stored escaped.
        $likes = array();
        foreach ( $replacements as $replacement ) {
            $likes[] = '%' . str_replace( '-', '%', $wpdb->esc_like( $replacement['search'] ) ) . '%';
        }

        // A leading-wildcard LIKE can't use an index, so it runs only once.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $post_ids = array_map(
            'intval',
            $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE " . implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) ),
                    $likes
                )
            )
        );
        $updated  = 0;
        $complete = true;

        // get_col() returns an empty array if the query failed.
        if ( $wpdb->last_error ) {
            return null;
        }

        foreach ( $post_ids as $post_id ) {
            $result = $this->update_post_content_references( $post_id, $replacements );

            if ( $result ) {
                ++$updated;
            } elseif ( null === $result ) {
                $complete = false;
            }
        }

        // Update postmeta values safely — avoid SQL REPLACE() on serialized data
        // which would corrupt serialization string lengths. Attachments' own file
        // records are handled by update_shared_attachments().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $meta_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->postmeta} WHERE (" . implode( ' OR ', array_fill( 0, count( $likes ), 'meta_value LIKE %s' ) ) . ") AND meta_key NOT LIKE %s AND meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata')",
                array_merge( $likes, array( '_bnog_%' ) )
            )
        );

        if ( $wpdb->last_error ) {
            return null;
        }

        $complete = $this->update_meta_references( 'post', $meta_ids, $old_relative, $new_relative, $replacements ) && $complete;

        // Term meta, such as a category image.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $meta_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->termmeta} WHERE " . implode( ' OR ', array_fill( 0, count( $likes ), 'meta_value LIKE %s' ) ),
                $likes
            )
        );

        if ( $wpdb->last_error ) {
            return null;
        }

        $complete = $this->update_meta_references( 'term', $meta_ids, $old_relative, $new_relative, $replacements ) && $complete;

        // Options. Only plain strings are updated; arrays such as widgets and theme mods keep
        // the PNG. The plugin's own options hold names of files it works on.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $option_names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE (" . implode( ' OR ', array_fill( 0, count( $likes ), 'option_value LIKE %s' ) ) . ') AND option_name NOT LIKE %s',
                array_merge( $likes, array( $wpdb->esc_like( 'bnog_' ) . '%' ) )
            )
        );

        if ( $wpdb->last_error ) {
            return null;
        }

        $transform = function ( $value ) use ( $old_relative, $new_relative, $replacements ) {
            return $this->get_updated_reference_value( $value, $old_relative, $new_relative, $replacements );
        };

        foreach ( $option_names as $option_name ) {
            // Transients are caches, such as rendered HTML, and may never expire. Deleting
            // them makes them regenerate with the new name.
            if ( preg_match( '/^_(site_)?transient_(?!timeout_)/', $option_name, $matches ) ) {
                if ( ! $this->delete_cached_transient( $option_name, ! empty( $matches[1] ) ) ) {
                    $complete = false;
                }
                continue;
            }

            if ( null === $this->update_column_references( $wpdb->options, 'option_value', 'option_name', $option_name, $transform, 'option' ) ) {
                $complete = false;
            }
        }

        if ( $updated && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( sprintf( '[Bunny.net Offload] Updated %d post(s) referencing %s -> %s', $updated, $old_relative, $new_relative ) );
        }

        return $complete;
    }

    /**
     * Update the records of other attachments that share a renamed file.
     *
     * Media translation plugins create one attachment per language, all pointing at
     * the same main file and sizes. The old file will be deleted, so they must follow.
     *
     * @param int    $attachment_id Attachment being converted. Its own records are left to the caller.
     * @param string $old_relative  Old path of the main file or a size, relative to uploads.
     * @param string $new_file      New file path.
     * @return bool False if searching for them failed.
     */
    private function update_shared_attachments( $attachment_id, $old_relative, $new_file ) {
        global $wpdb;

        // Attachments with the renamed file as main file, or (when a size was renamed)
        // with the same main file as this attachment.
        $main_file  = get_post_meta( $attachment_id, '_wp_attached_file', true );
        $main_files = array( $old_relative, $main_file ? $main_file : $old_relative );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (%s, %s)",
                $main_files
            )
        );

        if ( $wpdb->last_error ) {
            return false;
        }

        $old_basename = wp_basename( $old_relative );
        $new_size     = array(
            'file'      => wp_basename( $new_file ),
            'mime-type' => wp_check_filetype( $new_file, wp_get_mime_types() )['type'],
        );

        // The conversion may also have resized the image.
        $image_size = file_exists( $new_file ) ? wp_getimagesize( $new_file ) : false;
        $dimensions = $image_size ? array( 'width' => $image_size[0], 'height' => $image_size[1] ) : array();

        foreach ( $rows as $row ) {
            $shared_id = (int) $row->post_id;

            // Compare again in PHP: the database collation ignores case and accents.
            if ( $shared_id === (int) $attachment_id || ! in_array( $row->meta_value, $main_files, true ) || 'attachment' !== get_post_type( $shared_id ) ) {
                continue;
            }

            if ( $row->meta_value === $old_relative ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update( $wpdb->posts, array( 'post_mime_type' => $new_size['mime-type'] ), array( 'ID' => $shared_id ), '%s', '%d' );
                clean_post_cache( $shared_id );
                // Last: if PHP is killed before this, the next attempt finds the attachment by its old path.
                update_attached_file( $shared_id, $new_file );
            }

            $metadata = wp_get_attachment_metadata( $shared_id, true );
            if ( ! is_array( $metadata ) ) {
                continue;
            }

            $new_metadata = $metadata;
            if ( isset( $metadata['file'] ) && $metadata['file'] === $old_relative ) {
                $new_metadata         = array_merge( $metadata, $dimensions );
                $new_metadata['file'] = get_post_meta( $shared_id, '_wp_attached_file', true );
            }
            if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
                foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                    if ( isset( $size_data['file'] ) && $size_data['file'] === $old_basename ) {
                        $new_metadata['sizes'][ $size_name ] = array_merge( $size_data, $new_size, $dimensions );
                    }
                }
            }
            if ( $new_metadata !== $metadata ) {
                wp_update_attachment_metadata( $shared_id, $new_metadata );
            }
        }

        return true;
    }

    /**
     * Apply replacements to one post's content.
     *
     * Not wp_update_post(): no revision, kses filtering or new modified date.
     *
     * @param int     $post_id      Post ID.
     * @param array[] $replacements Replacements from get_reference_replacements().
     * @return bool|null Whether the content was changed, or null if that failed.
     */
    private function update_post_content_references( $post_id, $replacements ) {
        global $wpdb;

        $transform = function ( $content ) use ( $replacements ) {
            return $this->replace_references( $content, $replacements );
        };

        return $this->update_column_references( $wpdb->posts, 'post_content', 'ID', (int) $post_id, $transform, 'post' );
    }

    /**
     * Update the references in one value in the database: a post's content or an option.
     *
     * The UPDATE only applies if the value is still what was read, so a save made in
     * between is never overwritten; the replacement is then retried on the new value.
     *
     * @param string     $table     Table name.
     * @param string     $column    Column with the value.
     * @param string     $id_column Column that identifies the row.
     * @param int|string $id        Value of that column.
     * @param callable   $transform Returns the new value, or null if it can't be updated.
     * @param string     $label     What the row is, for the log: 'post' or 'option'.
     * @return bool|null Whether the value was changed, or null if that failed.
     */
    private function update_column_references( $table, $column, $id_column, $id, $transform, $label ) {
        global $wpdb;

        $placeholder = is_int( $id ) ? '%d' : '%s';

        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            // The hash makes the comparison byte-exact, whatever the column's charset and collation.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT {$column}, SHA2({$column}, 256) AS value_hash FROM {$table} WHERE {$id_column} = {$placeholder}", $id ) );

            if ( ! $row ) {
                return $wpdb->last_error ? null : false;
            }

            $value     = $row->{$column};
            $new_value = $transform( $value );

            if ( null === $new_value ) {
                return null;
            }

            if ( $new_value === $value ) {
                return false;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $result = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table} SET {$column} = %s WHERE {$id_column} = {$placeholder} AND SHA2({$column}, 256) = %s",
                    $new_value,
                    $id,
                    $row->value_hash
                )
            );

            if ( $result ) {
                // The raw UPDATE bypasses WordPress, and a persistent object cache
                // would otherwise keep serving the old value.
                if ( $wpdb->posts === $table ) {
                    clean_post_cache( $id );
                } else {
                    $this->forget_cached_option( $id );
                }
                return true;
            }

            // A database error won't go away by retrying.
            if ( false === $result ) {
                break;
            }
        }

        bunny_net_offload_gelform()->log( sprintf( 'Could not update image references in %s %s after converting a file.', $label, $id ), 'error' );

        return null;
    }

    /**
     * Delete a transient found in the options table.
     *
     * @param string $option_name Option name, starting with _transient_ or _site_transient_.
     * @param bool   $site        Whether it is a site transient.
     * @return bool Whether it is gone.
     */
    private function delete_cached_transient( $option_name, $site ) {
        global $wpdb;

        $prefix = $site ? '_site_transient_' : '_transient_';
        $key    = substr( $option_name, strlen( $prefix ) );

        if ( $site ) {
            delete_site_transient( $key );
        } else {
            delete_transient( $key );
        }

        // With a persistent object cache, or on multisite for site transients, the API doesn't
        // use this row, but it can still be there from before.
        $deleted = true;
        foreach ( array( $option_name, $prefix . 'timeout_' . $key ) as $name ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( false === $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ) ) {
                $deleted = false;
            }
            $this->forget_cached_option( $name );
        }

        return $deleted;
    }

    /**
     * Update the references in meta values.
     *
     * @param string   $meta_type    'post' or 'term'.
     * @param string[] $meta_ids     IDs of the rows that may have references.
     * @param string   $old_relative Old path relative to uploads.
     * @param string   $new_relative New path relative to uploads.
     * @param array[]  $replacements Replacements from get_reference_replacements().
     * @return bool Whether all references were updated.
     */
    private function update_meta_references( $meta_type, $meta_ids, $old_relative, $new_relative, $replacements ) {
        global $wpdb;

        $complete = true;

        foreach ( $meta_ids as $meta_id ) {
            // Read each value (unserialized) right before writing it. The metadata API
            // has no conditional update by meta ID, so a tiny window remains in which
            // a concurrent save could be overwritten.
            $meta = get_metadata_by_mid( $meta_type, (int) $meta_id );

            if ( ! $meta ) {
                $complete = $complete && ! $wpdb->last_error;
                continue;
            }

            $original_string = (string) maybe_serialize( $meta->meta_value );
            $updated_string  = $this->get_updated_reference_value( $original_string, $old_relative, $new_relative, $replacements );

            if ( null === $updated_string ) {
                $complete = false;
                continue;
            }

            if ( $updated_string === $original_string ) {
                continue;
            }

            // Goes through the metadata API: serializes, clears the meta cache,
            // and fires updated_{$meta_type}_meta. Unlike update_post_meta(), it does
            // not unslash, so the value is passed as-is.
            if ( ! update_metadata_by_mid( $meta_type, (int) $meta_id, $updated_string ) ) {
                $complete = false;
            }
        }

        return $complete;
    }

    /**
     * Apply the replacements to a stored value.
     *
     * Arrays and objects (e.g. page builder data, theme mods) are only searched, not changed.
     *
     * @param string  $value        Value as stored, serialized if it is an array or object.
     * @param string  $old_relative Old path relative to uploads.
     * @param string  $new_relative New path relative to uploads.
     * @param array[] $replacements Replacements from get_reference_replacements().
     * @return string|null Updated value, or null if it has references that can't be updated.
     */
    private function get_updated_reference_value( $value, $old_relative, $new_relative, $replacements ) {
        // A value that is nothing but the uploads-relative path is a reference too.
        $updated = $value === $old_relative
            ? $new_relative
            : $this->replace_references( $value, $replacements );

        if ( null === $updated || ( is_serialized( $value ) && false !== strpos( $value, '"' . $old_relative . '"' ) ) ) {
            return null;
        }

        return $updated;
    }

    /**
     * Build the replacements that turn references to an uploaded file into its new name.
     *
     * A reference is an uploads location followed by the exact relative path, on any host
     * or none: content may use an old domain, and the URL rewriter treats any host as
     * local too. Matching the filename alone would also hit my-photo.png, or photo.png
     * in another folder.
     *
     * @param string $old_relative Old path relative to uploads (e.g. "2026/12/image.png").
     * @param string $new_basename New filename (e.g. "image.jpg").
     * @return array[] Each array with 'search' and 'replace' (filenames) and 'pattern' (regex).
     */
    private function get_reference_replacements( $old_relative, $new_basename ) {
        // The location must not be the tail of a longer name, such as old-uploads. It can
        // follow an encoded slash or quote, or a JSON-escaped quote or line break.
        $start     = '(?:(?<![\w.%~@+\x80-\xff-])|(?<=%2[2Ff]|\\\\u0022|\\\\[nrt]))';
        $locations = implode( '|', array_map( array( $this, 'get_path_pattern' ), $this->get_uploads_locations() ) );

        // The filename must end here: not photo.png.webp, photo.png-old or photo.png/.
        // URL-encoded text may only go on with a delimiter: white space " # & ' ) , ; < > ? \ ] | }.
        $encoded_delimiter = '(?:0[9AaDd]|2[023679Cc]|3[BbCcEeFf]|5[CcDd]|7[CcDd])';
        $end               = '(?![\w~@]|(?!-->)' . self::REFERENCE_HYPHEN . '|\.\w|%(?!' . $encoded_delimiter . ')|(?:\\\\|%5[Cc])*(?:/|%2[Ff]))';

        // Names with non-ASCII characters can be stored raw, URL-encoded or JSON-escaped.
        $encoders = array(
            'strval',
            'rawurlencode',
            function ( $name ) {
                return preg_replace_callback(
                    '/%[0-9A-F]{2}/',
                    function ( $matches ) {
                        return strtolower( $matches[0] );
                    },
                    rawurlencode( $name )
                );
            },
            function ( $name ) {
                return trim( (string) wp_json_encode( $name ), '"' );
            },
        );

        $replacements = array();
        foreach ( $encoders as $encoder ) {
            $path   = implode( '/', array_map( $encoder, explode( '/', $old_relative ) ) );
            $search = $encoder( wp_basename( $old_relative ) );

            // Encoding failed (invalid UTF-8): an empty search would match everything.
            if ( '' === $search ) {
                continue;
            }

            $folder = substr( $path, 0, -strlen( $search ) );

            // Keyed by path, since the encodings of a plain ASCII name are all the same.
            // \K keeps everything before the filename out of the match.
            $replacements[ $path ] = array(
                'search'  => $search,
                'replace' => $encoder( $new_basename ),
                'pattern' => '#' . $start . '(?:' . $locations . ')' . self::REFERENCE_SLASH
                    . ( '' === $folder ? '' : $this->get_path_pattern( $folder ) . self::REFERENCE_SLASH )
                    . '\K' . $this->get_path_pattern( $search ) . $end . '#',
            );
        }

        return $replacements;
    }

    /**
     * Locations that, followed by a relative path, refer to a file in this site's uploads.
     *
     * @return string[] Paths, starting with a host only where the path alone is ambiguous.
     */
    private function get_uploads_locations() {
        $upload_dir = wp_get_upload_dir();
        $base_dir   = wp_normalize_path( $upload_dir['basedir'] );
        $base_url   = preg_replace( '#^(?:https?:)?//#i', '', $upload_dir['baseurl'] );
        $base_path  = trim( (string) strstr( $base_url, '/' ), '/' );
        $cdn_path   = 'wp-content/uploads'; // Where BNOG_Bunny_Storage puts uploads.

        // With uploads at the root of a host, the path would match any /2026/12/photo.png.
        $locations = array( $base_dir, '' === $base_path ? $base_url : $base_path );

        // Uploads in a subfolder (multisite: uploads/sites/3) have the same CDN path as the
        // files of the main site, so there only the CDN hosts tell them apart.
        if ( ( is_multisite() && ! is_main_site() ) || false !== strpos( $base_dir, '/' . $cdn_path . '/' ) ) {
            $config = bunny_net_offload_gelform()->get_config();
            foreach ( array( 'cdn_url', 'custom_cdn_domain' ) as $key ) {
                if ( ! empty( $config[ $key ] ) ) {
                    $locations[] = preg_replace( '#^https?://#i', '', untrailingslashit( $config[ $key ] ) ) . '/' . $cdn_path;
                }
            }
        } else {
            $locations[] = $cdn_path;
        }

        return array_unique( $locations );
    }

    /**
     * Regex for a literal path or filename in any of the ways it can be stored.
     *
     * @param string $path Path, with forward slashes. Leading and trailing slashes are ignored.
     * @return string Regex, without delimiters (# is escaped).
     */
    private function get_path_pattern( $path ) {
        return strtr(
            preg_quote( trim( $path, '/' ), '#' ),
            array(
                '/'  => self::REFERENCE_SLASH,
                '\-' => self::REFERENCE_HYPHEN,
            )
        );
    }

    /**
     * Apply the replacements from get_reference_replacements() to a string.
     *
     * @param string  $text         Text to search.
     * @param array[] $replacements Replacements.
     * @return string|null Updated text, or null if it has references that can't be updated.
     */
    private function replace_references( $text, $replacements ) {
        $serialized = is_serialized( $text );

        foreach ( $replacements as $replacement ) {
            $result = preg_replace_callback(
                $replacement['pattern'],
                function ( $matches ) use ( $replacement ) {
                    // Keep hyphens escaped where they were: "--" must not appear in a block comment.
                    return false === stripos( $matches[0], '\u002d' )
                        ? $replacement['replace']
                        : str_replace( '-', '\u002d', $replacement['replace'] );
                },
                $text
            );

            if ( null === $result ) {
                bunny_net_offload_gelform()->log( sprintf( 'Could not search for references to %s: regex error %d.', $replacement['search'], preg_last_error() ), 'error' );
                return null;
            }

            // A name of another length would corrupt serialized data.
            if ( $serialized && $result !== $text ) {
                return null;
            }

            $text = $result;
        }

        return $text;
    }

    /**
     * Let the next sync retry attachments skipped as missing whose file is on disk under
     * the other Unicode form of its name.
     *
     * Earlier versions skipped them. Also those skipped because another attachment used
     * the stored name, once it no longer does. Only names with non-ASCII characters can
     * have another form, so only those are checked.
     */
    private function unskip_found_files() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT s.post_id, f.meta_value AS attached_file FROM {$wpdb->postmeta} s
                INNER JOIN {$wpdb->postmeta} f ON f.post_id = s.post_id AND f.meta_key = '_wp_attached_file'
                WHERE s.meta_key = '_bnog_sync_skipped' AND s.meta_value IN ( 'file_not_found', %s, %s )
                AND ( LENGTH( f.meta_value ) <> CHAR_LENGTH( f.meta_value ) OR f.meta_value REGEXP '[^ -~]' )",
                'bnog_rename_failed',
                self::NAME_IN_USE
            )
        );

        $basedir = wp_upload_dir( null, false )['basedir'];

        foreach ( $rows as $row ) {
            // As get_attached_file() does, without loading every row's meta into the cache.
            $file = apply_filters( 'get_attached_file', path_join( $basedir, $row->attached_file ), (int) $row->post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

            $found = $file ? $this->find_local_file( $file ) : '';

            // Still in use by another attachment: the sync would skip it again.
            if ( '' === $found || ( $found !== $file && is_wp_error( $this->check_name_users( (int) $row->post_id, $file, $found ) ) ) ) {
                continue;
            }

            delete_post_meta( (int) $row->post_id, '_bnog_synced' );
            delete_post_meta( (int) $row->post_id, '_bnog_sync_skipped' );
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

        // Check Files may be sending the same attachments back to the sync.
        if ( bunny_net_offload_gelform()->repair->is_running() ) {
            wp_send_json_error( array( 'message' => __( 'Please wait until Check Files has finished, or stop it.', 'bunny-net-offload-gelform' ) ) );
        }

        // Get resize option.
        $resize_before_sync = ! empty( $_POST['resize_before_sync'] );

        // Check if we should sync all files or just images.
        $config   = bunny_net_offload_gelform()->get_config();
        $sync_all = ! empty( $config['sync_all_files'] );

        // Get unsynced attachment IDs using direct SQL for better memory efficiency.
        global $wpdb;

        $this->unskip_found_files();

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

        // Keep those queued and still unsynced, e.g. because their files changed. The query
        // misses some, such as files of a type that is no longer synced.
        $queued = $this->get_unsynced_in_queue();
        $attachments = array_values( array_unique( array_merge( $queued, $attachments ) ) );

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
                'sync_id'            => wp_generate_uuid4(),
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

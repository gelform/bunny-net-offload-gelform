<?php
/**
 * Check Files: find and repair what earlier versions left behind.
 *
 * @package BunnyNetOffloadGelform
 * @since 1.0.28
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Checks every synced attachment in the background, on the CDN and in the database.
 *
 * Earlier versions could mark an attachment synced while some of its files never reached
 * the CDN, and with local files off even delete them. A PHP process killed during a
 * PNG-to-JPEG conversion could leave records and links pointing at the deleted PNG, and
 * images mapped to another format kept their old MIME type.
 *
 * Nothing is ever deleted here. Repairs only queue files for upload, correct records,
 * and update links to a converted PNG through BNOG_Media_Handler.
 *
 * @since 1.0.28
 */
class BNOG_Repair {

    /**
     * Option: IDs of the attachments still to check.
     *
     * @var string
     */
    const QUEUE_OPTION = 'bnog_repair_queue';

    /**
     * Option: progress and results of the current or last check.
     *
     * @var string
     */
    const STATUS_OPTION = 'bnog_repair_status';

    /**
     * Cron hook that checks the next attachments.
     *
     * @var string
     */
    const CRON_HOOK = 'bnog_process_repair_queue';

    /**
     * After this many attachments in a row whose files couldn't be checked, the check pauses.
     *
     * @var int
     */
    const MAX_UNCHECKED_IN_ROW = 10;

    /**
     * How many problems the status keeps to list on the Status tab. All are counted.
     *
     * @var int
     */
    const MAX_LISTED_PROBLEMS = 200;

    /**
     * File is on the CDN.
     *
     * @var string
     */
    const ON_CDN = 'on_cdn';

    /**
     * File is not on the CDN.
     *
     * @var string
     */
    const NOT_ON_CDN = 'not_on_cdn';

    /**
     * The CDN could not tell.
     *
     * @var string
     */
    const UNKNOWN = 'unknown';

    /**
     * Whether the last update_references() call changed anything.
     *
     * @var bool
     */
    private $last_update_changed = false;

    /**
     * Constructor.
     */
    public function __construct() {
        add_action( self::CRON_HOOK, array( $this, 'process_queue' ) );
        add_action( 'wp_ajax_bnog_check_files', array( $this, 'ajax_start' ) );
        add_action( 'wp_ajax_bnog_stop_check_files', array( $this, 'ajax_stop' ) );
    }

    /**
     * Whether a check is in progress.
     *
     * Without a scheduled run it was interrupted, and can be continued.
     *
     * @return bool
     */
    public function is_running() {
        $status = get_option( self::STATUS_OPTION, array() );

        return ! empty( $status['running'] )
            && ! empty( get_option( self::QUEUE_OPTION, array() ) )
            && wp_next_scheduled( self::CRON_HOOK );
    }

    /**
     * AJAX: start a check, or continue a paused or interrupted one.
     */
    public function ajax_start() {
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'bnog_admin_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'bunny-net-offload-gelform' ) ) );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bunny-net-offload-gelform' ) ) );
        }

        $media = bunny_net_offload_gelform()->media_handler;

        if ( $this->is_running() ) {
            wp_send_json_error( array( 'message' => __( 'The files are being checked already.', 'bunny-net-offload-gelform' ) ) );
        }

        // Both change the same files and records.
        $sync_status = get_option( BNOG_Media_Handler::STATUS_OPTION, array() );
        if ( ( ! empty( $sync_status['running'] ) && get_option( BNOG_Media_Handler::QUEUE_OPTION, array() ) ) || $media->is_deleting_local_files() ) {
            wp_send_json_error( array( 'message' => __( 'Please wait until the sync or the deletion of local files has finished.', 'bunny-net-offload-gelform' ) ) );
        }

        $queue  = $media->get_fresh_option( self::QUEUE_OPTION );
        $status = $media->get_fresh_option( self::STATUS_OPTION );

        if ( ! empty( $_POST['continue'] ) && $queue ) {
            $status['running'] = true;
            unset( $status['paused_reason'] );
            $status['unchecked_in_row'] = 0;
        } else {
            global $wpdb;

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $queue = array_map(
                'intval',
                $wpdb->get_col(
                    "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
                    INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                    WHERE pm.meta_key = '_bnog_synced'
                    AND p.post_type = 'attachment'
                    AND p.post_status = 'inherit'
                    ORDER BY pm.post_id"
                )
            );

            if ( ! $queue ) {
                delete_option( self::QUEUE_OPTION );
                wp_send_json_success(
                    array(
                        'message' => __( 'There is nothing to check: no files are on the CDN yet.', 'bunny-net-offload-gelform' ),
                        'total'   => 0,
                    )
                );
            }

            $status = array(
                'running'  => true,
                'check_id' => wp_generate_uuid4(),
                'started'  => time(),
                'total'    => count( $queue ),
            );
        }

        update_option( self::QUEUE_OPTION, $queue, false );
        update_option( self::STATUS_OPTION, $status, false );

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_single_event( time(), self::CRON_HOOK );
        }

        wp_send_json_success(
            array(
                'message' => __( 'Checking files in the background. The page will refresh.', 'bunny-net-offload-gelform' ),
                'total'   => count( $queue ),
            )
        );
    }

    /**
     * AJAX: stop the check. Repairs made so far stay.
     */
    public function ajax_stop() {
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'bnog_admin_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'bunny-net-offload-gelform' ) ) );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bunny-net-offload-gelform' ) ) );
        }

        delete_option( self::QUEUE_OPTION );
        wp_clear_scheduled_hook( self::CRON_HOOK );

        $status             = bunny_net_offload_gelform()->media_handler->get_fresh_option( self::STATUS_OPTION );
        $status['running']  = false;
        $status['stopped']  = true;
        $status['finished'] = time();
        update_option( self::STATUS_OPTION, $status, false );

        wp_send_json_success( array( 'message' => __( 'Check stopped.', 'bunny-net-offload-gelform' ) ) );
    }

    /**
     * Check queued attachments until all are done, the check is stopped or time is up (cron job).
     */
    public function process_queue() {
        $media       = bunny_net_offload_gelform()->media_handler;
        $start_time  = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
        $time_budget = $media->get_time_budget();
        $status      = $media->get_fresh_option( self::STATUS_OPTION );

        if ( empty( $status['running'] ) ) {
            return;
        }

        // A run that takes longer than a minute can overlap with the next one.
        if ( ! $this->take_lock() ) {
            return;
        }

        // A fatal error skips "finally", and a persistent connection would then keep the lock.
        register_shutdown_function( array( $this, 'release_lock' ) );

        try {
            // Schedule the next run first, so the check goes on even if this one is killed.
            if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
                wp_schedule_single_event( time() + 1, self::CRON_HOOK );
            }

            $this->recover_interrupted_item();

            $checked = 0;

            while ( true ) {
                $queue  = $media->get_fresh_option( self::QUEUE_OPTION );
                $status = $media->get_fresh_option( self::STATUS_OPTION );

                if ( ! $queue ) {
                    $this->finish();
                    return;
                }

                // Stopped, or paused.
                if ( empty( $status['running'] ) ) {
                    wp_clear_scheduled_hook( self::CRON_HOOK );
                    return;
                }

                // Always check one: the request may have used up its time before it got here.
                if ( $checked && microtime( true ) - $start_time >= $time_budget ) {
                    return;
                }

                $attachment_id = (int) reset( $queue );
                $check_id      = $status['check_id'];

                // Note what is being checked, for the next run in case this one is killed.
                $status['current'] = $attachment_id;
                update_option( self::STATUS_OPTION, $status, false );
                update_option( self::QUEUE_OPTION, array_values( array_diff( $queue, array( $attachment_id ) ) ), false );

                $result = $this->check_attachment( $attachment_id );
                ++$checked;

                // A new check has started since: its results are its own.
                $status = $media->get_fresh_option( self::STATUS_OPTION );
                if ( empty( $status['check_id'] ) || $check_id !== $status['check_id'] ) {
                    return;
                }

                unset( $status['current'] );
                $status = $this->add_result( $status, $attachment_id, $result );
                update_option( self::STATUS_OPTION, $status, false );
            }
        } finally {
            $this->release_lock();
        }
    }

    /**
     * Count the attachment that a killed run was checking as a problem.
     */
    private function recover_interrupted_item() {
        $status = bunny_net_offload_gelform()->media_handler->get_fresh_option( self::STATUS_OPTION );

        if ( empty( $status['current'] ) ) {
            return;
        }

        $attachment_id = (int) $status['current'];
        unset( $status['current'] );

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log( sprintf( '[Bunny.net Offload] PHP was stopped while checking the files of attachment %d, probably at its memory or time limit.', $attachment_id ) );

        $result = $this->new_result();
        $this->add_problem( $result, '', 'interrupted' );

        update_option( self::STATUS_OPTION, $this->add_result( $status, $attachment_id, $result ), false );
    }

    /**
     * Mark the check as finished.
     */
    private function finish() {
        wp_clear_scheduled_hook( self::CRON_HOOK );

        $status = bunny_net_offload_gelform()->media_handler->get_fresh_option( self::STATUS_OPTION );

        if ( ! empty( $status['running'] ) ) {
            $status['running']  = false;
            $status['finished'] = time();
            update_option( self::STATUS_OPTION, $status, false );
        }
    }

    /**
     * Add the result for one attachment to the status.
     *
     * @param array $status        Check status.
     * @param int   $attachment_id Attachment ID.
     * @param array $result        Result from check_attachment().
     * @return array Updated status.
     */
    private function add_result( $status, $attachment_id, $result ) {
        $status['processed'] = isset( $status['processed'] ) ? $status['processed'] + 1 : 1;

        foreach ( array( 'requeued', 'mime_fixed', 'records_fixed', 'references_fixed' ) as $key ) {
            if ( $result[ $key ] ) {
                $status[ $key ] = isset( $status[ $key ] ) ? $status[ $key ] + 1 : 1;
            }
        }

        foreach ( $result['problems'] as $problem ) {
            $status['problem_count'] = isset( $status['problem_count'] ) ? $status['problem_count'] + 1 : 1;

            if ( ! isset( $status['problems'] ) || count( $status['problems'] ) < self::MAX_LISTED_PROBLEMS ) {
                $status['problems'][] = array_merge( array( 'id' => $attachment_id ), $problem );
            }

            bunny_net_offload_gelform()->log( sprintf( 'Check Files: attachment %d, %s: %s', $attachment_id, $problem['file'], $problem['reason'] ), 'warning' );
        }

        // Bunny may be unreachable: don't go through the whole library like that.
        $status['unchecked_in_row'] = $result['unchecked'] ? ( isset( $status['unchecked_in_row'] ) ? $status['unchecked_in_row'] + 1 : 1 ) : 0;

        if ( $status['unchecked_in_row'] >= self::MAX_UNCHECKED_IN_ROW ) {
            $status['running']       = false;
            $status['paused_reason'] = __( 'The check paused because the CDN could not be reached for several images in a row. Check that your site can connect to Bunny.net, then continue the check.', 'bunny-net-offload-gelform' );
        }

        return $status;
    }

    /**
     * An empty result.
     *
     * @return array
     */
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

    /**
     * Add a problem to a result.
     *
     * @param array  $result Result.
     * @param string $file   Filename, or empty for the attachment as a whole.
     * @param string $reason Reason code, see get_reason_message().
     */
    private function add_problem( &$result, $file, $reason ) {
        // Once per attachment: if the CDN can't be reached, it can't be for any of its files.
        if ( 'unchecked' === $reason ) {
            if ( $result['unchecked'] ) {
                return;
            }
            $result['unchecked'] = true;
            $file                = '';
        }

        $result['problems'][] = array(
            'file'   => $file,
            'reason' => $reason,
        );
    }

    /**
     * Check one attachment and repair what can be repaired.
     *
     * @param int $attachment_id Attachment ID.
     * @return array Result: what was repaired, and the problems that remain.
     */
    public function check_attachment( $attachment_id ) {
        $result = $this->new_result();

        if ( ! get_post_meta( $attachment_id, '_wp_attached_file', true ) ) {
            $this->add_problem( $result, '', 'no_file' );
            return $result;
        }

        // Since v1.0.27 such conversions are recorded, and finished by the next sync.
        $recorded_conversion = (bool) get_post_meta( $attachment_id, BNOG_Media_Handler::CONVERTED_PNG_META );

        if ( ! $recorded_conversion ) {
            $this->repair_converted_records( $attachment_id, $result );
        }

        $this->repair_mime_types( $attachment_id, $result );
        $this->check_cdn( $attachment_id, $result );

        if ( ! $recorded_conversion ) {
            $this->repair_png_references( $attachment_id, $result );
        }

        return $result;
    }

    /**
     * Point records at the JPEG of a PNG that a killed conversion deleted, before v1.0.27.
     *
     * The image processor deleted the PNG as soon as the JPEG was written. If PHP was then
     * killed, the attachment kept naming the PNG, as its main file or a size.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $result        Result to add to.
     */
    private function repair_converted_records( $attachment_id, &$result ) {
        $media     = bunny_net_offload_gelform()->media_handler;
        $main_file = get_attached_file( $attachment_id );
        $dir       = dirname( $main_file );
        $metadata  = wp_get_attachment_metadata( $attachment_id, true );
        $metadata  = is_array( $metadata ) ? $metadata : array();
        $sizes     = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();
        $own_names = array_merge(
            array( wp_basename( $main_file ) ),
            $media->get_filenames_in_metadata( $metadata ),
            $media->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) )
        );
        $renames   = array(); // PNG name => name of its JPEG.

        foreach ( array_unique( array_merge( array( wp_basename( $main_file ) ), array_filter( array_column( $sizes, 'file' ), 'is_string' ) ) ) as $name ) {
            if ( ! preg_match( '/\.png$/i', $name ) || file_exists( $dir . '/' . $name ) ) {
                continue;
            }

            $converted = $this->find_converted_file( $dir, $name );

            // The attachment already uses that file for something else.
            if ( ! $converted || in_array( $converted, $own_names, true ) ) {
                continue;
            }

            // On the CDN, the record still works.
            $state = $this->get_cdn_state( $dir . '/' . $name );
            if ( self::UNKNOWN === $state ) {
                $this->add_problem( $result, $name, 'unchecked' );
            }
            if ( self::NOT_ON_CDN === $state ) {
                $renames[ $name ] = $converted;
            }
        }

        // A file another attachment uses isn't this one's conversion.
        if ( $renames ) {
            $renames = array_diff( $renames, $media->get_filenames_used_elsewhere( $attachment_id, array_values( $renames ) ) );
        }

        if ( ! $renames ) {
            return;
        }

        foreach ( $renames as $png => $converted ) {
            $new_file   = $dir . '/' . $converted;
            $mime_type  = wp_check_filetype( $new_file, wp_get_mime_types() )['type'];
            $image_size = wp_getimagesize( $new_file );
            $dimensions = $image_size ? array( 'width' => $image_size[0], 'height' => $image_size[1] ) : array();

            if ( wp_basename( $main_file ) === $png ) {
                update_attached_file( $attachment_id, $new_file );
                $metadata         = array_merge( $metadata, $dimensions );
                $metadata['file'] = _wp_relative_upload_path( $new_file );
                clearstatcache( true, $new_file );
                $metadata['filesize'] = filesize( $new_file );
                $this->set_mime_type( $attachment_id, $mime_type );
            }

            foreach ( $sizes as $size_name => $size_data ) {
                if ( isset( $size_data['file'] ) && $size_data['file'] === $png ) {
                    $metadata['sizes'][ $size_name ] = array_merge( $size_data, $dimensions, array( 'file' => $converted, 'mime-type' => $mime_type ) );
                }
            }
        }

        wp_update_attachment_metadata( $attachment_id, $metadata );
        $result['records_fixed'] = true;

        // CDN URLs of the PNGs lead nowhere. Without them visitors get the local JPEG until it is uploaded.
        foreach ( preg_grep( '/^_bnog_cdn_url/', array_keys( (array) get_post_meta( $attachment_id ) ) ) as $meta_key ) {
            if ( isset( $renames[ wp_basename( (string) get_post_meta( $attachment_id, $meta_key, true ) ) ] ) ) {
                delete_post_meta( $attachment_id, $meta_key );
            }
        }

        bunny_net_offload_gelform()->log( sprintf( 'Check Files: attachment %d now uses %s instead of the deleted %s.', $attachment_id, implode( ', ', $renames ), implode( ', ', array_keys( $renames ) ) ), 'info' );

        // Links to the PNG, also in the records of attachments sharing it.
        foreach ( $renames as $png => $converted ) {
            if ( true !== $this->update_references( $dir . '/' . $png, $dir . '/' . $converted, $attachment_id ) ) {
                $this->add_problem( $result, $png, 'references' );
            }
        }
    }

    /**
     * Find the file a PNG was converted to, beside it.
     *
     * Only the plain name: a JPEG that had to be numbered (photo-1.jpg) isn't recognised.
     *
     * @param string $dir  Folder.
     * @param string $name Filename of the PNG.
     * @return string Filename, or empty if there is none.
     */
    private function find_converted_file( $dir, $name ) {
        $stem       = pathinfo( $name, PATHINFO_FILENAME );
        $extensions = array( 'jpg' );

        // The site may map JPEG to another format (image_editor_output_format).
        $formats = apply_filters( 'image_editor_output_format', array(), $dir . '/' . $stem . '.jpg', 'image/jpeg' );
        if ( ! empty( $formats['image/jpeg'] ) && function_exists( 'wp_get_default_extension_for_mime_type' ) ) {
            $extensions[] = wp_get_default_extension_for_mime_type( $formats['image/jpeg'] );
        }

        foreach ( array_filter( $extensions ) as $extension ) {
            $file = $dir . '/' . $stem . '.' . $extension;

            if ( is_file( $file ) && wp_getimagesize( $file ) ) {
                return wp_basename( $file );
            }
        }

        return '';
    }

    /**
     * Correct the MIME types that conversions recorded as image/jpeg before v1.0.27, when the
     * site maps JPEG to another format (image_editor_output_format).
     *
     * Only image/jpeg is corrected. WordPress itself keeps the uploaded type when it maps the
     * main file to another format, so for the main file also only if it wasn't uploaded as JPEG.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $result        Result to add to.
     */
    private function repair_mime_types( $attachment_id, &$result ) {
        $main_file = get_attached_file( $attachment_id );
        $dir       = dirname( $main_file );
        $expected  = $this->get_image_type( $main_file );
        $uploaded  = wp_check_filetype( (string) wp_parse_url( (string) get_post_field( 'guid', $attachment_id ), PHP_URL_PATH ), wp_get_mime_types() )['type'];

        if ( $expected && 'image/jpeg' === get_post_mime_type( $attachment_id ) && 'image/jpeg' !== $expected && 'image/jpeg' !== $uploaded ) {
            $this->set_mime_type( $attachment_id, $expected );
            $result['mime_fixed'] = true;
        }

        $metadata = wp_get_attachment_metadata( $attachment_id, true );

        if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
            return;
        }

        $changed = false;

        foreach ( $metadata['sizes'] as $size_name => $size_data ) {
            if ( empty( $size_data['file'] ) || ! is_string( $size_data['file'] ) || ! isset( $size_data['mime-type'] ) || 'image/jpeg' !== $size_data['mime-type'] ) {
                continue;
            }

            $expected = $this->get_image_type( $dir . '/' . $size_data['file'] );

            if ( $expected && 'image/jpeg' !== $expected ) {
                $metadata['sizes'][ $size_name ]['mime-type'] = $expected;
                $changed = true;
            }
        }

        if ( $changed ) {
            wp_update_attachment_metadata( $attachment_id, $metadata );
            $result['mime_fixed'] = true;
        }
    }

    /**
     * Get the image type of a file, by its extension.
     *
     * A local copy must agree: WordPress names images by their content, so if it doesn't,
     * something else is wrong and the record stays.
     *
     * @param string $file File path.
     * @return string MIME type, or empty if it isn't an image or is in doubt.
     */
    private function get_image_type( $file ) {
        $type = (string) wp_check_filetype( $file, wp_get_mime_types() )['type'];

        if ( 0 !== strpos( $type, 'image/' ) ) {
            return '';
        }

        if ( file_exists( $file ) && wp_get_image_mime( $file ) !== $type ) {
            return '';
        }

        return $type;
    }

    /**
     * Set the MIME type of an attachment.
     *
     * Not wp_update_post(): that would change the modified date and run every save hook.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $mime_type     MIME type.
     */
    private function set_mime_type( $attachment_id, $mime_type ) {
        global $wpdb;

        if ( ! $mime_type || get_post_mime_type( $attachment_id ) === $mime_type ) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update( $wpdb->posts, array( 'post_mime_type' => $mime_type ), array( 'ID' => $attachment_id ), '%s', '%d' );
        clean_post_cache( $attachment_id );
    }

    /**
     * Check that the attachment's files are on the CDN, and queue those that are only here.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $result        Result to add to.
     */
    private function check_cdn( $attachment_id, &$result ) {
        $main_file  = get_attached_file( $attachment_id );
        $dir        = dirname( $main_file );
        $metadata   = wp_get_attachment_metadata( $attachment_id, true );
        $main_local = file_exists( $main_file );
        $files      = array( wp_basename( $main_file ) => 'main' );
        $to_upload  = array();

        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size_data ) {
                // Sizes without a filename (SVG) have no file.
                if ( ! empty( $size_data['file'] ) && is_string( $size_data['file'] ) && ! isset( $files[ $size_data['file'] ] ) ) {
                    $files[ $size_data['file'] ] = 'size';
                }
            }
        }

        // The video and poster of an animated GIF.
        foreach ( BNOG_Media_Handler::COMPANION_KEYS as $key ) {
            if ( ! empty( $metadata[ $key ] ) && is_string( $metadata[ $key ] ) && ! isset( $files[ $metadata[ $key ] ] ) ) {
                $files[ $metadata[ $key ] ] = 'companion';
            }
        }

        // Not original_image: the full-size original of a scaled image is never uploaded.

        foreach ( $files as $name => $kind ) {
            $file  = $dir . '/' . $name;
            $state = $this->get_cdn_state( $file );

            if ( self::ON_CDN === $state ) {
                continue;
            }

            if ( self::UNKNOWN === $state ) {
                $this->add_problem( $result, $name, 'unchecked' );
                continue;
            }

            if ( file_exists( $file ) ) {
                $to_upload[] = $file;
            } elseif ( 'size' === $kind && $main_local ) {
                $this->add_problem( $result, $name, 'missing_size' );
            } else {
                $this->add_problem( $result, $name, 'missing' );
            }
        }

        if ( ! $to_upload ) {
            return;
        }

        // Without the main file, or a record of it on the CDN, a sync can't upload the sizes.
        if ( ! $main_local && ! get_post_meta( $attachment_id, '_bnog_cdn_url', true ) ) {
            foreach ( $to_upload as $file ) {
                $this->add_problem( $result, wp_basename( $file ), 'not_uploadable' );
            }
            return;
        }

        $this->requeue( $attachment_id, $to_upload );
        $result['requeued'] = true;
    }

    /**
     * Leave an attachment to the next sync, which uploads the given files.
     *
     * @param int      $attachment_id Attachment ID.
     * @param string[] $files         Local files that are not on the CDN.
     */
    private function requeue( $attachment_id, $files ) {
        delete_post_meta( $attachment_id, '_bnog_synced' );

        // Until then visitors get the local copies, see BNOG_URL_Rewriter. The sync replaces this list.
        $recorded = get_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META );
        foreach ( $files as $file ) {
            $relative = _wp_relative_upload_path( $file );
            if ( ! in_array( $relative, $recorded, true ) ) {
                add_post_meta( $attachment_id, BNOG_Media_Handler::FAILED_FILE_META, wp_slash( $relative ) );
            }
        }
        bunny_net_offload_gelform()->url_rewriter->clear_failed_files_cache();

        // A running sync takes it too. Not bulk processing: that would also resize it.
        $media       = bunny_net_offload_gelform()->media_handler;
        $sync_status = $media->get_fresh_option( BNOG_Media_Handler::STATUS_OPTION );
        if ( ! empty( $sync_status['running'] ) && empty( $sync_status['resize_before_sync'] ) && $media->get_fresh_option( BNOG_Media_Handler::QUEUE_OPTION ) ) {
            $media->add_to_queue( $attachment_id );
        }

        bunny_net_offload_gelform()->log( sprintf( 'Check Files: attachment %d needs to upload %s.', $attachment_id, implode( ', ', array_map( 'wp_basename', $files ) ) ), 'info' );
    }

    /**
     * Update links to PNGs that a killed conversion deleted before v1.0.27, where the attachment already uses the JPEG.
     *
     * Only for attachments uploaded as PNG, as their GUID tells, so links to an unrelated
     * PNG of the same name aren't touched.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $result        Result to add to.
     */
    private function repair_png_references( $attachment_id, &$result ) {
        $media     = bunny_net_offload_gelform()->media_handler;
        $main_file = get_attached_file( $attachment_id );
        $guid_path = (string) wp_parse_url( (string) get_post_field( 'guid', $attachment_id ), PHP_URL_PATH );

        if ( ! preg_match( '/\.png$/i', $guid_path ) || preg_match( '/\.png$/i', $main_file ) ) {
            return;
        }

        $dir        = dirname( $main_file );
        $metadata   = wp_get_attachment_metadata( $attachment_id, true );
        $metadata   = is_array( $metadata ) ? $metadata : array();
        $sizes      = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();
        $names      = array_merge( array( wp_basename( $main_file ) ), array_filter( array_column( $sizes, 'file' ), 'is_string' ) );
        $candidates = array(); // PNG name => name of the file it became.

        foreach ( array_unique( $names ) as $name ) {
            if ( ! preg_match( '/\.png$/i', $name ) ) {
                $candidates[ pathinfo( $name, PATHINFO_FILENAME ) . '.png' ] = $name;
            }
        }

        // A PNG that is still here, or that the attachment still has (its original_image, a
        // backup before editing), or another attachment uses, isn't a broken link.
        $own_names  = array_merge(
            $names,
            $media->get_filenames_in_metadata( $metadata ),
            $media->get_filenames_in_metadata( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) )
        );
        $candidates = array_diff_key( $candidates, array_flip( $own_names ) );

        foreach ( array_keys( $candidates ) as $png ) {
            if ( file_exists( $dir . '/' . $png ) ) {
                unset( $candidates[ $png ] );
            }
        }

        if ( ! $candidates ) {
            return;
        }

        $candidates = array_diff_key( $candidates, array_flip( $media->get_filenames_used_elsewhere( $attachment_id, array_keys( $candidates ) ) ) );

        if ( ! $candidates || ! $this->may_have_references( array_keys( $candidates ) ) ) {
            return;
        }

        foreach ( $candidates as $png => $name ) {
            // Links to a PNG on the CDN still work.
            $state = $this->get_cdn_state( $dir . '/' . $png );

            if ( self::UNKNOWN === $state ) {
                $this->add_problem( $result, $png, 'unchecked' );
                continue;
            }

            if ( self::ON_CDN === $state ) {
                continue;
            }

            $updated = $this->update_references( $dir . '/' . $png, $dir . '/' . $name, $attachment_id );

            if ( true !== $updated ) {
                $this->add_problem( $result, $png, 'references' );
            } elseif ( $this->last_update_changed ) {
                $result['references_fixed'] = true;
            }
        }
    }

    /**
     * Update the references to a file through the media handler, noting whether anything changed.
     *
     * @param string $old_file      Old file path.
     * @param string $new_file      New file path, in the same folder.
     * @param int    $attachment_id Attachment that has the new file.
     * @return bool|null Whether all references were updated, or null if searching for them failed.
     */
    private function update_references( $old_file, $new_file, $attachment_id ) {
        $this->last_update_changed = false;

        // The media handler doesn't count its updates, but every one goes through the cache or meta API.
        $note = function () {
            $this->last_update_changed = true;
        };
        $hooks = array( 'clean_post_cache', 'updated_post_meta', 'updated_option', 'updated_term_meta' );

        foreach ( $hooks as $hook ) {
            add_action( $hook, $note );
        }

        try {
            return bunny_net_offload_gelform()->media_handler->update_content_references( $old_file, $new_file, $attachment_id );
        } finally {
            foreach ( $hooks as $hook ) {
                remove_action( $hook, $note );
            }
        }
    }

    /**
     * Whether content may refer to any of the given files: a quick test before the real search.
     *
     * Looks for what the names have in common followed by "png", in the places the media handler
     * searches. Hyphens can be stored escaped, so they match anything.
     *
     * @param string[] $names Filenames in one folder.
     * @return bool False only if there are certainly no references.
     */
    private function may_have_references( $names ) {
        global $wpdb;

        $start = pathinfo( $names[0], PATHINFO_FILENAME );
        foreach ( $names as $name ) {
            while ( '' !== $start && ( 0 !== strpos( $name, $start ) || ! preg_match( '//u', $start ) ) ) {
                $start = (string) substr( $start, 0, -1 );
            }
        }

        if ( '' === $start ) {
            return true;
        }

        // Names can be stored raw, URL-encoded or JSON-escaped.
        $likes = array();
        foreach ( array_unique( array( $start, rawurlencode( $start ), strtolower( rawurlencode( $start ) ), trim( (string) wp_json_encode( $start ), '"' ) ) ) as $encoded ) {
            if ( '' !== $encoded ) {
                $likes[] = '%' . str_replace( '-', '%', $wpdb->esc_like( $encoded ) ) . '%png%';
            }
        }

        $where = function ( $column ) use ( $likes ) {
            return '(' . implode( ' OR ', array_fill( 0, count( $likes ), $column . ' LIKE %s' ) ) . ')';
        };

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT EXISTS( SELECT 1 FROM {$wpdb->posts} WHERE " . $where( 'post_content' ) . ' )
                OR EXISTS( SELECT 1 FROM ' . $wpdb->postmeta . ' WHERE ' . $where( 'meta_value' ) . " AND meta_key NOT IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) )
                OR EXISTS( SELECT 1 FROM {$wpdb->options} WHERE " . $where( 'option_value' ) . ' )
                OR EXISTS( SELECT 1 FROM ' . $wpdb->termmeta . ' WHERE ' . $where( 'meta_value' ) . ' )',
                array_merge( $likes, $likes, $likes, $likes )
            )
        );

        // If the query failed, let the real search decide.
        return null === $found || '0' !== (string) $found;
    }

    /**
     * Find out whether a file is on the CDN.
     *
     * Asks the pull zone, like Delete Local Files. Only a 404 counts as missing: anything
     * else, such as a timeout, says nothing.
     *
     * @param string $file Local file path.
     * @return string ON_CDN, NOT_ON_CDN or UNKNOWN.
     */
    private function get_cdn_state( $file ) {
        $storage = bunny_net_offload_gelform()->storage;
        $url     = $storage->get_cdn_url( $storage->path_to_remote_path( $file ) );

        if ( ! $url ) {
            return self::UNKNOWN;
        }

        $response = wp_remote_head(
            $url,
            array(
                'timeout'     => 10,
                'redirection' => 0,
            )
        );

        if ( is_wp_error( $response ) ) {
            return self::UNKNOWN;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );

        if ( 200 === $code ) {
            return self::ON_CDN;
        }

        return 404 === $code ? self::NOT_ON_CDN : self::UNKNOWN;
    }

    /**
     * Get the name of the lock that keeps runs from overlapping, unique to this site.
     *
     * @return string
     */
    private function get_lock_name() {
        global $wpdb;

        return 'bnog_repair_' . md5( DB_NAME . '|' . $wpdb->prefix );
    }

    /**
     * Take the lock. MySQL frees it when the connection ends, so a killed run can't keep it.
     *
     * @return bool False if another run has it.
     */
    private function take_lock() {
        global $wpdb;

        $suppressed = $wpdb->suppress_errors();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $this->get_lock_name() ) );
        $wpdb->suppress_errors( $suppressed );

        // NULL: this database doesn't support locks, so do without.
        return null === $held || 1 === (int) $held;
    }

    /**
     * Release the lock, if this request has it.
     */
    public function release_lock() {
        global $wpdb;

        $suppressed = $wpdb->suppress_errors();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->get_lock_name() ) );
        $wpdb->suppress_errors( $suppressed );
    }

    /**
     * Explain a problem.
     *
     * @param string $reason Reason code.
     * @return string
     */
    private function get_reason_message( $reason ) {
        switch ( $reason ) {
            case 'missing':
                return __( 'Missing on this server and on the CDN. Upload the file again.', 'bunny-net-offload-gelform' );
            case 'missing_size':
                return __( 'Missing on this server and on the CDN. Regenerating the thumbnails of this image recreates it.', 'bunny-net-offload-gelform' );
            case 'not_uploadable':
                return __( 'Only on this server, and can\'t be uploaded because the main file is missing.', 'bunny-net-offload-gelform' );
            case 'references':
                return __( 'Some links to this deleted PNG could not be updated. Run the check again; if this stays, change them by hand.', 'bunny-net-offload-gelform' );
            case 'unchecked':
                return __( 'Could not check its files on the CDN. Run the check again later.', 'bunny-net-offload-gelform' );
            case 'interrupted':
                return __( 'The check stopped while checking this item, probably at the server\'s PHP memory or time limit.', 'bunny-net-offload-gelform' );
            case 'no_file':
                return __( 'Has no file.', 'bunny-net-offload-gelform' );
        }

        return $reason;
    }

    /**
     * Render the Check Files section of the Status tab.
     */
    public function render_section() {
        $status  = get_option( self::STATUS_OPTION, array() );
        $queue   = get_option( self::QUEUE_OPTION, array() );
        $running = $this->is_running();
        ?>
        <hr class="bnog-divider">

        <h3 id="bnog-check-files"><?php esc_html_e( 'Check Files', 'bunny-net-offload-gelform' ); ?></h3>

        <div class="bnog-check-files-section">
            <?php if ( $running ) : ?>
                <div class="bnog-sync-running-notice">
                    <span class="spinner is-active"></span>
                    <span class="bnog-sync-running-text">
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: 1: number of items checked, 2: number of items in total */
                                __( 'Checking files... %1$s of %2$s', 'bunny-net-offload-gelform' ),
                                number_format_i18n( isset( $status['processed'] ) ? (int) $status['processed'] : 0 ),
                                number_format_i18n( isset( $status['total'] ) ? (int) $status['total'] : 0 )
                            )
                        );
                        ?>
                    </span>
                    <a href="<?php echo esc_url( add_query_arg( array() ) . '#bnog-check-files' ); ?>" class="button button-small bnog-refresh-btn">
                        <span class="dashicons dashicons-update"></span>
                        <?php esc_html_e( 'Refresh', 'bunny-net-offload-gelform' ); ?>
                    </a>
                    <button type="button" class="button button-small bnog-stop-check-btn">
                        <?php esc_html_e( 'Stop', 'bunny-net-offload-gelform' ); ?>
                    </button>
                </div>
            <?php else : ?>
                <?php if ( ! empty( $status['paused_reason'] ) && $queue ) : ?>
                    <div class="notice notice-error inline"><p><?php echo esc_html( $status['paused_reason'] ); ?></p></div>
                <?php endif; ?>
                <button type="button" class="button" id="bnog-check-files-btn" data-continue="<?php echo $queue ? '1' : '0'; ?>">
                    <?php echo $queue ? esc_html__( 'Continue Check', 'bunny-net-offload-gelform' ) : esc_html__( 'Check Files', 'bunny-net-offload-gelform' ); ?>
                </button>
                <span class="spinner"></span>
                <span class="bnog-status-message" role="status"></span>
            <?php endif; ?>
            <p class="description">
                <?php esc_html_e( 'Checks that every synced file is on the CDN, and repairs what earlier versions of this plugin left behind: files that are only on this server are queued for the next sync, wrong file types are corrected, and links to PNG images that were converted to JPEG are updated. Nothing is deleted. It runs in the background, and takes a while on a large library.', 'bunny-net-offload-gelform' ); ?>
            </p>
            <?php $this->render_results( $status, $running ); ?>
        </div>
        <?php
    }

    /**
     * Render the results of the current or last check.
     *
     * @param array $status  Check status.
     * @param bool  $running Whether the check is in progress.
     */
    private function render_results( $status, $running ) {
        if ( empty( $status['processed'] ) ) {
            return;
        }

        $lines = array();

        if ( $running ) {
            $lines[] = __( 'So far:', 'bunny-net-offload-gelform' );
        } elseif ( ! empty( $status['finished'] ) ) {
            $lines[] = sprintf(
                /* translators: 1: date and time, 2: number of items */
                _n( 'Last check, %1$s: %2$s item checked.', 'Last check, %1$s: %2$s items checked.', (int) $status['processed'], 'bunny-net-offload-gelform' ),
                wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['finished'] ),
                number_format_i18n( (int) $status['processed'] )
            ) . ( empty( $status['stopped'] ) ? '' : ' ' . __( 'It was stopped before the end.', 'bunny-net-offload-gelform' ) );
        } else {
            $lines[] = sprintf(
                /* translators: %s: number of items */
                _n( '%s item checked so far.', '%s items checked so far.', (int) $status['processed'], 'bunny-net-offload-gelform' ),
                number_format_i18n( (int) $status['processed'] )
            );
        }

        $counts = array(
            /* translators: %s: number of items */
            'requeued'         => _n_noop( '%s item has files that were not on the CDN. Start a sync to upload them.', '%s items have files that were not on the CDN. Start a sync to upload them.', 'bunny-net-offload-gelform' ),
            /* translators: %s: number of items */
            'records_fixed'    => _n_noop( '%s item named a PNG that was converted to JPEG, and now uses the JPEG.', '%s items named a PNG that was converted to JPEG, and now use the JPEG.', 'bunny-net-offload-gelform' ),
            /* translators: %s: number of items */
            'mime_fixed'       => _n_noop( '%s item had a wrong file type, now corrected.', '%s items had a wrong file type, now corrected.', 'bunny-net-offload-gelform' ),
            /* translators: %s: number of items */
            'references_fixed' => _n_noop( '%s item had links to its deleted PNG, now pointing to the JPEG.', '%s items had links to their deleted PNG, now pointing to the JPEG.', 'bunny-net-offload-gelform' ),
        );

        foreach ( $counts as $key => $noop ) {
            if ( ! empty( $status[ $key ] ) ) {
                $lines[] = sprintf( translate_nooped_plural( $noop, (int) $status[ $key ], 'bunny-net-offload-gelform' ), number_format_i18n( (int) $status[ $key ] ) );
            }
        }

        $problem_count = empty( $status['problem_count'] ) ? 0 : (int) $status['problem_count'];
        $problems      = empty( $status['problems'] ) ? array() : $status['problems'];

        if ( ! $problem_count ) {
            $lines[] = __( 'No problems were left that need your attention.', 'bunny-net-offload-gelform' );
        }
        ?>
        <div class="bnog-check-files-results">
            <?php foreach ( $lines as $line ) : ?>
                <p><?php echo esc_html( $line ); ?></p>
            <?php endforeach; ?>

            <?php if ( $problem_count ) : ?>
                <p><strong>
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: %s: number of problems */
                            _n( '%s problem could not be repaired:', '%s problems could not be repaired:', $problem_count, 'bunny-net-offload-gelform' ),
                            number_format_i18n( $problem_count )
                        )
                    );
                    ?>
                </strong></p>
                <ul class="bnog-check-files-problems">
                    <?php foreach ( $problems as $problem ) : ?>
                        <?php
                        $attachment_id = (int) $problem['id'];
                        $edit_link     = get_edit_post_link( $attachment_id );
                        $title         = get_the_title( $attachment_id );
                        $label         = sprintf( '%s (#%d)', '' === $title ? __( '(no title)', 'bunny-net-offload-gelform' ) : $title, $attachment_id );
                        ?>
                        <li>
                            <?php if ( $edit_link ) : ?>
                                <a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( $label ); ?></a>
                            <?php else : ?>
                                <?php echo esc_html( $label ); ?>
                            <?php endif; ?>
                            <?php if ( '' !== $problem['file'] ) : ?>
                                <code><?php echo esc_html( $problem['file'] ); ?></code>
                            <?php endif; ?>
                            <?php echo esc_html( $this->get_reason_message( $problem['reason'] ) ); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ( $problem_count > count( $problems ) ) : ?>
                    <p>
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: %s: number of problems */
                                _n( 'And %s more, not listed here.', 'And %s more, not listed here.', $problem_count - count( $problems ), 'bunny-net-offload-gelform' ),
                                number_format_i18n( $problem_count - count( $problems ) )
                            )
                        );
                        ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }
}

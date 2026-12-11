<?php
/**
 * Image Processor
 *
 * Handles image resizing and compression using WordPress's WP_Image_Editor.
 *
 * @package BunnyNetOffloadGelform
 * @since 1.0.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Image Processor class.
 *
 * @since 1.0.0
 */
class BNOG_Image_Processor {

    /**
     * Supported image MIME types.
     *
     * @var array
     */
    const SUPPORTED_TYPES = array(
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/gif',
        'image/webp',
    );

    /**
     * Share of the file size that re-encoding must save to replace an image within the limits.
     *
     * Keeps repeated runs from degrading an image: re-encoding at the same quality
     * again saves up to about 3% for JPEG, but well over 10% for low-quality WebP.
     *
     * @var array
     */
    const MIN_SAVING = array(
        'image/jpeg' => 0.10,
        'image/webp' => 0.25,
    );

    /**
     * Temporary file being written, '' if none, or null before the first.
     *
     * @var string|null
     */
    private $temp_file = null;

    /**
     * Folders already checked for old temporary files, as keys.
     *
     * @var array
     */
    private $cleaned_folders = array();

    /**
     * Check if a file is an image that we can process.
     *
     * @param string $file_path Path to the file.
     * @return bool
     */
    public function is_processable_image( $file_path ) {
        if ( ! file_exists( $file_path ) ) {
            return false;
        }

        $mime_type = $this->get_mime_type( $file_path );

        return in_array( $mime_type, self::SUPPORTED_TYPES, true );
    }

    /**
     * Get the MIME type of a file.
     *
     * @param string $file_path Path to the file.
     * @return string|false MIME type or false on failure.
     */
    public function get_mime_type( $file_path ) {
        $file_type = wp_check_filetype( $file_path );

        if ( ! empty( $file_type['type'] ) ) {
            return $file_type['type'];
        }

        // Fallback to getimagesize.
        $image_info = @getimagesize( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( false !== $image_info && ! empty( $image_info['mime'] ) ) {
            return $image_info['mime'];
        }

        return false;
    }

    /**
     * Process an image: resize and compress.
     *
     * @param string $file_path Path to the image file.
     * @param array  $options   Optional. Processing options. 'on_converted' is called with the
     *                          old and new path instead of deleting a file saved under a new name:
     *                          a PNG converted to JPEG, or an image the site maps to another format.
     *                          'attachment_id' is the attachment the file belongs to, if it has one.
     * @return string|WP_Error Path to processed file or WP_Error on failure.
     */
    public function process( $file_path, $options = array() ) {
        if ( ! $this->is_processable_image( $file_path ) ) {
            return new WP_Error( 'invalid_image', __( 'File is not a supported image type.', 'bunny-net-offload-gelform' ) );
        }

        // Check file size (50MB limit to prevent memory exhaustion).
        $file_size = filesize( $file_path );
        $max_size  = 50 * MB_IN_BYTES;
        
        if ( false === $file_size || $file_size > $max_size ) {
            return new WP_Error(
                'file_too_large',
                sprintf(
                    /* translators: %s: Maximum file size in MB */
                    __( 'Image file is too large to process (maximum %s MB).', 'bunny-net-offload-gelform' ),
                    number_format( $max_size / MB_IN_BYTES )
                )
            );
        }

        $config = bunny_net_offload_gelform()->get_config();

        // Merge options with config defaults.
        $defaults = array(
            'max_width'       => isset( $config['max_width'] ) ? $config['max_width'] : 2048,
            'max_height'      => isset( $config['max_height'] ) ? $config['max_height'] : 2048,
            'jpeg_quality'    => isset( $config['jpeg_quality'] ) ? $config['jpeg_quality'] : 85,
            'png_compression' => isset( $config['png_compression'] ) ? $config['png_compression'] : 6,
            'webp_quality'    => isset( $config['webp_quality'] ) ? $config['webp_quality'] : 82,
            'attachment_id'   => 0,
        );

        $options = wp_parse_args( $options, $defaults );

        // Saving an animated WebP would keep only its first frame.
        if ( $this->webp_has_chunk( $file_path, array( 'ANIM', 'ANMF' ) ) ) {
            return $file_path;
        }

        $this->delete_old_temp_files( $file_path );

        // Load the image editor.
        $editor = wp_get_image_editor( $file_path );

        if ( is_wp_error( $editor ) ) {
            bunny_net_offload_gelform()->log( 'Failed to load image editor: ' . $editor->get_error_message(), 'error' );
            return $editor;
        }

        // Get original dimensions.
        $original_size = $editor->get_size();

        // Saving can drop the EXIF orientation tag, so the pixels must be rotated instead.
        // Same filter as WP_Image_Editor::maybe_exif_rotate(), which does the rotating.
        $orientation = $this->get_exif_orientation( $file_path );
        $rotate_to   = (int) apply_filters( 'wp_image_maybe_exif_rotate', $orientation, $file_path );

        // Orientations 5-8 swap width and height. The limits apply to the upright image,
        // but resizing comes first because rotating at full size needs far more memory.
        $max_width  = $rotate_to >= 5 ? $options['max_height'] : $options['max_width'];
        $max_height = $rotate_to >= 5 ? $options['max_width'] : $options['max_height'];

        // Check if resizing is needed.
        $needs_resize = (
            $original_size['width'] > $max_width ||
            $original_size['height'] > $max_height
        );

        if ( $needs_resize ) {
            $result = $editor->resize( $max_width, $max_height, false );

            // WordPress refuses to resize by 1px or less: treat the image as within the limits.
            if ( is_wp_error( $result ) && 'error_getting_dimensions' === $result->get_error_code() ) {
                list( $width, $height ) = wp_constrain_dimensions( $original_size['width'], $original_size['height'], $max_width, $max_height );

                $needs_resize = ! wp_fuzzy_number_match( $width, $original_size['width'] ) || ! wp_fuzzy_number_match( $height, $original_size['height'] );
            }
        }

        if ( $needs_resize ) {
            if ( ! is_wp_error( $result ) && $rotate_to > 1 ) {
                $result = $editor->maybe_exif_rotate();
            }

            if ( is_wp_error( $result ) ) {
                bunny_net_offload_gelform()->log( 'Failed to resize image: ' . $result->get_error_message(), 'error' );
                return $result;
            }

            $new_size = $editor->get_size();
            bunny_net_offload_gelform()->log(
                sprintf(
                    'Image resized: %dx%d -> %dx%d',
                    $original_size['width'],
                    $original_size['height'],
                    $new_size['width'],
                    $new_size['height']
                ),
                'info'
            );
        }

        // Get MIME type for setting appropriate quality.
        $mime_type = $this->get_mime_type( $file_path );

        // Check if we should convert PNG to JPEG.
        $convert_png = false;
        if ( 'image/png' === $mime_type && ! empty( $config['convert_png_to_jpg'] ) ) {
            if ( ! $this->png_has_transparency( $file_path ) ) {
                $convert_png = true;
                $mime_type   = 'image/jpeg';
            }
        }

        // Set quality settings based on output type.
        if ( 'image/webp' === $mime_type ) {
            $editor->set_quality( $options['webp_quality'] );
        } else {
            $editor->set_quality( $options['jpeg_quality'] );
        }

        // Save if resized or converting format.
        if ( $needs_resize || $convert_png ) {
            if ( $convert_png ) {
                // The editor resets its quality to the WordPress default when the output type changes.
                $quality = function () use ( $options ) {
                    return (int) $options['jpeg_quality'];
                };
                add_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
                add_filter( 'jpeg_quality', $quality, PHP_INT_MAX );

                try {
                    $output_file = $this->save_image( $editor, $file_path, 'image/jpeg', true, (int) $options['attachment_id'] );
                } finally {
                    remove_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
                    remove_filter( 'jpeg_quality', $quality, PHP_INT_MAX );
                }
            } else {
                // Replace the original file. If the pixels were turned upright, the orientation tag must say so.
                $output_file = $this->save_image( $editor, $file_path, $mime_type, false, (int) $options['attachment_id'], $needs_resize && $rotate_to > 1 );
            }

            if ( is_wp_error( $output_file ) ) {
                bunny_net_offload_gelform()->log( 'Failed to save processed image: ' . $output_file->get_error_message(), 'error' );
                return $output_file;
            }

            // The old file is deleted, unless the caller has to update references to it first.
            if ( $output_file !== $file_path && file_exists( $file_path ) ) {
                if ( isset( $options['on_converted'] ) ) {
                    call_user_func( $options['on_converted'], $file_path, $output_file );
                } else {
                    wp_delete_file( $file_path );
                }
                bunny_net_offload_gelform()->log( sprintf( 'Converted %s to %s', $file_path, $output_file ), 'info' );
            } else {
                bunny_net_offload_gelform()->log( sprintf( 'Image processed and saved: %s', $output_file ), 'info' );
            }

            return $output_file;
        }

        // Within the limits: compress only. Photos that need rotating are left for WordPress to rotate.
        if ( 1 === $orientation ) {
            $this->compress( $editor, $file_path, $mime_type );
        }

        return $file_path;
    }

    /**
     * Save the editor's image in place of a file, or beside it if the format changes.
     *
     * The image is written to a temporary file, which is moved into place only once it is
     * known to be complete: PHP can be killed, or the disk fill up, during the write.
     *
     * @param WP_Image_Editor $editor        Editor with the processed image.
     * @param string          $file_path     Path to the original file.
     * @param string          $mime_type     MIME type to save as.
     * @param bool            $convert       Optional. Save under a new, unique name instead of replacing the file.
     * @param int             $attachment_id Optional. Attachment the file belongs to, whose own files are no clash.
     * @param bool            $upright       Optional. The pixels were rotated by their EXIF orientation.
     * @return string|WP_Error Path to the saved image, or WP_Error if nothing was changed.
     */
    private function save_image( $editor, $file_path, $mime_type, $convert = false, $attachment_id = 0, $upright = false ) {
        // Replace the file a link points to, not the link.
        $target    = ! $convert && is_link( $file_path ) ? realpath( $file_path ) : $file_path;
        $extension = $convert ? 'jpg' : strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
        $size      = $editor->get_size();

        // realpath() can fail for valid files, depending on the host.
        if ( ! $target ) {
            return new WP_Error( 'unresolved_link', sprintf( 'could not resolve the link %s', $file_path ) );
        }

        if ( ! wp_is_stream( $target ) && ! wp_is_writable( dirname( $target ) ) ) {
            return new WP_Error( 'folder_not_writable', sprintf( 'the folder %s is not writable', dirname( $target ) ) );
        }

        // Write beside the original so the final rename is atomic.
        $temp_file = $this->track_temp_file( dirname( $target ) . '/' . uniqid( 'bnog_' ) . '.' . $extension );

        try {
            $saved = $editor->save( $temp_file, $mime_type );

            if ( is_wp_error( $saved ) ) {
                return $saved;
            }

            clearstatcache();

            // The site may map the type to another one (image_editor_output_format), which changes the extension.
            $temp_file  = $saved['path'];
            $saved_type = wp_get_image_mime( $temp_file );
            $file_type  = wp_check_filetype( $temp_file, wp_get_mime_types() );

            if ( ! $saved_type || $saved_type !== $file_type['type'] || ! $this->is_complete_image( $temp_file, $saved_type, true ) || ! $this->has_dimensions( $temp_file, $saved_type, $size ) ) {
                return new WP_Error( 'incomplete_image', sprintf( 'incomplete output for %s', $file_path ) );
            }

            // A resized JPEG keeps the metadata and colour profile of the original.
            if ( ! $convert && 'image/jpeg' === $saved_type && 'image/jpeg' === wp_get_image_mime( $file_path ) ) {
                if ( ! $this->copy_jpeg_metadata( $file_path, $temp_file, $size, $upright ) || ! $this->is_complete_image( $temp_file, $saved_type, true ) ) {
                    return new WP_Error( 'incomplete_image', sprintf( 'could not add the metadata of %s', $file_path ) );
                }
            }

            $output_file = $file_path;

            if ( $convert || $saved_type !== $mime_type ) {
                $dir      = dirname( $file_path );
                $filename = pathinfo( $file_path, PATHINFO_FILENAME ) . '.' . pathinfo( $temp_file, PATHINFO_EXTENSION );

                // Pick the unique name only now, as nothing reserves it while the image is being written.
                // wp_unique_filename() counts the original and its sizes as clashes when the site maps
                // formats, so a resized image is only numbered if its name is really taken.
                if ( $convert || $this->is_name_taken( $dir . '/' . $filename, $attachment_id ) ) {
                    $filename = wp_unique_filename( $dir, $filename );
                }

                $output_file = $dir . '/' . $filename;
                $target      = $output_file;
            } elseif ( file_exists( $target ) ) {
                $this->copy_ownership( $target, $temp_file );
            }

            // Renaming would ignore that a file is read-only.
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
            if ( ( file_exists( $target ) && ! wp_is_writable( $target ) ) || ! @rename( $temp_file, $target ) ) {
                return new WP_Error( 'image_not_replaced', sprintf( 'could not write %s', $target ) );
            }

            return $output_file;
        } catch ( Throwable $e ) {
            return new WP_Error( 'image_save_error', $e->getMessage() );
        } finally {
            $this->delete_temp_file();
        }
    }

    /**
     * Check if a file exists, or existed before an attachment's local files were removed.
     *
     * Covers every file of an attachment: sizes, PDF previews and GIF posters too.
     *
     * @param string $file_path     Path to the file.
     * @param int    $attachment_id Attachment whose own files are no clash, or 0.
     * @return bool
     */
    private function is_name_taken( $file_path, $attachment_id = 0 ) {
        return file_exists( $file_path ) || bunny_net_offload_gelform()->media_handler->is_attachment_filename( $file_path, $attachment_id );
    }

    /**
     * Give a new file the owner, group and permissions of the file it replaces, as far as allowed.
     *
     * Cron may run as another user than the site, which could then not read or change the file.
     *
     * @param string $original Path to the file being replaced.
     * @param string $new_file Path to the new file.
     */
    private function copy_ownership( $original, $new_file ) {
        $owner = fileowner( $original );
        $group = filegroup( $original );

        // Not chown() and chgrp(): those follow links, which is unsafe when run as root. Hosts may disable any of them.
        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
        if ( filegroup( $new_file ) !== $group && function_exists( 'lchgrp' ) ) {
            @lchgrp( $new_file, $group );
        }

        if ( fileowner( $new_file ) !== $owner && function_exists( 'lchown' ) ) {
            @lchown( $new_file, $owner );
        }

        clearstatcache();

        // For another owner or group, the same permissions could be too strict: keep those the editor took from the folder.
        if ( fileowner( $new_file ) === $owner && filegroup( $new_file ) === $group ) {
            @chmod( $new_file, fileperms( $original ) & 0777 );
        }
        // phpcs:enable
    }

    /**
     * Re-encode a JPEG or WebP at the editor's quality, keeping the result only if it is meaningfully smaller.
     *
     * The original is replaced only if its metadata (EXIF, XMP, IPTC, comments), colour
     * profile, permissions and owner carry over. When in doubt, it is left alone.
     *
     * @param WP_Image_Editor $editor    Editor with the image loaded and its quality set.
     * @param string          $file_path Path to the image file.
     * @param string          $mime_type MIME type of the image.
     */
    private function compress( $editor, $file_path, $mime_type ) {
        // Skip other types, and files whose content doesn't match their extension.
        if ( ! isset( self::MIN_SAVING[ $mime_type ] ) || wp_get_image_mime( $file_path ) !== $mime_type ) {
            return;
        }

        // Replacing the file would turn a link into a copy, and ignore that a file is read-only.
        if ( is_link( $file_path ) || ! wp_is_writable( $file_path ) ) {
            return;
        }

        // Leave alone damaged files, and files with data after the image (e.g. motion photos).
        if ( ! $this->is_complete_image( $file_path, $mime_type ) ) {
            return;
        }

        // Leave alone lossless WebP, and WebP with a colour profile or metadata.
        if ( $this->webp_has_chunk( $file_path, array( 'VP8L', 'ICCP', 'EXIF', 'XMP ' ) ) ) {
            return;
        }

        $metadata = array();

        if ( 'image/jpeg' === $mime_type ) {
            $metadata = $this->get_jpeg_metadata( $file_path );
            $channels = $this->get_channels( $file_path );

            // Leave alone CMYK.
            if ( false === $metadata || ! in_array( $channels, array( 1, 3 ), true ) ) {
                return;
            }
        }

        // Write beside the original so the final rename is atomic.
        $extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
        $temp_file = $this->track_temp_file( dirname( $file_path ) . '/' . uniqid( 'bnog_' ) . '.' . $extension );

        // Keep the format even if the site maps JPEG to another type for new sizes.
        add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );

        try {
            $result = $editor->save( $temp_file, $mime_type );

            if ( is_wp_error( $result ) ) {
                bunny_net_offload_gelform()->log( 'Failed to compress image: ' . $result->get_error_message(), 'warning' );
                return;
            }

            clearstatcache();

            if ( ! $this->is_complete_image( $temp_file, $mime_type ) ) {
                bunny_net_offload_gelform()->log( sprintf( 'Failed to compress image: incomplete output for %s', $file_path ), 'warning' );
                return;
            }

            // Editors may switch between greyscale and RGB, which the colour profile then doesn't fit.
            if ( isset( $metadata["\xE2ICC_PROFILE"] ) && $this->get_channels( $temp_file ) !== $channels ) {
                return;
            }

            if ( ! empty( $metadata ) && ! $this->keep_jpeg_metadata( $temp_file, $metadata ) ) {
                bunny_net_offload_gelform()->log( sprintf( 'Image not compressed: could not keep the metadata of %s', $file_path ), 'warning' );
                return;
            }

            clearstatcache();

            $old_size = filesize( $file_path );
            $new_size = filesize( $temp_file );

            if ( $new_size > $old_size * ( 1 - self::MIN_SAVING[ $mime_type ] ) ) {
                return;
            }

            // The new file must have the same owner and permissions as the original.
            if ( fileowner( $temp_file ) !== fileowner( $file_path ) || ! chmod( $temp_file, fileperms( $file_path ) & 0777 ) ) {
                return;
            }

            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
            if ( ! @rename( $temp_file, $file_path ) ) {
                bunny_net_offload_gelform()->log( sprintf( 'Failed to compress image: could not replace %s', $file_path ), 'warning' );
            } else {
                bunny_net_offload_gelform()->log( sprintf( 'Image compressed: %s (%d -> %d bytes)', $file_path, $old_size, $new_size ), 'info' );
            }
        } catch ( Throwable $e ) {
            bunny_net_offload_gelform()->log( 'Failed to compress image: ' . $e->getMessage(), 'warning' );
        } finally {
            remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
            $this->delete_temp_file();
        }
    }

    /**
     * Remember the temporary file, so it is deleted even if PHP dies while writing it.
     *
     * @param string $temp_file Path to the temporary file.
     * @return string The same path.
     */
    private function track_temp_file( $temp_file ) {
        if ( null === $this->temp_file ) {
            register_shutdown_function( array( $this, 'delete_temp_file' ) );
        }

        $this->temp_file = $temp_file;

        return $temp_file;
    }

    /**
     * Delete the temporary file, if any is left.
     */
    public function delete_temp_file() {
        if ( $this->temp_file ) {
            // The editor may have changed the extension, and other plugins may have added files (e.g. .jpg.webp).
            $pattern = preg_replace( '/[*?[]/', '[$0]', preg_replace( '/\.[^.\/]*$/', '', $this->temp_file ) ) . '.*';
            $files   = array_merge( array( $this->temp_file ), glob( $pattern ) ?: array() );

            foreach ( array_unique( $files ) as $file ) {
                if ( file_exists( $file ) ) {
                    wp_delete_file( $file );
                }
            }
        }

        $this->temp_file = '';
    }

    /**
     * Delete temporary files that were left beside an image because PHP was killed.
     *
     * The folder holds the site's media, so anything in doubt stays.
     *
     * @param string $file_path Path to the image about to be processed.
     */
    private function delete_old_temp_files( $file_path ) {
        global $wpdb;

        $dir = dirname( $file_path );

        // Listing a remote folder can be slow.
        if ( isset( $this->cleaned_folders[ $dir ] ) || wp_is_stream( $dir ) ) {
            return;
        }

        $this->cleaned_folders[ $dir ] = true;

        $handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( ! $handle ) {
            return;
        }

        $files  = array();
        $before = time() - DAY_IN_SECONDS;

        while ( false !== ( $name = readdir( $handle ) ) ) {
            // uniqid() is the time in hexadecimal: 8 digits for the seconds, 5 for the microseconds.
            if ( ! preg_match( '/^bnog_([0-9a-f]{8})[0-9a-f]{5}\.(?:jpg|jpeg|jpe|png|gif|webp|avif)$/D', $name, $match ) || hexdec( $match[1] ) > $before ) {
                continue;
            }

            $file = $dir . '/' . $name;

            // The image itself may be a new upload with such a name, which has no attachment yet.
            if ( wp_basename( $file_path ) !== $name && ! is_link( $file ) && is_file( $file ) && filemtime( $file ) < $before ) {
                $files[ substr( $name, 0, 18 ) ][] = $file;
            }
        }

        closedir( $handle );

        if ( ! $files ) {
            return;
        }

        // Someone may have added such a file to the Media Library. Not get_col(), which can't tell if the query failed.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->query(
            $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) AND meta_value LIKE %s",
                '%' . $wpdb->esc_like( 'bnog_' ) . '%'
            )
        );

        if ( false === $result ) {
            return;
        }

        $used = implode( "\n", wp_list_pluck( $wpdb->last_result, 'meta_value' ) );

        foreach ( $files as $stem => $paths ) {
            // Without the extension, to also keep the original of a resized or converted image.
            if ( false !== stripos( $used, $stem ) ) {
                continue;
            }

            foreach ( $paths as $file ) {
                wp_delete_file( $file );
                clearstatcache( true, $file );

                // A filter can prevent the deletion.
                if ( ! file_exists( $file ) ) {
                    bunny_net_offload_gelform()->log( sprintf( 'Deleted old temporary file: %s', $file ), 'info' );
                }
            }
        }
    }

    /**
     * Get the number of colour channels of a JPEG.
     *
     * @param string $file_path Path to the JPEG file.
     * @return int 1 for greyscale, 3 for RGB, 4 for CMYK, or 0 if unknown.
     */
    private function get_channels( $file_path ) {
        $image_info = wp_getimagesize( $file_path );

        return isset( $image_info['channels'] ) ? $image_info['channels'] : 0;
    }

    /**
     * Read the EXIF, XMP, colour profile, IPTC and comment segments of a JPEG.
     *
     * Reads the file to its end to make sure that it holds a single, complete image.
     *
     * @param string $file_path   Path to the JPEG file.
     * @param bool   $any_content Optional. Accept content that re-encoding would lose.
     * @param bool   $trailing    Optional. Accept data after the image, such as a gain map or a video.
     * @return array|false Raw segments grouped by marker and identifier (e.g. "\xE1Exif"), or false
     *                     if the file is malformed or has content that re-encoding would lose.
     */
    private function get_jpeg_metadata( $file_path, $any_content = false, $trailing = false ) {
        $handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

        if ( ! $handle ) {
            return false;
        }

        $segments = array();
        $valid    = false;

        if ( "\xFF\xD8" === fread( $handle, 2 ) ) {
            while ( 2 === strlen( $header = (string) fread( $handle, 2 ) ) ) {
                $marker = ord( $header[1] );

                // End of image: nothing may follow, such as a second image or a video.
                if ( "\xFF\xD9" === $header ) {
                    $valid = $trailing || '' === (string) fread( $handle, 1 );
                    break;
                }

                // Other markers start a segment, apart from 0xFF and those below 0xC0 or from 0xD0 to 0xD8.
                if ( "\xFF" !== $header[0] || $marker < 0xC0 || 0xFF === $marker || ( $marker >= 0xD0 && $marker <= 0xD8 ) ) {
                    break;
                }

                // A segment starts with a 2-byte length that counts itself.
                $size   = (string) fread( $handle, 2 );
                $length = 2 === strlen( $size ) ? unpack( 'n', $size )[1] - 2 : -1;
                $data   = $length > 0 ? (string) fread( $handle, $length ) : '';

                if ( strlen( $data ) !== $length ) {
                    break;
                }

                // Start of scan: skip the image data. Progressive images have several scans.
                if ( 0xDA === $marker ) {
                    if ( ! $this->seek_jpeg_marker( $handle ) ) {
                        break;
                    }
                    continue;
                }

                // APP1 (EXIF, XMP), APP2 (colour profile), APP13 (IPTC) and comments, except the one GD adds.
                if ( in_array( $marker, array( 0xE1, 0xE2, 0xED, 0xFE ), true ) ) {
                    $identifier = 0xFE === $marker ? '' : (string) strstr( $data, "\0", true );

                    // Leave alone files with several images (e.g. an HDR gain map), and XMP split
                    // over several segments, which ImageMagick doesn't keep.
                    if ( ! $any_content && ( 'MPF' === $identifier || 'http://ns.adobe.com/xmp/extension/' === $identifier ) ) {
                        break;
                    }

                    if ( 0xFE !== $marker || 0 !== strpos( $data, 'CREATOR: gd-jpeg' ) ) {
                        $segments[ $header[1] . $identifier ][] = $header . $size . $data;
                    }
                } elseif ( ! $any_content && $marker >= 0xE0 && $marker <= 0xEF && ! in_array( $marker, array( 0xE0, 0xEE ), true ) && 0 !== strpos( $data, 'Ducky' ) ) {
                    // Other application data would be lost (e.g. thermal data, Content Credentials), except for
                    // encoder settings: APP0 (JFIF), APP14 (Adobe) and APP12 "Ducky" (Photoshop).
                    break;
                }
            }
        }

        fclose( $handle );

        return $valid ? $segments : false;
    }

    /**
     * Move from the start of JPEG image data to the marker that ends it.
     *
     * @param resource $handle File handle.
     * @return bool False if there is no marker.
     */
    private function seek_jpeg_marker( $handle ) {
        while ( '' !== ( $chunk = (string) fread( $handle, 65536 ) ) ) {
            // In image data, 0xFF is followed by 0x00 (a literal 0xFF), a restart marker or padding.
            if ( preg_match( '/\xFF[^\x00\xFF\xD0-\xD7]/', $chunk, $match, PREG_OFFSET_CAPTURE ) ) {
                return 0 === fseek( $handle, $match[0][1] - strlen( $chunk ), SEEK_CUR );
            }

            // A marker may be split between two chunks.
            if ( strlen( $chunk ) > 1 && "\xFF" === substr( $chunk, -1 ) ) {
                fseek( $handle, -1, SEEK_CUR );
            }
        }

        return false;
    }

    /**
     * Make sure a re-encoded JPEG has the metadata segments of the original.
     *
     * Imagick keeps them when saving; GD drops them all, so they are copied back.
     *
     * @param string $file_path Path to the re-encoded JPEG.
     * @param array  $metadata  Segments of the original, from get_jpeg_metadata().
     * @return bool False if the metadata could not be kept.
     */
    private function keep_jpeg_metadata( $file_path, $metadata ) {
        $saved = $this->get_jpeg_metadata( $file_path );

        if ( false === $saved ) {
            return false;
        }

        // The editor kept metadata itself: check that it kept all of it.
        if ( ! empty( $saved ) ) {
            foreach ( $metadata as $key => $segments ) {
                if ( ! isset( $saved[ $key ] ) || $this->get_payload_size( $key, $saved[ $key ] ) < $this->get_payload_size( $key, $segments ) ) {
                    return false;
                }
            }

            return true;
        }

        $image = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

        // Insert after the start-of-image marker, and the JFIF segment if there is one.
        $offset = "\xFF\xE0" === substr( $image, 2, 2 ) ? 4 + unpack( 'n', substr( $image, 4, 2 ) )[1] : 2;
        $image  = substr_replace( $image, implode( '', array_merge( ...array_values( $metadata ) ) ), $offset, 0 );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        return strlen( $image ) === file_put_contents( $file_path, $image );
    }

    /**
     * Get the size of the data in JPEG segments of one type, however it is split between them.
     *
     * @param string $key      Marker and identifier, as in get_jpeg_metadata().
     * @param array  $segments Raw segments.
     * @return int
     */
    private function get_payload_size( $key, $segments ) {
        // Each segment repeats the marker, length and identifier. Colour profiles also number them.
        $overhead = strlen( $key ) + ( "\xE2ICC_PROFILE" === $key ? 6 : 4 );

        return strlen( implode( '', $segments ) ) - count( $segments ) * $overhead;
    }

    /**
     * Give a resized JPEG the metadata segments of its original, in place of any the editor wrote.
     *
     * GD drops them all; Imagick keeps them. Either way the result is the original's metadata, made
     * to fit the new image: orientation tags are reset if the pixels were rotated upright, so viewers
     * don't rotate them again, and the location is removed unless the bnog_keep_location_metadata
     * filter says otherwise. Left out: a colour profile that doesn't fit (GD saves greyscale and CMYK
     * as RGB), the index of other images in the file (MPF), and XMP that points to them (gain maps,
     * motion photo videos), as the editor keeps none of those images.
     *
     * @param string $original  Path to the original JPEG.
     * @param string $file_path Path to the resized JPEG.
     * @param array  $size      'width' and 'height' of the resized image.
     * @param bool   $upright   The pixels were rotated by their EXIF orientation.
     * @return bool False if the file could not be read or written.
     */
    private function copy_jpeg_metadata( $original, $file_path, $size, $upright ) {
        /**
         * Filters whether a resized image keeps the location (GPS) where the photo was taken.
         *
         * The resized image replaces the original and is offloaded to the CDN, where anyone can read it.
         *
         * @param bool   $keep     Whether to keep the location. Default false.
         * @param string $original Path to the original image.
         */
        $strip_location = ! apply_filters( 'bnog_keep_location_metadata', false, $original );

        // What the editor kept, used where the original's metadata can't be.
        $own = $this->get_jpeg_metadata( $file_path, true );

        if ( false === $own ) {
            bunny_net_offload_gelform()->log( sprintf( 'Image not resized: unexpected output for %s', $original ), 'warning' );
            return false;
        }

        // Data after the image, such as a gain map or the video of a motion photo, is allowed.
        $metadata = $this->get_jpeg_metadata( $original, true, true );

        if ( false === $metadata ) {
            bunny_net_offload_gelform()->log( sprintf( 'Metadata not copied: could not read it from %s', $original ), 'warning' );
            $metadata = $own;
        }

        // Nothing to copy: whatever the editor wrote didn't come from the original.
        if ( array() === $metadata ) {
            return true;
        }

        // Gain map metadata (MPF, ISO 21496-1) describes images that the editor drops.
        unset( $metadata["\xE2MPF"], $metadata["\xE2urn:iso:std:iso:ts:21496:-1"] );

        if ( isset( $metadata["\xE2ICC_PROFILE"] ) && ! $this->profile_fits( $metadata["\xE2ICC_PROFILE"], $this->get_channels( $file_path ) ) ) {
            unset( $metadata["\xE2ICC_PROFILE"] );
            bunny_net_offload_gelform()->log( sprintf( 'Colour profile not kept: it does not fit the resized %s', $original ), 'info' );
        }

        if ( isset( $metadata["\xE1Exif"] ) ) {
            $exif = $this->update_exif_segments( $metadata["\xE1Exif"], $size, $upright, $strip_location );

            // Better the editor's EXIF (Imagick resets the orientation itself), or none, than a photo turned twice.
            if ( false === $exif ) {
                $exif = isset( $own["\xE1Exif"] ) ? $this->update_exif_segments( $own["\xE1Exif"], $size, $upright, $strip_location ) : false;
                bunny_net_offload_gelform()->log( sprintf( 'EXIF of %s could not be updated, %s', $original, $exif ? "the editor's is kept" : 'it is left out' ), 'warning' );
            }

            $metadata["\xE1Exif"] = $exif ? $exif : array();
        }

        $xmp      = "\xE1http://ns.adobe.com/xap/1.0/";
        $extended = "\xE1http://ns.adobe.com/xmp/extension/";

        if ( isset( $metadata[ $xmp ] ) ) {
            foreach ( $metadata[ $xmp ] as $i => $segment ) {
                $segment = $this->is_xmp_of_other_images( $segment ) ? false : $this->update_xmp( $segment, $upright, $strip_location );

                if ( false === $segment ) {
                    unset( $metadata[ $xmp ][ $i ] );
                } else {
                    $metadata[ $xmp ][ $i ] = $segment;
                }
            }
        }

        // Extended XMP is checked by a hash of its content, so it can't be changed: keep it whole or not at all.
        if ( isset( $metadata[ $extended ] ) ) {
            $data = implode( '', $metadata[ $extended ] );

            if ( empty( $metadata[ $xmp ] ) || $this->is_xmp_of_other_images( $data ) || ( $strip_location && $this->may_hold_location( $data ) ) ) {
                unset( $metadata[ $extended ] );
            }
        }

        $metadata = array_filter( $metadata );

        $image = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $head  = '';

        // Keep the editor's segments up to the image data, except metadata.
        for ( $offset = 2; "\xFF\xDA" !== substr( $image, $offset, 2 ); $offset += $length ) {
            if ( "\xFF" !== substr( $image, $offset, 1 ) || 4 !== strlen( substr( $image, $offset, 4 ) ) ) {
                bunny_net_offload_gelform()->log( sprintf( 'Image not resized: unexpected output for %s', $original ), 'warning' );
                return false;
            }

            $length = 2 + unpack( 'n', substr( $image, $offset + 2, 2 ) )[1];

            if ( ! in_array( $image[ $offset + 1 ], array( "\xE1", "\xE2", "\xED", "\xFE" ), true ) ) {
                $head .= substr( $image, $offset, $length );
            }
        }

        // Insert after the JFIF segment if there is one, which must come first.
        $after = "\xFF\xE0" === substr( $head, 0, 2 ) ? 2 + unpack( 'n', substr( $head, 2, 2 ) )[1] : 0;
        $image = "\xFF\xD8" . substr( $head, 0, $after ) . implode( '', array_merge( ...array_values( $metadata ) ) ) . substr( $head, $after ) . substr( $image, $offset );

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        return strlen( $image ) === @file_put_contents( $file_path, $image );
    }

    /**
     * Update EXIF segments for a resized image, see update_exif().
     *
     * @param array $segments       Raw EXIF segments.
     * @param array $size           'width' and 'height' of the image.
     * @param bool  $upright        Reset the orientation to upright.
     * @param bool  $strip_location Remove the location.
     * @return array|false The segments, or false if one of them can't be updated.
     */
    private function update_exif_segments( $segments, $size, $upright, $strip_location ) {
        foreach ( $segments as $i => $segment ) {
            $segments[ $i ] = $this->update_exif( $segment, $size, $upright, $strip_location );

            if ( false === $segments[ $i ] ) {
                return false;
            }
        }

        return $segments;
    }

    /**
     * Check if XMP describes images or video stored after the main image, such as a gain map.
     *
     * @param string $data XMP, or a segment of it.
     * @return bool
     */
    private function is_xmp_of_other_images( $data ) {
        // Gain maps (Adobe/Android Ultra HDR and Apple), Google's container and motion photo tags.
        return (bool) preg_match( '#ns\.adobe\.com/hdr-gain-map/|ns\.google\.com/photos/1\.0/container|ns\.apple\.com/HDRGainMap/|MicroVideoOffset|MotionPhoto#', $data );
    }

    /**
     * Check if XMP may hold a location, in any namespace or case.
     *
     * Also matches harmless text, such as a caption mentioning a longitude: the XMP is then left out.
     *
     * @param string $data XMP, or a segment of it.
     * @return bool
     */
    private function may_hold_location( $data ) {
        return (bool) preg_match( '/gps[a-z]|latitude|longitude/i', $data );
    }

    /**
     * Update an XMP segment for a resized image: reset its orientation, and remove the location.
     *
     * @param string $segment        Raw XMP segment.
     * @param bool   $upright        Reset the orientation to upright.
     * @param bool   $strip_location Remove the location.
     * @return string|false The segment, or false if the location can't be removed.
     */
    private function update_xmp( $segment, $upright, $strip_location ) {
        $data = (string) substr( $segment, 4 );

        // Properties are named by whichever prefix the file binds to their namespace.
        $prefixes = function ( $namespace ) use ( &$data ) {
            preg_match_all( '/xmlns:([A-Za-z_][\w.-]*)\s*=\s*["\']' . preg_quote( $namespace, '/' ) . '["\']/', $data, $matches );
            return array_map(
                function ( $prefix ) {
                    return preg_quote( $prefix, '/' );
                },
                array_unique( $matches[1] )
            );
        };

        if ( $upright ) {
            foreach ( $prefixes( 'http://ns.adobe.com/tiff/1.0/' ) as $prefix ) {
                $data = (string) preg_replace( '/((?<![\w.-])' . $prefix . ':Orientation\s*(?:=\s*["\']|>\s*))[2-8](?![0-9])/', '${1}1', $data );
            }
        }

        if ( $strip_location ) {
            foreach ( $prefixes( 'http://ns.adobe.com/exif/1.0/' ) as $prefix ) {
                $data = (string) preg_replace(
                    array(
                        // Elements, empty or not, then attributes.
                        '/<' . $prefix . ':GPS\w*\b[^>]*\/>/',
                        '/<(' . $prefix . ':GPS\w*)\b[^>]*(?<!\/)>.*?<\/\1\s*>/s',
                        '/\s+' . $prefix . ':GPS\w*\s*=\s*(?:"[^"]*"|\'[^\']*\')/',
                    ),
                    '',
                    $data
                );
            }

            // Anything left, also in other namespaces (e.g. drone-dji:GpsLatitude), or a failed replacement: leave the XMP out.
            if ( '' === $data || $this->may_hold_location( $data ) ) {
                return false;
            }
        }

        return '' === $data ? false : "\xFF\xE1" . pack( 'n', strlen( $data ) + 2 ) . $data;
    }

    /**
     * Check that a JPEG colour profile is for the number of channels of an image.
     *
     * @param array $segments Raw colour profile segments.
     * @param int   $channels Number of channels of the image.
     * @return bool
     */
    private function profile_fits( $segments, $channels ) {
        $spaces = array(
            'GRAY' => 1,
            'RGB ' => 3,
            'CMYK' => 4,
        );

        foreach ( $segments as $segment ) {
            // Marker, length and "ICC_PROFILE\0", then the number of this segment. The profile header
            // follows in the first one, with the colour space at byte 16.
            if ( "\x01" === substr( $segment, 16, 1 ) ) {
                $space = substr( $segment, 34, 4 );
                return isset( $spaces[ $space ] ) && $spaces[ $space ] === $channels;
            }
        }

        return false;
    }

    /**
     * Update a JPEG's EXIF segment for a resized image, without changing its length.
     *
     * Resets the orientation, updates the pixel size, and removes the location: the GPS IFD and
     * the values it points to are zeroed, and the pointer to it is taken out of the first IFD.
     *
     * @param string $segment        Raw APP1 segment, starting with "Exif\0\0".
     * @param array  $size           'width' and 'height' of the image.
     * @param bool   $upright        Reset the orientation to upright.
     * @param bool   $strip_location Optional. Remove the location.
     * @return string|false The segment, or false if it has to be changed but can't be read.
     */
    private function update_exif( $segment, $size, $upright, $strip_location = false ) {
        // After the marker, length and "Exif\0\0" comes a TIFF header: byte order, 42 and the offset of the first IFD.
        $tiff  = (string) substr( $segment, 10 );
        $order = substr( $tiff, 0, 2 );

        if ( 'II' !== $order && 'MM' !== $order ) {
            return $upright || $strip_location ? false : $segment;
        }

        $formats = 'II' === $order ? array( 2 => 'v', 4 => 'V' ) : array( 2 => 'n', 4 => 'N' );

        $read = function ( $offset, $bytes ) use ( &$tiff, $formats ) {
            return $offset >= 0 && $offset + $bytes <= strlen( $tiff ) ? unpack( $formats[ $bytes ], substr( $tiff, $offset, $bytes ) )[1] : null;
        };

        // Offset of the 12-byte entry for a tag in an IFD, null if there is none, or false if the IFD is damaged.
        $find = function ( $ifd, $tag ) use ( &$tiff, $read ) {
            $count = $read( $ifd, 2 );

            if ( null === $count || $ifd + 2 + $count * 12 > strlen( $tiff ) ) {
                return false;
            }

            for ( $entry = $ifd + 2; $entry < $ifd + 2 + $count * 12; $entry += 12 ) {
                if ( $read( $entry, 2 ) === $tag ) {
                    return $entry;
                }
            }

            return null;
        };

        // Write a single SHORT (type 3) or LONG (type 4), which is stored in the entry itself.
        $write = function ( $entry, $value ) use ( &$tiff, $read, $formats ) {
            $type = $read( $entry + 2, 2 );

            if ( 1 !== $read( $entry + 4, 4 ) || ! in_array( $type, array( 3, 4 ), true ) || ( 3 === $type && $value > 0xFFFF ) ) {
                return false;
            }

            $bytes = 3 === $type ? 2 : 4;
            $tiff  = substr_replace( $tiff, pack( $formats[ $bytes ], $value ), $entry + 8, $bytes );
            return true;
        };

        $ifd0        = 42 === $read( 2, 2 ) ? $read( 4, 4 ) : null;
        $orientation = null === $ifd0 ? false : $find( $ifd0, 0x0112 );

        if ( $strip_location && false === $orientation ) {
            return false;
        }

        if ( $upright && ( false === $orientation || ( null !== $orientation && ! $write( $orientation, 1 ) ) ) ) {
            return false;
        }

        // PixelXDimension and PixelYDimension, in the EXIF IFD.
        $pointer = null === $ifd0 ? false : $find( $ifd0, 0x8769 );
        $exif    = $pointer ? $read( $pointer + 8, 4 ) : null;

        if ( null !== $exif ) {
            foreach ( array( 0xA002 => 'width', 0xA003 => 'height' ) as $tag => $dimension ) {
                $entry = $find( $exif, $tag );
                if ( $entry ) {
                    $write( $entry, (int) $size[ $dimension ] );
                }
            }
        }

        $pointer = $strip_location ? $find( $ifd0, 0x8825 ) : null;

        if ( $strip_location ) {
            // A GPS pointer only belongs in IFD0. Anything else is too odd to clean: leave the EXIF out.
            $end  = $ifd0 + 2 + $read( $ifd0, 2 ) * 12;
            $next = $read( $end, 4 );

            if ( null === $next || ( $next && null !== $find( $next, 0x8825 ) ) ) {
                return false;
            }
        }

        if ( $pointer ) {
            $gps   = $read( $pointer + 8, 4 );
            $count = null === $gps ? null : $read( $gps, 2 );
            $end   = $ifd0 + 2 + $read( $ifd0, 2 ) * 12;

            // The GPS IFD, with the pointer to the next IFD, and the first IFD's pointer to the next.
            if ( null === $count || $gps + 6 + $count * 12 > strlen( $tiff ) || $end + 4 > strlen( $tiff ) ) {
                return false;
            }

            // Bytes per value of each type: BYTE, ASCII, SHORT, LONG, RATIONAL, UNDEFINED, SLONG, SRATIONAL.
            $type_sizes = array( 1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 7 => 1, 9 => 4, 10 => 8 );

            for ( $entry = $gps + 2; $entry < $gps + 2 + $count * 12; $entry += 12 ) {
                $type  = $read( $entry + 2, 2 );
                $bytes = isset( $type_sizes[ $type ] ) ? $type_sizes[ $type ] * $read( $entry + 4, 4 ) : null;

                if ( null === $bytes ) {
                    return false;
                }

                // Values over 4 bytes are stored elsewhere.
                if ( $bytes > 4 ) {
                    $value = $read( $entry + 8, 4 );

                    if ( null === $value || $value + $bytes > strlen( $tiff ) ) {
                        return false;
                    }

                    $tiff = substr_replace( $tiff, str_repeat( "\0", $bytes ), $value, $bytes );
                }
            }

            $tiff = substr_replace( $tiff, str_repeat( "\0", 6 + $count * 12 ), $gps, 6 + $count * 12 );

            // Move the entries after the pointer, and the pointer to the next IFD, up by one entry.
            $rest = substr( $tiff, $pointer + 12, $end + 4 - $pointer - 12 );
            $tiff = substr_replace( $tiff, $rest . str_repeat( "\0", 12 ), $pointer, strlen( $rest ) + 12 );
            $tiff = substr_replace( $tiff, pack( $formats[2], $read( $ifd0, 2 ) - 1 ), $ifd0, 2 );

            // A second pointer.
            if ( null !== $find( $ifd0, 0x8825 ) ) {
                return false;
            }
        }

        return substr( $segment, 0, 10 ) . $tiff;
    }

    /**
     * Check that an image is complete, with nothing after it.
     *
     * Also needed for new files: GD can report success for a truncated file (e.g. when the disk is full),
     * which would then look like a good saving.
     *
     * @param string $file_path   Path to the image file.
     * @param string $mime_type   MIME type of the image.
     * @param bool   $any_content Optional. Accept a JPEG with content that re-encoding would lose.
     * @return bool
     */
    private function is_complete_image( $file_path, $mime_type, $any_content = false ) {
        $size = file_exists( $file_path ) ? filesize( $file_path ) : 0;

        if ( $size < 12 ) {
            return false;
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ( 'image/webp' === $mime_type ) {
            // The RIFF header holds the file size, less its own 8 bytes.
            $header = unpack( 'a4riff/Vlength', file_get_contents( $file_path, false, null, 0, 8 ) );
            return 'RIFF' === $header['riff'] && $header['length'] + 8 === $size;
        }

        if ( 'image/gif' === $mime_type ) {
            // The image data ends with an empty block, and the file with a semicolon.
            return "\x00;" === file_get_contents( $file_path, false, null, $size - 2 );
        }

        // PNG chunks and AVIF boxes both start with a 4-byte length and a 4-byte type.
        if ( in_array( $mime_type, array( 'image/png', 'image/avif' ), true ) ) {
            $is_png = 'image/png' === $mime_type;
            $offset = $is_png ? 8 : 0;
            $type   = '';
            $handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

            while ( $handle && 0 === fseek( $handle, $offset ) && 8 === strlen( $header = (string) fread( $handle, 8 ) ) ) {
                $chunk = unpack( 'Nlength/a4type', $header );
                $type  = $chunk['type'];

                // A PNG length leaves out the length, type and checksum.
                $length = $chunk['length'] + ( $is_png ? 12 : 0 );

                if ( $length < 8 ) {
                    break;
                }

                $offset += $length;
            }

            if ( $handle ) {
                fclose( $handle );
            }

            return $offset === $size && ( ! $is_png || 'IEND' === $type );
        }
        // phpcs:enable

        return 'image/jpeg' === $mime_type && false !== $this->get_jpeg_metadata( $file_path, $any_content );
    }

    /**
     * Check the dimensions of a saved image.
     *
     * @param string $file_path Path to the image file.
     * @param string $mime_type MIME type of the image.
     * @param array  $size      Expected 'width' and 'height'.
     * @return bool
     */
    private function has_dimensions( $file_path, $mime_type, $size ) {
        $image_info = wp_getimagesize( $file_path );

        if ( ! $image_info ) {
            return false;
        }

        // Imagick keeps the canvas of a GIF, which can be larger than the image on it.
        if ( 'image/gif' === $mime_type ) {
            return $image_info[0] >= $size['width'] && $image_info[1] >= $size['height'];
        }

        return (int) $size['width'] === $image_info[0] && (int) $size['height'] === $image_info[1];
    }

    /**
     * Get the EXIF orientation of a JPEG.
     *
     * @param string $file_path Path to the image file.
     * @return int Orientation (1-8, 1 = upright or not tagged), or 0 if there may be a tag but it can't be read.
     */
    private function get_exif_orientation( $file_path ) {
        if ( 'image/jpeg' !== wp_get_image_mime( $file_path ) ) {
            return 1;
        }

        if ( ! is_callable( 'exif_read_data' ) ) {
            // EXIF is stored in an APP1 segment.
            $segments = array();
            @getimagesize( $file_path, $segments ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return isset( $segments['APP1'] ) ? 0 : 1;
        }

        $exif        = @exif_read_data( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $orientation = isset( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Check if a file is a WebP containing any of the given chunk types.
     *
     * @param string $file_path Path to the image file.
     * @param array  $types     Four-character chunk types.
     * @return bool
     */
    private function webp_has_chunk( $file_path, $types ) {
        $handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

        if ( ! $handle ) {
            return false;
        }

        $found  = false;
        $header = (string) fread( $handle, 12 );

        if ( 'RIFF' === substr( $header, 0, 4 ) && 'WEBP' === substr( $header, 8, 4 ) ) {
            // Each chunk has a 4-byte type, a 4-byte length, and data padded to an even length.
            while ( ! $found && 8 === strlen( $chunk_header = (string) fread( $handle, 8 ) ) ) {
                $chunk = unpack( 'a4type/Vlength', $chunk_header );
                $found = in_array( $chunk['type'], $types, true );
                fseek( $handle, $chunk['length'] + ( $chunk['length'] & 1 ), SEEK_CUR );
            }
        }

        fclose( $handle );

        return $found;
    }

    /**
     * Check if a PNG image has transparency (alpha channel with non-opaque pixels).
     *
     * @param string $file_path Path to the PNG file.
     * @return bool True if the image has transparent pixels.
     */
    public function png_has_transparency( $file_path ) {
        if ( ! is_readable( $file_path ) ) {
            return true; // Assume transparency if we can't read the file (safe default).
        }

        // Quick check: if the PNG doesn't have an alpha channel in its header, it's not transparent.
        // PNG color type is at byte offset 25. Type 4 = greyscale+alpha, type 6 = RGBA.
        $header = file_get_contents( $file_path, false, null, 0, 26 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

        if ( false === $header || strlen( $header ) < 26 ) {
            return true; // Assume transparency if we can't read header (safe default).
        }

        $color_type = ord( $header[25] );

        // Color types without alpha: 0 (greyscale), 2 (RGB), 3 (palette).
        if ( 0 === $color_type || 2 === $color_type ) {
            return false;
        }

        // For palette-based PNGs (type 3), scan PNG chunks for tRNS without loading full file.
        if ( 3 === $color_type ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $handle = fopen( $file_path, 'rb' );
            if ( ! $handle ) {
                return true; // Assume transparency if we can't read (safe default).
            }

            // Skip the 8-byte PNG signature.
            fseek( $handle, 8 );
            $found_trns = false;

            // Read chunks: each has 4-byte length + 4-byte type + data + 4-byte CRC.
            // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
            while ( ! feof( $handle ) ) {
                $chunk_header = fread( $handle, 8 );
                if ( false === $chunk_header || strlen( $chunk_header ) < 8 ) {
                    break;
                }

                $chunk_data = unpack( 'Nlength/a4type', $chunk_header );
                $chunk_type = $chunk_data['type'];

                if ( 'tRNS' === $chunk_type ) {
                    $found_trns = true;
                    break;
                }

                if ( 'IEND' === $chunk_type ) {
                    break;
                }

                // Skip chunk data + 4-byte CRC.
                fseek( $handle, $chunk_data['length'] + 4, SEEK_CUR );
            }

            fclose( $handle );

            return $found_trns;
        }

        // Types 4 and 6 have alpha — sample pixels to check if any are actually non-opaque.
        $image = @imagecreatefrompng( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( ! $image ) {
            return true; // Assume transparency if we can't load (safe default).
        }

        $width  = imagesx( $image );
        $height = imagesy( $image );

        // Sample pixels rather than checking every one (performance).
        $step = max( 1, intval( sqrt( $width * $height / 1000 ) ) );

        for ( $x = 0; $x < $width; $x += $step ) {
            for ( $y = 0; $y < $height; $y += $step ) {
                $rgba  = imagecolorat( $image, $x, $y );
                $alpha = ( $rgba >> 24 ) & 0x7F;

                if ( $alpha > 0 ) {
                    if ( PHP_VERSION_ID < 80000 ) { imagedestroy( $image ); } // No-op (and deprecated) since PHP 8.0.
                    return true;
                }
            }
        }

        if ( PHP_VERSION_ID < 80000 ) { imagedestroy( $image ); } // No-op (and deprecated) since PHP 8.0.
        return false;
    }

    /**
     * Process an image without modifying the original.
     *
     * @param string $file_path Path to the image file.
     * @param array  $options   Optional. Processing options.
     * @return string|WP_Error Path to processed file or WP_Error on failure.
     */
    public function process_copy( $file_path, $options = array() ) {
        if ( ! $this->is_processable_image( $file_path ) ) {
            return new WP_Error( 'invalid_image', __( 'File is not a supported image type.', 'bunny-net-offload-gelform' ) );
        }

        // Validate file path is within allowed directories (defense in depth).
        $file_path   = wp_normalize_path( realpath( $file_path ) );
        $upload_dir  = wp_upload_dir();
        $uploads_path = wp_normalize_path( $upload_dir['basedir'] );
        $content_path = wp_normalize_path( WP_CONTENT_DIR );

        if ( false === $file_path || ( 0 !== strpos( $file_path, $uploads_path ) && 0 !== strpos( $file_path, $content_path ) ) ) {
            return new WP_Error( 'invalid_path', __( 'File path is not within allowed directories.', 'bunny-net-offload-gelform' ) );
        }

        $config = bunny_net_offload_gelform()->get_config();

        // Merge options with config defaults.
        $defaults = array(
            'max_width'       => isset( $config['max_width'] ) ? $config['max_width'] : 2048,
            'max_height'      => isset( $config['max_height'] ) ? $config['max_height'] : 2048,
            'jpeg_quality'    => isset( $config['jpeg_quality'] ) ? $config['jpeg_quality'] : 85,
            'png_compression' => isset( $config['png_compression'] ) ? $config['png_compression'] : 6,
            'webp_quality'    => isset( $config['webp_quality'] ) ? $config['webp_quality'] : 82,
        );

        $options = wp_parse_args( $options, $defaults );

        // Load the image editor.
        $editor = wp_get_image_editor( $file_path );

        if ( is_wp_error( $editor ) ) {
            return $editor;
        }

        // Get original dimensions.
        $original_size = $editor->get_size();

        // Check if resizing is needed.
        $needs_resize = (
            $original_size['width'] > $options['max_width'] ||
            $original_size['height'] > $options['max_height']
        );

        if ( $needs_resize ) {
            $result = $editor->resize( $options['max_width'], $options['max_height'], false );

            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        // Get MIME type.
        $mime_type = $this->get_mime_type( $file_path );

        // Set quality settings based on image type.
        if ( 'image/webp' === $mime_type ) {
            $editor->set_quality( $options['webp_quality'] );
        } else {
            $editor->set_quality( $options['jpeg_quality'] );
        }

        // Generate temp output filename.
        $upload_dir = wp_upload_dir();
        $temp_dir   = $upload_dir['basedir'] . '/bnog-temp';

        if ( ! file_exists( $temp_dir ) ) {
            wp_mkdir_p( $temp_dir );

            // Add .htaccess for security.
            $htaccess = $temp_dir . '/.htaccess';
            if ( ! file_exists( $htaccess ) ) {
                file_put_contents( $htaccess, 'deny from all' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            }
        }

        $pathinfo    = pathinfo( $file_path );
        $output_file = $temp_dir . '/' . uniqid( 'bnog_' ) . '.' . $pathinfo['extension'];

        // Save processed image.
        $saved = $editor->save( $output_file, $mime_type );

        if ( is_wp_error( $saved ) ) {
            return $saved;
        }

        return $saved['path'];
    }

    /**
     * Get image dimensions.
     *
     * @param string $file_path Path to the image file.
     * @return array|false Array with 'width' and 'height' or false on failure.
     */
    public function get_dimensions( $file_path ) {
        $editor = wp_get_image_editor( $file_path );

        if ( is_wp_error( $editor ) ) {
            return false;
        }

        return $editor->get_size();
    }

    /**
     * Clean up temporary processed files.
     *
     * @param int $max_age Maximum age in seconds (default: 1 hour).
     */
    public function cleanup_temp_files( $max_age = 3600 ) {
        $upload_dir = wp_upload_dir();
        $temp_dir   = $upload_dir['basedir'] . '/bnog-temp';

        if ( ! is_dir( $temp_dir ) ) {
            return;
        }

        $files = glob( $temp_dir . '/bnog_*' );

        if ( empty( $files ) ) {
            return;
        }

        $now = time();

        foreach ( $files as $file ) {
            if ( is_file( $file ) ) {
                $file_age = $now - filemtime( $file );

                if ( $file_age > $max_age ) {
                    wp_delete_file( $file );
                }
            }
        }
    }

    /**
     * Get estimated file size after compression.
     *
     * @param string $file_path Path to the image file.
     * @param int    $quality   JPEG quality (1-100).
     * @return int|false Estimated size in bytes or false on failure.
     */
    public function estimate_compressed_size( $file_path, $quality = 85 ) {
        if ( ! is_readable( $file_path ) ) {
            return false;
        }

        $original_size = filesize( $file_path );

        if ( false === $original_size ) {
            return false;
        }

        $mime_type = $this->get_mime_type( $file_path );

        // Rough estimation based on format and quality.
        switch ( $mime_type ) {
            case 'image/jpeg':
            case 'image/jpg':
                // JPEG compression is roughly linear with quality.
                $ratio = $quality / 100;
                return intval( $original_size * $ratio * 0.7 );

            case 'image/png':
                // PNG is lossless, size depends on image complexity.
                return intval( $original_size * 0.85 );

            case 'image/webp':
                // WebP is generally more efficient.
                return intval( $original_size * 0.6 );

            default:
                return $original_size;
        }
    }
}

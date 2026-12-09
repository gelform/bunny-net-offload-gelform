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
     * Temporary file being written by compress(), '' if none, or null before the first.
     *
     * @var string|null
     */
    private $temp_file = null;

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
     * @param array  $options   Optional. Processing options.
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
        );

        $options = wp_parse_args( $options, $defaults );

        // Saving an animated WebP would keep only its first frame.
        if ( $this->webp_has_chunk( $file_path, array( 'ANIM', 'ANMF' ) ) ) {
            return $file_path;
        }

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
                // Save as JPEG with unique filename (avoid collisions).
                $dir      = dirname( $file_path );
                $basename = pathinfo( $file_path, PATHINFO_FILENAME ) . '.jpg';
                $unique   = wp_unique_filename( $dir, $basename );
                $new_file_path = $dir . '/' . $unique;

                // The editor resets its quality to the WordPress default when the output type changes.
                $quality = function () use ( $options ) {
                    return (int) $options['jpeg_quality'];
                };
                add_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
                add_filter( 'jpeg_quality', $quality, PHP_INT_MAX );

                try {
                    $saved = $editor->save( $new_file_path, 'image/jpeg' );
                } finally {
                    remove_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
                    remove_filter( 'jpeg_quality', $quality, PHP_INT_MAX );
                }
            } else {
                // Save over the original file.
                $saved = $editor->save( $file_path, $mime_type );
            }

            if ( is_wp_error( $saved ) ) {
                bunny_net_offload_gelform()->log( 'Failed to save processed image: ' . $saved->get_error_message(), 'error' );
                return $saved;
            }

            $output_file = $saved['path'];

            // If we converted PNG to JPEG, delete the original PNG.
            if ( $convert_png && file_exists( $file_path ) && $output_file !== $file_path ) {
                wp_delete_file( $file_path );
                bunny_net_offload_gelform()->log( sprintf( 'Converted PNG to JPEG: %s -> %s', $file_path, $output_file ), 'info' );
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
     * Re-encode a JPEG or WebP at the editor's quality, keeping the result only if it is meaningfully smaller.
     *
     * Nothing but bytes may be lost: files whose metadata, colours or extra content
     * might not survive are left alone, as is the original on any failure.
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

        // Leave alone lossless WebP, and WebP with a colour profile or metadata.
        if ( $this->webp_has_chunk( $file_path, array( 'VP8L', 'ICCP', 'EXIF', 'XMP ' ) ) ) {
            return;
        }

        $metadata = array();

        if ( 'image/jpeg' === $mime_type ) {
            $image_info = wp_getimagesize( $file_path );
            $channels   = isset( $image_info['channels'] ) ? $image_info['channels'] : 0;
            $metadata   = $this->get_jpeg_metadata( $file_path );

            // Leave alone CMYK, malformed files, and files with data after the image (e.g. motion photos).
            if ( ! in_array( $channels, array( 1, 3 ), true ) || false === $metadata || ! $this->is_complete_image( $file_path, $mime_type ) ) {
                return;
            }

            // GD saves greyscale as RGB, which a greyscale colour profile doesn't fit.
            if ( 1 === $channels && isset( $metadata["\xE2ICC_PROFILE"] ) ) {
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
     * Delete the temporary file left by compress(), if any.
     */
    public function delete_temp_file() {
        if ( $this->temp_file && file_exists( $this->temp_file ) ) {
            wp_delete_file( $this->temp_file );
        }

        $this->temp_file = '';
    }

    /**
     * Read the EXIF, XMP, colour profile and IPTC segments of a JPEG.
     *
     * @param string $file_path Path to the JPEG file.
     * @return array|false Raw segments grouped by marker and identifier (e.g. "\xE1Exif"), or false
     *                     if the file is malformed or holds several images.
     */
    private function get_jpeg_metadata( $file_path ) {
        $handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

        if ( ! $handle ) {
            return false;
        }

        $segments = array();
        $valid    = false;

        if ( "\xFF\xD8" === fread( $handle, 2 ) ) {
            // Each segment has a 2-byte marker, and a 2-byte length that counts itself.
            while ( 4 === strlen( $header = (string) fread( $handle, 4 ) ) ) {
                $marker = ord( $header[1] );
                $length = unpack( 'n', substr( $header, 2 ) )[1] - 2;

                // Only markers from 0xC0 up have a length, apart from 0xD0-0xD9.
                if ( "\xFF" !== $header[0] || $marker < 0xC0 || 0xFF === $marker || ( $marker >= 0xD0 && $marker <= 0xD9 ) || $length < 0 ) {
                    break;
                }

                // Start of scan: the image data follows.
                if ( 0xDA === $marker ) {
                    $valid = true;
                    break;
                }

                $data = $length > 0 ? (string) fread( $handle, $length ) : '';

                if ( strlen( $data ) !== $length ) {
                    break;
                }

                // APP1 (EXIF, XMP), APP2 (colour profile) and APP13 (IPTC).
                if ( in_array( $marker, array( 0xE1, 0xE2, 0xED ), true ) ) {
                    $identifier = strstr( $data, "\0", true );

                    // Multi-picture format: re-encoding would lose the other images (e.g. an HDR gain map).
                    if ( 'MPF' === $identifier ) {
                        break;
                    }

                    $segments[ $header[1] . $identifier ][] = $header . $data;
                }
            }
        }

        fclose( $handle );

        return $valid ? $segments : false;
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

        if ( ! empty( $saved ) || false === $saved ) {
            return false !== $saved && ! array_diff_key( $metadata, $saved );
        }

        $image = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

        // Insert after the start-of-image marker, and the JFIF segment if there is one.
        $offset = "\xFF\xE0" === substr( $image, 2, 2 ) ? 4 + unpack( 'n', substr( $image, 4, 2 ) )[1] : 2;
        $image  = substr_replace( $image, implode( '', array_merge( ...array_values( $metadata ) ) ), $offset, 0 );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        return strlen( $image ) === file_put_contents( $file_path, $image );
    }

    /**
     * Check that an encoded JPEG or WebP was written to the end.
     *
     * GD can report success for a truncated file (e.g. when the disk is full),
     * which would then look like a good saving.
     *
     * @param string $file_path Path to the image file.
     * @param string $mime_type MIME type of the image.
     * @return bool
     */
    private function is_complete_image( $file_path, $mime_type ) {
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

        // A JPEG ends with an end-of-image marker.
        return "\xFF\xD9" === file_get_contents( $file_path, false, null, $size - 2 );
        // phpcs:enable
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

<?php
/**
 * URL Rewriter
 *
 * Filters WordPress image URLs to serve from CDN.
 *
 * @package BunnyNetOffloadGelform
 * @since 1.0.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * URL Rewriter class.
 *
 * @since 1.0.0
 */
class BNOG_URL_Rewriter {

    /**
     * Paths to exclude from CDN URL rewriting.
     *
     * These are plugin cache/generated paths that won't exist on CDN.
     *
     * @var array
     */
    private const EXCLUDED_PATHS = array(
        '/bb-plugin/',        // Beaver Builder cache/cropped images.
        '/bb-theme/',         // Beaver Builder theme cache.
        '/fl-builder/',       // Beaver Builder alternate path.
        '/cache/',            // Generic cache folders.
        '/bwg_',              // Photo Gallery plugin.
        '/wpcf7_',            // Contact Form 7.
    );

    /**
     * Cache for CDN URL availability checks.
     *
     * @var array
     */
    private $availability_cache = array();

    /**
     * Cached effective CDN URL.
     *
     * @var string|null
     */
    private $effective_cdn_url = null;

    /**
     * Sizes that failed to upload, as paths in the uploads folder (keys), per blog ID.
     *
     * @var array
     */
    private $failed_files = array();

    /**
     * How many failed sizes to look at. Every page loads them, so their number must be limited.
     *
     * @var int
     */
    const MAX_FAILED_FILES = 1000;

    /**
     * Object cache group for which files the plugin recorded as uploaded.
     *
     * @var string
     */
    const CDN_FILES_CACHE_GROUP = 'bnog_cdn_files';

    /**
     * How many main files to look up in one query.
     *
     * @var int
     */
    const CDN_FILES_QUERY_SIZE = 1000;

    /**
     * Whether the plugin recorded a file as uploaded: remote path => bool, per blog ID.
     *
     * @var array
     */
    private $cdn_files = array();

    /**
     * Constructor.
     */
    public function __construct() {
        // Only hook if configured.
        add_action( 'init', array( $this, 'setup_filters' ) );

        // Lookups of uploaded files are cached; forget them when the records change.
        // A new record only adds a file, which is noted without forgetting the rest: a
        // sync adds thousands. Changes and removals make every lookup stale.
        add_action( 'added_post_meta', array( $this, 'note_added_record' ), 10, 4 );
        add_action( 'updated_post_meta', array( $this, 'maybe_clear_cdn_files_cache' ), 10, 3 );
        add_action( 'deleted_post_meta', array( $this, 'maybe_clear_cdn_files_cache' ), 10, 3 );
        // handle_delete() removes the size records with a query that fires no meta hooks.
        add_action( 'deleted_post', array( $this, 'maybe_clear_cdn_files_cache_for_post' ), 10, 2 );
    }

    /**
     * Setup URL rewriting filters if configured.
     */
    public function setup_filters() {
        if ( ! bunny_net_offload_gelform()->is_configured() ) {
            return;
        }

        // Filter attachment URL.
        add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 99, 2 );

        // Filter attachment image src.
        add_filter( 'wp_get_attachment_image_src', array( $this, 'filter_image_src' ), 99, 4 );

        // Filter srcset for responsive images.
        add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_srcset' ), 99, 5 );

        // Filter content URLs - use high priority like WP Offload Media.
        add_filter( 'the_content', array( $this, 'filter_content' ), 100 );
        add_filter( 'the_excerpt', array( $this, 'filter_content' ), 100 );

        // Filter attachment image attributes.
        add_filter( 'wp_get_attachment_image_attributes', array( $this, 'filter_image_attributes' ), 99, 3 );

        // Filter wp_prepare_attachment_for_js - used by Beaver Builder's FLBuilderPhoto::get_attachment_data().
        add_filter( 'wp_prepare_attachment_for_js', array( $this, 'filter_attachment_for_js' ), 99, 3 );

        // Filter attachment metadata for responsive images.
        add_filter( 'wp_get_attachment_metadata', array( $this, 'filter_attachment_metadata' ), 99, 2 );

        // Beaver Builder specific hooks.
        add_filter( 'fl_builder_photo_data', array( $this, 'filter_bb_photo_data' ), 99, 3 );
        add_filter( 'fl_builder_photo_module_url', array( $this, 'filter_bb_photo_url' ), 99, 2 );
        add_filter( 'fl_builder_photo_module_cropped_url', array( $this, 'filter_bb_photo_cropped_url' ), 99, 3 );

        // Widget filters.
        add_filter( 'widget_display_callback', array( $this, 'filter_widget' ), 99 );
        add_filter( 'widget_block_content', array( $this, 'filter_content' ), 99 );

        // Custom CSS filter.
        add_filter( 'wp_get_custom_css', array( $this, 'filter_content' ), 99 );

        // Theme customizer filters.
        add_filter( 'theme_mod_background_image', array( $this, 'filter_single_url' ), 99 );
        add_filter( 'theme_mod_header_image', array( $this, 'filter_single_url' ), 99 );
    }

    /**
     * Filter attachment URL to use CDN.
     *
     * @param string $url           Attachment URL.
     * @param int    $attachment_id Attachment ID.
     * @return string Modified URL.
     */
    public function filter_attachment_url( $url, $attachment_id ) {
        // Check for stored CDN URL.
        $cdn_url = get_post_meta( $attachment_id, '_bnog_cdn_url', true );

        if ( ! empty( $cdn_url ) ) {
            // Verify CDN is available (with caching).
            if ( $this->is_cdn_available() ) {
                // Rewrite with custom domain if configured.
                return $this->rewrite_cdn_url_with_effective_base( $cdn_url );
            }
        }

        return $url;
    }

    /**
     * Filter image src array.
     *
     * @param array|false  $image         Image src array or false.
     * @param int          $attachment_id Attachment ID.
     * @param string|int[] $size          Image size.
     * @param bool         $icon          Whether the image should be treated as icon.
     * @return array|false Modified image src array.
     */
    public function filter_image_src( $image, $attachment_id, $size, $icon ) {
        if ( false === $image || ! is_array( $image ) ) {
            return $image;
        }

        // A stored CDN URL may be that of an older version.
        $failed_file_url = $this->get_failed_file_url( $image[0] );
        if ( $failed_file_url ) {
            $image[0] = $failed_file_url;
            return $image;
        }

        // Check for size-specific CDN URL.
        $size_name = is_array( $size ) ? implode( 'x', $size ) : $size;
        $cdn_url   = get_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, true );

        if ( empty( $cdn_url ) ) {
            $main_cdn_url = get_post_meta( $attachment_id, '_bnog_cdn_url', true );

            if ( empty( $main_cdn_url ) || ! $this->is_cdn_available() ) {
                return $image;
            }

            // The URL is built from the main file's CDN URL, but a size without a record
            // may never have been uploaded.
            $local_url = $this->cdn_url_to_local( $image[0] );

            if ( wp_basename( $local_url ) === wp_basename( $main_cdn_url ) ) {
                $image[0] = $this->rewrite_cdn_url_with_effective_base( $main_cdn_url );
            } else {
                $image[0] = $this->local_url_to_cdn( $local_url, $attachment_id );
            }

            return $image;
        }

        if ( $this->is_cdn_available() ) {
            // Rewrite with custom domain if configured.
            $cdn_url = $this->rewrite_cdn_url_with_effective_base( $cdn_url );

            // If we have a size-specific URL, use it.
            if ( strpos( $cdn_url, '-' . $image[1] . 'x' . $image[2] . '.' ) !== false ) {
                $image[0] = $cdn_url;
            } else {
                // Construct size-specific URL from main URL.
                $image[0] = $this->construct_size_url( $cdn_url, $attachment_id, $size );
            }
        }

        return $image;
    }

    /**
     * Filter srcset for responsive images.
     *
     * @param array  $sources       Array of image sources.
     * @param array  $size_array    Width and height of the image.
     * @param string $image_src     Image src.
     * @param array  $image_meta    Image meta.
     * @param int    $attachment_id Attachment ID.
     * @return array Modified sources array.
     */
    public function filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
        if ( empty( $sources ) || ! $this->is_cdn_available() ) {
            return $sources;
        }

        $cdn_base_url = $this->get_effective_cdn_url();

        if ( empty( $cdn_base_url ) ) {
            return $sources;
        }

        foreach ( $sources as $width => $source ) {
            $failed_file_url = $this->get_failed_file_url( $source['url'] );
            if ( $failed_file_url ) {
                $sources[ $width ]['url'] = $failed_file_url;
                continue;
            }

            // Check if this is already a CDN URL.
            if ( strpos( $source['url'], $cdn_base_url ) !== false ) {
                continue;
            }

            // Try to get size-specific CDN URL.
            $size_key      = $this->find_size_key_by_dimensions( $image_meta, $source['url'] );
            $size_cdn_url  = $size_key ? get_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_key, true ) : '';

            if ( ! empty( $size_cdn_url ) ) {
                // Rewrite with custom domain if configured.
                $sources[ $width ]['url'] = $this->rewrite_cdn_url_with_effective_base( $size_cdn_url );
            } else {
                // Convert local URL to CDN URL, if it was uploaded.
                $sources[ $width ]['url'] = $this->local_url_to_cdn( $source['url'], $attachment_id );
            }
        }

        return $sources;
    }

    /**
     * Filter post content to rewrite media URLs.
     *
     * @param string $content Post content.
     * @return string Modified content.
     */
    public function filter_content( $content ) {
        if ( empty( $content ) || ! is_string( $content ) || ! $this->is_cdn_available() ) {
            return $content;
        }

        $cdn_base_url = $this->get_effective_cdn_url();

        if ( empty( $cdn_base_url ) ) {
            return $content;
        }

        $content = $this->replace_cdn_urls_of_failed_files( $content );

        // Get upload directory info.
        $upload_dir = wp_upload_dir();
        $base_url   = $upload_dir['baseurl'];

        // Match the base URL with either scheme or none. The scheme must be part of the match:
        // an old http:// link on an https site would otherwise become http:https://.
        $base_pattern = '(?:https?:)?' . preg_quote( preg_replace( '/^https?:/', '', $base_url ), '/' );

        // Build file extension pattern.
        $config   = bunny_net_offload_gelform()->get_config();
        $sync_all = ! empty( $config['sync_all_files'] );

        // Image extensions are always included.
        $extensions = 'jpg|jpeg|png|gif|webp|svg';

        // Add other file types if sync_all_files is enabled.
        if ( $sync_all ) {
            $extensions .= '|pdf|doc|docx|xls|xlsx|ppt|pptx|zip|rar|mp3|mp4|mov|avi|wmv|flv|ogg|wav|txt|csv';
        }

        $pattern = '/(' . $base_pattern . '\/[^\s"\'<>\)]+\.(?:' . $extensions . '))(?=["\'\s<>\)]|$)/i';

        // First, process img tags with wp-image-X class (like WP Offload Media).
        // This allows us to get the attachment ID directly.
        $attachment_ids = array();
        $content        = $this->filter_img_tags( $content, $attachment_ids );

        // The other links that are here: those of the block's images (such as a link to
        // the full size around an image) are decided by their attachment, the rest are
        // looked up at once, instead of one query per link.
        if ( preg_match_all( $pattern, $content, $links ) ) {
            $lookups = array();
            foreach ( array_unique( $links[1] ) as $link ) {
                $link = $this->parse_local_url( $link );
                if ( $link && file_exists( $link['file'] ) ) {
                    $lookups[] = $link;
                }
            }
            $this->resolve_from_attachments( $lookups, $attachment_ids );
            $this->load_cdn_files( $lookups );
        }

        return preg_replace_callback(
            $pattern,
            function ( $matches ) {
                return $this->local_url_to_cdn( $matches[1] );
            },
            $content
        );
    }

    /**
     * Filter img tags to rewrite URLs using wp-image-X class to get attachment ID.
     *
     * @param string $content        Content with img tags.
     * @param int[]  $attachment_ids Set to the IDs of the attachments found.
     * @return string Modified content.
     */
    private function filter_img_tags( $content, &$attachment_ids = array() ) {
        // Find all img tags.
        if ( ! preg_match_all( '/<img [^>]+>/', $content, $matches ) || empty( $matches[0] ) ) {
            return $content;
        }

        $replacements = array();
        $img_tags     = array();

        foreach ( array_unique( $matches[0] ) as $img_tag ) {
            // Try to get attachment ID from wp-image-X class.
            if ( preg_match( '/wp-image-([0-9]+)/i', $img_tag, $class_match ) ) {
                $img_tags[ $img_tag ] = (int) $class_match[1];
            }
        }

        // One query for the records of all of them, unless core loaded them already.
        $attachment_ids = array_values( array_unique( $img_tags ) );
        update_meta_cache( 'post', $attachment_ids );

        foreach ( $img_tags as $img_tag => $attachment_id ) {
            // Get the src attribute.
            if ( ! preg_match( '/src=["\']([^"\']+)["\']/', $img_tag, $src_match ) ) {
                continue;
            }

            $original_src = $src_match[1];

            // Skip if already a CDN URL.
            $cdn_base = $this->get_effective_cdn_url();
            if ( strpos( $original_src, $cdn_base ) !== false ) {
                continue;
            }

            // Convert to CDN URL, if it was uploaded.
            $cdn_src     = $this->local_url_to_cdn( $original_src, $attachment_id );
            $new_img_tag = $img_tag;

            if ( $cdn_src !== $original_src ) {
                // Only where a URL starts: a relative src is also part of the full URLs in srcset.
                $new_img_tag = preg_replace_callback(
                    '/(?<=["\'\s,])' . preg_quote( $original_src, '/' ) . '/',
                    function () use ( $cdn_src ) {
                        return $cdn_src;
                    },
                    $img_tag
                );
            }

            // Also update srcset if present: its sizes are checked one by one.
            if ( preg_match( '/srcset=["\']([^"\']+)["\']/', $new_img_tag, $srcset_match ) ) {
                $new_srcset  = $this->filter_srcset_string( $srcset_match[1], $attachment_id );
                $new_img_tag = str_replace( $srcset_match[1], $new_srcset, $new_img_tag );
            }

            if ( $new_img_tag !== $img_tag ) {
                $replacements[ $img_tag ] = $new_img_tag;
            }
        }

        // Apply all replacements.
        if ( ! empty( $replacements ) ) {
            $content = str_replace( array_keys( $replacements ), array_values( $replacements ), $content );
        }

        return $content;
    }

    /**
     * Filter attachment image attributes.
     *
     * @param array        $attr       Image attributes.
     * @param WP_Post      $attachment Attachment post object.
     * @param string|int[] $size       Requested image size.
     * @return array Modified attributes.
     */
    public function filter_image_attributes( $attr, $attachment, $size ) {
        if ( ! $this->is_cdn_available() ) {
            return $attr;
        }

        $attachment_id = isset( $attachment->ID ) ? (int) $attachment->ID : 0;

        // Filter src attribute.
        if ( ! empty( $attr['src'] ) ) {
            $attr['src'] = $this->local_url_to_cdn( $attr['src'], $attachment_id );
        }

        // Filter srcset attribute.
        if ( ! empty( $attr['srcset'] ) ) {
            $attr['srcset'] = $this->filter_srcset_string( $attr['srcset'], $attachment_id );
        }

        return $attr;
    }

    /**
     * Convert a local URL to CDN URL.
     *
     * Only files on the CDN get a CDN URL, see may_be_on_cdn().
     *
     * @param string $local_url     Local URL.
     * @param int    $attachment_id Attachment the URL belongs to, if known. Then only its
     *                              records are checked, which needs no query.
     * @return string CDN URL or original if not convertible.
     */
    public function local_url_to_cdn( $local_url, $attachment_id = 0 ) {
        if ( empty( $local_url ) || ! is_string( $local_url ) ) {
            return $local_url;
        }

        $cdn_base_url = $this->get_effective_cdn_url();

        if ( empty( $cdn_base_url ) ) {
            return $local_url;
        }

        $failed_file_url = $this->get_failed_file_url( $local_url );
        if ( $failed_file_url ) {
            return $failed_file_url;
        }

        // Exclude plugin cache/generated paths that won't exist on CDN.
        foreach ( self::EXCLUDED_PATHS as $excluded ) {
            if ( strpos( $local_url, $excluded ) !== false ) {
                return $local_url;
            }
        }

        // Already a CDN URL - check both with and without scheme.
        $cdn_base_no_scheme = preg_replace( '/^https?:/', '', $cdn_base_url );
        if ( strpos( $local_url, $cdn_base_url ) !== false || strpos( $local_url, $cdn_base_no_scheme ) !== false ) {
            return $local_url;
        }

        // Also check if it's already the Bunny.net CDN URL (original hostname).
        $config = bunny_net_offload_gelform()->get_config();
        if ( ! empty( $config['cdn_url'] ) && strpos( $local_url, $config['cdn_url'] ) !== false ) {
            return $local_url;
        }

        $upload_dir = wp_upload_dir();
        $base_url   = $upload_dir['baseurl'];
        $relative   = $this->get_uploads_relative_url( $local_url );

        // Not recognised as the uploads URL: the URL has another host, or none.
        if ( null !== $relative && false === strpos( $local_url, preg_replace( '/^https?:/', '', $base_url ) ) ) {
            $failed_file_url = $this->get_failed_file_url( $base_url . $relative );
            if ( $failed_file_url ) {
                return $failed_file_url;
            }
        }

        $link = $this->parse_local_url( $local_url );

        if ( ! $link || ! $this->may_be_on_cdn( $link, $attachment_id ) ) {
            return $local_url;
        }

        return trailingslashit( $cdn_base_url ) . $link['remote'];
    }

    /**
     * Get the part of an uploads URL after the uploads folder, such as /2026/12/photo.jpg.
     *
     * @param string $url URL with any scheme, or none.
     * @return string|null The relative URL, still encoded, or null if it isn't in uploads.
     */
    private function get_uploads_relative_url( $url ) {
        $upload_dir = wp_upload_dir();

        // With http, https, or no scheme.
        $base_url_no_scheme = preg_replace( '/^https?:/', '', $upload_dir['baseurl'] );
        $position           = strpos( $url, $base_url_no_scheme );

        if ( false !== $position ) {
            return substr( $url, $position + strlen( $base_url_no_scheme ) );
        }

        // Fallback: check for relative uploads path.
        $position = strpos( $url, '/wp-content/uploads/' );

        if ( false !== $position ) {
            return substr( $url, $position + strlen( '/wp-content/uploads' ) );
        }

        return null;
    }

    /**
     * Work out where a local link points: its path on the CDN and its local file.
     *
     * @param string $local_url Uploads or site URL.
     * @return array|false Array with 'remote' (path on the CDN as in the URL, for the CDN
     *                     URL), 'key' (decoded path on the CDN), 'file' (local file) and
     *                     'attached' (decoded path in uploads, or null). False if the URL
     *                     isn't local, or its path is unsafe to look at.
     */
    private function parse_local_url( $local_url ) {
        $upload_dir = wp_upload_dir();
        $relative   = $this->get_uploads_relative_url( $local_url );

        if ( null !== $relative ) {
            $remote = 'wp-content/uploads' . $relative;
            $base   = $upload_dir['basedir'];
        } else {
            $site_url           = site_url();
            $site_url_no_scheme = preg_replace( '/^https?:/', '', $site_url );

            if ( strpos( $local_url, $site_url ) !== false ) {
                $relative = str_replace( $site_url, '', $local_url );
            } elseif ( strpos( $local_url, $site_url_no_scheme ) !== false ) {
                $relative = str_replace( $site_url_no_scheme, '', $local_url );
            } else {
                return false;
            }

            $remote   = ltrim( $relative, '/' );
            $base     = untrailingslashit( ABSPATH );
            $relative = '/' . $remote;
        }

        // Decoded once, without query or fragment.
        $path = rawurldecode( preg_replace( '/[?#].*$/s', '', $relative ) );

        // file_exists() throws on a null byte, and ../ would look outside the folder.
        if ( false !== strpos( $path, "\0" ) || preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $path ) ) {
            return false;
        }

        $is_upload = 0 === strpos( $remote, 'wp-content/uploads/' ) && $base === $upload_dir['basedir'];

        return array(
            'remote'   => $remote,
            'key'      => ltrim( ( $is_upload ? 'wp-content/uploads' : '' ) . $path, '/' ),
            'file'     => $base . $path,
            'attached' => $is_upload ? ltrim( $path, '/' ) : null,
        );
    }

    /**
     * Whether a link to a file may go to the CDN.
     *
     * A file that isn't here may be on the CDN (local files are deleted after upload),
     * and the local link wouldn't work anyway. A file that is here goes to the CDN only
     * if the plugin recorded it as uploaded, or visitors would get a 404 from the CDN.
     *
     * @param array $link          From parse_local_url().
     * @param int   $attachment_id Attachment the link belongs to, or 0 to look it up.
     * @return bool
     */
    private function may_be_on_cdn( $link, $attachment_id = 0 ) {
        if ( ! file_exists( $link['file'] ) ) {
            return true;
        }

        $blog_id = get_current_blog_id();
        $key     = $link['key'];

        if ( $attachment_id ) {
            if ( isset( $this->get_attachment_records( $attachment_id )[ $key ] ) ) {
                $this->cdn_files[ $blog_id ][ $key ] = true;
            } elseif ( ! isset( $this->cdn_files[ $blog_id ][ $key ] ) ) {
                // Only for this request: other attachments' records weren't checked.
                $this->cdn_files[ $blog_id ][ $key ] = false;
            }
        } elseif ( ! isset( $this->cdn_files[ $blog_id ][ $key ] ) ) {
            $this->load_cdn_files( array( $link ) );
        }

        return ! empty( $this->cdn_files[ $blog_id ][ $key ] );
    }

    /**
     * Get the files an attachment recorded as uploaded, from the meta cache.
     *
     * A record counts whether or not the attachment is synced: the file was uploaded,
     * so the link works. A browser upload's main file is uploaded before it is synced.
     *
     * @param int $attachment_id Attachment ID.
     * @return array Decoded paths on the CDN as keys.
     */
    private function get_attachment_records( $attachment_id ) {
        $meta = get_post_meta( $attachment_id );

        if ( ! is_array( $meta ) ) {
            return array();
        }

        $urls = array();
        foreach ( $meta as $meta_key => $values ) {
            if ( 0 === strpos( $meta_key, '_bnog_cdn_url' ) ) {
                $urls = array_merge( $urls, $values );
            }
        }

        return $this->get_paths_of_cdn_urls( $urls );
    }

    /**
     * Get the paths on the CDN of stored CDN URLs.
     *
     * @param string[] $urls CDN URLs, as stored on upload.
     * @return array Paths as keys.
     */
    private function get_paths_of_cdn_urls( $urls ) {
        $cdn_url = trailingslashit( (string) bunny_net_offload_gelform()->get_config( 'cdn_url' ) );
        $paths   = array();

        foreach ( $urls as $url ) {
            if ( is_string( $url ) && '/' !== $cdn_url && 0 === strpos( $url, $cdn_url ) ) {
                $paths[ substr( $url, strlen( $cdn_url ) ) ] = true;
            }
        }

        return $paths;
    }

    /**
     * Look up which files were recorded as uploaded, for links without an attachment.
     *
     * Finds the attachments the files may belong to by their main file, as core's
     * attachment_url_to_postid() does, and reads their records, all in one query. The
     * results are cached in the object cache until records change. A file that isn't
     * found keeps its local link, which works: only files that are here are looked up.
     *
     * @param array[] $links From parse_local_url().
     */
    private function load_cdn_files( $links ) {
        global $wpdb;

        $blog_id = get_current_blog_id();
        $todo    = array(); // Key => link.

        foreach ( $links as $link ) {
            if ( ! isset( $this->cdn_files[ $blog_id ][ $link['key'] ] ) ) {
                $todo[ $link['key'] ] = $link;
            }
        }

        if ( ! $todo ) {
            return;
        }

        $cache_keys = array();
        foreach ( array_keys( $todo ) as $key ) {
            $cache_keys[ $key ] = $this->get_cdn_files_cache_key( $key );
        }

        $cached = wp_cache_get_multiple( array_values( $cache_keys ), self::CDN_FILES_CACHE_GROUP );

        foreach ( $todo as $key => $link ) {
            $value = isset( $cached[ $cache_keys[ $key ] ] ) ? $cached[ $cache_keys[ $key ] ] : false;

            if ( false !== $value ) {
                $this->cdn_files[ $blog_id ][ $key ] = 'yes' === $value;
                unset( $todo[ $key ] );
            }
        }

        // Main files the links may belong to. Files outside uploads were never uploaded.
        $candidates = array();
        foreach ( $todo as $link ) {
            if ( null !== $link['attached'] ) {
                $candidates = array_merge( $candidates, $this->get_main_file_candidates( $link['attached'] ) );
            }
        }
        $candidates = array_values( array_unique( $candidates ) );

        $found = array();
        $error = false;

        foreach ( array_chunk( $candidates, self::CDN_FILES_QUERY_SIZE ) as $chunk ) {
            // meta_key = '_wp_attached_file' bounds the search to one row per attachment.
            // STRAIGHT_JOIN reads a first, then r by post_id. Otherwise MySQL may read the
            // records by meta_key, which means every record of the site. Naming the index
            // would fail where plugins replaced it.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT a.meta_value AS attached, r.meta_value
                    FROM {$wpdb->postmeta} a
                    STRAIGHT_JOIN {$wpdb->postmeta} r ON r.post_id = a.post_id AND r.meta_key LIKE %s
                    WHERE a.meta_key = '_wp_attached_file' AND a.meta_value IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')',
                    array_merge( array( $wpdb->esc_like( '_bnog_cdn_url' ) . '%' ), $chunk )
                )
            );

            if ( $wpdb->last_error ) {
                $error = true;
                break;
            }

            // Compare again in PHP: the database collation ignores case and accents.
            $chunk = array_fill_keys( $chunk, true );
            $urls  = array();
            foreach ( $rows as $row ) {
                if ( isset( $chunk[ $row->attached ] ) ) {
                    $urls[] = $row->meta_value;
                }
            }

            $found += $this->get_paths_of_cdn_urls( $urls );
        }

        foreach ( array_keys( $todo ) as $key ) {
            $recorded = isset( $found[ $key ] );

            $this->cdn_files[ $blog_id ][ $key ] = $recorded;
            // Not known after an error: the local link is used, but not remembered.
            if ( $error ) {
                continue;
            }

            if ( $recorded ) {
                wp_cache_set( $cache_keys[ $key ], 'yes', self::CDN_FILES_CACHE_GROUP, DAY_IN_SECONDS );
            } else {
                // Add, not set: a sync may have recorded the file since the query, and
                // note_added_record()'s "yes" must win.
                wp_cache_add( $cache_keys[ $key ], 'no', self::CDN_FILES_CACHE_GROUP, DAY_IN_SECONDS );
            }
        }
    }

    /**
     * Get the main files an uploaded file may belong to: itself, or the image a size was made from.
     *
     * Sizes are named after the original image (photo-300x200.jpg for photo-scaled.jpg
     * or photo-rotated.jpg),
     * can have another format than the main file, and PDF previews end in -pdf.
     *
     * @param string $file Decoded path in uploads.
     * @return string[] Paths in uploads.
     */
    private function get_main_file_candidates( $file ) {
        $dir  = dirname( $file );
        $dir  = '.' === $dir ? '' : $dir . '/';
        $ext  = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
        $stem = pathinfo( $file, PATHINFO_FILENAME );

        $candidates = array( $file );

        if ( ! preg_match( '/^(.+)-\d+x\d+$/', $stem, $matches ) ) {
            return $candidates;
        }

        $stem = $matches[1];

        if ( preg_match( '/^(.+)-pdf$/', $stem, $pdf ) ) {
            $candidates[] = $dir . $pdf[1] . '.pdf';
        }

        foreach ( array_unique( array( $ext, 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ) ) as $main_ext ) {
            foreach ( array( '', '-scaled', '-rotated', '-scaled-rotated' ) as $suffix ) {
                $candidates[] = $dir . $stem . $suffix . '.' . $main_ext;
            }
        }

        return $candidates;
    }

    /**
     * Get the object cache key of a lookup.
     *
     * @param string $key Decoded path on the CDN.
     * @return string
     */
    private function get_cdn_files_cache_key( $key ) {
        // Keys include the CDN URL: they change with the pull zone.
        $cdn_url = (string) bunny_net_offload_gelform()->get_config( 'cdn_url' );

        return md5( $cdn_url . '|' . $key ) . ':' . wp_cache_get_last_changed( self::CDN_FILES_CACHE_GROUP );
    }

    /**
     * Decide links from the records of attachments the content refers to, without a query.
     *
     * A link to one of an attachment's files, such as the full size around its image,
     * is on the CDN if that attachment recorded it.
     *
     * @param array[] $links          From parse_local_url().
     * @param int[]   $attachment_ids Attachment IDs, whose meta is cached.
     */
    private function resolve_from_attachments( $links, $attachment_ids ) {
        $blog_id = get_current_blog_id();

        foreach ( $attachment_ids as $attachment_id ) {
            $records = $this->get_attachment_records( $attachment_id );
            $files   = $this->get_attachment_files( $attachment_id );

            foreach ( $links as $link ) {
                if ( isset( $records[ $link['key'] ] ) ) {
                    $this->cdn_files[ $blog_id ][ $link['key'] ] = true;
                } elseif ( null !== $link['attached'] && isset( $files[ $link['attached'] ] ) && ! isset( $this->cdn_files[ $blog_id ][ $link['key'] ] ) ) {
                    // Its file, never uploaded. Only for this request.
                    $this->cdn_files[ $blog_id ][ $link['key'] ] = false;
                }
            }
        }
    }

    /**
     * Get an attachment's files, from the meta cache.
     *
     * @param int $attachment_id Attachment ID.
     * @return array Paths in uploads as keys.
     */
    private function get_attachment_files( $attachment_id ) {
        $main = get_post_meta( $attachment_id, '_wp_attached_file', true );

        if ( ! is_string( $main ) || '' === $main ) {
            return array();
        }

        $dir      = dirname( $main );
        $dir      = '.' === $dir ? '' : $dir . '/';
        $metadata = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
        $names    = array();

        if ( is_array( $metadata ) ) {
            if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
                $names = array_column( $metadata['sizes'], 'file' );
            }
            foreach ( array_merge( array( 'original_image' ), BNOG_Media_Handler::COMPANION_KEYS ) as $key ) {
                if ( ! empty( $metadata[ $key ] ) && is_string( $metadata[ $key ] ) ) {
                    $names[] = $metadata[ $key ];
                }
            }
        }

        $files = array( $main => true );
        foreach ( $names as $name ) {
            if ( is_string( $name ) && '' !== $name ) {
                $files[ $dir . $name ] = true;
            }
        }

        return $files;
    }

    /**
     * Note a new record of an uploaded file, without forgetting other lookups.
     *
     * @param int    $meta_id    Meta ID.
     * @param int    $object_id  Post ID.
     * @param string $meta_key   Meta key.
     * @param mixed  $meta_value Meta value.
     */
    public function note_added_record( $meta_id, $object_id, $meta_key, $meta_value ) {
        if ( ! is_string( $meta_key ) || 0 !== strpos( $meta_key, '_bnog_cdn_url' ) || ! is_string( $meta_value ) ) {
            return;
        }

        $blog_id = get_current_blog_id();

        foreach ( array_keys( $this->get_paths_of_cdn_urls( array( $meta_value ) ) ) as $key ) {
            $this->cdn_files[ $blog_id ][ $key ] = true;
            wp_cache_set( $this->get_cdn_files_cache_key( $key ), 'yes', self::CDN_FILES_CACHE_GROUP, DAY_IN_SECONDS );
        }
    }

    /**
     * Forget which files are recorded as uploaded, when a record changes.
     *
     * @param int|int[] $meta_ids  Meta ID(s).
     * @param int       $object_id Post ID.
     * @param string    $meta_key  Meta key.
     */
    public function maybe_clear_cdn_files_cache( $meta_ids, $object_id, $meta_key ) {
        if ( ! is_string( $meta_key ) ) {
            return;
        }

        if ( 0 === strpos( $meta_key, '_bnog_cdn_url' ) || '_wp_attached_file' === $meta_key ) {
            $this->clear_cdn_files_cache();
        }
    }

    /**
     * Forget which files are recorded as uploaded, when an attachment is deleted.
     *
     * @param int     $post_id Post ID.
     * @param WP_Post $post    Post.
     */
    public function maybe_clear_cdn_files_cache_for_post( $post_id, $post ) {
        if ( $post instanceof WP_Post && 'attachment' === $post->post_type ) {
            $this->clear_cdn_files_cache();
        }
    }

    /**
     * Forget which files are recorded as uploaded.
     */
    public function clear_cdn_files_cache() {
        $this->cdn_files = array();
        wp_cache_set( 'last_changed', microtime(), self::CDN_FILES_CACHE_GROUP );
    }

    /**
     * Convert a CDN URL back to local URL.
     *
     * @param string $cdn_url CDN URL.
     * @return string Local URL or original if not convertible.
     */
    public function cdn_url_to_local( $cdn_url ) {
        $cdn_base_url = $this->get_effective_cdn_url();

        if ( empty( $cdn_base_url ) ) {
            return $cdn_url;
        }

        // Check if this is a CDN URL (check both custom and default).
        // Use strict prefix check (0 === strpos) to avoid matching URLs where
        // the base appears later in the string (e.g., query/fragment).
        $relative          = null;
        $cdn_base_prefixed = trailingslashit( $cdn_base_url );

        if ( 0 === strpos( $cdn_url, $cdn_base_prefixed ) ) {
            $relative = substr( $cdn_url, strlen( $cdn_base_prefixed ) );
        } else {
            // Also check against the original CDN URL if custom domain is set.
            $config = bunny_net_offload_gelform()->get_config();
            if ( ! empty( $config['cdn_url'] ) ) {
                $original_cdn_prefixed = trailingslashit( $config['cdn_url'] );
                if ( 0 === strpos( $cdn_url, $original_cdn_prefixed ) ) {
                    $relative = substr( $cdn_url, strlen( $original_cdn_prefixed ) );
                }
            }
        }

        if ( null === $relative ) {
            return $cdn_url;
        }

        // Check if it's an upload path.
        if ( strpos( $relative, 'wp-content/uploads' ) === 0 ) {
            $upload_dir    = wp_upload_dir();
            $upload_path   = str_replace( 'wp-content/uploads', '', $relative );
            return $upload_dir['baseurl'] . $upload_path;
        }

        // Return site URL version.
        return site_url( '/' . $relative );
    }

    /**
     * Get the local URL of a size that failed to upload and is waiting for the next sync.
     *
     * @param string $url Local or CDN URL.
     * @return string|false Local URL, or false if the file isn't one of those.
     */
    private function get_failed_file_url( $url ) {
        $failed_files = $this->get_failed_files();

        if ( ! $failed_files ) {
            return false;
        }

        $url        = $this->cdn_url_to_local( $url );
        $upload_dir = wp_upload_dir();
        $base_url   = preg_replace( '/^https?:/', '', $upload_dir['baseurl'] ) . '/';
        $position   = strpos( $url, $base_url );

        if ( false === $position ) {
            return false;
        }

        $file = rawurldecode( substr( $url, $position + strlen( $base_url ) ) );

        // Without a local copy, the CDN is the only place that may have the file.
        if ( ! isset( $failed_files[ $file ] ) || ! file_exists( $upload_dir['basedir'] . '/' . $file ) ) {
            return false;
        }

        // The uploads URL can be http:// on an https site.
        return is_ssl() ? set_url_scheme( $url, 'https' ) : $url;
    }

    /**
     * Forget the list of sizes that failed to upload, after it changed.
     */
    public function clear_failed_files_cache() {
        $this->failed_files = array();
    }

    /**
     * Get the sizes that failed to upload.
     *
     * Content has only URLs, not attachment IDs, so this is one list. It is normally empty.
     *
     * @return array Paths in the uploads folder as keys.
     */
    private function get_failed_files() {
        global $wpdb;

        $blog_id = get_current_blog_id();

        if ( ! isset( $this->failed_files[ $blog_id ] ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $files = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT %d", BNOG_Media_Handler::FAILED_FILE_META, self::MAX_FAILED_FILES ) );

            $this->failed_files[ $blog_id ] = array_fill_keys( $files, true );
        }

        return $this->failed_files[ $blog_id ];
    }

    /**
     * Replace CDN URLs in content by local ones if the file failed to upload.
     *
     * Posts can contain CDN URLs, which PNG-to-JPEG conversion also renames. Covers every
     * file type: a GIF's video is uploaded even if only images are synced.
     *
     * @param string $content Content.
     * @return string Modified content.
     */
    private function replace_cdn_urls_of_failed_files( $content ) {
        if ( ! $this->get_failed_files() ) {
            return $content;
        }

        $cdn_urls = array( $this->get_effective_cdn_url(), bunny_net_offload_gelform()->get_config( 'cdn_url' ) );

        foreach ( array_unique( array_filter( $cdn_urls ) ) as $cdn_url ) {
            $cdn_url = untrailingslashit( $cdn_url );
            $pattern = '/(?:https?:)?' . preg_quote( preg_replace( '/^https?:/', '', $cdn_url ), '/' ) . '(\/[^\s"\'<>()?#&,\\\\]+)/i';

            $content = preg_replace_callback(
                $pattern,
                function ( $matches ) use ( $cdn_url ) {
                    $failed_file_url = $this->get_failed_file_url( $cdn_url . $matches[1] );
                    return $failed_file_url ? $failed_file_url : $matches[0];
                },
                $content
            );
        }

        return $content;
    }

    /**
     * Filter srcset string attribute.
     *
     * @param string $srcset        Srcset string.
     * @param int    $attachment_id Attachment ID.
     * @return string Modified srcset string.
     */
    private function filter_srcset_string( $srcset, $attachment_id ) {
        if ( empty( $srcset ) ) {
            return $srcset;
        }

        $sources = explode( ', ', $srcset );

        foreach ( $sources as $index => $source ) {
            $parts = preg_split( '/\s+/', trim( $source ) );

            if ( ! empty( $parts[0] ) ) {
                $parts[0]          = $this->local_url_to_cdn( $parts[0], $attachment_id );
                $sources[ $index ] = implode( ' ', $parts );
            }
        }

        return implode( ', ', $sources );
    }

    /**
     * Find size key by matching dimensions in URL.
     *
     * @param array  $image_meta Image metadata.
     * @param string $url        Image URL.
     * @return string|false Size key or false if not found.
     */
    private function find_size_key_by_dimensions( $image_meta, $url ) {
        if ( empty( $image_meta['sizes'] ) ) {
            return false;
        }

        foreach ( $image_meta['sizes'] as $size_key => $size_data ) {
            if ( strpos( $url, $size_data['file'] ) !== false ) {
                return $size_key;
            }
        }

        return false;
    }

    /**
     * Construct size-specific URL from main URL.
     *
     * @param string       $cdn_url       Main CDN URL.
     * @param int          $attachment_id Attachment ID.
     * @param string|array $size          Requested size.
     * @return string Size-specific URL.
     */
    private function construct_size_url( $cdn_url, $attachment_id, $size ) {
        // Get metadata.
        $metadata = wp_get_attachment_metadata( $attachment_id );

        if ( empty( $metadata['sizes'] ) ) {
            return $cdn_url;
        }

        // Get size name.
        $size_name = is_array( $size ) ? '' : $size;

        if ( empty( $size_name ) && is_array( $size ) ) {
            // Find size that matches dimensions.
            foreach ( $metadata['sizes'] as $key => $data ) {
                if ( $data['width'] == $size[0] && $data['height'] == $size[1] ) {
                    $size_name = $key;
                    break;
                }
            }
        }

        if ( empty( $size_name ) || empty( $metadata['sizes'][ $size_name ] ) ) {
            return $cdn_url;
        }

        // Get the size file.
        $size_file = $metadata['sizes'][ $size_name ]['file'];

        // Replace filename in CDN URL.
        $main_file = basename( $cdn_url );
        return str_replace( $main_file, $size_file, $cdn_url );
    }

    /**
     * Check if CDN is available (with caching).
     *
     * @return bool
     */
    private function is_cdn_available() {
        // Cache check for 5 minutes.
        $cache_key = 'bnog_cdn_available';

        if ( isset( $this->availability_cache[ $cache_key ] ) ) {
            return $this->availability_cache[ $cache_key ];
        }

        $cached = get_transient( $cache_key );

        if ( false !== $cached ) {
            $this->availability_cache[ $cache_key ] = (bool) $cached;
            return (bool) $cached;
        }

        // Do a quick HEAD request to check CDN availability.
        $cdn_url = $this->get_effective_cdn_url();

        if ( empty( $cdn_url ) ) {
            $this->availability_cache[ $cache_key ] = false;
            return false;
        }

        $response = wp_remote_head(
            $cdn_url,
            array(
                'timeout'   => 5,
                'sslverify' => true,
            )
        );

        $available = ! is_wp_error( $response );

        // Cache for 5 minutes.
        set_transient( $cache_key, $available ? 1 : 0, 5 * MINUTE_IN_SECONDS );
        $this->availability_cache[ $cache_key ] = $available;

        return $available;
    }

    /**
     * Clear CDN availability cache.
     */
    public function clear_availability_cache() {
        delete_transient( 'bnog_cdn_available' );
        $this->availability_cache = array();
        $this->effective_cdn_url  = null;
        $this->cdn_files          = array();
    }

    /**
     * Get the effective CDN URL (custom domain or default).
     *
     * If a custom CDN domain is configured, it will be used instead of
     * the default Bunny.net CDN URL.
     *
     * @return string The CDN base URL (with https://).
     */
    public function get_effective_cdn_url() {
        if ( null !== $this->effective_cdn_url ) {
            return $this->effective_cdn_url;
        }

        $config = bunny_net_offload_gelform()->get_config();

        // Check for custom domain first.
        if ( ! empty( $config['custom_cdn_domain'] ) ) {
            $this->effective_cdn_url = 'https://' . $config['custom_cdn_domain'];
            return $this->effective_cdn_url;
        }

        // Fall back to default CDN URL.
        $this->effective_cdn_url = ! empty( $config['cdn_url'] ) ? $config['cdn_url'] : '';
        return $this->effective_cdn_url;
    }

    /**
     * Rewrite a stored CDN URL to use the effective CDN base.
     *
     * When a custom domain is configured, stored meta URLs (which use the
     * default Bunny hostname) are rewritten to use the custom domain.
     *
     * @param string $stored_cdn_url The stored CDN URL (may use default Bunny hostname).
     * @return string The URL rewritten with the effective CDN base.
     */
    private function rewrite_cdn_url_with_effective_base( $stored_cdn_url ) {
        $config = bunny_net_offload_gelform()->get_config();

        // If no custom domain is set, return the URL as-is.
        if ( empty( $config['custom_cdn_domain'] ) ) {
            return $stored_cdn_url;
        }

        // Get the original CDN URL (default Bunny hostname).
        $original_cdn_url = ! empty( $config['cdn_url'] ) ? $config['cdn_url'] : '';

        if ( empty( $original_cdn_url ) ) {
            return $stored_cdn_url;
        }

        // Check if the stored URL uses the original CDN base.
        $original_cdn_prefixed = trailingslashit( $original_cdn_url );

        if ( 0 === strpos( $stored_cdn_url, $original_cdn_prefixed ) ) {
            // Extract the relative path and rewrite with custom domain.
            $relative_path     = substr( $stored_cdn_url, strlen( $original_cdn_prefixed ) );
            $effective_cdn_url = $this->get_effective_cdn_url();
            return trailingslashit( $effective_cdn_url ) . $relative_path;
        }

        // URL doesn't match original CDN base, return as-is.
        return $stored_cdn_url;
    }

    /**
     * Filter wp_prepare_attachment_for_js data.
     *
     * This is critical for Beaver Builder which uses FLBuilderPhoto::get_attachment_data()
     * that internally calls wp_prepare_attachment_for_js().
     *
     * @param array       $response   Array of prepared attachment data.
     * @param WP_Post     $attachment Attachment object.
     * @param array|false $meta       Array of attachment meta data, or false if none.
     * @return array Modified response.
     */
    public function filter_attachment_for_js( $response, $attachment, $meta ) {
        if ( ! $this->is_cdn_available() ) {
            return $response;
        }

        $attachment_id = $attachment->ID;

        // Filter the main URL.
        $cdn_url = get_post_meta( $attachment_id, '_bnog_cdn_url', true );
        if ( ! empty( $cdn_url ) ) {
            $cdn_url = $this->rewrite_cdn_url_with_effective_base( $cdn_url );
            $response['url'] = $cdn_url;

            // Also update the link if it points to the attachment file.
            if ( ! empty( $response['link'] ) && strpos( $response['link'], 'wp-content/uploads' ) !== false ) {
                $response['link'] = $cdn_url;
            }
        }

        // Filter all size URLs.
        if ( ! empty( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
            foreach ( $response['sizes'] as $size_name => &$size_data ) {
                // Try to get size-specific CDN URL.
                $size_cdn_url    = get_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, true );
                $failed_file_url = $this->get_failed_file_url( $size_data['url'] );

                if ( $failed_file_url ) {
                    $size_data['url'] = $failed_file_url;
                } elseif ( ! empty( $size_cdn_url ) ) {
                    $size_data['url'] = $this->rewrite_cdn_url_with_effective_base( $size_cdn_url );
                } elseif ( ! empty( $cdn_url ) ) {
                    // Construct size URL from main CDN URL.
                    $size_data['url'] = $this->local_url_to_cdn( $size_data['url'], $attachment_id );
                }
            }
        }

        return $response;
    }

    /**
     * Filter attachment metadata.
     *
     * @param array $data          Attachment metadata.
     * @param int   $attachment_id Attachment ID.
     * @return array Modified metadata.
     */
    public function filter_attachment_metadata( $data, $attachment_id ) {
        if ( ! is_array( $data ) || ! $this->is_cdn_available() ) {
            return $data;
        }

        // Check if being used in a content filter context where we need encoded filenames.
        global $wp_current_filter;
        if ( is_array( $wp_current_filter ) && in_array( 'the_content', $wp_current_filter, true ) ) {
            // Encode filenames for URL matching (like WP Offload Media does).
            // Preserve directory path while encoding only the filename portion.
            if ( ! empty( $data['file'] ) ) {
                $dir      = dirname( $data['file'] );
                $filename = basename( $data['file'] );
                // Only encode if there are special characters that need encoding.
                if ( $dir && '.' !== $dir ) {
                    $data['file'] = $dir . '/' . rawurlencode( $filename );
                } else {
                    $data['file'] = rawurlencode( $filename );
                }
            }

            if ( ! empty( $data['sizes'] ) && is_array( $data['sizes'] ) ) {
                foreach ( $data['sizes'] as $size_name => &$size_data ) {
                    if ( ! empty( $size_data['file'] ) ) {
                        $size_data['file'] = rawurlencode( $size_data['file'] );
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Filter Beaver Builder photo data.
     *
     * @param object $data     Photo data object.
     * @param object $settings Module settings.
     * @param string $node     Module node ID.
     * @return object Modified photo data.
     */
    public function filter_bb_photo_data( $data, $settings, $node ) {
        if ( ! is_object( $data ) || ! $this->is_cdn_available() ) {
            return $data;
        }

        // Get attachment ID from data.
        $attachment_id = isset( $data->id ) ? $data->id : 0;

        if ( ! $attachment_id ) {
            return $data;
        }

        // Filter main URL.
        $cdn_url = get_post_meta( $attachment_id, '_bnog_cdn_url', true );
        if ( ! empty( $cdn_url ) ) {
            $cdn_url = $this->rewrite_cdn_url_with_effective_base( $cdn_url );
            $data->url = $cdn_url;

            if ( isset( $data->link ) && strpos( $data->link, 'wp-content/uploads' ) !== false ) {
                $data->link = $cdn_url;
            }
        }

        // Filter sizes.
        if ( isset( $data->sizes ) && is_object( $data->sizes ) ) {
            foreach ( $data->sizes as $size_name => $size_obj ) {
                if ( ! is_object( $size_obj ) || ! isset( $size_obj->url ) ) {
                    continue;
                }

                // Try size-specific CDN URL.
                $size_cdn_url    = get_post_meta( $attachment_id, '_bnog_cdn_url_' . $size_name, true );
                $failed_file_url = $this->get_failed_file_url( $size_obj->url );

                if ( $failed_file_url ) {
                    $size_obj->url = $failed_file_url;
                } elseif ( ! empty( $size_cdn_url ) ) {
                    $size_obj->url = $this->rewrite_cdn_url_with_effective_base( $size_cdn_url );
                } elseif ( ! empty( $cdn_url ) ) {
                    $size_obj->url = $this->local_url_to_cdn( $size_obj->url, $attachment_id );
                }
            }
        }

        return $data;
    }

    /**
     * Filter Beaver Builder photo module URL.
     *
     * This is the final URL filter for the photo module src.
     *
     * @param string $url    Photo URL.
     * @param object $module Photo module instance.
     * @return string Filtered URL.
     */
    public function filter_bb_photo_url( $url, $module ) {
        if ( empty( $url ) || ! $this->is_cdn_available() ) {
            return $url;
        }

        // Try to get the attachment ID from module settings.
        $attachment_id = 0;
        if ( isset( $module->settings->photo ) && is_numeric( $module->settings->photo ) ) {
            $attachment_id = (int) $module->settings->photo;
        } elseif ( isset( $module->data->id ) ) {
            $attachment_id = (int) $module->data->id;
        }

        // With the attachment, its own records tell whether the file was uploaded.
        return $this->local_url_to_cdn( $url, $attachment_id );
    }

    /**
     * Filter Beaver Builder cropped photo URL.
     *
     * @param string $url          Cropped photo URL.
     * @param array  $cropped_path Cropped path info.
     * @param object $module       Photo module instance.
     * @return string Filtered URL.
     */
    public function filter_bb_photo_cropped_url( $url, $cropped_path, $module ) {
        // Cropped images are stored locally in BB's cache folder.
        // We don't rewrite these as they're not on the CDN.
        return $url;
    }

    /**
     * Filter widget instance data.
     *
     * @param array $instance Widget instance.
     * @return array Modified instance.
     */
    public function filter_widget( $instance ) {
        if ( empty( $instance ) || ! is_array( $instance ) || ! $this->is_cdn_available() ) {
            return $instance;
        }

        foreach ( $instance as $key => $value ) {
            if ( is_string( $value ) && ! empty( $value ) ) {
                // Check if it's a URL or contains content with URLs.
                if ( $this->is_local_media_url( $value ) ) {
                    $instance[ $key ] = $this->local_url_to_cdn( $value );
                } elseif ( strpos( $value, 'wp-content/uploads' ) !== false ) {
                    // Might be content with embedded URLs.
                    $instance[ $key ] = $this->filter_content( $value );
                }
            }
        }

        return $instance;
    }

    /**
     * Filter a single URL value.
     *
     * @param string $url URL to filter.
     * @return string Filtered URL.
     */
    public function filter_single_url( $url ) {
        if ( empty( $url ) || ! $this->is_cdn_available() ) {
            return $url;
        }

        return $this->local_url_to_cdn( $url );
    }

    /**
     * Check if a URL is a local media URL.
     *
     * @param string $url URL to check.
     * @return bool True if local media URL.
     */
    private function is_local_media_url( $url ) {
        if ( empty( $url ) || ! is_string( $url ) ) {
            return false;
        }

        // Check if it looks like a URL.
        if ( strpos( $url, 'http' ) !== 0 && strpos( $url, '//' ) !== 0 ) {
            return false;
        }

        // Check if it's a local upload URL.
        $upload_dir = wp_upload_dir();
        $base_url   = $upload_dir['baseurl'];

        return strpos( $url, $base_url ) !== false || strpos( $url, 'wp-content/uploads' ) !== false;
    }
}

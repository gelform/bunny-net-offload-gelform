=== Bunny.net Offload by Gelform ===
Contributors: gelform
Tags: cdn, bunny, image optimization, performance, offload
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.28
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Dead-simple image optimization and CDN offloading using Bunny.net with one-click OAuth authorization.

== Description ==

Bunny.net Offload by Gelform provides effortless image optimization and CDN delivery using Bunny.net. No API keys to copy-paste, no complex configuration - just connect and go.

= Features =

* **One-Click Connect**: OAuth-style authorization - just click "Connect to Bunny.net" and authorize
* **Automatic Setup**: Creates storage zone and pull zone automatically with geographic replication
* **Image Optimization**: Resizes and compresses images on upload
* **Global CDN**: Serve images from Bunny.net's global edge network
* **URL Rewriting**: Automatically rewrites image URLs to use CDN
* **Background Sync**: Sync existing media library in the background
* **Responsive Images**: Full srcset support for responsive images
* **Custom CDN Domain**: Use your own domain for CDN URLs
* **All File Types**: Optionally sync PDFs, documents, videos, and other files
* **Page Builder Compatible**: Works with Beaver Builder and other page builders

= How It Works =

1. Click "Connect to Bunny.net" and authorize the plugin
2. Choose your storage region and image settings
3. Click "Set Up CDN" - that's it!

All new images are automatically optimized and uploaded to your CDN. Existing images can be synced with one click.

= Requirements =

* WordPress 5.8 or higher
* PHP 7.4 or higher
* A Bunny.net account (free tier available)

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/bunny-net-offload-gelform/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to Settings > Bunny.net Offload
4. Click "Connect to Bunny.net" and follow the authorization flow
5. Configure your settings and click "Set Up CDN"

== Frequently Asked Questions ==

= Do I need a Bunny.net account? =

Yes, you need a Bunny.net account. They offer a free trial and very affordable pricing for storage and bandwidth.

= Will this work with my existing images? =

Yes! After setup, you can click "Start Sync of Existing Files" to upload all your existing images to the CDN. This happens in the background.

= What happens to my images if I deactivate the plugin? =

Your images remain on the CDN and your local server (if you chose to keep local files). URLs will fall back to local files when the plugin is deactivated.

= Does this work with page builders? =

Yes, the plugin uses WordPress's standard image filters, so it works with any theme or page builder that uses standard WordPress image functions.

= Can I use a custom domain for the CDN? =

Yes! You can configure a custom CDN domain in the Advanced settings tab. First set up the custom hostname in your Bunny.net dashboard, then enter the domain in the plugin settings.

== Screenshots ==

1. Connect screen - one click to authorize
2. Setup screen - choose region and image settings
3. Dashboard - manage your CDN settings

== Changelog ==

= 1.0.28 =
* New Check Files button on the Status tab: finds files that earlier versions left off the CDN, queues the ones still on the server for the next sync (Start Sync of Existing Files) and serves them from the site until then, repairs records and links left by an interrupted PNG-to-JPEG conversion, and lists what it can't repair
* Edited, regenerated or replaced images are uploaded again automatically
* Pages only link to files that are on the CDN; files not uploaded yet are served from the site
* Purges also clear the custom CDN domain
* Resized JPEGs keep their metadata and colour profile with GD too. The photo's location is removed from resized JPEGs (the `bnog_keep_location_metadata` filter keeps it)
* Old files replaced by a PNG-to-JPEG conversion or a format mapping are removed from the CDN after 30 days
* With local copies off, a thumbnail that failed and was then uploaded keeps its local copy for 30 days, so pages cached in the meantime still work
* Files whose name is stored in another Unicode form (for example from a Mac) are synced instead of skipped
* New uploads no longer take the name of an offloaded PDF preview or GIF poster
* PNG-to-JPEG conversion also updates references in plain-text options and term meta, and keeps the PNG for widgets and theme settings

= 1.0.27 =
* A PNG converted to JPEG is deleted only after every reference is updated, and an interrupted conversion is finished on the next sync
* PNGs still used by page builder data, another attachment or a failed update are kept and uploaded
* Leftover temporary files are cleaned up; images 1px over the size limit are no longer resized

= 1.0.26 =
* A thumbnail that fails to upload is retried on the next sync, and visitors get the local copy until then
* Resized images are saved to a temporary file and checked before they replace the original

= 1.0.25 =
* Fix `http://` media links on https sites being turned into broken URLs

= 1.0.24 =
* The sync queue job is restored automatically when it goes missing
* Killed or overlapping sync runs no longer repeat or lose work
* With local copies off, new uploads (including browser-processed uploads in WordPress 7.1+, PDF previews and GIF videos) are offloaded once WordPress has finished with them
* Files shared by translations (WPML, Polylang) are kept on the CDN when one translation is deleted
* Fix the custom CDN domain being emptied on every save

= 1.0.23 =
* Fix deleting an attachment with an unnamed image size deleting a whole folder on the CDN
* Local files are deleted only after every file is uploaded; failed uploads are retried up to 3 times, and the Status tab shows why a sync paused and which files were given up
* New uploads no longer take the name of a file that exists only on the CDN
* PNG-to-JPEG conversion updates only references to the converted file
* JPEG and WebP images are compressed when that saves enough space, keeping metadata and colour profile; resized photos are turned upright
* Regenerated thumbnails purge the CDN cache

= 1.0.22 =
* Deleting an attachment purges its files from the CDN cache, so a re-upload with the same name shows the new file
* Fix purge requests being rejected by Bunny.net

= 1.0.21 =
* The Refresh button keeps the active tab

= 1.0.20 =
* Syncs run several batches per cron run, within the server's time limit

= 1.0.19 =
* Fix uploads being rejected on hosts where `realpath()` fails (`open_basedir`, symlinks)

= 1.0.18 =
* PNG-to-JPEG conversion for non-transparent PNGs to reduce file size
* Efficient PNG transparency detection via chunk-stream scanning
* Settings postback — settings persist after save without page refresh quirks
* Bulk processing improvements — better stop button UX, safer queue processing
* Fix serialized meta corruption — safe PHP-based updates instead of SQL REPLACE on postmeta
* Update attachment metadata `file` field during PNG-to-JPEG conversion for correct srcset
* Gate informational logs behind WP_DEBUG to prevent log flooding in production

= 1.0.17 =
* Simplify file type validation — trust WordPress mime type detection
* Fix SVG files not syncing to CDN

= 1.0.16 =
* Fix perpetual "1 waiting to sync" for missing/deleted files
* Skip missing files during sync instead of retrying indefinitely

= 1.0.15 =
* Persist tab selection in URL for better navigation UX

= 1.0.14 =
* Fix auto_updates setting not being saved

= 1.0.13 =
* Add auto-updates toggle in plugin settings

= 1.0.12 =
* Fix auto-update UI by populating no_update transient

= 1.0.11 =
* Add auto-update support for GitHub-hosted plugin

= 1.0.10 =
* Add GitHub Actions workflow for properly named release zips

= 1.0.9 =
* GitHub-based automatic plugin updates with version checking

= 1.0.8 =
* Use CSS classes instead of inline styles for bulk processing UI
* Fix Bulk Image Processing to show running state and update status text

= 1.0.7 =
* Move Save Settings above Cache section, add Resize and Compress button
* Add delete local files feature and customizable storage name

= 1.0.6 =
* Defense-in-depth security improvements from code review
* Improved sync UX, fix local file deletion, better AJAX error handling
* Tabbed interface, compression settings, sync-in-progress detection

= 1.0.5 =
* Storage zone names now include site domain prefix for easier identification (e.g., wp-bass-abc123)
* Add refresh button to sync progress screen

= 1.0.4 =
* UI improvements for admin settings page
* Move Purge CDN Cache to Advanced tab
* Deep link to storage zone file manager in Bunny.net dashboard
* Change storage zone naming prefix for clearer identification

= 1.0.3 =
* UI improvements and code review fixes

= 1.0.2 =
* Beaver Builder compatibility - proper URL rewriting for BB photo modules
* Exclude BB cache/cropped images from CDN rewriting (served locally like WP Offload Media)
* Add comprehensive content filtering with img tag parsing

= 1.0.1 =
* Custom CDN domain support - use your own domain for CDN URLs
* Support for syncing non-image files (PDFs, documents, videos)
* Improved URL rewriting with scheme-agnostic matching
* Security improvements and code review fixes

= 1.0.0 =
* Initial release
* OAuth-style authorization with Bunny.net
* Automatic storage zone and pull zone creation with geographic replication
* Image optimization on upload
* URL rewriting for CDN delivery
* Background sync for existing media
* Admin dashboard for settings management

== Upgrade Notice ==

= 1.0.28 =
Run Check Files on the Status tab once after updating to find files that earlier versions left off the CDN, then click Start Sync of Existing Files if it lists files to upload.

= 1.0.18 =
PNG-to-JPEG conversion, safer meta updates, and production logging improvements.

= 1.0.17 =
Simplified file validation and SVG sync fix.

= 1.0.9 =
Adds automatic plugin updates from GitHub releases.

= 1.0.7 =
New delete local files feature and UI improvements.

= 1.0.6 =
Security improvements and tabbed admin interface.

= 1.0.4 =
UI improvements and better Bunny.net dashboard integration.

= 1.0.2 =
Adds Beaver Builder compatibility for image modules.

= 1.0.1 =
Adds custom CDN domain support and non-image file syncing.

= 1.0.0 =
Initial release of Bunny.net Offload by Gelform.

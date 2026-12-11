# Testing Guide — Bunny.net Offload by Gelform

## Test Infrastructure

### PHPUnit Tests

Located in `tests/`. The WordPress test library and WordPress core come from Composer
(`wp-phpunit/wp-phpunit`, `roots/wordpress-no-content`), so there is no install script.
They run in CI on every PR (`.github/workflows/tests.yml`, PHP 7.4 and 8.3).

#### Setup (once)

```bash
# From the plugin root
composer install

# Start this plugin's own MySQL 8.4 (native, from ~/opt/mysql-8.4; no LocalWP)
bin/mysql.sh start      # socket /tmp/mysql-bnog.sock, 127.0.0.1:3322, root/root, db wordpress_test
```

`bin/mysql.sh` expects Oracle's MySQL 8.4 macOS archive (ARM, "Compressed TAR Archive" from
dev.mysql.com/downloads/mysql) unpacked into `~/opt`, with a symlink:
`ln -s ~/opt/mysql-8.4.x-macos15-arm64 ~/opt/mysql-8.4`. One unpacked copy is shared by every
project; each runs its own instance and data folder. Any other MySQL works too: set
`WP_TESTS_DB_HOST`, `WP_TESTS_DB_USER`, `WP_TESTS_DB_PASSWORD` and `WP_TESTS_DB_NAME`.

`bin/mysql.sh` doesn't survive a reboot: run `start` again. `stop` and `status` also work.
The suite **drops and recreates every table** in `wordpress_test`; never point
`tests/wp-tests-config.php` (or the `WP_TESTS_DB_*` env vars) at a real site's database.

#### Running

```bash
composer test                                        # everything
vendor/bin/phpunit --filter BNOG_Test_CDN_Purge      # one class
vendor/bin/phpunit --filter test_purge_url_async_flag  # one method
```

#### Writing tests

Extend `BNOG_Unit_Test_Case` (`tests/includes/class-bnog-unit-test-case.php`), not
`WP_UnitTestCase`. It:

- answers every outgoing HTTP request with a fake response, so nothing reaches Bunny,
  and records it in `$this->http_requests` (`requested_urls( 'DELETE' )` filters them)
- lets a test set `$this->http_response_code` to a status code, a `WP_Error` (connection
  failure), or a callable that picks per URL
- provides `configure_plugin()` (fake storage zone, pull zone and API key) and
  `invoke_private()` for private methods

#### Test Classes

| File | Class | What It Tests |
|---|---|---|
| `tests/test-bunny-api.php` | `BNOG_Test_Bunny_API` | `purge_url()` request format, purging the custom CDN domain too, API error handling, missing API key |
| `tests/test-cdn-links.php` | `BNOG_Test_CDN_Links` | Links go to the CDN only for files with no local copy or recorded as uploaded; query counts and the `bnog_cdn_files` cache |
| `tests/test-cdn-folder-safety.php` | `BNOG_Test_CDN_Folder_Safety` | No DELETE can ever target a folder on the CDN |
| `tests/test-cdn-purge.php` | `BNOG_Test_CDN_Purge` | Delete and re-sync purge the edge cache (v1.0.22 regression) |
| `tests/test-conversion-references.php` | `BNOG_Test_Conversion_References` | PNG-to-JPEG updates references to exactly the converted file, in every stored encoding |
| `tests/test-custom-cdn-domain.php` | `BNOG_Test_Custom_CDN_Domain` | The settings form saves the custom CDN domain, and URLs use it |
| `tests/test-filename-collision.php` | `BNOG_Test_Filename_Collision` | New uploads avoid filenames that exist only on the CDN, including PDF previews and GIF posters named after their main file; format-mapped resizes check every file's name |
| `tests/test-files-changed.php` | `BNOG_Test_Files_Changed` | Edited, regenerated or replaced files unsync the attachment and go through the queue; changes during a sync; kept files and their expiry |
| `tests/test-http-isolation.php` | `BNOG_Test_HTTP_Isolation` | Tests can never send a request to a real host |
| `tests/test-delete-png-last.php` | `BNOG_Test_Delete_PNG_Last` | A converted PNG is deleted only after references are updated; interrupted conversions finish on the next sync; PNGs still in use are kept (also for options and term meta, and after the owner was edited); old CDN copies deleted after the grace period, with every check repeated |
| `tests/test-image-compression.php` | `BNOG_Test_Image_Compression` | Compression within the size limits, replacing images only with complete files, metadata and colour profiles, EXIF rotation (some cases need the Imagick extension; CI has it) |
| `tests/test-image-followups.php` | `BNOG_Test_Image_Followups` | Images 1px over the limit, removal of old `bnog_*` temporary files, MIME type of images mapped to another format |
| `tests/test-image-processor.php` | `BNOG_Test_Image_Processor` | PNG transparency detection, image processing errors, MIME type detection |
| `tests/test-local-file-safety.php` | `BNOG_Test_Local_File_Safety` | No local file is deleted unless everything uploaded; retries, pausing and stopping the queue |
| `tests/test-media-handler.php` | `BNOG_Test_Media_Handler` | Queue management, content reference updates, time budget |
| `tests/test-nfd-filenames.php` | `BNOG_Test_NFD_Filenames` | Files whose name on disk is in another Unicode form get the stored name and are synced; never onto a name in use (some cases run only on Linux CI) |
| `tests/test-offload-only-uploads.php` | `BNOG_Test_Offload_Only_Uploads` | New uploads with local files off: browser processing, PDF, GIF video, shared files |
| `tests/test-queue-robustness.php` | `BNOG_Test_Queue_Robustness` | Killed and overlapping queue runs, Delete Local Files, notices |
| `tests/test-queue-schedule.php` | `BNOG_Test_Queue_Schedule` | The recurring queue job is restored when missing |
| `tests/test-regenerate-purge.php` | `BNOG_Test_Regenerate_Purge` | Regenerating thumbnails purges the edge cache |
| `tests/test-repair.php` | `BNOG_Test_Repair` | Check Files finds files missing on the CDN, re-queues or reports them, repairs PNG records, links and MIME types, pauses and recovers |
| `tests/test-resize-metadata.php` | `BNOG_Test_Resize_Metadata` | Resized JPEGs keep metadata and colour profile, lose their location unless filtered, are tagged upright; gain maps; write failures leave the original (some cases need Imagick) |
| `tests/test-resize-missing-local.php` | `BNOG_Test_Resize_Missing_Local` | "Resize and Compress Files" skips images with no local file |
| `tests/test-resize-resync.php` | `BNOG_Test_Resize_Resync` | "Resize and Compress Files" end to end (button, queue, resize, upload, purge) against an in-memory storage zone and edge cache |
| `tests/test-retry-failed-sizes.php` | `BNOG_Test_Retry_Failed_Sizes` | Sizes that fail to upload are retried, and visitors get the local copy until then |
| `tests/test-shared-sizes.php` | `BNOG_Test_Shared_Sizes` | Image sizes sharing one file all follow a PNG-to-JPEG conversion; the cleanup deletes each old PNG once |
| `tests/test-url-rewriter.php` | `BNOG_Test_URL_Rewriter` | CDN URL rewriting, custom domain, CDN-unavailable fallback, Beaver Builder exclusions |

`test-local-file-safety.php` and `test-offload-only-uploads.php` now expect a size that failed and was retried to stay on disk (kept file).

Not yet covered: `BNOG_Bunny_Auth` (OAuth flow, encryption), `BNOG_Admin` AJAX handlers (including Check Files),
`BNOG_GitHub_Updater`, and most of `BNOG_Bunny_Storage` beyond what the purge tests exercise.

### UIlicious Tests

End-to-end UI tests located in `tests/uilicious/`. These test the admin settings page in a real browser.

#### Test Files

| File | What It Tests |
|---|---|
| `tests/uilicious/connect-flow.test.js` | OAuth connect button, disconnect flow |
| `tests/uilicious/settings-page.test.js` | Settings save/load, tab navigation, form validation |
| `tests/uilicious/bulk-sync.test.js` | Bulk sync start/stop, progress display, error handling |

#### Running UIlicious Tests

1. Upload test files to UIlicious dashboard
2. Configure test variables: `SITE_URL`, `WP_USER`, `WP_PASS`
3. Run from UIlicious dashboard or CLI

## Manual Testing Checklist

### v1.0.28 Changes

Use a test site with a backup. Test both with "Keep Local Files" on and, with files you can afford to lose, off.
Put the `add_filter()` lines below in an mu-plugin (`wp-content/mu-plugins/bnog-test.php`) and remove it afterwards.

- [ ] **Check Files**
  - Delete one thumbnail from the storage zone and run Check Files → the image is listed as having files to upload, and the page still shows that size from the site; then click Start Sync of Existing Files → the size is uploaded
  - Delete a thumbnail both locally and from the zone → it is listed as a problem
  - Stop a running check → the Check Files button comes back
  - Add a `pre_http_request` filter that returns a `WP_Error` for HEAD requests (`add_filter( 'pre_http_request', function ( $pre, $args ) { return 'HEAD' === $args['method'] ? new WP_Error( 'blocked', 'Blocked' ) : $pre; }, 10, 2 );`) and run Check Files → the check pauses; remove the filter and click Continue Check → it finishes
- [ ] **Location removed from resized photos** (host with GD only): upload a Display P3 JPEG with an IPTC caption and a GPS location, larger than the size limit → colours, caption and copyright survive and the location is gone. Upload a phone photo with EXIF orientation 6 and an Ultra HDR photo → both show upright with the right colours
- [ ] **Edited images are uploaded again:** rotate a synced image in the image editor and save → it shows as waiting, and the edited file is on the CDN within about 10–11 minutes (it waits 10 minutes, `NEW_IMAGE_WAIT`, first; the Status tab then shows a short sync)
- [ ] **Regenerate while Bunny rejects uploads** → the image is unsynced and queued, and Delete Local Files skips it
- [ ] **Kept files** (Keep Local Files off)
  - Make a size fail, then succeed → its local file stays, the page shows the CDN URL, and the Status tab counts 1 kept file
  - Separate run: first add `add_filter( 'bnog_kept_file_lifetime', '__return_zero' );` (the lifetime is read when the row is created), then make a size fail and succeed, then `wp cron event run bnog_expire_kept_files` → the local file is deleted
- [ ] **Grace period for old CDN copies** (Keep Local Files on)
  - Upload and sync an opaque PNG with PNG-to-JPEG off, then turn it on and click Resize and Compress Files → the local PNG is gone, the PNG stays on Bunny storage
  - Separate run: first add `add_filter( 'bnog_replaced_file_grace_period', '__return_zero' );` (the date is set when the file is replaced), then do the same, then `wp cron event run bnog_delete_replaced_files` → the PNG and its sizes are removed from storage, and pages still show the JPEG
  - The same with a JPEG-to-WebP mapping (`image_editor_output_format`) and a max width below the image's width, using Resize and Compress Files
  - Delete a converted attachment before the date → its old PNGs are removed from storage at once
- [ ] **Converted PNG references:** put a converted PNG's URL in a Custom HTML widget and as a header image → both keep working, and the PNG stays on disk and on the CDN. In a plain-string option or term meta → it gets the JPEG URL. With WPML/Polylang, crop the original, delete it → the PNG is still served for the translation
- [ ] **Links, Keep Local Files on:** put a file in uploads by FTP (not an attachment) and link it in a post → it loads from the site. Synced images load from the CDN (or the custom domain). Remove one size's `_bnog_cdn_url_{size}` row → that size loads locally in `src` and `srcset`
- [ ] **Links, Keep Local Files off:** upload an image → while it waits to sync it loads from the site, afterwards from the CDN, and no link on the page is broken
- [ ] **Custom domain purge:** delete an image → two purge requests, one per hostname, both accepted. Nothing logs purges: check Query Monitor's HTTP panel, a `pre_http_request` logger, or Bunny's dashboard
- [ ] **PDF preview names** (Keep Local Files off, "sync all files" on): upload `report.pdf`, then a JPEG named `report-pdf.jpg` → it becomes `report-pdf-1.jpg`, and the PDF's preview still shows the PDF. With Keep Local Files on, `wp media regenerate <pdf id>` twice → the preview keeps its name
- [ ] **Unicode names** (Linux host with intl): put `café.jpg` in NFD form (`printf 'cafe\xcc\x81.jpg'`) in an uploads folder with the attachment stored as NFC, Start Sync → the file is renamed to NFC and loads from the CDN

### v1.0.27 Changes

Use a test site with a backup, and turn on PNG-to-JPEG conversion.

- [ ] **Interrupted conversion:** start Resize and Compress on a PNG that a post links to, and stop PHP partway (restart PHP-FPM) → the next sync finishes it: the post links to the JPEG and the PNG is gone
- [ ] **Beaver Builder:** convert a PNG used in a Beaver Builder layout → the layout still shows it (the PNG is kept and on the CDN)
- [ ] **Leftovers:** a `bnog_<13 hex>.jpg` file over a day old in an image's folder is removed when that folder is next processed; a newer one is left alone
- [ ] **1px over the limit:** an image 1px wider than the maximum width is compressed or converted as usual

### v1.0.26 Changes

Use a test site with a backup.

- [ ] **A thumbnail that can't be uploaded**
  - Make one thumbnail of an unsynced image unreadable (`chmod 000`) and sync → the Status tab reports the file, the image still counts as waiting, and the other sizes load from the CDN
  - Make it readable again without syncing → pages show that size from the site itself
  - Sync again → it loads from the CDN
- [ ] **Resize and Compress** a photo over the size limit → it is smaller, opens normally, keeps its name and permissions, and no `bnog_*` file is left in its folder

### v1.0.25 Changes

- [ ] **Old `http://` links on an https site**
  - Add a link to an uploaded image or PDF with `http://` instead of `https://` to a post → on the page it points to the CDN and opens

### v1.0.24 Changes

Use a test site with a backup.

- [ ] **The queue job comes back**
  - Delete the recurring `bnog_process_queue` event (`wp cron event delete bnog_process_queue`), load any page → it is scheduled again
  - Start a sync → it finishes through the server's own cron
- [ ] **Local copies off: block editor uploads** (WordPress 7.1+, files you can afford to lose)
  - Add a photo over 2560px → it shows while uploading, every size then loads from the CDN, and the original stays on the server but not on the CDN
  - Same with a portrait phone photo
  - Add an animated GIF and convert it to a video → video and poster load
- [ ] **Local copies off: PDF** with "sync all files" on → the preview loads in the Media Library
- [ ] **Shared files** (WPML or Polylang): delete one translation of an image → the other still loads
- [ ] **Delete Local Files** → removes local copies only of files that are on the CDN
- [ ] **Custom CDN domain** (set up in Bunny first): save it → it is still there after reloading, and images load from it

### v1.0.23 Changes

Use a test site with a backup. Leave "Keep local copies" on unless a step says otherwise.

- [ ] **Sync and Stop**
  - Start a sync of a few dozen files → the Status tab shows a Stop button
  - Click Stop → the sync stops and stays stopped after a minute
- [ ] **Failed uploads are retried, then reported**
  - Break the storage zone password, sync 2 or 3 files → after 3 cron runs the sync ends, and the Status tab says how many files it gave up on
  - Restore the password and sync again → the files upload
- [ ] **Resize and Compress Files**
  - Run it on a library with JPEGs inside the size limits → large ones shrink, and captions and colours are unchanged
  - Include a portrait phone photo over the limits → it is resized and still upright
- [ ] **PNG-to-JPEG changes only the converted image**
  - Use `logo.png` and `my-logo.png` in a post, convert only `logo.png` → both still display
  - With WPML or Polylang media translation: convert a translated PNG → it displays in every language
  - With Elementor, WPBakery or Beaver Builder: convert a PNG used on a page → the page still displays it and opens in the builder
- [ ] **Regenerated thumbnails are fresh**
  - Request a thumbnail's CDN URL until `cdn-cache: HIT`, change that size's dimensions or crop, regenerate → the same URL returns the new file
- [ ] **Local copies off: nothing is lost** (files you can afford to lose)
  - Upload an image over 2560px → the `-scaled` file and thumbnails are on the CDN and removed locally, the original stays.
  - Upload a different image with the same filename → it gets a new name, and both display

### v1.0.22 Changes

Check cache state with `curl -sI <cdn url> | grep -iE 'content-length|cdn-cache'`.

- [ ] **Delete + re-upload serves the new file**
  - Upload an image, sync it, request its CDN URL and one thumbnail URL until `cdn-cache: HIT`
  - Delete the attachment, upload a modified file with the same filename, let it sync
  - Main and thumbnail CDN URLs return the new `content-length` (`cdn-cache: MISS` on the first hit)
- [ ] **Wildcard purge works** (the purge sends `…/photo*`)
  - With `WP_DEBUG` on, the delete above logs no `API error` for `/purge`
- [ ] **Resize & re-sync serves the new file**
  - Sync an image, warm its CDN URL (`HIT`), run Resize & re-sync
  - CDN URL returns the re-compressed `content-length`
- [ ] **Bulk delete stays fast**
  - Bulk-delete ~20 synced images from the Media Library list view → completes without timeout
- [ ] **Purge failure doesn't block deletion**
  - With an invalid API key, deleting an attachment still removes it from the Media Library
- [ ] **`purge_url()` works directly**
  - `wp eval 'var_dump(bunny_net_offload_gelform()->api->purge_url("<cdn url>"));'` returns an array, not a `WP_Error`

### v1.0.21 Changes

- [ ] **Refresh Button Preserves Active Tab**
  - Open settings, click the **Advanced** tab → URL becomes `?tab=advanced`
  - Click the **Status** tab → URL becomes `?tab=status`
  - Click the **Refresh** button on the Sync card → page reloads with Status tab still active (regression: previously reverted to Advanced)
  - Switch tabs in either direction and click Refresh → tab is always preserved
- [ ] **Bulk Processing Refresh Anchor Still Scrolls**
  - On the Bulk Processing card, click its **Refresh** link → page reloads and scrolls to `#bnog-bulk-processing`
- [ ] **Direct URL Tab Selection (regression for v1.0.14)**
  - Load `…?tab=advanced` directly → Advanced tab opens (only `status` and `advanced` tabs exist; an unknown `?tab=` value falls back to the default Status tab via `initTabFromUrl`)

### v1.0.20 Changes

- [ ] **Auto-throttled Batch Loop**
  - Enable `WP_DEBUG` and `WP_DEBUG_LOG` first — the `process_queue fired`, `Synced attachment …`, and `Queue complete` lines are emitted via `error_log()` only when `WP_DEBUG` is true (`includes/class-media-handler.php:292`)
  - Trigger a fresh sync of >10 attachments and tail `debug.log` for `[Bunny.net Offload]` lines
  - Verify multiple `Synced attachment …` lines appear within a single `process_queue fired` invocation (multi-batch loop)
  - On completion, verify `Queue complete. Ran N batch(es) in Xs.` lands with `N >= 1`
  - When the queue is larger than one tick can handle, verify `Time budget reached: …, M remaining.` appears

### v1.0.19 Changes

- [ ] **Path Validation Tolerates `realpath()` Failure**
  - Sync existing media on a host with `open_basedir` configured (e.g. wpwiki.org) → verify queue drains without `invalid_path` errors
  - `wp option get bnog_sync_status` should show `errors:0` and `running:false` after queue completes
  - Sync on a normal host (no `open_basedir`) → verify still works (regression check)
  - With `WP_DEBUG` enabled (the `Path rejected:` log line goes through `bunny_net_offload_gelform()->log()`, which is gated on `WP_DEBUG`), feed a path outside `wp-content/` → verify `[Bunny.net Offload][ERROR] Path rejected: ...` lands in `debug.log`

### v1.0.18 Changes

- [ ] **PNG-to-JPEG Conversion**
  - Upload a PNG without transparency → verify it converts to JPEG
  - Upload a PNG with transparency → verify it stays as PNG
  - Verify srcset URLs reference the new .jpg filename
  - Verify post content references are updated from .png to .jpg

- [ ] **Settings Postback**
  - Change settings and save → verify values persist after page reload
  - Switch tabs → verify correct tab is selected after page reload

- [ ] **Bulk Processing**
  - Start bulk sync → verify progress displays
  - Click Stop → verify icon is preserved in button
  - Verify error logs only appear when WP_DEBUG is enabled

- [ ] **Serialized Meta Safety**
  - Convert a PNG referenced by a page builder (e.g., Beaver Builder)
  - Verify page builder data is not corrupted
  - Verify scalar meta values are updated correctly

### General Regression

- [ ] Connect to Bunny.net via OAuth
- [ ] Set up CDN (creates storage + pull zone)
- [ ] Upload new image → verify CDN URL assigned
- [ ] Verify responsive images (srcset) use CDN URLs
- [ ] Purge CDN cache
- [ ] Disconnect from Bunny.net
- [ ] Verify local files fallback works after disconnect

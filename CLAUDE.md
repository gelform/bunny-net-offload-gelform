# CLAUDE.md - Bunny.net Offload by Gelform

## Overview
WordPress plugin for image optimization and CDN offloading using Bunny.net with OAuth-style authorization.

## Architecture

### Key Files
- `bunny-net-offload-gelform.php` - Main plugin file, version constants
- `includes/class-admin.php` - Admin UI, settings page, AJAX handlers
- `includes/class-media-handler.php` - Sync queue, attachment processing
- `includes/class-image-processor.php` - Resize/compress, PNG-to-JPEG conversion, transparency detection
- `includes/class-bunny-storage.php` - CDN upload/download operations
- `includes/class-github-updater.php` - GitHub-based plugin updates
- `includes/class-url-rewriter.php` - Rewrites media URLs to CDN
- `includes/class-repair.php` - Check Files (`BNOG_Repair`): finds and repairs files earlier versions left off the CDN
- `assets/admin.js` - Admin JavaScript for settings UI
- `tests/` - PHPUnit tests and UIlicious E2E tests

### Settings Storage
- Plugin config stored in `bnog_config` option
- Sync queue stored in `bnog_upload_queue` option
- Sync status stored in `bnog_sync_status` option
- Check Files status stored in `bnog_repair_status` option
- Per attachment: `_bnog_files_version` (changes whenever its files change) and `_bnog_kept_file` (sizes kept locally for a while, `{file, until}`)

### Key Settings
- `sync_all_files` - When enabled, syncs all file types; when disabled, only images (`image/*`)
- `keep_local_files` - Whether to keep files locally after CDN upload. When off, local files are deleted only once the main file and every thumbnail are on the CDN; `original_image` (the full-size original of a `-scaled` image) is never uploaded or deleted. Exceptions: a size that failed and was later uploaded stays for 30 days (`_bnog_kept_file`), and an old CDN copy replaced by a conversion or format mapping stays on the CDN for its 30-day grace period. Known gaps are listed under v1.0.28
- `auto_updates` - Custom auto-update toggle (WordPress native doesn't work for GitHub plugins)

## Testing

- **Local database — overrides the global CLAUDE.md LocalWP rule (Corey, 2026-12-09):** this project does not use LocalWP. Tests use a native MySQL 8.4 instance started by `bin/mysql.sh`; don't propose Local.
- **PHPUnit tests**: `tests/test-*.php` — `composer install` once, `bin/mysql.sh start`, then `composer test`. CI runs them on every PR (PHP 7.4 + 8.3).
  - Extend `BNOG_Unit_Test_Case`: it fakes and records all HTTP, so tests never reach Bunny. Assert on `$this->http_requests` / `requested_urls()`.
  - Bug fixes should come with a regression test that fails without the fix.
- **UIlicious E2E tests**: `tests/uilicious/*.test.js` — run via UIlicious dashboard
- **Testing guide**: See `TESTING.md` for setup, manual checklists, and CI info

## Recent Changes (v1.0.12 - v1.0.28)

### v1.0.28 - Check Files, changed files, links only to files on the CDN
- **Check Files (#55):** `BNOG_Repair` (`includes/class-repair.php`, `bunny_net_offload_gelform()->repair`), a section on the Status tab. Runs in the background like Delete Local Files: status in `bnog_repair_status` (with a `last_id` cursor), cron hook `bnog_process_repair_queue`, time budget and a MySQL lock. Won't start while a sync or Delete Local Files runs, and they won't start while it runs. It never deletes files, only plugin post meta.
  - One HEAD per file (main, sizes, GIF video and poster) to the pull zone, 5 s timeout. Only a 404 counts as missing; anything else is "couldn't check" and repairs nothing. Pauses after 10 attachments in a row that couldn't be checked or were killed; Continue and Stop buttons.
  - A file here but not on the CDN: `_bnog_synced` is removed and the file is added to `_bnog_failed_file`, so it is served locally until the next sync, which purges the stem because the edge may have cached the 404.
  - A file missing here and on the CDN: reported only.
  - A record naming a PNG that a killed conversion deleted, with a valid `<stem>.jpg` (or mapped extension) beside it that no other attachment uses: the attachment is unsynced first, then switched to the JPEG (file, metadata, MIME type, dimensions), the `_bnog_cdn_url*` entries naming the PNG are dropped and references updated.
  - Links to a deleted PNG of an image uploaded as PNG (GUID) are rewritten only when every hit is in post content naming the image by ID (`wp-image-N`, `"id":N`); otherwise reported.
  - `image/jpeg` that doesn't match the file is corrected (for the main file only if it wasn't uploaded as JPEG).
  - Results list up to 200 problems, with links to the media items.
  - `update_content_references`, `get_filenames_used_elsewhere`, `get_filenames_in_metadata`, `get_fresh_option` and `get_time_budget` in `BNOG_Media_Handler` are now public for it.
- **Changed files (#46):** `files_changed()` runs on `wp_save_image_editor_file` and `big_image_size_threshold` (before files are written), and on `update_attached_file` with another path and `wp_update_attachment_metadata` naming a new file or another `filesize`. It clears `_bnog_synced`, writes a new `_bnog_files_version`, adds the ID to `bnog_upload_queue` with `_bnog_wait_until` (10 minutes after the editor and regenerate hooks, 1 minute after the others) and starts a small sync if none is running (not if one is paused, not while Check Files runs). Before that the queue is reduced to existing, unsynced attachments. The plugin's own changes during a sync are ignored (`$syncing`), and so is the metadata saved right after `process_thumbnails()` uploaded those files.
  - `mark_synced()` re-checks `_bnog_files_version` after setting the flag; a mismatch removes it again and returns `bnog_files_changed` (plus `PARTLY_UPLOADED`) before any local file is deleted. It isn't counted as a failed attempt.
  - `process_queue()` drops queued IDs that are already synced, except during Resize and Compress Files. Start Sync keeps queued unsynced IDs. A successful `process_thumbnails()` removes the ID from the queue.
- **Kept files (#47):** a size served locally while it failed keeps its local copy for 30 days after the retry uploads it (`_bnog_kept_file` rows `{file, until}`, `KEPT_FILE_META`, filter `bnog_kept_file_lifetime`), also for attachments sharing the file. Neither automatic deletion nor Delete Local Files removes it. The daily cron `bnog_expire_kept_files` (`expire_kept_files()`) removes expired rows and rows for files no longer among the sizes. With `keep_local_files` off it then deletes the file if the attachment is synced, the file isn't failing, isn't a backup size, isn't used by another attachment (synced translations aside) and is on the CDN; these are re-checked, with the files version, right before deleting. Continues from `bnog_kept_files_cursor` when out of time. The Status tab counts kept files.
- **Old files after a conversion or format mapping (#54):** `_bnog_converted_png` now also records images the site maps to another format (`image_editor_output_format`); `process()` calls `on_converted` (formerly `on_png_converted`) for any file saved under a new name, and deletes the old file itself when there is no callback. Once nothing needs the old file, its local copy is deleted and the record gets `delete_after` (30 days, filter `bnog_replaced_file_grace_period`), so links from outside the database (page caches, social previews, other tables) keep working meanwhile.
  - The daily cron `bnog_delete_replaced_files` (`DELETE_REPLACED_HOOK`, `delete_replaced_files()`) deletes due CDN copies and purges them. It holds the queue lock (retries in 5 minutes if a sync has it), waits while Check Files runs, and re-checks first: synced, no `_bnog_cdn_url*` of any attachment names the file, not used by any attachment or backup size, not a kept file, and references searched again (one cheap search per attachment, full `update_content_references()` only on a hit). A file that has to wait, or whose DELETE fails, is put off a day; a 404 counts as done; `invalid_path` keeps the file.
  - Pending old names stay reserved for new uploads (`get_attachment_filenames()`). `handle_delete()` deletes old CDN copies right away. `finish_conversions()` repairs any outdated MIME type after a kill.
- **Links only to files on the CDN (#50):** `local_url_to_cdn()` serves failed files and excluded paths locally as before; then a URL with no local file goes to the CDN, and one with a local file goes to the CDN only if it is recorded in `_bnog_cdn_url` / `_bnog_cdn_url_{size}`, synced or not. `filter_image_src()` no longer builds a CDN URL for an unrecorded size.
  - With the attachment known (srcset, `wp-image-N`, image attributes, Beaver Builder), its meta cache decides, with no query; `filter_img_tags()` loads all its images' meta in one `update_meta_cache()`. Links to files of the block's images are decided from those attachments too.
  - Other links: one query per content block, by `_wp_attached_file IN (…)` (the file, and for a size its stem with `-scaled`/`-rotated`, other image extensions and the `-pdf` stem), `STRAIGHT_JOIN` to the records. Cached in memory and in the object cache group `bnog_cdn_files` (one day). New records are added as "yes"; changed or deleted `_bnog_cdn_url*` / `_wp_attached_file` rows and `deleted_post` forget lookups.
- **Purges on the custom domain (#56):** `BNOG_Bunny_API::purge_url()` also purges the same URL on `custom_cdn_domain` when one is set, for every caller. A failure on one hostname doesn't stop the other; the first error is returned.
- **Resized JPEGs keep metadata (#48):** `process()` writes the original's EXIF, XMP, IPTC, comments and ICC profile (`get_jpeg_metadata()`) into a JPEG resized and saved as JPEG, with GD as with Imagick. The profile is kept only if its colour space matches the output. EXIF orientation is reset to 1 when the pixels were turned, and the EXIF dimensions updated. MPF, ISO 21496-1 gain-map segments and XMP describing dropped images are left out. If metadata can't be written or the output can't be read, the resize is refused.
  - **Location removed by default:** the EXIF GPS IFD is zeroed in place and `GPS*` XMP properties removed; any XMP still matching `gps…`/`latitude`/`longitude` is left out, and so is EXIF with a second GPS pointer or one in IFD1. Filter `bnog_keep_location_metadata` (default `false`; `$keep`, `$original_path`) keeps it. This changes Imagick hosts too, which used to keep GPS.
- **Names in another Unicode form (#51):** a file whose name on disk is NFD while the database has NFC (or the reverse) gets the stored name (`link()`, else rename or copy) before it is synced, in `sync_attachment()` and `upload_attachment_files()`, for main file, sizes and GIF files. Linked or copied instead if another attachment uses the name on disk. Never if another attachment uses the stored name and is on the CDN, or a case variant of it, nor when the attachment already has a CDN URL for that file: the main file is then handled as missing (`_bnog_sync_skipped` `bnog_name_in_use`), a size counts as failed. A failed rename is skipped as `bnog_rename_failed`. Start Sync re-queues attachments skipped as `file_not_found`, `bnog_rename_failed` or `bnog_name_in_use` with non-ASCII names whose file is found now. Needs intl (`Normalizer`).
- **PDF preview and GIF poster names (#49):** `avoid_offloaded_filename()` also finds attachments whose main file is named like the start of the requested name cut at each hyphen (`report-pdf` → `report.*`), so their previews, posters and videos count as taken. A PDF's own preview name is free only while WordPress makes that preview (noted at `image_editor_output_format` inside `wp_generate_attachment_metadata()`, used up by the next `wp_unique_filename()`). A format-mapped resize checks its new name against every file of every attachment (`BNOG_Media_Handler::is_attachment_filename()`).
- **References in options and term meta (#52, #53):** `update_content_references()` also updates plain-string term meta and options (`update_meta_references()`, `update_column_references()` compare-and-swap, `forget_cached_option()`). Arrays and objects there, including core widgets and theme mods, are only searched and keep the PNG. Matching transients are deleted so they regenerate; `bnog_*` options are skipped.
- **Known issues:**
  - Cached pages with `keep_local_files` off: a page cached while a new upload or a never-attempted size was still local breaks once the sync deletes it. Kept files cover failed sizes only; a failed main file isn't kept.
  - Links: without a persistent object cache, a link whose file is here and belongs to none of the block's images costs one query per content block (about 50 ms at 30k attachments). Links whose attachment can't be found from the name, records under an earlier pull zone hostname and NFD names in content stay local while the local file exists. Files outside uploads (theme assets via `filter_single_url`) now stay local. Between an edit and the re-sync, a file rewritten under the same name is served from its older CDN copy.
  - Exact single-URL purges don't work when the pull zone varies by country or hostname. With a custom domain every purge is two API calls.
  - Metadata: GD still drops PNG and WebP metadata and profiles; PNG-to-JPEG doesn't carry over the PNG's profile. JPEGs mapped to another format, WebP resized with Imagick and compress-only JPEGs keep their location. Maker-note coordinates and IPTC place names aren't removed. EXIF thumbnails and XMP dimensions still describe the original. When the XMP of a gain-map or motion photo is left out, captions stored only there are lost; CMYK JPEGs resized with GD still get bad colours.
  - Old CDN copies: those left by earlier versions aren't removed; outside links to them break after 30 days; an attachment that never syncs again keeps its old copy.
  - References in user meta, comment meta, network options, other sites and custom tables (WPML strings) aren't searched; transients only in a persistent object cache aren't reached. A PNG kept for an array/object reference stays on disk until the attachment is deleted. If the search for other users fails during a delete, the PNG stays with no record.
  - Check Files: HEAD goes through the edge, so an edge-cached copy of a deleted file counts as present; a pull zone that blocks HEAD makes it pause. A numbered JPEG (`photo-1.jpg` for `photo.png`) isn't recognised. Files missing in both places, and links it can't tie to the image, are only reported. An interrupted attachment isn't retried. It corrects only a wrong `image/jpeg`; other wrongly recorded types aren't repaired. More than 1000 `_bnog_failed_file` rows exceed what the rewriter reads. AJAX handlers and UI have no automated tests.
  - Unicode names: folder names, mixed forms and the `-scaled` original aren't checked; Delete Local Files compares the stored name only; sizes skipped by earlier versions of synced attachments aren't repaired. Without intl, nothing changes. The skip reasons `bnog_name_in_use`, `bnog_rename_failed` and `file_not_found` aren't shown on the Status tab.
  - Names: a preview or poster whose name isn't its main file's name plus a suffix isn't reserved; names taken before aren't repaired.
  - A plugin that overwrites a file in place and records it later leaves a window in which Delete Local Files can run. Deactivating the plugin stops the kept-files cron (reactivating reschedules it).

### v1.0.27 - Interrupted PNG conversions, small image fixes
- **Converted PNG deleted last (#44):** for an existing attachment, the PNG replaced by a JPEG is recorded in `_bnog_converted_png` (`CONVERTED_PNG_META`: old, new, hash, kept). `replace_file()` updates references, then deletes the local PNG; since v1.0.28 the record stays until the CDN copy is deleted (see there). If PHP is killed in between, `finish_conversions()` resumes from `sync_attachment()` and `upload_attachment_files()`; a retry uploads everything first, finishes references, then resizes (at most one repeat).
  - The PNG is **kept**, and uploaded to the CDN, while something still needs it: array or object post meta such as Beaver Builder's `_fl_builder_data` (searched, never changed), another attachment, the attachment's own backup sizes, or a failed update. The error code `REFERENCES_NOT_UPDATED` counts towards the 50-error pause.
  - `handle_delete()` removes recorded PNGs, or passes the record to any attachment in the folder that uses the PNG or the JPEG it became (main file, sizes or backup sizes), found by `get_attachments_using_files()`, so this also works after the owner was edited (v1.0.28). If that search fails, the PNG stays.
- **Small image fixes (#43):** images 1px over the size limit count as within it. `delete_old_temp_files()` removes `bnog_<13 hex>.<image ext>` leftovers in the folder being processed when older than a day (by name and mtime) and not used by any attachment. The recorded MIME type comes from the new file's extension.
- Known issues from this release were fixed in v1.0.28; those left are listed there.

### v1.0.26 - Failed sizes are retried, resizing can't damage images
- **Failed sizes (#39):** a size (or GIF video file) that fails to upload leaves the attachment unsynced whatever `keep_local_files` is, so the next sync retries it. The file is recorded in `_bnog_failed_file` (one row per file), and `BNOG_URL_Rewriter` serves its local copy until it is uploaded. Check that list before using a stored `_bnog_cdn_url_{size}`: it can be of an older version.
  - Sizes aren't recorded if the main file failed too, and at most 1000 rows are loaded, because every page reads the list.
  - A failed sync that uploaded something has the extra error code `PARTLY_UPLOADED` and resets the count of consecutive errors. Otherwise 50 images with one bad size would block the rest of the library.
  - Delete Local Files skips an attachment if another one sharing its file isn't synced.
  - A relative `src` in content no longer garbles the full URLs in `srcset`.
- **Crash-safe saving (#40):** `save_image()` writes `bnog_<uniqid>.<ext>` in the same folder, checks type, dimensions and completeness, then renames it over the original. A converted PNG is deleted only after that. Owner, group and mode of a replaced file are kept where allowed. If the site maps formats, a resized image no longer overwrites another file with the new name.
- Known issues from this release were fixed in v1.0.28 (Check Files, kept files); those left are listed there.

### v1.0.25 - Links whose scheme differs from the site's
- `filter_content()` turned an `http://` media link on an https site into `http:https://…`: it matched the URL without its scheme and replaced only that part. The scheme is now part of the match (#37). Stored content was never changed.
- Links are now rewritten only to files on the CDN, and NFD/NFC names are handled (both v1.0.28).

### v1.0.24 - Sync queue robustness, uploads without local files
- **Missing queue job (#34):** `ensure_queue_scheduled()` on `init` restores the recurring `bnog_process_queue` event. Core drops it when cron runs while the plugin isn't loaded (unknown `every_minute` schedule), and updates don't run `activate()`. A sync left with `running` true resumes by itself.
- **Killed and overlapping runs (#31):** `process_queue()` holds a MySQL lock (`GET_LOCK`) and records the current item as `in_flight` in `bnog_sync_status`. An item left there means PHP was killed; that counts as an attempt only if it was the first item of its run. `sync_id` tells syncs apart, so a run never writes results into a newer sync.
- **Delete Local Files (#31):** rechecks `_bnog_synced` right before deleting, and continues after a killed batch.
- **New uploads with `keep_local_files` off (#32):** the queue leaves an attachment alone until `_bnog_wait_until`. Browser-processed uploads (WP 7.1+) are offloaded at finalize, or by the one-off `bnog_finish_browser_upload` event if that never comes. Sizes of any file type are uploaded, including PDF previews and animated GIF videos and posters.
- **Originals from the browser (#32):** the main file uploaded before the browser replaces it is remembered in `_bnog_early_upload` and removed from the CDN once replaced. It can contain the photo's location.
- **Shared files (#32):** `handle_delete()` keeps CDN files that another attachment uses (WPML, Polylang). If that query fails, everything counts as in use.
- **Custom CDN domain (#35):** every save emptied it because of a broken regex.
- The known issues listed here were fixed or narrowed in v1.0.28; those left are listed there.

### v1.0.23 - Data loss, sync queue and PNG-to-JPEG fixes
- **CDN folder deletion (#33):** deleting an attachment with an image size without a filename sent a DELETE for its whole month's folder, which Bunny deletes recursively. Such sizes are skipped, and `BNOG_Bunny_Storage::delete()` refuses any path that could be a folder. Keep that check when changing delete code.
- **Local file safety (#26):** uploads are all-or-nothing before local files are deleted, and a failed upload leaves the attachment unsynced so it can be retried. `original_image` stays on disk.
- **Sync queue (#26):** 3 attempts per attachment per sync (`MAX_ATTEMPTS`), then it is dropped and stays unsynced. Still pauses after 50 consecutive errors; only a real upload resets that count, so `sync_attachment()` returns `'skipped'` (not `true`) when there is no local file. New images wait up to 10 minutes (`NEW_IMAGE_WAIT`) for WordPress to finish their sizes. The Status tab shows the pause reason, the files given up on and a Stop button.
- **Filename collisions (#27):** `avoid_offloaded_filename()` on `wp_unique_filename` reserves names that exist only on the CDN, including sizes, originals and edited versions. PDF previews (`report-pdf.jpg`) and GIF posters or videos named after their main file plus a suffix are reserved too (v1.0.28, #49). A PDF's own preview name is free only while WordPress makes that PDF's preview, so regenerating keeps the name.
- **PNG-to-JPEG references (#29):** `update_content_references()` takes full paths and matches the uploads path plus the exact relative path, on any host. It used to match the bare filename, which broke `my-photo.png` and same-named files in other months. Attachments sharing the file (WPML, Polylang) follow the conversion. Serialized strings are skipped.
- **Shared sizes (#23):** image sizes that share one file all follow a PNG-to-JPEG conversion.
- **Compression (#28):** JPEG and WebP within the size limits are re-encoded if that saves at least 10% / 25%. Metadata and colour profile must survive, otherwise the file is left alone. Resizing now rotates photos by their EXIF orientation, and PNG-to-JPEG uses the configured JPEG quality.
- **Regenerated thumbnails (#25):** `process_thumbnails()` purges the edge cache when the attachment was already on the CDN. The purge stem drops `-scaled` / `-rotated`.
- **Resize and Compress Files (#24):** queues only images that have a local file and reports how many were skipped.

### v1.0.22 - Purge edge cache when an attachment is deleted
- Bug: `handle_delete()` removed files from Bunny storage but never purged the pull zone's edge cache. Deleting an attachment and re-uploading a file with the same name (same CDN URL) kept serving the old cached file until TTL expiry. Seen on a live site with a re-compressed OG image.
- New private `purge_attachment_cache()` in `class-media-handler.php`: one async wildcard purge per attachment on the filename stem (`…/2026/12/photo*`), covering the main file, `-scaled`, and every size. May over-purge siblings sharing the stem (only a cache miss). Failures are logged by `request()` (WP_DEBUG only) and never block.
- Called from `handle_delete()` after the storage deletes, and from `sync_attachment()` when re-syncing an already-synced attachment (Resize & re-sync overwrites the same remote paths).
- `BNOG_Bunny_API::purge_url()` was broken and unused: it sent a JSON body, which Bunny rejects ("must contain at least one and no more than 50 URLs"). It now sends `POST /purge?url=<rawurlencoded>&async=true|false`, with a new `$async` parameter.
- Found by the first real PHPUnit run (PHPUnit + CI set up in the same release):
  - `update_content_references()` rewrote `post_content`/postmeta with raw SQL but never cleared the object cache, so with a persistent object cache, pages kept the old `photo.png` reference after PNG-to-JPEG conversion. Now finds affected posts once, updates `WHERE ID IN (…)` and calls `clean_post_cache()`; meta goes through `update_metadata_by_mid()` (clears cache, fires `updated_post_meta`; note it does not unslash).
  - `png_has_transparency()` / `estimate_compressed_size()` emitted PHP warnings on a missing file; now guarded with `is_readable()`.
  - `imagedestroy()` only called on PHP < 8.0 (no-op since 8.0, deprecated in 8.5).

### v1.0.21 - Refresh button preserves active tab
- The `<a class="bnog-refresh-btn">` link is server-rendered and its href is fixed at page-load time, so it didn't reflect tab changes made client-side via `history.replaceState`.
- Added a JS click handler that calls `e.preventDefault()` then `window.location.reload()`, which reloads whatever URL is currently in the address bar (preserving the active tab).
- Bound via delegation on `document` so it covers all `.bnog-refresh-btn` instances (Status panel and the Bulk Processing panel).

### v1.0.20 - Auto-throttled batch loop in process_queue
- `process_queue` now runs batches back-to-back within a single cron tick until either the queue empties, the sync is stopped, or PHP's max execution time is approaching.
- Added private `get_time_budget()` helper: uses 75% of `ini_get('max_execution_time')` (clamped 5-50s); falls back to 50s when no limit is set.
- Throughput on fast hosts is now bound by upload speed instead of the 60s cron interval; slow hosts still finish each batch safely without timeout.
- Logs include batches-run and elapsed time on completion / budget exit for easier diagnosis.

### v1.0.19 - Fix path validation rejecting all uploads when realpath() fails
- Path validation in `class-bunny-storage.php` no longer requires `realpath()` to succeed
- Compares both raw and resolved file paths against both raw and resolved bases (uploads + content)
- Fixes hosts where `open_basedir` or symlink layouts cause `realpath()` to return false for valid files
- Adds debug log line when a path is rejected so future failures are easier to diagnose

### v1.0.18 - PNG-to-JPEG conversion, Copilot review fixes
- PNG-to-JPEG conversion for non-transparent PNGs (uses chunk-stream tRNS detection)
- Safe postmeta updates — PHP-based `maybe_unserialize()`/`maybe_serialize()` instead of SQL `REPLACE()`
- Attachment metadata `file` field updated during PNG-to-JPEG conversion (fixes srcset)
- Informational `error_log()` calls gated behind `WP_DEBUG`
- Stop button preserves Dashicon icon (`.html()` instead of `.text()`)
- Added PHPUnit test infrastructure and UIlicious E2E tests

### v1.0.17 - Simplify file type validation
- Removed redundant file type validation from `upload()` function
- Deleted `is_allowed_file_type()` function entirely
- Trust WordPress media library validation (files validated at upload time)
- File type filtering handled by sync queue builder based on `sync_all_files` setting

### v1.0.16 - Fix SVG sync (superseded by v1.0.17)
- Added `mime_content_type()` fallback for MIME detection
- Allowed all `image/*` types including SVGs

### v1.0.15 - Fix perpetual "1 waiting to sync"
- When attachment file is missing from disk, mark as synced with `_bnog_sync_skipped` meta
- Prevents files that can't be synced from showing forever in queue

### v1.0.14 - Persist tab selection in URL
- Tab selection now updates URL with `?tab=` parameter
- Loading page with `?tab=settings` opens directly to Settings tab
- Added `initTabFromUrl()` function in admin.js

### v1.0.13 - Fix auto_updates setting not saved
- Added `auto_updates` to AJAX data in `handleSaveSettings()`

### v1.0.12 - Add auto-updates toggle in plugin settings
- WordPress native auto-update toggle doesn't work for GitHub-hosted plugins
- Added "Updates" section in Settings tab with custom checkbox
- `auto_update_plugin` filter checks `$config['auto_updates']` setting
- Removed `no_update` transient population (not needed with custom toggle)

## Sync Queue Flow
1. User clicks "Start Sync" or new media uploaded
2. `class-media-handler.php` queries unsynced attachments:
   - If `sync_all_files`: all attachments without `_bnog_synced` meta
   - Otherwise: only `post_mime_type LIKE 'image/%'`
3. Attachments added to `bnog_upload_queue` option
4. Cron job `bnog_process_queue` processes in batches of 10
5. Each attachment: upload to Bunny CDN, set `_bnog_synced` meta

## Release Process

1. Bump version in `bunny-net-offload-gelform.php` — both `Version:` header (line 6) and `BNOG_VERSION` constant (line 26)
2. Commit and push to `main`
3. Tag with `v` prefix: `git tag v1.0.XX && git push origin v1.0.XX`
4. GitHub Actions (`.github/workflows/release.yml`) automatically:
   - Creates a zip excluding dev files (tests, CLAUDE.md, phpunit.xml, TESTING.md, etc.)
   - Publishes as a GitHub Release with auto-generated release notes
5. WordPress sites with the plugin installed pick up the update via `BNOG_GitHub_Updater`:
   - Checks GitHub API every 12 hours for new releases
   - Compares `tag_name` against `BNOG_VERSION`
   - If `auto_updates` is enabled in plugin settings, updates automatically
   - Otherwise shows in WP Dashboard → Updates

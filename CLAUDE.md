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
- `assets/admin.js` - Admin JavaScript for settings UI
- `tests/` - PHPUnit tests and UIlicious E2E tests

### Settings Storage
- Plugin config stored in `bnog_config` option
- Sync queue stored in `bnog_sync_queue` option
- Sync status stored in `bnog_sync_status` option

### Key Settings
- `sync_all_files` - When enabled, syncs all file types; when disabled, only images (`image/*`)
- `keep_local_files` - Whether to keep files locally after CDN upload. When off, local files are deleted only once the main file and every thumbnail are on the CDN; `original_image` (the full-size original of a `-scaled` image) is never uploaded or deleted. Known gaps are listed under v1.0.24
- `auto_updates` - Custom auto-update toggle (WordPress native doesn't work for GitHub plugins)

## Testing

- **Local database — overrides the global CLAUDE.md LocalWP rule (Corey, 2026-12-09):** this project does not use LocalWP. Tests use a native MySQL 8.4 instance started by `bin/mysql.sh`; don't propose Local.
- **PHPUnit tests**: `tests/test-*.php` — `composer install` once, `bin/mysql.sh start`, then `composer test`. CI runs them on every PR (PHP 7.4 + 8.3).
  - Extend `BNOG_Unit_Test_Case`: it fakes and records all HTTP, so tests never reach Bunny. Assert on `$this->http_requests` / `requested_urls()`.
  - Bug fixes should come with a regression test that fails without the fix.
- **UIlicious E2E tests**: `tests/uilicious/*.test.js` — run via UIlicious dashboard
- **Testing guide**: See `TESTING.md` for setup, manual checklists, and CI info

## Recent Changes (v1.0.12 - v1.0.27)

### v1.0.27 - Interrupted PNG conversions, small image fixes
- **Converted PNG deleted last (#44):** for an existing attachment, the PNG replaced by a JPEG is recorded in `_bnog_converted_png` (`CONVERTED_PNG_META`: old, new, hash, kept). `replace_file()` updates references, removes the record, then deletes the PNG. If PHP is killed in between, `finish_conversions()` resumes from `sync_attachment()` and `upload_attachment_files()`; a retry uploads everything first, finishes references, then resizes (at most one repeat).
  - The PNG is **kept**, and uploaded to the CDN, while something still needs it: array or object post meta such as Beaver Builder's `_fl_builder_data` (searched, never changed), another attachment, the attachment's own backup sizes, or a failed update. The error code `REFERENCES_NOT_UPDATED` counts towards the 50-error pause.
  - `handle_delete()` removes recorded PNGs, or passes the record to an attachment sharing the file.
- **Small image fixes (#43):** images 1px over the size limit count as within it. `delete_old_temp_files()` removes `bnog_<13 hex>.<image ext>` leftovers in the folder being processed when older than a day (by name and mtime) and not used by any attachment. The recorded MIME type comes from the new file's extension.
- **Known issues**, besides those still listed under v1.0.24 to v1.0.26:
  - References in options (widgets, theme settings, logo) and term meta are neither updated nor keep the PNG.
  - A kept PNG isn't passed on if its owner was edited before being deleted. References broken by earlier versions aren't repaired.
  - Between a kill and the next sync, some links can point at a JPEG not yet on the CDN.
  - PNGs already on the CDN stay there after conversion, even after the attachment is deleted.
  - A resized image mapped to another format leaves its original file on disk. Types recorded wrongly by earlier versions aren't repaired.

### v1.0.26 - Failed sizes are retried, resizing can't damage images
- **Failed sizes (#39):** a size (or GIF video file) that fails to upload leaves the attachment unsynced whatever `keep_local_files` is, so the next sync retries it. The file is recorded in `_bnog_failed_file` (one row per file), and `BNOG_URL_Rewriter` serves its local copy until it is uploaded. Check that list before using a stored `_bnog_cdn_url_{size}`: it can be of an older version.
  - Sizes aren't recorded if the main file failed too, and at most 1000 rows are loaded, because every page reads the list.
  - A failed sync that uploaded something has the extra error code `PARTLY_UPLOADED` and resets the count of consecutive errors. Otherwise 50 images with one bad size would block the rest of the library.
  - Delete Local Files skips an attachment if another one sharing its file isn't synced.
  - A relative `src` in content no longer garbles the full URLs in `srcset`.
- **Crash-safe saving (#40):** `save_image()` writes `bnog_<uniqid>.<ext>` in the same folder, checks type, dimensions and completeness, then renames it over the original. A converted PNG is deleted only after that. Owner, group and mode of a replaced file are kept where allowed. If the site maps formats, a resized image no longer overwrites another file with the new name.
- **Known issues**, besides those still listed under v1.0.24 and v1.0.25:
  - Sizes that went missing under earlier versions are not repaired: those images are marked synced.
  - With `keep_local_files` off, a page cached while a size was failing points at a local file that the retry deletes.

### v1.0.25 - Links whose scheme differs from the site's
- `filter_content()` turned an `http://` media link on an https site into `http:https://…`: it matched the URL without its scheme and replaced only that part. The scheme is now part of the match (#37). Stored content was never changed.
- Known issues are still those listed under v1.0.24. Also: links in content are rewritten without checking that the file is on the CDN, and a filename stored decomposed (NFD) on disk but composed (NFC) in the database counts as missing.

### v1.0.24 - Sync queue robustness, uploads without local files
- **Missing queue job (#34):** `ensure_queue_scheduled()` on `init` restores the recurring `bnog_process_queue` event. Core drops it when cron runs while the plugin isn't loaded (unknown `every_minute` schedule), and updates don't run `activate()`. A sync left with `running` true resumes by itself.
- **Killed and overlapping runs (#31):** `process_queue()` holds a MySQL lock (`GET_LOCK`) and records the current item as `in_flight` in `bnog_sync_status`. An item left there means PHP was killed; that counts as an attempt only if it was the first item of its run. `sync_id` tells syncs apart, so a run never writes results into a newer sync.
- **Delete Local Files (#31):** rechecks `_bnog_synced` right before deleting, and continues after a killed batch.
- **New uploads with `keep_local_files` off (#32):** the queue leaves an attachment alone until `_bnog_wait_until`. Browser-processed uploads (WP 7.1+) are offloaded at finalize, or by the one-off `bnog_finish_browser_upload` event if that never comes. Sizes of any file type are uploaded, including PDF previews and animated GIF videos and posters.
- **Originals from the browser (#32):** the main file uploaded before the browser replaces it is remembered in `_bnog_early_upload` and removed from the CDN once replaced. It can contain the photo's location.
- **Shared files (#32):** `handle_delete()` keeps CDN files that another attachment uses (WPML, Polylang). If that query fails, everything counts as in use.
- **Custom CDN domain (#35):** every save emptied it because of a broken regex.
- **Known issues, not fixed yet:**
  - Files stranded by earlier versions with `keep_local_files` off are not repaired: they are marked synced.
  - Resizing with GD still drops metadata and colour profiles.
  - A new upload can take the name of an offloaded PDF preview or GIF poster and overwrite it on the CDN.
  - Purges use the b-cdn.net hostname. Whether that clears files cached under a custom domain is unverified.

### v1.0.23 - Data loss, sync queue and PNG-to-JPEG fixes
- **CDN folder deletion (#33):** deleting an attachment with an image size without a filename sent a DELETE for its whole month's folder, which Bunny deletes recursively. Such sizes are skipped, and `BNOG_Bunny_Storage::delete()` refuses any path that could be a folder. Keep that check when changing delete code.
- **Local file safety (#26):** uploads are all-or-nothing before local files are deleted, and a failed upload leaves the attachment unsynced so it can be retried. `original_image` stays on disk.
- **Sync queue (#26):** 3 attempts per attachment per sync (`MAX_ATTEMPTS`), then it is dropped and stays unsynced. Still pauses after 50 consecutive errors; only a real upload resets that count, so `sync_attachment()` returns `'skipped'` (not `true`) when there is no local file. New images wait up to 10 minutes (`NEW_IMAGE_WAIT`) for WordPress to finish their sizes. The Status tab shows the pause reason, the files given up on and a Stop button.
- **Filename collisions (#27):** `avoid_offloaded_filename()` on `wp_unique_filename` reserves names that exist only on the CDN, including sizes, originals and edited versions. PDF preview names are deliberately not reserved.
- **PNG-to-JPEG references (#29):** `update_content_references()` takes full paths and matches the uploads path plus the exact relative path, on any host. It used to match the bare filename, which broke `my-photo.png` and same-named files in other months. Attachments sharing the file (WPML, Polylang) follow the conversion. Serialized strings are skipped.
- **Shared sizes (#23):** image sizes that share one file all follow a PNG-to-JPEG conversion.
- **Compression (#28):** JPEG and WebP within the size limits are re-encoded if that saves at least 10% / 25%. Metadata and colour profile must survive, otherwise the file is left alone. Resizing now rotates photos by their EXIF orientation, and PNG-to-JPEG uses the configured JPEG quality.
- **Regenerated thumbnails (#25):** `process_thumbnails()` purges the edge cache when the attachment was already on the CDN. The purge stem drops `-scaled` / `-rotated`.
- **Resize and Compress Files (#24):** queues only images that have a local file and reports how many were skipped.

### v1.0.22 - Purge edge cache when an attachment is deleted
- Bug: `handle_delete()` removed files from Bunny storage but never purged the pull zone's edge cache. Deleting an attachment and re-uploading a file with the same name (same CDN URL) kept serving the old cached file until TTL expiry. Seen on pausetab.com with a re-compressed OG image.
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
3. Attachments added to `bnog_sync_queue` option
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

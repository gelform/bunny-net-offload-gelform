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
| `tests/test-bunny-api.php` | `BNOG_Test_Bunny_API` | `purge_url()` request format, API error handling, missing API key |
| `tests/test-cdn-purge.php` | `BNOG_Test_CDN_Purge` | Delete and re-sync purge the edge cache (v1.0.22 regression) |
| `tests/test-image-processor.php` | `BNOG_Test_Image_Processor` | PNG transparency detection, image processing errors, MIME type detection |
| `tests/test-media-handler.php` | `BNOG_Test_Media_Handler` | Queue management, content reference updates, time budget |
| `tests/test-resize-resync.php` | `BNOG_Test_Resize_Resync` | "Resize and Compress Files" end to end (button, queue, resize, upload, purge) against an in-memory storage zone and edge cache |
| `tests/test-url-rewriter.php` | `BNOG_Test_URL_Rewriter` | CDN URL rewriting, custom domain, CDN-unavailable fallback, Beaver Builder exclusions |

Not yet covered: `BNOG_Bunny_Auth` (OAuth flow, encryption), `BNOG_Admin` AJAX handlers,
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

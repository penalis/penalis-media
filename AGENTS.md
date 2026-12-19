# AGENTS.md — `penalis-media`

Repository-specific guidelines for AI agents working in `penalis-media`.

---

## 1. Overview & Language Convention

- **Purpose:** Lightweight Cloudflare R2 object storage offloader and CDN URL rewriter for WordPress Media Library attachments on Penalis.
- **Language Convention:** Internal infrastructure / `wp-admin`-only plugin — use **English** across all code, comments, `wp-admin` UI copy, WP-CLI output, `readme.txt`, `README.md`, and `AGENTS.md`.
- **Coding Standard:** WordPress Classic (**Profile A**) enforced by `phpcs.xml.dist` (`WordPress` standard excluding `WordPress.Files.FileName`), tab indentation, `array()` syntax, `Penalis_Media_*` / `penalis_media_*` / `PENALIS_MEDIA_*` global prefixes, text domain `penalis-media`, PHP `>=8.2`, `declare(strict_types=1);`.
- **Zero Runtime Composer Dependencies:** Never bundle AWS SDK for PHP or external runtime vendor packages. All HTTP/SigV4 calls use PHP built-in `curl`, `openssl`, and `hash` extensions.
- **Public-Repo Hygiene:** Never embed machine-specific local or server filesystem paths in code, comments, workflows, docs, or release archives.

---

## 2. Architecture & File Map

```text
penalis-media/
├── penalis-media.php             # Plugin header, constants, PHP >=8.2 check, SPL autoloader
├── uninstall.php                 # Non-destructive cleanup (cron + test transients; opt-in meta purge)
├── composer.json / phpcs.xml.dist # WPCS lint & standalone PHP unit test runner
├── readme.txt / license.txt      # WordPress metadata, GPLv2+ license, changelog
├── README.md / AGENTS.md         # Setup, migration, constants reference & agent guide
├── scripts/deploy-release.sh     # Production atomic symlink release deployer
├── tests/run-tests.php           # Standalone plain-PHP unit tests
└── includes/
    ├── class-plugin.php          # Thin container wiring services on plugins_loaded (prio 5)
    ├── class-config.php          # Immutable wp-config.php constants parser + write guard + path/URL builder
    ├── class-storage-client.php  # Storage client contract interface (testability boundary)
    ├── class-r2-client.php       # Pure-PHP S3 SigV4 client (HEAD, GET, parallel HTTP/2 PUT/DELETE)
    ├── class-offloader.php       # Upload deferral, delta offload, fail-open retry, delete, edit restore, stats/prune
    ├── class-url-rewriter.php    # wp_get_attachment_url, image_src, srcset, optional legacy content filter
    ├── class-admin.php           # Settings -> Penalis Media diagnostics screen & Media Library column
    └── class-cli.php             # WP-CLI commands (`wp penalis-media ...`)
```

---

## 3. Domain & Integration Contracts

- **Constants Only (`wp-config.php`):** Secrets and bucket configuration (`PENALIS_MEDIA_R2_*`) live solely in `wp-config.php` (`chmod 640`), never in `wp_options`.
- **Attachment Meta Keys:**
  - `_penalis_media_r2_status`: `'synced'` or `'failed'`. URL rewriting validates per-file membership in `synced_files` (not in `failed_files`), so already-synced variants continue serving from R2 during partial sub-size failure while failed/untracked variants stay local; `filter_content()` uses two-stage lookup (exact `_wp_attached_file` match followed by stem-prefix `LIKE` fallback for cross-extension/WebP derivatives) before rewriting inline `YYYY/MM/...` URLs.
  - `_penalis_media_r2`: associative array (`bucket`, `prefix`, `files`, `synced_files`, `failed_files`, `local_kept`, `synced_at`, `last_error`, `attempts`, optional `next_retry_at`, optional `pending_target`). Backward-compatible with legacy metadata containing `files` while `status === 'synced'`. Domains are never stored in meta.
- **Excluded Local-Only Directories & Keep-Local Attachment IDs:** `penalis-avatars/` (managed outside Media Library by `penalis-platform`) and `rank-math/` remain on local disk and are excluded from offloading, URL rewriting, and `prune-local`. Optional `PENALIS_MEDIA_R2_KEEP_LOCAL_IDS` (plus `--exclude-ids=<ids>` on `wp penalis-media prune-local`) keeps specified synced site-branding attachments on local disk during both `PENALIS_MEDIA_R2_REMOVE_LOCAL` and `prune-local`.
- **Sub-Size Loop Deferral:** WordPress core calls `wp_update_attachment_metadata()` on every sub-size inside `_wp_make_subsizes()`. `Penalis_Media_Offloader` defers upload via `$pending_generation` (`add_attachment` + `intermediate_image_sizes_advanced`) until `wp_generate_attachment_metadata` (prio `99`), sending 1 parallel HTTP/2 batch per upload (`attempts = 1`), and uses delta-only uploads on later metadata edits.
- **Canvas 2D CORS Dependency:** Cross-origin share cards (`penalis-platform`) and event invitation generators (`penalis-event`) load media with `crossOrigin="anonymous"`. Both R2 custom domains (`media.penalis.com`, dev bucket custom domain) must configure R2 CORS `AllowedOrigins`, `GET`/`HEAD` methods, and `Access-Control-Allow-Origin` / `Vary: Origin`.

---

## 4. Security & Runtime Invariants

- **Environment Write Guard (`PENALIS_MEDIA_R2_WRITE_MODE`):**
  - `'auto'` (default): allows `PUT`/`DELETE` **only** when `wp_get_environment_type() === 'production'`.
  - `'read-only'`: permits URL rewriting without API keys while blocking all R2 writes.
  - `'force-write'`: explicitly overrides auto guard (intended only for non-prod dev buckets).
- **Defense-in-Depth Guard Check:** `Penalis_Media_R2_Client::put_batch()` and `delete_batch()` independently verify `$config->can_write()` before opening any network socket.
- **Atomic Sync & Fail-Open:** `_penalis_media_r2_status` becomes `'synced'` only when all variants upload cleanly. Partial failures keep existing `synced_files` active, mark failed/missing variants in `failed_files` (including failed `--force` re-uploads on previously synced keys, so retries re-upload before any local deletion) and `'failed'` status, preserve local failed files (even when `PENALIS_MEDIA_R2_REMOVE_LOCAL` is `true`), schedule `penalis_media_retry_failed_offloads` (15m exponential backoff, max 5 attempts), retry selectively (`offload_attachment(..., false)`), and paginate past exhausted/backoff rows in `retry_failed_batch()` until `$limit` eligible attachments are processed. Running `--force` on already-pruned same-target variants preserves their confirmed R2 state instead of marking missing pruned files as failed. Failed cross-target/prefix migrations preserve active `bucket`, `prefix`, `synced_files`, and `local_kept` under `failed` status while recording the attempted destination in `pending_target`. `mark_attachment_synced()` refuses to overwrite same-target attachments that have pending `failed_files`.
- **Path Traversal Guard:** `Penalis_Media_Config::object_key()` rejects empty strings, `.`, and `..` path segments.
- **Storage Target Verification:** `Penalis_Media_Config::matches_storage_target()` requires both `bucket` and `prefix` to match for delta checks, `mark_attachment_synced()`, and `prune_attachment_local()`. `on_delete_attachment()` refuses to delete when `_penalis_media_r2['bucket']` mismatches, and URL rewriting honors stored per-attachment `prefix` until migrated.

---

## 5. Verification Gates & Release Checklist

1. Syntax check all PHP files:
   ```bash
   find . -name '*.php' -not -path './vendor/*' -exec php -l {} +
   ```
2. Run WPCS lint and standalone unit tests:
   ```bash
   composer check
   ```
3. Check deploy script syntax:
   ```bash
   bash -n scripts/deploy-release.sh
   ```
4. Release alignment: ensure `Version` header in `penalis-media.php`, `PENALIS_MEDIA_VERSION` constant, `Stable tag` in `readme.txt`, and `= X.Y.Z =` changelog entry all match the annotated Git tag `vX.Y.Z`.

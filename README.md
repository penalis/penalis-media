# Penalis Media

Lightweight WordPress Media Library offloader and URL rewriter built exclusively for Cloudflare R2 (`media.penalis.com`), with zero runtime dependencies (no AWS SDK).

## Features

- **Pure-PHP R2 SigV4 Client:** Signed `HEAD`, `GET`, and bounded parallel HTTP/2 `curl_multi` `PUT`/`DELETE` streaming transfers using built-in PHP extensions (`curl`, `openssl`, `hash`).
- **Environment Write Guard:** Blocks `PUT`/`DELETE` calls in non-production environments by default (`PENALIS_MEDIA_R2_WRITE_MODE = 'auto'`) so local/staging sites cannot accidentally alter production R2 objects.
- **Single-Shot Batch + Delta Uploads:** Defers intermediate WordPress `_wp_make_subsizes()` saves and uploads all image variants in a single parallel batch, while uploading only newly created delta files on later Image Editor edits.
- **Fail-Open Reliability:** Author uploads succeed locally even if R2 is unreachable; partial failures retain all local files and enqueue exponential-backoff WP-Cron retries (`penalis_media_retry_failed_offloads`).
- **On-Demand Edit Restore:** Automatically downloads missing locally pruned files from R2 when `wp-admin` Image Editor opens an attachment (`load_image_to_edit_path`).
- **Excluded Local Folders:** `penalis-avatars/` and `rank-math/` remain local on disk and are excluded from offloading, URL rewriting, and local cleanup.

## `wp-config.php` Constants Reference

Credentials and settings are read exclusively from constants in `wp-config.php` (never stored in the WordPress database):

```php
// Production configuration
define( 'PENALIS_MEDIA_R2_ENABLED', true );
define( 'PENALIS_MEDIA_R2_ACCOUNT_ID', '<cloudflare_account_id>' );
define( 'PENALIS_MEDIA_R2_BUCKET', 'penalis-media' );
define( 'PENALIS_MEDIA_R2_ACCESS_KEY_ID', '<scoped_r2_access_key>' );
define( 'PENALIS_MEDIA_R2_SECRET_ACCESS_KEY', '<scoped_r2_secret_key>' );
define( 'PENALIS_MEDIA_R2_PUBLIC_URL', 'https://media.penalis.com' );

// Optional settings (defaults shown)
define( 'PENALIS_MEDIA_R2_PREFIX', 'wp-content/uploads' );
define( 'PENALIS_MEDIA_R2_REMOVE_LOCAL', false ); // Enable true after soak period
define( 'PENALIS_MEDIA_R2_KEEP_LOCAL_IDS', '' ); // Optional comma-separated attachment IDs kept locally (e.g. '8,20,3775,5995')
define( 'PENALIS_MEDIA_R2_WRITE_MODE', 'auto' );  // 'auto' | 'read-only' | 'force-write'
define( 'PENALIS_MEDIA_R2_REWRITE_CONTENT', true ); // Verifies attachment synced status before rewriting inline YYYY/MM/... URLs
define( 'PENALIS_MEDIA_R2_CACHE_CONTROL', 'public, max-age=31536000, immutable' );
define( 'PENALIS_MEDIA_R2_TIMEOUT', 15 );
```

For read-only local environments consuming existing remote media without API credentials:

```php
define( 'PENALIS_MEDIA_R2_ENABLED', true );
define( 'PENALIS_MEDIA_R2_PUBLIC_URL', 'https://media.penalis.com' );
define( 'PENALIS_MEDIA_R2_WRITE_MODE', 'read-only' );
```

## Cloudflare R2 & CORS Setup

1. Attach a Custom Domain (`media.penalis.com`) on the R2 bucket instead of using `*.r2.dev`.
2. Configure R2 CORS policy to permit browser Canvas 2D usage (`crossOrigin="anonymous"` for Share Cards and Invitation Generators):
   - **AllowedOrigins:** `https://penalis.com`
   - **AllowedMethods:** `GET`, `HEAD`
   - **AllowedHeaders:** `*`
   - **ExposeHeaders:** `ETag`, `Content-Length`, `Content-Type`
   - **MaxAgeSeconds:** `86400`
3. Ensure Cloudflare returns `Access-Control-Allow-Origin` and `Vary: Origin` cleanly across cached responses.

## Bulk Migration Workflow (`rclone` + WP-CLI)

1. Bulk copy historical year folders (`2021/`..`2026/`) to R2 while excluding local-only folders and PHP files:
   ```bash
   rclone copy /path/to/wp-content/uploads r2:penalis-media/wp-content/uploads \
     --exclude "penalis-avatars/**" --exclude "rank-math/**" --exclude "*.php" \
     --s3-no-head \
     --header-upload "Cache-Control: public, max-age=31536000, immutable" \
     --transfers 16 --checkers 16 --fast-list
   ```
   > **Tip (`rclone v1.60.x` + Cloudflare R2):** Pass `--s3-no-head` on older `rclone` builds (such as Ubuntu 24.04's `v1.60.1-DEV`) to skip post-`PUT` `HEAD ?versionId=` integrity checks, which Cloudflare R2 rejects with `HTTP 501 NotImplemented`. You can verify completeness afterward with `rclone check ... --size-only --fast-list --one-way` and `wp penalis-media mark-synced`.
2. Mark existing attachments as synced (verifying objects exist via `HEAD` first):
   ```bash
   wp penalis-media mark-synced --verify-head --dry-run
   wp penalis-media mark-synced --verify-head
   ```
3. Verify status & inspect sample objects:
   ```bash
   wp penalis-media status
   wp penalis-media verify --limit=500
   ```
4. Retry failed uploads or offload remaining untracked attachments:
   ```bash
   wp penalis-media offload --status=failed
   wp penalis-media offload --status=untracked --limit=100
   ```
5. Before removing local files, ensure `PENALIS_MEDIA_R2_REWRITE_CONTENT` is `true` (or rewrite legacy `post_content` URLs in the database) and validate published articles containing inline `<img src>` images and `<a href>` links to original upload files so every `/wp-content/uploads/YYYY/MM/...` URL resolves from R2. Only after validating content URLs and completing the soak period should you prune verified local copies to reclaim VPS disk space:
   ```bash
   wp penalis-media prune-local --verify-head --dry-run
   wp penalis-media prune-local --verify-head
   ```
   > **Tip (preserving site branding assets locally):** Add static/branding attachment IDs (for example logo, favicon, default avatar, and default OG image) to `PENALIS_MEDIA_R2_KEEP_LOCAL_IDS` in `wp-config.php`, or pass `--exclude-ids=8,20,3775,5995` on `prune-local`, so those small files stay accessible at `/wp-content/uploads/...` while remaining synced to R2.

## Development & Quality Checks

Requirements: PHP `>= 8.2` (with `curl`, `openssl`, `hash`) and Composer.

```bash
composer install
composer lint    # Enforce WordPress Coding Standards (phpcs)
composer test    # Run standalone PHP unit tests
composer check   # Run both lint and unit tests
bash -n scripts/deploy-release.sh
```

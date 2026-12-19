=== Penalis Media ===
Contributors: penalis
Tags: cloudflare, r2, media, offload, cdn, s3
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight Cloudflare R2 media offload and URL rewriting plugin for Penalis.

== Description ==

Penalis Media offloads WordPress Media Library attachments and generated image sub-sizes directly to Cloudflare R2 using a pure-PHP AWS Signature Version 4 client over parallel HTTP/2 cURL, without bundling the AWS SDK.

Key features:
* Zero third-party runtime dependencies (no AWS SDK for PHP; pure PHP 8.2+ cURL, OpenSSL, Hash).
* Credentials and bucket configuration stored exclusively via `wp-config.php` constants.
* Built-in Environment Write Guard (`auto`, `read-only`, `force-write`) preventing non-production sites from modifying production R2 buckets.
* Single-shot batch upload on `wp_generate_attachment_metadata` (deferring intermediate `_wp_make_subsizes()` saves) plus delta-only uploads on subsequent edits.
* Fail-open guarantees: failed R2 transfers keep local files intact and schedule exponential-backoff WP-Cron retries without blocking author uploads.
* On-demand R2 download when `wp-admin` Image Editor loads a locally pruned attachment.
* Clean WP-CLI tooling (`wp penalis-media status|test-connection|mark-synced|offload|verify|prune-local`) for `rclone` bulk migrations and disk cleanup.

== Changelog ==

= 1.0.2 =
* Add optional `PENALIS_MEDIA_R2_KEEP_LOCAL_IDS` constant in `wp-config.php` to retain local copies of specified synced attachment IDs (such as site logos, favicons, default avatars, and default OG images) during both `PENALIS_MEDIA_R2_REMOVE_LOCAL` and `wp penalis-media prune-local`.
* Add `--exclude-ids=<ids>` flag to `wp penalis-media prune-local` to exclude additional attachment IDs per run.
* Display `Keep Local IDs` in **Settings → Penalis Media** diagnostics and `keep_local_ids` in `wp penalis-media status`.

= 1.0.1 =
* Track per-file `synced_files` and `failed_files` in `_penalis_media_r2` so already-synced variants continue serving from R2 during partial sub-size failures and retries upload only missing or failed variants without re-reading pruned local files.
* Keep failed `--force` re-uploads recorded in `failed_files` independently of prior `synced_files` availability so retries upload the latest local file before `PENALIS_MEDIA_R2_REMOVE_LOCAL` can prune it, and preserve already-synced pruned variants during `--force` runs when local copies are absent.
* Prevent `mark_attachment_synced()` from clearing same-target attachments with pending `failed_files` so failed newer local versions are not prematurely pruned.
* Preserve active `bucket`, `prefix`, `synced_files`, and `local_kept` metadata when a cross-target or prefix migration fails (tracking the attempted destination under `pending_target`) so already-pruned attachments do not revert to broken local URLs.
* Verify owning attachment sync state per file inside `the_content` URL rewriting via two-stage exact `_wp_attached_file` and stem-prefix `LIKE` fallback lookup (covering cross-extension WebP derivatives even when unrelated same-stem attachments match exact queries) and update the pre-prune migration checklist in `README.md`.
* Paginate `retry_failed_batch()` past exhausted and backoff-waiting rows so eligible failed attachments are not starved behind older retries.
* Treat `bucket` and `prefix` together as the storage target identity (`matches_storage_target()`) and preserve stored per-attachment prefixes during URL rewriting when `PENALIS_MEDIA_R2_PREFIX` changes.
* Document `--s3-no-head` usage tip for `rclone v1.60.x` compatibility with Cloudflare R2.

= 1.0.0 =
* Initial release: Cloudflare R2 SigV4 client, environment write guard, fail-open attachment offloader, URL/srcset rewriter, WP-Admin diagnostics, Media Library status column, and WP-CLI migration commands.

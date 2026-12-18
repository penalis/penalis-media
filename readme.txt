=== Penalis Media ===
Contributors: penalis
Tags: cloudflare, r2, media, offload, cdn, s3
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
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

= 0.1.0 =
* Initial release: Cloudflare R2 SigV4 client, environment write guard, fail-open attachment offloader, URL/srcset rewriter, WP-Admin diagnostics, Media Library status column, and WP-CLI migration commands.

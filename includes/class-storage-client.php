<?php
/**
 * Storage client contract for Penalis Media offload operations.
 *
 * Allows swapping the live Cloudflare R2 SigV4 client with in-memory fakes
 * in automated unit tests.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract for object storage operations against a remote bucket.
 */
interface Penalis_Media_Storage_Client {

	/**
	 * Test read connectivity to the configured bucket.
	 *
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function test_connection(): array;

	/**
	 * Check whether an object exists in the bucket.
	 *
	 * @param string $object_key Full bucket object key.
	 * @return array{ok: bool, exists: bool, status: int, error: string}
	 */
	public function head_object( string $object_key ): array;

	/**
	 * Upload a single local file to the bucket.
	 *
	 * @param string $object_key   Full bucket object key.
	 * @param string $local_path   Absolute path to local file.
	 * @param string $content_type Optional MIME type override.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function put_object( string $object_key, string $local_path, string $content_type = '' ): array;

	/**
	 * Upload multiple local files to the bucket in parallel batches.
	 *
	 * @param array<int, array{key:string, path:string, content_type?:string}> $items       Upload items.
	 * @param int                                                              $concurrency Max concurrent transfers.
	 * @return array<string, array{ok: bool, status: int, error: string}>
	 */
	public function put_batch( array $items, int $concurrency = 6 ): array;

	/**
	 * Delete a single object from the bucket.
	 *
	 * @param string $object_key Full bucket object key.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function delete_object( string $object_key ): array;

	/**
	 * Delete multiple objects from the bucket in parallel batches.
	 *
	 * @param string[] $object_keys Full bucket object keys.
	 * @param int      $concurrency Max concurrent transfers.
	 * @return array<string, array{ok: bool, status: int, error: string}>
	 */
	public function delete_batch( array $object_keys, int $concurrency = 6 ): array;

	/**
	 * Download an object from the bucket to a local file path.
	 *
	 * @param string $object_key Full bucket object key.
	 * @param string $local_path Destination absolute local path.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function get_object_to_file( string $object_key, string $local_path ): array;
}

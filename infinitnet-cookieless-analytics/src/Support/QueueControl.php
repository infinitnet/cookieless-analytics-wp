<?php
/**
 * Write side of the order queue for the admin.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Implemented by the order module's queue control and registered with `Plugin::provide_queue_control()`, next to the
 * read only `QueueFigures`. The settings page reads it through `Plugin::queue_control()`, which is null while no
 * queue exists (no WooCommerce), and then shows no queue buttons.
 *
 * The two buttons of the Status tab post to `admin-post.php` with the actions below (nonce action equal to the
 * action name, capability `manage_options`). The order module answers them and redirects to the Status tab with
 * `RESULT_ARG` set to `test_ok`, `test_failed`, `not_ready` or `retried_<n>`.
 */
interface QueueControl {

	/** Action of the "Send test" button: one keyed call that stores nothing; a pass resumes a paused queue. */
	public const SEND_TEST_ACTION = 'cawp_send_test';

	/** Action of the "Retry failed" button. */
	public const RETRY_ACTION = 'cawp_retry_failed';

	/** Query argument that carries the result back to the Status tab. */
	public const RESULT_ARG = 'cawp_queue';

	/**
	 * Puts failed rows back in the queue and schedules a run.
	 *
	 * @return int Rows put back.
	 */
	public function retry_failed(): int;

	/**
	 * Ends a pause and schedules a run.
	 */
	public function resume(): void;

	/**
	 * While the queue is paused: runs the "Send test" key check and resumes on a pass. Does nothing otherwise.
	 *
	 * @return bool Whether the queue runs now.
	 */
	public function probe(): bool;

	/**
	 * Result of the last "Send test": a code (`ok`, `test_stored`, an HTTP status or an error kind) and its time.
	 *
	 * @return array{code: string, at: int}|null Null before the first test.
	 */
	public function last_test(): ?array;
}

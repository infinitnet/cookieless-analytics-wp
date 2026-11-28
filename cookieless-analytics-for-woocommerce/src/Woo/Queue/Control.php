<?php
/**
 * Figures and actions of the queue for the admin.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentClient;
use Infinitnet\CookielessAnalyticsWP\Engine\AgentResult;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\QueueControl;
use Infinitnet\CookielessAnalyticsWP\Support\QueueFigures;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

/**
 * The read side (`Support\QueueFigures`, registered with `Plugin::provide_queue_figures()`) and the write side
 * (`Support\QueueControl`, registered with `Plugin::provide_queue_control()`) the status panel needs: "Retry
 * failed", the resume after a successful "Send test" (also run by "Test connection" while the queue is paused)
 * and the last test result. The order module answers the two
 * buttons on `admin-post.php` (see `Orders\Boot`).
 */
final class Control implements QueueFigures, QueueControl {

	/**
	 * Outbox.
	 *
	 * @var OutboxStore
	 */
	private OutboxStore $outbox;

	/**
	 * Queue state.
	 *
	 * @var QueueState
	 */
	private QueueState $state;

	/**
	 * Scheduling.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Keyed client.
	 *
	 * @var AgentClient
	 */
	private AgentClient $client;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param OutboxStore $outbox    Outbox.
	 * @param QueueState  $state     Queue state.
	 * @param Scheduler   $scheduler Scheduling.
	 * @param AgentClient $client    Keyed client.
	 * @param Clock       $clock     Time source.
	 */
	public function __construct( OutboxStore $outbox, QueueState $state, Scheduler $scheduler, AgentClient $client, Clock $clock ) {
		$this->outbox    = $outbox;
		$this->state     = $state;
		$this->scheduler = $scheduler;
		$this->client    = $client;
		$this->clock     = $clock;
	}

	/**
	 * A current snapshot for the status panel.
	 *
	 * @return QueueStats
	 */
	public function figures(): QueueStats {
		$now    = $this->clock->now();
		$error  = $this->state->last_error();
		$counts = $this->state->purchase_counts( $now );
		return new QueueStats( $this->outbox->counts(), $this->outbox->oldest_waiting(), $error['code'], $error['at'], $this->state->paused(), $counts['unattributed'], $counts['reported'], $this->outbox->count_skipped( 'unlisted_currency' ) );
	}

	/**
	 * Puts failed rows back in the queue and schedules a run.
	 *
	 * @return int Rows put back.
	 */
	public function retry_failed(): int {
		$now   = $this->clock->now();
		$moved = $this->outbox->retry_failed( $now );
		if ( $moved > 0 && ! $this->state->paused() ) {
			$this->scheduler->flush_at( $now );
		}
		return $moved;
	}

	/**
	 * Ends a pause and schedules a run.
	 */
	public function resume(): void {
		$this->state->resume();
		$this->scheduler->flush_at( $this->clock->now() );
	}

	/**
	 * The "Send test" call. A pass resumes a paused queue.
	 *
	 * @return AgentResult
	 */
	public function send_test(): AgentResult {
		$result = $this->client->send_test();
		$now    = $this->clock->now();
		if ( $result->test_passed() ) {
			$this->state->record_test( 'ok', $now );
			$this->resume();
			return $result;
		}
		$this->state->record_test( self::test_code( $result ), $now );
		return $result;
	}

	/**
	 * Resumes a paused queue when the engine passes the key check (the "Send test" call). "Test connection" calls
	 * it after a passing API key step.
	 *
	 * @return bool Whether the queue runs now.
	 */
	public function probe(): bool {
		if ( ! $this->state->paused() ) {
			return true;
		}
		return $this->send_test()->test_passed();
	}

	/**
	 * The code a failed "Send test" is recorded with.
	 *
	 * @param AgentResult $result Answer.
	 * @return string
	 */
	public static function test_code( AgentResult $result ): string {
		return $result->is_ok() ? 'test_stored' : ( '' === $result->code ? $result->kind : $result->code );
	}

	/**
	 * Result of the last "Send test".
	 *
	 * @return array{code: string, at: int}|null
	 */
	public function last_test(): ?array {
		return $this->state->last_test();
	}
}

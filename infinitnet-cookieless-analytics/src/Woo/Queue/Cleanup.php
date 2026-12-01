<?php
/**
 * Daily cleanup of the outbox.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;

/**
 * The `cawp_cleanup` action: sent and skipped rows go after 30 days, failed rows after 90 (the durable record is
 * the reported state on the order); session ids go 24 hours after the page reported them; held rows that waited
 * 7 days are skipped; an expired runner lock is removed.
 */
final class Cleanup {

	/**
	 * Outbox.
	 *
	 * @var OutboxStore
	 */
	private OutboxStore $outbox;

	/**
	 * Locks.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param OutboxStore $outbox Outbox.
	 * @param Lock        $lock   Locks.
	 * @param Clock       $clock  Time source.
	 */
	public function __construct( OutboxStore $outbox, Lock $lock, Clock $clock ) {
		$this->outbox = $outbox;
		$this->lock   = $lock;
		$this->clock  = $clock;
	}

	/**
	 * One cleanup. Hook callback of `cawp_cleanup`.
	 *
	 * @return array<string, int> Rows changed per step.
	 */
	public function run(): array {
		$now = $this->clock->now();
		return array(
			'sent'    => $this->outbox->purge( Row::SENT, $now - Limits::SENT_ROW_TTL ),
			'skipped' => $this->outbox->purge( Row::SKIPPED, $now - Limits::SENT_ROW_TTL ),
			'failed'  => $this->outbox->purge( Row::FAILED, $now - Limits::FAILED_ROW_TTL ),
			'sids'    => $this->outbox->expire_sids( Runner::sid_cutoff( $now ) ),
			'held'    => $this->outbox->skip_held( $now - Limits::RETRY_GIVE_UP, $now ),
			'lock'    => $this->lock->clear_expired( Runner::LOCK ) ? 1 : 0,
		);
	}
}

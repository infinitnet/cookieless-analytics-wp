<?php
/**
 * The session record the sync endpoint writes and the order lane reads.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use PHPUnit\Framework\TestCase;

final class AttributionTest extends TestCase {

	private const SID = 'abcdefghij0123456789';
	private const NOW = 1800000000;

	public function test_empty_record(): void {
		$record = Attribution::from_array( 'nonsense' );
		self::assertSame( '', $record->sid );
		self::assertNull( $record->off );
		self::assertFalse( $record->objected() );
		self::assertSame( '', $record->valid_sid( self::NOW ) );
		self::assertSame( Attribution::KEY, 'cawp_sid' );
	}

	public function test_sid_round_trip(): void {
		$record = ( new Attribution() )->with_sid( self::SID, false, true, self::NOW );
		$again  = Attribution::from_array( $record->to_array() );
		self::assertSame(
			array(
				'sid'    => self::SID,
				'sid_at' => self::NOW,
				'off'    => false,
				'gpc'    => false,
				'dnt'    => true,
				'at'     => self::NOW,
			),
			$again->to_array()
		);
		self::assertSame( self::SID, $again->valid_sid( self::NOW + 10 ) );
	}

	public function test_invalid_sid_is_not_kept(): void {
		foreach ( array( 'ABCDEFGHIJ0123456789', 'abc', self::SID . "\n", self::SID . 'x' ) as $bad ) {
			self::assertSame( '', ( new Attribution() )->with_sid( $bad, false, false, self::NOW )->sid, $bad );
		}
	}

	public function test_sid_expires_after_one_day(): void {
		$record = ( new Attribution() )->with_sid( self::SID, false, false, self::NOW );
		self::assertSame( self::SID, $record->valid_sid( self::NOW + 86399 ) );
		self::assertSame( '', $record->valid_sid( self::NOW + 86400 ) );
		self::assertSame( self::SID, $record->valid_sid( self::NOW - 60 ), 'a small clock step back is tolerated' );
		self::assertSame( '', $record->valid_sid( self::NOW - 61 ), 'an id from the future is not' );
	}

	public function test_objection_drops_the_sid(): void {
		$record = ( new Attribution() )->with_sid( self::SID, false, false, self::NOW )->with_objection( false, false, self::NOW + 5 );
		self::assertSame( '', $record->sid );
		self::assertSame( 0, $record->sid_at );
		self::assertTrue( $record->off );
		self::assertTrue( $record->objected() );
		$stored = Attribution::from_array( array( 'sid' => self::SID, 'sid_at' => self::NOW, 'off' => true ) );
		self::assertSame( '', $stored->sid, 'a stored record never keeps an id next to an objection' );
		self::assertSame( 0, $stored->sid_at );
		self::assertSame( '', $stored->valid_sid( self::NOW ) );
	}

	public function test_signals_keep_the_reported_state(): void {
		$record = ( new Attribution() )->with_sid( self::SID, false, false, self::NOW )->with_signals( true, false, self::NOW + 5 );
		self::assertSame( self::SID, $record->sid );
		self::assertSame( self::NOW, $record->sid_at );
		self::assertFalse( $record->off );
		self::assertTrue( $record->gpc );
		self::assertSame( self::NOW + 5, $record->at );
	}

	public function test_reported_flag_wins_over_gpc(): void {
		self::assertFalse( ( new Attribution( self::SID, self::NOW, false, true ) )->objected(), 'the page applied the engine signal setting and was counted' );
		self::assertTrue( ( new Attribution( '', 0, null, true ) )->objected(), 'no flag reported: Sec-GPC counts' );
		self::assertFalse( ( new Attribution( '', 0, null, false, true ) )->objected(), 'DNT alone is not an objection' );
		self::assertTrue( ( new Attribution( '', 0, true, false ) )->objected() );
		self::assertSame( '', ( new Attribution( self::SID, self::NOW, null, true ) )->valid_sid( self::NOW ), 'no id for a visitor who objected' );
	}

	public function test_from_array_ignores_wrong_types(): void {
		$record = Attribution::from_array( array( 'sid' => 5, 'sid_at' => '1', 'off' => 'yes', 'gpc' => 1, 'dnt' => 'true', 'at' => 2.5 ) );
		self::assertSame( array( 'sid' => '', 'sid_at' => 0, 'off' => null, 'gpc' => false, 'dnt' => false, 'at' => 0 ), $record->to_array() );
	}

	public function test_from_session_reads_the_key(): void {
		$session = new ArraySession();
		$session->set( Attribution::KEY, ( new Attribution() )->with_sid( self::SID, false, false, self::NOW )->to_array() );
		self::assertSame( self::SID, Attribution::from_session( $session )->sid );
		self::assertSame( '', Attribution::from_session( null )->sid );
		self::assertSame( '', Attribution::from_session( new \stdClass() )->sid );
	}
}

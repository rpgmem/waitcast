<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use RuntimeException;
use WaitCast\Bookings\Sources;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketNotices;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * A booking whose person never came is told to its source once, when the
 * day is closed (#488).
 *
 * @covers \WaitCast\Bookings\Sources
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketNotices
 */
final class BookingNoShowTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const PAST = '2026-12-06';

	/**
	 * The references each source was told, `<source>:<ref>`.
	 *
	 * @var list<string>
	 */
	public static array $told = array();

	/**
	 * Whether the next `absent()` call starts a second run of the daily job
	 * from inside the first, as an overlapping cron spawn would (#709).
	 */
	public static bool $overlap = false;

	public function set_up(): void {
		parent::set_up();
		self::$told    = array();
		self::$overlap = false;
		Sources::reset();
		remove_all_actions( Sources::ACTION );
		add_action( Sources::ACTION, array( self::class, 'register' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_all_actions( Sources::ACTION );
		Sources::reset();
		parent::tear_down();
	}

	/**
	 * A source that hears no-shows, one that registered none, and one that
	 * throws.
	 *
	 * @param Sources $sources The registry.
	 * @param int     $api     The contract's version.
	 */
	public static function register( Sources $sources, int $api ): void {
		$base = array(
			'calendars' => static fn(): array => array( '7' => 'Enrolment' ),
			'resolve'   => static fn(): mixed => null,
			'attended'  => static function ( string $ref ): void {
				self::$told[] = 'attended:' . $ref;
			},
		);
		$sources->add(
			'fake',
			$base + array(
				'label'  => 'Fake',
				'absent' => static function ( string $ref ): void {
					self::$told[] = 'fake:' . $ref;
					if ( self::$overlap ) {
						self::$overlap = false;
						DailyJob::run( self::NOW );
					}
				},
			)
		);
		$sources->add( 'silent', $base + array( 'label' => 'Silent' ) );
		$sources->add(
			'broken',
			$base + array(
				'label'  => 'Broken',
				'absent' => static function (): void {
					throw new RuntimeException( 'down' );
				},
			)
		);
	}

	/**
	 * A ticket row as it stands at the end of its day.
	 *
	 * @param string      $status     The status.
	 * @param string      $source_ref `<source>:<ref>`, or empty for a walk-in.
	 * @param string      $day        The day.
	 * @param string|null $source     The source, or null to follow the reference.
	 */
	private function ticket( string $status, string $source_ref, string $day = self::PAST, ?string $source = null ): int {
		static $number = 0;
		++$number;
		$id = Tickets::insert(
			array(
				'location_id'    => 1,
				'queue_id'       => 1,
				'service_id'     => 1,
				'day'            => $day,
				'number'         => $number,
				'code'           => 'A' . $number,
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => $status,
				'name_encrypted' => 'v1:fake',
				'name_hash'      => str_repeat( 'a', 64 ),
				'source'         => $source ?? ( '' === $source_ref ? TicketService::SOURCE_ISSUER : TicketService::SOURCE_BOOKING ),
				'source_ref'     => $source_ref,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $number ),
				'issued_at'      => 1000,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	public function test_a_booking_that_ended_absent_or_unattended_with_none_finished_is_told_once(): void {
		$absent = $this->ticket( TicketService::STATUS_ABSENT, 'fake:10' );
		$this->ticket( TicketService::STATUS_ISSUED, 'fake:11' );
		$this->ticket( TicketService::STATUS_CALLED, 'fake:12' );
		// Absent, then a second ticket the same day that was finished.
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:13' );
		$this->ticket( TicketService::STATUS_FINISHED, 'fake:13' );
		// Two tickets of one booking, both left: told once.
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:14' );
		$this->ticket( TicketService::STATUS_UNATTENDED, 'fake:14' );
		$this->ticket( TicketService::STATUS_FINISHED, 'fake:15' );
		$this->ticket( TicketService::STATUS_ABSENT, '' );
		// Only a booking's ticket is a booking, whatever its reference reads.
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:17', self::PAST, TicketService::SOURCE_ISSUER );
		$today = $this->ticket( TicketService::STATUS_ABSENT, 'fake:16', '2026-12-07' );

		$result = DailyJob::run( self::NOW );

		self::assertSame( array( 'fake:10', 'fake:11', 'fake:12', 'fake:14' ), self::$told );
		self::assertSame( 4, $result['noshows'] );
		self::assertTrue( Tickets::find( $absent )['noshow_sent'] ?? false );
		self::assertFalse( Tickets::find( $today )['noshow_sent'] ?? true, 'Today is still open: the person may come back.' );

		self::$told = array();
		self::assertSame( 0, DailyJob::run( self::NOW )['noshows'] );
		self::assertSame( array(), self::$told, 'A booking is told once.' );
	}

	public function test_a_source_without_absent_a_failing_one_and_an_unknown_one_are_left_alone(): void {
		$silent  = $this->ticket( TicketService::STATUS_ABSENT, 'silent:20' );
		$broken  = $this->ticket( TicketService::STATUS_ABSENT, 'broken:21' );
		$unknown = $this->ticket( TicketService::STATUS_ABSENT, 'gone:22' );
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:23' );

		$result = DailyJob::run( self::NOW );

		self::assertSame( array( 'fake:23' ), self::$told, 'A throwing source does not stop the others.' );
		self::assertSame( 4, $result['noshows'] );
		foreach ( array( $silent, $broken, $unknown ) as $id ) {
			self::assertTrue( Tickets::find( $id )['noshow_sent'] ?? false, 'Marked anyway, so the night does not ask again.' );
		}
		self::assertSame( TicketService::STATUS_ABSENT, Tickets::find( $silent )['status'] ?? null );
	}

	public function test_absent_reaches_only_a_reference_a_source_owns(): void {
		Sources::absent( 'fake:30' );
		Sources::absent( 'nosuch:1' );
		Sources::absent( 'no-separator' );
		Sources::absent( 'fake:bad ref!' );
		Sources::absent( 'silent:31' );
		self::assertSame( array( 'fake:30' ), self::$told );
		self::assertNull( Sources::get( 'silent' )['absent'] ?? null );
	}

	public function test_overlapping_runs_tell_each_booking_once(): void {
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:40' );
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:41' );
		$this->ticket( TicketService::STATUS_UNATTENDED, 'fake:42' );
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:42' );

		// The first run's first report starts a second run, which reads the
		// bookings the first has listed but not yet marked.
		self::$overlap = true;
		$result        = DailyJob::run( self::NOW );

		$told = self::$told;
		sort( $told );
		self::assertSame( array( 'fake:40', 'fake:41', 'fake:42' ), $told, 'Each booking is told once, by whichever run marked it.' );
		self::assertSame( 1, $result['noshows'], 'The outer run told only the booking it claimed.' );
	}

	public function test_the_mark_is_a_claim_only_the_first_call_wins(): void {
		$this->ticket( TicketService::STATUS_ABSENT, 'fake:50' );
		$this->ticket( TicketService::STATUS_UNATTENDED, 'fake:50' );

		self::assertTrue( TicketNotices::markNoShowSent( 'fake:50', self::PAST ) );
		self::assertFalse( TicketNotices::markNoShowSent( 'fake:50', self::PAST ), 'Already marked: nobody else tells the source.' );
		self::assertFalse( TicketNotices::markNoShowSent( 'fake:51', self::PAST ), 'No ticket, nothing claimed.' );
	}
}

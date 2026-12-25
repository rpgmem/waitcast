<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Sequences;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketEvents;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * The daily job closes past days, keeps their figures and deletes tickets
 * past the retention.
 *
 * @covers \WaitCast\Queue\DailyJob
 */
final class DailyJobTest extends WP_UnitTestCase {

	use HearsTicketEvents;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	/**
	 * A ticket row written as it would stand at the end of its life.
	 *
	 * @param string               $day     The day.
	 * @param string               $status  The status.
	 * @param array<string, mixed> $columns Times and ids to override.
	 */
	private function ticket( string $day, string $status, array $columns = array() ): int {
		static $number = 0;
		++$number;
		$id = Tickets::insert(
			$columns + array(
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
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $number ),
				'issued_at'      => 1000,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * The figures of a day, location and service.
	 *
	 * @param string $day     The day.
	 * @param int    $service Service id.
	 * @return array<string, string>|null
	 */
	private function stats( string $day, int $service = 1 ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE day = %s AND location_id = 1 AND service_id = %d', Schema::table( Schema::DAILY_STATS ), $day, $service ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public function test_a_past_day_is_closed_and_consolidated(): void {
		$day = '2026-12-06';
		$this->ticket( $day, TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360 ) );
		$this->ticket( $day, TicketService::STATUS_ABSENT, array( 'called_at' => 1120 ) );
		$left   = $this->ticket( $day, TicketService::STATUS_ISSUED );
		$called = $this->ticket( $day, TicketService::STATUS_CALLED, array( 'called_at' => 1030 ) );
		$other  = $this->ticket( $day, TicketService::STATUS_FINISHED, array( 'service_id' => 2, 'called_at' => 1010, 'finished_at' => 1020 ) );
		$today  = $this->ticket( '2026-12-07', TicketService::STATUS_ISSUED );

		$result = DailyJob::run( self::NOW );

		self::assertSame( 2, $result['unattended'] );
		self::assertSame( TicketService::STATUS_UNATTENDED, Tickets::find( $left )['status'] ?? null );
		self::assertSame( TicketService::STATUS_UNATTENDED, Tickets::find( $called )['status'] ?? null, 'Called and never finished counts as unattended.' );
		self::assertSame( TicketService::STATUS_ISSUED, Tickets::find( $today )['status'] ?? null, 'Today is still open.' );
		self::assertNotNull( Tickets::find( $other ) );

		self::assertSame(
			array(
				'day'             => $day,
				'location_id'     => '1',
				'service_id'      => '1',
				'issued'          => '4',
				'served'          => '1',
				'absent'          => '1',
				'unattended'      => '2',
				'wait_seconds'    => '210',
				'wait_count'      => '3',
				'service_seconds' => '300',
				'service_count'   => '1',
				'within_target'   => '3',
				'returned'        => '0',
				'carried'         => '0',
				'reclassified'    => '0',
				'wait_hist'       => '1',
				'wait_h0'         => '3',
				'wait_h1'         => '0',
				'wait_h2'         => '0',
				'wait_h3'         => '0',
				'wait_h4'         => '0',
				'wait_h5'         => '0',
				'wait_h6'         => '0',
				'wait_h7'         => '0',
				'wait_h8'         => '0',
				'wait_h9'         => '0',
			),
			$this->stats( $day )
		);
		self::assertSame( '1', $this->stats( $day, 2 )['served'] ?? null, 'One row per service.' );
		self::assertNull( $this->stats( '2026-12-07' ), 'Today is not consolidated yet.' );
	}

	public function test_a_reclassified_ticket_counts_as_reclassified_and_by_its_real_outcome(): void {
		$day = '2026-12-06';
		$this->ticket( $day, TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360, 'reclassified' => 1 ) );
		$this->ticket( $day, TicketService::STATUS_ABSENT, array( 'called_at' => 1060, 'reclassified' => 1 ) );
		$this->ticket( $day, TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360 ) );

		DailyJob::run( self::NOW );

		$stats = $this->stats( $day );
		self::assertSame( array( '3', '2', '1', '2' ), array( $stats['issued'] ?? null, $stats['served'] ?? null, $stats['absent'] ?? null, $stats['reclassified'] ?? null ), 'Reclassifying is counted beside the outcome, never instead of it (#514).' );
	}

	public function test_a_listener_hears_each_ticket_the_night_leaves_unattended_with_the_status_it_left(): void {
		$day    = '2026-12-06';
		$left   = $this->ticket( $day, TicketService::STATUS_ISSUED );
		$called = $this->ticket( $day, TicketService::STATUS_CALLED, array( 'called_at' => 1030 ) );
		$this->ticket( $day, TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360 ) );
		$this->ticket( '2026-12-07', TicketService::STATUS_ISSUED );
		$this->listen();

		DailyJob::run( self::NOW );

		$heard = array_map( static fn ( array $event ): array => array( $event['ticket']['id'], $event['action'], $event['from'], $event['ticket']['status'] ), $this->heard );
		self::assertSame(
			array(
				array( $left, TicketEvents::UNATTENDED, TicketService::STATUS_ISSUED, TicketService::STATUS_UNATTENDED ),
				array( $called, TicketEvents::UNATTENDED, TicketService::STATUS_CALLED, TicketService::STATUS_UNATTENDED ),
			),
			$heard
		);
		self::assertArrayNotHasKey( 'name_encrypted', $this->heard[0]['ticket'] );

		$this->heard = array();
		DailyJob::run( self::NOW );
		self::assertSame( array(), $this->heard, 'A ticket already left unattended is not told again.' );
	}

	public function test_running_again_changes_nothing(): void {
		$this->ticket( '2026-12-06', TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360 ) );
		DailyJob::run( self::NOW );
		$first = $this->stats( '2026-12-06' );

		$again = DailyJob::run( self::NOW );

		self::assertSame( 0, $again['unattended'] );
		self::assertSame( 0, $again['deleted'] );
		self::assertSame( $first, $this->stats( '2026-12-06' ) );
	}

	public function test_the_figures_hold_no_personal_data(): void {
		global $wpdb;
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( Schema::DAILY_STATS ) ) );
		self::assertSame( array( 'day', 'location_id', 'service_id', 'issued', 'served', 'absent', 'unattended', 'wait_seconds', 'wait_count', 'service_seconds', 'service_count', 'within_target', 'returned', 'carried', 'reclassified', 'wait_hist', 'wait_h0', 'wait_h1', 'wait_h2', 'wait_h3', 'wait_h4', 'wait_h5', 'wait_h6', 'wait_h7', 'wait_h8', 'wait_h9' ), $columns, 'Counts and seconds only: the wait bands are counts too.' );

		// The operator's account id is staff's, never a ticket's (#206).
		$expected = array(
			Schema::HOURLY_STATS   => array( 'day', 'location_id', 'service_id', 'hour', 'issued', 'served', 'absent', 'wait_seconds', 'wait_count', 'within_target', 'returned', 'carried' ),
			Schema::OPERATOR_STATS => array( 'day', 'location_id', 'user_id', 'desk_id', 'service_id', 'called', 'served', 'absent', 'service_seconds', 'service_count' ),
			Schema::PAUSE_STATS    => array( 'day', 'location_id', 'user_id', 'desk_id', 'reason', 'reason_label', 'pauses', 'seconds' ),
			// The reason is a staff choice from a closed list, never free text (#741).
			Schema::FORWARD_STATS  => array( 'day', 'location_id', 'from_service_id', 'service_id', 'reason', 'reason_label', 'forwards' ),
		);
		foreach ( $expected as $table => $list ) {
			self::assertSame( $list, $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( $table ) ) ), $table );
		}
	}

	public function test_tickets_past_the_retention_go_and_their_figures_stay(): void {
		$gone = $this->ticket( '2026-11-06', TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360 ) );
		$kept = $this->ticket( '2026-11-07', TicketService::STATUS_FINISHED, array( 'called_at' => 1060, 'finished_at' => 1360 ) );

		$result = DailyJob::run( self::NOW );

		self::assertSame( 1, $result['deleted'] );
		self::assertNull( Tickets::find( $gone ), 'Thirty-one days old.' );
		self::assertNotNull( Tickets::find( $kept ), 'Thirty days old.' );
		self::assertSame( '1', $this->stats( '2026-11-06' )['served'] ?? null, 'Consolidated before it was deleted, even on a first run.' );
	}

	public function test_a_long_backlog_is_deleted_in_batches(): void {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= 1001; $i++ ) {
			$values[] = $wpdb->prepare( "(1, 1, 1, '2026-10-01', %d, %s, 'general', 'finished', '', '', 'issuer', %s, 1000)", $i, 'A' . $i, hash( 'sha256', 'fake-backlog-' . $i ) );
		}
		$wpdb->query( 'INSERT INTO ' . Schema::table( Schema::TICKETS ) . ' (location_id, queue_id, service_id, day, number, code, type, status, name_encrypted, name_hash, source, token_hash, issued_at) VALUES ' . implode( ',', $values ) );

		self::assertSame( 1001, DailyJob::run( self::NOW )['deleted'] );
		self::assertSame( '1001', $this->stats( '2026-10-01' )['issued'] ?? null );
	}

	public function test_past_counters_are_dropped_and_todays_kept(): void {
		global $wpdb;
		Sequences::next( 1, '2026-12-06' );
		Sequences::next( 1, '2026-12-07' );

		DailyJob::run( self::NOW );

		self::assertSame( array( '2026-12-07' ), $wpdb->get_col( $wpdb->prepare( 'SELECT day FROM %i', Schema::table( Schema::SEQUENCES ) ) ) );
	}

	public function test_the_day_follows_the_site_timezone(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		// 02:00 UTC on the 7th is still the 6th, 23:00, in São Paulo.
		$late = $this->ticket( '2026-12-06', TicketService::STATUS_ISSUED );
		DailyJob::run( (int) strtotime( '2026-12-07 02:00:00 UTC' ) );
		update_option( 'timezone_string', '' );

		self::assertSame( TicketService::STATUS_ISSUED, Tickets::find( $late )['status'] ?? null );
	}

	public function test_the_job_is_scheduled_once_after_midnight_and_cleared(): void {
		DailyJob::unschedule();
		remove_all_actions( 'init' );
		DailyJob::register();
		self::assertSame( 10, has_action( DailyJob::HOOK, array( DailyJob::class, 'handle' ) ) );
		self::assertSame( 10, has_action( 'init', array( DailyJob::class, 'schedule' ) ) );

		DailyJob::schedule();
		DailyJob::schedule();
		$next = wp_next_scheduled( DailyJob::HOOK );
		self::assertIsInt( $next );
		self::assertSame( '00:15', wp_date( 'H:i', $next ) );
		self::assertGreaterThan( time(), $next );
		self::assertSame( 'daily', wp_get_schedule( DailyJob::HOOK ) );
		self::assertCount( 1, array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ DailyJob::HOOK ] ) ) );

		DailyJob::unschedule();
		self::assertFalse( wp_next_scheduled( DailyJob::HOOK ) );
	}

	public function test_the_cron_callback_runs_the_job_now(): void {
		$old = $this->ticket( gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), TicketService::STATUS_ISSUED );
		do_action( DailyJob::HOOK );
		self::assertSame( TicketService::STATUS_UNATTENDED, Tickets::find( $old )['status'] ?? null );
	}

	public function test_a_device_revoked_more_than_thirty_days_ago_is_deleted_and_no_other(): void {
		global $wpdb;
		$table = Schema::table( Schema::DEVICES );
		$make  = static function ( string $hash, ?int $revoked_at ) use ( $wpdb, $table ): int {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture row in the plugin's own table.
				$table,
				array(
					'location_id' => 1,
					'kind'        => 'panel',
					'label'       => $hash,
					'token_hash'  => str_repeat( $hash, 64 ),
					'rotated_at'  => self::NOW,
					'paired_at'   => self::NOW,
					'revoked_at'  => $revoked_at,
				)
			);
			return (int) $wpdb->insert_id;
		};
		$cutoff  = self::NOW - DailyJob::REVOKED_DAYS * DAY_IN_SECONDS;
		$old     = $make( 'a', $cutoff );
		$recent  = $make( 'b', $cutoff + 1 );
		$active  = $make( 'c', null );
		$result  = DailyJob::run( self::NOW );
		$present = static fn( int $id ): bool => null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the fixture back.

		self::assertSame( 1, $result['devices'] );
		self::assertFalse( $present( $old ) );
		self::assertTrue( $present( $recent ) );
		self::assertTrue( $present( $active ) );
		self::assertSame( 0, DailyJob::run( self::NOW )['devices'] );
		self::assertSame( $cutoff + DailyJob::REVOKED_DAYS * DAY_IN_SECONDS, DailyJob::revokedUntil( $cutoff ) );
	}

	public function test_a_device_not_seen_for_the_set_days_is_revoked_automatically(): void {
		global $wpdb;
		$table = Schema::table( Schema::DEVICES );
		$make  = static function ( string $hash, ?int $seen, int $paired, ?int $revoked_at = null ) use ( $wpdb, $table ): int {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture row in the plugin's own table.
				$table,
				array(
					'location_id'  => 1,
					'kind'         => 'issuer',
					'label'        => $hash,
					'token_hash'   => str_repeat( $hash, 64 ),
					'rotated_at'   => $paired,
					'paired_at'    => $paired,
					'last_seen_at' => $seen,
					'revoked_at'   => $revoked_at,
					'revoked_by'   => null === $revoked_at ? null : 5,
				)
			);
			return (int) $wpdb->insert_id;
		};
		$row = static fn( int $id ): array => (array) $wpdb->get_row( $wpdb->prepare( 'SELECT revoked_at, revoked_by FROM %i WHERE id = %d', $table, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the fixture back.

		Settings::update( array( 'revoke_idle' => 3 ) );
		$limit   = self::NOW - 3 * DAY_IN_SECONDS;
		$idle    = $make( 'd', $limit, $limit - DAY_IN_SECONDS );
		$never   = $make( 'e', null, $limit );
		$seen    = $make( 'f', $limit + 1, $limit - DAY_IN_SECONDS );
		$fresh   = $make( 'g', null, $limit + 1 );
		$revoked = $make( 'h', $limit - DAY_IN_SECONDS, $limit - DAY_IN_SECONDS, self::NOW - DAY_IN_SECONDS );

		$result = DailyJob::run( self::NOW );
		self::assertSame( 2, $result['idle'] );
		foreach ( array( $idle, $never ) as $id ) {
			self::assertSame( (string) self::NOW, $row( $id )['revoked_at'] );
			self::assertNull( $row( $id )['revoked_by'] );
		}
		self::assertNull( $row( $seen )['revoked_at'] );
		self::assertNull( $row( $fresh )['revoked_at'] );
		self::assertSame( (string) ( self::NOW - DAY_IN_SECONDS ), $row( $revoked )['revoked_at'], 'An earlier revocation keeps its moment and revoker.' );
		self::assertSame( '5', $row( $revoked )['revoked_by'] );
		self::assertSame( 0, DailyJob::run( self::NOW )['idle'] );
	}

	public function test_a_desk_left_open_on_an_earlier_day_is_closed(): void {
		$midnight  = ( new \DateTimeImmutable( '@' . self::NOW ) )->setTimezone( wp_timezone() )->setTime( 0, 0 )->getTimestamp();
		$location  = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$desk      = static fn( int $opened ): int => (int) Desks::insert(
			array(
				'location_id' => $location,
				'label'       => 'Desk',
				'is_open'     => true,
				'opened_by'   => 7,
				'opened_at'   => $opened,
			)
		);
		$yesterday = $desk( $midnight - 60 );
		$today     = $desk( $midnight + 60 );

		self::assertSame( 1, DailyJob::run( self::NOW )['desks_closed'] );
		self::assertFalse( Desks::find( $yesterday )['is_open'] ?? true, 'A shift nobody ended lapses with its day (#209).' );
		self::assertTrue( Desks::find( $today )['is_open'] ?? false );
		self::assertSame( 0, DailyJob::run( self::NOW )['desks_closed'] );
	}
}

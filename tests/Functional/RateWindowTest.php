<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Security\RateWindow;
use WP_UnitTestCase;

/**
 * The attempt limits' counter (#703): a window that opens at the first
 * attempt and does not move, counted in the one statement that adds to it.
 *
 * @covers \WaitCast\Security\RateWindow
 */
final class RateWindowTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	public function test_each_attempt_adds_one_in_its_window(): void {
		self::assertSame( 1, RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW ) );
		self::assertSame( 2, RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW + 10 ) );
		self::assertSame( 3, RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW + 59 ) );
		self::assertSame( 3, RateWindow::count( RateWindow::ISSUE, '7', 60, self::NOW + 59 ), 'Reading adds nothing.' );
	}

	public function test_the_window_opens_at_the_first_attempt_and_does_not_move(): void {
		RateWindow::hit( RateWindow::BOOK, '7', 60, self::NOW );
		RateWindow::hit( RateWindow::BOOK, '7', 60, self::NOW + 50 );
		self::assertSame( 0, RateWindow::count( RateWindow::BOOK, '7', 60, self::NOW + 60 ), 'The window ends a minute after its first attempt, not its last.' );
		self::assertSame( 1, RateWindow::hit( RateWindow::BOOK, '7', 60, self::NOW + 60 ), 'An attempt after the window opens a new one.' );
		self::assertSame( 2, RateWindow::hit( RateWindow::BOOK, '7', 60, self::NOW + 119 ) );
		self::assertSame( 1, RateWindow::hit( RateWindow::BOOK, '7', 60, self::NOW + 120 ) );
	}

	public function test_scopes_and_subjects_are_counted_apart(): void {
		RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW );
		RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW );
		self::assertSame( 1, RateWindow::hit( RateWindow::ISSUE, '8', 60, self::NOW ) );
		self::assertSame( 1, RateWindow::hit( RateWindow::LOOKUP, '7', 60, self::NOW ) );
		self::assertSame( 0, RateWindow::count( RateWindow::PAIRING, '7', 60, self::NOW ) );
	}

	public function test_the_count_is_decided_by_the_statement_that_adds_to_it(): void {
		RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW );
		$queries = array();
		$watch   = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $watch );
		$hits = RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW + 1 );
		remove_filter( 'query', $watch );

		self::assertSame( 2, $hits );
		self::assertCount( 2, $queries, 'One write, then one read of what it wrote.' );
		self::assertStringStartsWith( 'INSERT INTO', ltrim( $queries[0] ), 'Nothing is read before the write: two requests reading the same count would both pass a limit.' );
		self::assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $queries[0] );
		self::assertStringStartsWith( 'SELECT', ltrim( $queries[1] ) );
	}

	public function test_an_attempt_another_request_wrote_is_counted(): void {
		RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW );
		global $wpdb;
		// Another request's attempt lands between this request's two.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a test standing in for a concurrent request.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1 WHERE scope = %s AND subject = %s', $wpdb->prefix . Schema::RATE_WINDOWS, RateWindow::ISSUE, '7' ) );
		self::assertSame( 3, RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW + 1 ) );
	}

	public function test_ended_windows_are_purged(): void {
		RateWindow::hit( RateWindow::ISSUE, 'old', 60, self::NOW );
		RateWindow::hit( RateWindow::PAIRING, 'open', 3600, self::NOW );

		self::assertSame( 1, RateWindow::purge( self::NOW + 60 ) );
		self::assertSame( 0, RateWindow::count( RateWindow::ISSUE, 'old', 60, self::NOW ) );
		self::assertSame( 1, RateWindow::count( RateWindow::PAIRING, 'open', 3600, self::NOW + 60 ) );
	}

	public function test_a_window_opened_again_is_kept_until_its_own_end(): void {
		RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW );
		RateWindow::hit( RateWindow::ISSUE, '7', 60, self::NOW + 90 );

		self::assertSame( 0, RateWindow::purge( self::NOW + 100 ), 'The new window ends at its own first attempt plus a minute.' );
		self::assertSame( 1, RateWindow::count( RateWindow::ISSUE, '7', 60, self::NOW + 100 ) );
	}
}

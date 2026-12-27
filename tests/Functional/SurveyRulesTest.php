<?php
/**
 * The survey at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Follow\Survey;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * What the survey (#967) answers at its edges: whether a ticket was rated,
 * read once and told apart from another ticket's answer; a comment cut to
 * its length with no space left at the cut; and the comments cleared only
 * once they are older than their days.
 *
 * @covers \WaitCast\Follow\Survey
 */
final class SurveyRulesTest extends WP_UnitTestCase {

	private const NOW = 1796637600;

	public function set_up(): void {
		parent::set_up();
		Settings::update( array( 'survey' => true ) );
	}

	/**
	 * A finished ticket as the follow page has it.
	 *
	 * @param int $id Its id.
	 * @return array<string, mixed>
	 */
	private static function ticket( int $id ): array {
		return array(
			'id'          => $id,
			'status'      => TicketService::STATUS_FINISHED,
			'day'         => '2026-12-07',
			'location_id' => 1,
			'service_id'  => 1,
			'desk_id'     => 0,
			'called_by'   => 0,
		);
	}

	public function test_whether_a_ticket_was_rated_is_read_once_and_is_its_own(): void {
		global $wpdb;
		self::assertTrue( Survey::rate( self::ticket( 9002 ), 5, '', self::NOW ) );
		self::assertFalse( Survey::rated( 9001 ) );
		$queries = $wpdb->num_queries;
		self::assertFalse( Survey::rated( 9001 ) );
		self::assertSame( $queries, $wpdb->num_queries, 'The answer is cached.' );
		self::assertTrue( Survey::rated( 9002 ), 'Another ticket\'s answer is its own.' );
	}

	public function test_a_comment_is_cut_with_no_space_left_at_the_cut(): void {
		$long = str_repeat( 'a', Survey::COMMENT_MAX - 1 ) . ' b';
		self::assertSame( str_repeat( 'a', Survey::COMMENT_MAX - 1 ), Survey::comment( $long ) );
	}

	public function test_comments_are_cleared_once_older_than_their_days(): void {
		global $wpdb;
		$table = Schema::table( Schema::RATINGS );
		foreach ( array( 1 => Survey::COMMENT_DAYS + 1, 2 => Survey::COMMENT_DAYS - 1 ) as $ticket => $days ) {
			$wpdb->insert(
				$table,
				array(
					'ticket_id'         => 9100 + $ticket,
					'day'               => '2026-09-01',
					'location_id'       => 1,
					'service_id'        => 1,
					'score'             => 4,
					'comment_encrypted' => 'fake-cipher',
					'created_at'        => self::NOW - $days * DAY_IN_SECONDS,
				)
			);
		}
		self::assertSame( 1, Survey::clearComments( self::NOW ) );
		self::assertSame( 'fake-cipher', $wpdb->get_var( $wpdb->prepare( 'SELECT comment_encrypted FROM %i WHERE ticket_id = %d', $table, 9102 ) ) );
	}
}

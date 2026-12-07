<?php
/**
 * The satisfaction survey on the follow page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Follow;

use WaitCast\Database\Schema;
use WaitCast\Privacy\Encryption;
use WaitCast\Push\LowScore;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_Error;

/**
 * A 1–5 score, with an optional comment, that the holder of a finished
 * ticket gives on the follow page (#221).
 *
 * One row per ticket in `waitcast_ratings`, tied to the day, the location,
 * the service, the desk and the operator who called the ticket, never to a
 * name. The row outlives the ticket, which the daily job deletes after
 * {@see \WaitCast\Queue\DailyJob::RETENTION_DAYS} days, so the scores keep
 * counting in the reports. The comment is free text a person may put a name
 * in, so it is stored encrypted and cleared after {@see COMMENT_DAYS} days.
 *
 * The follow token is the credential and is valid on the ticket's day only,
 * so a ticket can be rated until midnight, once. Asking is off until a manager
 * turns on {@see Settings::survey()}.
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class Survey {

	public const SCORE_MIN = 1;

	public const SCORE_MAX = 5;

	/**
	 * Characters a comment may hold.
	 */
	public const COMMENT_MAX = 500;

	/**
	 * Days a comment is kept; the score stays.
	 */
	public const COMMENT_DAYS = 90;

	/**
	 * What the follow page says about the survey: nothing to ask, a form to
	 * show, or a thank-you.
	 */
	public const STATE_NONE = '';
	public const STATE_OPEN = 'open';
	public const STATE_SENT = 'sent';

	/**
	 * The cache group of whether a ticket was rated.
	 */
	private const CACHE_GROUP = 'waitcast_ratings';

	/**
	 * What each score means, from the lowest, as the follow page shows it.
	 *
	 * @return array<int, string>
	 */
	public static function labels(): array {
		return array(
			1 => __( 'Very bad', 'waitcast' ),
			2 => __( 'Bad', 'waitcast' ),
			3 => __( 'Fair', 'waitcast' ),
			4 => __( 'Good', 'waitcast' ),
			5 => __( 'Very good', 'waitcast' ),
		);
	}

	/**
	 * The survey's state for a ticket.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 */
	public static function state( array $ticket ): string {
		if ( ! Settings::survey() || TicketService::STATUS_FINISHED !== $ticket['status'] ) {
			return self::STATE_NONE;
		}
		return self::rated( $ticket['id'] ) ? self::STATE_SENT : self::STATE_OPEN;
	}

	/**
	 * Record the score a ticket's holder gave.
	 *
	 * @param array<string, mixed> $ticket  The ticket, found by its token.
	 * @param int                  $score   1 to 5.
	 * @param string               $comment Plain text; may be empty.
	 * @param int                  $now     Unix UTC seconds.
	 * @phpstan-param Ticket $ticket
	 * @return true|WP_Error
	 */
	public static function rate( array $ticket, int $score, string $comment, int $now ): true|WP_Error {
		if ( ! Settings::survey() ) {
			return new WP_Error( 'waitcast_survey_off', __( 'This site does not ask for a score.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( TicketService::STATUS_FINISHED !== $ticket['status'] ) {
			return new WP_Error( 'waitcast_survey_not_done', __( 'A ticket can be rated once its service is finished.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $score < self::SCORE_MIN || $score > self::SCORE_MAX ) {
			/* translators: 1: the lowest score, 2: the highest. */
			return new WP_Error( 'waitcast_survey_score', sprintf( __( 'Choose a score from %1$d to %2$d.', 'waitcast' ), self::SCORE_MIN, self::SCORE_MAX ), array( 'status' => 400 ) );
		}
		$comment = self::comment( $comment );

		global $wpdb;
		// The unique ticket_id is what keeps a second answer out, even two at once.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; a write.
		$done = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (ticket_id, day, location_id, service_id, desk_id, user_id, score, comment_encrypted, created_at) VALUES (%d, %s, %d, %d, NULLIF(%d, 0), NULLIF(%d, 0), %d, %s, %d)',
				self::table(),
				$ticket['id'],
				$ticket['day'],
				$ticket['location_id'],
				$ticket['service_id'],
				(int) $ticket['desk_id'],
				(int) $ticket['called_by'],
				$score,
				'' === $comment ? '' : Encryption::encrypt( $comment ),
				$now
			)
		);
		wp_cache_delete( self::cacheKey( $ticket['id'] ), self::CACHE_GROUP );
		if ( 1 !== $done ) {
			return new WP_Error( 'waitcast_survey_sent', __( 'This ticket was already rated. Thank you.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( LowScore::low( $score ) ) {
			LowScore::send( (int) $wpdb->insert_id, $ticket['location_id'], $ticket['service_id'], (int) $ticket['desk_id'], $score, $ticket['day'] );
		}
		return true;
	}

	/**
	 * Whether a ticket was rated.
	 *
	 * @param int $ticket The ticket's id.
	 */
	public static function rated( int $ticket ): bool {
		$found = wp_cache_get( self::cacheKey( $ticket ), self::CACHE_GROUP );
		if ( false === $found ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, cached just above.
			$found = null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ticket_id = %d', self::table(), $ticket ) ) ? 'no' : 'yes';
			wp_cache_set( self::cacheKey( $ticket ), $found, self::CACHE_GROUP, HOUR_IN_SECONDS );
		}
		return 'yes' === $found;
	}

	/**
	 * A location's answers of a day, for the Overview: how many, their mean
	 * and how many were low ({@see LowScore::LOW_MAX} or less).
	 *
	 * @param int    $location The location's id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return array{count: int, mean: float|null, low: int}
	 */
	public static function day( int $location, string $day ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once per Overview refresh, which must show an answer given a minute ago.
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS answers, COALESCE(SUM(score), 0) AS total, COALESCE(SUM(score <= %d), 0) AS low FROM %i WHERE location_id = %d AND day = %s', LowScore::LOW_MAX, self::table(), $location, $day ), ARRAY_A );
		$count = (int) ( $row['answers'] ?? 0 );
		return array(
			'count' => $count,
			'mean'  => $count > 0 ? (int) ( $row['total'] ?? 0 ) / $count : null,
			'low'   => (int) ( $row['low'] ?? 0 ),
		);
	}

	/**
	 * Clear the comments older than {@see COMMENT_DAYS}; the scores stay.
	 * Run by the daily job.
	 *
	 * @param int $now Unix UTC seconds.
	 * @return int How many comments were cleared.
	 */
	public static function clearComments( int $now ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, written in bulk; the cache holds whether a ticket was rated, which this does not change.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET comment_encrypted = '' WHERE created_at < %d AND comment_encrypted <> ''", self::table(), $now - self::COMMENT_DAYS * DAY_IN_SECONDS ) );
	}

	/**
	 * A comment as it may be kept: plain text on one or more lines, cut to
	 * {@see COMMENT_MAX} characters.
	 *
	 * @param string $comment What was sent.
	 */
	public static function comment( string $comment ): string {
		return trim( mb_substr( sanitize_textarea_field( $comment ), 0, self::COMMENT_MAX ) );
	}

	/**
	 * The cache key of whether a ticket was rated.
	 *
	 * @param int $ticket The ticket's id.
	 */
	private static function cacheKey( int $ticket ): string {
		return 'rated_' . $ticket;
	}

	/**
	 * The table, with the site's prefix.
	 */
	private static function table(): string {
		return Schema::table( Schema::RATINGS );
	}
}

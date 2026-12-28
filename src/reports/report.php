<?php
/**
 * The consolidated figures.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Reports;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Database\Schema;
use WaitCast\Follow\Survey;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;

/**
 * Reads the figures {@see Consolidation} writes once a day is closed (#42,
 * #206): per day, location and service, per hour of issue, per operator and
 * desk, and pauses per operator and reason. Never a ticket's name. The
 * satisfaction scores (#222) are read from `waitcast_ratings` itself, which
 * keeps one row per answer and never a name, so an answer counts the moment
 * it is given.
 *
 * A filter is checked here, whatever sent it: a period of
 * {@see MAX_DAYS} at most, ending yesterday by default, one location and one
 * service or none, and one of the {@see GROUPS}. The means are weighted, the
 * summed seconds over the summed count, never a mean of the days' means. A
 * location or a service deleted since keeps its rows, named by its id. The
 * share within target is over the tickets issued, so one never called counts
 * against it; the absent rate is over the tickets called. The median and the
 * p90 wait are read off the summed bands of {@see WaitHistogram} (#740), and
 * only where every day that called a ticket kept them.
 *
 * @phpstan-type Filter array{from: string, to: string, location: int, service: int, group: string}
 * @phpstan-type Row array{day: string, location_id: int, location: string, service_id: int, service: string, issued: int, served: int, absent: int, returned: int, carried: int, reclassified: int, unattended: int, wait: int|null, wait_median: int|null, wait_p90: int|null, service_time: int|null, called: int, within_target: int, within: float|null, absent_rate: float|null}
 * @phpstan-type Totals array{issued: int, served: int, absent: int, returned: int, carried: int, reclassified: int, unattended: int, wait: int|null, wait_median: int|null, wait_p90: int|null, service_time: int|null, called: int, within_target: int, within: float|null, absent_rate: float|null}
 * @phpstan-type HourRow array{hour: int, issued: int, served: int, absent: int, returned: int, carried: int, wait_seconds: int, wait_count: int, within_target: int}
 * @phpstan-type OperatorRow array{user_id: int, called: int, served: int, absent: int, service_seconds: int, service_count: int, pauses: int, pause_seconds: int}
 * @phpstan-type DeskRow array{location_id: int, location: string, desk_id: int, desk: string, called: int, served: int, absent: int, service_seconds: int, service_count: int}
 * @phpstan-type PauseRow array{user_id: int, reason: string, reason_label: string, pauses: int, seconds: int}
 * @phpstan-type ForwardRow array{location_id: int, location: string, from_service_id: int, from_service: string, service_id: int, service: string, reason: string, reason_label: string, forwards: int}
 * @phpstan-type ScoreRow array{location_id: int, location: string, service_id: int, service: string, desk_id: int, desk: string, user_id: int, answers: int, total: int, scores: array<int, int>}
 * @phpstan-type PlayRow array{kind: string, ref: string, title: string, device_id: int, device: string, paired: bool, location_id: int, location: string, panels: int, plays: int, seconds: int, first_at: int, last_at: int}
 * @phpstan-type CommentRow array{day: string, created_at: int, location_id: int, location: string, service_id: int, service: string, desk_id: int, desk: string, score: int, comment: string}
 */
final class Report {

	/**
	 * The longest period one report reads: every day still kept (#656).
	 */
	public const MAX_DAYS = FigureRetention::DAYS;

	/**
	 * The default period, in days, ending yesterday.
	 */
	public const DEFAULT_DAYS = 30;

	public const GROUP_DAY      = 'day';
	public const GROUP_SERVICE  = 'service';
	public const GROUP_BOTH     = 'both';
	public const GROUP_HOUR     = 'hour';
	public const GROUP_OPERATOR = 'operator';
	public const GROUP_DESK     = 'desk';
	public const GROUP_PAUSES   = 'pauses';
	public const GROUP_FORWARDS = 'forwards';
	public const GROUP_SCORES   = 'scores';
	public const GROUP_COMMENTS = 'comments';
	public const GROUP_PLAYS    = 'plays';
	public const GROUP_PANELS   = 'plays_panel';
	public const GROUPS         = array( self::GROUP_DAY, self::GROUP_SERVICE, self::GROUP_BOTH, self::GROUP_HOUR, self::GROUP_OPERATOR, self::GROUP_DESK, self::GROUP_PAUSES, self::GROUP_FORWARDS, self::GROUP_SCORES, self::GROUP_COMMENTS, self::GROUP_PLAYS, self::GROUP_PANELS );

	/**
	 * The groupings read from `waitcast_plays` (#649), which no service narrows.
	 */
	public const PLAY_GROUPS = array( self::GROUP_PLAYS, self::GROUP_PANELS );

	/**
	 * The groupings read from `waitcast_daily_stats`; the others have a table
	 * of their own.
	 */
	public const DAILY_GROUPS = array( self::GROUP_DAY, self::GROUP_SERVICE, self::GROUP_BOTH );

	/**
	 * A filter from untrusted input: a date that is not a real `Y-m-d` takes
	 * its default, the period is put in order and cut to {@see MAX_DAYS}
	 * from its end, and an unknown grouping is by day.
	 *
	 * @param array<string, mixed> $input The request's values.
	 * @param int                  $now   The moment, Unix UTC seconds.
	 * @return Filter
	 */
	public static function filter( array $input, int $now ): array {
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$to    = self::date( $input['to'] ?? null ) ?? $today->sub( new DateInterval( 'P1D' ) );
		$from  = self::date( $input['from'] ?? null ) ?? $to->sub( new DateInterval( 'P' . ( self::DEFAULT_DAYS - 1 ) . 'D' ) );
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$earliest = $to->sub( new DateInterval( 'P' . ( self::MAX_DAYS - 1 ) . 'D' ) );
		if ( $from < $earliest ) {
			$from = $earliest;
		}
		$group = is_string( $input['group'] ?? null ) && in_array( $input['group'], self::GROUPS, true ) ? $input['group'] : self::GROUP_DAY;
		return array(
			'from'     => $from->format( 'Y-m-d' ),
			'to'       => $to->format( 'Y-m-d' ),
			'location' => self::id( $input['location'] ?? null ),
			'service'  => self::id( $input['service'] ?? null ),
			'group'    => $group,
		);
	}

	/**
	 * The rows of a filter, in order of day, location and service. Grouped by
	 * service, `day` is empty; grouped by day, `service_id` is 0 and
	 * `service` empty.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<Row>
	 */
	public static function rows( array $filter ): array {
		$by_day     = self::GROUP_SERVICE !== $filter['group'];
		$by_service = self::GROUP_DAY !== $filter['group'];
		$columns    = array_merge( $by_day ? array( 's.day' ) : array(), array( 's.location_id' ), $by_service ? array( 's.service_id' ) : array() );
		$select     = array(
			$by_day ? 's.day' : "'' AS day",
			's.location_id',
			"COALESCE(l.name, '') AS location",
			$by_service ? 's.service_id' : '0 AS service_id',
			$by_service ? "COALESCE(v.name, '') AS service" : "'' AS service",
		);

		$rows = array();
		foreach ( self::query( $filter, $select, $columns ) as $row ) {
			$rows[] = array_merge(
				array(
					'day'         => (string) $row['day'],
					'location_id' => (int) $row['location_id'],
					'location'    => (string) $row['location'],
					'service_id'  => (int) $row['service_id'],
					'service'     => (string) $row['service'],
				),
				self::figures( $row )
			);
		}
		return $rows;
	}

	/**
	 * The filter's figures summed over every row.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return Totals
	 */
	public static function totals( array $filter ): array {
		$found = self::query( $filter, array(), array() );
		return self::figures( $found[0] ?? array() );
	}

	/**
	 * A weighted mean in whole seconds, or null when nothing was measured.
	 *
	 * @param int $seconds The summed seconds.
	 * @param int $count   How many were summed.
	 */
	public static function mean( int $seconds, int $count ): ?int {
		return $count > 0 ? (int) round( $seconds / $count ) : null;
	}

	/**
	 * A share from 0 to 1, or null when there was nothing to share.
	 *
	 * @param int $part  The part.
	 * @param int $whole The whole.
	 */
	public static function share( int $part, int $whole ): ?float {
		return $whole > 0 ? $part / $whole : null;
	}

	/**
	 * The filter's figures per hour of issue, summed over its days, from the
	 * first hour with a ticket to the last.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<HourRow>
	 */
	public static function hours( array $filter ): array {
		$sums = array( 'issued', 'served', 'absent', 'returned', 'carried', 'wait_seconds', 'wait_count', 'within_target' );
		$rows = array();
		foreach ( self::read( Schema::HOURLY_STATS, $filter, array( 's.hour' ), $sums, true ) as $row ) {
			$rows[] = array(
				'hour'          => (int) $row['hour'],
				'issued'        => (int) $row['issued'],
				'served'        => (int) $row['served'],
				'absent'        => (int) $row['absent'],
				'returned'      => (int) $row['returned'],
				'carried'       => (int) $row['carried'],
				'wait_seconds'  => (int) $row['wait_seconds'],
				'wait_count'    => (int) $row['wait_count'],
				'within_target' => (int) $row['within_target'],
			);
		}
		return $rows;
	}

	/**
	 * The filter's figures per operator, with their pauses: an operator who
	 * only paused is listed too. The service narrows the tickets, never the
	 * pauses, which belong to no service. In order of account id.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<OperatorRow>
	 */
	public static function operators( array $filter ): array {
		$sums = array( 'called', 'served', 'absent', 'service_seconds', 'service_count' );
		$rows = array();
		foreach ( self::read( Schema::OPERATOR_STATS, $filter, array( 's.user_id' ), $sums, true ) as $row ) {
			$rows[ (int) $row['user_id'] ] = self::operatorRow( (int) $row['user_id'], $row );
		}
		foreach ( self::read( Schema::PAUSE_STATS, $filter, array( 's.user_id' ), array( 'pauses', 'seconds' ), false ) as $row ) {
			$user                           = (int) $row['user_id'];
			$rows[ $user ]                  = $rows[ $user ] ?? self::operatorRow( $user, array() );
			$rows[ $user ]['pauses']        = (int) $row['pauses'];
			$rows[ $user ]['pause_seconds'] = (int) $row['seconds'];
		}
		ksort( $rows );
		return array_values( $rows );
	}

	/**
	 * The filter's figures per desk, in order of location and desk. Desk 0
	 * holds the tickets called with no desk.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<DeskRow>
	 */
	public static function desks( array $filter ): array {
		$sums = array( 'called', 'served', 'absent', 'service_seconds', 'service_count' );
		$rows = array();
		foreach ( self::read( Schema::OPERATOR_STATS, $filter, array( 's.location_id', 's.desk_id' ), $sums, true, true ) as $row ) {
			$rows[] = array(
				'location_id'     => (int) $row['location_id'],
				'location'        => (string) $row['location'],
				'desk_id'         => (int) $row['desk_id'],
				'desk'            => (string) $row['desk'],
				'called'          => (int) $row['called'],
				'served'          => (int) $row['served'],
				'absent'          => (int) $row['absent'],
				'service_seconds' => (int) $row['service_seconds'],
				'service_count'   => (int) $row['service_count'],
			);
		}
		return $rows;
	}

	/**
	 * The filter's pauses per operator and reason, each reason under the
	 * name it had on the last day of the period it was given. The service
	 * does not narrow them.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<PauseRow>
	 */
	public static function pauses( array $filter ): array {
		$rows = array();
		foreach ( self::read( Schema::PAUSE_STATS, $filter, array( 's.user_id', 's.reason' ), array( 'pauses', 'seconds' ), false ) as $row ) {
			$rows[] = array(
				'user_id'      => (int) $row['user_id'],
				'reason'       => (string) $row['reason'],
				'reason_label' => (string) $row['reason_label'],
				'pauses'       => (int) $row['pauses'],
				'seconds'      => (int) $row['seconds'],
			);
		}
		return $rows;
	}

	/**
	 * The filter's forwards per location, service left, service reached and
	 * reason (#741), each reason under the name it had on the last day of
	 * the period it was given; reason '' holds the forwards given none. A
	 * service narrows to the forwards that left it or reached it. A ticket
	 * counts once, by its last forward ({@see Consolidation::forwards()}).
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<ForwardRow>
	 */
	public static function forwards( array $filter ): array {
		global $wpdb;
		$where = 's.day BETWEEN %s AND %s';
		$args  = array( Schema::table( Schema::FORWARD_STATS ), Schema::table( Schema::LOCATIONS ), Schema::table( Schema::SERVICES ), Schema::table( Schema::SERVICES ), $filter['from'], $filter['to'] );
		if ( $filter['location'] > 0 ) {
			$where .= ' AND s.location_id = %d';
			$args[] = $filter['location'];
		}
		if ( $filter['service'] > 0 ) {
			$where .= ' AND ( s.from_service_id = %d OR s.service_id = %d )';
			$args[] = $filter['service'];
			$args[] = $filter['service'];
		}
		$group = 's.location_id, s.from_service_id, s.service_id, s.reason';
		$sql   = "SELECT s.location_id, COALESCE(l.name, '') AS location, s.from_service_id, COALESCE(f.name, '') AS from_service, s.service_id, COALESCE(v.name, '') AS service, s.reason,
				SUBSTRING(MAX(CONCAT(s.day, s.reason_label)), 11) AS reason_label, COALESCE(SUM(s.forwards), 0) AS forwards
			FROM %i s LEFT JOIN %i l ON l.id = s.location_id LEFT JOIN %i f ON f.id = s.from_service_id LEFT JOIN %i v ON v.id = s.service_id
			WHERE " . $where . ' GROUP BY ' . $group . ' ORDER BY ' . $group;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables, read once per screen; the SQL is built from fixed pieces, and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$rows  = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$rows[] = array(
				'location_id'     => (int) $row['location_id'],
				'location'        => (string) $row['location'],
				'from_service_id' => (int) $row['from_service_id'],
				'from_service'    => (string) $row['from_service'],
				'service_id'      => (int) $row['service_id'],
				'service'         => (string) $row['service'],
				'reason'          => (string) $row['reason'],
				'reason_label'    => (string) $row['reason_label'],
				'forwards'        => (int) $row['forwards'],
			);
		}
		return $rows;
	}

	/**
	 * The filter's satisfaction scores per location, service, desk and
	 * operator: how many answers, their summed score and how many gave each
	 * score. Desk 0 and operator 0 hold the answers with none. In order of
	 * location, service, desk and operator.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<ScoreRow>
	 */
	public static function scores( array $filter ): array {
		global $wpdb;
		list( $where, $args ) = self::ratingsWhere( $filter );
		$counts               = array();
		foreach ( range( Survey::SCORE_MIN, Survey::SCORE_MAX ) as $score ) {
			$counts[] = 'SUM(r.score = ' . $score . ') AS s' . $score;
		}
		$sql = 'SELECT r.location_id, COALESCE(l.name, \'\') AS location, r.service_id, COALESCE(v.name, \'\') AS service, COALESCE(r.desk_id, 0) AS desk_id, COALESCE(d.label, \'\') AS desk, COALESCE(r.user_id, 0) AS user_id, COUNT(*) AS answers, SUM(r.score) AS total, ' . implode( ', ', $counts )
			. ' FROM %i r LEFT JOIN %i l ON l.id = r.location_id LEFT JOIN %i v ON v.id = r.service_id LEFT JOIN %i d ON d.id = r.desk_id WHERE ' . $where
			. ' GROUP BY r.location_id, r.service_id, desk_id, user_id ORDER BY r.location_id, r.service_id, desk_id, user_id';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables, read once per screen; the SQL is built from fixed pieces, and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$rows  = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$scores = array();
			foreach ( range( Survey::SCORE_MIN, Survey::SCORE_MAX ) as $score ) {
				$scores[ $score ] = (int) $row[ 's' . $score ];
			}
			$rows[] = array(
				'location_id' => (int) $row['location_id'],
				'location'    => (string) $row['location'],
				'service_id'  => (int) $row['service_id'],
				'service'     => (string) $row['service'],
				'desk_id'     => (int) $row['desk_id'],
				'desk'        => (string) $row['desk'],
				'user_id'     => (int) $row['user_id'],
				'answers'     => (int) $row['answers'],
				'total'       => (int) $row['total'],
				'scores'      => $scores,
			);
		}
		return $rows;
	}

	/**
	 * The filter's comments still kept ({@see Survey::COMMENT_DAYS}),
	 * newest first, decrypted; one that no longer decrypts is left out.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<CommentRow>
	 */
	public static function comments( array $filter ): array {
		global $wpdb;
		list( $where, $args ) = self::ratingsWhere( $filter );
		$sql                  = 'SELECT r.day, r.created_at, r.location_id, COALESCE(l.name, \'\') AS location, r.service_id, COALESCE(v.name, \'\') AS service, COALESCE(r.desk_id, 0) AS desk_id, COALESCE(d.label, \'\') AS desk, r.score, r.comment_encrypted'
			. ' FROM %i r LEFT JOIN %i l ON l.id = r.location_id LEFT JOIN %i v ON v.id = r.service_id LEFT JOIN %i d ON d.id = r.desk_id WHERE ' . $where
			. " AND r.comment_encrypted <> '' ORDER BY r.created_at DESC, r.id DESC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables, read once per screen; the SQL is built from fixed pieces, and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$rows  = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$comment = Encryption::decrypt( (string) $row['comment_encrypted'] );
			if ( null === $comment || '' === $comment ) {
				continue;
			}
			$rows[] = array(
				'day'         => (string) $row['day'],
				'created_at'  => (int) $row['created_at'],
				'location_id' => (int) $row['location_id'],
				'location'    => (string) $row['location'],
				'service_id'  => (int) $row['service_id'],
				'service'     => (string) $row['service'],
				'desk_id'     => (int) $row['desk_id'],
				'desk'        => (string) $row['desk'],
				'score'       => (int) $row['score'],
				'comment'     => $comment,
			);
		}
		return $rows;
	}

	/**
	 * What the panels showed over the filter's closed days (#649), per item,
	 * or per item and panel: the panels that showed it, the summed plays and
	 * seconds, the first and the last time. Today never shows, as no
	 * figure does before its day is closed, and the service does not narrow
	 * it. A row's title is the newest one sent, so an item renamed during
	 * the period reads by its last name. In order of kind, item and panel.
	 *
	 * @param array<string, mixed> $filter   A filter from {@see filter()}.
	 * @param bool                 $by_panel Whether each panel has its own row.
	 * @param int                  $now      The moment, Unix UTC seconds.
	 * @phpstan-param Filter $filter
	 * @return list<PlayRow>
	 */
	public static function plays( array $filter, bool $by_panel, int $now ): array {
		global $wpdb;
		$today   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		$columns = $by_panel ? 'p.kind, p.ref, p.device_id' : 'p.kind, p.ref';
		$select  = $by_panel
			? "p.device_id, COALESCE(d.label, '') AS device, d.id IS NOT NULL AS paired, SUBSTRING(MAX(CONCAT(p.day, LPAD(p.location_id, 20, '0'))), 11) AS location_id"
			: '0 AS device_id, \'\' AS device, 1 AS paired, 0 AS location_id';
		$where   = 'p.day BETWEEN %s AND %s AND p.day < %s';
		$args    = array( Schema::table( Schema::PLAYS ), Schema::table( Schema::DEVICES ), $filter['from'], $filter['to'], $today );
		if ( $filter['location'] > 0 ) {
			$where .= ' AND p.location_id = %d';
			$args[] = $filter['location'];
		}
		$sql = 'SELECT p.kind, p.ref, SUBSTRING(MAX(CONCAT(LPAD(p.last_at, 20, \'0\'), p.title)), 21) AS title, ' . $select
			. ', COUNT(DISTINCT p.device_id) AS panels, SUM(p.plays) AS plays, SUM(p.seconds) AS seconds, MIN(p.first_at) AS first_at, MAX(p.last_at) AS last_at'
			. ' FROM %i p LEFT JOIN %i d ON d.id = p.device_id WHERE ' . $where . ' GROUP BY ' . $columns . ' ORDER BY ' . $columns;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables, read once per screen; the SQL is built from fixed pieces, and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$names = array();
		foreach ( Locations::where( array(), 'name' ) as $location ) {
			$names[ (int) $location['id'] ] = (string) $location['name'];
		}
		$rows = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$location = (int) $row['location_id'];
			$rows[]   = array(
				'kind'        => (string) $row['kind'],
				'ref'         => (string) $row['ref'],
				'title'       => (string) $row['title'],
				'device_id'   => (int) $row['device_id'],
				'device'      => (string) $row['device'],
				'paired'      => (bool) $row['paired'],
				'location_id' => $location,
				'location'    => $names[ $location ] ?? '',
				'panels'      => (int) $row['panels'],
				'plays'       => (int) $row['plays'],
				'seconds'     => (int) $row['seconds'],
				'first_at'    => (int) $row['first_at'],
				'last_at'     => (int) $row['last_at'],
			);
		}
		return $rows;
	}

	/**
	 * The filter's condition on the ratings table, and its values: the four
	 * tables the readers join, in order, then the period, the location and
	 * the service.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return array{0: string, 1: list<string|int>}
	 */
	private static function ratingsWhere( array $filter ): array {
		$where = 'r.day BETWEEN %s AND %s';
		$args  = array( Schema::table( Schema::RATINGS ), Schema::table( Schema::LOCATIONS ), Schema::table( Schema::SERVICES ), Schema::table( Schema::DESKS ), $filter['from'], $filter['to'] );
		if ( $filter['location'] > 0 ) {
			$where .= ' AND r.location_id = %d';
			$args[] = $filter['location'];
		}
		if ( $filter['service'] > 0 ) {
			$where .= ' AND r.service_id = %d';
			$args[] = $filter['service'];
		}
		return array( $where, $args );
	}

	/**
	 * Sum a figures table over the filter, grouped and ordered by the given
	 * columns. The columns and sums are fixed by the callers; every value is
	 * a placeholder.
	 *
	 * @param string               $table   One of the Schema stats tables.
	 * @param array<string, mixed> $filter  A filter from {@see filter()}.
	 * @param array<int, string>   $columns Grouping and order.
	 * @param array<int, string>   $sums    Columns to sum.
	 * @param bool                 $service Whether the service narrows the table.
	 * @param bool                 $names   Whether to add the location's and desk's names.
	 * @phpstan-param Filter $filter
	 * @phpstan-param list<string> $columns
	 * @phpstan-param list<string> $sums
	 * @return list<array<string, mixed>>
	 */
	private static function read( string $table, array $filter, array $columns, array $sums, bool $service, bool $names = false ): array {
		global $wpdb;
		$select = $columns;
		$join   = '';
		$args   = array( Schema::table( $table ) );
		if ( $names ) {
			$select[] = "COALESCE(l.name, '') AS location";
			$select[] = "COALESCE(d.label, '') AS desk";
			$join     = ' LEFT JOIN %i l ON l.id = s.location_id LEFT JOIN %i d ON d.id = s.desk_id';
			$args[]   = Schema::table( Schema::LOCATIONS );
			$args[]   = Schema::table( Schema::DESKS );
		}
		if ( Schema::PAUSE_STATS === $table && in_array( 's.reason', $columns, true ) ) {
			$select[] = 'SUBSTRING(MAX(CONCAT(s.day, s.reason_label)), 11) AS reason_label';
		}
		foreach ( $sums as $sum ) {
			$select[] = 'COALESCE(SUM(s.' . $sum . '), 0) AS ' . $sum;
		}
		$where  = 's.day BETWEEN %s AND %s';
		$args[] = $filter['from'];
		$args[] = $filter['to'];
		if ( $filter['location'] > 0 ) {
			$where .= ' AND s.location_id = %d';
			$args[] = $filter['location'];
		}
		if ( $service && $filter['service'] > 0 ) {
			$where .= ' AND s.service_id = %d';
			$args[] = $filter['service'];
		}
		$group = implode( ', ', $columns );
		$sql   = 'SELECT ' . implode( ', ', $select ) . ' FROM %i s' . $join . ' WHERE ' . $where . ' GROUP BY ' . $group . ' ORDER BY ' . $group;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables, read once per screen; the SQL is built from fixed pieces, and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $found ) ? array_values( $found ) : array();
	}

	/**
	 * An operator's figures from a summed row, with no pause yet.
	 *
	 * @param int                  $user The account id.
	 * @param array<string, mixed> $row  A row as read, or none.
	 * @return OperatorRow
	 */
	private static function operatorRow( int $user, array $row ): array {
		return array(
			'user_id'         => $user,
			'called'          => (int) ( $row['called'] ?? 0 ),
			'served'          => (int) ( $row['served'] ?? 0 ),
			'absent'          => (int) ( $row['absent'] ?? 0 ),
			'service_seconds' => (int) ( $row['service_seconds'] ?? 0 ),
			'service_count'   => (int) ( $row['service_count'] ?? 0 ),
			'pauses'          => 0,
			'pause_seconds'   => 0,
		);
	}

	/**
	 * Run the filter's query with the given leading columns and grouping.
	 *
	 * @param array<string, mixed> $filter  A filter from {@see filter()}.
	 * @param array<int, string>   $select  Leading columns, fixed by the caller.
	 * @param array<int, string>   $columns Grouping and order, fixed by the caller.
	 * @phpstan-param Filter $filter
	 * @phpstan-param list<string> $select
	 * @phpstan-param list<string> $columns
	 * @return list<array<string, mixed>>
	 */
	private static function query( array $filter, array $select, array $columns ): array {
		global $wpdb;
		$sums  = array( 'issued', 'served', 'absent', 'returned', 'carried', 'reclassified', 'unattended', 'wait_seconds', 'wait_count', 'service_seconds', 'service_count', 'within_target' );
		$where = 's.day BETWEEN %s AND %s';
		$args  = array( Schema::table( Schema::DAILY_STATS ), Schema::table( Schema::LOCATIONS ), Schema::table( Schema::SERVICES ), $filter['from'], $filter['to'] );
		if ( $filter['location'] > 0 ) {
			$where .= ' AND s.location_id = %d';
			$args[] = $filter['location'];
		}
		if ( $filter['service'] > 0 ) {
			$where .= ' AND s.service_id = %d';
			$args[] = $filter['service'];
		}
		foreach ( array_merge( $sums, WaitHistogram::columns() ) as $sum ) {
			$select[] = 'COALESCE(SUM(s.' . $sum . '), 0) AS ' . $sum;
		}
		// The rows that called a ticket without the current bands: one is
		// enough to leave the group without a percentile.
		$select[] = 'COALESCE(SUM(s.wait_count > 0 AND s.' . WaitHistogram::VERSION_COLUMN . ' <> ' . WaitHistogram::VERSION . '), 0) AS without_bands';
		$sql      = 'SELECT ' . implode( ', ', $select ) . ' FROM %i s LEFT JOIN %i l ON l.id = s.location_id LEFT JOIN %i v ON v.id = s.service_id WHERE ' . $where;
		if ( array() !== $columns ) {
			$sql .= ' GROUP BY ' . implode( ', ', $columns ) . ' ORDER BY ' . implode( ', ', $columns );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, read once per screen; the SQL is built from fixed pieces here and in rows(), and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $found ) ? array_values( $found ) : array();
	}

	/**
	 * The counts, the weighted means and the percentiles of one summed row.
	 *
	 * @param array<string, mixed> $row A row of {@see query()}.
	 * @return Totals
	 */
	private static function figures( array $row ): array {
		$int   = static fn( string $key ): int => (int) ( $row[ $key ] ?? 0 );
		$bands = 0 === $int( 'without_bands' ) ? array_map( $int, WaitHistogram::columns() ) : array();
		return array(
			'issued'        => $int( 'issued' ),
			'served'        => $int( 'served' ),
			'absent'        => $int( 'absent' ),
			'returned'      => $int( 'returned' ),
			'carried'       => $int( 'carried' ),
			'reclassified'  => $int( 'reclassified' ),
			'unattended'    => $int( 'unattended' ),
			'wait'          => self::mean( $int( 'wait_seconds' ), $int( 'wait_count' ) ),
			'wait_median'   => WaitHistogram::percentile( $bands, WaitHistogram::MEDIAN ),
			'wait_p90'      => WaitHistogram::percentile( $bands, WaitHistogram::P90 ),
			'service_time'  => self::mean( $int( 'service_seconds' ), $int( 'service_count' ) ),
			'called'        => $int( 'wait_count' ),
			'within_target' => $int( 'within_target' ),
			'within'        => self::share( $int( 'within_target' ), $int( 'issued' ) ),
			'absent_rate'   => self::share( $int( 'absent' ), $int( 'wait_count' ) ),
		);
	}

	/**
	 * A real date in `Y-m-d`, in the site's timezone, or null.
	 *
	 * @param mixed $value The input.
	 */
	private static function date( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * A positive id, or 0 for none.
	 *
	 * @param mixed $value The input.
	 */
	private static function id( mixed $value ): int {
		return is_scalar( $value ) && 1 === preg_match( '/^\d{1,19}$/', (string) $value ) ? (int) $value : 0;
	}
}

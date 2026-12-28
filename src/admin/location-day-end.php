<?php
/**
 * Closing a location's day.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WP_Error;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Queue\DayClose;

/**
 * Where a location's day stands and how it ends (#750): whether it issues
 * now, the Now card's close and its undo (#579), and the end of the day an
 * Hours and day save posts, the turnover (#348) and who may close it (#349).
 */
final class LocationDayEnd {

	/**
	 * The forms this class answers, dispatched from {@see LocationsPage::process()}.
	 */
	public const ACTIONS = array( 'close_day', 'undo_close' );

	/**
	 * Run one of {@see self::ACTIONS}. The page checked the capability, the
	 * nonce and the location first.
	 *
	 * @param string                $action   The action.
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The unslashed post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 * @return string|null Where to go on success, or null to show the errors.
	 */
	public static function process( string $action, int $location, array $post, array &$errors ): ?string {
		return match ( $action ) {
			'close_day'  => self::closeDay( $location, $post, $errors ),
			'undo_close' => self::undoClose( $location, $post, $errors ),
			default      => null,
		};
	}

	/**
	 * Whether a location issues now, and when it next opens if not; with
	 * more than one queue, the same for each of them (#577), because a queue
	 * may keep hours of its own.
	 *
	 * @param int $location The location.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @return array{issuing: bool, next: int|null, until: int|null, queues: list<array{name: string, issuing: bool, next: int|null, until: int|null}>}
	 */
	public static function now( int $location, int $now ): array {
		$state  = self::state( $location, $now, null );
		$queues = array();
		$rows   = Queues::where( array( 'location_id' => $location ), 'position' );
		if ( count( $rows ) > 1 ) {
			foreach ( $rows as $row ) {
				$queues[] = array( 'name' => (string) $row['name'] ) + self::state( $location, $now, (int) $row['id'] );
			}
		}
		return $state + array( 'queues' => $queues );
	}

	/**
	 * Whether a location, or one queue of it, issues now: until when, or
	 * when it next opens.
	 *
	 * @param int      $location The location.
	 * @param int      $now      The moment.
	 * @param int|null $queue    A queue, or null for the location.
	 * @return array{issuing: bool, next: int|null, until: int|null}
	 */
	private static function state( int $location, int $now, ?int $queue ): array {
		$issuing = OpeningHours::issuing( $location, $now, $queue );
		return array(
			'issuing' => $issuing,
			'next'    => $issuing ? null : OpeningHours::nextOpening( $location, $now, $queue ),
			'until'   => $issuing ? OpeningHours::issuingUntil( $location, $now, $queue ) : null,
		);
	}

	/**
	 * What the Now card offers to close (#579): the location's day, and each
	 * queue's when it has more than one. A day with no closing time ends at
	 * the turnover and offers nothing; a closed location lists no queue.
	 *
	 * @param int $location The location.
	 * @param int $user     The manager.
	 * @param int $now      The moment.
	 * @return list<array{queue: int, name: string, allowed: bool, why: string, closed: bool, pending: array{mode: string, seconds_left: int}|null, mode: string}>
	 */
	public static function closing( int $location, int $user, int $now ): array {
		$row = Locations::find( $location );
		if ( null === $row || ! (bool) $row['active'] ) {
			return array();
		}
		$rows   = array();
		$shut   = LocationDay::closed( $location, $now );
		$queues = Queues::where( array( 'location_id' => $location ), 'position' );
		$scopes = array( 0 => (string) $row['name'] );
		if ( ! $shut && count( $queues ) > 1 ) {
			foreach ( $queues as $queue ) {
				$scopes[ (int) $queue['id'] ] = (string) $queue['name'];
			}
		}
		$day = LocationDay::day( $location, $now );
		foreach ( $scopes as $queue => $name ) {
			if ( OpeningHours::endless( $location, $queue ) ) {
				continue;
			}
			$pending = DayClose::pending( $location, $queue );
			$closed  = 0 === $queue ? $shut : LocationDay::queueClosedDay( $queue ) === $day;
			$refused = DayClose::refusalAt( $user, $location, $queue, $now );
			$rows[]  = array(
				'queue'   => $queue,
				'name'    => $name,
				'allowed' => null === $refused,
				'why'     => null === $refused ? '' : $refused->get_error_message(),
				'closed'  => $closed && null === $pending,
				'pending' => null === $pending ? null : array(
					'mode'         => $pending['mode'],
					'seconds_left' => max( 0, $pending['at'] + DayClose::UNDO_SECONDS - $now ),
				),
				'mode'    => DayClose::defaultMode( $location, $queue ),
			);
		}
		return $rows;
	}

	/**
	 * Close the location's day, or one queue's, from the Now card (#579).
	 * Only a manager reaches this page, so the close needs no desk.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	private static function closeDay( int $location, array $post, array &$errors ): ?string {
		$closed = DayClose::closeAt( get_current_user_id(), $location, LocationsPage::int( $post['queue'] ?? 0 ), LocationsPage::text( $post['mode'] ?? '' ), time() );
		if ( $closed instanceof WP_Error ) {
			$errors['close'] = $closed->get_error_message();
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::tab( $post ), array( 'done' => 'day-closing' ) );
	}

	/**
	 * Undo a close from the Now card while its window lasts.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	private static function undoClose( int $location, array $post, array &$errors ): ?string {
		$undone = DayClose::undoAt( get_current_user_id(), $location, LocationsPage::int( $post['queue'] ?? 0 ), time() );
		if ( $undone instanceof WP_Error ) {
			$errors['close'] = $undone->get_error_message();
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::tab( $post ), array( 'done' => 'day-undone' ) );
	}

	/**
	 * The end of a location's day as its Hours and day tab posted it (#564):
	 * when the day turns over (#348) and who may close it (#349). Saved only
	 * when posted; a refusal sets its field's error.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	public static function save( int $location, array $post, array &$errors ): void {
		$fields = self::turnoverField( $post ) + self::closeFields( $post );
		if ( array() === $fields ) {
			return;
		}
		$saved = Locations::update( $location, $fields );
		if ( $saved instanceof WP_Error ) {
			$data   = $saved->get_error_data();
			$column = is_array( $data ) ? (string) ( $data['column'] ?? '' ) : '';
			if ( 'close_desk_rule' === $column ) {
				$errors['close_desk_rule'] = __( 'Choose from which desk an operator may close the day.', 'waitcast' );
			} else {
				$errors['day_turnover'] = __( 'Choose a time from 00:00 to 12:00, in steps of 15 minutes.', 'waitcast' );
			}
		}
	}

	/**
	 * Closing the day's settings an Hours and day save posted (#349), each only when
	 * it was posted; the checkbox posts a hidden 0 before itself, so
	 * unticking it is a real off.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, bool|string>
	 */
	private static function closeFields( array $post ): array {
		$fields = array();
		if ( array_key_exists( 'close_by_operators', $post ) ) {
			$fields['close_by_operators'] = '1' === LocationsPage::text( $post['close_by_operators'] );
		}
		if ( array_key_exists( 'close_desk_rule', $post ) ) {
			$fields['close_desk_rule'] = LocationsPage::text( $post['close_desk_rule'] );
		}
		return $fields;
	}

	/**
	 * The day turnover an Hours and day save posted (#348), only when it was posted,
	 * so a form without it keeps the stored value.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, string>
	 */
	private static function turnoverField( array $post ): array {
		return array_key_exists( 'day_turnover', $post ) ? array( 'day_turnover' => LocationsPage::text( $post['day_turnover'] ) ) : array();
	}
}

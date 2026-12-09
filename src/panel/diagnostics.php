<?php
/**
 * The diagnostic card a manager shows on a panel for a while.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Access\Roles;
use WaitCast\Model\Devices;
use WP_Error;

/**
 * A card in a corner of a panel with what the panel knows about itself
 * (#292): its identity, its clock, its connection, its media and its sound.
 * Only a command from Devices opens it, so the capability is the only way
 * in; nothing on the panel opens it.
 *
 * Kept in the `waitcast_panel_diagnostics` option, not autoloaded, panel
 * id => card; an expired one is dropped on the next write. The board
 * carries it as `diagnostic` and the ETag its id, so it reaches the panel
 * within a poll and leaves on the panel's clock.
 *
 * @phpstan-type Card array{id: string, until: int, sent_by: int}
 * @phpstan-type CardView array{id: string, seconds: int}
 */
final class Diagnostics {

	public const OPTION = 'waitcast_panel_diagnostics';

	public const MINUTES_MIN = 1;

	public const MINUTES_MAX = 10;

	public const MINUTES_DEFAULT = 3;

	/**
	 * Show the card on a panel, replacing one it shows.
	 *
	 * @param int $panel   An active panel's id.
	 * @param int $minutes How long it shows.
	 * @param int $now     Unix UTC timestamp.
	 * @return true|WP_Error
	 */
	public static function show( int $panel, int $minutes, int $now ): bool|WP_Error {
		$refused = self::refused( $panel );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $minutes < self::MINUTES_MIN || $minutes > self::MINUTES_MAX ) {
			/* translators: 1: the fewest minutes, 2: the most. */
			return new WP_Error( 'waitcast_diagnostic_minutes', sprintf( __( 'The diagnostics show for %1$d to %2$d minutes.', 'waitcast' ), self::MINUTES_MIN, self::MINUTES_MAX ), array( 'status' => 400 ) );
		}
		$all           = self::live( $now );
		$all[ $panel ] = array(
			'id'      => bin2hex( random_bytes( 8 ) ),
			'until'   => $now + $minutes * MINUTE_IN_SECONDS,
			'sent_by' => get_current_user_id(),
		);
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * Take the card off a panel before its end.
	 *
	 * @param int $panel A panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return bool|WP_Error Whether there was a card to take off.
	 */
	public static function hide( int $panel, int $now ): bool|WP_Error {
		if ( ! current_user_can( Roles::MANAGE_DEVICES ) ) {
			return self::forbidden();
		}
		$all = self::live( $now );
		if ( ! isset( $all[ $panel ] ) ) {
			return false;
		}
		unset( $all[ $panel ] );
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * The card a panel shows now, as its board carries it.
	 *
	 * @param int $panel A panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return CardView|null
	 */
	public static function current( int $panel, int $now ): ?array {
		$card = self::stored()[ $panel ] ?? null;
		if ( null === $card || $card['until'] <= $now ) {
			return null;
		}
		return array(
			'id'      => $card['id'],
			'seconds' => $card['until'] - $now,
		);
	}

	/**
	 * Every card still showing, panel id => card.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return array<int, Card>
	 */
	public static function live( int $now ): array {
		return array_filter( self::stored(), static fn( array $card ): bool => $card['until'] > $now );
	}

	/**
	 * Why a panel's card cannot be shown, or null when it can.
	 *
	 * @param int $panel A panel's id.
	 */
	private static function refused( int $panel ): ?WP_Error {
		if ( ! current_user_can( Roles::MANAGE_DEVICES ) ) {
			return self::forbidden();
		}
		$device = Devices::find( $panel );
		if ( null === $device || Devices::KIND_PANEL !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_diagnostic_panel', __( 'This device is not an active panel.', 'waitcast' ), array( 'status' => 404 ) );
		}
		return null;
	}

	/**
	 * The refusal of a caller without the capability.
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'waitcast_diagnostic_forbidden', __( 'You do not have permission to manage devices.', 'waitcast' ), array( 'status' => 403 ) );
	}

	/**
	 * The option, read leniently: an entry out of shape is left out.
	 *
	 * @return array<int, Card>
	 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		$all = array();
		foreach ( is_array( $raw ) ? $raw : array() as $panel => $card ) {
			if ( ! is_int( $panel ) || ! is_array( $card ) || ! is_string( $card['id'] ?? null ) || ! is_int( $card['until'] ?? null ) ) {
				continue;
			}
			$all[ $panel ] = array(
				'id'      => $card['id'],
				'until'   => $card['until'],
				'sent_by' => is_int( $card['sent_by'] ?? null ) ? $card['sent_by'] : 0,
			);
		}
		return $all;
	}
}

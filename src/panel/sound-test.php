<?php
/**
 * A test call a manager plays on a panel from Devices.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Access\Roles;
use WaitCast\Model\Devices;
use WP_Error;

/**
 * Play the test call on the panel itself (#321), where whoever sets the TV
 * or the speaker stands: the voice is the reference the device is set by
 * (#320), so it has to be heard there, not on the manager's computer.
 *
 * A command kept for `SECONDS` in the `waitcast_panel_sound_tests` option,
 * not autoloaded, panel id => command; an expired one is dropped on the next
 * write. The board carries it as `sound_test` and the ETag its id, so it
 * reaches the panel at its next poll, and the panel plays each id once. A
 * panel that does not poll in that time never plays it.
 *
 * @phpstan-type Command array{id: string, until: int, sent_by: int}
 * @phpstan-type CommandView array{id: string}
 */
final class SoundTest {

	public const OPTION = 'waitcast_panel_sound_tests';

	/**
	 * How long a command waits for its panel, in seconds.
	 */
	public const SECONDS = 120;

	/**
	 * Ask a panel to play the test call, replacing one it has not played.
	 *
	 * @param int $panel An active panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return true|WP_Error
	 */
	public static function send( int $panel, int $now ): bool|WP_Error {
		if ( ! current_user_can( Roles::MANAGE_DEVICES ) ) {
			return new WP_Error( 'waitcast_sound_test_forbidden', __( 'You do not have permission to manage devices.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$device = Devices::find( $panel );
		if ( null === $device || Devices::KIND_PANEL !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_sound_test_panel', __( 'This device is not an active panel.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$all           = self::live( $now );
		$all[ $panel ] = array(
			'id'      => bin2hex( random_bytes( 8 ) ),
			'until'   => $now + self::SECONDS,
			'sent_by' => get_current_user_id(),
		);
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * The command a panel has now, as its board carries it.
	 *
	 * @param int $panel A panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return CommandView|null
	 */
	public static function current( int $panel, int $now ): ?array {
		$command = self::stored()[ $panel ] ?? null;
		if ( null === $command || $command['until'] <= $now ) {
			return null;
		}
		return array( 'id' => $command['id'] );
	}

	/**
	 * Every command still waiting, panel id => command.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return array<int, Command>
	 */
	public static function live( int $now ): array {
		return array_filter( self::stored(), static fn( array $command ): bool => $command['until'] > $now );
	}

	/**
	 * The option, read leniently: an entry out of shape is left out.
	 *
	 * @return array<int, Command>
	 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		$all = array();
		foreach ( is_array( $raw ) ? $raw : array() as $panel => $command ) {
			if ( ! is_int( $panel ) || ! is_array( $command ) || ! is_string( $command['id'] ?? null ) || ! is_int( $command['until'] ?? null ) ) {
				continue;
			}
			$all[ $panel ] = array(
				'id'      => $command['id'],
				'until'   => $command['until'],
				'sent_by' => is_int( $command['sent_by'] ?? null ) ? $command['sent_by'] : 0,
			);
		}
		return $all;
	}
}

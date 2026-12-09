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
use WaitCast\Settings;
use WP_Error;

/**
 * Play one sound of the Sound card on a panel (#321), where whoever sets
 * the TV or the speaker stands: the voice is the reference the device is
 * set by (#320), so the test has to be heard there. Each row of the card
 * tests its own sound (`KINDS`), at the levels its sliders show, saved or
 * not, so a level is tried before it is saved; the panel uses them for the
 * test alone.
 *
 * A command kept for `SECONDS` in the `waitcast_panel_sound_tests` option,
 * not autoloaded, panel id => command; an expired one is dropped on the next
 * write. The board carries it as `sound_test` and the ETag its id, so it
 * reaches the panel at its next poll, and the panel plays each id once. A
 * panel that does not poll in that time never plays it.
 *
 * @phpstan-type Command array{id: string, what: string, chime: int, content: int, until: int, sent_by: int}
 * @phpstan-type CommandView array{id: string, what: string, chime: int, content: int}
 */
final class SoundTest {

	public const OPTION = 'waitcast_panel_sound_tests';

	/**
	 * How long a command waits for its panel, in seconds.
	 */
	public const SECONDS = 120;

	/**
	 * What a test plays: the voice's phrase, the chime, ten seconds of the
	 * content's music, or the red emergency tone.
	 */
	public const KINDS = array( 'voice', 'chime', 'content', 'emergency' );

	/**
	 * Ask a panel to play a test, replacing one it has not played.
	 *
	 * @param int    $panel   An active panel's id.
	 * @param string $what    One of `KINDS`.
	 * @param int    $chime   The chime's volume to test, a percent.
	 * @param int    $content The content's volume to test, a percent.
	 * @param int    $now     Unix UTC timestamp.
	 * @return true|WP_Error
	 */
	public static function send( int $panel, string $what, int $chime, int $content, int $now ): bool|WP_Error {
		if ( ! current_user_can( Roles::MANAGE_DEVICES ) ) {
			return new WP_Error( 'waitcast_sound_test_forbidden', __( 'You do not have permission to manage devices.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$device = Devices::find( $panel );
		if ( null === $device || Devices::KIND_PANEL !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_sound_test_panel', __( 'This device is not an active panel.', 'waitcast' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $what, self::KINDS, true ) ) {
			return new WP_Error( 'waitcast_sound_test_kind', __( 'This sound cannot be tested.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( $chime < Settings::CHIME_VOLUME_MIN || $chime > Settings::CHIME_VOLUME_MAX || $content < Settings::CONTENT_VOLUME_MIN || $content > Settings::contentCap( $chime ) ) {
			return new WP_Error( 'waitcast_sound_test_volume', __( 'These volumes are outside what the Sound card allows.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$all           = self::live( $now );
		$all[ $panel ] = array(
			'id'      => bin2hex( random_bytes( 8 ) ),
			'what'    => $what,
			'chime'   => $chime,
			'content' => $content,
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
		return array(
			'id'      => $command['id'],
			'what'    => $command['what'],
			'chime'   => $command['chime'],
			'content' => $command['content'],
		);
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
			if ( ! is_int( $panel ) || ! is_array( $command ) || ! is_string( $command['id'] ?? null ) || ! is_int( $command['until'] ?? null ) || ! in_array( $command['what'] ?? null, self::KINDS, true ) ) {
				continue;
			}
			$all[ $panel ] = array(
				'id'      => $command['id'],
				'what'    => (string) $command['what'],
				'chime'   => is_int( $command['chime'] ?? null ) ? $command['chime'] : Settings::CHIME_VOLUME_DEFAULT,
				'content' => is_int( $command['content'] ?? null ) ? $command['content'] : Settings::CONTENT_VOLUME_DEFAULT,
				'until'   => $command['until'],
				'sent_by' => is_int( $command['sent_by'] ?? null ) ? $command['sent_by'] : 0,
			);
		}
		return $all;
	}
}

<?php
/**
 * A test print a manager asks of an issuer from Devices.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Devices\DeviceHealth;
use WaitCast\Model\Devices;
use WP_Error;

/**
 * The test paper printed on request (#605), whatever the connection: it
 * proves a printing configuration where the issuer stands, without anyone
 * at the tablet. A manager asks from Devices; the request waits in the
 * issuer's `settings` beside its printing switches, as `print_test`, and
 * every change to it is a conditional update of the settings string
 * ({@see Devices::swapSettings()}), which marks the location's signal, so
 * the issuer reads it at once. The issuer prints the request once, then
 * reports what happened, which is kept on the same entry for the screen.
 *
 * A request lives {@see self::TTL}: one the issuer did not answer by then
 * reads as expired. A new request replaces an answered or expired one, and
 * is refused while one waits.
 *
 * Asking is refused while the issuer does not print, never had a printer
 * or was not seen recently, so the button never promises what cannot
 * happen. A printer out of paper or lost after it was configured is asked
 * all the same: health lags by minutes, and the issuer reports the reason.
 *
 * Two papers can be asked (#610): the ticket's test, and the table test,
 * which prints the accents under each code table so a printer whose manual
 * is missing shows its own table number.
 *
 * @phpstan-type Request array{id: string, until: int, result: string|null, at: int|null, paper: string}
 * @phpstan-type View array{active: bool, reason: string, waiting: bool, status: string, message: string, paper: string}
 */
final class PrintTest {

	/**
	 * Where the request is kept in the settings.
	 */
	public const KEY = 'print_test';

	/**
	 * How long a request waits for its issuer, in seconds.
	 */
	public const TTL = 600;

	/**
	 * What the issuer may report: printed; or why not: no paper, a printer
	 * lost, none ever connected on the tablet, no service to draw the sample
	 * from, or a write the printer did not take.
	 */
	public const RESULTS = array( 'printed', 'no_paper', 'disconnected', 'none', 'no_sample', 'failed' );

	/**
	 * The papers a manager may ask for: the ticket's test, the default, and
	 * the table test (#610).
	 */
	public const PAPERS = array( 'ticket', 'tables' );

	/**
	 * Ask an issuer to print its test paper.
	 *
	 * @param int    $id    The device's id.
	 * @param int    $now   Unix UTC seconds.
	 * @param string $paper One of {@see self::PAPERS}.
	 * @return View|WP_Error What the card shows now.
	 */
	public static function request( int $id, int $now, string $paper = 'ticket' ): array|WP_Error {
		if ( ! in_array( $paper, self::PAPERS, true ) ) {
			return new WP_Error( 'waitcast_print_test_paper', __( 'This is not a test paper.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$device = self::issuer( $id );
		if ( $device instanceof WP_Error ) {
			return $device;
		}
		$blocked = self::blocked( $device, $now );
		if ( '' !== $blocked ) {
			return new WP_Error( 'waitcast_print_test_blocked', $blocked, array( 'status' => 409 ) );
		}
		if ( null !== self::pending( $device, $now ) ) {
			return new WP_Error( 'waitcast_print_test_waiting', __( 'A test is already waiting for the issuer.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$stored              = Printing::settings( $device );
		$stored[ self::KEY ] = array(
			'id'     => bin2hex( random_bytes( 8 ) ),
			'until'  => $now + self::TTL,
			'result' => null,
			'at'     => null,
			'paper'  => $paper,
		);
		$after               = (string) wp_json_encode( $stored );
		if ( ! Devices::swapSettings( $id, $device['settings'], $after ) ) {
			return new WP_Error( 'waitcast_print_busy', __( 'The issuer changed in the meantime. Try again.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$device['settings'] = $after;
		return self::view( $device, $now );
	}

	/**
	 * Keep what the issuer reports of a request. Only the request it was
	 * given, and only once: a late answer is still the truth, so it is kept
	 * after the request expired.
	 *
	 * @param int    $id      The device's id.
	 * @param string $request The request's id.
	 * @param string $result  One of {@see self::RESULTS}.
	 * @param int    $now     Unix UTC seconds.
	 * @return true|WP_Error
	 */
	public static function report( int $id, string $request, string $result, int $now ): true|WP_Error {
		$device = self::issuer( $id );
		if ( $device instanceof WP_Error ) {
			return $device;
		}
		if ( ! in_array( $result, self::RESULTS, true ) ) {
			return new WP_Error( 'waitcast_print_test_result', __( 'This is not a test print result.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$stored = self::stored( $device );
		if ( null === $stored || ! hash_equals( $stored['id'], $request ) || null !== $stored['result'] ) {
			return new WP_Error( 'waitcast_print_test_unknown', __( 'This test print is not waiting for an answer.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$settings              = Printing::settings( $device );
		$settings[ self::KEY ] = array(
			'id'     => $stored['id'],
			'until'  => $stored['until'],
			'result' => $result,
			'at'     => $now,
			'paper'  => $stored['paper'],
		);
		if ( ! Devices::swapSettings( $id, $device['settings'], (string) wp_json_encode( $settings ) ) ) {
			return new WP_Error( 'waitcast_print_busy', __( 'The issuer changed in the meantime. Try again.', 'waitcast' ), array( 'status' => 409 ) );
		}
		return true;
	}

	/**
	 * The request waiting for the issuer, as its state carries it, or null.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param int                  $now    Unix UTC seconds.
	 * @return array{id: string, until: int, paper: string}|null
	 */
	public static function pending( array $device, int $now ): ?array {
		$stored = self::stored( $device );
		if ( null === $stored || null !== $stored['result'] || $stored['until'] <= $now ) {
			return null;
		}
		return array(
			'id'    => $stored['id'],
			'until' => $stored['until'],
			'paper' => $stored['paper'],
		);
	}

	/**
	 * What the card shows: whether the button may ask, and why not, and the
	 * last request's outcome in words.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param int                  $now    Unix UTC seconds.
	 * @return View
	 */
	public static function view( array $device, int $now ): array {
		$waiting = null !== self::pending( $device, $now );
		$reason  = self::blocked( $device, $now );
		$stored  = self::stored( $device );
		$status  = match ( true ) {
			null === $stored                => '',
			$waiting                        => 'waiting',
			null === $stored['result']      => 'expired',
			'printed' === $stored['result'] => 'printed',
			default                         => 'failed',
		};
		return array(
			'active'  => ! $waiting && '' === $reason,
			'reason'  => $waiting ? '' : $reason,
			'waiting' => $waiting,
			'status'  => $status,
			'message' => null === $stored ? '' : self::message( $stored, $now ),
			'paper'   => null === $stored ? self::PAPERS[0] : $stored['paper'],
		);
	}

	/**
	 * Why the button may not ask now, or an empty string when it may.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param int                  $now    Unix UTC seconds.
	 */
	public static function blocked( array $device, int $now ): string {
		if ( ! Printing::of( $device )['print'] ) {
			return __( 'Printing is off on this issuer.', 'waitcast' );
		}
		$described = DeviceHealth::describe( $device, $now );
		$health    = is_array( $described['health'] ) ? $described['health'] : array();
		if ( ! in_array( $health['printer'] ?? null, array( 'ready', 'no_paper', 'disconnected' ), true ) ) {
			return __( 'No printer was configured on this issuer yet. Use Configure printer.', 'waitcast' );
		}
		if ( true !== $described['online'] ) {
			return is_int( $described['last_seen_at'] )
				/* translators: %s: a date and time. */
				? sprintf( __( 'The issuer has been offline since %s.', 'waitcast' ), wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $described['last_seen_at'] ) )
				: __( 'The issuer has not connected yet.', 'waitcast' );
		}
		return '';
	}

	/**
	 * A request's outcome in words.
	 *
	 * @param array $stored The request.
	 * @param int   $now    Unix UTC seconds.
	 * @phpstan-param Request $stored
	 */
	private static function message( array $stored, int $now ): string {
		$time = null === $stored['at'] ? '' : (string) wp_date( (string) get_option( 'time_format' ), $stored['at'] );
		return match ( $stored['result'] ) {
			null           => $stored['until'] > $now
				? __( 'Sent to the issuer. It answers in a few seconds.', 'waitcast' )
				/* translators: %d: minutes. */
				: sprintf( __( 'The issuer did not answer within %d minutes. The request expired.', 'waitcast' ), (int) ( self::TTL / MINUTE_IN_SECONDS ) ),
			/* translators: %s: a time of day. */
			'printed'      => sprintf( __( 'Printed at %s.', 'waitcast' ), $time ),
			'no_paper'     => __( 'The printer is out of paper. Load a roll and test again.', 'waitcast' ),
			'disconnected' => __( 'The printer is not connected to the issuer. Open the printer panel on the issuer to connect it.', 'waitcast' ),
			'none'         => __( 'No printer was ever connected on the issuer. Use Configure printer.', 'waitcast' ),
			'no_sample'    => __( 'The location has no active service to print as a sample.', 'waitcast' ),
			default        => __( 'The printer did not take the paper. Check its cable or Bluetooth and test again.', 'waitcast' ),
		};
	}

	/**
	 * The stored request, read leniently, or null.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return Request|null
	 */
	private static function stored( array $device ): ?array {
		$raw = Printing::settings( $device )[ self::KEY ] ?? null;
		if ( ! is_array( $raw ) || ! is_string( $raw['id'] ?? null ) || ! is_int( $raw['until'] ?? null ) ) {
			return null;
		}
		$result = in_array( $raw['result'] ?? null, self::RESULTS, true ) ? (string) $raw['result'] : null;
		return array(
			'id'     => $raw['id'],
			'until'  => $raw['until'],
			'result' => $result,
			'at'     => null !== $result && is_int( $raw['at'] ?? null ) ? $raw['at'] : null,
			// A request stored before the table test (#610) is a ticket's.
			'paper'  => in_array( $raw['paper'] ?? null, self::PAPERS, true ) ? (string) $raw['paper'] : self::PAPERS[0],
		);
	}

	/**
	 * An active issuer's row, or why it is not one.
	 *
	 * @param int $id The device's id.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function issuer( int $id ): array|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		return $device;
	}
}

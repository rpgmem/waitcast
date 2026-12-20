<?php
/**
 * What a manager learns of a device.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Devices;

use WaitCast\Issuer\Printing;
use WaitCast\Model\Devices;
use WaitCast\Plugin;
use WaitCast\Settings;

/**
 * When a device was last seen, and what it says about itself.
 *
 * A panel asks every two seconds, so writing each request would turn every
 * poll into a write. "Last seen" is written at most once per
 * {@see Settings::seenInterval()} (60 seconds to an hour), and a device counts
 * as online while it was seen within twice that interval, which leaves one
 * missed write of slack.
 *
 * The report holds what the manager can act on and nothing that identifies a
 * person or a network: the app's version, whether the device has a voice in
 * the site's language, whether it runs in fullscreen, its media cache and
 * its limit, the items it has not downloaded yet, the items that do not fit
 * the limit (#238), the items set aside because what the site sent did not
 * match them (#243), the screen items that stopped before reaching the
 * screen and are skipped, with the step the last one waited on (#256), and
 * how often it failed to reach the site in the last hour, and how far its
 * clock is from the site's, in seconds (#266). No address and no user agent.
 *
 * A panel counts apart the polls that got no answer (`failures`, the
 * connection on its side) and the ones the site answered with an error
 * (`site_errors`: a 5xx, the 503 of WordPress's maintenance mode while a
 * plugin updates), so an update never reads as the panel's connection
 * (#281).
 *
 * Three fields are the server's, never the device's: `pending_since`, when
 * the items still to download first appeared, and `failed_at` and
 * `site_error_at`, the last of each kind of failure as an instant, worked
 * out from the seconds the device says passed since, so a device's wrong
 * clock never shows.
 *
 * A panel counts the calls its browser took and never said in the last
 * hour (`voice_failures`), kept like the other failures as the instant
 * `voice_failure_at`, so a voice that falls silent while the chime still
 * plays shows on Devices instead of passing unseen. An online video that
 * would not play (#652) is counted the same way, `stream_failures` kept as
 * the instant `stream_failure_at`.
 *
 * An issuer that prints (#599) reports its printer's state in `printer`
 * ({@see self::PRINTER_STATES}) and the seconds since it last printed, kept
 * as the instant `printed_at`, the server's too. Only the two states that
 * stop tickets from printing are warnings; an issuer reports `disconnected`
 * only once a printer was connected there, so one that never had a printer
 * raises nothing.
 *
 * An issuer that prints through the local bridge (#605) also says whether
 * it found the bridge (`bridge`, {@see self::BRIDGE_STATES}) and its version;
 * `outdated` is the issuer's verdict on the bridge's API, never its release,
 * so a release that did not change the bridge never raises it. The name of
 * the printer open there travels in `printer_name`, for the list, and a USB
 * printer's vendor id in `printer_vendor`, which suggests its brand (#610).
 *
 * A new requirement of a device gets a field in the report, typed by
 * {@see self::clean()}, and a warning here.
 *
 * @phpstan-import-type Device from Devices
 * @phpstan-type Health array{version: string, voice: bool|null, fullscreen: bool|null, cache_bytes: int|null, cache_limit: int|null, pending_items: int|null, excluded_items: int|null, short_bytes: int|null, rejected_items: int|null, stalled_items: int|null, stall_step: string|null, failures: int|null, site_errors: int|null, clock_offset: int|null, pending_since: int|null, failed_at: int|null, site_error_at: int|null, voice_failures: int|null, voice_failure_at: int|null, stream_failures: int|null, stream_failure_at: int|null, update_hold: list<string>|null, printer: string|null, printed_at: int|null, printer_name: string|null, printer_vendor: int|null, bridge: string|null, bridge_version: string|null}
 */
final class DeviceHealth {

	public const WARN_OFFLINE        = 'offline';
	public const WARN_OUTDATED       = 'outdated';
	public const WARN_NOT_FULLSCREEN = 'not_fullscreen';
	public const WARN_NO_VOICE       = 'no_voice';
	public const WARN_PENDING_MEDIA  = 'pending_media';
	public const WARN_MEDIA_TOO_BIG  = 'media_too_big';
	public const WARN_UNSTABLE       = 'unstable';
	public const WARN_SITE_ERRORS    = 'site_errors';
	public const WARN_VOICE_FAILED   = 'voice_failed';
	public const WARN_STREAM_FAILED  = 'stream_failed';
	public const WARN_MEDIA_MISMATCH = 'media_mismatch';
	public const WARN_CONTENT_STUCK  = 'content_stuck';
	public const WARN_CLOCK_OFF      = 'clock_off';

	/**
	 * The issuer's printer has no paper (#599).
	 */
	public const WARN_PRINTER_PAPER = 'printer_paper';

	/**
	 * The issuer's printer was connected and no longer is (#599).
	 */
	public const WARN_PRINTER_GONE = 'printer_disconnected';

	/**
	 * What an issuer may say of its printer: none was ever connected, it is
	 * ready, it has no paper, or it was connected and no longer is.
	 */
	public const PRINTER_STATES = array( 'none', 'ready', 'no_paper', 'disconnected' );

	/**
	 * The issuer did not find the local bridge on its computer (#605).
	 */
	public const WARN_BRIDGE_MISSING = 'bridge_missing';

	/**
	 * The bridge answers, but no printer was chosen on it (#605).
	 */
	public const WARN_BRIDGE_NO_PRINTER = 'bridge_no_printer';

	/**
	 * The bridge speaks an API this version of the issuer does not (#605).
	 */
	public const WARN_BRIDGE_OUTDATED = 'bridge_outdated';

	/**
	 * What an issuer may say of the local bridge: found, not found, or found
	 * speaking another API.
	 */
	public const BRIDGE_STATES = array( 'found', 'missing', 'outdated' );

	/**
	 * The longest printer name kept, in characters.
	 */
	public const PRINTER_NAME_MAX = 80;

	/**
	 * How far a panel's clock may be from the site's, in seconds, before the
	 * Devices screen says so (#266). The panel follows the site's time either
	 * way; a clock this far off is worth fixing on the computer.
	 */
	public const CLOCK_TOLERANCE = 2 * MINUTE_IN_SECONDS;

	/**
	 * The steps a screen item can stop at on a panel (#256), as the player
	 * names them; anything else is unknown.
	 */
	public const STALL_STEPS = array( 'show', 'source', 'sourced', 'no-source', 'decode', 'first-frame' );

	/**
	 * Why an outdated device has not reloaded into the newer page (#416),
	 * as its health report names them: what the app waits for (a message
	 * or emergency notice on screen, a call lit, people waiting, the next
	 * item on the stage, someone at the issuer), then what the device
	 * itself refuses ({@see self::HOLDS_STOP}).
	 */
	public const HOLDS = array( 'alert', 'calling', 'waiting', 'stage', 'busy', 'sound', 'repeat', 'storage' );

	/**
	 * The reasons that keep a device on the old page until someone acts:
	 * its sound needs a tap, it already reloaded for this version and
	 * still runs the old page, or the browser keeps no storage.
	 */
	public const HOLDS_STOP = array( 'sound', 'repeat', 'storage' );

	/**
	 * How long a connection failure keeps the unstable warning, in seconds.
	 */
	public const UNSTABLE_FOR = HOUR_IN_SECONDS;

	/**
	 * The failures a device counts over the last hour (#688), one entry each:
	 * the count's key in the report, the server's instant of the last one
	 * (`at`), the seconds since it that the device sends (`ago`), the warning
	 * it raises for {@see self::UNSTABLE_FOR}, the device kinds it applies to,
	 * the line of the panel's diagnostic card, and the Devices message for a
	 * count, with the count and a time of day as its placeholders. Every reader goes through this table, so a new
	 * counter is one entry here, its keys in the types below and in the
	 * report's shape, and its increment in the device's script
	 * (`WaitCast.lastHour()`).
	 *
	 * @return array<'failures'|'site_errors'|'voice_failures'|'stream_failures', array{at: 'failed_at'|'site_error_at'|'voice_failure_at'|'stream_failure_at', ago: string, warning: string, kinds: list<string>, label: string, message: \Closure(int): string}>
	 */
	public static function counters(): array {
		$both  = array( Devices::KIND_PANEL, Devices::KIND_ISSUER );
		$panel = array( Devices::KIND_PANEL );
		return array(
			'failures'        => array(
				'at'      => 'failed_at',
				'ago'     => 'failure_ago',
				'warning' => self::WARN_UNSTABLE,
				'kinds'   => $both,
				'label'   => __( 'Unanswered polls, last hour', 'waitcast' ),
				/* translators: 1: a number of failed requests, 2: a time of day. */
				'message' => static fn( int $count ): string => _n( 'Unstable connection: %1$d failure in the last hour, the last at %2$s', 'Unstable connection: %1$d failures in the last hour, the last at %2$s', $count, 'waitcast' ),
			),
			'site_errors'     => array(
				'at'      => 'site_error_at',
				'ago'     => 'site_error_ago',
				'warning' => self::WARN_SITE_ERRORS,
				'kinds'   => $both,
				'label'   => __( 'Site errors, last hour', 'waitcast' ),
				/* translators: 1: a number of requests the site answered with an error, 2: a time of day. */
				'message' => static fn( int $count ): string => _n( 'The site answered with an error %1$d time in the last hour, the last at %2$s: an update or a site outage, not the device', 'The site answered with an error %1$d times in the last hour, the last at %2$s: an update or a site outage, not the device', $count, 'waitcast' ),
			),
			'voice_failures'  => array(
				'at'      => 'voice_failure_at',
				'ago'     => 'voice_failure_ago',
				'warning' => self::WARN_VOICE_FAILED,
				'kinds'   => $panel,
				'label'   => __( 'Calls not said, last hour', 'waitcast' ),
				/* translators: 1: a number of calls the voice did not say, 2: a time of day. */
				'message' => static fn( int $count ): string => _n( 'The voice did not say %1$d call in the last hour, the last at %2$s: only the chime played. Restart the browser on the panel', 'The voice did not say %1$d calls in the last hour, the last at %2$s: only the chime played. Restart the browser on the panel', $count, 'waitcast' ),
			),
			'stream_failures' => array(
				'at'      => 'stream_failure_at',
				'ago'     => 'stream_failure_ago',
				'warning' => self::WARN_STREAM_FAILED,
				'kinds'   => $panel,
				'label'   => __( 'Online videos not played, last hour', 'waitcast' ),
				/* translators: 1: a number of times an online video would not play, 2: a time of day. */
				'message' => static fn( int $count ): string => _n( 'An online video did not play %1$d time in the last hour, the last at %2$s: the panel showed the next item. Check the video\'s address, and that the video or stream is still on', 'An online video did not play %1$d times in the last hour, the last at %2$s: the panel showed the next item. Check the video\'s address, and that the video or stream is still on', $count, 'waitcast' ),
			),
		);
	}

	/**
	 * Record that a device was seen, once per interval at most.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @phpstan-param Device $device
	 * @param int                  $now    Unix UTC timestamp.
	 */
	public static function seen( array $device, int $now ): void {
		$interval = Settings::seenInterval();
		if ( null !== $device['last_seen_at'] && $now - $device['last_seen_at'] < $interval ) {
			return;
		}
		Devices::seen( $device['id'], $now, $interval );
	}

	/**
	 * Store a device's report. An unchanged report inside the interval writes
	 * nothing, so a device may send it as often as it likes.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @phpstan-param Device $device
	 * @param array<string, mixed> $input  What the device sent.
	 * @param int                  $now    Unix UTC timestamp.
	 * @return Health What was kept.
	 */
	public static function report( array $device, array $input, int $now ): array {
		$health   = self::clean( $input );
		$previous = self::stored( $device );

		// Kept from the first report that had items to download.
		$health['pending_since'] = null;
		if ( ( $health['pending_items'] ?? 0 ) > 0 ) {
			$health['pending_since'] = ( $previous['pending_items'] ?? 0 ) > 0 && null !== ( $previous['pending_since'] ?? null ) ? $previous['pending_since'] : $now;
		}

		foreach ( self::counters() as $key => $counter ) {
			$health[ $counter['at'] ] = self::lastAt( $health[ $key ] ?? null, $input[ $counter['ago'] ] ?? null, $previous[ $counter['at'] ] ?? null, $now );
		}
		$printed              = self::count( $input['printed_ago'] ?? null );
		$health['printed_at'] = null === $printed ? ( $previous['printed_at'] ?? null ) : intdiv( max( 0, $now - $printed ), MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS;

		$json = (string) wp_json_encode( $health );
		if ( $json !== $device['health'] || null === $device['last_seen_at'] || $now - $device['last_seen_at'] >= Settings::seenInterval() ) {
			Devices::report( $device['id'], $json, $now );
		}
		return $health;
	}

	/**
	 * The instant of the last failure of a kind, to the minute so an unchanged
	 * report stays unchanged, from the seconds the device says passed since;
	 * the stored one when the device says nothing new.
	 *
	 * @param int|null $count    The failures of the kind in the last hour.
	 * @param mixed    $ago      The seconds since the last, as sent.
	 * @param mixed    $previous The instant stored before.
	 * @param int      $now      Unix UTC timestamp.
	 */
	private static function lastAt( ?int $count, mixed $ago, mixed $previous, int $now ): ?int {
		$ago = self::count( $ago );
		if ( ( $count ?? 0 ) > 0 && null !== $ago && $ago <= self::UNSTABLE_FOR ) {
			return intdiv( $now - $ago, MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS;
		}
		return self::count( $previous );
	}

	/**
	 * A report with only the fields it may hold, each of its type. A field
	 * the device did not send, or sent of another type, is null: unknown,
	 * which raises no warning.
	 *
	 * @param array<string, mixed> $input What the device sent.
	 * @return Health
	 */
	public static function clean( array $input ): array {
		$version = $input['version'] ?? '';
		return array(
			'version'           => is_string( $version ) && 1 === preg_match( '/^[0-9A-Za-z.\-]{1,20}$/', $version ) ? $version : '',
			'voice'             => self::flag( $input['voice'] ?? null ),
			'fullscreen'        => self::flag( $input['fullscreen'] ?? null ),
			'cache_bytes'       => self::count( $input['cache_bytes'] ?? null ),
			'cache_limit'       => self::count( $input['cache_limit'] ?? null ),
			'pending_items'     => self::count( $input['pending_items'] ?? null ),
			'excluded_items'    => self::count( $input['excluded_items'] ?? null ),
			'short_bytes'       => self::count( $input['short_bytes'] ?? null ),
			'rejected_items'    => self::count( $input['rejected_items'] ?? null ),
			'stalled_items'     => self::count( $input['stalled_items'] ?? null ),
			'stall_step'        => in_array( $input['stall_step'] ?? null, self::STALL_STEPS, true ) ? $input['stall_step'] : null,
			'failures'          => self::count( $input['failures'] ?? null ),
			'site_errors'       => self::count( $input['site_errors'] ?? null ),
			'clock_offset'      => is_int( $input['clock_offset'] ?? null ) ? $input['clock_offset'] : null,
			'pending_since'     => self::count( $input['pending_since'] ?? null ),
			'failed_at'         => self::count( $input['failed_at'] ?? null ),
			'site_error_at'     => self::count( $input['site_error_at'] ?? null ),
			'voice_failures'    => self::count( $input['voice_failures'] ?? null ),
			'voice_failure_at'  => self::count( $input['voice_failure_at'] ?? null ),
			'stream_failures'   => self::count( $input['stream_failures'] ?? null ),
			'stream_failure_at' => self::count( $input['stream_failure_at'] ?? null ),
			'update_hold'       => self::holds( $input['update_hold'] ?? null ),
			'printer'           => in_array( $input['printer'] ?? null, self::PRINTER_STATES, true ) ? $input['printer'] : null,
			'printed_at'        => self::count( $input['printed_at'] ?? null ),
			'printer_name'      => self::name( $input['printer_name'] ?? null ),
			'printer_vendor'    => is_int( $input['printer_vendor'] ?? null ) && $input['printer_vendor'] >= 0 && $input['printer_vendor'] <= 0xFFFF ? $input['printer_vendor'] : null,
			'bridge'            => in_array( $input['bridge'] ?? null, self::BRIDGE_STATES, true ) ? $input['bridge'] : null,
			'bridge_version'    => is_string( $input['bridge_version'] ?? null ) && 1 === preg_match( '/^[0-9A-Za-z.\-+]{1,32}$/', $input['bridge_version'] ) ? $input['bridge_version'] : null,
		);
	}

	/**
	 * A printer's name as a device reports it: plain text on one line, cut
	 * at {@see self::PRINTER_NAME_MAX}; null when there is none.
	 *
	 * @param mixed $value The value sent.
	 */
	private static function name( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value ) );
		return '' === $name ? null : mb_substr( $name, 0, self::PRINTER_NAME_MAX );
	}

	/**
	 * The reasons an outdated device names, known ones only, each once, in
	 * the order sent; null when the device sent no list, which an older
	 * page never does.
	 *
	 * @param mixed $value The value sent.
	 * @return list<string>|null
	 */
	private static function holds( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$holds = array();
		foreach ( $value as $hold ) {
			if ( is_string( $hold ) && in_array( $hold, self::HOLDS, true ) && ! in_array( $hold, $holds, true ) ) {
				$holds[] = $hold;
			}
		}
		return $holds;
	}

	/**
	 * A device as the manager's list shows it: its public fields, when it was
	 * last seen, whether it is online, its last report and what needs a look.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param int                  $now    Unix UTC timestamp.
	 * @return array<string, mixed>
	 */
	public static function describe( array $device, int $now ): array {
		$seen   = isset( $device['last_seen_at'] ) ? (int) $device['last_seen_at'] : null;
		$online = null !== $seen && $now - $seen <= 2 * Settings::seenInterval();
		$health = self::stored( $device );

		$warnings = array();
		if ( ! $online ) {
			$warnings[] = self::WARN_OFFLINE;
		}
		if ( null !== $health ) {
			if ( '' !== $health['version'] && Plugin::VERSION !== $health['version'] ) {
				$warnings[] = self::WARN_OUTDATED;
			}
			if ( false === $health['fullscreen'] ) {
				$warnings[] = self::WARN_NOT_FULLSCREEN;
			}
			if ( Devices::KIND_PANEL === ( $device['kind'] ?? '' ) ) {
				if ( false === $health['voice'] ) {
					$warnings[] = self::WARN_NO_VOICE;
				}
				if ( ( $health['pending_items'] ?? 0 ) > 0 ) {
					$warnings[] = self::WARN_PENDING_MEDIA;
				}
				if ( ( $health['excluded_items'] ?? 0 ) > 0 ) {
					$warnings[] = self::WARN_MEDIA_TOO_BIG;
				}
				if ( ( $health['rejected_items'] ?? 0 ) > 0 ) {
					$warnings[] = self::WARN_MEDIA_MISMATCH;
				}
				if ( ( $health['stalled_items'] ?? 0 ) > 0 ) {
					$warnings[] = self::WARN_CONTENT_STUCK;
				}
				if ( null !== $health['clock_offset'] && abs( $health['clock_offset'] ) > self::CLOCK_TOLERANCE ) {
					$warnings[] = self::WARN_CLOCK_OFF;
				}
			}
			if ( Devices::KIND_ISSUER === ( $device['kind'] ?? '' ) ) {
				if ( 'no_paper' === $health['printer'] ) {
					$warnings[] = self::WARN_PRINTER_PAPER;
				}
				$bridge = self::bridgeWarnings( $device, $health );
				// A bridge not found loses its printer too: one warning says it.
				if ( 'disconnected' === $health['printer'] && array() === $bridge ) {
					$warnings[] = self::WARN_PRINTER_GONE;
				}
				array_push( $warnings, ...$bridge );
			}
			foreach ( self::counters() as $key => $counter ) {
				if ( in_array( $device['kind'] ?? '', $counter['kinds'], true ) && self::failing( $health, $key, $now ) ) {
					$warnings[] = $counter['warning'];
				}
			}
		}

		return Devices::public( $device ) + array(
			'last_seen_at' => $seen,
			'online'       => $online,
			'health'       => $health,
			'warnings'     => $warnings,
		);
	}

	/**
	 * What the local bridge needs a look for (#605), for an issuer that
	 * prints through it: not found, out of date, or found with no printer
	 * chosen. Nothing while it prints another way, whatever an older report
	 * said.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param array<string, mixed> $health A cleaned report.
	 * @phpstan-param Health $health
	 * @return list<string>
	 */
	public static function bridgeWarnings( array $device, array $health ): array {
		$printing = Printing::of( $device );
		if ( ! $printing['print'] || 'bridge' !== $printing['connection'] ) {
			return array();
		}
		return match ( true ) {
			'missing' === $health['bridge']                                => array( self::WARN_BRIDGE_MISSING ),
			'outdated' === $health['bridge']                               => array( self::WARN_BRIDGE_OUTDATED ),
			'found' === $health['bridge'] && 'none' === $health['printer'] => array( self::WARN_BRIDGE_NO_PRINTER ),
			default                                                        => array(),
		};
	}

	/**
	 * Whether a report tells of a failure of a counter within the last hour
	 * ({@see self::counters()}): counted, and the last one recent.
	 *
	 * @param array<string, mixed> $health A cleaned report.
	 * @param string               $key    The counter's key.
	 * @param int                  $now    Unix UTC timestamp.
	 */
	public static function failing( array $health, string $key, int $now ): bool {
		$counter = self::counters()[ $key ] ?? null;
		if ( null === $counter ) {
			return false;
		}
		$at = $health[ $counter['at'] ] ?? null;
		return is_int( $health[ $key ] ?? null ) && $health[ $key ] > 0 && is_int( $at ) && $now - $at < self::UNSTABLE_FOR;
	}

	/**
	 * A device's stored report, cleaned, or null when it has none.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return Health|null
	 */
	private static function stored( array $device ): ?array {
		$stored = is_string( $device['health'] ?? null ) ? json_decode( $device['health'], true ) : null;
		return is_array( $stored ) ? self::clean( $stored ) : null;
	}

	/**
	 * A yes/no field, or null when it is not one.
	 *
	 * @param mixed $value The value sent.
	 */
	private static function flag( mixed $value ): ?bool {
		return is_bool( $value ) ? $value : null;
	}

	/**
	 * A non-negative count, or null when it is not one.
	 *
	 * @param mixed $value The value sent.
	 */
	private static function count( mixed $value ): ?int {
		return is_int( $value ) && $value >= 0 ? $value : null;
	}
}

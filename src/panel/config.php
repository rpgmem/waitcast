<?php
/**
 * A panel's own configuration.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Model\Devices;
use WaitCast\Model\Queues;
use WaitCast\Color;
use WaitCast\Settings;
use WP_Error;

/**
 * How one panel shows the queue (#26): its layout and orientation, its two
 * colours, how many next tickets, whether a name shows, which of the logo,
 * the clock show, which of the playing track's name, artist and album the
 * playlist names (#121), whether the position dots show on media
 * and on posts (#119), which queues of its location, and how many more times
 * a call is spoken (#30), how long a call stays highlighted and whether
 * the screen goes dark while the location is closed (#239), and its own
 * chime, content and stream volumes (#1019), each null to follow the site's.
 *
 * Stored as JSON in the device's `settings` column. Reading is lenient (a
 * value that no longer fits falls back to its default, so a panel always
 * draws); saving is strict, and refuses a colour pair below
 * {@see GRAPHIC_RATIO}, the contrast WCAG asks of graphics, which the call's
 * block is. The text on each colour is black or white, whichever contrasts
 * more, which always reaches {@see TEXT_RATIO}.
 *
 * @phpstan-type Values array{layout: string, theme: string, orientation: string, accent: string, background: string, next_count: int, repeat: int, highlight: int, names: string, logo: bool, clock: bool, weather: bool, track_title: bool, track_artist: bool, track_album: bool, now_playing: bool, dots_media: bool, dots_posts: bool, dark_closed: bool, priority_badge: bool, show_service: bool, show_place: bool, wake: bool, wake_first: bool, wake_idle: int, idle_title: string, idle_text: string, chime_volume: ?int, content_volume: ?int, stream_volume: ?int, queues: list<int>}
 */
final class Config {

	/**
	 * The layouts: (a) a ticket strip beside the content, (b) the call takes
	 * the content's place for a moment, (c) the call over the content, (d)
	 * content only, with no tickets. More join through `waitcast_panel_layouts`
	 * ({@see Layouts}), and the configuration accepts any of them.
	 */
	public const BUILTIN_LAYOUTS = array( 'a', 'b', 'c', 'd' );

	public const LAYOUT_CONTENT_ONLY = 'd';

	public const ORIENTATIONS = array( 'landscape', 'portrait' );

	/**
	 * Whether the panel shows a name: as the global setting says, always, or
	 * never.
	 */
	public const NAMES = array( 'inherit', 'show', 'hide' );

	/**
	 * The texts shown when nobody waits (#560), each with its most characters.
	 *
	 * @var array<string, int>
	 */
	public const TEXTS = array(
		'idle_title' => 40,
		'idle_text'  => 80,
	);

	/**
	 * The yes/no settings.
	 */
	public const SWITCHES = array( 'logo', 'clock', 'weather', 'track_title', 'track_artist', 'track_album', 'now_playing', 'dots_media', 'dots_posts', 'dark_closed', 'priority_badge', 'show_service', 'show_place', 'wake', 'wake_first' );

	public const NEXT_MAX = 10;

	/**
	 * How many more times a call may be spoken after the first: the epic's
	 * decision 3 allows up to two, off by default.
	 */
	public const REPEAT_MAX = 2;

	/**
	 * How many seconds a call stays highlighted before its block turns
	 * neutral (#239): a static amber block is what marks a screen.
	 */
	public const HIGHLIGHT_MIN = 10;

	public const HIGHLIGHT_MAX = 120;

	/**
	 * The minutes without movement after which a ticket arriving at the
	 * panel's queues raises the new-ticket alert (#545), and their step.
	 */
	public const WAKE_IDLE_MIN = 10;

	public const WAKE_IDLE_MAX = 120;

	public const WAKE_IDLE_STEP = 5;

	/**
	 * The panel's own volumes (#1019), in percent, each with the bounds of
	 * the site's on Settings → Sound. Null follows the site's.
	 *
	 * @var array<string, array{int, int}>
	 */
	public const VOLUMES = array(
		'chime_volume'   => array( Settings::CHIME_VOLUME_MIN, Settings::CHIME_VOLUME_MAX ),
		'content_volume' => array( Settings::CONTENT_VOLUME_MIN, Settings::CONTENT_VOLUME_MAX ),
		'stream_volume'  => array( Settings::STREAM_VOLUME_MIN, Settings::STREAM_VOLUME_MAX ),
	);

	public const ACCENT_DEFAULT = '#f5b942';

	public const BACKGROUND_DEFAULT = '#0f1720';

	public const GRAPHIC_RATIO = 3.0;

	public const TEXT_RATIO = 4.5;

	/**
	 * A new panel's configuration.
	 *
	 * @return Values
	 */
	public static function defaults(): array {
		return array(
			'layout'         => 'a',
			'theme'          => Themes::DEFAULT,
			'orientation'    => 'landscape',
			'accent'         => self::ACCENT_DEFAULT,
			'background'     => self::BACKGROUND_DEFAULT,
			'next_count'     => 3,
			'repeat'         => 0,
			'highlight'      => 20,
			'names'          => 'inherit',
			'logo'           => true,
			'clock'          => true,
			'weather'        => true,
			'track_title'    => true,
			'track_artist'   => true,
			'track_album'    => false,
			'now_playing'    => false,
			'dots_media'     => true,
			'dots_posts'     => true,
			// Burn-in protection (#239): on by default, and it outranks "Always".
			'dark_closed'    => true,
			// A priority call and a priority ticket in the lists carry the
			// priority badge (#428): on by default.
			'priority_badge' => true,
			// The service on the call and the next list (#589): off for a new
			// panel; the panels saved before it keep it (ShowServiceMigration).
			'show_service'   => false,
			// A panel of several queues says where the called ticket's queue
			// is (#589): on by default.
			'show_place'     => true,
			// The new-ticket alert after the queues were idle (#545): on,
			// after 10 minutes, but not for the day's first ticket.
			'wake'           => true,
			'wake_first'     => false,
			'wake_idle'      => self::WAKE_IDLE_MIN,
			// The texts shown when nobody waits (#560): empty is the
			// panel's own translated text.
			'idle_title'     => '',
			'idle_text'      => '',
			// The site's volumes (#1019), until the panel is given its own.
			'chime_volume'   => null,
			'content_volume' => null,
			'stream_volume'  => null,
			'queues'         => array(),
		);
	}

	/**
	 * A device's configuration as the panel draws it.
	 *
	 * @param array<string, mixed> $device The device.
	 * @return Values
	 */
	public static function of( array $device ): array {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$stored = is_array( $stored ) ? $stored : array();
		$values = self::defaults();
		foreach ( array(
			'layout'      => Layouts::ids(),
			'theme'       => Themes::ids(),
			'orientation' => self::ORIENTATIONS,
			'names'       => self::NAMES,
		) as $key => $allowed ) {
			if ( in_array( $stored[ $key ] ?? null, $allowed, true ) ) {
				$values[ $key ] = $stored[ $key ];
			}
		}
		$accent     = self::color( $stored['accent'] ?? null );
		$background = self::color( $stored['background'] ?? null );
		if ( null !== $accent && null !== $background && Color::contrast( $accent, $background ) >= self::GRAPHIC_RATIO ) {
			$values['accent']     = $accent;
			$values['background'] = $background;
		}
		if ( is_int( $stored['next_count'] ?? null ) ) {
			$values['next_count'] = min( self::NEXT_MAX, max( 0, $stored['next_count'] ) );
		}
		if ( is_int( $stored['repeat'] ?? null ) ) {
			$values['repeat'] = min( self::REPEAT_MAX, max( 0, $stored['repeat'] ) );
		}
		if ( is_int( $stored['highlight'] ?? null ) ) {
			$values['highlight'] = min( self::HIGHLIGHT_MAX, max( self::HIGHLIGHT_MIN, $stored['highlight'] ) );
		}
		if ( is_int( $stored['wake_idle'] ?? null ) ) {
			$values['wake_idle'] = self::wakeIdle( $stored['wake_idle'] );
		}
		foreach ( self::SWITCHES as $key ) {
			if ( is_bool( $stored[ $key ] ?? null ) ) {
				$values[ $key ] = $stored[ $key ];
			}
		}
		foreach ( self::TEXTS as $key => $max ) {
			if ( is_string( $stored[ $key ] ?? null ) ) {
				$values[ $key ] = mb_substr( self::text( $stored[ $key ] ), 0, $max );
			}
		}
		foreach ( self::VOLUMES as $key => $bounds ) {
			if ( is_int( $stored[ $key ] ?? null ) ) {
				$values[ $key ] = min( $bounds[1], max( $bounds[0], $stored[ $key ] ) );
			}
		}
		$values['queues'] = self::ids( $stored['queues'] ?? array() );
		return $values;
	}

	/**
	 * Save a panel's configuration: the values given over the stored ones,
	 * each checked.
	 *
	 * @param int                  $device Device id.
	 * @param array<string, mixed> $input  Key => value.
	 * @return Values|WP_Error What was saved.
	 */
	public static function save( int $device, array $input ): array|WP_Error {
		$row = Devices::active( $device, Devices::KIND_PANEL );
		if ( null === $row ) {
			return new WP_Error( 'waitcast_not_panel', __( 'This device is not a panel.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$values = array_merge( self::of( $row ), array_intersect_key( $input, self::defaults() ) );

		foreach ( array(
			'layout'      => Layouts::ids(),
			'theme'       => Themes::ids(),
			'orientation' => self::ORIENTATIONS,
			'names'       => self::NAMES,
		) as $key => $allowed ) {
			if ( ! in_array( $values[ $key ], $allowed, true ) ) {
				return self::invalid( $key );
			}
		}
		$accent     = self::color( $values['accent'] );
		$background = self::color( $values['background'] );
		if ( null === $accent || null === $background ) {
			return self::invalid( null === $accent ? 'accent' : 'background' );
		}
		if ( Color::contrast( $accent, $background ) < self::GRAPHIC_RATIO ) {
			return new WP_Error(
				'waitcast_contrast',
				/* translators: %s: the lowest contrast ratio, such as 3:1. */
				sprintf( __( 'The accent and the background must contrast at least %s:1. Pick a lighter or darker accent.', 'waitcast' ), number_format_i18n( self::GRAPHIC_RATIO ) ),
				array(
					'status' => 400,
					'key'    => 'accent',
				)
			);
		}
		if ( ! is_numeric( $values['next_count'] ) || (int) $values['next_count'] < 0 || (int) $values['next_count'] > self::NEXT_MAX ) {
			return self::invalid( 'next_count' );
		}
		if ( ! is_numeric( $values['repeat'] ) || (int) $values['repeat'] < 0 || (int) $values['repeat'] > self::REPEAT_MAX ) {
			return self::invalid( 'repeat' );
		}
		if ( ! is_numeric( $values['highlight'] ) || (int) $values['highlight'] < self::HIGHLIGHT_MIN || (int) $values['highlight'] > self::HIGHLIGHT_MAX ) {
			return self::invalid( 'highlight' );
		}
		if ( ! is_numeric( $values['wake_idle'] ) || self::wakeIdle( (int) $values['wake_idle'] ) !== (int) $values['wake_idle'] ) {
			return self::invalid( 'wake_idle' );
		}
		foreach ( self::SWITCHES as $key ) {
			if ( ! is_bool( $values[ $key ] ) ) {
				return self::invalid( $key );
			}
		}
		$texts = array();
		foreach ( self::TEXTS as $key => $max ) {
			if ( ! is_string( $values[ $key ] ) || mb_strlen( self::text( $values[ $key ] ) ) > $max ) {
				return self::invalid( $key );
			}
			$texts[ $key ] = self::text( $values[ $key ] );
		}
		$volumes = array();
		foreach ( self::VOLUMES as $key => $bounds ) {
			$volume = self::volume( $values[ $key ], $bounds );
			if ( false === $volume ) {
				return self::invalid( $key );
			}
			$volumes[ $key ] = $volume;
		}
		// The content and the streams stay below the chime, as on the site:
		// a value saved above the panel's cap is refused, not lowered.
		$cap = Settings::contentCap( $volumes['chime_volume'] ?? Settings::chimeVolume() );
		foreach ( array( 'content_volume', 'stream_volume' ) as $key ) {
			if ( null !== $volumes[ $key ] && $volumes[ $key ] > $cap ) {
				return self::invalid( $key );
			}
		}
		$queues = is_array( $values['queues'] ) ? self::ids( $values['queues'] ) : null;
		if ( null === $queues || count( $queues ) !== count( (array) $values['queues'] ) ) {
			return self::invalid( 'queues' );
		}
		foreach ( $queues as $queue ) {
			$found = Queues::find( $queue );
			if ( null === $found || (int) $found['location_id'] !== $row['location_id'] ) {
				return self::invalid( 'queues' );
			}
		}

		$clean = array(
			'layout'         => (string) $values['layout'],
			'theme'          => (string) $values['theme'],
			'orientation'    => (string) $values['orientation'],
			'accent'         => $accent,
			'background'     => $background,
			'next_count'     => (int) $values['next_count'],
			'repeat'         => (int) $values['repeat'],
			'highlight'      => (int) $values['highlight'],
			'names'          => (string) $values['names'],
			'logo'           => $values['logo'],
			'clock'          => $values['clock'],
			'weather'        => $values['weather'],
			'track_title'    => $values['track_title'],
			'track_artist'   => $values['track_artist'],
			'track_album'    => $values['track_album'],
			'now_playing'    => $values['now_playing'],
			'dots_media'     => $values['dots_media'],
			'dots_posts'     => $values['dots_posts'],
			'dark_closed'    => $values['dark_closed'],
			'priority_badge' => $values['priority_badge'],
			'show_service'   => $values['show_service'],
			'show_place'     => $values['show_place'],
			'wake'           => $values['wake'],
			'wake_first'     => $values['wake_first'],
			'wake_idle'      => (int) $values['wake_idle'],
			'idle_title'     => $texts['idle_title'],
			'idle_text'      => $texts['idle_text'],
			'chime_volume'   => $volumes['chime_volume'],
			'content_volume' => $volumes['content_volume'],
			'stream_volume'  => $volumes['stream_volume'],
			'queues'         => $queues,
		);
		$saved = Devices::update( $device, array( 'settings' => Devices::encodeSettings( $clean ) ) );
		if ( $saved instanceof WP_Error ) {
			return $saved;
		}
		Signal::mark( $row['location_id'] );
		return $clean;
	}

	/**
	 * The volumes a panel plays at (#1019), in percent: its own, or the
	 * site's where it has none. The content and the streams are held to the
	 * cap of the chime it plays, so a panel whose chime is lowered lowers
	 * the site's content with it rather than playing music over its calls.
	 *
	 * @param array<string, mixed> $values The configuration.
	 * @phpstan-param Values $values
	 * @return array{chime: int, content: int, stream: int}
	 */
	public static function volumes( array $values ): array {
		$chime = $values['chime_volume'] ?? Settings::chimeVolume();
		$cap   = Settings::contentCap( $chime );
		return array(
			'chime'   => $chime,
			'content' => min( $cap, $values['content_volume'] ?? Settings::contentVolume() ),
			'stream'  => min( $cap, $values['stream_volume'] ?? Settings::streamVolume() ),
		);
	}

	/**
	 * A volume as saved: null for none (an empty field), a whole number
	 * within its bounds, or false when it is neither.
	 *
	 * @param mixed           $value  The value.
	 * @param array{int, int} $bounds The fewest and the most.
	 */
	private static function volume( mixed $value, array $bounds ): int|false|null {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			$volume = (int) $value;
			return $volume >= $bounds[0] && $volume <= $bounds[1] ? $volume : false;
		}
		return false;
	}

	/**
	 * A text as the panel shows it: plain, on one line, trimmed.
	 *
	 * @param string $text The text.
	 */
	private static function text( string $text ): string {
		return trim( sanitize_text_field( $text ) );
	}

	/**
	 * Idle minutes held to their range and rounded down to their step.
	 *
	 * @param int $minutes The minutes.
	 */
	public static function wakeIdle( int $minutes ): int {
		$minutes = min( self::WAKE_IDLE_MAX, max( self::WAKE_IDLE_MIN, $minutes ) );
		return $minutes - ( $minutes - self::WAKE_IDLE_MIN ) % self::WAKE_IDLE_STEP;
	}

	/**
	 * Whether a panel with this configuration shows names.
	 *
	 * @param array<string, mixed> $values The configuration.
	 * @phpstan-param Values $values
	 */
	public static function showsName( array $values ): bool {
		return 'inherit' === $values['names'] ? Settings::panelNames() : 'show' === $values['names'];
	}

	/**
	 * A colour in `#rrggbb`, lowercase, or null.
	 *
	 * @param mixed $value The value.
	 */
	private static function color( mixed $value ): ?string {
		return Color::hex( $value );
	}

	/**
	 * Positive integer ids, unique, in order.
	 *
	 * @param mixed $value The value.
	 * @return list<int>
	 */
	private static function ids( mixed $value ): array {
		$ids = array();
		foreach ( is_array( $value ) ? $value : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 && ! in_array( (int) $id, $ids, true ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * The error for a value that does not fit; its data names the setting,
	 * so a form can mark the field.
	 *
	 * @param string $key The setting.
	 */
	private static function invalid( string $key ): WP_Error {
		return new WP_Error(
			'waitcast_invalid_setting',
			/* translators: %s: a setting's key. */
			sprintf( __( 'The panel setting "%s" is not valid.', 'waitcast' ), $key ),
			array(
				'status' => 400,
				'key'    => $key,
			)
		);
	}
}

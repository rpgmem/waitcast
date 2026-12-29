<?php
/**
 * WaitCast → Devices → a panel's configuration.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Devices\Relocation;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Panel\Config;
use WaitCast\Panel\Layouts;
use WaitCast\Panel\Themes;
use WP_Error;

/**
 * A panel's configuration on the devices screen (#50): one form whose post
 * goes through {@see Config::save()}, so the screen and
 * `PUT waitcast/v1/devices/{id}/panel` keep one set of rules. A refusal is
 * kept under the setting's key, which `Config::save()` puts in its error's
 * data, and the form shows what was posted.
 */
final class PanelSettings {

	/**
	 * The yes/no settings, each a checkbox.
	 */
	public const SWITCHES = Config::SWITCHES;

	/**
	 * A device the screen may configure: an active panel.
	 *
	 * @param int $id Device id.
	 * @return array<string, mixed>|null The row, or null.
	 */
	public static function panel( int $id ): ?array {
		$device = Devices::active( $id, Devices::KIND_PANEL );
		if ( null === $device ) {
			return null;
		}
		return $device;
	}

	/**
	 * Save a posted configuration.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Filled with setting => reason on a refusal.
	 * @return string|null Where to go on success, or null to show the errors.
	 */
	public static function process( array $post, array &$errors ): ?string {
		$id     = LocationsPage::int( $post['device'] ?? 0 );
		$device = self::panel( $id );
		if ( null === $device ) {
			$errors['form'] = __( 'This device is not an active panel.', 'waitcast' );
			return null;
		}
		// Another location clears the queue choice (#799): the queues the form
		// listed are the old location's, so a move saves none of them.
		$location = isset( $post['location'] ) ? LocationsPage::int( $post['location'] ) : (int) $device['location_id'];
		$moving   = $location !== (int) $device['location_id'];
		if ( $moving && null === Locations::find( $location ) ) {
			$errors['location'] = Relocation::invalid()->get_error_message();
			return null;
		}
		$input = self::input( $post );
		if ( $moving ) {
			$input['queues'] = array();
		}
		$saved = Config::save( $id, $input );
		if ( $saved instanceof WP_Error ) {
			$data           = $saved->get_error_data();
			$key            = is_array( $data ) && is_string( $data['key'] ?? null ) ? $data['key'] : 'form';
			$errors[ $key ] = self::reason( $key, $saved );
			return null;
		}
		$moved = $moving ? Relocation::move( $id, $location ) : true;
		if ( $moved instanceof WP_Error ) {
			$errors['form'] = $moved->get_error_message();
			return null;
		}
		return DevicesPage::url(
			array(
				'panel' => $id,
				'done'  => 'panel',
			)
		);
	}

	/**
	 * Copy a panel's saved configuration to other panels (#287), each
	 * through {@see Config::save()}, so the rules stay one. The pairing, the
	 * name and the location never travel, being no part of the
	 * configuration; the queues belong to a location, so a panel of another
	 * location keeps its own. A panel that is gone, revoked or refuses the
	 * values is named in the summary and left as it was.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Filled with field => reason on a refusal.
	 * @return string|null Where to go, with the summary, or null to show the errors.
	 */
	public static function copy( array $post, array &$errors ): ?string {
		$id     = LocationsPage::int( $post['device'] ?? 0 );
		$source = self::panel( $id );
		if ( null === $source ) {
			$errors['form'] = __( 'This device is not an active panel.', 'waitcast' );
			return null;
		}
		$targets = array();
		foreach ( is_array( $post['targets'] ?? null ) ? $post['targets'] : array() as $target ) {
			$target = LocationsPage::int( $target );
			if ( $target > 0 && $target !== $id && ! in_array( $target, $targets, true ) ) {
				$targets[] = $target;
			}
		}
		if ( array() === $targets ) {
			$errors['targets'] = __( 'Tick at least one panel to copy to.', 'waitcast' );
			return null;
		}
		$values  = Config::of( $source );
		$copied  = array();
		$refused = array();
		foreach ( $targets as $target ) {
			$row = self::panel( $target );
			if ( null === $row ) {
				$refused[] = $target;
				continue;
			}
			$input = $values;
			if ( (int) $row['location_id'] !== (int) $source['location_id'] ) {
				unset( $input['queues'] );
			}
			if ( Config::save( $target, $input ) instanceof WP_Error ) {
				$refused[] = $target;
				continue;
			}
			$copied[] = $target;
		}
		return DevicesPage::url(
			array(
				'panel'   => $id,
				'done'    => 'copied',
				'copied'  => implode( ',', $copied ),
				'refused' => implode( ',', $refused ),
			)
		);
	}

	/**
	 * The other active panels a configuration may be copied to, by
	 * location, the panel's own location first.
	 *
	 * @param array<string, mixed> $device    The panel's row.
	 * @param array<int, string>   $locations The locations' names, by id.
	 * @return list<array{location: string, same: bool, panels: array<int, string>}>
	 */
	public static function others( array $device, array $locations ): array {
		$groups = array();
		foreach ( Devices::where( array( 'kind' => Devices::KIND_PANEL ), 'label' ) as $row ) {
			if ( (int) $row['id'] === (int) $device['id'] || null !== $row['revoked_at'] ) {
				continue;
			}
			$location = (int) $row['location_id'];
			if ( ! isset( $groups[ $location ] ) ) {
				$groups[ $location ] = array(
					'location' => $locations[ $location ] ?? '',
					'same'     => $location === (int) $device['location_id'],
					'panels'   => array(),
				);
			}
			$groups[ $location ]['panels'][ (int) $row['id'] ] = (string) $row['label'];
		}
		$groups = array_values( $groups );
		usort(
			$groups,
			static fn( array $a, array $b ): int => array( ! $a['same'], strtolower( $a['location'] ) ) <=> array( ! $b['same'], strtolower( $b['location'] ) )
		);
		return $groups;
	}

	/**
	 * What the screen says after a copy: the panels updated and those left
	 * as they were, by name, from the ids the redirect carries.
	 *
	 * @param string $copied  The updated panels' ids, comma-separated.
	 * @param string $refused The refused panels' ids, comma-separated.
	 */
	public static function summary( string $copied, string $refused ): string {
		$names = static function ( string $ids ): array {
			$names = array();
			foreach ( array_filter( array_map( 'intval', explode( ',', $ids ) ) ) as $id ) {
				$row     = Devices::find( $id );
				$names[] = null === $row ? '#' . $id : (string) $row['label'];
			}
			return $names;
		};
		$done  = $names( $copied );
		$left  = $names( $refused );
		$parts = array();
		if ( array() !== $done ) {
			/* translators: %s: a list of panel names. */
			$parts[] = sprintf( __( 'Configuration copied to: %s. Each panel draws it at its next request.', 'waitcast' ), implode( ', ', $done ) );
		}
		if ( array() !== $left ) {
			/* translators: %s: a list of panel names. */
			$parts[] = sprintf( __( 'Left as they were (no longer active panels, or the values did not fit): %s.', 'waitcast' ), implode( ', ', $left ) );
		}
		return implode( ' ', $parts );
	}

	/**
	 * The posted form as {@see Config::save()} takes it. A checkbox left
	 * unticked posts nothing, which here means off; no queue ticked means
	 * every queue, and a volume whose toggle is off follows the site.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, mixed>
	 */
	public static function input( array $post ): array {
		$input = array();
		foreach ( array( 'layout', 'orientation', 'accent', 'background', 'names' ) as $key ) {
			$input[ $key ] = LocationsPage::text( $post[ $key ] ?? '' );
		}
		// A form from before the themes (#777) posts none: the panel keeps its own.
		if ( isset( $post['theme'] ) ) {
			$input['theme'] = LocationsPage::text( $post['theme'] );
		}
		foreach ( array( 'next_count', 'repeat', 'highlight', 'wake_idle', 'idle_title', 'idle_text' ) as $key ) {
			$input[ $key ] = LocationsPage::text( $post[ $key ] ?? '' );
		}
		// A volume whose toggle is off follows the site (#1021): its slider,
		// which always has a value, counts only while the toggle is on.
		foreach ( array_keys( Config::VOLUMES ) as $key ) {
			$input[ $key ] = '1' === ( $post[ $key . '_own' ] ?? '' ) ? LocationsPage::text( $post[ $key ] ?? '' ) : '';
		}
		foreach ( self::SWITCHES as $key ) {
			$input[ $key ] = '1' === ( $post[ $key ] ?? '' );
		}
		$queues          = $post['queues'] ?? array();
		$input['queues'] = is_array( $queues ) ? array_values( array_map( array( LocationsPage::class, 'text' ), $queues ) ) : array( '' );
		return $input;
	}

	/**
	 * What the form shows: the stored configuration, or what a refused form
	 * posted.
	 *
	 * @param array<string, mixed> $device The panel's row.
	 * @param array<string, mixed> $old    What a refused form posted.
	 * @return array{layout: string, theme: string, orientation: string, accent: string, background: string, next_count: string, repeat: string, highlight: string, names: string, logo: bool, clock: bool, weather: bool, track_title: bool, track_artist: bool, track_album: bool, now_playing: bool, dots_media: bool, dots_posts: bool, dark_closed: bool, priority_badge: bool, show_service: bool, show_place: bool, wake: bool, wake_first: bool, wake_idle: string, idle_title: string, idle_text: string, chime_volume: string, content_volume: string, stream_volume: string, queues: list<int>, location: int}
	 */
	public static function values( array $device, array $old ): array {
		$values = Config::of( $device );
		$shown  = array(
			'layout'         => $values['layout'],
			'theme'          => $values['theme'],
			'orientation'    => $values['orientation'],
			'accent'         => $values['accent'],
			'background'     => $values['background'],
			'next_count'     => (string) $values['next_count'],
			'repeat'         => (string) $values['repeat'],
			'highlight'      => (string) $values['highlight'],
			'names'          => $values['names'],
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
			'wake_idle'      => (string) $values['wake_idle'],
			'idle_title'     => $values['idle_title'],
			'idle_text'      => $values['idle_text'],
			// Empty follows the site's volume (#1019).
			'chime_volume'   => null === $values['chime_volume'] ? '' : (string) $values['chime_volume'],
			'content_volume' => null === $values['content_volume'] ? '' : (string) $values['content_volume'],
			'stream_volume'  => null === $values['stream_volume'] ? '' : (string) $values['stream_volume'],
			'queues'         => $values['queues'],
			'location'       => (int) $device['location_id'],
		);
		if ( 'save_panel' !== ( $old['waitcast_action'] ?? '' ) || LocationsPage::int( $old['device'] ?? 0 ) !== (int) $device['id'] ) {
			return $shown;
		}
		$shown['location'] = isset( $old['location'] ) ? LocationsPage::int( $old['location'] ) : $shown['location'];
		$posted            = self::input( $old );
		foreach ( array( 'layout', 'orientation', 'accent', 'background', 'next_count', 'repeat', 'highlight', 'wake_idle', 'idle_title', 'idle_text', 'chime_volume', 'content_volume', 'stream_volume', 'names' ) as $key ) {
			$shown[ $key ] = (string) $posted[ $key ];
		}
		$shown['theme'] = (string) ( $posted['theme'] ?? $shown['theme'] );
		foreach ( self::SWITCHES as $key ) {
			$shown[ $key ] = (bool) $posted[ $key ];
		}
		$shown['queues'] = array_values( array_map( array( LocationsPage::class, 'int' ), (array) $posted['queues'] ) );
		return $shown;
	}

	/**
	 * The layouts the form offers, id => what it is.
	 *
	 * @return array<string, string>
	 */
	public static function layouts(): array {
		$named   = array(
			'a' => __( 'A: the tickets in a strip beside the content', 'waitcast' ),
			'b' => __( 'B: a call takes the content\'s place for a moment', 'waitcast' ),
			'c' => __( 'C: a call shows over the content', 'waitcast' ),
			'd' => __( 'D: content only, no tickets', 'waitcast' ),
		);
		$layouts = array();
		foreach ( Layouts::ids() as $id ) {
			/* translators: %s: a layout's id, added by another plugin. */
			$layouts[ $id ] = $named[ $id ] ?? sprintf( __( 'Layout "%s"', 'waitcast' ), $id );
		}
		return $layouts;
	}

	/**
	 * The themes the form offers, id => name (#777).
	 *
	 * @return array<string, string>
	 */
	public static function themes(): array {
		return array_map( static fn ( array $theme ): string => $theme['label'], Themes::all() );
	}

	/**
	 * The queues of the panel's location, id => name.
	 *
	 * @param int $location The location.
	 * @return array<int, string>
	 */
	public static function queues( int $location ): array {
		$queues = array();
		foreach ( Queues::where( array( 'location_id' => $location ), 'position' ) as $queue ) {
			$queues[ (int) $queue['id'] ] = (string) $queue['name'];
		}
		return $queues;
	}

	/**
	 * A refusal of {@see Config::save()} in words, by the setting it names.
	 *
	 * @param string   $key   The setting.
	 * @param WP_Error $error The refusal.
	 */
	public static function reason( string $key, WP_Error $error ): string {
		return match ( $key ) {
			'accent'      => 'waitcast_contrast' === $error->get_error_code() ? $error->get_error_message() : __( 'Use a colour in the #rrggbb form.', 'waitcast' ),
			'background'  => __( 'Use a colour in the #rrggbb form.', 'waitcast' ),
			/* translators: %d: the most next tickets a panel shows. */
			'next_count'  => sprintf( __( 'Use a whole number from 0 to %d.', 'waitcast' ), Config::NEXT_MAX ),
			/* translators: %d: the most times a call is repeated. */
			'repeat'      => sprintf( __( 'Use a whole number from 0 to %d.', 'waitcast' ), Config::REPEAT_MAX ),
			/* translators: 1: the fewest seconds, 2: the most seconds. */
			'highlight'   => sprintf( __( 'Use a whole number of seconds from %1$d to %2$d.', 'waitcast' ), Config::HIGHLIGHT_MIN, Config::HIGHLIGHT_MAX ),
			/* translators: 1: the fewest minutes, 2: the most minutes, 3: the step. */
			'wake_idle'   => sprintf( __( 'Use whole minutes from %1$d to %2$d, in steps of %3$d.', 'waitcast' ), Config::WAKE_IDLE_MIN, Config::WAKE_IDLE_MAX, Config::WAKE_IDLE_STEP ),
			/* translators: %d: the most characters. */
			'idle_title', 'idle_text' => sprintf( __( 'Use at most %d characters.', 'waitcast' ), Config::TEXTS[ $key ] ),
			/* translators: 1: the lowest volume, 2: the highest volume. */
			'chime_volume', 'content_volume', 'stream_volume' => sprintf( __( 'Use a whole number from %1$d to %2$d, or leave it empty. The content and the streams stay below the chime.', 'waitcast' ), Config::VOLUMES[ $key ][0], Config::VOLUMES[ $key ][1] ),
			'queues'      => __( 'Tick only queues of this panel\'s location.', 'waitcast' ),
			'layout', 'theme', 'orientation', 'names', 'logo', 'clock', 'weather', 'track_title', 'track_artist', 'track_album', 'now_playing', 'dots_media', 'dots_posts', 'dark_closed', 'priority_badge', 'show_service', 'show_place', 'wake', 'wake_first' => __( 'Choose one of the options.', 'waitcast' ),
			default       => $error->get_error_message(),
		};
	}
}

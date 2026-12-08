<?php
/**
 * WaitCast → Devices → a panel's configuration.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Model\Devices;
use WaitCast\Model\Queues;
use WaitCast\Panel\Config;
use WaitCast\Panel\Layouts;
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
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_PANEL !== $device['kind'] || null !== $device['revoked_at'] ) {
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
		$id = LocationsPage::int( $post['device'] ?? 0 );
		if ( null === self::panel( $id ) ) {
			$errors['form'] = __( 'This device is not an active panel.', 'waitcast' );
			return null;
		}
		$saved = Config::save( $id, self::input( $post ) );
		if ( $saved instanceof WP_Error ) {
			$data           = $saved->get_error_data();
			$key            = is_array( $data ) && is_string( $data['key'] ?? null ) ? $data['key'] : 'form';
			$errors[ $key ] = self::reason( $key, $saved );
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
	 * The posted form as {@see Config::save()} takes it. A checkbox left
	 * unticked posts nothing, which here means off; no queue ticked means
	 * every queue.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, mixed>
	 */
	public static function input( array $post ): array {
		$input = array();
		foreach ( array( 'layout', 'orientation', 'accent', 'background', 'names' ) as $key ) {
			$input[ $key ] = LocationsPage::text( $post[ $key ] ?? '' );
		}
		foreach ( array( 'next_count', 'repeat', 'highlight' ) as $key ) {
			$input[ $key ] = LocationsPage::text( $post[ $key ] ?? '' );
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
	 * @return array{layout: string, orientation: string, accent: string, background: string, next_count: string, repeat: string, highlight: string, names: string, logo: bool, clock: bool, weather: bool, track_title: bool, track_artist: bool, track_album: bool, now_playing: bool, dots_media: bool, dots_posts: bool, dark_closed: bool, queues: list<int>}
	 */
	public static function values( array $device, array $old ): array {
		$values = Config::of( $device );
		$shown  = array(
			'layout'       => $values['layout'],
			'orientation'  => $values['orientation'],
			'accent'       => $values['accent'],
			'background'   => $values['background'],
			'next_count'   => (string) $values['next_count'],
			'repeat'       => (string) $values['repeat'],
			'highlight'    => (string) $values['highlight'],
			'names'        => $values['names'],
			'logo'         => $values['logo'],
			'clock'        => $values['clock'],
			'weather'      => $values['weather'],
			'track_title'  => $values['track_title'],
			'track_artist' => $values['track_artist'],
			'track_album'  => $values['track_album'],
			'now_playing'  => $values['now_playing'],
			'dots_media'   => $values['dots_media'],
			'dots_posts'   => $values['dots_posts'],
			'dark_closed'  => $values['dark_closed'],
			'queues'       => $values['queues'],
		);
		if ( 'save_panel' !== ( $old['waitcast_action'] ?? '' ) || LocationsPage::int( $old['device'] ?? 0 ) !== (int) $device['id'] ) {
			return $shown;
		}
		$posted = self::input( $old );
		foreach ( array( 'layout', 'orientation', 'accent', 'background', 'next_count', 'repeat', 'highlight', 'names' ) as $key ) {
			$shown[ $key ] = (string) $posted[ $key ];
		}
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
			'queues'      => __( 'Tick only queues of this panel\'s location.', 'waitcast' ),
			'layout', 'orientation', 'names', 'logo', 'clock', 'weather', 'track_title', 'track_artist', 'track_album', 'now_playing', 'dots_media', 'dots_posts', 'dark_closed' => __( 'Choose one of the options.', 'waitcast' ),
			default       => $error->get_error_message(),
		};
	}
}

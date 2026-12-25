<?php
/**
 * WaitCast → Settings.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Content\Posts;
use WaitCast\Access\Roles;
use WaitCast\Devices\DevicePage;
use WaitCast\Model\Devices;
use WaitCast\Panel\Voice;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;
use WaitCast\Settings;

/**
 * The plugin's settings screen: the general settings, with, under Privacy,
 * the encryption key card that says where the key comes from and helps an
 * administrator put one in `wp-config.php` (a section of its own until #289).
 *
 * The settings save through `options.php` (the Settings API), which checks
 * the screen's nonce and `manage_options` and passes the values through
 * `Settings::sanitize()`. The key is never shown, saved or received: the
 * card only reports which constants are in use, and the suggested key is made
 * in the browser.
 *
 * @phpstan-import-type KeyStatus from Encryption
 */
final class SettingsPage {

	/**
	 * The Settings API group the form posts.
	 */
	public const GROUP = 'waitcast';

	/**
	 * The capability the screen and its save require.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * The settings' sections of the WaitCast page (#92, #125): a form section
	 * posts only its own fields, and {@see self::sanitize()} keeps every other
	 * stored value.
	 */
	public const TAB_GENERAL = Menu::GENERAL;

	/**
	 * The script of the image fields (#152).
	 */
	public const IMAGE_FIELD = 'waitcast-admin-image-field';

	public const TAB_DEVICES = Menu::ISSUING;

	public const TAB_PANELS = Menu::PANELS;

	/**
	 * The image fields' script, for the logo on General (#152) and the
	 * default post image on Content (#106, #566); the caller enqueues the
	 * Media Library it opens.
	 */
	public static function enqueueImageField(): void {
		wp_enqueue_script( self::IMAGE_FIELD, Plugin::asset( 'js/admin-image-field.js' ), array( 'media-editor' ), Plugin::assetVersion( 'js/admin-image-field.js' ), true );
		wp_localize_script(
			self::IMAGE_FIELD,
			'waitcastImageFields',
			array(
				// The logo's custom image has no fallback of its own: the
				// site's logo shows in the other pane.
				'post_image' => Posts::builtInUrl(),
			)
		);
	}

	/**
	 * Register the setting on `admin_init`, where `options.php` looks for it
	 * when the form posts, at the default priority: nothing there depends on
	 * another plugin's order.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'registerSetting' ) );
	}

	/**
	 * Register the option with its sanitizer.
	 */
	public static function registerSetting(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * The posted settings, clamped; anything not an array keeps the stored
	 * values.
	 *
	 * @param mixed $values What the form posted.
	 * @return array{seen_interval: int, issue_rate: int, book_rate: int, revoke_idle: int, panel_names: bool, call_desk: string, call_alone: string, wake_text: string, chime: string, post_image: int, dark_mode: string, logo: int, logo_source: string, pause_reasons: list<array{id: string, label: string}>, forward_reasons: list<array{id: string, label: string}>, wait_target: int, survey: bool, weather_minutes: int, call_volume: int, content_volume: int, loading_logo: bool, follow_accent: string, console_wake: bool}
	 */
	public static function sanitize( mixed $values ): array {
		$stored = Settings::all();
		if ( ! is_array( $values ) ) {
			return $stored;
		}
		if ( is_string( $values['pause_reasons'] ?? null ) ) {
			$reasons = Settings::reasonsFromText( $values['pause_reasons'], $stored['pause_reasons'] );
			if ( null === $reasons ) {
				add_settings_error( Settings::OPTION, 'waitcast_pause_reasons', __( 'Keep at least one pause reason. The previous list was kept.', 'waitcast' ) );
			}
			$values['pause_reasons'] = $reasons ?? $stored['pause_reasons'];
		}
		// Forward reasons may be none at all (#741): an empty list turns the
		// choice off in the console.
		if ( is_string( $values['forward_reasons'] ?? null ) ) {
			$values['forward_reasons'] = Settings::reasonsFromText( $values['forward_reasons'], $stored['forward_reasons'], Settings::FORWARD_REASONS_MAX ) ?? array();
		}
		$clean   = Settings::sanitize( array_merge( $stored, $values ) );
		$refused = array();
		foreach ( self::refusals() as $key => $message ) {
			$posted = is_string( $values[ $key ] ?? null ) ? trim( $values[ $key ] ) : '';
			if ( '' !== $posted && '' === ( $clean[ $key ] ?? '' ) ) {
				$refused[ $key ] = true;
				add_settings_error( Settings::OPTION, 'waitcast_' . $key, $message );
			}
		}
		// One key at a time, so each keeps its type.
		$clean['call_desk']  = isset( $refused['call_desk'] ) ? $stored['call_desk'] : $clean['call_desk'];
		$clean['call_alone'] = isset( $refused['call_alone'] ) ? $stored['call_alone'] : $clean['call_alone'];
		$clean['chime']      = isset( $refused['chime'] ) ? $stored['chime'] : $clean['chime'];
		return $clean;
	}

	/**
	 * What the screen says when a text setting is refused, by key. A refused
	 * value keeps the stored one.
	 *
	 * @return array<string, string>
	 */
	public static function refusals(): array {
		return array(
			'call_desk'  => sprintf(
				/* translators: 1: the token the phrase must contain, 2: the most characters. */
				__( 'The call with a desk must contain %1$s and have at most %2$d characters. The previous phrase was kept.', 'waitcast' ),
				'{{ticket}}',
				Voice::PHRASE_MAX
			),
			'call_alone' => sprintf(
				/* translators: 1: the token the phrase must contain, 2: the most characters. */
				__( 'The call without a desk must contain %1$s and have at most %2$d characters. The previous phrase was kept.', 'waitcast' ),
				'{{ticket}}',
				Voice::PHRASE_MAX
			),
			'chime'      => __( 'The chime must be an address on this site, such as a file in the Media Library. The previous chime was kept.', 'waitcast' ),
		);
	}

	/**
	 * On General the key's script and the logo's image field (#152), on
	 * Panels the Sound card; {@see Menu::enqueue()} calls it on these
	 * sections only.
	 */
	public static function enqueue(): void {
		if ( self::TAB_GENERAL === Menu::current() ) {
			wp_enqueue_media();
			self::enqueueImageField();
		}
		if ( self::TAB_PANELS === Menu::current() ) {
			// The Sound card (#283): the volumes' live rule and a test call,
			// played through the panel's own voice; Site PWA's device library,
			// where it is active, gives the test its spoken phrase.
			do_action( 'site_pwa_device' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which loads its device library.
			// The test call normalises a chime file as a panel does (#318).
			wp_register_script( DevicePage::LOUDNESS_HANDLE, Plugin::asset( 'js/loudness.js' ), array(), Plugin::assetVersion( 'js/loudness.js' ), true );
			// The emergency row's test on this computer plays the red tone (#321).
			wp_enqueue_script( 'waitcast-alert-tones', Plugin::asset( 'js/alert-tones.js' ), array(), Plugin::assetVersion( 'js/alert-tones.js' ), true );
			wp_enqueue_script( 'waitcast-panel-voice', Plugin::asset( 'js/panel-voice.js' ), array( DevicePage::LOUDNESS_HANDLE, 'waitcast-alert-tones' ), Plugin::assetVersion( 'js/panel-voice.js' ), true );
			AdminRest::registerScript();
			wp_enqueue_script( 'waitcast-admin-sound', Plugin::asset( 'js/admin-sound.js' ), array( 'waitcast-panel-voice', AdminRest::SCRIPT ), Plugin::assetVersion( 'js/admin-sound.js' ), true );
			// A test on a panel goes through the REST route (#321).
			wp_localize_script(
				'waitcast-admin-sound',
				'waitcastSound',
				array(
					'root'  => esc_url_raw( rest_url( 'waitcast/v1/devices/' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			);
		}
		if ( self::TAB_GENERAL !== Menu::current() ) {
			return;
		}
		// The Encryption key card sits on General (#289).
		wp_enqueue_script( 'waitcast-admin-key', Plugin::asset( 'js/admin-key.js' ), array(), Plugin::assetVersion( 'js/admin-key.js' ), true );
		wp_localize_script(
			'waitcast-admin-key',
			'waitcastKey',
			array(
				'constant' => Encryption::KEY_CONSTANT,
				'strings'  => array(
					'copied' => __( 'Copied. Paste it into wp-config.php.', 'waitcast' ),
					'manual' => __( 'Select the line and copy it with Ctrl+C.', 'waitcast' ),
				),
			)
		);
	}

	/**
	 * The settings' sections in menu order, each saying whether it is a form
	 * whose Save the side column prints.
	 *
	 * @return array<string, bool>
	 */
	public static function tabs(): array {
		return array(
			self::TAB_GENERAL => true,
			self::TAB_DEVICES => true,
			self::TAB_PANELS  => true,
		);
	}

	/**
	 * The settings' section a request asks for, the first one when it names
	 * none or one that does not exist.
	 *
	 * @param mixed $requested The section.
	 */
	public static function tab( mixed $requested ): string {
		$tab = is_string( $requested ) ? sanitize_key( $requested ) : '';
		return isset( self::tabs()[ $tab ] ) ? $tab : self::TAB_GENERAL;
	}

	/**
	 * A settings' section's address.
	 *
	 * @param string $tab The section.
	 */
	public static function url( string $tab ): string {
		return Menu::url( $tab );
	}

	/**
	 * The active panels the Sound card may test on (#321), by location; none
	 * for a user who may not manage devices, who tests on this computer.
	 *
	 * @return list<array{location: string, panels: array<int, string>}>
	 */
	public static function soundPanels(): array {
		if ( ! current_user_can( Roles::MANAGE_DEVICES ) ) {
			return array();
		}
		$names  = DevicesPage::locationNames();
		$groups = array();
		foreach ( Devices::where( array( 'kind' => Devices::KIND_PANEL ), 'label' ) as $row ) {
			if ( null !== $row['revoked_at'] ) {
				continue;
			}
			$location = (int) $row['location_id'];
			if ( ! isset( $groups[ $location ] ) ) {
				$groups[ $location ] = array(
					'location' => $names[ $location ] ?? '',
					'panels'   => array(),
				);
			}
			$groups[ $location ]['panels'][ (int) $row['id'] ] = (string) $row['label'];
		}
		$groups = array_values( $groups );
		usort( $groups, static fn( array $a, array $b ): int => strtolower( $a['location'] ) <=> strtolower( $b['location'] ) );
		return $groups;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$tab      = self::tab( Menu::current() );
		$settings = Settings::all();
		$status   = Encryption::keyStatus();
		$panels   = self::TAB_PANELS === $tab ? self::soundPanels() : array();
		require Plugin::dir() . 'templates/admin/settings.php';
	}

	/**
	 * The words of the key card's state, from what
	 * {@see Encryption::keyStatus()} reports: whether the plugin's own key is
	 * in use (the badge beside the card's title, #62), a level (`success` or
	 * `warning`), the status in one sentence, and the details under it.
	 *
	 * @param array<string, mixed> $status Where the secret comes from.
	 * @phpstan-param KeyStatus $status
	 * @return array{configured: bool, badge: string, level: string, title: string, lines: list<string>}
	 */
	public static function keyState( array $status ): array {
		$lines = array();
		$level = 'success';
		if ( $status['own'] ) {
			/* translators: %s: the constant's name. */
			$lines[] = sprintf( __( 'Names are encrypted with the plugin\'s own key, %s.', 'waitcast' ), Encryption::KEY_CONSTANT );
		} else {
			$level   = 'warning';
			$lines[] = __( 'Names are encrypted with WordPress\'s secure_auth salt. It works, but changing the salts makes the names of the last 30 days unreadable. Define the plugin\'s own key below.', 'waitcast' );
		}
		if ( $status['previous'] ) {
			/* translators: %s: the constant's name. */
			$lines[] = sprintf( __( 'A previous key, %s, is still read. Remove it 30 days after the rotation, when the last ticket written with it is gone.', 'waitcast' ), Encryption::PREVIOUS_CONSTANT );
		}
		foreach ( $status['ignored'] as $name ) {
			$level = 'warning';
			/* translators: 1: the constant's name, 2: the shortest length a key may have. */
			$lines[] = sprintf( __( '%1$s is defined but ignored: a key needs at least %2$d characters.', 'waitcast' ), $name, Encryption::MIN_SECRET );
		}
		if ( $status['own'] ) {
			$title = __( 'The plugin\'s own key is configured.', 'waitcast' );
		} elseif ( in_array( Encryption::KEY_CONSTANT, $status['ignored'], true ) ) {
			$title = __( 'The key in wp-config.php is too short to be used.', 'waitcast' );
		} else {
			$title = __( 'No own key is configured.', 'waitcast' );
		}
		return array(
			'configured' => $status['own'],
			'badge'      => $status['own'] ? __( 'Configured', 'waitcast' ) : __( 'Not configured', 'waitcast' ),
			'level'      => $level,
			'title'      => $title,
			'lines'      => $lines,
		);
	}
}

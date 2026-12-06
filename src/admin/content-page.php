<?php
/**
 * WaitCast → Content.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Content\Media;
use WaitCast\Content\Schedule;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Rest\DevicesController;

/**
 * The screen where a manager says what a location's panels play (#36): the
 * screen list (images, videos, pages) and the music, each in order, added
 * from the Media Library or by address, with the advanced rules folded away
 * under each item, and the cache a panel would fill against its 1 GB.
 *
 * The page holds no item: `assets/js/admin-content.js` reads and writes them
 * through `waitcast/v1/content`, which checks {@see Roles::MANAGE_CONTENT}
 * and the REST nonce on every call. The strings live in the template, so the
 * script holds none. It opens the top-level WaitCast menu, which the other
 * management screens join.
 */
final class ContentPage {

	/**
	 * The menu's slug, and this screen's.
	 */
	public const SLUG = 'waitcast-content';

	public const CAPABILITY = Roles::MANAGE_CONTENT;

	/**
	 * Hook the menu on `admin_menu` and the assets on
	 * `admin_enqueue_scripts`, at the default priority: nothing here depends
	 * on another plugin's entries.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add the WaitCast menu, with Content as its first screen.
	 */
	public static function menu(): void {
		add_menu_page( __( 'WaitCast', 'waitcast' ), __( 'WaitCast', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ), self::menuIcon(), 58 );
		add_submenu_page( self::SLUG, __( 'Content', 'waitcast' ), __( 'Content', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * The menu's icon: the registry's ticket, as WordPress takes an SVG.
	 */
	public static function menuIcon(): string {
		$svg = str_replace( 'currentColor', 'black', \WaitCast\Icons::svg( 'ticket' ) );
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a data URI of the plugin's own icon, which add_menu_page() takes in this form.
	}

	/**
	 * The screen's assets, on this screen only, with the Media Library's
	 * picker.
	 *
	 * @param string $hook The screen's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'waitcast-admin', Plugin::asset( 'css/admin.css' ), array(), Plugin::assetVersion( 'css/admin.css' ) );
		wp_enqueue_script( 'waitcast-admin-content', Plugin::asset( 'js/admin-content.js' ), array( 'media-editor' ), Plugin::assetVersion( 'js/admin-content.js' ), true );
		wp_localize_script( 'waitcast-admin-content', 'waitcastContent', self::data() );
	}

	/**
	 * What the script starts from: the routes, the REST nonce, the locations
	 * with their panels still paired, and the limits it explains.
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		$locations = array();
		foreach ( Locations::where() as $location ) {
			$panels = array();
			foreach ( Devices::where(
				array(
					'location_id' => $location['id'],
					'kind'        => Devices::KIND_PANEL,
				)
			) as $panel ) {
				// A revoked panel never plays again: pairing anew makes a new device.
				if ( null !== $panel['revoked_at'] ) {
					continue;
				}
				$panels[] = array(
					'id'    => $panel['id'],
					'label' => (string) $panel['label'],
				);
			}
			$locations[] = array(
				'id'     => $location['id'],
				'name'   => (string) $location['name'],
				'panels' => $panels,
			);
		}
		return array(
			'rest'      => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/' ) ),
			'search'    => esc_url_raw( rest_url( 'wp/v2/search' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'locations' => $locations,
			'limit'     => Schedule::LIMIT_BYTES,
			'types'     => array(
				'screen' => array_merge( Media::TYPES[ ContentItems::KIND_IMAGE ], Media::TYPES[ ContentItems::KIND_VIDEO ] ),
				'music'  => Media::TYPES[ ContentItems::KIND_MUSIC ],
			),
		);
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage content.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$weekdays       = self::weekdays();
		$panel_messages = PanelMessagesForm::rows( time() );
		$panel_feedback = PanelMessagesForm::feedback( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the redirect's message keys, only looked up in fixed lists.
		$categories     = self::categories();
		require Plugin::dir() . 'templates/admin/content.php';
	}

	/**
	 * The post categories a posts item may narrow to, by name.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public static function categories(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$out[] = array(
					'id'   => $term->term_id,
					'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The weekdays as the site names them, bit => abbreviation, starting on
	 * the site's first day of the week; bit N is `date( 'w' )` N.
	 *
	 * @return array<int, string>
	 */
	public static function weekdays(): array {
		global $wp_locale;
		$start = (int) get_option( 'start_of_week', 0 );
		$days  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$day          = ( $start + $i ) % 7;
			$days[ $day ] = (string) $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day ) );
		}
		return $days;
	}
}

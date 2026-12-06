<?php
/**
 * WaitCast → Documentation.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;

/**
 * The documentation screen (#54): a Getting started card whose steps are read
 * from the site, then one topic per management screen plus how the plugin
 * works, the console, privacy and the developers' hooks. Each topic is a
 * partial under `templates/docs/`, in Site PWA's pattern.
 *
 * Documentation travels with the change: a PR that changes what a manager
 * sees or configures updates the topic that describes it. DocumentationTest
 * fails when a WaitCast screen has no topic, or a listed topic has no file.
 */
final class Documentation {

	public const SLUG = 'waitcast-documentation';

	/**
	 * The WaitCast menu's own capability, so whoever sees the menu reads it.
	 */
	public const CAPABILITY = Roles::MANAGE_CONTENT;

	/**
	 * Hook the entry on `admin_menu` at 13, after the screens that join the
	 * menu at 11 and Settings at 12, so it is the menu's last entry; the
	 * stylesheet on `admin_enqueue_scripts`.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 13 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add WaitCast → Documentation.
	 */
	public static function menu(): void {
		add_submenu_page( ContentPage::SLUG, __( 'Documentation', 'waitcast' ), __( 'Documentation', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * The admin stylesheet, on this screen only.
	 *
	 * @param string $hook The screen's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( get_plugin_page_hookname( self::SLUG, ContentPage::SLUG ) !== $hook ) {
			return;
		}
		wp_enqueue_style( 'waitcast-admin', Plugin::asset( 'css/admin.css' ), array(), Plugin::assetVersion( 'css/admin.css' ) );
	}

	/**
	 * The screens the documentation describes, slug => address and the
	 * capability that opens it.
	 *
	 * @return array<string, array{url: string, capability: string}>
	 */
	public static function screens(): array {
		return array(
			OverviewPage::SLUG  => array(
				'url'        => OverviewPage::url(),
				'capability' => OverviewPage::CAPABILITY,
			),
			LocationsPage::SLUG => array(
				'url'        => LocationsPage::url(),
				'capability' => LocationsPage::CAPABILITY,
			),
			DevicesPage::SLUG   => array(
				'url'        => DevicesPage::url(),
				'capability' => DevicesPage::CAPABILITY,
			),
			ContentPage::SLUG   => array(
				'url'        => admin_url( 'admin.php?page=' . ContentPage::SLUG ),
				'capability' => ContentPage::CAPABILITY,
			),
			ReportsPage::SLUG   => array(
				'url'        => admin_url( 'admin.php?page=' . ReportsPage::SLUG ),
				'capability' => ReportsPage::CAPABILITY,
			),
			TicketsPage::SLUG   => array(
				'url'        => admin_url( 'admin.php?page=' . TicketsPage::SLUG ),
				'capability' => TicketsPage::CAPABILITY,
			),
			SettingsPage::SLUG  => array(
				'url'        => admin_url( 'admin.php?page=' . SettingsPage::SLUG ),
				'capability' => SettingsPage::CAPABILITY,
			),
		);
	}

	/**
	 * The topics, in reading order: id => title, icon, and the screen it
	 * documents ('' for a topic of its own).
	 *
	 * @return array<string, array{title: string, icon: string, screen: string}>
	 */
	public static function topics(): array {
		return array(
			'how-it-works' => array(
				'title'  => __( 'How WaitCast works', 'waitcast' ),
				'icon'   => 'info',
				'screen' => '',
			),
			'overview'     => array(
				'title'  => __( 'Overview', 'waitcast' ),
				'icon'   => 'logo',
				'screen' => OverviewPage::SLUG,
			),
			'locations'    => array(
				'title'  => __( 'Locations, queues and desks', 'waitcast' ),
				'icon'   => 'map-pin',
				'screen' => LocationsPage::SLUG,
			),
			'devices'      => array(
				'title'  => __( 'Devices and panels', 'waitcast' ),
				'icon'   => 'monitor',
				'screen' => DevicesPage::SLUG,
			),
			'content'      => array(
				'title'  => __( 'Content', 'waitcast' ),
				'icon'   => 'logo',
				'screen' => ContentPage::SLUG,
			),
			'console'      => array(
				'title'  => __( 'The operator\'s console', 'waitcast' ),
				'icon'   => 'users',
				'screen' => '',
			),
			'reports'      => array(
				'title'  => __( 'Reports', 'waitcast' ),
				'icon'   => 'chart',
				'screen' => ReportsPage::SLUG,
			),
			'tickets'      => array(
				'title'  => __( 'Tickets', 'waitcast' ),
				'icon'   => 'ticket',
				'screen' => TicketsPage::SLUG,
			),
			'settings'     => array(
				'title'  => __( 'Settings', 'waitcast' ),
				'icon'   => 'settings',
				'screen' => SettingsPage::SLUG,
			),
			'privacy'      => array(
				'title'  => __( 'Privacy', 'waitcast' ),
				'icon'   => 'shield',
				'screen' => '',
			),
			'developers'   => array(
				'title'  => __( 'For developers', 'waitcast' ),
				'icon'   => 'code',
				'screen' => '',
			),
		);
	}

	/**
	 * A topic's partial.
	 *
	 * @param string $topic The topic id.
	 */
	public static function file( string $topic ): string {
		return Plugin::dir() . 'templates/docs/' . $topic . '.php';
	}

	/**
	 * The setup steps, in order, each read from the site now: what it is,
	 * whether it is done and the screen that does it. Nothing is stored.
	 *
	 * @return array<string, array{title: string, help: string, done: bool, screen: string}>
	 */
	public static function steps(): array {
		return array(
			'key'      => array(
				'title'  => __( 'An encryption key of the site\'s own', 'waitcast' ),
				'help'   => __( 'Names are encrypted with the WordPress salt until a key is set in wp-config.php.', 'waitcast' ),
				'done'   => Encryption::hasOwnKey(),
				'screen' => SettingsPage::SLUG,
			),
			'location' => array(
				'title'  => __( 'A location', 'waitcast' ),
				'help'   => __( 'It starts with one queue for every service. Opening hours are optional: without them it is always open.', 'waitcast' ),
				'done'   => array() !== Locations::where(),
				'screen' => LocationsPage::SLUG,
			),
			'desk'     => array(
				'title'  => __( 'A desk', 'waitcast' ),
				'help'   => __( 'Operators choose one on the console before they call.', 'waitcast' ),
				'done'   => array() !== Desks::where(),
				'screen' => LocationsPage::SLUG,
			),
			'issuer'   => array(
				'title'  => __( 'A paired issuer', 'waitcast' ),
				'help'   => __( 'The tablet or totem where people take a ticket.', 'waitcast' ),
				'done'   => self::paired( Devices::KIND_ISSUER ),
				'screen' => DevicesPage::SLUG,
			),
			'panel'    => array(
				'title'  => __( 'A paired panel', 'waitcast' ),
				'help'   => __( 'The screen that calls the tickets and plays the content.', 'waitcast' ),
				'done'   => self::paired( Devices::KIND_PANEL ),
				'screen' => DevicesPage::SLUG,
			),
			'content'  => array(
				'title'  => __( 'Content for the panels', 'waitcast' ),
				'help'   => __( 'Images, videos, pages and music. A panel without content shows the location\'s name.', 'waitcast' ),
				'done'   => array() !== ContentItems::where(),
				'screen' => ContentPage::SLUG,
			),
		);
	}

	/**
	 * Whether a device of a kind is paired and not revoked.
	 *
	 * @param string $kind The kind.
	 */
	private static function paired( string $kind ): bool {
		foreach ( Devices::where( array( 'kind' => $kind ) ) as $device ) {
			if ( null === $device['revoked_at'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A screen's address, or '' when the current user cannot open it.
	 *
	 * @param string $screen A slug of {@see self::screens()}.
	 */
	public static function link( string $screen ): string {
		$screens = self::screens();
		if ( ! isset( $screens[ $screen ] ) || ! current_user_can( $screens[ $screen ]['capability'] ) ) {
			return '';
		}
		return $screens[ $screen ]['url'];
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to read the WaitCast documentation.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$steps  = self::steps();
		$topics = self::topics();
		require Plugin::dir() . 'templates/admin/documentation.php';
	}
}

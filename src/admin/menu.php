<?php
/**
 * The WaitCast page: one entry in WordPress's menu, its sections in a menu of
 * its own (#125).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every management screen is a section of one page,
 * `admin.php?page=waitcast&section=…`, listed in a vertical menu by group.
 * A section the user may not open is not listed, and asking for it opens the
 * first one the user may. Each section's class keeps its own work: `render()`
 * prints it, and where it has them, `handle()` runs its forms before any
 * output and `enqueue()` adds its assets.
 */
final class Menu {

	/**
	 * The page's slug.
	 */
	public const SLUG = 'waitcast';

	/**
	 * The page's hook suffix, which WordPress makes from the slug.
	 */
	public const HOOK = 'toplevel_page_' . self::SLUG;

	public const OVERVIEW = 'overview';

	public const TICKETS = 'tickets';

	public const ACCESS = 'access';

	public const REPORTS = 'reports';

	public const LOCATIONS = 'locations';

	public const CONSOLE = 'console';

	public const DEVICES = 'devices';

	public const CONTENT = 'content';

	public const ALERTS = 'alerts';

	public const GENERAL = 'general';

	public const ISSUING = 'issuing';

	public const PANELS = 'panels';

	/**
	 * Devices → Sync groups (#651).
	 */
	public const SYNC_GROUPS = 'sync-groups';

	public const CALL_ORDER = 'call-order';

	public const DOCS = 'docs';

	/**
	 * Sections that became another, old key => new key, so an address
	 * saved before the move still opens the screen (#286, #289).
	 */
	public const ALIASES = array(
		'messages'  => self::ALERTS,
		'emergency' => self::ALERTS,
		'key'       => self::GENERAL,
	);

	/**
	 * Where an old section now sits inside its new one, old key => the
	 * card's id: the Encryption key card on General (#289). An address of
	 * the old section is redirected to the card.
	 */
	public const ANCHORS = array(
		'key' => 'waitcast-key',
	);

	/**
	 * Hook the menu entry on `admin_menu` and the assets on
	 * `admin_enqueue_scripts`, both at the default priority: nothing here
	 * depends on another plugin's entries.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'chrome' ) );
	}

	/**
	 * The mark of the WaitCast entry in WordPress's menu, which shows on
	 * every admin screen, so its small sheet loads on every one.
	 */
	public static function chrome(): void {
		wp_enqueue_style( 'waitcast-admin-chrome', Plugin::asset( 'css/admin-chrome.css' ), array(), Plugin::assetVersion( 'css/admin-chrome.css' ) );
	}

	/**
	 * The groups of the menu, in order, by key.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'operation' => __( 'Operation', 'waitcast' ),
			'service'   => __( 'Service', 'waitcast' ),
			'screens'   => __( 'Screens', 'waitcast' ),
			'settings'  => __( 'Settings', 'waitcast' ),
		);
	}

	/**
	 * The sections in menu order: group, label, icon, the capability that
	 * opens it (or a list of which any one does), and the class that prints
	 * it. A section with `under` is a tab of that section (#562): the menu
	 * does not list it, and lights its parent while it is open.
	 *
	 * @return array<string, array{group: string, label: string, icon: string, cap: string|list<string>, page: class-string, under?: string}>
	 */
	public static function sections(): array {
		return array(
			self::OVERVIEW    => array(
				'group' => 'operation',
				'label' => __( 'Overview', 'waitcast' ),
				'icon'  => 'home',
				'cap'   => OverviewPage::CAPABILITY,
				'page'  => OverviewPage::class,
			),
			self::TICKETS     => array(
				'group' => 'operation',
				'label' => __( 'Tickets', 'waitcast' ),
				'icon'  => 'ticket',
				'cap'   => TicketsPage::CAPABILITY,
				'page'  => TicketsPage::class,
			),
			self::ACCESS      => array(
				'group' => 'operation',
				'label' => __( 'Access records', 'waitcast' ),
				'icon'  => 'id-card',
				'cap'   => AccessPage::CAPABILITY,
				'page'  => AccessPage::class,
			),
			self::REPORTS     => array(
				'group' => 'operation',
				'label' => __( 'Reports', 'waitcast' ),
				'icon'  => 'chart',
				'cap'   => ReportsPage::CAPABILITY,
				'page'  => ReportsPage::class,
			),
			self::LOCATIONS   => array(
				'group' => 'service',
				'label' => __( 'Locations', 'waitcast' ),
				'icon'  => 'building',
				'cap'   => LocationsPage::CAPABILITY,
				'page'  => LocationsPage::class,
			),
			self::CONSOLE     => array(
				'group' => 'service',
				'label' => __( 'Operator console', 'waitcast' ),
				'icon'  => 'user',
				'cap'   => ConsolePage::CAPABILITY,
				'page'  => ConsolePage::class,
			),
			self::DEVICES     => array(
				'group' => 'screens',
				'label' => __( 'Devices', 'waitcast' ),
				'icon'  => 'monitor',
				'cap'   => DevicesPage::CAPABILITY,
				'page'  => DevicesPage::class,
			),
			self::PANELS      => array(
				'group' => 'screens',
				'label' => __( 'Panel defaults', 'waitcast' ),
				'icon'  => 'layout',
				'cap'   => SettingsPage::CAPABILITY,
				'page'  => SettingsPage::class,
				'under' => self::DEVICES,
			),
			self::ISSUING     => array(
				'group' => 'screens',
				'label' => __( 'Device rules', 'waitcast' ),
				'icon'  => 'gauge',
				'cap'   => SettingsPage::CAPABILITY,
				'page'  => SettingsPage::class,
				'under' => self::DEVICES,
			),
			self::SYNC_GROUPS => array(
				'group' => 'screens',
				'label' => __( 'Sync groups', 'waitcast' ),
				'icon'  => 'sync',
				'cap'   => SyncGroupsPage::CAPABILITY,
				'page'  => SyncGroupsPage::class,
				'under' => self::DEVICES,
			),
			self::CONTENT     => array(
				'group' => 'screens',
				'label' => __( 'Content', 'waitcast' ),
				'icon'  => 'list',
				'cap'   => ContentPage::CAPABILITY,
				'page'  => ContentPage::class,
			),
			self::ALERTS      => array(
				'group' => 'screens',
				'label' => __( 'Alerts', 'waitcast' ),
				'icon'  => 'megaphone',
				'cap'   => AlertsPage::CAPABILITIES,
				'page'  => AlertsPage::class,
			),
			self::GENERAL     => array(
				'group' => 'settings',
				'label' => __( 'General', 'waitcast' ),
				'icon'  => 'settings',
				'cap'   => SettingsPage::CAPABILITY,
				'page'  => SettingsPage::class,
			),
			self::CALL_ORDER  => array(
				'group' => 'settings',
				'label' => __( 'Priorities and order', 'waitcast' ),
				'icon'  => 'priority',
				'cap'   => CallOrderPage::CAPABILITY,
				'page'  => CallOrderPage::class,
			),
			self::DOCS        => array(
				'group' => 'settings',
				'label' => __( 'Documentation', 'waitcast' ),
				'icon'  => 'book',
				'cap'   => Documentation::CAPABILITY,
				'page'  => Documentation::class,
			),
		);
	}

	/**
	 * The sections the current user may open, in menu order.
	 *
	 * @return list<string>
	 */
	public static function allowed(): array {
		$out = array();
		foreach ( self::sections() as $key => $section ) {
			if ( null !== self::held( $section['cap'] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Whether the current user may open a section.
	 *
	 * @param string $section The section.
	 */
	public static function can( string $section ): bool {
		$sections = self::sections();
		return isset( $sections[ $section ] ) && null !== self::held( $sections[ $section ]['cap'] );
	}

	/**
	 * The first of a section's capabilities the current user holds, null
	 * for none.
	 *
	 * @param string|list<string> $caps One capability, or a list of which any one opens it.
	 */
	public static function held( string|array $caps ): ?string {
		foreach ( (array) $caps as $cap ) {
			if ( current_user_can( $cap ) ) {
				return $cap;
			}
		}
		return null;
	}

	/**
	 * The section the request asks for when the user may open it, else the
	 * first one the user may; empty when there is none.
	 */
	public static function current(): string {
		$requested = sanitize_key( wp_unslash( (string) ( $_GET['section'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which section to show; nothing is written.
		$requested = self::ALIASES[ $requested ] ?? $requested;
		if ( self::can( $requested ) ) {
			return $requested;
		}
		return self::allowed()[0] ?? '';
	}

	/**
	 * A section's address, with more query arguments.
	 *
	 * @param string                    $section The section.
	 * @param array<string, int|string> $args    More arguments.
	 */
	public static function url( string $section, array $args = array() ): string {
		return add_query_arg(
			array(
				'page'    => self::SLUG,
				'section' => $section,
			) + $args,
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Add the one WaitCast entry, opened by the capability of the first
	 * section the user may see, and run the open section's forms on the
	 * page's `load-` hook, before any output.
	 */
	public static function menu(): void {
		$allowed = self::allowed();
		if ( array() === $allowed ) {
			return;
		}
		$hook = add_menu_page( __( 'WaitCast', 'waitcast' ), __( 'WaitCast', 'waitcast' ), (string) self::held( self::sections()[ $allowed[0] ]['cap'] ), self::SLUG, array( self::class, 'render' ), 'none', 58 );
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}


	/**
	 * Where an old section's address goes when that section became a card
	 * of another (#289): the new section at the card, for a user who may
	 * open it; null otherwise.
	 *
	 * @param string $requested The requested section.
	 */
	public static function moved( string $requested ): ?string {
		if ( ! isset( self::ANCHORS[ $requested ], self::ALIASES[ $requested ] ) || ! self::can( self::ALIASES[ $requested ] ) ) {
			return null;
		}
		return self::url( self::ALIASES[ $requested ] ) . '#' . self::ANCHORS[ $requested ];
	}

	/**
	 * Run the open section's forms, where it has them.
	 */
	public static function load(): void {
		$redirect = self::moved( sanitize_key( wp_unslash( (string) ( $_GET['section'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which section to show; nothing is written.
		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
		$page = self::page( self::current() );
		if ( null !== $page && method_exists( $page, 'handle' ) ) {
			$page::handle();
		}
	}

	/**
	 * The page's stylesheet, and the open section's assets, on this page
	 * only.
	 *
	 * @param string $hook The screen's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( self::HOOK !== $hook ) {
			return;
		}
		wp_enqueue_style( 'waitcast-admin', Plugin::asset( 'css/admin.css' ), array(), Plugin::assetVersion( 'css/admin.css' ) );
		Theme::enqueue();
		$page = self::page( self::current() );
		if ( null !== $page && method_exists( $page, 'enqueue' ) ) {
			$page::enqueue();
		}
	}

	/**
	 * Print the page: the menu, then the open section.
	 */
	public static function render(): void {
		$section = self::current();
		$page    = self::page( $section );
		if ( null === $page ) {
			wp_die( esc_html__( 'You do not have permission to open this page.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$groups = array();
		foreach ( self::allowed() as $key ) {
			if ( ! isset( self::sections()[ $key ]['under'] ) ) {
				$groups[ self::sections()[ $key ]['group'] ][ $key ] = self::sections()[ $key ];
			}
		}
		$lit    = self::lit( $section );
		$badges = self::can( self::ALERTS ) ? array( self::ALERTS => AlertsPage::count( time() ) ) : array();
		require Plugin::dir() . 'templates/admin/menu.php';
	}

	/**
	 * The menu entry a section lights: its parent when it is a tab of one
	 * (#562), else itself.
	 *
	 * @param string $section The section.
	 */
	public static function lit( string $section ): string {
		return self::sections()[ $section ]['under'] ?? $section;
	}

	/**
	 * The tabs of a section that has them (#562), in order, the section
	 * itself first: the ones the current user may open. Empty when the
	 * section has no tab or the user may open only one of them.
	 *
	 * @param string $section The section, or one of its tabs.
	 * @return array<string, array{label: string, icon: string}>
	 */
	public static function tabs( string $section ): array {
		$parent = self::lit( $section );
		$tabs   = array();
		foreach ( self::sections() as $key => $entry ) {
			if ( ( $key === $parent || ( $entry['under'] ?? '' ) === $parent ) && self::can( $key ) ) {
				$tabs[ $key ] = array(
					'label' => $entry['label'],
					'icon'  => $entry['icon'],
				);
			}
		}
		return count( $tabs ) > 1 ? $tabs : array();
	}

	/**
	 * The class that prints a section, null for one that does not exist or
	 * the user may not open.
	 *
	 * @param string $section The section.
	 * @return class-string|null
	 */
	private static function page( string $section ): ?string {
		return self::can( $section ) ? self::sections()[ $section ]['page'] : null;
	}
}

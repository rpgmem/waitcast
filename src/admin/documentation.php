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

	/**
	 * The WaitCast menu's own capability, so whoever sees the menu reads it.
	 */
	public const CAPABILITY = Roles::MANAGE_CONTENT;

	/**
	 * The topics, in reading order: id => title, icon, the section of the
	 * WaitCast page it documents ('' for a topic of its own) and the other
	 * sections it also covers.
	 *
	 * @return array<string, array{title: string, icon: string, screen: string, also?: list<string>}>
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
				'icon'   => 'home',
				'screen' => Menu::OVERVIEW,
			),
			'tickets'      => array(
				'title'  => __( 'Tickets', 'waitcast' ),
				'icon'   => 'ticket',
				'screen' => Menu::TICKETS,
			),
			'access'       => array(
				'title'  => __( 'Access records', 'waitcast' ),
				'icon'   => 'id-card',
				'screen' => Menu::ACCESS,
			),
			'reports'      => array(
				'title'  => __( 'Reports', 'waitcast' ),
				'icon'   => 'chart',
				'screen' => Menu::REPORTS,
			),
			'locations'    => array(
				'title'  => __( 'Locations, queues and desks', 'waitcast' ),
				'icon'   => 'building',
				'screen' => Menu::LOCATIONS,
			),
			'console'      => array(
				'title'  => __( 'The operator\'s console', 'waitcast' ),
				'icon'   => 'user',
				'screen' => Menu::CONSOLE,
			),
			'devices'      => array(
				'title'  => __( 'Devices and panels', 'waitcast' ),
				'icon'   => 'monitor',
				'screen' => Menu::DEVICES,
				'also'   => array( Menu::PANELS, Menu::ISSUING, Menu::SYNC_GROUPS ),
			),
			'content'      => array(
				'title'  => __( 'Content', 'waitcast' ),
				'icon'   => 'list',
				'screen' => Menu::CONTENT,
			),
			'alerts'       => array(
				'title'  => __( 'Alerts', 'waitcast' ),
				'icon'   => 'megaphone',
				'screen' => Menu::ALERTS,
			),
			'settings'     => array(
				'title'  => __( 'Settings', 'waitcast' ),
				'icon'   => 'settings',
				'screen' => Menu::GENERAL,
			),
			'call-order'   => array(
				'title'  => __( 'Priorities and order', 'waitcast' ),
				'icon'   => 'priority',
				'screen' => Menu::CALL_ORDER,
			),
			'privacy'      => array(
				'title'  => __( 'Privacy', 'waitcast' ),
				'icon'   => 'shield',
				'screen' => '',
			),
			'integrations' => array(
				'title'  => __( 'Integrations', 'waitcast' ),
				'icon'   => 'api',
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
	 * The quick navigation, in the topics' order: a topic of its own is a
	 * leaf; the topics of the WaitCast page's sections gather under the
	 * menu group of the section they document, as Free Form Certificate's
	 * documentation follows its menu.
	 *
	 * @return list<array{group: string, title: string, topics: list<string>}>
	 */
	public static function tree(): array {
		$groups = Menu::groups();
		$tree   = array();
		$open   = null;
		foreach ( self::topics() as $topic => $info ) {
			$group = '' === $info['screen'] ? '' : Menu::sections()[ $info['screen'] ]['group'];
			if ( null !== $open && '' !== $group && $group === $open['group'] ) {
				$open['topics'][] = $topic;
				continue;
			}
			if ( null !== $open ) {
				$tree[] = $open;
			}
			$open = array(
				'group'  => $group,
				'title'  => '' === $group ? '' : $groups[ $group ],
				'topics' => array( $topic ),
			);
		}
		if ( null !== $open ) {
			$tree[] = $open;
		}
		return $tree;
	}

	/**
	 * The search over the topics.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( 'waitcast-admin-docs', Plugin::asset( 'js/admin-docs.js' ), array(), Plugin::assetVersion( 'js/admin-docs.js' ), true );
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
				'screen' => Menu::GENERAL,
			),
			'location' => array(
				'title'  => __( 'A location', 'waitcast' ),
				'help'   => __( 'It starts with one queue for every service. Opening hours are optional: without them it is always open.', 'waitcast' ),
				'done'   => array() !== Locations::where(),
				'screen' => Menu::LOCATIONS,
			),
			'desk'     => array(
				'title'  => __( 'A desk', 'waitcast' ),
				'help'   => __( 'Operators choose one on the console before they call.', 'waitcast' ),
				'done'   => array() !== Desks::where(),
				'screen' => Menu::LOCATIONS,
			),
			'people'   => array(
				'title'  => __( 'Operators and managers', 'waitcast' ),
				'help'   => __( 'Give an account the role "WaitCast - Operator" to call tickets, "WaitCast - Manager" to also run the screens, or "WaitCast - Administrator" to also audit. Administrators already hold every WaitCast permission.', 'waitcast' ),
				'done'   => self::staffed(),
				'screen' => Menu::CONSOLE,
			),
			'issuer'   => array(
				'title'  => __( 'A paired issuer', 'waitcast' ),
				'help'   => __( 'The tablet or totem where people take a ticket.', 'waitcast' ),
				'done'   => self::paired( Devices::KIND_ISSUER ),
				'screen' => Menu::DEVICES,
			),
			'panel'    => array(
				'title'  => __( 'A paired panel', 'waitcast' ),
				'help'   => __( 'The screen that calls the tickets and plays the content.', 'waitcast' ),
				'done'   => self::paired( Devices::KIND_PANEL ),
				'screen' => Menu::DEVICES,
			),
			'content'  => array(
				'title'  => __( 'Content for the panels', 'waitcast' ),
				'help'   => __( 'Images, videos, pages and music. A panel without content shows the location\'s name.', 'waitcast' ),
				'done'   => array() !== ContentItems::where(),
				'screen' => Menu::CONTENT,
			),
		);
	}

	/**
	 * Whether any account holds a WaitCast role; an administrator alone does
	 * not count, because nobody is meant to call tickets from that account.
	 */
	private static function staffed(): bool {
		return array() !== get_users(
			array(
				'role__in' => array( Roles::OPERATOR, Roles::MANAGER ),
				'number'   => 1,
				'fields'   => 'ID',
			)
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
	 * @param string $screen A section of {@see Menu::sections()}.
	 */
	public static function link( string $screen ): string {
		return Menu::can( $screen ) ? Menu::url( $screen ) : '';
	}

	/**
	 * Who made the plugin and where its code lives, read from the plugin
	 * header, so the documentation's opening card and the header cannot
	 * disagree (the card is Free Form Certificate's).
	 *
	 * @return array{author: string, author_uri: string, plugin_uri: string}
	 */
	public static function credits(): array {
		$header = get_file_data(
			Plugin::file(),
			array(
				'author'     => 'Author',
				'author_uri' => 'Author URI',
				'plugin_uri' => 'Plugin URI',
			)
		);
		return array(
			'author'     => trim( (string) ( $header['author'] ?? '' ) ),
			'author_uri' => trim( (string) ( $header['author_uri'] ?? '' ) ),
			'plugin_uri' => trim( (string) ( $header['plugin_uri'] ?? '' ) ),
		);
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to read the WaitCast documentation.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$steps   = self::steps();
		$topics  = self::topics();
		$tree    = self::tree();
		$credits = self::credits();
		require Plugin::dir() . 'templates/admin/documentation.php';
	}
}

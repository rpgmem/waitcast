<?php
/**
 * WaitCast → Operator console (#127).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Console\AppScreen;
use WaitCast\Console\Shortcode;
use WaitCast\Devices\DevicePage;
use WaitCast\Follow\Qr;
use WaitCast\Plugin;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where operators open the console: the Site PWA app screen where that
 * plugin is active, and every published page that holds the shortcode, each
 * with Copy and a QR code; then the shortcode itself and the steps to set an
 * operator up. The screen only reads: the console is placed by publishing a
 * page, never from here.
 *
 * @phpstan-type Address array{title: string, url: string, edit: string}
 */
final class ConsolePage {

	/**
	 * Desks belong to locations, and so does handing out the console.
	 */
	public const CAPABILITY = Roles::MANAGE_LOCATIONS;

	/**
	 * At most this many pages are listed.
	 */
	public const MAX_PAGES = 20;

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to open this page.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$app       = self::app();
		$pages     = self::pages();
		$shortcode = '[' . Shortcode::TAG . ']';
		$users     = current_user_can( 'list_users' ) ? admin_url( 'users.php' ) : '';
		$locations = Menu::can( Menu::LOCATIONS ) ? Menu::url( Menu::LOCATIONS ) : '';
		$docs      = Documentation::link( Menu::DOCS );
		$wake      = Settings::consoleWake();
		$reasons   = Settings::pauseReasons();
		$forward   = Settings::forwardReasons();
		$can_save  = current_user_can( 'manage_options' );
		require Plugin::dir() . 'templates/admin/console.php';
	}

	/**
	 * The QR encoder and the screen's script.
	 */
	public static function enqueue(): void {
		Qr::register();
		wp_enqueue_script( 'waitcast-admin-console', Plugin::asset( 'js/admin-console.js' ), array( Qr::HANDLE ), Plugin::assetVersion( 'js/admin-console.js' ), true );
	}

	/**
	 * The app screen's address where Site PWA is active, else empty. Its
	 * device library answering a version is the sign it runs, the same one
	 * the device page reads.
	 */
	public static function app(): string {
		return DevicePage::sitePwa() ? AppScreen::url() : '';
	}

	/**
	 * The published pages that hold the shortcode, newest first.
	 *
	 * @return list<Address>
	 */
	public static function pages(): array {
		$posts = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'      => 'publish',
				's'                => '[' . Shortcode::TAG,
				'posts_per_page'   => self::MAX_PAGES,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'has_password'     => false,
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			if ( ! has_shortcode( $post->post_content, Shortcode::TAG ) ) {
				continue;
			}
			$out[] = array(
				'title' => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'waitcast' ),
				'url'   => (string) get_permalink( $post ),
				'edit'  => current_user_can( 'edit_post', $post->ID ) ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
			);
		}
		return $out;
	}
}

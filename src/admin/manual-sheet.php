<?php
/**
 * The sheet of blank tickets a reception fills in by pen (#498).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Model\Locations;
use WaitCast\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One A4 page of blank tickets, each a Sector and a Where it is line, a
 * Ticket box and a Name line (#591), for when the issuer is out. A manager
 * opens it from the location's Manual tickets tab; it is a document of its
 * own, printed through `admin-post.php`, and opens the browser's print
 * dialog, which also saves it as PDF, so the plugin ships no PDF library.
 * A ticket written on it never enters the queue: the reception calls it by
 * voice.
 */
final class ManualSheet {

	public const ACTION = 'waitcast_manual_sheet';

	/**
	 * The sheet's grid, as agreed on the mockup: 21 tickets on one A4 page.
	 */
	public const COLUMNS = 3;
	public const ROWS    = 5;

	/**
	 * Hook the sheet on its `admin_post_` action, which WordPress fires only
	 * for a signed-in user.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	/**
	 * The address of a location's sheet, with its nonce.
	 *
	 * @param int $location The location's id.
	 */
	public static function url( int $location ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => self::ACTION,
					'location' => $location,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Send the requested location's sheet, and stop.
	 */
	public static function download(): void {
		$location = self::requested();
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::document( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes every value it prints.
		exit;
	}

	/**
	 * The location the request names, once the capability and the nonce
	 * hold; a refusal ends the request.
	 *
	 * @return array<string, mixed> The location's row.
	 */
	public static function requested(): array {
		if ( ! current_user_can( LocationsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage locations.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$location = Locations::find( LocationsPage::int( wp_unslash( $_GET['location'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as a whole number by LocationsPage::int().
		if ( null === $location ) {
			wp_die( esc_html__( 'This location no longer exists.', 'waitcast' ), '', array( 'response' => 404 ) );
		}
		return $location;
	}

	/**
	 * The sheet's page.
	 *
	 * @param array<string, mixed> $location The location's row.
	 */
	public static function document( array $location ): string {
		wp_register_style( 'waitcast-manual-sheet', Plugin::asset( 'css/manual-sheet.css' ), array(), Plugin::assetVersion( 'css/manual-sheet.css' ) );
		wp_register_script( 'waitcast-manual-sheet', Plugin::asset( 'js/manual-sheet.js' ), array(), Plugin::assetVersion( 'js/manual-sheet.js' ), true );
		$name  = is_string( $location['name'] ?? null ) ? $location['name'] : '';
		$count = self::COLUMNS * self::ROWS;
		ob_start();
		require Plugin::dir() . 'templates/admin/manual-sheet.php';
		return (string) ob_get_clean();
	}
}

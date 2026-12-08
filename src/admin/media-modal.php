<?php
/**
 * The media modal's panels-only choice.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Content\PrivateMedia;
use WaitCast\Plugin;

/**
 * What a manager of content sees in WordPress's own media modal (#255): a
 * third filter beside type and date (All, Public, Panels only), the folder
 * an upload goes to in words, a lock on a panels-only file and a line in its
 * details. `assets/js/admin-media-private.js` draws them through the
 * modal's own views; the server side is {@see PrivateMedia}.
 */
final class MediaModal {

	/**
	 * Hook `wp_enqueue_media` (10), which fires wherever a screen loads the
	 * modal, so the choice is the same on every screen that picks files.
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_media', array( self::class, 'enqueue' ) );
	}

	/**
	 * The script and its stylesheet, for a manager of content only.
	 */
	public static function enqueue(): void {
		if ( ! PrivateMedia::canManage() ) {
			return;
		}
		wp_enqueue_style( 'waitcast-admin-media-private', Plugin::asset( 'css/admin-media-private.css' ), array(), Plugin::assetVersion( 'css/admin-media-private.css' ) );
		wp_enqueue_script( 'waitcast-admin-media-private', Plugin::asset( 'js/admin-media-private.js' ), array( 'media-views' ), Plugin::assetVersion( 'js/admin-media-private.js' ), true );
		wp_localize_script( 'waitcast-admin-media-private', 'waitcastPrivateMedia', self::data() );
	}

	/**
	 * What the script starts from: whether the folder may be used, where
	 * to read why not, and the strings.
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		return array(
			'param'    => PrivateMedia::PARAM,
			'exposed'  => PrivateMedia::EXPOSED === PrivateMedia::state(),
			'overview' => admin_url( 'admin.php?page=waitcast&section=overview' ),
			'strings'  => array(
				'label'     => __( 'Filter by visibility', 'waitcast' ),
				'all'       => __( 'All files', 'waitcast' ),
				'public'    => __( 'Public', 'waitcast' ),
				'panels'    => __( 'Panels only', 'waitcast' ),
				'toPublic'  => __( 'Uploading to: Public library', 'waitcast' ),
				'toPanels'  => __( 'Uploading to: Panels only, off the internet', 'waitcast' ),
				'exposed'   => __( 'Panels only is unavailable: the folder can be reached from the internet.', 'waitcast' ),
				'overview'  => __( 'See the Overview', 'waitcast' ),
				'details'   => __( 'Panels only (WaitCast): off the internet, played by paired panels.', 'waitcast' ),
				'lockLabel' => __( 'Panels only', 'waitcast' ),
			),
		);
	}
}

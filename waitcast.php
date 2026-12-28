<?php
/**
 * Plugin Name:       WaitCast
 * Plugin URI:        https://github.com/rpgmem/waitcast
 * Description:       Digital signage for any room, corridor or lift, on the screens you already have. Add service tickets when a reception needs them.
 * Version:           1.12.0
 * Requires at least: 6.8
 * Requires PHP:      8.3
 * Author:            Alex Meusburger
 * Author URI:        https://github.com/rpgmem
 * License:           AGPLv3 or later
 * License URI:       https://www.gnu.org/licenses/agpl-3.0.html
 * Text Domain:       waitcast
 * Domain Path:       /languages
 *
 * @package WaitCast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * The plugin version, beside the header WordPress reads as text. The two are
 * bumped together; readme.txt's Stable tag is the third site.
 */
define( 'WAITCAST_VERSION', '1.12.0' );

/*
 * External libraries, vendored at libs/js/ as `<library>-<version>.js` with
 * their licence beside them (#805). Nothing Dependabot reads lists them, so
 * this is where what ships is read; each path is built from its constant.
 */
define( 'WAITCAST_HLS_LIGHT_VERSION', '1.7.5' ); // hls.js light build - https://github.com/video-dev/hls.js (Apache-2.0, npm dist/hls.light.min.js).
define( 'WAITCAST_QRCODEGEN_VERSION', '1.8.0' ); // Nayuki QR Code generator - https://github.com/nayuki/QR-Code-generator (MIT, compiled from its TypeScript source and minified with terser).

/*
 * Inline autoloader for the WaitCast\ namespace, so the plugin ships no
 * Composer runtime. A class maps to a kebab-case file under src/:
 *
 *   WaitCast\Plugin                 -> src/plugin.php
 *   WaitCast\Update\GithubUpdater   -> src/update/github-updater.php
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WaitCast\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$parts    = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$basename = array_pop( $parts );
		$file     = strtolower( (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', $basename ) );
		$dir      = $parts ? implode( '/', array_map( 'strtolower', $parts ) ) . '/' : '';
		$path     = __DIR__ . '/src/' . $dir . $file . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
);

\WaitCast\Plugin::boot( __FILE__ );

<?php
/**
 * Plugin Name:       WaitCast
 * Plugin URI:        https://github.com/rpgmem/waitcast
 * Description:       Service tickets and digital signage: a kiosk issues the ticket, a panel calls it between scheduled media, and an operator's console calls the next one.
 * Version:           1.4.0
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
define( 'WAITCAST_VERSION', '1.4.0' );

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

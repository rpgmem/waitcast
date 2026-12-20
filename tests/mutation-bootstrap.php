<?php
/**
 * Infection's own bootstrap (#626), loaded in Infection's process, never in
 * a test's.
 *
 * Infection reads the classes it mutates by reflection, which loads their
 * files in its own process. A file that opens with the plugin's direct-access
 * guard (`if ( ! defined( 'ABSPATH' ) ) { exit; }`) would end that process
 * there, with status 0 and no report, so the run would look finished; a
 * class that extends one of WordPress's (`WP_REST_Response`) would end it
 * with a fatal error. So this process gets the constant and WordPress's
 * declarations from the stubs PHPStan reads, which have no bodies. Each test
 * process boots the real WordPress, and never loads this file.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/vendor/wordpress/' );
}

require_once dirname( __DIR__ ) . '/vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';

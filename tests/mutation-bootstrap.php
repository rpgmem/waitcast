<?php
/**
 * Infection's own bootstrap (#626), loaded in Infection's process, never in
 * a test's.
 *
 * Infection reads the classes it mutates by reflection, which loads their
 * files in its own process. A file that opens with the plugin's direct-access
 * guard (`if ( ! defined( 'ABSPATH' ) ) { exit; }`) would end that process
 * there, with status 0 and no report, so the run would look finished. Each
 * test process boots WordPress, which defines the constant for real.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/vendor/wordpress/' );
}

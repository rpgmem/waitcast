<?php
/**
 * PHPUnit bootstrap for the unit suite: plain PHP with Brain Monkey, no
 * WordPress. The plugin's classes load through Composer's classmap; the main
 * plugin file is read as text by the tests that need it, never included,
 * because including it would call WordPress functions at load time.
 */

declare(strict_types=1);

// Patchwork must load before anything defines the functions Brain Monkey
// redefines, so it comes before the Composer autoloader.
require_once __DIR__ . '/../vendor/antecedent/patchwork/Patchwork.php';
require_once __DIR__ . '/../vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

// The main plugin file is never included here (see above), so its version
// constant is read from the file's text: one literal, never a copy.
if ( ! defined( 'WAITCAST_VERSION' ) ) {
	$ie_main = (string) file_get_contents( __DIR__ . '/../waitcast.php' );
	if ( 1 !== preg_match( "/define\\( 'WAITCAST_VERSION', '([^']+)' \\);/", $ie_main, $ie_match ) ) {
		throw new RuntimeException( 'The main plugin file defines no WAITCAST_VERSION.' );
	}
	define( 'WAITCAST_VERSION', $ie_match[1] );
	// The vendored libraries' versions, read the same way (#805).
	preg_match_all( "/^define\\( '(WAITCAST_[A-Z0-9_]+_VERSION)', '([^']+)' \\);/m", $ie_main, $ie_libs, PREG_SET_ORDER );
	foreach ( $ie_libs as $ie_lib ) {
		if ( ! defined( $ie_lib[1] ) ) {
			define( $ie_lib[1], $ie_lib[2] );
		}
	}
	unset( $ie_main, $ie_match, $ie_libs, $ie_lib );
}

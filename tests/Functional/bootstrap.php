<?php
/**
 * Bootstrap for the functional suite, which loads a real WordPress.
 *
 * Expects vendor/wp-phpunit/wp-phpunit/ and a wp-tests-config.php at the
 * project root, created by bin/install-wp-tests.sh.
 */

declare(strict_types=1);

$project_root = dirname( __DIR__, 2 );

require_once $project_root . '/vendor/autoload.php';

$tests_dir = $project_root . '/vendor/wp-phpunit/wp-phpunit';
$config    = $project_root . '/wp-tests-config.php';

if ( ! file_exists( $config ) ) {
	fwrite( STDERR, "wp-tests-config.php not found at $config: run bin/install-wp-tests.sh first.\n" );
	exit( 1 );
}

// Infection stops its initial run at the first line on STDERR (#802), and
// a test that hands Imagick a damaged PDF on purpose has Ghostscript, a
// child process, write its complaint there. The mutation workflow names a
// file in WAITCAST_CHILD_STDERR: closing STDERR frees descriptor 2, and the
// next file opened takes it, so every child this process starts writes
// there instead. Any other run leaves STDERR alone.
$waitcast_child_stderr = getenv( 'WAITCAST_CHILD_STDERR' );
if ( is_string( $waitcast_child_stderr ) && '' !== $waitcast_child_stderr ) {
	$waitcast_child_dir = dirname( $waitcast_child_stderr );
	if ( ! is_dir( $waitcast_child_dir ) && ! mkdir( $waitcast_child_dir, 0777, true ) && ! is_dir( $waitcast_child_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- before WordPress loads.
		fwrite( STDERR, "WAITCAST_CHILD_STDERR: cannot create $waitcast_child_dir.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}
	fclose( STDERR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- frees descriptor 2 for the file below.
	// Unopened, or closed later, descriptor 2 would go to whatever the tests
	// open next, such as the database's socket.
	$waitcast_child_handle = fopen( $waitcast_child_stderr, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- takes descriptor 2.
	if ( false === $waitcast_child_handle ) {
		echo "WAITCAST_CHILD_STDERR: cannot open $waitcast_child_stderr.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CLI message.
		exit( 1 );
	}
	// A global would not do: the WordPress test case clears them, and the
	// handle with it. The shutdown closure holds it to the process's end.
	register_shutdown_function(
		static function () use ( $waitcast_child_handle ): void {
			fflush( $waitcast_child_handle );
		}
	);
	unset( $waitcast_child_handle );
}

if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
	define( 'WP_TESTS_CONFIG_FILE_PATH', $config );
}

require_once $tests_dir . '/includes/functions.php';

// Load the plugin as WordPress would, before its own hooks fire.
tests_add_filter(
	'muplugins_loaded',
	static function () use ( $project_root ): void {
		require_once $project_root . '/waitcast.php';
	}
);

// The test site is http://example.org: let devices talk to it, as a local
// site would. TransportTest takes the filter off to see the refusal (#219).
tests_add_filter( 'waitcast_devices_require_https', '__return_false' );

require $tests_dir . '/includes/bootstrap.php';

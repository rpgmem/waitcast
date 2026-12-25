<?php
/**
 * Post-deploy smoke for the testes host.
 *
 * Runs on the testes server over SSH right after the rsync, boots the real
 * WordPress and checks what only the real host can answer: did the deploy
 * land, and is the plugin running there. It is an alarm, not a merge gate:
 * `deploy-develop.yml` runs on push to `develop`, after the merge.
 *
 * Checks:
 *   1. The plugin is active. Files landing in a deactivated plugin look
 *      healthy on disk and do nothing.
 *   2. The live WAITCAST_VERSION equals the commit's. A deploy that silently
 *      did not land leaves the host on an older version.
 *   3. The device page's rewrite rule is in the stored rules, so a paired
 *      issuer or panel opens instead of a 404.
 *   4. The stored schema revision has reached Schema::REVISION and every
 *      table exists: an update from GitHub runs no activation hook, so the
 *      migrator on `plugins_loaded` is what builds them.
 *
 * Usage: php testes-smoke.php <absolute-plugin-dir> <expected-version>
 * Exit codes: 0 = pass or skipped, 1 = a check failed.
 *
 * @package WaitCast
 */

declare(strict_types=1);

// The plugin's floor. A managed host's CLI binary can be older than the
// PHP the site runs on; that is not the plugin's defect, so it skips.
const WAITCAST_SMOKE_MIN_PHP = '8.3';

$waitcast_dir      = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$waitcast_expected = (string) ( $argv[2] ?? '' );

echo "WaitCast post-deploy smoke\n";

if ( '' === $waitcast_dir || '' === $waitcast_expected ) {
	echo "  [FAIL] usage: php testes-smoke.php <plugin-dir> <expected-version>\n";
	exit( 1 );
}

if ( version_compare( PHP_VERSION, WAITCAST_SMOKE_MIN_PHP, '<' ) ) {
	printf( "  SKIPPED: this host's PHP CLI is %s, below the plugin's floor %s. Point the workflow at a newer binary to enable the smoke.\n", PHP_VERSION, WAITCAST_SMOKE_MIN_PHP );
	exit( 0 );
}

$waitcast_load = dirname( $waitcast_dir, 3 ) . '/wp-load.php';
if ( ! is_file( $waitcast_load ) ) {
	printf( "  [FAIL] wp-load.php not found at %s\n", $waitcast_load );
	exit( 1 );
}

// wp_die() on an unreachable database prints its page and exits 0, which
// would read as a pass with no check run. Any end before the verdict fails.
$waitcast_done = false;
register_shutdown_function(
	static function () use ( &$waitcast_done ): void {
		if ( ! $waitcast_done ) {
			echo "\n  [FAIL] WordPress ended before the smoke finished (database unreachable, or a fatal while booting).\n";
			exit( 1 );
		}
	}
);

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
define( 'WP_USE_THEMES', false );
require $waitcast_load;
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$waitcast_ok = true;

/**
 * Print one result and remember a failure.
 *
 * @param bool   $ok     Whether it passed.
 * @param string $label  Check name.
 * @param string $detail What was seen.
 */
$waitcast_check = static function ( bool $ok, string $label, string $detail ) use ( &$waitcast_ok ): void {
	printf( "  [%s] %-28s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail );
	$waitcast_ok = $waitcast_ok && $ok;
};

$waitcast_active = is_plugin_active( 'waitcast/waitcast.php' );
$waitcast_check( $waitcast_active, 'plugin active', $waitcast_active ? 'waitcast/waitcast.php' : 'not active: activate it once in Plugins' );

$waitcast_live = defined( 'WAITCAST_VERSION' ) ? (string) constant( 'WAITCAST_VERSION' ) : '(not loaded)';
$waitcast_check( $waitcast_live === $waitcast_expected, 'live version', sprintf( 'host %s, commit %s', $waitcast_live, $waitcast_expected ) );

if ( ! $waitcast_active ) {
	printf( "  [SKIP] %-28s %s\n", 'rewrite rule, schema', 'the plugin is not active, so it adds neither' );
} else {
	$waitcast_rules = get_option( 'rewrite_rules' );
	// Matched on the rule's target, not its pattern, whose escaping is an
	// implementation detail.
	$waitcast_has = is_array( $waitcast_rules ) && in_array( 'index.php?' . \WaitCast\Devices\DevicePage::QUERY_VAR . '=1', $waitcast_rules, true );
	$waitcast_check( $waitcast_has, 'device rewrite rule', $waitcast_has ? 'present' : 'missing from rewrite_rules' );

	$waitcast_revision = (int) get_option( \WaitCast\Database\Migrator::REVISION_OPTION, 0 );
	$waitcast_check( $waitcast_revision >= \WaitCast\Database\Schema::REVISION, 'schema revision', sprintf( 'stored %d, code %d', $waitcast_revision, \WaitCast\Database\Schema::REVISION ) );

	global $wpdb;
	$waitcast_missing = array();
	foreach ( \WaitCast\Database\Schema::ALL as $waitcast_table ) {
		$waitcast_name = \WaitCast\Database\Schema::table( $waitcast_table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off existence check on the plugin's own tables.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $waitcast_name ) ) ) !== $waitcast_name ) {
			$waitcast_missing[] = $waitcast_table;
		}
	}
	$waitcast_check( array() === $waitcast_missing, 'tables', array() === $waitcast_missing ? count( \WaitCast\Database\Schema::ALL ) . ' present' : 'missing: ' . implode( ', ', $waitcast_missing ) );
}

$waitcast_done = true;
echo $waitcast_ok ? "SMOKE PASSED\n" : "SMOKE FAILED\n";
exit( $waitcast_ok ? 0 : 1 );

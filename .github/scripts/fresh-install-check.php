<?php
/**
 * Fresh-install gate: activate into an empty database, compare, uninstall,
 * and prove nothing is left (#625).
 *
 * Free Form Certificate's `fresh-install` job is the model
 * (rpgmem/ffcertificate#994). The unit guard `UninstallTest` compares lists
 * with lists: `uninstall.php` names every option the code passes to
 * `update_option()` and drops exactly `Schema::ALL`. It cannot see what a
 * real activation writes (a key assembled at run time, an option WordPress
 * writes on the plugin's behalf, a role), nor whether the statements in
 * `uninstall.php` actually remove anything when they run against a real
 * database. This script runs against a throwaway WordPress the workflow
 * installed onto an empty database, so every object of WaitCast's that it
 * finds was made by this plugin, and the comparison runs both ways.
 *
 * Phases, in the order the workflow runs them:
 *
 *   activate  The plugin was just activated. Every table of `Schema::ALL`
 *             exists, no other `waitcast_` table does, every `dbDelta()`
 *             statement replays with no change (the MariaDB the job pins,
 *             not the MySQL the functional suite runs on), and every
 *             object found is one `uninstall.php` removes.
 *   seeded    The screenshot seed filled the site (devices, tickets, the
 *             operators' desks and locations, settings). The same "found
 *             means declared" checks again, over what a used site carries.
 *             It records the scheduled events in the state file, because
 *             deactivation clears them before `uninstall.php` runs.
 *   plant     The plugin is deactivated. The events deactivation cleared go
 *             back, and one row per meta key and one transient per prefix
 *             `uninstall.php` names are written, so the uninstall phase
 *             measures `uninstall.php` alone rather than the deactivation
 *             hooks. Then the positive control: every reader must see what
 *             was planted, or a zero after the uninstall would mean nothing.
 *   uninstall The plugin was deleted. No table, option, transient, role,
 *             capability, meta row, scheduled event or uploads folder of
 *             WaitCast's is left, except what `KEPT` names with its reason.
 *
 * Usage:
 *   php fresh-install-check.php <wp-root> <uninstall.php> <phase> [state.json]
 *
 * The uninstall phase runs after WordPress deleted the plugin's folder, so
 * the workflow runs this file and reads `uninstall.php` from the checkout,
 * and copies the plugin into the site rather than linking it: never delete
 * the plugin from a symlinked checkout, whose folder is the repository.
 *
 * Exit codes: 0 = pass, 1 = a check failed.
 *
 * @package WaitCast
 */

declare(strict_types=1);

// phpcs:ignoreFile -- CI tooling that never ships (.distignore drops .github/); it reads a throwaway site from the command line.

/**
 * What a site keeps after the uninstall on purpose, each with its reason.
 * A thing that is merely missing from `uninstall.php` does not belong here.
 *
 * @var array<string, array<string, string>>
 */
const WAITCAST_FRESH_KEPT = array(
	'post meta' => array(
		'_waitcast_panels_only' => 'Uninstall keeps the panels-only files, their attachments and their rule (.claude/rules/panel.md); the mark stays with them.',
	),
	'uploads'   => array(
		'waitcast-private' => 'The panels-only folder: the site\'s media, kept with its deny rule by decision (#255).',
	),
);

/**
 * Print one result.
 *
 * @param bool   $ok     Whether the check passed.
 * @param string $label  Short name.
 * @param string $detail What was found.
 */
function waitcast_fresh_check( bool $ok, string $label, string $detail = '' ): bool {
	printf( "  [%s] %-40s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail );
	return $ok;
}

/**
 * Print a line that is information, never a verdict.
 *
 * @param string $label  Short name.
 * @param string $detail What was found.
 */
function waitcast_fresh_info( string $label, string $detail ): void {
	printf( "  [INFO] %-40s %s\n", $label, $detail );
}

/**
 * Read what `uninstall.php` removes, as text: including it would run it.
 *
 * @param string $file Path of uninstall.php.
 * @return array<string, list<string>>
 */
function waitcast_fresh_manifest( string $file ): array {
	$code = (string) file_get_contents( $file );
	$read = static function ( string $pattern ) use ( $code ): array {
		preg_match_all( $pattern, $code, $found );
		return array_values( array_unique( $found[1] ) );
	};
	$tables = array();
	if ( preg_match( '/\$waitcast_tables\s*=\s*array\(([^)]*)\)/', $code, $list ) ) {
		preg_match_all( "/'([a-z_]+)'/", $list[1], $names );
		$tables = $names[1];
	}
	// The roles whose members lose their membership row: read only while
	// the loop that strips it is there.
	$members = array();
	if ( false !== strpos( $code, '->remove_role(' ) && preg_match( '/\$waitcast_roles\s*=\s*array\(([^)]*)\)/', $code, $list ) ) {
		preg_match_all( "/'([a-z_]+)'/", $list[1], $names );
		$members = $names[1];
	}
	return array(
		'tables'          => $tables,
		'options'         => $read( "/\bdelete_option\(\s*'([^']+)'\s*\)/" ),
		'site transients' => $read( "/\bdelete_site_transient\(\s*'([^']+)'\s*\)/" ),
		'transients'      => $read( "/esc_like\(\s*'_transient_(?!timeout_)([^']+)'\s*\)/" ),
		'user meta'       => $read( "/delete_metadata\(\s*'user',\s*0,\s*'([^']+)'/" ),
		'post meta'       => $read( "/delete_metadata\(\s*'post',\s*0,\s*'([^']+)'/" ),
		'events'          => $read( "/\bwp_(?:clear_scheduled|unschedule)_hook\(\s*'([^']+)'\s*\)/" ),
		'roles'           => $read( "/\bremove_role\(\s*'([^']+)'\s*\)/" ),
		'memberships'     => $members,
		'uploads'         => $read( "/basedir'\]\s*\)\s*\.\s*'([^']+)'/" ),
	);
}

/**
 * Every object of WaitCast's in the database and under uploads, by kind.
 *
 * @return array<string, list<string>>
 */
function waitcast_fresh_footprint(): array {
	global $wpdb;
	$sorted = static function ( array $values ): array {
		$values = array_values( array_unique( array_map( 'strval', $values ) ) );
		sort( $values );
		return $values;
	};

	$tables = array();
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'waitcast_' ) . '%' ) ) as $table ) {
		$tables[] = substr( (string) $table, strlen( $wpdb->prefix ) );
	}

	// `_` is a LIKE wildcard: escaped, so another plugin's `waitcastx` is
	// never counted against this one.
	$option_rows = (array) $wpdb->get_col(
		$wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( 'waitcast_' ) . '%',
			$wpdb->esc_like( '_transient_' ) . '%' . $wpdb->esc_like( 'waitcast_' ) . '%',
			$wpdb->esc_like( '_site_transient_' ) . '%' . $wpdb->esc_like( 'waitcast_' ) . '%'
		)
	);
	$options         = array();
	$transients      = array();
	$site_transients = array();
	foreach ( $option_rows as $name ) {
		$name = (string) $name;
		if ( preg_match( '/^_transient_(?:timeout_)?(waitcast_.*)$/', $name, $m ) ) {
			$transients[] = $m[1];
		} elseif ( preg_match( '/^_site_transient_(?:timeout_)?(waitcast_.*)$/', $name, $m ) ) {
			$site_transients[] = $m[1];
		} elseif ( 0 === strpos( $name, 'waitcast_' ) ) {
			$options[] = $name;
		}
	}

	$user_meta = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( 'waitcast_' ) . '%', $wpdb->esc_like( '_waitcast_' ) . '%' ) );
	$post_meta = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $wpdb->postmeta, $wpdb->esc_like( 'waitcast_' ) . '%', $wpdb->esc_like( '_waitcast_' ) . '%' ) );

	// Read from the stored option, never from what a filter answers: the
	// plugin grants a manage_options holder its capabilities through
	// `user_has_cap`, which writes nothing.
	$roles = array();
	$caps  = array();
	foreach ( (array) get_option( $wpdb->prefix . 'user_roles', array() ) as $slug => $role ) {
		if ( 0 === strpos( (string) $slug, 'waitcast_' ) ) {
			$roles[] = (string) $slug;
			continue;
		}
		foreach ( array_keys( (array) ( $role['capabilities'] ?? array() ) ) as $cap ) {
			if ( 0 === strpos( (string) $cap, 'waitcast_' ) ) {
				$caps[] = 'role ' . $slug . ': ' . $cap;
			}
		}
	}
	// A user's own grants and role memberships share one meta row; a role
	// removed by remove_role() stays named there unless something takes it.
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s', $wpdb->usermeta, $wpdb->prefix . 'capabilities' ) ) as $row ) {
		$granted = maybe_unserialize( (string) $row->meta_value );
		foreach ( array_keys( is_array( $granted ) ? $granted : array() ) as $cap ) {
			if ( 0 === strpos( (string) $cap, 'waitcast_' ) ) {
				$caps[] = 'user ' . (int) $row->user_id . ': ' . $cap;
			}
		}
	}

	$events = array();
	foreach ( (array) _get_cron_array() as $hooks ) {
		foreach ( array_keys( (array) $hooks ) as $hook ) {
			if ( 0 === strpos( (string) $hook, 'waitcast_' ) ) {
				$events[] = (string) $hook;
			}
		}
	}

	$uploads = array();
	$base    = (string) wp_upload_dir( null, false )['basedir'];
	foreach ( (array) scandir( $base ) as $entry ) {
		if ( is_string( $entry ) && 0 === strpos( $entry, 'waitcast' ) ) {
			$uploads[] = $entry;
		}
	}

	return array(
		'tables'          => $sorted( $tables ),
		'options'         => $sorted( $options ),
		'transients'      => $sorted( $transients ),
		'site transients' => $sorted( $site_transients ),
		'user meta'       => $sorted( $user_meta ),
		'post meta'       => $sorted( $post_meta ),
		'roles'           => $sorted( $roles ),
		'capabilities'    => $sorted( $caps ),
		'events'          => $sorted( $events ),
		'uploads'         => $sorted( $uploads ),
	);
}

/**
 * The objects found that `uninstall.php` does not remove, by kind.
 *
 * @param array<string, list<string>> $found    The footprint.
 * @param array<string, list<string>> $manifest What uninstall.php removes.
 * @return array<string, list<string>>
 */
function waitcast_fresh_undeclared( array $found, array $manifest ): array {
	$covered = static function ( string $kind, string $name ) use ( $manifest ): bool {
		if ( isset( WAITCAST_FRESH_KEPT[ $kind ][ $name ] ) ) {
			return true;
		}
		switch ( $kind ) {
			case 'transients':
				foreach ( $manifest['transients'] as $prefix ) {
					if ( 0 === strpos( $name, $prefix ) ) {
						return true;
					}
				}
				return false;
			case 'uploads':
				foreach ( $manifest['uploads'] as $path ) {
					if ( strtok( $path, '/' ) === $name ) {
						return true;
					}
				}
				return false;
			case 'capabilities':
				// A user's membership of a role uninstall.php strips; a
				// capability written anywhere else never is.
				return (bool) preg_match( '/^user \d+: (.+)$/', $name, $m ) && in_array( $m[1], $manifest['memberships'], true );
			default:
				return in_array( $name, $manifest[ $kind ], true );
		}
	};
	$stray = array();
	foreach ( $found as $kind => $names ) {
		foreach ( $names as $name ) {
			if ( ! $covered( $kind, $name ) ) {
				$stray[ $kind ][] = $name;
			}
		}
	}
	return $stray;
}

/**
 * Fail on anything found that `uninstall.php` does not remove.
 *
 * @param array<string, list<string>> $found    The footprint.
 * @param array<string, list<string>> $manifest What uninstall.php removes.
 */
function waitcast_fresh_all_declared( array $found, array $manifest ): bool {
	$stray = waitcast_fresh_undeclared( $found, $manifest );
	$ok    = true;
	foreach ( $found as $kind => $names ) {
		$ok = waitcast_fresh_check(
			! isset( $stray[ $kind ] ),
			$kind . ' found are all removed',
			isset( $stray[ $kind ] )
				? implode( ', ', $stray[ $kind ] ) . ' — remove it in uninstall.php'
				: count( $names ) . ' found' . ( $names ? ': ' . implode( ', ', $names ) : '' )
		) && $ok;
	}
	return $ok;
}

// ------------------------------------------------------------------ arguments

$waitcast_root     = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$waitcast_manifest = (string) ( $argv[2] ?? '' );
$waitcast_phase    = (string) ( $argv[3] ?? '' );
$waitcast_state    = (string) ( $argv[4] ?? '' );

if ( '' === $waitcast_root || ! is_readable( $waitcast_manifest ) || ! in_array( $waitcast_phase, array( 'activate', 'seeded', 'plant', 'uninstall' ), true ) ) {
	fwrite( STDERR, "usage: fresh-install-check.php <wp-root> <uninstall.php> activate|seeded|plant|uninstall [state.json]\n" );
	exit( 1 );
}
if ( in_array( $waitcast_phase, array( 'seeded', 'plant' ), true ) && '' === $waitcast_state ) {
	fwrite( STDERR, "the {$waitcast_phase} phase needs the state file\n" );
	exit( 1 );
}

$manifest = waitcast_fresh_manifest( $waitcast_manifest );

// A parser that reads nothing would turn every check into a vacuous pass.
// The memberships are empty when uninstall.php stops stripping them, which
// the capability checks below report by name.
$waitcast_unparsed = array_keys( array_filter( $manifest, static fn( array $names ): bool => array() === $names ) );
$waitcast_unparsed = array_values( array_diff( $waitcast_unparsed, array( 'memberships' ) ) );
if ( array() !== $waitcast_unparsed ) {
	fwrite( STDERR, 'could not read ' . implode( ', ', $waitcast_unparsed ) . " out of uninstall.php — fix the parser.\n" );
	exit( 1 );
}

echo "WaitCast fresh-install check ({$waitcast_phase})\n";
$waitcast_counts = array();
foreach ( $manifest as $kind => $names ) {
	$waitcast_counts[] = count( $names ) . ' ' . $kind;
}
echo '  uninstall.php removes: ' . implode( ', ', $waitcast_counts ) . "\n\n";

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require_once $waitcast_root . '/wp-load.php';

global $wpdb;
$ok = true;

if ( 'activate' === $waitcast_phase ) {
	waitcast_fresh_info( 'database server', (string) $wpdb->get_var( 'SELECT VERSION()' ) . '  sql_mode=' . (string) $wpdb->get_var( 'SELECT @@sql_mode' ) );

	$ok = waitcast_fresh_check( in_array( 'waitcast/waitcast.php', (array) get_option( 'active_plugins', array() ), true ), 'plugin active' ) && $ok;
	$ok = waitcast_fresh_check( class_exists( \WaitCast\Database\Schema::class ), 'plugin loaded' ) && $ok;
	if ( ! $ok ) {
		echo "\nFRESH-INSTALL CHECK FAILED\n";
		exit( 1 );
	}

	$found    = waitcast_fresh_footprint();
	$declared = \WaitCast\Database\Schema::ALL;
	$missing  = array_values( array_diff( $declared, $found['tables'] ) );
	$extra    = array_values( array_diff( $found['tables'], $declared ) );
	$ok       = waitcast_fresh_check( array() === $missing, 'Schema::ALL created', array() === $missing ? count( $declared ) . '/' . count( $declared ) : 'never created: ' . implode( ', ', $missing ) ) && $ok;
	$ok       = waitcast_fresh_check( array() === $extra, 'no table outside Schema::ALL', array() === $extra ? 'none' : implode( ', ', $extra ) ) && $ok;

	foreach ( $declared as $table ) {
		$engine = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->prefix . $table ) );
		if ( 'InnoDB' !== $engine ) {
			$ok = waitcast_fresh_check( false, 'InnoDB', $table . ' is ' . ( '' === $engine ? 'missing' : $engine ) ) && $ok;
		}
	}

	$revision = (int) get_option( \WaitCast\Database\Migrator::REVISION_OPTION, 0 );
	$ok       = waitcast_fresh_check( \WaitCast\Database\Schema::REVISION === $revision, 'schema revision recorded', $revision . ' / ' . \WaitCast\Database\Schema::REVISION ) && $ok;

	// The class no other gate sees on this server: a statement dbDelta() can
	// never satisfy is ALTERed again on every run, in silence. Replayed
	// against the tables it just built, an empty change list is the only
	// correct answer (rpgmem/ffcertificate#1087).
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$changes = dbDelta( \WaitCast\Database\Schema::sql( $wpdb->get_charset_collate() ), false );
	$ok      = waitcast_fresh_check( array() === $changes, 'dbDelta replays with no change', array() === $changes ? count( $declared ) . ' statements' : count( $changes ) . ' changes' ) && $ok;
	if ( array() !== $changes ) {
		foreach ( $changes as $change ) {
			echo '         ' . $change . "\n";
		}
		foreach ( array_unique( array_map( static fn( $key ): string => (string) $key, array_keys( $changes ) ) ) as $key ) {
			$table = strtok( $key, '.' );
			$row   = $wpdb->get_row( 'SHOW CREATE TABLE `' . esc_sql( (string) $table ) . '`', ARRAY_N );
			if ( is_array( $row ) ) {
				echo "\n" . $row[1] . "\n";
			}
		}
	}

	$ok = waitcast_fresh_all_declared( $found, $manifest ) && $ok;
} elseif ( 'seeded' === $waitcast_phase ) {
	$found = waitcast_fresh_footprint();
	$ok    = waitcast_fresh_check( array() !== $found['user meta'], 'the seed wrote user meta', implode( ', ', $found['user meta'] ) ) && $ok;
	$ok    = waitcast_fresh_all_declared( $found, $manifest ) && $ok;

	$events = array();
	foreach ( (array) _get_cron_array() as $time => $hooks ) {
		foreach ( (array) $hooks as $hook => $instances ) {
			if ( 0 !== strpos( (string) $hook, 'waitcast_' ) ) {
				continue;
			}
			foreach ( (array) $instances as $event ) {
				$events[] = array(
					'time'     => (int) $time,
					'hook'     => (string) $hook,
					'args'     => (array) ( $event['args'] ?? array() ),
					'schedule' => $event['schedule'] ?? false,
				);
			}
		}
	}
	$ok = waitcast_fresh_check( array() !== $events, 'events scheduled', count( $events ) . ' recorded for the plant phase' ) && $ok;
	file_put_contents( $waitcast_state, (string) wp_json_encode( array( 'events' => $events ) ) );
} elseif ( 'plant' === $waitcast_phase ) {
	$ok = waitcast_fresh_check( ! in_array( 'waitcast/waitcast.php', (array) get_option( 'active_plugins', array() ), true ), 'plugin deactivated' ) && $ok;

	// Deactivation cleared the events; put back what the seeded site had,
	// so only uninstall.php can remove them.
	$state  = json_decode( (string) file_get_contents( $waitcast_state ), true );
	$events = is_array( $state ) ? (array) ( $state['events'] ?? array() ) : array();
	foreach ( $events as $event ) {
		if ( false !== wp_next_scheduled( $event['hook'], $event['args'] ) ) {
			continue;
		}
		if ( is_string( $event['schedule'] ) && '' !== $event['schedule'] && isset( wp_get_schedules()[ $event['schedule'] ] ) ) {
			wp_schedule_event( $event['time'], $event['schedule'], $event['hook'], $event['args'] );
		} else {
			// A recurrence the inactive plugin registers no longer exists;
			// a single event under the same hook is the same residue.
			wp_schedule_single_event( $event['time'], $event['hook'], $event['args'] );
		}
	}
	// One event with an argument, the shape only wp_unschedule_hook() takes.
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'waitcast_settle_close', array( 999 ) );

	// One row per key and one transient per prefix uninstall.php names: what
	// is measured is whether its statements match rows on this server.
	$post = wp_insert_post(
		array(
			'post_title'  => 'WaitCast fresh-install residue',
			'post_status' => 'draft',
		)
	);
	foreach ( $manifest['post meta'] as $key ) {
		update_post_meta( (int) $post, $key, '1' );
	}
	foreach ( $manifest['user meta'] as $key ) {
		update_user_meta( 1, $key, '1' );
	}
	foreach ( $manifest['transients'] as $prefix ) {
		set_transient( $prefix . 'fresh', 1, HOUR_IN_SECONDS );
	}
	foreach ( $manifest['site transients'] as $name ) {
		set_site_transient( $name, 1, HOUR_IN_SECONDS );
	}
	$base = (string) wp_upload_dir( null, false )['basedir'];
	foreach ( $manifest['uploads'] as $path ) {
		wp_mkdir_p( $base . '/' . $path );
		file_put_contents( $base . '/' . $path . '/fresh-install.txt', 'residue' );
	}

	// The positive control: a reader that sees nothing would read the
	// uninstall phase's zeros as clean.
	$found = waitcast_fresh_footprint();
	foreach ( array( 'tables', 'options', 'transients', 'site transients', 'user meta', 'post meta', 'roles', 'events', 'uploads' ) as $kind ) {
		$expected = 'transients' === $kind ? count( $manifest['transients'] ) : 1;
		$ok       = waitcast_fresh_check( count( $found[ $kind ] ) >= $expected, 'the reader sees ' . $kind, count( $found[ $kind ] ) . ' found' ) && $ok;
	}
	$missing = array_values( array_diff( $manifest['user meta'], $found['user meta'] ) );
	$ok      = waitcast_fresh_check( array() === $missing, 'every planted user meta key seen', array() === $missing ? 'all' : implode( ', ', $missing ) ) && $ok;
	$missing = array_values( array_diff( $manifest['post meta'], $found['post meta'] ) );
	$ok      = waitcast_fresh_check( array() === $missing, 'every planted post meta key seen', array() === $missing ? 'all' : implode( ', ', $missing ) ) && $ok;
	$ok      = waitcast_fresh_check( in_array( 'waitcast_settle_close', $found['events'], true ), 'the event with an argument seen' ) && $ok;
	$members = array_filter( $found['capabilities'], static fn( string $entry ): bool => 0 === strpos( $entry, 'user ' ) );
	$ok      = waitcast_fresh_check( array() !== $members, 'the reader sees role memberships', implode( ', ', $members ) ) && $ok;
} else {
	foreach ( waitcast_fresh_footprint() as $kind => $names ) {
		$left = array_values( array_filter( $names, static fn( string $name ): bool => ! isset( WAITCAST_FRESH_KEPT[ $kind ][ $name ] ) ) );
		$kept = array_values( array_diff( $names, $left ) );
		$ok   = waitcast_fresh_check(
			array() === $left,
			'no ' . $kind . ' left',
			( array() === $left ? '0 remaining' : implode( ', ', $left ) ) . ( $kept ? ' (kept by decision: ' . implode( ', ', $kept ) . ')' : '' )
		) && $ok;
	}
}

echo "\n" . ( $ok ? "FRESH-INSTALL CHECK PASSED\n" : "FRESH-INSTALL CHECK FAILED\n" );
exit( $ok ? 0 : 1 );

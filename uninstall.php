<?php
/**
 * Removes everything the plugin stored.
 *
 * WordPress runs this file when the plugin is deleted from the Plugins screen.
 * Each option, table, meta key and scheduled event the plugin writes is
 * deleted here, in the same change that adds it.
 *
 * @package WaitCast
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The GitHub updater's cached release.
delete_site_transient( 'waitcast_github_update' );

// WordPress includes this file inside a function, so the global is not in scope.
global $wpdb;

// The tables, named here because uninstall runs without the plugin loaded;
// UninstallTest holds this list to Schema::ALL. On a network, every site.
$waitcast_tables = array( 'waitcast_locations', 'waitcast_location_hours', 'waitcast_closures', 'waitcast_queues', 'waitcast_services', 'waitcast_desks', 'waitcast_desk_queues', 'waitcast_sequences', 'waitcast_tickets', 'waitcast_daily_stats' );
$waitcast_sites  = is_multisite() ? get_sites( array( 'fields' => 'ids' ) ) : array( 0 );
foreach ( $waitcast_sites as $waitcast_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $waitcast_site );
	}
	foreach ( $waitcast_tables as $waitcast_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping the plugin's own tables is what uninstall is for.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $waitcast_table ) );
	}
	delete_option( 'waitcast_schema_revision' );
	wp_clear_scheduled_hook( 'waitcast_daily' );
	if ( is_multisite() ) {
		restore_current_blog();
	}
}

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
$waitcast_tables = array( 'waitcast_locations', 'waitcast_location_hours', 'waitcast_closures', 'waitcast_queues', 'waitcast_services', 'waitcast_desks', 'waitcast_desk_queues', 'waitcast_desk_services', 'waitcast_sequences', 'waitcast_tickets', 'waitcast_daily_stats', 'waitcast_devices', 'waitcast_device_pairings', 'waitcast_content_items', 'waitcast_pauses', 'waitcast_hourly_stats', 'waitcast_operator_stats', 'waitcast_pause_stats', 'waitcast_ratings', 'waitcast_access_visitors', 'waitcast_access_entries', 'waitcast_plays', 'waitcast_sync_groups' );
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
	delete_option( 'waitcast_settings' );
	delete_option( 'waitcast_panel_messages' );
	delete_option( 'waitcast_panel_emergency' );
	// The alerts sent last, offered again on the Alerts screen (#286).
	delete_option( 'waitcast_alert_recent' );
	delete_option( 'waitcast_panel_diagnostics' );
	delete_option( 'waitcast_panel_sound_tests' );
	delete_option( 'waitcast_panel_wakes' );
	delete_option( 'waitcast_holidays' );
	delete_option( 'waitcast_call_order' );
	delete_option( 'waitcast_call_order_mixed' );
	delete_option( 'waitcast_priority_tiers' );
	// The visitors' photos (#377): encrypted, but personal data all the same.
	$waitcast_uploads = wp_upload_dir( null, false );
	$waitcast_access  = trailingslashit( (string) $waitcast_uploads['basedir'] ) . 'waitcast-access';
	if ( is_dir( $waitcast_access ) ) {
		// scandir() rather than glob(): the deny rule is a dot file.
		foreach ( (array) scandir( $waitcast_access ) as $waitcast_file ) {
			if ( is_string( $waitcast_file ) && is_file( $waitcast_access . '/' . $waitcast_file ) ) {
				wp_delete_file( $waitcast_access . '/' . $waitcast_file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own folder under uploads, emptied just above.
		rmdir( $waitcast_access );
	}
	// The change signal each location's panels read (#450).
	$waitcast_signal = trailingslashit( (string) $waitcast_uploads['basedir'] ) . 'waitcast-signal';
	if ( is_dir( $waitcast_signal ) ) {
		foreach ( (array) scandir( $waitcast_signal ) as $waitcast_file ) {
			if ( is_string( $waitcast_file ) && is_file( $waitcast_signal . '/' . $waitcast_file ) ) {
				wp_delete_file( $waitcast_signal . '/' . $waitcast_file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own folder under uploads, emptied just above.
		rmdir( $waitcast_signal );
	}
	// What a panel shows of a page that refuses its frame, and the pictures
	// copied for it under uploads (#52).
	delete_option( 'waitcast_page_previews' );
	$waitcast_uploads = wp_upload_dir( null, false );
	$waitcast_folder  = trailingslashit( (string) $waitcast_uploads['basedir'] ) . 'waitcast/previews';
	if ( is_dir( $waitcast_folder ) ) {
		foreach ( (array) glob( $waitcast_folder . '/*' ) as $waitcast_file ) {
			if ( is_string( $waitcast_file ) && is_file( $waitcast_file ) ) {
				wp_delete_file( $waitcast_file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own folder under uploads, emptied just above.
		rmdir( $waitcast_folder );
		if ( array() === glob( dirname( $waitcast_folder ) . '/*' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's parent folder, removed only when nothing else is left in it.
			rmdir( dirname( $waitcast_folder ) );
		}
	}
	delete_option( 'waitcast_rewrite_revision' );
	// The roles live in each site's wp_user_roles; WaitCast never writes a
	// capability onto WordPress's own roles (Roles::grant() is a filter).
	// A user's membership is a row of their capabilities meta, which
	// remove_role() leaves behind, so it goes first, while the roles still
	// exist for WP_User to recognise (#625).
	$waitcast_roles = array( 'waitcast_operator', 'waitcast_manager', 'waitcast_administrator', 'waitcast_auditor', 'waitcast_integration', 'waitcast_integration_emergency' );
	foreach ( get_users(
		array(
			'role__in' => $waitcast_roles,
			'fields'   => 'ID',
		)
	) as $waitcast_user_id ) {
		$waitcast_user = new WP_User( (int) $waitcast_user_id );
		foreach ( $waitcast_roles as $waitcast_role ) {
			$waitcast_user->remove_role( $waitcast_role );
		}
	}
	remove_role( 'waitcast_operator' );
	remove_role( 'waitcast_manager' );
	remove_role( 'waitcast_administrator' );
	remove_role( 'waitcast_auditor' );
	remove_role( 'waitcast_integration' );
	remove_role( 'waitcast_integration_emergency' );
	delete_option( 'waitcast_roles_revision' );
	// The pairing lockouts, one transient per address that sent a wrong code.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients named by a hash cannot be listed any other way; they expire on their own where an object cache holds them.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_waitcast_pair_' ) . '%', $wpdb->esc_like( '_transient_timeout_waitcast_pair_' ) . '%' ) );
	// Each issuer's count of the current minute, one transient per device.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients named by a device id cannot be listed any other way; they expire within a minute where an object cache holds them.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_waitcast_issue_' ) . '%', $wpdb->esc_like( '_transient_timeout_waitcast_issue_' ) . '%' ) );
	// Each issuer's count of booking attempts in the current hour (#305).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients named by a device id cannot be listed any other way; they expire within an hour where an object cache holds them.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_waitcast_book_' ) . '%', $wpdb->esc_like( '_transient_timeout_waitcast_book_' ) . '%' ) );
	// Each issuer's count of visitor lookups in the current hour (#379).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients named by a device id cannot be listed any other way; they expire within an hour where an object cache holds them.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_waitcast_lookup_' ) . '%', $wpdb->esc_like( '_transient_timeout_waitcast_lookup_' ) . '%' ) );
	// An agenda's events (#477), one transient per item and day, and the
	// version of each item's last answer.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients named by an item and a hash cannot be listed any other way; they expire within a day where an object cache holds them.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_waitcast_agenda_' ) . '%', $wpdb->esc_like( '_transient_timeout_waitcast_agenda_' ) . '%' ) );
	delete_option( 'waitcast_agenda_changed' );
	wp_clear_scheduled_hook( 'waitcast_daily' );
	wp_clear_scheduled_hook( 'waitcast_turnover' );
	wp_clear_scheduled_hook( 'waitcast_device_alert' );
	delete_option( 'waitcast_device_alerts' );
	wp_clear_scheduled_hook( 'waitcast_weather_refresh' );
	delete_option( 'waitcast_weather' );
	wp_clear_scheduled_hook( 'waitcast_ticker_feeds_refresh' );
	delete_option( 'waitcast_ticker_feeds' );
	// A close waiting out its Undo (#349) is one event per location, with
	// the location as its argument, which only this call removes.
	wp_unschedule_hook( 'waitcast_settle_close' );
	// The last measure of the panels-only folder (#255). The files, their
	// attachments and the folder's deny rule stay: they are the site's media,
	// and the rule keeps them off the internet where the server reads it.
	delete_option( 'waitcast_private_media_check' );
	// The desk each operator chose today; user meta is shared by every site of
	// a network, so deleting it once per site deletes nothing twice.
	delete_metadata( 'user', 0, 'waitcast_console_desk', '', true );
	// The locations each operator works at (#210).
	delete_metadata( 'user', 0, 'waitcast_locations', '', true );
	// The queues each operator serves, by location (#363).
	delete_metadata( 'user', 0, 'waitcast_queues', '', true );
	// The codec read from a video WordPress stored none for (#32).
	delete_metadata( 'post', 0, '_waitcast_video_codec', '', true );
	// The mark on the captures WaitCast made (#160); the images stay in the
	// Media Library, as every other file the plugin played does.
	delete_metadata( 'post', 0, '_waitcast_capture', '', true );
	// A PDF's pages (#650) are images made from a PDF the site keeps, hidden
	// from the Media Library while the plugin runs: they go, and the PDF stays.
	$waitcast_pages = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => '_waitcast_pdf_page', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, on uninstall.
		)
	);
	foreach ( $waitcast_pages as $waitcast_page ) {
		wp_delete_attachment( (int) $waitcast_page, true );
	}
	delete_metadata( 'post', 0, '_waitcast_pdf_page', '', true );
	delete_metadata( 'post', 0, '_waitcast_pdf_pages', '', true );
	delete_metadata( 'post', 0, '_waitcast_pdf_source', '', true );
	delete_option( 'waitcast_pdf_converter' );
	wp_unschedule_hook( 'waitcast_pdf_convert' );
	if ( is_multisite() ) {
		restore_current_blog();
	}
}

<?php
/**
 * Removes everything the plugin stored.
 *
 * WordPress runs this file when the plugin is deleted from the Plugins screen.
 * Each option, table, meta key and scheduled event the plugin writes is
 * deleted here, in the same change that adds it. The plugin writes nothing
 * yet.
 *
 * @package WaitCast
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

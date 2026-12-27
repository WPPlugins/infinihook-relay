<?php
/**
 * Uninstall cleanup: drop InfiniHook Relay tables, option and cron events.
 *
 * Runs only when the plugin is deleted (WP_UNINSTALL_PLUGIN), never on
 * deactivation. On multisite every site's tables/option are removed.
 *
 * @package InfiniHook Relay
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove InfiniHook Relay data for the current site.
 */
function infinihook_relay_uninstall_site() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall: dropping the plugin's own custom table; name is prefix + hard-coded suffix.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}infinihook_relay_deliveries" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall: dropping the plugin's own custom table; name is prefix + hard-coded suffix.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}infinihook_relay_endpoints" );

	delete_option( 'infinihook_relay_version' );
	// wp_unschedule_hook() removes events with any arguments
	// (infinihook_relay_deliver_now events carry a delivery ID).
	wp_unschedule_hook( 'infinihook_relay_process_queue' );
	wp_unschedule_hook( 'infinihook_relay_deliver_now' );
}

if ( is_multisite() ) {
	$infinihook_relay_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $infinihook_relay_site_ids as $infinihook_relay_site_id ) {
		switch_to_blog( $infinihook_relay_site_id );
		infinihook_relay_uninstall_site();
		restore_current_blog();
	}
} else {
	infinihook_relay_uninstall_site();
}

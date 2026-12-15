<?php
/**
 * Runs only when the plugin is deleted from the WordPress admin.
 * Removes all DevDome Redirect Manager data (settings table, options, transients).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/** Everything this plugin stored on the current site: its two tables, its options and its transients. */
function devdredi_uninstall_site() {
global $wpdb;
wp_clear_scheduled_hook( 'devdredi_refresh_bots' ); // deactivation clears it on one site of a network only

$devdredi_table = $wpdb->prefix . 'devdredi_settings';
// phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- one-time uninstall cleanup of the plugin's own data; table from $wpdb->prefix; LIKE values prepared.
$wpdb->query( "DROP TABLE IF EXISTS {$devdredi_table}" );
$devdredi_passes = $wpdb->prefix . 'devdredi_passes';
$wpdb->query( "DROP TABLE IF EXISTS {$devdredi_passes}" );

foreach ( array( 'devdredi_', '_transient_devdredi_', '_transient_timeout_devdredi_' ) as $devdredi_start ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $devdredi_start ) . '%' ) );
}
// phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
}

// Coordinate shared-core cleanup (only if this is the last DevDome plugin installed). Its data is stored per site too.
require_once __DIR__ . '/lib/devdome-core/uninstall.php';
if ( is_multisite() ) {
	$devdredi_offset = 0;
	do {
		$devdredi_sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $devdredi_offset ) );
		foreach ( $devdredi_sites as $devdredi_blog_id ) {
			switch_to_blog( (int) $devdredi_blog_id );
			devdredi_uninstall_site();
			devdcorev1_uninstall_cleanup( 'devdome-redirect-manager/devdome-redirect-manager.php' );
			restore_current_blog();
		}
		$devdredi_offset += 100;
	} while ( 100 === count( $devdredi_sites ) );
} else {
	devdredi_uninstall_site();
}
devdcorev1_uninstall_cleanup( 'devdome-redirect-manager/devdome-redirect-manager.php' );

if ( function_exists( 'wp_cache_flush' ) ) {
	wp_cache_flush();
}

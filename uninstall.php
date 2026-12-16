<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$elingfk_uninstall_site = static function (): void {
	global $wpdb;

	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}elingfk_challenges" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}elingfk_limits" );
	delete_option( 'elingfk_settings' );
	delete_option( 'elingfk_db_version' );
	delete_transient( 'elingfk_last_send_error' );
	wp_clear_scheduled_hook( 'elingfk_cleanup' );
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		$elingfk_uninstall_site();
		restore_current_blog();
	}
} else {
	$elingfk_uninstall_site();
}

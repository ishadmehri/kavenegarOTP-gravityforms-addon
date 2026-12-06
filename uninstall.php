<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}elingfk_challenges" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}elingfk_limits" );
delete_option( 'elingfk_settings' );
delete_transient( 'elingfk_last_send_error' );
wp_clear_scheduled_hook( 'elingfk_cleanup' );

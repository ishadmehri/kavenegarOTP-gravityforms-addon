<?php
/**
 * Plugin Name: kavenegarOTP-gravityforms-addon
 * Description: تأیید شماره موبایل ایران داخل فرم گرویتی‌فرمز با کد پیامکی کاوه‌نگار.
 * Version: 1.0.11
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Iman Shadmehri
 * Author URI: https://elinweb.ir
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: elin-gf-kavenegar
 */

namespace ElinWeb\GF_Kavenegar;

defined( 'ABSPATH' ) || exit;

const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-plugin.php';

register_activation_hook( __FILE__, array( Store::class, 'activate' ) );
register_deactivation_hook( __FILE__, static function ( $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			wp_clear_scheduled_hook( Store::CLEANUP_HOOK );
			restore_current_blog();
		}
		return;
	}
	wp_clear_scheduled_hook( Store::CLEANUP_HOOK );
} );

add_action( 'wp_initialize_site', static function ( \WP_Site $site ): void {
	if ( is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
		switch_to_blog( (int) $site->blog_id );
		Store::install();
		restore_current_blog();
	}
} );
add_action( 'plugins_loaded', array( Store::class, 'maybe_upgrade' ), 5 );
add_action( Store::CLEANUP_HOOK, array( Store::class, 'cleanup' ) );
add_action( 'admin_menu', array( Settings::class, 'menu' ) );
add_action( 'admin_init', array( Settings::class, 'register' ) );
add_action( 'gform_loaded', array( Plugin::class, 'register' ), 20 );
add_action( 'admin_notices', array( Plugin::class, 'dependency_notice' ) );

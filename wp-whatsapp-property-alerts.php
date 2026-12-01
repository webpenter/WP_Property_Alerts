<?php
/**
 * Plugin Name: WP WhatsApp Property Alerts
 * Description: WhatsApp (and email) alerts for the Houzez and Homey themes: price drops, saved-search matches, reservation updates, and a "tell me when it appears" popup after searches.
 * Version: 1.0.4
 * Author: Webpenter
 * Text Domain: wpa
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPA_VERSION', '1.0.4' );
define( 'WPA_FILE', __FILE__ );
define( 'WPA_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPA_URL', plugin_dir_url( __FILE__ ) );

foreach ( array( 'util', 'settings', 'events', 'phone', 'db', 'queue', 'sender', 'matcher', 'alerts', 'houzez', 'homey', 'popup' ) as $wpa_file ) {
	require_once WPA_DIR . 'includes/class-wpa-' . $wpa_file . '.php';
}

register_activation_hook( __FILE__, array( 'WPA_DB', 'install' ) );
register_deactivation_hook( __FILE__, array( 'WPA_Queue', 'unschedule' ) );

add_action( 'plugins_loaded', function () {
	if ( WPA_DB::needs_install() ) {
		WPA_DB::install();
	}
	WPA_Settings::init();
	WPA_Phone::init();
	WPA_Queue::init();
	WPA_Popup::init();

	$mode = WPA_Util::mode();
	if ( 'houzez' === $mode ) {
		WPA_Houzez::init();
	} elseif ( 'homey' === $mode ) {
		WPA_Homey::init();
	}
} );

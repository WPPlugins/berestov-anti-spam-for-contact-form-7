<?php
/**
 * Plugin Name: Berestov Anti-spam for Contact Form 7
 * Plugin URI:  https://wordpress.org/plugins/berestov-anti-spam-for-contact-form-7/
 * Description: Adds a lightweight anti-spam layer to Contact Form 7 using a dynamic honeypot, one-time token, JavaScript marker, behavior marker, and time window checks.
 * Version: 1.0.42
 * Author:      Andrey Berestov
 * Author URI:  https://profiles.wordpress.org/andreyberestov
 * Donate link: https://www.myetherwallet.com/#send/0x37385DA1388F2921583d4750FB44Def7D76cAb23
 * Text Domain: berestov-anti-spam-for-contact-form-7
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.0
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BASCF7_VERSION' ) ) {
	$bascf7_plugin_version = '1.0.42';

	if ( function_exists( 'get_file_data' ) ) {
		$bascf7_plugin_header = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
		if ( ! empty( $bascf7_plugin_header['Version'] ) ) {
			$bascf7_plugin_version = (string) $bascf7_plugin_header['Version'];
		}
	}

	define( 'BASCF7_VERSION', $bascf7_plugin_version );
}

if ( ! defined( 'BASCF7_FILE' ) ) {
	define( 'BASCF7_FILE', __FILE__ );
}

if ( ! defined( 'BASCF7_DIR' ) ) {
	define( 'BASCF7_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'BASCF7_URL' ) ) {
	define( 'BASCF7_URL', plugin_dir_url( __FILE__ ) );
}


if ( ! defined( 'BASCF7_BASENAME' ) ) {
	define( 'BASCF7_BASENAME', plugin_basename( __FILE__ ) );
}

require_once BASCF7_DIR . 'includes/class-bascf7-core.php';
require_once BASCF7_DIR . 'includes/class-bascf7-plugin.php';
require_once BASCF7_DIR . 'includes/class-bascf7-admin.php';
require_once BASCF7_DIR . 'includes/class-bascf7-stats.php';
require_once BASCF7_DIR . 'includes/class-bascf7-antispam.php';
require_once BASCF7_DIR . 'includes/class-bascf7-comments.php';

BASCF7_Plugin::instance();

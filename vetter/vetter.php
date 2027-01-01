<?php
/**
 * Plugin Name:       Vetter
 * Plugin URI:        https://vetter.sh/setup/wordpress/
 * Description:       Blocks known attackers from your logins, comments, forms, and checkout with the free Vetter IP blocklist, updated every hour.
 * Version:           1.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Vetter
 * Author URI:        https://vetter.sh
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vetter
 *
 * @package Vetter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VETTER_VERSION', '1.3.0' );
define( 'VETTER_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-vetter-list.php';
require_once __DIR__ . '/includes/class-vetter-plugin.php';

if ( is_admin() || wp_doing_cron() ) { // Cron: the weekly Site Health check.
	require_once __DIR__ . '/includes/class-vetter-admin.php';
	Vetter_Admin::init();
}

Vetter_Plugin::init();

register_activation_hook( __FILE__, array( 'Vetter_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Vetter_Plugin', 'deactivate' ) );

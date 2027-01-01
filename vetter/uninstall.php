<?php
/**
 * Remove settings, status, the stored list and the scheduled job (on every site of a multisite network).
 *
 * @package Vetter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up the current site.
 */
function vetter_uninstall_site() {
	wp_clear_scheduled_hook( 'vetter_refresh' );
	foreach ( array( 'vetter_settings', 'vetter_status', 'vetter_refused', 'vetter_stats', 'vetter_file', 'vetter_welcome' ) as $vetter_option ) {
		delete_option( $vetter_option );
	}

	$vetter_upload = wp_upload_dir( null, false );
	$vetter_dir    = trailingslashit( $vetter_upload['basedir'] ) . 'vetter';
	if ( ! is_dir( $vetter_dir ) ) {
		return;
	}
	$vetter_files = array_merge(
		array( $vetter_dir . '/index.php', $vetter_dir . '/.htaccess', $vetter_dir . '/refused.count', $vetter_dir . '/refused.log', $vetter_dir . '/fold.lock' ),
		(array) glob( $vetter_dir . '/list*.bin' ),
		(array) glob( $vetter_dir . '/refused-*.log' ),
		(array) glob( $vetter_dir . '/*.tmp' ),
		(array) glob( $vetter_dir . '/*.fold' )
	);
	foreach ( $vetter_files as $vetter_file ) {
		if ( is_string( $vetter_file ) && is_file( $vetter_file ) ) {
			wp_delete_file( $vetter_file );
		}
	}
	rmdir( $vetter_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own folder, now empty.
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $vetter_site ) {
		switch_to_blog( $vetter_site );
		vetter_uninstall_site();
		restore_current_blog();
	}
} else {
	vetter_uninstall_site();
}

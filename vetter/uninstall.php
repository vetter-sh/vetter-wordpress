<?php
/**
 * Remove settings, status, the stored list and the scheduled job.
 *
 * @package Vetter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'vetter_refresh' );
delete_option( 'vetter_settings' );
delete_option( 'vetter_status' );
delete_option( 'vetter_refused' );

$vetter_upload = wp_upload_dir( null, false );
$vetter_dir    = trailingslashit( $vetter_upload['basedir'] ) . 'vetter';
foreach ( array( 'list.bin', 'index.php' ) as $vetter_file ) {
	if ( file_exists( $vetter_dir . '/' . $vetter_file ) ) {
		wp_delete_file( $vetter_dir . '/' . $vetter_file );
	}
}
foreach ( (array) glob( $vetter_dir . '/*.tmp' ) as $vetter_tmp ) {
	wp_delete_file( $vetter_tmp );
}
if ( is_dir( $vetter_dir ) ) {
	rmdir( $vetter_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own empty folder.
}

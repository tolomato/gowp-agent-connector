<?php
/**
 * GoWP Agent Connector uninstall handler.
 *
 * Cleans up all plugin data when the plugin is deleted via the WordPress admin.
 *
 * @package GoWP_Agent_Connector
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete plugin options.
delete_option( 'gowp_agent_connector_db_version' );

// Clear scheduled cron events.
wp_clear_scheduled_hook( 'gowp_agent_connector_cleanup_backups' );

// Delete backup transients.
global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup during uninstall.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		'_transient_gowp_backup_%',
		'_transient_timeout_gowp_backup_%'
	)
);

// Remove backup files and directory.
$upload_dir = wp_upload_dir();
$backup_dir = $upload_dir['basedir'] . '/gowp-agent-backups';

if ( is_dir( $backup_dir ) ) {
	global $wp_filesystem;
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();

	$wp_filesystem->delete( $backup_dir, true );
}

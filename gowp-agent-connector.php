<?php
/**
 * Plugin Name:       GoWP Agent Connector
 * Plugin URI:        https://gowp.com/agent
 * Description:       Connects your WordPress site to the GoWP Agent for automated backups, restores, and security scanning.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            GoWP
 * Author URI:        https://gowp.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gowp-agent-connector
 * Domain Path:       /languages
 *
 * @package GoWP_Agent_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GOWP_AGENT_CONNECTOR_VERSION', '1.0.0' );
define( 'GOWP_AGENT_CONNECTOR_FILE', __FILE__ );
define( 'GOWP_AGENT_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );

require_once GOWP_AGENT_CONNECTOR_DIR . 'includes/class-gowp-agent-backup.php';
require_once GOWP_AGENT_CONNECTOR_DIR . 'includes/class-gowp-agent-restore.php';

/**
 * Plugin activation handler.
 *
 * Creates the backup storage directory with security protections.
 *
 * @return void
 */
function gowp_agent_connector_activate() {
	$upload_dir  = wp_upload_dir();
	$backup_dir  = $upload_dir['basedir'] . '/gowp-agent-backups';

	global $wp_filesystem;
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();

	if ( ! $wp_filesystem->is_dir( $backup_dir ) ) {
		$wp_filesystem->mkdir( $backup_dir, FS_CHMOD_DIR );
	}

	// Prevent direct access to backup files.
	$htaccess_content = "Order deny,allow\nDeny from all";
	if ( ! $wp_filesystem->exists( $backup_dir . '/.htaccess' ) ) {
		$wp_filesystem->put_contents( $backup_dir . '/.htaccess', $htaccess_content, FS_CHMOD_FILE );
	}

	$index_content = '<?php' . "\n" . '// Silence is golden.';
	if ( ! $wp_filesystem->exists( $backup_dir . '/index.php' ) ) {
		$wp_filesystem->put_contents( $backup_dir . '/index.php', $index_content, FS_CHMOD_FILE );
	}

	update_option( 'gowp_agent_connector_db_version', GOWP_AGENT_CONNECTOR_VERSION );
}
register_activation_hook( __FILE__, 'gowp_agent_connector_activate' );

/**
 * Plugin deactivation handler.
 *
 * Clears scheduled events but preserves data.
 *
 * @return void
 */
function gowp_agent_connector_deactivate() {
	wp_clear_scheduled_hook( 'gowp_agent_connector_cleanup_backups' );
}
register_deactivation_hook( __FILE__, 'gowp_agent_connector_deactivate' );

/**
 * Load the plugin text domain for translations.
 *
 * @return void
 */
function gowp_agent_connector_load_textdomain() {
	load_plugin_textdomain(
		'gowp-agent-connector',
		false,
		dirname( plugin_basename( __FILE__ ) ) . '/languages'
	);
}
add_action( 'init', 'gowp_agent_connector_load_textdomain' );

/**
 * Schedule daily backup cleanup if not already scheduled.
 *
 * @return void
 */
function gowp_agent_connector_schedule_cleanup() {
	if ( ! wp_next_scheduled( 'gowp_agent_connector_cleanup_backups' ) ) {
		wp_schedule_event( time(), 'daily', 'gowp_agent_connector_cleanup_backups' );
	}
}
add_action( 'init', 'gowp_agent_connector_schedule_cleanup' );

/**
 * Run the scheduled backup cleanup.
 *
 * @return void
 */
function gowp_agent_connector_run_cleanup() {
	$backup = new GoWP_Agent_Backup();
	$backup->cleanup();
}
add_action( 'gowp_agent_connector_cleanup_backups', 'gowp_agent_connector_run_cleanup' );

/**
 * Check if the current request has admin permissions.
 *
 * @param WP_REST_Request $request The REST request object.
 * @return bool True if user can manage options.
 */
function gowp_agent_connector_check_permission( $request ) {
	return current_user_can( 'manage_options' );
}

/**
 * Register REST API routes under the gowp-agent/v1 namespace.
 *
 * @return void
 */
function gowp_agent_connector_register_routes() {
	$namespace = 'gowp-agent/v1';

	// POST /backup — trigger a new backup.
	register_rest_route(
		$namespace,
		'/backup',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'gowp_agent_connector_create_backup',
			'permission_callback' => 'gowp_agent_connector_check_permission',
			'args'                => array(
				'type' => array(
					'required'          => false,
					'default'           => 'full',
					'validate_callback' => function ( $param ) {
						return in_array( $param, array( 'full', 'database', 'files' ), true );
					},
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	// GET /backup/{id} — check backup status.
	register_rest_route(
		$namespace,
		'/backup/(?P<id>[a-f0-9-]+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'gowp_agent_connector_get_backup_status',
			'permission_callback' => 'gowp_agent_connector_check_permission',
			'args'                => array(
				'id' => array(
					'required'          => true,
					'validate_callback' => function ( $param ) {
						return (bool) preg_match( '/^[a-f0-9-]+$/', $param );
					},
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	// GET /backup/{id}/download — download completed backup ZIP.
	register_rest_route(
		$namespace,
		'/backup/(?P<id>[a-f0-9-]+)/download',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'gowp_agent_connector_download_backup',
			'permission_callback' => 'gowp_agent_connector_check_permission',
			'args'                => array(
				'id' => array(
					'required'          => true,
					'validate_callback' => function ( $param ) {
						return (bool) preg_match( '/^[a-f0-9-]+$/', $param );
					},
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	// POST /restore — restore site from uploaded ZIP.
	register_rest_route(
		$namespace,
		'/restore',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'gowp_agent_connector_restore_backup',
			'permission_callback' => 'gowp_agent_connector_check_permission',
		)
	);
}
add_action( 'rest_api_init', 'gowp_agent_connector_register_routes' );

/**
 * REST callback: Create a new backup.
 *
 * @param WP_REST_Request $request The REST request object.
 * @return WP_REST_Response|WP_Error Response with backup_id or error.
 */
function gowp_agent_connector_create_backup( $request ) {
	$type   = $request->get_param( 'type' );
	$backup = new GoWP_Agent_Backup();

	$result = $backup->create_backup( $type );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return new WP_REST_Response(
		array( 'backup_id' => $result ),
		200
	);
}

/**
 * REST callback: Get backup status.
 *
 * @param WP_REST_Request $request The REST request object.
 * @return WP_REST_Response|WP_Error Response with status or error.
 */
function gowp_agent_connector_get_backup_status( $request ) {
	$id     = $request->get_param( 'id' );
	$backup = new GoWP_Agent_Backup();
	$status = $backup->get_status( $id );

	if ( is_wp_error( $status ) ) {
		return $status;
	}

	return new WP_REST_Response( $status, 200 );
}

/**
 * REST callback: Download a completed backup ZIP.
 *
 * @param WP_REST_Request $request The REST request object.
 * @return WP_REST_Response|WP_Error Binary response or error.
 */
function gowp_agent_connector_download_backup( $request ) {
	$id     = $request->get_param( 'id' );
	$backup = new GoWP_Agent_Backup();
	$path   = $backup->get_download_path( $id );

	if ( is_wp_error( $path ) ) {
		return $path;
	}

	if ( ! file_exists( $path ) ) {
		return new WP_Error(
			'gowp_backup_file_missing',
			__( 'Backup file not found on disk.', 'gowp-agent-connector' ),
			array( 'status' => 404 )
		);
	}

	$size = filesize( $path );

	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="backup-' . sanitize_file_name( $id ) . '.zip"' );
	header( 'Content-Length: ' . $size );

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming binary ZIP to client.
	readfile( $path );
	exit;
}

/**
 * REST callback: Restore site from uploaded ZIP.
 *
 * @param WP_REST_Request $request The REST request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function gowp_agent_connector_restore_backup( $request ) {
	$content_type = $request->get_content_type();
	$body         = $request->get_body();

	if ( empty( $body ) ) {
		return new WP_Error(
			'gowp_restore_no_data',
			__( 'No backup data received.', 'gowp-agent-connector' ),
			array( 'status' => 400 )
		);
	}

	// Save the uploaded ZIP to a temp file.
	$tmp_file = wp_tempnam( 'gowp-restore-' );

	global $wp_filesystem;
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();

	$wp_filesystem->put_contents( $tmp_file, $body, FS_CHMOD_FILE );

	$restore = new GoWP_Agent_Restore();
	$result  = $restore->restore( $tmp_file );

	// Clean up temp file.
	$wp_filesystem->delete( $tmp_file );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return new WP_REST_Response(
		array( 'status' => 'ok' ),
		200
	);
}

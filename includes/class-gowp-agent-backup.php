<?php
/**
 * GoWP Agent Backup Manager.
 *
 * Handles creating full, database-only, or files-only backups
 * and stores them as ZIP archives in the uploads directory.
 *
 * @package GoWP_Agent_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GoWP_Agent_Backup
 *
 * Creates, tracks, and cleans up site backups.
 */
class GoWP_Agent_Backup {

	/**
	 * Transient prefix for backup status tracking.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'gowp_backup_';

	/**
	 * Maximum age in seconds before temp backup files are cleaned up (24 hours).
	 *
	 * @var int
	 */
	const CLEANUP_AGE = 86400;

	/**
	 * Get the base directory for storing backups.
	 *
	 * @return string Absolute path to the backup storage directory.
	 */
	private function get_backup_dir() {
		$upload_dir = wp_upload_dir();
		return $upload_dir['basedir'] . '/gowp-agent-backups';
	}

	/**
	 * Create a new backup.
	 *
	 * @param string $type Backup type: 'full', 'database', or 'files'.
	 * @return string|WP_Error Backup ID on success, WP_Error on failure.
	 */
	public function create_backup( $type = 'full' ) {
		$backup_id  = wp_generate_uuid4();
		$backup_dir = $this->get_backup_dir() . '/' . $backup_id;
		$zip_path   = $this->get_backup_dir() . '/' . $backup_id . '.zip';

		// Set initial status.
		$this->set_status(
			$backup_id,
			array(
				'status'     => 'in_progress',
				'file_path'  => null,
				'size_bytes' => null,
				'error'      => null,
				'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			)
		);

		// Initialize WP_Filesystem.
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();

		// Create temp working directory.
		if ( ! $wp_filesystem->mkdir( $backup_dir, FS_CHMOD_DIR ) ) {
			$this->set_status(
				$backup_id,
				array(
					'status' => 'failed',
					'error'  => __( 'Could not create backup directory.', 'gowp-agent-connector' ),
				)
			);
			return new WP_Error(
				'gowp_backup_dir_failed',
				__( 'Could not create backup directory.', 'gowp-agent-connector' )
			);
		}

		// Export database if requested.
		if ( 'full' === $type || 'database' === $type ) {
			$db_result = $this->export_database( $backup_dir . '/database.sql' );
			if ( is_wp_error( $db_result ) ) {
				$this->set_status(
					$backup_id,
					array(
						'status' => 'failed',
						'error'  => $db_result->get_error_message(),
					)
				);
				$wp_filesystem->delete( $backup_dir, true );
				return $db_result;
			}
		}

		// Archive files if requested.
		if ( 'full' === $type || 'files' === $type ) {
			$files_result = $this->archive_wp_content( $backup_dir );
			if ( is_wp_error( $files_result ) ) {
				$this->set_status(
					$backup_id,
					array(
						'status' => 'failed',
						'error'  => $files_result->get_error_message(),
					)
				);
				$wp_filesystem->delete( $backup_dir, true );
				return $files_result;
			}
		}

		// Create the final ZIP archive.
		$zip_result = $this->create_zip( $backup_dir, $zip_path );
		if ( is_wp_error( $zip_result ) ) {
			$this->set_status(
				$backup_id,
				array(
					'status' => 'failed',
					'error'  => $zip_result->get_error_message(),
				)
			);
			$wp_filesystem->delete( $backup_dir, true );
			return $zip_result;
		}

		// Clean up the working directory, keep the ZIP.
		$wp_filesystem->delete( $backup_dir, true );

		$size_bytes = filesize( $zip_path );

		$this->set_status(
			$backup_id,
			array(
				'status'     => 'completed',
				'file_path'  => $zip_path,
				'size_bytes' => $size_bytes,
				'error'      => null,
			)
		);

		return $backup_id;
	}

	/**
	 * Get the status of a backup.
	 *
	 * @param string $id Backup UUID.
	 * @return array|WP_Error Status array or error if not found.
	 */
	public function get_status( $id ) {
		$status = get_transient( self::TRANSIENT_PREFIX . $id );

		if ( false === $status ) {
			return new WP_Error(
				'gowp_backup_not_found',
				__( 'Backup not found.', 'gowp-agent-connector' ),
				array( 'status' => 404 )
			);
		}

		return $status;
	}

	/**
	 * Get the file path for downloading a completed backup.
	 *
	 * @param string $id Backup UUID.
	 * @return string|WP_Error File path or error.
	 */
	public function get_download_path( $id ) {
		$status = $this->get_status( $id );

		if ( is_wp_error( $status ) ) {
			return $status;
		}

		if ( 'completed' !== $status['status'] ) {
			return new WP_Error(
				'gowp_backup_not_complete',
				__( 'Backup is not yet completed.', 'gowp-agent-connector' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $status['file_path'] ) ) {
			return new WP_Error(
				'gowp_backup_no_file',
				__( 'Backup file path not available.', 'gowp-agent-connector' ),
				array( 'status' => 500 )
			);
		}

		return $status['file_path'];
	}

	/**
	 * Clean up backup files older than CLEANUP_AGE.
	 *
	 * @return int Number of backups cleaned up.
	 */
	public function cleanup() {
		$backup_dir = $this->get_backup_dir();
		$cleaned    = 0;

		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();

		if ( ! $wp_filesystem->is_dir( $backup_dir ) ) {
			return 0;
		}

		$files = glob( $backup_dir . '/*.zip' );
		if ( ! is_array( $files ) ) {
			return 0;
		}

		$now = time();

		foreach ( $files as $file ) {
			$age = $now - filemtime( $file );
			if ( $age > self::CLEANUP_AGE ) {
				$wp_filesystem->delete( $file );
				++$cleaned;
			}
		}

		// Also clean up any leftover working directories.
		$dirs = glob( $backup_dir . '/*', GLOB_ONLYDIR );
		if ( is_array( $dirs ) ) {
			foreach ( $dirs as $dir ) {
				$age = $now - filemtime( $dir );
				if ( $age > self::CLEANUP_AGE ) {
					$wp_filesystem->delete( $dir, true );
					++$cleaned;
				}
			}
		}

		return $cleaned;
	}

	/**
	 * Set or update the status transient for a backup.
	 *
	 * @param string $id     Backup UUID.
	 * @param array  $fields Fields to set or update.
	 * @return void
	 */
	private function set_status( $id, $fields ) {
		$existing = get_transient( self::TRANSIENT_PREFIX . $id );
		if ( false === $existing ) {
			$existing = array();
		}

		$status = array_merge( $existing, $fields );

		// Store for 48 hours (enough time for the agent to poll and download).
		set_transient( self::TRANSIENT_PREFIX . $id, $status, 2 * self::CLEANUP_AGE );
	}

	/**
	 * Export the WordPress database to a SQL file.
	 *
	 * Uses $wpdb to export all tables with the site prefix.
	 * No shell commands (exec/mysqldump) are used for WordPress.org compliance.
	 *
	 * @param string $output_path Absolute path for the SQL dump file.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function export_database( $output_path ) {
		global $wpdb, $wp_filesystem;

		$tables = $wpdb->get_results( 'SHOW TABLES', ARRAY_N );
		if ( empty( $tables ) ) {
			return new WP_Error(
				'gowp_backup_no_tables',
				__( 'No database tables found.', 'gowp-agent-connector' )
			);
		}

		$sql = "-- GoWP Agent Connector Database Backup\n";
		$sql .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$sql .= '-- WordPress DB prefix: ' . $wpdb->prefix . "\n\n";
		$sql .= "SET NAMES utf8mb4;\n";
		$sql .= "SET foreign_key_checks = 0;\n\n";

		foreach ( $tables as $table_row ) {
			$table_name = $table_row[0];

			// Only back up tables with the site prefix.
			if ( 0 !== strpos( $table_name, $wpdb->prefix ) ) {
				continue;
			}

			// Get CREATE TABLE statement.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exporting schema for backup.
			$create_result = $wpdb->get_row(
				$wpdb->prepare( 'SHOW CREATE TABLE `%1s`', $table_name ),
				ARRAY_N
			);

			if ( ! $create_result ) {
				continue;
			}

			$sql .= "DROP TABLE IF EXISTS `" . esc_sql( $table_name ) . "`;\n";
			$sql .= $create_result[1] . ";\n\n";

			// Export rows in batches.
			$offset     = 0;
			$batch_size = 500;

			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exporting data for backup.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM `%1s` LIMIT %d OFFSET %d",
						$table_name,
						$batch_size,
						$offset
					),
					ARRAY_A
				);

				if ( ! empty( $rows ) ) {
					foreach ( $rows as $row ) {
						$values = array();
						foreach ( $row as $value ) {
							if ( null === $value ) {
								$values[] = 'NULL';
							} else {
								$values[] = "'" . esc_sql( $value ) . "'";
							}
						}
						$columns = array_map( 'esc_sql', array_keys( $row ) );
						$sql    .= 'INSERT INTO `' . esc_sql( $table_name ) . '` (`' . implode( '`, `', $columns ) . '`) VALUES (' . implode( ', ', $values ) . ");\n";
					}
				}

				$offset += $batch_size;
			} while ( count( $rows ) === $batch_size );

			$sql .= "\n";
		}

		$sql .= "SET foreign_key_checks = 1;\n";

		$write_result = $wp_filesystem->put_contents( $output_path, $sql, FS_CHMOD_FILE );

		if ( ! $write_result ) {
			return new WP_Error(
				'gowp_backup_write_failed',
				__( 'Failed to write database dump file.', 'gowp-agent-connector' )
			);
		}

		return true;
	}

	/**
	 * Archive wp-content directories into the backup working directory.
	 *
	 * Creates a manifest file listing what was included.
	 *
	 * @param string $backup_dir Path to the backup working directory.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function archive_wp_content( $backup_dir ) {
		global $wp_filesystem;

		$wp_content_dir = WP_CONTENT_DIR;
		$dirs_to_backup = array( 'plugins', 'themes', 'uploads' );
		$manifest       = array();

		foreach ( $dirs_to_backup as $dir_name ) {
			$source = $wp_content_dir . '/' . $dir_name;

			if ( ! $wp_filesystem->is_dir( $source ) ) {
				continue;
			}

			$dest = $backup_dir . '/wp-content/' . $dir_name;
			$wp_filesystem->mkdir( $backup_dir . '/wp-content', FS_CHMOD_DIR );

			$copy_result = copy_dir( $source, $dest );
			if ( is_wp_error( $copy_result ) ) {
				return $copy_result;
			}

			$manifest[] = $dir_name;
		}

		// Write manifest.
		$wp_filesystem->put_contents(
			$backup_dir . '/manifest.json',
			wp_json_encode(
				array(
					'version'    => GOWP_AGENT_CONNECTOR_VERSION,
					'type'       => 'files',
					'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'contents'   => $manifest,
					'wp_version' => get_bloginfo( 'version' ),
				)
			),
			FS_CHMOD_FILE
		);

		return true;
	}

	/**
	 * Create a ZIP archive from the backup working directory.
	 *
	 * @param string $source_dir Path to the backup working directory.
	 * @param string $zip_path   Path for the output ZIP file.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function create_zip( $source_dir, $zip_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'gowp_backup_no_zip',
				__( 'ZipArchive extension is not available on this server.', 'gowp-agent-connector' )
			);
		}

		$zip = new ZipArchive();
		$res = $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		if ( true !== $res ) {
			return new WP_Error(
				'gowp_backup_zip_failed',
				/* translators: %d: ZipArchive error code */
				sprintf( __( 'Could not create ZIP archive (error code: %d).', 'gowp-agent-connector' ), $res )
			);
		}

		$this->add_directory_to_zip( $zip, $source_dir, '' );
		$zip->close();

		return true;
	}

	/**
	 * Recursively add a directory's contents to a ZipArchive.
	 *
	 * @param ZipArchive $zip        The ZipArchive instance.
	 * @param string     $dir        Absolute path to the directory.
	 * @param string     $zip_prefix Prefix path inside the ZIP.
	 * @return void
	 */
	private function add_directory_to_zip( $zip, $dir, $zip_prefix ) {
		$handle = opendir( $dir );
		if ( ! $handle ) {
			return;
		}

		while ( false !== ( $entry = readdir( $handle ) ) ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			// Skip our own backup storage directory.
			if ( 'gowp-agent-backups' === $entry ) {
				continue;
			}

			// Skip cache directories.
			if ( 'cache' === $entry ) {
				continue;
			}

			$full_path = $dir . '/' . $entry;
			$zip_entry = ( '' !== $zip_prefix ) ? $zip_prefix . '/' . $entry : $entry;

			if ( is_dir( $full_path ) ) {
				$zip->addEmptyDir( $zip_entry );
				$this->add_directory_to_zip( $zip, $full_path, $zip_entry );
			} else {
				$zip->addFile( $full_path, $zip_entry );
			}
		}

		closedir( $handle );
	}
}

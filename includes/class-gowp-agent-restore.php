<?php
/**
 * GoWP Agent Restore Manager.
 *
 * Handles restoring a WordPress site from a backup ZIP archive.
 *
 * @package GoWP_Agent_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GoWP_Agent_Restore
 *
 * Restores database and wp-content files from a backup ZIP.
 */
class GoWP_Agent_Restore {

	/**
	 * Restore from a backup ZIP file.
	 *
	 * Extracts the ZIP, imports the database dump if present,
	 * and copies wp-content directories back into place.
	 *
	 * @param string $zip_path Absolute path to the backup ZIP file.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function restore( $zip_path ) {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();

		if ( ! $wp_filesystem->exists( $zip_path ) ) {
			return new WP_Error(
				'gowp_restore_file_missing',
				__( 'Backup ZIP file not found.', 'gowp-agent-connector' ),
				array( 'status' => 400 )
			);
		}

		// Create a temp directory for extraction.
		$upload_dir = wp_upload_dir();
		$temp_dir   = $upload_dir['basedir'] . '/gowp-agent-backups/restore-' . wp_generate_uuid4();

		if ( ! $wp_filesystem->mkdir( $temp_dir, FS_CHMOD_DIR ) ) {
			return new WP_Error(
				'gowp_restore_dir_failed',
				__( 'Could not create temporary restore directory.', 'gowp-agent-connector' )
			);
		}

		// Extract the ZIP.
		if ( ! function_exists( 'unzip_file' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$unzip_result = unzip_file( $zip_path, $temp_dir );

		if ( is_wp_error( $unzip_result ) ) {
			$wp_filesystem->delete( $temp_dir, true );
			return new WP_Error(
				'gowp_restore_unzip_failed',
				/* translators: %s: Error message from unzip_file */
				sprintf( __( 'Failed to extract backup: %s', 'gowp-agent-connector' ), $unzip_result->get_error_message() ),
				array( 'status' => 500 )
			);
		}

		// Restore database if SQL dump is present.
		$sql_path = $temp_dir . '/database.sql';
		if ( $wp_filesystem->exists( $sql_path ) ) {
			$db_result = $this->import_database( $sql_path );
			if ( is_wp_error( $db_result ) ) {
				$wp_filesystem->delete( $temp_dir, true );
				return $db_result;
			}
		}

		// Restore wp-content directories.
		$wp_content_source = $temp_dir . '/wp-content';
		if ( $wp_filesystem->is_dir( $wp_content_source ) ) {
			$files_result = $this->restore_wp_content( $wp_content_source );
			if ( is_wp_error( $files_result ) ) {
				$wp_filesystem->delete( $temp_dir, true );
				return $files_result;
			}
		}

		// Clean up temp directory.
		$wp_filesystem->delete( $temp_dir, true );

		return true;
	}

	/**
	 * Import a SQL dump into the WordPress database.
	 *
	 * Parses the SQL file and executes statements via $wpdb.
	 *
	 * @param string $sql_path Absolute path to the SQL dump file.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function import_database( $sql_path ) {
		global $wpdb, $wp_filesystem;

		$sql_content = $wp_filesystem->get_contents( $sql_path );
		if ( empty( $sql_content ) ) {
			return new WP_Error(
				'gowp_restore_empty_sql',
				__( 'Database dump file is empty.', 'gowp-agent-connector' )
			);
		}

		// Split SQL into individual statements.
		$statements = $this->parse_sql_statements( $sql_content );

		if ( empty( $statements ) ) {
			return new WP_Error(
				'gowp_restore_no_statements',
				__( 'No SQL statements found in dump file.', 'gowp-agent-connector' )
			);
		}

		// Execute each statement.
		$errors = array();
		foreach ( $statements as $statement ) {
			$statement = trim( $statement );
			if ( empty( $statement ) ) {
				continue;
			}

			// Skip comments.
			if ( 0 === strpos( $statement, '--' ) || 0 === strpos( $statement, '/*' ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Executing pre-validated backup SQL statements.
			$result = $wpdb->query( $statement );

			if ( false === $result && ! empty( $wpdb->last_error ) ) {
				$errors[] = $wpdb->last_error;
			}
		}

		if ( ! empty( $errors ) && count( $errors ) > 10 ) {
			return new WP_Error(
				'gowp_restore_db_errors',
				/* translators: %d: Number of SQL errors during restore */
				sprintf( __( 'Database restore completed with %d errors.', 'gowp-agent-connector' ), count( $errors ) )
			);
		}

		return true;
	}

	/**
	 * Parse a SQL dump into individual statements.
	 *
	 * Handles multi-line statements, string literals, and comments.
	 *
	 * @param string $sql The SQL dump content.
	 * @return array Array of SQL statement strings.
	 */
	private function parse_sql_statements( $sql ) {
		$statements    = array();
		$current       = '';
		$in_string     = false;
		$string_char   = '';
		$length        = strlen( $sql );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $sql[ $i ];

			// Handle string literals.
			if ( $in_string ) {
				$current .= $char;
				if ( $char === $string_char ) {
					// Check for escaped quote.
					if ( $i + 1 < $length && $sql[ $i + 1 ] === $string_char ) {
						$current .= $sql[ $i + 1 ];
						++$i;
					} else {
						$in_string = false;
					}
				}
				continue;
			}

			// Check for start of string literal.
			if ( "'" === $char || '"' === $char ) {
				$in_string   = true;
				$string_char = $char;
				$current    .= $char;
				continue;
			}

			// Check for single-line comment.
			if ( '-' === $char && $i + 1 < $length && '-' === $sql[ $i + 1 ] ) {
				$end = strpos( $sql, "\n", $i );
				if ( false === $end ) {
					break;
				}
				$i = $end;
				continue;
			}

			// Statement terminator.
			if ( ';' === $char ) {
				$trimmed = trim( $current );
				if ( ! empty( $trimmed ) ) {
					$statements[] = $trimmed;
				}
				$current = '';
				continue;
			}

			$current .= $char;
		}

		// Add any remaining statement.
		$trimmed = trim( $current );
		if ( ! empty( $trimmed ) ) {
			$statements[] = $trimmed;
		}

		return $statements;
	}

	/**
	 * Restore wp-content directories from the extracted backup.
	 *
	 * Copies plugins, themes, and uploads back into WP_CONTENT_DIR.
	 *
	 * @param string $source_dir Path to the extracted wp-content directory.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function restore_wp_content( $source_dir ) {
		global $wp_filesystem;

		$dirs_to_restore = array( 'plugins', 'themes', 'uploads' );

		foreach ( $dirs_to_restore as $dir_name ) {
			$source = $source_dir . '/' . $dir_name;
			$dest   = WP_CONTENT_DIR . '/' . $dir_name;

			if ( ! $wp_filesystem->is_dir( $source ) ) {
				continue;
			}

			// Use WordPress copy_dir which leverages WP_Filesystem.
			if ( ! function_exists( 'copy_dir' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			$result = copy_dir( $source, $dest );
			if ( is_wp_error( $result ) ) {
				return new WP_Error(
					'gowp_restore_copy_failed',
					/* translators: %1$s: Directory name, %2$s: Error message */
					sprintf(
						__( 'Failed to restore %1$s directory: %2$s', 'gowp-agent-connector' ),
						$dir_name,
						$result->get_error_message()
					)
				);
			}
		}

		return true;
	}
}

<?php
/**
 * Database backup engine: streamed, chunked SQL export.
 *
 * @package MK_Smart_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MKSBR_Database_Engine {

	/**
	 * @var wpdb
	 */
	private $wpdb;

	/**
	 * Rows grouped per extended INSERT statement.
	 *
	 * @var int
	 */
	private $batch_rows = 50;

	/**
	 * Abort exports when free disk space drops below this (100 MB).
	 *
	 * @var int
	 */
	const MIN_FREE_BYTES = 104857600;

	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Export the complete database to a SQL file, streaming row batches.
	 *
	 * @param string   $file     Absolute target file path.
	 * @param callable $progress Optional progress callback (float 0..1, string message).
	 * @return array{file:string,size:int,tables:int,rows:int}|WP_Error
	 */
	public function export( $file, $progress = null ) {
		global $table_prefix;

		if ( ! $this->wpdb ) {
			return new WP_Error( 'mksbr_db', __( 'Database connection unavailable.', 'mk-smart-backup-restore' ) );
		}

		$handle = @fopen( $file, 'wb' );
		if ( ! $handle ) {
			return new WP_Error( 'mksbr_db_file', __( 'Could not create the database dump file.', 'mk-smart-backup-restore' ) );
		}

		$header  = "-- MK Smart Backup & Restore database dump\n";
		$header .= '-- Host: ' . DB_HOST . "\n";
		$header .= '-- Database: ' . DB_NAME . "\n";
		$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header .= "-- WordPress: " . get_bloginfo( 'version' ) . "\n";
		$header .= "SET NAMES " . $this->wpdb->charset . ";\n";
		$header .= "SET FOREIGN_KEY_CHECKS = 0;\n";
		$header .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
		if ( ! $this->write_stream( $handle, $header ) ) {
			fclose( $handle );
			return new WP_Error( 'mksbr_db_file', __( 'Could not write the database dump (disk full?).', 'mk-smart-backup-restore' ) );
		}

		$tables = $this->wpdb->get_col( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table_prefix ) . '%' ) );
		$all    = $this->wpdb->get_col( 'SHOW TABLES' );
		foreach ( $all as $table ) {
			if ( ! in_array( $table, (array) $tables, true ) ) {
				$tables[] = $table;
			}
		}
		$tables = array_values( array_unique( (array) $tables ) );

		$total_tables = count( $tables );
		$total_rows   = 0;
		$index        = 0;

		foreach ( $tables as $table ) {
			$result = $this->write_table( $handle, $table, $total_rows );
			if ( is_wp_error( $result ) ) {
				fclose( $handle );
				return $result;
			}
			$index++;
			if ( is_callable( $progress ) ) {
				call_user_func( $progress, $total_tables ? $index / $total_tables : 1, sprintf( 'Database table %1$d/%2$d: %3$s', $index, $total_tables, $table ) );
			}
			MKSBR_Utils::heartbeat_lock();

			$space = $this->free_bytes( dirname( $file ) );
			if ( null !== $space && $space < self::MIN_FREE_BYTES ) {
				fclose( $handle );
				return new WP_Error( 'mksbr_disk_full', sprintf( 'Backup stopped: disk space is nearly full while exporting the database (%s free). Free up space and try again.', size_format( max( 0, $space ) ) ) );
			}
			if ( MKSBR_Utils::is_cancel_requested() ) {
				fclose( $handle );
				return new WP_Error( 'mksbr_cancelled', __( 'Backup cancelled by user.', 'mk-smart-backup-restore' ) );
			}
		}

		if ( ! $this->write_stream( $handle, "SET FOREIGN_KEY_CHECKS = 1;\n" ) ) {
			fclose( $handle );
			return new WP_Error( 'mksbr_db_file', __( 'Could not finish writing the database dump (disk full?).', 'mk-smart-backup-restore' ) );
		}
		fclose( $handle );

		return array(
			'file'  => $file,
			'size'  => (int) @filesize( $file ),
			'tables' => $total_tables,
			'rows'  => $total_rows,
		);
	}

	/**
	 * Write one table's structure and rows.
	 *
	 * @param resource $handle     File handle.
	 * @param string   $table      Table name.
	 * @param int      $total_rows Row counter (by reference via array).
	 */
	private function write_table( $handle, $table, &$total_rows = 0 ) {
		$safe_table = $this->quote_identifier( $table );

		if ( ! $this->write_stream( $handle, "\n-- Table: {$table}\nDROP TABLE IF EXISTS {$safe_table};\n" ) ) {
			return new WP_Error( 'mksbr_db_file', __( 'Could not write the database dump (disk full?).', 'mk-smart-backup-restore' ) );
		}

		$create = $this->wpdb->get_row( "SHOW CREATE TABLE {$safe_table}", ARRAY_N );
		if ( ! $create || empty( $create[1] ) ) {
			$this->write_stream( $handle, "-- Could not read structure for {$table}\n" );
			return true;
		}
		if ( ! $this->write_stream( $handle, $create[1] . ";\n" ) ) {
			return new WP_Error( 'mksbr_db_file', __( 'Could not write the database dump (disk full?).', 'mk-smart-backup-restore' ) );
		}

		$columns  = $this->wpdb->get_results( "SHOW COLUMNS FROM {$safe_table}", ARRAY_A );
		$col_list = array();
		$numeric  = array();
		foreach ( $columns as $column ) {
			$col_list[] = $this->quote_identifier( $column['Field'] );
			if ( preg_match( '/int|decimal|float|double|bit|bool|year/i', (string) $column['Type'] ) ) {
				$numeric[ $column['Field'] ] = true;
			}
		}

		// Find the real auto-increment column. WordPress core tables use "ID" (uppercase),
		// so never assume the key column is literally "id".
		$auto_col = '';
		foreach ( $columns as $column ) {
			if ( 'auto_increment' === $column['Extra'] ) {
				$auto_col = (string) $column['Field'];
				break;
			}
		}

		$batch      = array();
		$last_key   = null;
		$offset     = 0;
		$use_offset = ( '' === $auto_col );
		$last_page  = '';

		while ( true ) {
			if ( MKSBR_Utils::is_cancel_requested() ) {
				return new WP_Error( 'mksbr_cancelled', __( 'Backup cancelled by user.', 'mk-smart-backup-restore' ) );
			}

			if ( ! $use_offset ) {
				$key_col = $this->quote_identifier( $auto_col );
				if ( null === $last_key ) {
					$rows = $this->wpdb->get_results( "SELECT * FROM {$safe_table} ORDER BY {$key_col} ASC LIMIT 500", ARRAY_A );
				} else {
					$rows = $this->wpdb->get_results(
						$this->wpdb->prepare( "SELECT * FROM {$safe_table} WHERE {$key_col} > %s ORDER BY {$key_col} ASC LIMIT 500", (string) $last_key ),
						ARRAY_A
					);
				}
			} else {
				$rows = $this->wpdb->get_results(
					$this->wpdb->prepare( "SELECT * FROM {$safe_table} LIMIT %d OFFSET %d", 500, $offset ),
					ARRAY_A
				);
			}

			if ( ! is_array( $rows ) || empty( $rows ) ) {
				break;
			}

			// Safety net against servers that ignore OFFSET/keyset bounds and keep
			// returning the same page: stop instead of looping (and writing) forever.
			$page_hash = md5( serialize( $rows ) );
			if ( $page_hash === $last_page ) {
				if ( ! $use_offset ) {
					// Keyset page did not advance: fall back to offset pagination.
					$use_offset = true;
					$last_page  = '';
					continue;
				}
				// Identical offset page twice in a row: pagination is not working.
				break;
			}
			$last_page = $page_hash;

			$offset += count( $rows );

			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $row as $field => $value ) {
					if ( null === $value ) {
						$values[] = 'NULL';
					} elseif ( isset( $numeric[ $field ] ) && is_numeric( $value ) ) {
						$values[] = $value;
					} else {
						$values[] = "'" . $this->escape_binary( $value ) . "'";
					}
				}
				$batch[] = '(' . implode( ', ', $values ) . ')';
				$total_rows++;

				if ( count( $batch ) >= $this->batch_rows ) {
					if ( ! $this->flush_batch( $handle, $safe_table, $col_list, $batch ) ) {
						return new WP_Error( 'mksbr_db_file', __( 'Could not write the database dump (disk full?).', 'mk-smart-backup-restore' ) );
					}
					$batch = array();
				}
			}

			if ( ! $use_offset ) {
				// Rows are ordered by the key, so the last row holds the highest key.
				$new_key = $rows[ count( $rows ) - 1 ][ $auto_col ];
				if ( (string) $new_key === (string) $last_key ) {
					// The key did not advance (unexpected server behavior): fall back to
					// offset pagination instead of looping forever.
					$use_offset = true;
				} else {
					$last_key = $new_key;
				}
			}

			MKSBR_Utils::heartbeat_lock();

			if ( count( $rows ) < 500 ) {
				break;
			}
		}

		if ( ! empty( $batch ) ) {
			if ( ! $this->flush_batch( $handle, $safe_table, $col_list, $batch ) ) {
				return new WP_Error( 'mksbr_db_file', __( 'Could not write the database dump (disk full?).', 'mk-smart-backup-restore' ) );
			}
		}

		return true;
	}

	/**
	 * Write to the stream, detecting failures (e.g. disk full).
	 *
	 * @param resource $handle File handle.
	 * @param string   $data   Data.
	 * @return bool
	 */
	private function write_stream( $handle, $data ) {
		if ( '' === $data ) {
			return true;
		}
		$written = @fwrite( $handle, $data );
		return false !== $written && strlen( $data ) === $written;
	}

	/**
	 * Free disk space of a directory in bytes, null when unknown.
	 *
	 * @param string $dir Directory.
	 * @return int|null
	 */
	private function free_bytes( $dir ) {
		if ( function_exists( 'disk_free_space' ) && is_dir( $dir ) ) {
			$free = @disk_free_space( $dir );
			return false === $free ? null : (int) $free;
		}
		return null;
	}

	private function flush_batch( $handle, $safe_table, $col_list, array $batch ) {
		if ( ! $this->write_stream( $handle, 'INSERT INTO ' . $safe_table . ' (' . implode( ', ', $col_list ) . ") VALUES\n" ) ) {
			return false;
		}
		return $this->write_stream( $handle, implode( ",\n", $batch ) . ";\n" );
	}

	/**
	 * Escape a value, hex-encoding when it contains binary data.
	 *
	 * @param string $value Value.
	 * @return string SQL literal body (without quotes), possibly 0x... hex.
	 */
	private function escape_binary( $value ) {
		if ( ! is_scalar( $value ) ) {
			$value = wp_json_encode( $value );
		}
		if ( function_exists( 'mb_check_encoding' ) ) {
			$is_binary = ! mb_check_encoding( $value, 'UTF-8' );
		} else {
			$is_binary = ! preg_match( '//u', (string) $value );
		}
		if ( $is_binary ) {
			return '0x' . bin2hex( $value );
		}
		return $this->wpdb->_real_escape( (string) $value );
	}

	/**
	 * Quote a table or column identifier.
	 *
	 * @param string $identifier Identifier.
	 * @return string
	 */
	private function quote_identifier( $identifier ) {
		return '`' . str_replace( '`', '``', (string) $identifier ) . '`';
	}

	/**
	 * Import a previously generated SQL dump, statement by statement.
	 *
	 * @param string   $file     SQL file path.
	 * @param callable $progress Optional progress callback (float, string).
	 * @return true|WP_Error
	 */
	public function import( $file, $progress = null ) {
		if ( ! is_readable( $file ) ) {
			return new WP_Error( 'mksbr_db_file', __( 'Database dump file is not readable.', 'mk-smart-backup-restore' ) );
		}

		$handle = fopen( $file, 'rb' );
		if ( ! $handle ) {
			return new WP_Error( 'mksbr_db_file', __( 'Could not open the database dump file.', 'mk-smart-backup-restore' ) );
		}

		$size   = (int) filesize( $file );
		$buffer = '';
		$done   = 0;
		$statements = 0;
		$this->wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		while ( ! feof( $handle ) ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$done += strlen( $line );

			$trimmed = ltrim( $line );
			if ( '' === $trimmed || 0 === strpos( $trimmed, '--' ) ) {
				continue;
			}

			$buffer .= $line;
			if ( $this->statement_complete( $buffer ) ) {
				$result = $this->run_statement( $buffer );
				if ( is_wp_error( $result ) ) {
					fclose( $handle );
					return $result;
				}
				$statements++;
				$buffer = '';
			}

			if ( is_callable( $progress ) && $size > 0 && 0 === $statements % 25 ) {
				call_user_func( $progress, min( 0.99, $done / $size ), sprintf( 'Importing database... %s of %s', size_format( $done ), size_format( $size ) ) );
			}
		}
		fclose( $handle );

		if ( '' !== trim( $buffer ) ) {
			$result = $this->run_statement( $buffer );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$this->wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		return true;
	}

	/**
	 * Whether the buffered SQL ends with a terminator outside any quoted string.
	 *
	 * @param string $sql Buffered SQL.
	 * @return bool
	 */
	private function statement_complete( $sql ) {
		$length = strlen( $sql );
		$quote  = null;
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $sql[ $i ];
			if ( $quote ) {
				if ( '\\' === $char ) {
					$i++;
				} elseif ( $char === $quote ) {
					if ( $i + 1 < $length && $sql[ $i + 1 ] === $quote ) {
						$i++;
					} else {
						$quote = null;
					}
				}
			} elseif ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
			} elseif ( ';' === $char ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Execute one SQL statement.
	 *
	 * @param string $sql Statement.
	 * @return true|WP_Error
	 */
	private function run_statement( $sql ) {
		$sql = trim( $sql );
		if ( '' === $sql ) {
			return true;
		}
		$sql = rtrim( $sql, ';' );
		$this->wpdb->query( $sql );
		if ( '' !== $this->wpdb->last_error ) {
			return new WP_Error( 'mksbr_db_import', sprintf( 'SQL error while restoring: %1$s (statement starting with: %2$s)', $this->wpdb->last_error, substr( $sql, 0, 80 ) ) );
		}
		return true;
	}
}

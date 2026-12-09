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
		fwrite( $handle, $header );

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
			$this->write_table( $handle, $table, $total_rows );
			$index++;
			if ( is_callable( $progress ) ) {
				call_user_func( $progress, $total_tables ? $index / $total_tables : 1, sprintf( 'Database table %1$d/%2$d: %3$s', $index, $total_tables, $table ) );
			}
			MKSBR_Utils::heartbeat_lock();
		}

		fwrite( $handle, "SET FOREIGN_KEY_CHECKS = 1;\n" );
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

		fwrite( $handle, "\n-- Table: {$table}\n" );
		fwrite( $handle, "DROP TABLE IF EXISTS {$safe_table};\n" );

		$create = $this->wpdb->get_row( "SHOW CREATE TABLE {$safe_table}", ARRAY_N );
		if ( ! $create || empty( $create[1] ) ) {
			fwrite( $handle, "-- Could not read structure for {$table}\n" );
			return;
		}
		fwrite( $handle, $create[1] . ";\n" );

		$columns  = $this->wpdb->get_results( "SHOW COLUMNS FROM {$safe_table}", ARRAY_A );
		$col_list = array();
		$numeric  = array();
		foreach ( $columns as $column ) {
			$col_list[] = $this->quote_identifier( $column['Field'] );
			if ( preg_match( '/int|decimal|float|double|bit|bool|year/i', (string) $column['Type'] ) ) {
				$numeric[ $column['Field'] ] = true;
			}
		}

		$batch = array();
		$last_id = 0;
		$offset  = 0;
		$has_id  = false;
		foreach ( $columns as $column ) {
			if ( 'auto_increment' === $column['Extra'] ) {
				$has_id = true;
				break;
			}
		}

		while ( true ) {
			if ( $has_id ) {
				$rows = $this->wpdb->get_results(
					$this->wpdb->prepare( "SELECT * FROM {$safe_table} WHERE id > %d ORDER BY id ASC LIMIT 500", $last_id ),
					ARRAY_A
				);
			} else {
				$rows = $this->wpdb->get_results(
					$this->wpdb->prepare( "SELECT * FROM {$safe_table} LIMIT %d OFFSET %d", 500, $offset ),
					ARRAY_A
				);
			}

			if ( ! is_array( $rows ) || empty( $rows ) ) {
				break;
			}

			$offset += count( $rows );

			foreach ( $rows as $row ) {
				if ( isset( $row['id'] ) ) {
					$last_id = (int) $row['id'];
				}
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
					$this->flush_batch( $handle, $safe_table, $col_list, $batch );
					$batch = array();
				}
			}

			if ( count( $rows ) < 500 ) {
				break;
			}
		}

		if ( ! empty( $batch ) ) {
			$this->flush_batch( $handle, $safe_table, $col_list, $batch );
		}
	}

	private function flush_batch( $handle, $safe_table, $col_list, array $batch ) {
		fwrite( $handle, 'INSERT INTO ' . $safe_table . ' (' . implode( ', ', $col_list ) . ") VALUES\n" );
		fwrite( $handle, implode( ",\n", $batch ) . ";\n" );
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

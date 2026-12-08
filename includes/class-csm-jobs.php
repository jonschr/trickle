<?php
/**
 * Durable migration job records and checkpoint storage.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/class-csm-timing.php';

/** Owns job persistence; transfer phases never choose an inline or file-backed representation. */
final class CSM_Jobs {
	private const INLINE_BYTES     = 262144;
	private const MAX_RECORD_BYTES = 268435456;

	/**
	 * Load a job and merge its durable transactional cursor when applicable.
	 *
	 * @param string $id Transfer identifier.
	 *
	 * @return array Complete job state, merged with any valid transactional cursor.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	public static function get( string $id ): array {
		$timing = hrtime( true );
		try {
			self::require_id( $id );
			$record = get_option( '_csm_job_' . $id );
			if ( ! $record ) {
				throw new RuntimeException( 'Transfer not found.' ); }
			$job = isset( $record['_csm_blob'] ) ? self::read_state( $id, $record ) : $record;
			if ( in_array( $job['status'], array( 'staging', 'backup_copy' ), true ) ) {
				$cursor = self::read_cursor( $id );
				if ( ( $cursor['status'] ?? '' ) === $job['status'] ) {
					$job = array_replace( $job, $cursor ); }
			}
			return $job;
		} finally {
			CSM_Timing::add( 'checkpoint.load', $timing, 0 ); }
	}

	/**
	 * Reject malformed transfer identifiers before accessing storage.
	 *
	 * @param string $id Transfer identifier.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function require_id( string $id ): void {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
			throw new RuntimeException( 'Invalid transfer ID.' ); }
	}

	/**
	 * Reject public or symlinked checkpoint storage paths.
	 *
	 * @param mixed $dir Candidate private checkpoint directory.
	 *
	 * @return string The checked private directory path.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function private_directory( $dir ): string {
		if ( ! is_string( $dir ) || is_link( $dir ) || CSM_Support::public_path( $dir ) ) {
			throw new RuntimeException( 'Unsafe transfer checkpoint storage.' );
		}
		return $dir;
	}

	/**
	 * Verify and decode a file-backed job record.
	 *
	 * @param string $id Transfer identifier.
	 * @param array  $record Persisted record whose connection ownership must be checked.
	 *
	 * @return array Decoded job state matching the record digest and identity.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function read_state( string $id, array $record ): array {
		$digest = $record['_csm_blob'];
		if ( ! is_string( $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) ) {
			throw new RuntimeException( 'Invalid transfer checkpoint reference.' );
		}
		$dir  = self::private_directory( $record['_csm_blob_dir'] ?? CSM_Support::private_dir() . '/job-records/' . $id );
		$path = $dir . '/' . $digest . '.json.gz';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing checkpoints fail the digest check before decoding.
		$actual = @hash_file( 'sha256', $path );
		if ( false === $actual || ! hash_equals( $digest, $actual ) ) {
			throw new RuntimeException( 'Transfer checkpoint is missing or changed.' );
		}
		if ( ! empty( $record['_csm_streamed'] ) ) {
			$job = self::read_sections( $path );
		} else {
			// Legacy checkpoints retain their original gzip/JSON decoding path.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read verified local checkpoint bytes, never a remote URL.
			$raw = file_get_contents( $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid bounded gzip input is rejected by the identity validation below.
			$decoded = @gzdecode( $raw, self::MAX_RECORD_BYTES );
			$job     = false === $decoded ? null : json_decode( $decoded, true, 512, JSON_THROW_ON_ERROR );
		}
		if ( ! is_array( $job ) || ( $job['id'] ?? null ) !== $id || ( $job['status'] ?? null ) !== $record['status'] ) {
			throw new RuntimeException( 'Invalid transfer checkpoint.' );
		}
		return $job;
	}

	/**
	 * Read the newline-delimited top-level fields of a complete JSON object.
	 *
	 * @param string $path Verified private gzip checkpoint.
	 * @return array Complete job without retaining a second full JSON representation.
	 * @throws RuntimeException If the checkpoint framing, size or fields are invalid.
	 */
	private static function read_sections( string $path ): array {
		$fp = gzopen( $path, 'rb' );
		if ( false === $fp ) {
			throw new RuntimeException( 'Could not read transfer checkpoint.' );
		}
		try {
			if ( gzgets( $fp, 3 ) !== "{\n" ) {
				throw new RuntimeException( 'Invalid transfer checkpoint framing.' );
			}
			$job    = array();
			$length = 2;
			$line   = '';
			$comma  = false;
			while ( true ) {
				$chunk = gzgets( $fp, 65536 );
				if ( false === $chunk ) {
					break;
				}
				$length += strlen( $chunk );
				if ( $length > self::MAX_RECORD_BYTES ) {
					throw new RuntimeException( 'Invalid transfer checkpoint size.' );
				}
				$line .= $chunk;
				if ( ! str_ends_with( $line, "\n" ) ) {
					continue;
				}
				if ( "}\n" === $line ) {
					if ( $comma || ( ! gzeof( $fp ) && false !== gzgetc( $fp ) ) ) {
						throw new RuntimeException( 'Unexpected transfer checkpoint data.' );
					}
					return $job;
				}
				if ( $job && ! $comma ) {
					throw new RuntimeException( 'Missing transfer checkpoint separator.' );
				}
				$comma = str_ends_with( $line, ",\n" );
				$field = json_decode( '{' . substr( $line, 0, $comma ? -2 : -1 ) . '}', true, 512, JSON_THROW_ON_ERROR );
				if ( ! is_array( $field ) || count( $field ) !== 1 || array_key_exists( array_key_first( $field ), $job ) ) {
					throw new RuntimeException( 'Invalid transfer checkpoint field.' );
				}
				$job += $field;
				unset( $field );
				$line = '';
			}
			throw new RuntimeException( 'Incomplete transfer checkpoint.' );
		} finally {
			gzclose( $fp );
		}
	}

	/**
	 * Read the transactionally committed cursor without the options cache.
	 *
	 * @param string $id Transfer identifier.
	 *
	 * @return array Committed cursor, or an empty array when none exists.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function read_cursor( string $id ): array {
		global $wpdb;
		// Transactional writes bypass the options cache, including its negative cache.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Transactional cursor SQL uses validated identifiers and prepared values, bypassing stale option caches.
		$sql = $wpdb->prepare( 'SELECT option_value FROM ' . CSM_Support::ident( $wpdb->options ) . ' WHERE option_name=%s', '_csm_cursor_' . $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Transactional cursor SQL uses validated identifiers and prepared values, bypassing stale option caches.
		$value = $wpdb->get_var( $sql );
		if ( '' !== $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
			throw new RuntimeException( 'Could not read transfer checkpoint: ' . $wpdb->last_error ); }
		if ( null === $value ) {
			return array(); }
		$cursor = maybe_unserialize( $value );
		if ( ! is_array( $cursor ) || ! isset( $cursor['status'] ) ) {
			throw new RuntimeException( 'Invalid transactional transfer checkpoint.' ); }
		return $cursor;
	}

	/**
	 * Persist a complete job record and invalidate its superseded cursor.
	 *
	 * @param array $job Destination transfer record, including recovery state.
	 * @param bool  $verify Verify persisted bytes and reference before live mutation.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	public static function save( array $job, bool $verify = false ): void {
		$timing = hrtime( true );
		try {
			self::require_id( $job['id'] ?? '' );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- A best-effort activity heartbeat must not interrupt checkpoint publication or recovery. Retain source timestamps or the recovery heartbeat on local storage.
			@touch( CSM_Support::private_dir() . '/' . $job['id'] . '-heartbeat' );
			$record = self::encode_record( $job );
			$key    = '_csm_job_' . $job['id'];
			if ( ! update_option( $key, $record, false ) ) {
				wp_cache_delete( $key, 'options' );
				if ( get_option( $key ) !== $record ) {
					throw new RuntimeException( 'Could not persist transfer checkpoint. Check database storage and packet limits.' );
				}
			}
			delete_option( '_csm_cursor_' . $job['id'] );
			if ( $verify ) {
				// Verify the exact encoded checkpoint without allocating a second decoded job.
				wp_cache_delete( $key, 'options' );
				if ( get_option( $key ) !== $record || ( in_array( $job['status'], array( 'staging', 'backup_copy' ), true ) && self::read_cursor( $job['id'] ) ) ) {
					throw new RuntimeException( 'Could not persist the transfer recovery state.' );
				}
				if ( isset( $record['_csm_blob'] ) ) {
					$path = $record['_csm_blob_dir'] . '/' . $record['_csm_blob'] . '.json.gz';
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or unreadable checkpoint bytes fail the checksum comparison.
					$digest = @hash_file( 'sha256', $path );
					if ( false === $digest || ! hash_equals( $record['_csm_blob'], $digest ) ) {
						throw new RuntimeException( 'Transfer checkpoint is missing or changed.' );
					}
				}
			}
		} finally {
			CSM_Timing::add( 'checkpoint.save', $timing, 0 ); }
	}

	/**
	 * Store oversized job data privately and return its bounded reference.
	 *
	 * @param array $job Destination transfer record, including recovery state.
	 *
	 * @return array Inline job record or bounded reference to private compressed storage.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function encode_record( array $job ): array {
		// Keep promoted jobs file-backed without allocating a serialized copy just to measure them.
		if ( empty( get_option( '_csm_job_' . $job['id'], array() )['_csm_blob'] ) && strlen( maybe_serialize( $job ) ) <= self::INLINE_BYTES ) {
			return $job; }
		$dir = isset( $job['backup_dir'] ) ? $job['backup_dir'] . '/job-records' : CSM_Support::private_dir() . '/job-records/' . $job['id'];
		self::private_directory( $dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create private checkpoint storage under the validated private directory.
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) ) {
			throw new RuntimeException( 'Cannot create transfer checkpoint storage.' );
		}
		$tmp = $dir . '/checkpoint-' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusively create a private checkpoint; secure permissions before writing any bytes.
		$fp = fopen( $tmp, 'xb' );
		if ( false === $fp ) {
			throw new RuntimeException( 'Could not create transfer checkpoint.' );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Checkpoints contain private transfer state.
			if ( ! chmod( $tmp, 0600 ) || false === stream_filter_append(
				$fp,
				'zlib.deflate',
				STREAM_FILTER_WRITE,
				array(
					'window' => 31,
					'level'  => 3,
				)
			) ) {
				throw new RuntimeException( 'Could not encode transfer checkpoint.' );
			}
			$length = 0;
			$buffer = '';
			foreach ( self::json_chunks( $job ) as $chunk ) {
				$length += strlen( $chunk );
				if ( $length > self::MAX_RECORD_BYTES ) {
					throw new RuntimeException( 'Transfer inventory exceeds its checkpoint limit. Narrow the selection.' );
				}
				$buffer .= $chunk;
				if ( strlen( $buffer ) >= 65536 ) {
					CSM_Support::write( $fp, $buffer );
					$buffer = '';
				}
			}
			CSM_Support::write( $fp, $buffer );
			// Closing flushes the gzip trailer before hashing or publishing the checkpoint.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Finish the native stream owned by this checkpoint operation.
			$closed = fclose( $fp );
			$fp     = null;
			if ( ! $closed ) {
				throw new RuntimeException( 'Could not finish transfer checkpoint.' );
			}
			$digest = hash_file( 'sha256', $tmp );
			if ( false === $digest ) {
				throw new RuntimeException( 'Could not verify transfer checkpoint.' );
			}
			$path = $dir . '/' . $digest . '.json.gz';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish only a complete compressed checkpoint, atomically within its private directory.
			if ( ! is_file( $path ) && ! rename( $tmp, $path ) ) {
				throw new RuntimeException( 'Could not save transfer checkpoint.' );
			}
		} finally {
			if ( is_resource( $fp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release a failed checkpoint's native stream.
				fclose( $fp );
			}
			if ( is_file( $tmp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this operation's unpublished private checkpoint.
				unlink( $tmp );
			}
		}
		$record = array_intersect_key( $job, array_flip( array( 'id', 'status', 'credential', 'created', 'plugin_version', 'applied' ) ) );
		return $record + array(
			'_csm_blob'     => $digest,
			'_csm_blob_dir' => $dir,
			'_csm_streamed' => true,
		);
	}

	/**
	 * Encode one top-level section at a time, matching the reader's memory boundary.
	 *
	 * @param array $job Complete checkpoint state.
	 * @return Generator JSON sections without allocating a second complete encoded job.
	 */
	private static function json_chunks( array $job ): Generator {
		yield "{\n";
		$first = true;
		foreach ( $job as $key => $value ) {
			if ( ! $first ) {
				yield ",\n";
			}
			$first = false;
			// The wrapper preserves root key types and the native JSON depth check.
			$section = CSM_Support::json( (object) array( $key => $value ) );
			$end     = strlen( $section ) - 2;
			// Bound compression/write buffers as well as the encoded section.
			for ( $offset = 1; $offset < $end; $offset += 65536 ) {
				yield substr( $section, $offset, min( 65536, $end - $offset ) );
			}
			unset( $section );
		}
		yield "\n}\n";
	}

	/**
	 * Persist a bounded cursor within the caller’s database transaction.
	 *
	 * @param array $job Destination transfer record, including recovery state.
	 */
	public static function save_transactional( array $job ): void {
		self::require_id( $job['id'] ?? '' );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- A best-effort activity heartbeat must not interrupt checkpoint publication or recovery. Retain source timestamps or the recovery heartbeat on local storage.
		@touch( CSM_Support::private_dir() . '/' . $job['id'] . '-heartbeat' );
		global $wpdb;
		$key    = '_csm_cursor_' . $job['id'];
		$cursor = array_intersect_key( $job, array_flip( array( 'status', 'imports', 'rows', 'backup_copy' ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Transactional cursor SQL uses validated identifiers and prepared values, bypassing stale option caches.
		$sql = $wpdb->prepare( 'INSERT INTO ' . CSM_Support::ident( $wpdb->options ) . ' (option_name,option_value,autoload) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)', $key, maybe_serialize( $cursor ), 'off' );
		CSM_Support::query( $sql );
		wp_cache_delete( $key, 'options' );
	}

	/**
	 * Remove a job record and its associated private checkpoint storage.
	 *
	 * @param string $id Transfer identifier.
	 */
	public static function forget( string $id ): void {
		self::require_id( $id );
		CSM_Support::remove_tree( CSM_Support::private_dir() . '/job-records/' . $id );
		delete_option( '_csm_cursor_' . $id );
		delete_option( '_csm_job_' . $id );
	}

	/**
	 * Remove unreferenced job checkpoint directories.
	 */
	public static function prune(): void {
		$dirs = array();
		foreach ( (array) glob( CSM_Support::private_dir() . '/job-records/*', GLOB_ONLYDIR ) as $dir ) {
			$id = basename( $dir );
			if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
				continue; }
			$dirs[ $dir ] = get_option( '_csm_job_' . $id, array() )['_csm_blob'] ?? '';
		}
		foreach ( array_filter( array_merge( get_option( '_csm_backups', array() ), array( get_option( '_csm_active_job' ) ) ) ) as $id ) {
			$record = get_option( '_csm_job_' . $id, array() );
			if ( ! empty( $record['_csm_blob_dir'] ) && ! is_link( $record['_csm_blob_dir'] ) && ! CSM_Support::public_path( $record['_csm_blob_dir'] ) ) {
				$dirs[ $record['_csm_blob_dir'] ] = $record['_csm_blob'] ?? '';
			}
		}
		foreach ( $dirs as $dir => $current ) {
			foreach ( (array) glob( $dir . '/*.json.gz' ) as $path ) {
				// Retain old immutable versions long enough for concurrent status readers.
				if ( basename( $path ) !== $current . '.json.gz' && filemtime( $path ) < time() - 3600 ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort removal of an obsolete or failed temporary artifact must not mask the primary result. Delete the validated local file during cleanup or recoverable publication.
					@unlink( $path ); }
			}
		}
	}
}

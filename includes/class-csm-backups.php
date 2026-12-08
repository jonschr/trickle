<?php
/**
 * Destination backup discovery, restoration and removal.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;

/**
 * Destination backup discovery, restoration and removal.
 */
final class CSM_Backups {
	/**
	 * Remove a transfer identifier from the retained-backup index.
	 *
	 * @param string $id Transfer identifier.
	 */
	public static function forget( string $id ): void {
		update_option( '_csm_backups', array_values( array_diff( get_option( '_csm_backups', array() ), array( $id ) ) ), false );
	}

	/**
	 * Register a completed destination backup for later restoration.
	 *
	 * @param array $job Destination transfer record, including recovery state.
	 * @throws RuntimeException If the recovery plan cannot be verified before staging cleanup.
	 */
	public static function retain( array $job ): void {
		$ids = array_values( array_unique( array_merge( array( $job['id'] ), get_option( '_csm_backups', array() ) ) ) );
		update_option( '_csm_backups', $ids, false );
		if ( get_option( '_csm_active_job' ) === $job['id'] ) {
			delete_option( '_csm_active_job' ); }
		// Cleanup failure must not turn a successful migration into a rollback.
		try {
			CSM_Files::cleanup_media_parts( $job );
			if ( isset( $job['component_cleanup'] ) ) {
				// Keep cleanup bounded; do not decode component manifests a second time.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable recovery plan fails verification before cleanup.
				$digest = @hash_file( 'sha256', $job['backup_dir'] . '/operations.json' );
				if ( false === $digest || ! hash_equals( $job['ops_hash'], $digest ) ) {
					throw new RuntimeException( 'The file recovery plan is missing or changed.' );
				}
				foreach ( $job['component_cleanup'] as $stage ) {
					CSM_Support::remove_tree( $stage );
				}
			} else {
				foreach ( CSM_Plugin::recovery_operations( $job ) as $op ) {
					if ( ! empty( $op['directory'] ) && ! empty( $op['copy_backend'] ) ) {
						CSM_Support::remove_tree( $op['stage'] ); }
				}
			}
			CSM_Segments::cleanup( $job['id'] );
			CSM_Support::remove_tree( CSM_Support::private_dir() . '/' . $job['id'] );
		} catch ( Throwable $e ) {
			CSM_Log::write(
				'error',
				'Completed staging cleanup needs attention',
				array(
					'transfer_id' => $job['id'],
					'error'       => $e->getMessage(),
				)
			); }
		foreach ( array_slice( $ids, 3 ) as $id ) {
			try {
				CSM_Plugin::discard( CSM_Jobs::get( $id ) ); } catch ( Throwable $e ) {
				CSM_Log::write(
					'error',
					'Old backup cleanup needs attention',
					array(
						'transfer_id' => $id,
						'error'       => $e->getMessage(),
					)
				); }
		}
	}

	/**
	 * List retained backups accessible to the authenticated connection.
	 *
	 * @return array Retained backup metadata visible to the authenticated owner.
	 */
	public static function listing(): array {
		$items = array();
		foreach ( get_option( '_csm_backups', array() ) as $id ) {
			try {
				$job = CSM_Jobs::get( $id );
			} catch ( Throwable $e ) {
				continue; }
			try {
				self::authorize( $job );
			} catch ( Throwable $e ) {
				continue; }
			if ( 'applied' !== $job['status'] ) {
				continue; }
			$items[] = array(
				'id'             => $id,
				'created'        => $job['applied'],
				'source'         => $job['source'] ?? '',
				'tables'         => array_column( $job['database'], 'target' ),
				'plugins'        => $job['backup_components']['plugins'] ?? array_values( array_filter( $job['selection']['plugins'], static fn( $name ) => ! CSM_Files::skipped( 'plugins/' . $name, $job['selection'] ) ) ),
				'themes'         => $job['backup_components']['themes'] ?? array_values( array_filter( $job['selection']['themes'], static fn( $name ) => ! CSM_Files::skipped( 'themes/' . $name, $job['selection'] ) ) ),
				'media'          => $job['backup_components']['media'] ?? ( ( $job['selection']['media'] ?? 'none' ) !== 'none' ),
				'temporary'      => ! isset( $job['backup_dir'] ) || str_starts_with( $job['backup_dir'], CSM_Support::private_dir() . '/' ),
				'plugin_version' => $job['plugin_version'] ?? '',
			);
		}
		$restore = get_option( '_csm_backup_restore' );
		if ( $restore ) {
			self::authorize( CSM_Jobs::get( $restore['backup_id'] ) ); }
		return array(
			'backups'     => $items,
			'destination' => site_url(),
			'recovery'    => $restore ? $restore : null,
		);
	}

	/**
	 * Require ownership before reading or mutating a retained backup.
	 *
	 * @param array $job Destination transfer record, including recovery state.
	 */
	private static function authorize( array $job ): void {
		if ( isset( $GLOBALS['_csm_credential'] ) ) {
			CSM_Access::assert_owner( $job ); }
	}

	/**
	 * Restore a retained backup through the native recovery workflow.
	 *
	 * @param string $id Transfer identifier.
	 *
	 * @return array Native restoration status for the selected backup.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 *
	 * @throws Throwable If underlying migration work fails and its original error is rethrown.
	 */
	public static function restore( string $id ): array {
		if ( ! in_array( $id, get_option( '_csm_backups', array() ), true ) ) {
			throw new RuntimeException( 'Backup not found. Refresh the backup list.' ); }
		$original = CSM_Jobs::get( $id );
		self::authorize( $original );
		$restore = get_option( '_csm_backup_restore' );
		if ( $restore && $restore['backup_id'] !== $id ) {
			throw new RuntimeException( 'Finish restoring the interrupted backup first.' ); }
		if ( get_option( '_csm_active_job' ) && get_option( '_csm_active_job' ) !== ( $restore['job_id'] ?? '' ) ) {
			throw new RuntimeException( 'Finish or cancel the active transfer before restoring a backup.' ); }
		if ( $restore ) {
			$job = CSM_Jobs::get( $restore['job_id'] ); } else {
			if ( 'applied' !== $original['status'] ) {
				throw new RuntimeException( 'This backup is no longer available.' ); }
			$ops                        = CSM_Plugin::recovery_operations( $original );
			$selection                  = $original['selection'];
			$selection['git_overrides'] = array();
			if ( $ops && ( ! wp_is_file_mod_allowed( 'trickle' ) || ! CSM_Plugin::loader_ready() ) ) {
				throw new RuntimeException( 'File restoration needs writable files and the current Trickle recovery loader.' ); }
			$known = array();
			foreach ( $ops as $op ) {
				CSM_Files::destination( $op['path'], $selection );
				$known[ $op['path'] ] = true;
				if ( ! empty( $op['directory'] ) ) {
					if ( ! is_file( $op['journal'] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
						throw new RuntimeException( 'A component recovery journal is missing: ' . $op['path'] ); }
					if ( $op['existed'] && ! file_exists( $op['backup'] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
						throw new RuntimeException( 'A component backup is missing: ' . $op['path'] ); }
					continue;
				}
				if ( $op['existed'] && ( ! is_file( $op['backup'] ) || ( isset( $op['sha256'] ) && ! hash_equals( $op['sha256'], hash_file( 'sha256', $op['backup'] ) ) ) ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'A backup file is missing or changed: ' . $op['path'] ); }
			}
			// A saved code component is a snapshot, including files introduced by later migrations.
			if ( ! empty( $original['code_snapshot'] ) ) {
				foreach ( array( 'plugins', 'themes' ) as $kind ) {
					foreach ( $selection[ $kind ] as $component ) {
						$relative = $kind . '/' . $component;
						if ( CSM_Files::skipped( $relative, $selection ) ) {
							continue; }
						$path = CSM_Files::destination( $relative, $selection );
						foreach ( CSM_Files::scan( $path, $relative, $selection ) as $file ) {
							$name = $kind . '/' . substr( $file, strlen( CSM_Files::root( $kind, $component ) ) + 1 );
							CSM_Files::destination( $name, $selection );
							if ( ! isset( $known[ $name ] ) ) {
								$ops[] = array(
									'path'    => $name,
									'existed' => false,
								); }
						}
					}
				}
			}
			foreach ( $original['database'] as $table ) {
				if ( ! empty( $table['existed'] ) && ! CSM_Database::table_exists( $table['backup'] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'A backup table is missing: ' . $table['target'] ); }
			}
			$job              = $original;
			$job['id']        = bin2hex( random_bytes( 16 ) );
			$job['selection'] = $selection;
			$job['ops']       = $ops;
			$job['database']  = array();
			unset( $job['ops_hash'], $job['error'], $job['backup_dir'] );
			foreach ( $original['database'] as $i => $table ) {
				$copy              = '_csm_' . substr( $job['id'], 0, 10 ) . '_' . $i;
				$job['database'][] = array_merge(
					$table,
					array(
						'stage'  => $copy,
						'backup' => $copy . '_old',
					)
				);
			}
			$mapping = array_combine( array_column( $original['database'], 'backup' ), array_column( $job['database'], 'backup' ) );
			foreach ( $original['database'] as $i => $table ) {
				if ( empty( $table['existed'] ) ) {
					continue; }
				$schema                                        = CSM_Database::rows( 'SHOW CREATE TABLE ' . CSM_Support::ident( $table['backup'] ), ARRAY_N )[0][1];
				[, $keys]                                      = CSM_Database::foreign_schema( $schema, $mapping, $job['id'] . $table['target'] );
				$job['database'][ $i ]['restore_foreign_keys'] = $keys;
			}
			$job['status'] = 'backup_copy';
			CSM_Jobs::save( $job );
			update_option(
				'_csm_backup_restore',
				array(
					'backup_id' => $id,
					'job_id'    => $job['id'],
				),
				false
			);
			update_option( '_csm_active_job', $job['id'], false );
			wp_schedule_single_event( time() + 60, 'trickle_recover', array( $job['id'] ) );
			}
			// Each copy batch and its cursor commit together; a killed worker repeats no acknowledged rows.
			CSM_Support::work( $job['id'], false );
			CSM_Support::step();
			if ( 'backup_copy' === $job['status'] ) {
				$cursor      = $job['backup_copy'] ?? array(
					'table'       => 0,
					'offset'      => 0,
					'initialized' => false,
				);
				$table_count = count( $original['database'] );
				while ( $cursor['table'] < $table_count ) {
					$i     = $cursor['table'];
					$table = $original['database'][ $i ];
					if ( empty( $table['existed'] ) ) {
						$cursor = array(
							'table'       => $i + 1,
							'offset'      => 0,
							'initialized' => false,
						);
						continue; }
					$copy   = CSM_Support::ident( $job['database'][ $i ]['backup'] );
					$source = CSM_Support::ident( $table['backup'] );
					CSM_Progress::update(
						array(
							'phase'     => 'Copying backup table',
							'component' => $table['target'],
							'count'     => $cursor['offset'],
							'total'     => null,
							'unit'      => 'rows',
						)
					);
					if ( ! $cursor['initialized'] ) {
						CSM_Support::query( 'DROP TABLE IF EXISTS ' . $copy );
						CSM_Support::query( 'CREATE TABLE ' . $copy . ' LIKE ' . $source );
						if ( CSM_Database::schema_engine( CSM_Database::rows( 'SHOW CREATE TABLE ' . $source, ARRAY_N )[0][1] ) !== 'INNODB' ) {
							CSM_Support::query( 'ALTER TABLE ' . $copy . ' ENGINE=InnoDB' ); }
						$cursor['initialized'] = true;
						$job['backup_copy']    = $cursor;
						CSM_Jobs::save( $job );
					}
					$columns      = CSM_Database::rows( 'SHOW COLUMNS FROM ' . $source );
					$copy_columns = array_column( array_filter( $columns, static fn( $c )=> ! str_contains( $c['Extra'], 'GENERATED' ) ), 'Field' );
					$columns      = implode( ',', array_map( array( CSM_Support::class, 'ident' ), $copy_columns ) );
					$keys         = CSM_Database::primary_keys( $table['backup'] );
					$page         = CSM_Database::page_sql( $keys, $cursor['last'] ?? null, $cursor['offset'], $copy_columns );
					CSM_Support::query( 'START TRANSACTION' );
					try {
						$count             = CSM_Support::query( 'INSERT INTO ' . $copy . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $source . $page );
						$cursor['offset'] += $count;
						if ( $keys && $count ) {
							$cursor['last'] = CSM_Database::rows( 'SELECT ' . implode( ',', array_map( array( CSM_Support::class, 'ident' ), $keys ) ) . ' FROM ' . $copy . ' ORDER BY ' . implode( ',', array_map( static fn( $key )=>CSM_Support::ident( $key ) . ' DESC', $keys ) ) . ' LIMIT 1' )[0] ?? null;
							if ( null === $cursor['last'] ) {
								throw new RuntimeException( 'Backup copy row checkpoint is missing.' ); }
						}
						if ( $count < 250 ) {
							$cursor = array(
								'table'       => $i + 1,
								'offset'      => 0,
								'initialized' => false,
							); }
						$job['backup_copy'] = $cursor;
						CSM_Jobs::save_transactional( $job );
						CSM_Support::query( 'COMMIT' );
						wp_cache_delete( '_csm_job_' . $job['id'], 'options' );
					} catch ( Throwable $error ) {
						CSM_Support::query( 'ROLLBACK' );
						throw $error; }
					if ( CSM_Support::due() ) {
						return CSM_Plugin::summary( $job ) + array( 'continue' => true ); }
				}
				$job['status'] = 'applying';
				CSM_Jobs::save( $job );
			}
			update_option(
				'_csm_maintenance',
				array(
					'id'    => $job['id'],
					'probe' => hash( 'sha256', random_bytes( 32 ) ),
					'until' => time() + 15 * MINUTE_IN_SECONDS,
				),
				false
			);
		$result = CSM_Plugin::rollback( $job );
		if ( ! empty( $result['continue'] ) ) {
			return $result; }
		CSM_Plugin::discard( CSM_Jobs::get( $job['id'] ) );
		delete_option( '_csm_backup_restore' );
		return $result + array(
			'restored_backup' => $id,
			'destination'     => site_url(),
		);
	}
}

<?php
/**
 * Verified database export, staging, replacement and recovery.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verified database export, staging, replacement and recovery.
 */
final class CSM_Database {
	/**
	 * Read a migration query and reject database errors instead of treating them as empty results.
	 *
	 * @param string    $sql Migration SQL whose identifiers and values are checked by the caller.
	 * @param string    $format Requested wpdb result format, such as ARRAY_A.
	 * @param wpdb|null $reader Optional database connection; null uses the current WordPress connection.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function rows( string $sql, string $format = ARRAY_A, ?wpdb $reader = null ): array {
		global $wpdb;
		$reader ??= $wpdb;
		$rows     = $reader->get_results( $sql, $format );
		if ( '' !== $reader->last_error || ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
			throw new RuntimeException( 'Database read failed: ' . $reader->last_error ); }
		return $rows;
	}

	/**
	 * Check whether an exact table name exists in the current database.
	 *
	 * @param string $table Validated table name.
	 */
	public static function table_exists( string $table ): bool {
		global $wpdb;
		$rows = self::rows( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_N );
		return ( $rows[0][0] ?? null ) === $table;
	}

	/**
	 * Read a table's ordered primary-key columns for resumable paging.
	 *
	 * @param string    $table Validated table name.
	 * @param wpdb|null $reader Optional database connection; null uses the current WordPress connection.
	 */
	public static function primary_keys( string $table, ?wpdb $reader = null ): array {
		$keys = self::rows( 'SHOW INDEX FROM ' . CSM_Support::ident( $table ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A, $reader );
		usort( $keys, static fn( $a, $b ) => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'] );
		return array_column( $keys, 'Column_name' );
	}

	/**
	 * Build the validated keyset or offset paging clause for a table export.
	 *
	 * @param array      $keys Ordered primary-key column names.
	 * @param array|null $last Last exported key values, or null before the first page.
	 * @param int        $offset Zero-based byte, row or preview offset for this operation.
	 * @param array      $columns Exported column metadata used for paging or ordering.
	 * @param int        $limit Maximum rows to read in this page.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function page_sql( array $keys, ?array $last, int $offset, array $columns, int $limit = 250 ): string {
		global $wpdb;
		$where = '';
		if ( $keys && null !== $last ) {
			$clauses = array();
			foreach ( $keys as $index => $key ) {
				$terms = array();
				for ( $j = 0; $j <= $index; $j++ ) {
					if ( ! array_key_exists( $keys[ $j ], $last ) ) {
						throw new RuntimeException( 'Database row checkpoint is incomplete.' ); }
					$terms[] = CSM_Support::ident( $keys[ $j ] ) . ( $j === $index ? ' > ' : ' = ' ) . $wpdb->prepare( '%s', $last[ $keys[ $j ] ] );
				}
				$clauses[] = '(' . implode( ' AND ', $terms ) . ')';
			}
			$where = ' WHERE (' . implode( ' OR ', $clauses ) . ')';
		}
		$order = $keys ? ' ORDER BY ' . implode( ',', array_map( array( CSM_Support::class, 'ident' ), $keys ) ) : self::keyless_order( $columns );
		$limit = max( 1, min( 250, $limit ) );
		return $where . $order . ( $keys ? ' LIMIT ' . $limit : ' LIMIT ' . $offset . ',' . $limit );
	}

	/**
	 * List eligible WordPress tables and their recorded sizes.
	 */
	public static function inventory(): array {
		global $wpdb;
		$sql    = $wpdb->prepare( 'SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_TYPE = %s ORDER BY TABLE_NAME', DB_NAME, 'BASE TABLE' );
		$result = array();
		foreach ( self::rows( $sql ) as $row ) {
			// Malcure's disposable scan index contains host-specific paths that can overflow after replacement.
			if ( $row['TABLE_NAME'] === $wpdb->prefix . 'wpmr_scanned_files' ) {
				continue; }
			if ( ! str_starts_with( $row['TABLE_NAME'], $wpdb->prefix ) || str_starts_with( $row['TABLE_NAME'], '_csm_' ) ) {
				continue; }
			$result[] = array(
				'id'     => $row['TABLE_NAME'],
				'name'   => $row['TABLE_NAME'],
				'engine' => $row['ENGINE'],
				'rows'   => (int) $row['TABLE_ROWS'],
				'bytes'  => (int) $row['bytes'],
			);
		}
		return $result;
	}

	/**
	 * Require the selected table names to belong to the eligible WordPress inventory.
	 *
	 * @param array $tables Selected or recorded table names.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function validate( array $tables ): array {
		$allowed = array_column( self::inventory(), null, 'id' );
		$output  = array();
		foreach ( array_unique( $tables ) as $table ) {
			if ( ! isset( $allowed[ $table ] ) ) {
				throw new RuntimeException( 'Unknown database table.' ); }
			if ( ! in_array( strtoupper( $allowed[ $table ]['engine'] ), array( 'INNODB', 'MYISAM', 'MEMORY' ), true ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( $table . ' uses an unsupported database engine: ' . $allowed[ $table ]['engine'] );
			}
			$output[] = $table;
		}
		return $output;
	}

	/**
	 * Collect source URLs and filesystem roots used by replacement rules.
	 */
	public static function identity(): array {
		return array(
			'url'     => site_url(),
			'home'    => home_url(),
			'root'    => ABSPATH,
			'content' => WP_CONTENT_DIR,
		);
	}

	/**
	 * Build the proposed default replacement rules from both site identities.
	 *
	 * @param array $source Source inventory or site identity used for comparison and replacement rules.
	 * @param array $destination Destination inventory or site identity used for comparison and replacements.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function replacement_defaults( array $source, array $destination ): array {
		$rules = array();
		foreach ( array(
			'url'     => 'WordPress URL',
			'home'    => 'Home URL',
			'root'    => 'WordPress directory',
			'content' => 'Content directory',
		) as $id => $label ) {
			if ( ! is_string( $source[ $id ] ?? null ) || ! is_string( $destination[ $id ] ?? null ) ) {
				throw new RuntimeException( 'Update Trickle on both sites to preview all default replacements.' ); }
			$find = $source[ $id ];
			if ( '' === $find ) {
				continue; }
			if ( isset( $rules[ $find ] ) ) {
				$rules[ $find ]['label'] .= ' / ' . $label;
				// Preserve the legacy mapping when site/home URLs share the same search string.
				$rules[ $find ]['replace'] = $destination[ $id ];
			} else {
				$rules[ $find ] = array(
					'kind'    => 'default',
					'id'      => $id,
					'label'   => $label,
					'find'    => $find,
					'replace' => $destination[ $id ],
					'enabled' => true,
				);
			}
		}
		foreach ( array( 'url', 'home' ) as $id ) {
			$from = preg_replace( '#^https?://#i', '//', $source[ $id ] );
			$to   = preg_replace( '#^https?://#i', '//', $destination[ $id ] );
			if ( ! str_starts_with( $from, '//' ) || ! str_starts_with( $to, '//' ) ) {
				continue; }
			foreach ( array(
				'http'     => 'http:' . $from,
				'https'    => 'https:' . $from,
				'relative' => $from,
			) as $variant => $find ) {
				$replace = 'relative' === $variant ? $to : $destination[ $id ];
				if ( ! isset( $rules[ $find ] ) ) {
					$rules[ $find ] = array(
						'kind'    => 'default',
						'id'      => $id . '_' . $variant,
						'label'   => ( 'url' === $id ? 'WordPress URL' : 'Home URL' ) . ' (' . $variant . ')',
						'find'    => $find,
						'replace' => $replace,
						'enabled' => true,
					); }
			}
		}
		return array_values( $rules );
	}

	/**
	 * Validate the configured replacement rules without applying them yet.
	 *
	 * @param array $selection Approved database, component and media selection with transfer policies.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function replacement_selection( array $selection ): array {
		$selection['replace'] = ! array_key_exists( 'replace', $selection ) || ! empty( $selection['replace'] );
		if ( ! array_key_exists( 'replacements', $selection ) ) {
			return $selection; }
		$rules = $selection['replacements'];
		if ( ! is_array( $rules ) || ! array_is_list( $rules ) || count( $rules ) > 100 || strlen( CSM_Support::json( $rules ) ) > 65536 ) {
			throw new RuntimeException( 'Use a list of at most 100 replacement rules, totaling no more than 64 KB.' );
		}
		$selection['replacements'] = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || ! is_string( $rule['find'] ?? null ) || ! is_string( $rule['replace'] ?? null ) || ( array_key_exists( 'enabled', $rule ) && ! is_bool( $rule['enabled'] ) ) ) {
				throw new RuntimeException( 'Each replacement needs find and replace text and an optional boolean enabled value.' );
			}
			$kind = $rule['kind'] ?? 'custom';
			if ( ! in_array( $kind, array( 'default', 'custom' ), true ) ) {
				throw new RuntimeException( 'Invalid replacement rule type.' ); }
			$selection['replacements'][] = array(
				'kind'    => $kind,
				'id'      => 'default' === $kind ? sanitize_key( $rule['id'] ?? '' ) : '',
				'label'   => 'default' === $kind ? sanitize_text_field( $rule['label'] ?? 'Default replacement' ) : '',
				'find'    => $rule['find'],
				'replace' => $rule['replace'],
				'enabled' => $rule['enabled'] ?? true,
			);
		}
		self::rules_to_pairs( $selection['replacements'], $selection['replace'] );
		return $selection;
	}

	/**
	 * Normalize replacement rules and reject conflicting enabled search values.
	 *
	 * @param array $rules Configured replacement rules.
	 * @param bool  $enabled Whether to select enabled rather than disabled replacement rules.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function rules_to_pairs( array $rules, bool $enabled ): array {
		if ( ! $enabled ) {
			return array(); }
		$pairs = array();
		foreach ( $rules as $rule ) {
			if ( ! $rule['enabled'] ) {
				continue; }
			if ( '' === $rule['find'] ) {
				throw new RuntimeException( 'An enabled replacement cannot have empty find text. Disable or remove the empty row.' ); }
			if ( array_key_exists( $rule['find'], $pairs ) && $pairs[ $rule['find'] ] !== $rule['replace'] ) {
				throw new RuntimeException( 'Enabled replacement rules search for the same text with different replacements. Disable one of the conflicting rows.' );
			}
			$pairs[ $rule['find'] ] = $rule['replace'];
		}
		return $pairs;
	}

	/**
	 * Resolve the enabled source-to-destination replacement pairs.
	 *
	 * @param array $source Source inventory or site identity used for comparison and replacement rules.
	 * @param array $destination Destination inventory or site identity used for comparison and replacements.
	 * @param array $selection Approved database, component and media selection with transfer policies.
	 */
	public static function replacement_pairs( array $source, array $destination, array $selection ): array {
		$selection = self::replacement_selection( $selection );
		if ( ! $selection['replace'] ) {
			return array(); }
		return self::rules_to_pairs( $selection['replacements'] ?? self::replacement_defaults( $source, $destination ), $selection['replace'] );
	}

	/**
	 * Build deterministic export ordering for a table without a usable primary key.
	 *
	 * @param array $columns Exported column metadata used for paging or ordering.
	 */
	public static function keyless_order( array $columns ): string {
		// Equal rows may tie; distinct row contents must have stable paging even without an index.
		$values = array_map( static fn( $column )=>'IFNULL(HEX(CAST(' . CSM_Support::ident( $column ) . " AS BINARY)),'NULL')", $columns );
		return " ORDER BY SHA2(CONCAT_WS(','," . implode( ',', $values ) . '),256)';
	}

	/**
	 * Yield a consistent database snapshot as bounded schema and row records.
	 *
	 * @param array $selection Approved database, component and media selection with transfer policies.
	 * @param bool  $chain Whether to include the framed snapshot checksum-chain records.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function stream( array $selection, bool $chain = false ): Generator {
		global $wpdb;
		$tables = self::validate( $selection['tables'] ?? array() );
		yield CSM_Support::json(
			array_merge(
				array(
					'type'           => 'header',
					'version'        => $chain ? 2 : 1,
					'kind'           => 'database',
					'prefix'         => $wpdb->prefix,
					'tables'         => $tables,
					'active_plugins' => CSM_Activation::current(),
					'trickle_plugin' => plugin_basename( CSM_FILE ),
				),
				self::identity()
			)
		);
		$inventory = array_column( self::inventory(), null, 'id' );
		$engines   = array_column( $inventory, 'engine', 'id' );
		$locked    = array_values( array_filter( $tables, static fn( $table ) => strtoupper( $engines[ $table ] ) !== 'INNODB' ) );
		$reader    = $locked ? new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) : $wpdb;
		$hash      = $chain ? '' : hash_init( 'sha256' );
		$rows      = 0;
		try {
			if ( $locked ) {
				// Lock only nontransactional tables; InnoDB writes continue during its snapshot.
				$reader->suppress_errors( true );
				$reader->query( 'SET SESSION lock_wait_timeout=5' );
				if ( $reader->query( 'LOCK TABLES ' . implode( ', ', array_map( static fn( $table ) => CSM_Support::ident( $table ) . ' READ', $locked ) ) ) === false ) {
					throw new RuntimeException( 'Cannot safely snapshot non-InnoDB tables. Check source LOCK TABLES permission and whether a table is busy.' );
				}
			}
			CSM_Support::query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
			CSM_Support::query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' );
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Detect a reconnected MySQL session before continuing a supposedly consistent snapshot.
			$transaction_connection = mysqli_thread_id( $wpdb->dbh );
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Detect a reconnected MySQL session before continuing a supposedly consistent snapshot.
			$locked_connection = mysqli_thread_id( $reader->dbh );
			foreach ( $tables as $table ) {
				$table_reader = in_array( $table, $locked, true ) ? $reader : $wpdb;
				CSM_Support::check_source_budget();
				CSM_Progress::update(
					array(
						'phase'     => 'Exporting table',
						'component' => $table,
						'count'     => $rows,
						'total'     => null,
						'unit'      => 'rows',
						'bytes'     => 0,
					)
				);
				$quoted = CSM_Support::ident( $table );
				$ddl    = self::rows( 'SHOW CREATE TABLE ' . $quoted, ARRAY_N, $table_reader )[0] ?? null;
				if ( ! $ddl ) {
					throw new RuntimeException( 'Cannot read table schema.' ); }
				if ( self::schema_engine( $ddl[1] ) !== strtoupper( $engines[ $table ] ) ) {
					throw new RuntimeException( 'Source table engine changed during preparation. Prepare again.' ); }
				$columns      = self::rows( 'SHOW COLUMNS FROM ' . $quoted, ARRAY_A, $table_reader );
				$columns      = array_values( array_filter( $columns, fn( $column ) => ! str_contains( $column['Extra'], 'GENERATED' ) ) );
				$names        = array_column( $columns, 'Field' );
				$text_columns = array_column( array_filter( $columns, fn( $column ) => (bool) preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|enum|set|json)\b/i', $column['Type'] ) ), 'Field' );
				$line         = CSM_Support::json(
					array(
						'type'         => 'table',
						'name'         => $table,
						'schema'       => $ddl[1],
						'columns'      => $names,
						'text_columns' => $text_columns,
					)
				);
				if ( $chain ) {
					$hash = CSM_Package::chain( $hash, $line );
				} else {
					hash_update( $hash, $line );
				} yield $line;
				$keys   = self::primary_keys( $table, $table_reader );
				$last   = null;
				$offset = 0;
				// Aim for 1 MiB per query using recorded average row size; large outliers can still need smaller pages.
				$average = max( 1, $inventory[ $table ]['bytes'] / max( 1, $inventory[ $table ]['rows'] ) );
				$limit   = max( 1, min( $table === $wpdb->options ? 25 : 250, (int) floor( 1048576 / $average ) ) );
				// Migration checkpoints and WP Migrate recent history belong to their source site.
				$exclude = $table === $wpdb->options ? $wpdb->prepare( 'BINARY `option_name` NOT LIKE %s AND BINARY `option_name` NOT LIKE %s AND BINARY `option_name` <> %s', $wpdb->esc_like( '_csm_' ) . '%', $wpdb->esc_like( 'wpmdb_state_' ) . '%', 'wpmdb_recent_migrations' ) : '';
				do {
					CSM_Support::check_source_budget();
					$page = self::page_sql( $keys, $last, $offset, $names, $limit );
					if ( '' !== $exclude ) {
						$page = str_starts_with( $page, ' WHERE ' ) ? ' WHERE ' . $exclude . ' AND ' . substr( $page, 7 ) : ' WHERE ' . $exclude . $page;
					}
					try {
						$batch = self::rows( 'SELECT ' . implode( ',', array_map( array( CSM_Support::class, 'ident' ), $names ) ) . ' FROM ' . $quoted . $page, ARRAY_A, $table_reader );
					} catch ( RuntimeException $e ) {
						if ( $limit <= 1 || ! str_contains( $table_reader->last_error, 'max_statement_time exceeded' ) ) {
							throw $e; }
						$limit = max( 1, intdiv( $limit, 2 ) );
						continue;
					}
					// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Detect a reconnected MySQL session before continuing a supposedly consistent snapshot.
					if ( mysqli_thread_id( $table_reader->dbh ) !== ( $table_reader === $wpdb ? $transaction_connection : $locked_connection ) ) {
						throw new RuntimeException( 'Source database reconnected during snapshot. Prepare again.' ); }
					foreach ( $batch as $row ) {
						CSM_Support::check_source_budget();
						$last    = $row;
						$encoded = array();
						foreach ( $row as $name => $value ) {
							// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding preserves binary bytes; decoded input is validated before use.
							$encoded[] = null === $value ? null : base64_encode( (string) $value ); }
						$line = CSM_Support::json(
							array(
								'type'   => 'row',
								'values' => $encoded,
							)
						);
						if ( strlen( $line ) >= 32 * 1024 * 1024 ) {
							throw new RuntimeException( 'A database row exceeds the 32 MB stream record limit.' ); }
						if ( $chain ) {
							$hash = CSM_Package::chain( $hash, $line );
						} else {
							hash_update( $hash, $line );
						} yield $line;
						++$rows;
						CSM_Progress::update( array( 'count' => $rows ) );
					}
					$offset += count( $batch );
					// phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- Each fetched page replaces this batch; its size determines whether another page is needed.
					if ( count( $batch ) < $limit ) {
						break; }
				} while ( true );
				$line = CSM_Support::json( array( 'type' => 'table-end' ) );
				if ( $chain ) {
					$hash = CSM_Package::chain( $hash, $line );
				} else {
					hash_update( $hash, $line );
				} yield $line;
			}
			yield CSM_Support::json(
				array(
					'type'   => 'end',
					'rows'   => $rows,
					'sha256' => ( $chain ? $hash : hash_final( $hash ) ),
				)
			);
		} finally {
			try {
				CSM_Support::query( 'ROLLBACK' ); } finally {
				if ( $locked ) {
					$reader->query( 'UNLOCK TABLES' );
					$reader->close(); }
				}
		}
	}

	/**
	 * Read the storage engine specified by an exported table schema.
	 *
	 * @param string $ddl Exported CREATE TABLE statement subject to schema validation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function schema_engine( string $ddl ): string {
		if ( ! preg_match( '/\bENGINE=(InnoDB|MyISAM|MEMORY)\b/i', $ddl, $match ) ) {
			throw new RuntimeException( 'Unsupported database engine.' ); }
		return strtoupper( $match[1] );
	}

	/** Rebind only SHOW CREATE TABLE's ordinary, same-database foreign keys.
	 *
	 * @param string $ddl Exported CREATE TABLE statement subject to schema validation.
	 * @param array  $mapping Source table names mapped to private staging table names.
	 * @param string $salt Per-transfer constraint-name salt.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function foreign_schema( string $ddl, array $mapping, string $salt ): array {
		$keys  = array();
		$lines = array();
		foreach ( explode( "\n", $ddl ) as $line ) {
			if ( ! preg_match( '/^\s*CONSTRAINT\s+`([^`]+)`\s+FOREIGN KEY\b/', $line ) ) {
				$lines[] = $line;
				continue; }
			$columns = '`[a-zA-Z0-9_$-]{1,64}`(?:,\s*`[a-zA-Z0-9_$-]{1,64}`)*';
			$action  = '(?:RESTRICT|CASCADE|SET NULL|NO ACTION)';
			if ( ! preg_match( '/^\s*CONSTRAINT `([^`]+)` FOREIGN KEY \((' . $columns . ')\) REFERENCES `([a-zA-Z0-9_$-]{1,64})` \((' . $columns . ')\)((?: ON (?:DELETE|UPDATE) ' . $action . ')*)[,]?$/D', $line, $match ) ) {
				throw new RuntimeException( 'Unsupported foreign-key definition.' );
			}
			if ( ! isset( $mapping[ $match[3] ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Include the related table in this transfer: ' . $match[3] ); }
			$name   = '_csm_fk_' . substr( hash( 'sha256', $salt . $match[1] ), 0, 40 );
			$keys[] = 'CONSTRAINT ' . CSM_Support::ident( $name ) . ' FOREIGN KEY (' . $match[2] . ') REFERENCES ' . CSM_Support::ident( $mapping[ $match[3] ] ) . ' (' . $match[4] . ')' . $match[5];
		}
		$ddl = preg_replace( '/,(\s*\) ENGINE=)/', '$1', implode( "\n", $lines ) );
		return array( $ddl, $keys );
	}

	/**
	 * Map source table names to bounded private destination staging names.
	 *
	 * @param array  $tables Selected or recorded table names.
	 * @param string $id Transfer identifier.
	 */
	private static function stage_mapping( array $tables, string $id ): array {
		$mapping = array();
		foreach ( $tables as $index => $name ) {
			$mapping[ $name ] = '_csm_' . substr( $id, 0, 10 ) . '_' . $index; }
		return $mapping;
	}

	/**
	 * Create staged primary-key metadata after row import.
	 *
	 * @param string $table Validated table name.
	 * @param array  $keys Ordered primary-key column names.
	 */
	public static function attach_keys( string $table, array $keys ): void {
		foreach ( $keys as $key ) {
			$schema = self::rows( 'SHOW CREATE TABLE ' . CSM_Support::ident( $table ), ARRAY_N )[0][1];
			$name   = substr( $key, 0, strpos( $key, ' FOREIGN KEY' ) );
			if ( ! str_contains( $schema, $name ) ) {
				CSM_Support::query( 'ALTER TABLE ' . CSM_Support::ident( $table ) . ' ADD ' . $key ); }
		}
	}

	/**
	 * Drop recorded private staging tables using validated identifiers.
	 *
	 * @param array $tables Selected or recorded table names.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function drop_private_tables( array $tables ): void {
		global $wpdb;
		foreach ( $tables as $table ) {
			if ( ! preg_match( '/^_csm_[a-zA-Z0-9_$-]+$/D', $table ) ) {
				throw new RuntimeException( 'Invalid private database table.' ); }
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session state and staged-table operations use validated identifiers and prepared option values; caching is unsafe.
		$checks = (int) $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' );
		CSM_Support::query( 'SET SESSION FOREIGN_KEY_CHECKS=0' );
		try {
			foreach ( $tables as $table ) {
				CSM_Support::query( 'DROP TABLE IF EXISTS ' . CSM_Support::ident( $table ) ); }
		} finally {
			CSM_Support::query( 'SET SESSION FOREIGN_KEY_CHECKS=' . $checks ); }
	}

	/**
	 * Remap only WordPress role and per-site usermeta keys tied to the source table prefix.
	 *
	 * @param string $value Value to encode or transform.
	 * @param string $column Source column name whose WordPress identity value may need remapping.
	 * @param string $table Validated table name.
	 * @param string $prefix Source WordPress table prefix.
	 */
	private static function prefix_key( string $value, string $column, string $table, string $prefix ): string {
		global $wpdb;
		// Plugin option names can begin with wp_ without being tied to the site's table prefix.
		$roles       = 'option_name' === $column && $table === $prefix . 'options' && $value === $prefix . 'user_roles';
		$user_option = 'meta_key' === $column && $table === $prefix . 'usermeta' && str_starts_with( $value, $prefix );
		return $prefix !== $wpdb->prefix && ( $roles || $user_option ) ? $wpdb->prefix . substr( $value, strlen( $prefix ) ) : $value;
	}

	/**
	 * Import a complete database record stream into private staging tables.
	 *
	 * @param resource $fp Caller-owned stream handle positioned at the next record or write offset.
	 * @param array    &$job Destination job and its durable staging or recovery state.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function stage( $fp, array &$job ): void {
		global $wpdb;
		$header = CSM_Support::line( $fp );
		if ( ( $header['type'] ?? '' ) !== 'header' || ( $header['version'] ?? 0 ) !== 1 || ( $header['kind'] ?? '' ) !== 'database' ) {
			throw new RuntimeException( 'Invalid database stream header.' ); }
		CSM_Activation::source( $job, $header );
		$prefix = $header['prefix'];
		if ( ! $prefix || ! is_array( $header['tables'] ) || $header['tables'] !== $job['selection']['tables'] ) {
			throw new RuntimeException( 'Database stream does not match the selected tables.' ); }
		$job['database'] = array();
		CSM_Jobs::save( $job );
		$hash    = hash_init( 'sha256' );
		$rows    = 0;
		$current = null;
		$columns = array();
		$seen    = array();
		$pairs   = self::replacement_pairs( $header, self::identity(), $job['selection'] );
		while ( true ) {
			$record = CSM_Support::line( $fp );
			if ( ( $record['type'] ?? '' ) === 'end' ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read a bounded block from the current native stream offset.
				if ( $current || $rows !== $record['rows'] || ! hash_equals( hash_final( $hash ), $record['sha256'] ) || $seen !== $header['tables'] || fread( $fp, 1 ) !== '' ) {
					throw new RuntimeException( 'Database stream is incomplete or checksum failed.' );
				}
				$job['rows'] = $rows;
				return;
			}
			hash_update( $hash, CSM_Support::json( $record ) );
			if ( 'table' === $record['type'] ) {
				if ( $current || ! in_array( $record['name'], $header['tables'], true ) || in_array( $record['name'], $seen, true ) || ! str_starts_with( $record['name'], $prefix ) ) {
					throw new RuntimeException( 'Unexpected table.' ); }
				$seen[] = $record['name'];
				CSM_Progress::update(
					array(
						'phase'     => 'Receiving and verifying table',
						'component' => $record['name'],
						'count'     => $rows,
						'total'     => null,
						'unit'      => 'rows',
						'bytes'     => 0,
					)
				);
				$suffix  = substr( $record['name'], strlen( $prefix ) );
				$target  = $wpdb->prefix . $suffix;
				$current = '_csm_' . substr( $job['id'], 0, 10 ) . '_' . count( $job['database'] );
				$backup  = $current . '_old';
				CSM_Support::ident( $target );
				[$ddl, $foreign_keys] = self::foreign_schema( $record['schema'], self::stage_mapping( $header['tables'], $job['id'] ), $job['id'] . $record['name'] );
				// A signed peer can send data, not arbitrary executable SQL.
				if ( preg_match( '/;|\b(FOREIGN KEY|DATA DIRECTORY|INDEX DIRECTORY|TABLESPACE|CONNECTION|SELECT|INSERT|DROP)\b/i', $ddl ) || ! preg_match( '/\bENGINE=(?:InnoDB|MyISAM|MEMORY)\b/i', $ddl ) || ! str_starts_with( $ddl, 'CREATE TABLE ' . CSM_Support::ident( $record['name'] ) . ' (' ) ) {
					throw new RuntimeException( 'Unsupported or unsafe table schema.' );
				}
				$columns      = $record['columns'];
				$text_columns = $record['text_columns'] ?? array();
				foreach ( $columns as $column ) {
					CSM_Support::ident( $column ); }
				$job['database'][] = array(
					'target'       => $target,
					'stage'        => $current,
					'backup'       => $backup,
					'engine'       => self::schema_engine( $ddl ),
					'foreign_keys' => $foreign_keys,
				);
				CSM_Jobs::save( $job );
				$ddl = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . CSM_Support::ident( $current ), $ddl, 1 );
				CSM_Support::query( preg_replace( '/\bENGINE=(?:InnoDB|MyISAM|MEMORY)\b/i', 'ENGINE=InnoDB', $ddl, 1 ) );
			} elseif ( 'row' === $record['type'] && $current ) {
				if ( count( $record['values'] ) !== count( $columns ) ) {
					throw new RuntimeException( 'Invalid database row.' ); }
				$values = array();
				foreach ( $record['values'] as $index => $value ) {
					if ( null === $value ) {
						$values[] = 'NULL';
						continue; }
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Protocol encoding preserves binary bytes; decoded input is validated before use.
					$decoded = base64_decode( $value, true );
					if ( false === $decoded ) {
						throw new RuntimeException( 'Invalid row encoding.' ); }
					if ( in_array( $columns[ $index ], $text_columns, true ) ) {
						$decoded = self::replace_cell( $decoded, $pairs, end( $seen ), $columns[ $index ], $columns, $record['values'], $job['id'], $rows + 1, $job['selection'] ); }
					$decoded = self::prefix_key( $decoded, $columns[ $index ], end( $seen ), $prefix );
					// Hex literals become numbers in MySQL numeric columns; UNHEX returns the original bytes.
					$values[] = "UNHEX('" . bin2hex( $decoded ) . "')";
				}
				CSM_Support::query( 'INSERT INTO ' . CSM_Support::ident( $current ) . ' (' . implode( ',', array_map( array( CSM_Support::class, 'ident' ), $columns ) ) . ') VALUES (' . implode( ',', $values ) . ')' );
				++$rows;
				CSM_Progress::update( array( 'count' => $rows ) );
			} elseif ( 'table-end' === $record['type'] && $current ) {
				$current = null;
			} else {
				throw new RuntimeException( 'Unexpected database record.' ); }
		}
	}

	/**
	 * Replace one text cell, recording only failure metadata before rethrowing.
	 *
	 * @param string $value Decoded cell bytes, never written to diagnostics.
	 * @param array  $pairs Replacement pairs.
	 * @param string $table Source table name.
	 * @param string $column Source column name.
	 * @param array  $columns Ordered source columns.
	 * @param array  $values Base64-encoded source row.
	 * @param string $id Transfer identifier.
	 * @param int    $row One-based aggregate stream row number.
	 * @param array  $selection Approved destination selection with optional media filename mappings.
	 * @return string Rewritten cell bytes.
	 * @throws RuntimeException If replacement fails; the original error is preserved.
	 */
	private static function replace_cell( string $value, array $pairs, string $table, string $column, array $columns, array $values, string $id, int $row, array $selection = array() ): string {
		try {
			if ( ! empty( $selection['media_paths'] ) ) {
				$value = CSM_Media_Paths::replace_cell( $value, $selection, $column, $columns, $values );
			}
			return CSM_Support::replace( $value, $pairs );
		} catch ( RuntimeException $error ) {
			$context = array(
				'transfer_id'       => $id,
				'component'         => $table,
				'column'            => $column,
				'row_number'        => $row,
				'bytes'             => strlen( $value ),
				'value_fingerprint' => substr( hash( 'sha256', $value ), 0, 16 ),
				'error'             => $error->getMessage(),
			);
			foreach ( $columns as $index => $name ) {
				if ( ! in_array( $name, array( 'option_name', 'option_id', 'ID', 'meta_id', 'umeta_id', 'comment_ID', 'term_id', 'term_taxonomy_id', 'link_id' ), true ) || null === ( $values[ $index ] ?? null ) ) {
					continue; }
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode only bounded record locators; never log cell contents.
				$locator = strlen( $values[ $index ] ) <= 1024 ? base64_decode( $values[ $index ], true ) : false;
				if ( false !== $locator && ( 'option_name' === $name ? preg_match( '/^[a-zA-Z0-9_.:-]{1,191}$/D', $locator ) : ctype_digit( $locator ) ) ) {
					$context[ 'option_name' === $name ? 'option_name' : 'record_id' ] = $locator; }
			}
			CSM_Log::write( 'error', 'Database replacement failed', $context );
			throw $error;
		}
	}

	/**
	 * Advance bounded database staging with durable row and table checkpoints.
	 *
	 * @param resource $fp Caller-owned stream handle positioned at the next record or write offset.
	 * @param array    &$job Destination job and its durable staging or recovery state.
	 * @param bool     $continuing Whether to preserve the current work-step deadline.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 * @throws Throwable If underlying migration work fails and its original error is rethrown.
	 */
	public static function stage_step( $fp, array &$job, bool $continuing = false ): bool {
		global $wpdb;
		$state = $job['imports']['database'] ?? null;
		if ( ! $state ) {
			$header = CSM_Support::line( $fp );
			if ( ( $header['type'] ?? '' ) !== 'header' || ( $header['version'] ?? 0 ) !== 2 || ( $header['kind'] ?? '' ) !== 'database' || empty( $header['prefix'] ) || ( $header['tables'] ?? null ) !== $job['selection']['tables'] ) {
				throw new RuntimeException( 'Invalid database stream header.' ); }
			CSM_Activation::source( $job, $header );
			$state           = array(
				'header'       => $header,
				'offset'       => ftell( $fp ),
				'hash'         => '',
				'rows'         => 0,
				'current'      => null,
				'columns'      => array(),
				'text_columns' => array(),
				'seen'         => array(),
			);
			$job['database'] = array();
		}
		$prefix = $state['header']['prefix'];
		$pairs  = self::replacement_pairs( $state['header'], self::identity(), $job['selection'] );
		if ( fseek( $fp, $state['offset'] ) !== 0 ) {
			throw new RuntimeException( 'Cannot resume table import.' ); }
		CSM_Support::step( 8, $continuing );
		$transaction   = false;
		$pending       = array();
		$pending_bytes = 0;
		$insert        = '';
		$packet        = (int) self::rows( 'SELECT @@max_allowed_packet AS packet' )[0]['packet'];
		$batch_limit   = max( 1, min( 1048576, $packet - 1024 ) );
		$flush         = static function () use ( &$pending, &$pending_bytes, &$insert ): void {
			if ( ! $pending ) {
				return; }
			CSM_Timing::measure( 'database.insert', static fn()=>CSM_Support::query( $insert . implode( ',', $pending ) ) );
			$pending       = array();
			$pending_bytes = 0;
		};
		$checkpoint    = static function () use ( &$job, &$state, &$transaction, $fp, $flush, &$insert ): void {
			// Rows and their cursor commit together, including a partial final batch.
			$flush();
			$insert                     = '';
			$state['offset']            = ftell( $fp );
			$job['imports']['database'] = $state;
			$job['rows']                = $state['rows'];
			if ( $transaction ) {
				CSM_Jobs::save_transactional( $job );
				CSM_Support::query( 'COMMIT' );
				wp_cache_delete( '_csm_job_' . $job['id'], 'options' );
				$transaction = false;
			} else {
				CSM_Jobs::save( $job ); }
		};
		try {
			do {
				CSM_Support::check_cancel();
				$record = CSM_Support::line( $fp );
				$type   = $record['type'] ?? '';
				if ( 'end' === $type ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read a bounded block from the current native stream offset.
					if ( $state['current'] || $state['rows'] !== $record['rows'] || ! hash_equals( $state['hash'], $record['sha256'] ) || $state['seen'] !== $state['header']['tables'] || fread( $fp, 1 ) !== '' ) {
						throw new RuntimeException( 'Database stream is incomplete or checksum failed.' ); }
					$checkpoint();
					unset( $job['imports']['database'] );
					$job['rows'] = $state['rows'];
					CSM_Jobs::save( $job );
					return true;
				}
				$state['hash'] = CSM_Package::chain( $state['hash'], CSM_Support::json( $record ) );
				if ( 'table' === $type ) {
					if ( $state['current'] || ! in_array( $record['name'], $state['header']['tables'], true ) || in_array( $record['name'], $state['seen'], true ) || ! str_starts_with( $record['name'], $prefix ) ) {
						throw new RuntimeException( 'Unexpected table.' ); }
					if ( $transaction ) {
						throw new RuntimeException( 'Unexpected table transaction.' ); }
					$target = $wpdb->prefix . substr( $record['name'], strlen( $prefix ) );
					CSM_Support::ident( $target );
					$index                = count( $state['seen'] );
					$current              = '_csm_' . substr( $job['id'], 0, 10 ) . '_' . $index;
					$backup               = $current . '_old';
					[$ddl, $foreign_keys] = self::foreign_schema( $record['schema'], self::stage_mapping( $state['header']['tables'], $job['id'] ), $job['id'] . $record['name'] );
					if ( preg_match( '/;|\b(FOREIGN KEY|DATA DIRECTORY|INDEX DIRECTORY|TABLESPACE|CONNECTION|SELECT|INSERT|DROP)\b/i', $ddl ) || ! preg_match( '/\bENGINE=(?:InnoDB|MyISAM|MEMORY)\b/i', $ddl ) || ! str_starts_with( $ddl, 'CREATE TABLE ' . CSM_Support::ident( $record['name'] ) . ' (' ) ) {
						throw new RuntimeException( 'Unsupported or unsafe table schema.' ); }
					foreach ( $record['columns'] as $column ) {
						CSM_Support::ident( $column ); }
					// Register orphan cleanup before DDL; replaying this record safely recreates only the private stage table.
					$job['database'][ $index ] = array(
						'target'       => $target,
						'stage'        => $current,
						'backup'       => $backup,
						'engine'       => self::schema_engine( $ddl ),
						'foreign_keys' => $foreign_keys,
					);
					CSM_Jobs::save( $job );
					CSM_Support::query( 'DROP TABLE IF EXISTS ' . CSM_Support::ident( $current ) );
					CSM_Support::query( preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . CSM_Support::ident( $current ), preg_replace( '/\bENGINE=(?:InnoDB|MyISAM|MEMORY)\b/i', 'ENGINE=InnoDB', $ddl, 1 ), 1 ) );
					$state['seen'][]       = $record['name'];
					$state['current']      = $current;
					$state['columns']      = $record['columns'];
					$state['text_columns'] = $record['text_columns'] ?? array();
					$checkpoint();
				} elseif ( 'row' === $type && $state['current'] ) {
					if ( count( $record['values'] ) !== count( $state['columns'] ) ) {
						throw new RuntimeException( 'Invalid database row.' ); }
					if ( ! $transaction ) {
						CSM_Support::query( 'START TRANSACTION' );
						$transaction = true; }
					$values = array();
					foreach ( $record['values'] as $i => $value ) {
						if ( null === $value ) {
							$values[] = 'NULL';
							continue; }
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Protocol encoding preserves binary bytes; decoded input is validated before use.
						$decoded = base64_decode( $value, true );
						if ( false === $decoded ) {
							throw new RuntimeException( 'Invalid row encoding.' ); }
						if ( in_array( $state['columns'][ $i ], $state['text_columns'], true ) ) {
							$decoded = self::replace_cell( $decoded, $pairs, end( $state['seen'] ), $state['columns'][ $i ], $state['columns'], $record['values'], $job['id'], $state['rows'] + 1, $job['selection'] ); }
						$decoded  = self::prefix_key( $decoded, $state['columns'][ $i ], end( $state['seen'] ), $prefix );
						$values[] = "UNHEX('" . bin2hex( $decoded ) . "')";
					}
					if ( '' === $insert ) {
						$insert = 'INSERT INTO ' . CSM_Support::ident( $state['current'] ) . ' (' . implode( ',', array_map( array( CSM_Support::class, 'ident' ), $state['columns'] ) ) . ') VALUES '; }
					$row = '(' . implode( ',', $values ) . ')';
					if ( $pending && strlen( $insert ) + $pending_bytes + strlen( $row ) + 1 > $batch_limit ) {
						$flush(); }
					$pending[]      = $row;
					$pending_bytes += strlen( $row ) + 1;
					if ( count( $pending ) >= 250 || strlen( $insert ) + $pending_bytes >= $batch_limit ) {
						$flush(); }
					++$state['rows'];
					CSM_Progress::update(
						array(
							'phase'     => 'Staging table',
							'component' => end( $state['seen'] ),
							'count'     => $state['rows'],
							'total'     => null,
							'unit'      => 'rows',
						)
					);
					if ( 0 === $state['rows'] % 250 ) {
						$checkpoint(); }
				} elseif ( 'table-end' === $type && $state['current'] ) {
					$state['current'] = null;
					$checkpoint(); } else {
					throw new RuntimeException( 'Unexpected database record.' ); }
			} while ( ! CSM_Support::due() );
			$checkpoint();
			return false;
		} catch ( Throwable $error ) {
			if ( $transaction ) {
				CSM_Support::query( 'ROLLBACK' );
			} throw $error; }
	}

	private const POST_CRON_HOOKS = array( 'upgrader_scheduled_cleanup', 'publish_future_post' );

	/**
	 * Remove core publication and temporary-upload cleanup hooks from a cron snapshot.
	 *
	 * @param array $cron Cron snapshot whose unrelated scheduled events must be retained.
	 */
	private static function without_post_cron( array $cron ): array {
		foreach ( $cron as $time => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue; }
			foreach ( self::POST_CRON_HOOKS as $hook ) {
				unset( $hooks[ $hook ] ); }
			if ( $hooks ) {
				$cron[ $time ] = $hooks;
			} else {
				unset( $cron[ $time ] ); }
		}
		return $cron;
	}

	/**
	 * Rebuild future publication hooks from staged posts while retaining unrelated cron jobs.
	 *
	 * @param array $job Destination job and its durable staging or recovery state.
	 * @param array $cron Cron snapshot whose unrelated scheduled events must be retained.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function post_cron( array $job, array $cron ): array {
		global $wpdb;
		$cron = self::without_post_cron( $cron );
		foreach ( $job['database'] as $table ) {
			if ( $table['target'] !== $wpdb->posts ) {
				continue; }
			foreach ( self::rows( 'SELECT ID, post_date_gmt FROM ' . CSM_Support::ident( $table['stage'] ) . " WHERE post_status='future'" ) as $post ) {
				$id   = (int) $post['ID'];
				$time = strtotime( $post['post_date_gmt'] . ' UTC' );
				if ( $id < 1 || false === $time || $time < 1 ) {
					throw new RuntimeException( 'A scheduled source post has an invalid ID or publication date.' ); }
				$args = array( $id );
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress cron identifies events by md5(serialize(args)); retain the core key format.
				$cron[ $time ]['publish_future_post'][ md5( serialize( $args ) ) ] = array(
					'schedule' => false,
					'args'     => $args,
				);
			}
		}
		$cron['version'] = 2;
		uksort( $cron, 'strnatcasecmp' );
		return $cron;
	}

	/**
	 * Publish verified staging tables while retaining database recovery state.
	 *
	 * @param array &$job Destination job and its durable staging or recovery state.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function replace_tables( array &$job ): void {
		global $wpdb;
		$targets   = array_column( $job['database'], 'target' );
		$relations = self::rows( $wpdb->prepare( 'SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=%s AND REFERENCED_TABLE_SCHEMA=%s AND REFERENCED_TABLE_NAME IS NOT NULL', DB_NAME, DB_NAME ) );
		foreach ( $relations as $relation ) {
			if ( in_array( $relation['TABLE_NAME'], $targets, true ) !== in_array( $relation['REFERENCED_TABLE_NAME'], $targets, true ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Include both related destination tables: ' . $relation['TABLE_NAME'] . ' and ' . $relation['REFERENCED_TABLE_NAME'] );
			}
		}
		foreach ( $job['database'] as $table ) {
			self::attach_keys( $table['stage'], $table['foreign_keys'] ?? array() ); }
		$renames = array();
		foreach ( $job['database'] as &$table ) {
			CSM_Progress::update(
				array(
					'phase'     => 'Preparing table replacement',
					'component' => $table['target'],
					'count'     => 0,
					'total'     => count( $job['database'] ),
					'unit'      => 'tables',
				)
			);
			if ( isset( $table['engine'] ) && 'INNODB' !== $table['engine'] ) {
				if ( ! in_array( $table['engine'], array( 'MYISAM', 'MEMORY' ), true ) ) {
					throw new RuntimeException( 'Invalid destination table engine.' ); }
				CSM_Support::query( 'ALTER TABLE ' . CSM_Support::ident( $table['stage'] ) . ' ENGINE=' . $table['engine'] );
			}
			$exists           = self::table_exists( $table['target'] );
			$table['existed'] = $exists;
			if ( $exists ) {
				$table['backup_engine'] = self::schema_engine( self::rows( 'SHOW CREATE TABLE ' . CSM_Support::ident( $table['target'] ), ARRAY_N )[0][1] ); }
			if ( $exists ) {
				$renames[] = CSM_Support::ident( $table['target'] ) . ' TO ' . CSM_Support::ident( $table['backup'] ); }
			$renames[] = CSM_Support::ident( $table['stage'] ) . ' TO ' . CSM_Support::ident( $table['target'] );
		}
		unset( $table );
		// Options swaps retain the original cron in their backup; posts-only swaps need a journal.
		if ( in_array( $wpdb->posts, $targets, true ) && ! in_array( $wpdb->options, $targets, true ) && ! array_key_exists( 'post_cron_before', $job ) ) {
			$job['post_cron_before'] = array();
			foreach ( get_option( 'cron', array() ) as $time => $hooks ) {
				if ( ! is_array( $hooks ) ) {
					continue; }
				$saved = array_intersect_key( $hooks, array_flip( self::POST_CRON_HOOKS ) );
				if ( $saved ) {
					$job['post_cron_before'][ $time ] = $saved; }
			}
		}
		CSM_Jobs::save( $job );
		self::preserve_options( $job );
		if ( array_key_exists( 'post_cron_before', $job ) ) {
			$before = get_option( 'cron', array() );
			$after  = self::post_cron( $job, $before );
			if ( $after !== $before && ! update_option( 'cron', $after, false ) ) {
				throw new RuntimeException( 'Cannot update post-specific WordPress cron events.' ); }
		}
		if ( $renames ) {
			CSM_Progress::update(
				array(
					'phase'     => 'Replacing database tables atomically',
					'component' => implode( ', ', array_column( $job['database'], 'target' ) ),
				),
				true
			); }
		if ( $renames ) {
			CSM_Support::query( 'RENAME TABLE ' . implode( ', ', $renames ) );
			foreach ( $job['database'] as $table ) {
				if ( ! empty( $table['existed'] ) && ( $table['backup_engine'] ?? 'INNODB' ) !== 'INNODB' ) {
					CSM_Support::query( 'ALTER TABLE ' . CSM_Support::ident( $table['backup'] ) . ' ENGINE=InnoDB' );
				}
			}
			CSM_Progress::update( array( 'count' => count( $job['database'] ) ), true );
		}
		wp_cache_flush();
	}

	/**
	 * Restore recorded original tables after an interrupted or reverted migration.
	 *
	 * @param array $job Destination job and its durable staging or recovery state.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function restore_tables( array $job ): void {
		foreach ( $job['database'] as $table ) {
			if ( ! empty( $table['restore_foreign_keys'] ) && self::table_exists( $table['backup'] ) ) {
				self::attach_keys( $table['backup'], $table['restore_foreign_keys'] ); }
		}
		$renames = array();
		foreach ( $job['database'] as $table ) {
			CSM_Progress::update(
				array(
					'phase'     => 'Restoring table',
					'component' => $table['target'],
				)
			);
			$backup_exists = self::table_exists( $table['backup'] );
			$stage_exists  = self::table_exists( $table['stage'] );
			if ( $backup_exists ) {
				if ( isset( $table['backup_engine'] ) && 'INNODB' !== $table['backup_engine'] ) {
					if ( ! in_array( $table['backup_engine'], array( 'MYISAM', 'MEMORY' ), true ) ) {
						throw new RuntimeException( 'Invalid backup table engine.' ); }
					CSM_Support::query( 'ALTER TABLE ' . CSM_Support::ident( $table['backup'] ) . ' ENGINE=' . $table['backup_engine'] );
				}
				self::preserve_options(
					array(
						'database' => array(
							array(
								'target' => $table['target'],
								'stage'  => $table['backup'],
							),
						),
					),
					true
				);
				if ( self::table_exists( $table['target'] ) ) {
					$renames[] = CSM_Support::ident( $table['target'] ) . ' TO ' . CSM_Support::ident( $table['stage'] ); }
				$renames[] = CSM_Support::ident( $table['backup'] ) . ' TO ' . CSM_Support::ident( $table['target'] );
			} elseif ( ! $stage_exists && isset( $table['existed'] ) && ! $table['existed'] ) {
				CSM_Support::query( 'DROP TABLE IF EXISTS ' . CSM_Support::ident( $table['target'] ) );
			}
		}
		if ( $renames ) {
			CSM_Support::query( 'RENAME TABLE ' . implode( ', ', $renames ) ); }
		wp_cache_flush();
		if ( array_key_exists( 'post_cron_before', $job ) ) {
			$before = get_option( 'cron', array() );
			$after  = self::without_post_cron( $before );
			foreach ( $job['post_cron_before'] as $time => $hooks ) {
				$after[ $time ] = ( $after[ $time ] ?? array() ) + $hooks; }
			uksort( $after, 'strnatcasecmp' );
			if ( $after !== $before && ! update_option( 'cron', $after, false ) ) {
				throw new RuntimeException( 'Cannot restore post-specific WordPress cron events.' ); }
		}
	}

	/**
	 * Preserve destination identity, connection and selected operational options.
	 *
	 * @param array $job Destination job and its durable staging or recovery state.
	 * @param bool  $connection_only Whether to retain only connection-specific options.
	 */
	public static function preserve_options( array $job, bool $connection_only = false ): void {
		global $wpdb;
		foreach ( $job['database'] ?? array() as $table ) {
			if ( $table['target'] !== $wpdb->options ) {
				continue; }
			$staged = CSM_Support::ident( $table['stage'] );
			// Preserve destination settings during table swap; activation is applied separately before the health check.
			$names = $connection_only ? array() : array( 'siteurl', 'home', 'active_plugins', 'cron', 'blog_public', 'upload_path', 'upload_url_path' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Session state and staged-table operations use validated identifiers and prepared option values; caching is unsafe.
			CSM_Support::query( $wpdb->prepare( 'DELETE FROM ' . $staged . ' WHERE option_name LIKE %s', $wpdb->esc_like( '_csm_' ) . '%' ) );
			foreach ( $names as $name ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Session state and staged-table operations use validated identifiers and prepared option values; caching is unsafe.
				CSM_Support::query( $wpdb->prepare( 'DELETE FROM ' . $staged . ' WHERE option_name = %s', $name ) ); }
			$where = 'option_name LIKE ' . $wpdb->prepare( '%s', $wpdb->esc_like( '_csm_' ) . '%' );
			if ( $names ) {
				$where .= ' OR option_name IN (' . implode( ',', array_map( static fn( $name )=>$wpdb->prepare( '%s', $name ), $names ) ) . ')'; }
			CSM_Support::query( 'INSERT INTO ' . $staged . ' (option_name,option_value,autoload) SELECT option_name,option_value,autoload FROM ' . CSM_Support::ident( $wpdb->options ) . ' WHERE ' . $where );
			if ( ! $connection_only && in_array( $wpdb->posts, array_column( $job['database'], 'target' ), true ) ) {
				$before = get_option( 'cron', array() );
				$after  = self::post_cron( $job, $before );
				if ( $after !== $before ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Session state and staged-table operations use validated identifiers and prepared option values; caching is unsafe.
					CSM_Support::query( $wpdb->prepare( 'INSERT INTO ' . $staged . ' (option_name,option_value,autoload) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)', 'cron', maybe_serialize( $after ), 'no' ) ); }
			}
		}
	}
}

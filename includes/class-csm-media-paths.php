<?php
/**
 * Reversible media filenames across filesystems with different case policies.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keep original media identities separate from destination publication names.
 */
final class CSM_Media_Paths {

	/**
	 * Validate a map of original upload-relative paths to local upload-relative paths.
	 *
	 * @param  mixed $map Candidate path map.
	 * @return array Checked map.
	 * @throws RuntimeException If the map contains unsafe or ambiguous paths.
	 */
	public static function validate( $map ): array {
		if ( ! is_array( $map ) ) {
			throw new RuntimeException( 'Invalid media filename map.' );
		}
		$seen = array();
		foreach ( $map as $from => $to ) {
			foreach ( array( $from, $to ) as $path ) {
				if ( ! is_string( $path ) || ! str_starts_with( $path, 'uploads/' ) || CSM_Files::excluded( $path ) ) {
					throw new RuntimeException( 'Invalid media filename map path.' );
				}
				CSM_Files::destination( $path, array( 'media' => 'all' ), false );
			}
			if ( isset( $seen[ $to ] ) && $seen[ $to ] !== $from ) {
				throw new RuntimeException( 'Ambiguous media filename map.' );
			}
			$seen[ $to ] = $from;
		}
		return $map;
	}

	/**
	 * Inventory source media identities before either stream is staged.
	 *
	 * @param  array $selection Requested transfer selection.
	 * @return array Source paths, aliases, attachment paths and upload locations.
	 * @throws RuntimeException If source inventory cannot finish safely.
	 */
	public static function source( array $selection ): array {
		global $wpdb;
		$aliases = self::validate( get_option( '_csm_media_paths', array() ) );
		$uploads = wp_upload_dir( null, false );
		$names   = array();
		// Database-only imports also need the map for media already present at the destination.
		if ( ( $selection['media'] ?? 'none' ) !== 'none' || ! empty( $selection['tables'] ) ) {
			$scope = array(
				'plugins' => array(),
				'themes'  => array(),
				'media'   => 'all',
			);
			CSM_Support::begin_source_budget();
			try {
				foreach ( CSM_Files::paths( $scope ) as [$relative, $path] ) {
					$names[] = $relative;
				}
			} finally {
				CSM_Support::end_source_budget();
			}
		}
		$attached = array();
		if ( $names ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The table identifier is validated and the metadata key is prepared; source reads do not mutate content.
			foreach ( CSM_Database::rows( $wpdb->prepare( 'SELECT post_id,meta_value FROM ' . CSM_Support::ident( $wpdb->postmeta ) . ' WHERE meta_key=%s', '_wp_attached_file' ) ) as $row ) {
				$attached[ $row['post_id'] ] = $row['meta_value'];
			}
		}
		// Use the same bounded gzip transport as media comparison plans, keeping signed requests small.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Native protocol encoding preserves the compressed filename inventory.
		return array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Native protocol encoding preserves the compressed filename inventory.
			'inventory' => base64_encode(
				gzencode(
					CSM_Support::json(
						array(
							'names'    => $names,
							'aliases'  => $aliases,
							'attached' => $attached,
						)
					),
					3
				)
			),
			'url'       => $uploads['baseurl'],
			'root'      => $uploads['basedir'],
		);
	}

	/**
	 * Probe the actual destination volume without replacing any existing file.
	 *
	 * @param  string $directory Existing destination directory or a descendant path.
	 * @return bool Whether the volume distinguishes filename capitalization.
	 * @throws RuntimeException If the probe cannot be created or cleaned up.
	 */
	public static function case_sensitive( string $directory ): bool {
		while ( ! is_dir( $directory ) && dirname( $directory ) !== $directory ) {
			$directory = dirname( $directory );
		}
		$name = '.trickle-' . bin2hex( random_bytes( 16 ) ) . '-' . bin2hex( random_bytes( 10 ) ) . '.part';
		$path = $directory . '/' . $name;
     // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive creation cannot overwrite existing destination content.
		$fp = fopen( $path, 'xb' );
		if ( ! $fp ) {
			throw new RuntimeException( 'Cannot check destination filename compatibility.' );
		}
     // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the exclusively created probe handle.
		fclose( $fp );
		try {
			return ! is_file( $directory . '/' . strtoupper( $name ) );
		} finally {
         // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the exclusively created probe, including on failure.
			if ( ! unlink( $path ) ) {
				throw new RuntimeException( 'Cannot remove destination filename compatibility probe.' );
			}
		}
	}

	/**
	 * Allocate stable destination names, restoring original names on capable volumes.
	 *
	 * @param  array $source Source identity inventory.
	 * @return array Wire-path mapping and the destination's resulting alias registry.
	 * @throws RuntimeException If source identities or destination paths are ambiguous.
	 */
	public static function plan( array $source ): array {
		if ( isset( $source['inventory'] ) ) {
			if ( ! is_string( $source['inventory'] ) || strlen( $source['inventory'] ) > 16 * 1024 * 1024 ) {
				throw new RuntimeException( 'Invalid source media filename inventory.' );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode only the bounded signed filename inventory.
			$compressed = base64_decode( $source['inventory'], true );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Malformed compressed input is checked immediately and rejected.
			$raw       = false === $compressed ? false : @gzdecode( $compressed, 32 * 1024 * 1024 );
			$inventory = false === $raw ? null : json_decode( $raw, true );
			if ( ! is_array( $inventory ) ) {
				throw new RuntimeException( 'Invalid source media filename inventory.' );
			}
			$source = array_intersect_key( $source, array_flip( array( 'url', 'root' ) ) ) + $inventory;
		}
		if ( ! is_array( $source['names'] ?? null ) || ! array_is_list( $source['names'] ) ) {
			throw new RuntimeException( 'Invalid source media filename inventory.' );
		}
		if ( ! is_string( $source['url'] ?? null ) || ! is_string( $source['root'] ?? null ) || ! is_array( $source['attached'] ?? null ) ) {
			throw new RuntimeException( 'Invalid source media reference inventory.' );
		}
		$inverse = array_flip( self::validate( $source['aliases'] ?? array() ) );
		$before  = self::validate( get_option( '_csm_media_paths', array() ) );
		$after   = $before;
		$logical = array();
		foreach ( $source['names'] as $path ) {
			if ( ! is_string( $path ) ) {
				throw new RuntimeException( 'Invalid source media filename.' );
			}
			self::validate( array( $path => $path ) );
			$original = $inverse[ $path ] ?? $path;
			if ( isset( $logical[ $original ] ) ) {
				throw new RuntimeException( 'Multiple source media files claim the same original name.' );
			}
			$logical[ $original ] = $path;
		}
		ksort( $logical, SORT_STRING );
		$paths     = array();
		$used      = array();
		$reserved  = array_fill_keys( array_map( 'strtolower', array_keys( $logical ) ), true );
		$sensitive = array();
		$existing  = array();
		foreach ( $before as $original => $local ) {
			if ( ! isset( $logical[ $original ] ) ) {
				$used[ strtolower( $local ) ] = true;
			}
		}
		foreach ( $logical as $original => $wire ) {
			$target = CSM_Files::destination( $original, array( 'media' => 'all' ), false );
			$parent = dirname( $target );
			$probe  = $parent;
			while ( ! is_dir( $probe ) && dirname( $probe ) !== $probe ) {
				$probe = dirname( $probe );
			}
			$sensitive[ $probe ] ??= self::case_sensitive( $probe );
			$local                 = $original;
			if ( ! $sensitive[ $probe ] ) {
				$local = $before[ $original ] ?? $original;
				$key   = strtolower( $local );
				if ( ! isset( $existing[ $parent ] ) ) {
					$names = is_dir( $parent ) ? scandir( $parent ) : array();
					if ( false === $names ) {
						throw new RuntimeException( 'Cannot read destination media names.' );
					}
					$existing[ $parent ] = array_combine( array_map( 'strtolower', $names ), $names );
				}
				$actual = $existing[ $parent ][ strtolower( basename( $local ) ) ] ?? basename( $local );
				$other  = basename( $local ) !== $actual;
				if ( isset( $used[ $key ] ) || $other || ( $local !== $original && isset( $reserved[ $key ] ) ) ) {
					$stem   = pathinfo( basename( $original ), PATHINFO_FILENAME );
					$ext    = pathinfo( basename( $original ), PATHINFO_EXTENSION );
					$ext    = '' !== $ext ? '.' . $ext : '';
					$number = 0;
					do {
						++$number;
						$name  = wp_unique_filename( $parent, $stem . '-' . $number . $ext );
						$local = dirname( $original ) . '/' . $name;
						$key   = strtolower( $local );
					} while ( isset( $reserved[ $key ] ) || isset( $used[ $key ] ) );
				}
				$used[ strtolower( $local ) ] = true;
			}
			unset( $after[ $original ] );
			if ( $original !== $local ) {
				$after[ $original ] = $local;
			}
			if ( $wire !== $local ) {
				$paths[ $wire ] = $local;
			}
		}
		return array(
			'paths'  => self::validate( $paths ),
			'before' => $before,
			'after'  => self::validate( $after ),
			'source' => array_intersect_key( $source, array_flip( array( 'url', 'root', 'attached' ) ) ),
		);
	}

	/**
	 * Rewrite media URLs and attachment metadata without instantiating serialized objects.
	 *
	 * @param  string $value     Database cell bytes.
	 * @param  array  $selection Prepared destination selection.
	 * @param  string $column    Database column name.
	 * @param  array  $columns   Source row column names.
	 * @param  array  $values    Base64-encoded source row values.
	 * @return string Rewritten cell bytes.
	 */
	public static function replace_cell( string $value, array $selection, string $column, array $columns, array $values ): string {
		$map = $selection['media_paths'] ?? array();
		if ( ! $map ) {
			return $value;
		}
		$source = $selection['media_source'];
		$pairs  = array();
		foreach ( $map as $from => $to ) {
			$from                               = substr( $from, 8 );
			$to                                 = substr( $to, 8 );
			$uploads                            = wp_upload_dir( null, false );
			$prefixes                           = array(
				$source['url']  => $uploads['baseurl'],
				$source['root'] => $uploads['basedir'],
			);
			$source_url                         = preg_replace( '#^https?:#', '', $source['url'] );
			$target_url                         = preg_replace( '#^https?:#', '', $uploads['baseurl'] );
			$prefixes[ $source_url ]            = $target_url;
			$prefixes[ 'http:' . $source_url ]  = $uploads['baseurl'];
			$prefixes[ 'https:' . $source_url ] = $uploads['baseurl'];
			$source_path                        = wp_parse_url( $source['url'], PHP_URL_PATH );
			$target_path                        = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
			if ( is_string( $source_path ) && '' !== $source_path ) {
				$prefixes[ $source_path ] = $target_path;
			}
			foreach ( $prefixes as $prefix => $replacement ) {
				$pairs[ rtrim( $prefix, '/' ) . '/' . $from ] = rtrim( $replacement, '/' ) . '/' . $to;
				$encoded_from                                 = implode( '/', array_map( 'rawurlencode', explode( '/', $from ) ) );
				$encoded_to                                   = implode( '/', array_map( 'rawurlencode', explode( '/', $to ) ) );
				$pairs[ rtrim( $prefix, '/' ) . '/' . $encoded_from ]         = rtrim( $replacement, '/' ) . '/' . $encoded_to;
				$pairs[ rawurlencode( rtrim( $prefix, '/' ) . '/' . $from ) ] = rawurlencode( rtrim( $replacement, '/' ) . '/' . $to );
			}
		}
		$key_index = array_search( 'meta_key', $columns, true );
		$id_index  = array_search( 'post_id', $columns, true );
     // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode bounded metadata locators from the already validated stream row.
		$meta_key = false !== $key_index ? base64_decode( $values[ $key_index ] ?? '', true ) : '';
		if ( 'meta_value' === $column && '_wp_attached_file' === $meta_key ) {
			return isset( $map[ 'uploads/' . $value ] ) ? substr( $map[ 'uploads/' . $value ], 8 ) : $value;
		}
		if ( 'meta_value' === $column && in_array( $meta_key, array( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ), true ) ) {
         // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode only the source attachment identifier, not arbitrary PHP objects.
			$id   = false !== $id_index ? base64_decode( $values[ $id_index ] ?? '', true ) : '';
			$file = $source['attached'][ $id ] ?? '';
			foreach ( $map as $from => $to ) {
				$from = substr( $from, 8 );
				$to   = substr( $to, 8 );
				if ( '' !== $file && dirname( $file ) === dirname( $from ) ) {
					$pairs[ $from ]             = $to;
					$pairs[ basename( $from ) ] = basename( $to );
				}
			}
		}
		return CSM_Support::replace( $value, $pairs, true );
	}

	/**
	 * Publish or restore the registry as part of the existing recovery lifecycle.
	 *
	 * @param  array $job     Destination job including the registry snapshot.
	 * @param  bool  $restore Whether to restore the pre-transfer registry.
	 * @throws RuntimeException If the registry cannot be persisted.
	 */
	public static function publish( array $job, bool $restore = false ): void {
		$key = $restore ? 'media_paths_before' : 'media_paths_after';
		if ( array_key_exists( $key, $job ) && ! update_option( '_csm_media_paths', $job[ $key ], false ) && get_option( '_csm_media_paths', array() ) !== $job[ $key ] ) {
			throw new RuntimeException( 'Cannot persist media filename identities.' );
		}
	}
}

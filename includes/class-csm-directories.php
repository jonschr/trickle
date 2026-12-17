<?php
/**
 * Journaled component directory replacement and rollback.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;

/** Build complete components privately, then journal two directory renames. */
final class CSM_Directories {
	/**
	 * Count selected destination backup bytes with a resumable traversal cursor.
	 *
	 * @param array      $paths Recorded destination paths to inspect for backup work.
	 * @param array      $selection Approved database, component and media selection with transfer policies.
	 * @param array|null &$state Resumable work state; updated in place when passed by reference.
	 * @param bool       $bounded Whether to stop and retain progress at the current work deadline.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function backup_bytes( array $paths, array $selection, ?array &$state, bool $bounded = true ): ?int {
		if ( null === $state ) {
			$roots = array();
			foreach ( $paths as $relative => $path ) {
				$parts          = explode( '/', $relative, 3 );
				$root           = in_array( $parts[0], array( 'plugins', 'themes' ), true ) ? $parts[0] . '/' . $parts[1] : $relative;
				$roots[ $root ] = CSM_Files::destination( $root, $selection );
			}
			$state = array(
				'pending' => array_values( $roots ),
				'bytes'   => 0,
			);
		}
		while ( $state['pending'] ) {
			$path = array_pop( $state['pending'] );
			if ( is_link( $path ) ) {
				throw new RuntimeException( 'Destination component contains a symbolic link.' ); }
			if ( is_dir( $path ) ) {
				$names = scandir( $path );
				if ( false === $names ) {
					throw new RuntimeException( 'Cannot measure component backup.' ); }
				foreach ( array_diff( $names, array( '.', '..' ) ) as $name ) {
					$state['pending'][] = $path . '/' . $name; }
			} elseif ( is_file( $path ) ) {
				$state['bytes'] += filesize( $path ); }
			if ( $bounded && CSM_Support::due() ) {
				return null; }
		}
		return $state['bytes'];
	}

	/**
	 * Prepare journaled component replacement operations within the current work budget.
	 *
	 * @param array &$job Destination job and its durable staging or recovery state.
	 */
	public static function prepare( array &$job ): bool {
		$work     = &$job['apply_work'];
		$prepared = false;
		if ( ! isset( $work['directories'] ) ) {
			$roots = array();
			foreach ( $job['file_plan']['paths'] as $relative => $target ) {
				[$kind, $component] = explode( '/', $relative, 3 );
				if ( in_array( $kind, array( 'plugins', 'themes' ), true ) ) {
					$roots[ $kind . '/' . $component ] = true; }
			}
			$work['directories'] = array(
				'roots' => array_keys( $roots ),
				'ops'   => array(),
				'index' => 0,
			);
		}
		$state      = &$work['directories'];
		$root_count = count( $state['roots'] );
		while ( $state['index'] < $root_count ) {
			$prepared = true;
			$relative = $state['roots'][ $state['index'] ];
			$target   = CSM_Files::destination( $relative, $job['selection'] );
			// Single-file plugins use the same whole-component rename protocol.
			if ( ! isset( $state['building'] ) ) {
				$dir          = $job['backup_dir'] . '/component-' . $state['index'];
				$copy_backend = self::storage( $dir, $target );
				$stage        = $job['component_staging'][ $relative ] ?? null;
				// Keep the existing copy path when private staging and backup storage span devices.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing or replaced file is handled by the following metadata validation or fallback.
				$staged = $stage ? @stat( $stage ) : false;
				if ( ! $staged || stat( $dir )['dev'] !== $staged['dev'] ) {
					$stage = $dir . '/incoming'; }
				$state['building'] = array(
					'path'         => $relative,
					'directory'    => true,
					'backup'       => $dir . '/original',
					'stage'        => $stage,
					'journal'      => $dir . '/swap.json',
					'existed'      => file_exists( $target ),
					'copy_backend' => $copy_backend,
					'manifest'     => array(),
					'incoming'     => array(),
				);
				$expected          = array();
				foreach ( $job['file_plan']['signature'] ?? array() as $file => $signature ) {
					if ( $file === $relative || str_starts_with( $file, $relative . '/' ) ) {
						$expected[ $file ] = $signature[1]; }
				}
				$state['building']['expected'] = $expected;
			}
			$op = &$state['building'];
			if ( ! self::build( $op, $target, $job['file_plan']['new'], $job['selection'], $state['build'] ) ) {
				CSM_Jobs::save( $job );
				return false; }
			if ( ! empty( $op['copy_backend'] ) && ! self::removal_ready( $op, $target, $state['removal_check'] ) ) {
				CSM_Jobs::save( $job );
				return false; }
			if ( ! empty( $op['copy_backend'] ) && ! self::snapshot( $op, $target, $state['snapshot'] ) ) {
				CSM_Jobs::save( $job );
				return false; }
			// Copy-backend backups already exist before replacement; record that no live mutation has started.
			if ( ! is_file( $op['journal'] ) ) {
				CSM_Support::atomic_json( $op['journal'], array( 'phase' => 'ready' ) );
			}
			$state['ops'][] = $op;
			unset( $state['building'], $state['build'], $state['snapshot'], $state['removal_check'] );
			++$state['index'];
			// Only private trees changed; an interrupted request can safely rebuild them.
			if ( CSM_Support::due() ) {
				CSM_Jobs::save( $job );
				return false; }
		}
		if ( $prepared ) {
			CSM_Jobs::save( $job ); }
		return true;
	}

	/**
	 * Prepare replacement storage and determine whether native same-device publication is possible.
	 *
	 * @param string $dir Candidate private component storage directory.
	 * @param string $target Destination filesystem path.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function storage( string $dir, string $target ): bool {
		if ( CSM_Support::public_path( $dir ) || is_link( $dir ) ) {
			throw new RuntimeException( 'Component staging must be outside the public directory.' ); }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create private staging with explicit permissions; no FTP backend may replace it.
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) ) {
			throw new RuntimeException( 'Cannot create private component staging.' ); }
		$parent = dirname( $target );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Check the actual local publication permissions before starting a recoverable write.
		if ( ! is_dir( $parent ) || ! is_writable( $parent ) ) {
			throw new RuntimeException( 'Component parent directory is not writable.' ); }
		// Bind mounts can report the same device while still rejecting directory renames.
		$timing  = hrtime( true );
		$probe   = $dir . '/probe-' . bin2hex( random_bytes( 8 ) );
		$outside = $parent . '/.trickle-probe-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create private staging with explicit permissions; no FTP backend may replace it.
		if ( ! mkdir( $probe, 0700 ) ) {
			throw new RuntimeException( 'Cannot test component replacement storage.' ); }
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- The checked rename probe selects the recoverable fallback when a filesystem cannot rename directories. Same-filesystem rename is the atomic publication/recovery boundary.
		if ( @rename( $probe, $outside ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the checked local recovery tree without following symbolic links.
			if ( ! rmdir( $outside ) ) {
				throw new RuntimeException( 'Cannot clean up empty component storage probe.' ); }
			CSM_Timing::add( 'filesystem.rename_supported', $timing );
			return false;
		}
		$error = error_get_last();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the checked local recovery tree without following symbolic links.
		rmdir( $probe );
		if ( ! str_contains( strtolower( $error['message'] ?? '' ), 'cross-device' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
			throw new RuntimeException( 'Cannot prepare component replacement: ' . ( $error['message'] ?? 'Directory rename failed.' ) ); }
		CSM_Timing::add( 'filesystem.rename_cross_device', $timing );
		return true;
	}

	/**
	 * Copy an existing destination component into its resumable recovery snapshot.
	 *
	 * @param array      $op Journaled component replacement or restoration operation.
	 * @param string     $target Destination filesystem path.
	 * @param array|null &$state Resumable work state; updated in place when passed by reference.
	 */
	private static function snapshot( array $op, string $target, ?array &$state ): bool {
		if ( ! $op['existed'] ) {
			return true; }
		return self::copy_tree( $op['manifest'], $op['path'], $target, $op['backup'], $state );
	}

	/**
	 * Copy a manifest-defined component tree while retaining durable file progress.
	 *
	 * @param array         $manifest Peer identity or recorded filesystem entry metadata.
	 * @param string        $relative Content-relative path subject to exclusion and link policies.
	 * @param string        $source Source filesystem path or source inventory, as specified by the parameter type.
	 * @param string        $target Destination filesystem path.
	 * @param array|null    &$state Resumable work state; updated in place when passed by reference.
	 * @param callable|null $checkpoint Optional callback persisting a completed file-installation checkpoint.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function copy_tree( array $manifest, string $relative, string $source, string $target, ?array &$state, ?callable $checkpoint = null ): bool {
		$state    ??= array(
			'cursor' => 0,
			'file'   => null,
		);
		$paths      = array_keys( $manifest );
		$path_count = count( $paths );
		while ( $state['cursor'] < $path_count ) {
			CSM_Support::check_cancel();
			$path   = $paths[ $state['cursor'] ];
			$file   = $manifest[ $path ];
			$suffix = substr( $path, strlen( $relative ) );
			if ( is_link( $source . $suffix ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Component snapshot contains a symbolic link: ' . $path ); }
			if ( ! empty( $file['dir'] ) ) {
				if ( ! is_dir( $source . $suffix ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Component snapshot folder is missing: ' . $path ); }
				if ( ! is_dir( $target . $suffix ) && ! wp_mkdir_p( $target . $suffix ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Cannot create component folder: ' . $path ); }
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Apply exact local permission bits required by staging and publication.
				if ( ! chmod( $target . $suffix, $file['mode'] & 0777 ) ) {
					throw new RuntimeException( 'Cannot set component folder permissions.' ); }
			} elseif ( $checkpoint ) {
				if ( ! CSM_Plugin::install_file_step(
					$source . $suffix,
					$target . $suffix,
					$file['mtime'],
					$file['mode'],
					$state['file'],
					static function ( $file_state ) use ( &$state, $checkpoint ) {
						// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found -- This callback publishes durable progress; its assignment is not the surrounding condition.
						$state['file'] = $file_state;
						$checkpoint( $state );
					}
				) ) {
					$checkpoint( $state );
					return false; }
				if ( ! hash_equals( $file['sha256'], CSM_Support::hash_file( $target . $suffix ) ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Installed component checksum failed: ' . $path ); }
				$state['file'] = null;
			} elseif ( ! self::copy( $source . $suffix, $target . $suffix, $file, $state['file'] ) ) {
				return false; }
			++$state['cursor'];
			if ( $checkpoint ) {
				$checkpoint( $state ); }
			if ( CSM_Support::due() ) {
				return false; }
		}
		return true;
	}

	/**
	 * Reject visibly unwritable removal parents before changing a live copy-backed component.
	 *
	 * This is a read-only permission check, not a guarantee against later host policy or ACL changes.
	 *
	 * @param array      $op Journaled component replacement or restoration operation.
	 * @param string     $target Destination filesystem path.
	 * @param array|null &$state Resumable permission-check cursor.
	 * @throws RuntimeException If an existing entry's parent cannot be written.
	 */
	private static function removal_ready( array $op, string $target, ?array &$state ): bool {
		$state ??= array( 'cursor' => 0 );
		$paths   = array_keys( $op['manifest'] );
		$count   = count( $paths );
		while ( $state['cursor'] < $count ) {
			CSM_Support::check_cancel();
			$relative = $paths[ $state['cursor'] ];
			$parent   = dirname( $target . substr( $relative, strlen( $op['path'] ) ) );
			clearstatcache( true, $parent );
			// Deletion requires write access to the containing folder, not to the file itself.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Inspect effective local folder access without creating or deleting any live path.
			if ( ! is_writable( $parent ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Content-relative diagnostic paths are data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Cannot replace component path: ' . $relative . '. Destination folder is not writable: ' . dirname( $relative ) . '. Check folder ownership and permissions, then prepare again.' ); }
			++$state['cursor'];
			if ( CSM_Support::due() && $state['cursor'] < $count ) {
				return false; }
		}
		return true;
	}

	/**
	 * Remove recorded component paths in resumable reverse order.
	 *
	 * @param array  $op Journaled component replacement or restoration operation.
	 * @param string $target Destination filesystem path.
	 * @param array  &$state Resumable work state; updated in place when passed by reference.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function remove_tree( array $op, string $target, array &$state ): bool {
		$paths                    = array_reverse( array_keys( $op['manifest'] ) );
		$state['remove_cursor'] ??= 0;
		$path_count               = count( $paths );
		while ( $state['remove_cursor'] < $path_count ) {
			CSM_Support::check_cancel();
			$path = $target . substr( $paths[ $state['remove_cursor'] ], strlen( $op['path'] ) );
			clearstatcache( true, $path );
			if ( is_link( $path ) ) {
				throw new RuntimeException( 'Destination component acquired a symbolic link.' ); }
			if ( is_dir( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the checked local recovery tree without following symbolic links.
				if ( ! rmdir( $path ) ) {
					throw new RuntimeException( 'Cannot remove old component folder.' ); }
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the validated local file during cleanup or recoverable publication.
			} elseif ( file_exists( $path ) && ! unlink( $path ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Content-relative diagnostic path is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Cannot remove old component file: ' . $paths[ $state['remove_cursor'] ] . '. Check destination folder permissions and ownership.' ); }
			++$state['remove_cursor'];
			CSM_Support::atomic_json( $op['journal'], $state );
			if ( CSM_Support::due() ) {
				return false; }
		}
		if ( file_exists( $target ) ) {
			throw new RuntimeException( 'Old component directory remains after removal.' ); }
		return true;
	}

	/**
	 * Identify destination entries that exclusion or Git policy requires retaining.
	 *
	 * @param string $relative Content-relative path subject to exclusion and link policies.
	 * @param string $path Filesystem path checked or operated on by this helper.
	 * @param array  $selection Approved database, component and media selection with transfer policies.
	 */
	private static function preserved( string $relative, string $path, array $selection ): bool {
		return CSM_Files::skipped( $relative, $selection ) || ( ! in_array( $relative, $selection['overwrite_symlinks'] ?? array(), true ) && is_dir( $path ) && ( file_exists( $path . '/.git' ) || is_link( $path . '/.git' ) ) && ! in_array( $relative, $selection['git_overrides'] ?? array(), true ) );
	}

	/**
	 * Copy one component file and restore its recorded metadata.
	 *
	 * @param string     $source Source filesystem path or source inventory, as specified by the parameter type.
	 * @param string     $target Destination filesystem path.
	 * @param array      $file Recorded file metadata and expected content digest.
	 * @param array|null &$state Resumable work state; updated in place when passed by reference.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function copy( string $source, string $target, array $file, ?array &$state ): bool {
		if ( ! is_dir( dirname( $target ) ) && ! wp_mkdir_p( dirname( $target ) ) ) {
			throw new RuntimeException( 'Cannot create staged component directory.' ); }
		// New imports already occupy the private replacement tree; older jobs still copy.
		if ( $source !== $target && ! CSM_Plugin::copy_step( $source, $target, $state ) ) {
			return false; }
		$verified = $source === $target && ! empty( $file['verification_receipt'] )
			? CSM_Support::verify_file( $target, $file['sha256'], $file['verification_receipt'] )
			: hash_equals( $file['sha256'], CSM_Support::hash_file( $target ) );
		if ( ! $verified ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
			throw new RuntimeException( 'Component copy checksum failed: ' . basename( $source ) ); }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Apply exact local permission bits required by staging and publication. Retain source timestamps or the recovery heartbeat on local storage.
		if ( ! chmod( $target, $file['mode'] & 0777 ) || ! touch( $target, $file['mtime'] ) ) {
			throw new RuntimeException( 'Cannot set staged component metadata.' ); }
		$state = null;
		return true;
	}

	/**
	 * Record incoming entries parent-first for both rename and copy publication.
	 *
	 * WordPress wp_mkdir_p() inherits 0700 from private storage. Set the final mode only
	 * inside the component, leaving the enclosing storage and backups private.
	 *
	 * @param array  $op Component replacement operation.
	 * @param string $relative Content-relative file or directory path.
	 * @param array  $file Incoming metadata, empty for implicit directories.
	 * @throws RuntimeException If a staged directory cannot be prepared.
	 */
	private static function record_incoming( array &$op, string $relative, array $file = array() ): void {
		if ( $relative !== $op['path'] ) {
			$parent = dirname( $relative );
			if ( ! isset( $op['incoming'][ $parent ] ) ) {
				self::record_incoming( $op, $parent );
			}
		}
		if ( ! $file || ! empty( $file['dir'] ) ) {
			$path = $op['stage'] . substr( $relative, strlen( $op['path'] ) );
			// Explicit rollback and excluded directories keep their recorded modes.
			$mode = ( $file['mode'] ?? 0755 ) & 0777;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set local permissions before publication.
			if ( is_link( $path ) || ! is_dir( $path ) || ! chmod( $path, $mode ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Content-relative diagnostic for the caller.
				throw new RuntimeException( 'Cannot set component folder permissions: ' . $relative );
			}
			if ( ! $file ) {
				$file = array(
					'dir'   => true,
					'mode'  => $mode,
					'mtime' => filemtime( $path ),
				);
			}
		}
		$op['incoming'][ $relative ] = $file;
	}

	/** Walk every destination entry, retaining excluded paths, then fill the source snapshot.
	 *
	 * @param array      &$op Journaled component replacement or restoration operation.
	 * @param string     $target Destination filesystem path.
	 * @param array      $incoming Incoming component file manifest.
	 * @param array      $selection Approved database, component and media selection with transfer policies.
	 * @param array|null &$state Resumable work state; updated in place when passed by reference.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function build( array &$op, string $target, array $incoming, array $selection, ?array &$state ): bool {
		$state ??= array(
			'pending' => file_exists( $target ) ? array( array( $target, $op['path'], false ) ) : array(),
			'phase'   => 'destination',
			'index'   => 0,
		);
		if ( 'destination' === $state['phase'] ) {
			while ( $state['pending'] ) {
				CSM_Support::check_cancel();
				[$path, $relative, $preserved] = end( $state['pending'] );
				if ( is_link( $path ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Destination component contains a symbolic link: ' . $relative ); }
				$preserved = $preserved || self::preserved( $relative, $path, $selection );
				$suffix    = substr( $relative, strlen( $op['path'] ) );
				if ( is_dir( $path ) ) {
					$op['manifest'][ $relative ] = array(
						'dir'       => true,
						'size'      => 0,
						'mtime'     => filemtime( $path ),
						'mode'      => fileperms( $path ) & 0777,
						'preserved' => $preserved,
					);
					$names                       = scandir( $path );
					if ( false === $names ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
						throw new RuntimeException( 'Cannot list destination component: ' . $relative ); }
					if ( $preserved && ! is_dir( $op['stage'] . $suffix ) && ! wp_mkdir_p( $op['stage'] . $suffix ) ) {
						throw new RuntimeException( 'Cannot preserve destination folder.' ); }
					if ( $preserved ) {
						self::record_incoming( $op, $relative, $op['manifest'][ $relative ] ); }
					array_pop( $state['pending'] );
					foreach ( array_reverse( array_diff( $names, array( '.', '..' ) ) ) as $name ) {
						$state['pending'][] = array( $path . '/' . $name, $relative . '/' . $name, $preserved ); }
				} elseif ( is_file( $path ) ) {
					$file = $op['manifest'][ $relative ] ?? array(
						'sha256'    => CSM_Support::hash_file( $path ),
						'size'      => filesize( $path ),
						'mtime'     => filemtime( $path ),
						'mode'      => fileperms( $path ) & 0777,
						'preserved' => $preserved,
					);
					if ( array_key_exists( $relative, $op['expected'] ?? array() ) && $op['expected'][ $relative ] !== $file['sha256'] ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
						throw new RuntimeException( 'Destination changed while staging component: ' . $relative ); }
					$op['manifest'][ $relative ] = $file;
					if ( $preserved && ! self::copy( $path, $op['stage'] . $suffix, $file, $state['copy'] ) ) {
						return false; }
					if ( $preserved ) {
						self::record_incoming( $op, $relative, $file ); }
					array_pop( $state['pending'] );
				} else {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Destination component entry is missing or unsupported: ' . $relative ); }
				if ( CSM_Support::due() ) {
					return false; }
			}
			foreach ( $op['expected'] ?? array() as $relative => $hash ) {
				if ( null !== $hash && ! isset( $op['manifest'][ $relative ] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Destination file disappeared while staging component: ' . $relative ); }
			}
			$state['phase'] = 'source';
			$state['files'] = array_keys( array_filter( $incoming, static fn( $file, $relative )=>$relative === $op['path'] || str_starts_with( $relative, $op['path'] . '/' ), ARRAY_FILTER_USE_BOTH ) );
		}
		$file_count = count( $state['files'] );
		while ( $state['index'] < $file_count ) {
			CSM_Support::check_cancel();
			$relative    = $state['files'][ $state['index'] ];
			$file        = $incoming[ $relative ];
			$destination = CSM_Files::destination( $relative, $selection );
			$source      = ! empty( $file['unchanged'] ) ? $destination : $file['stage'];
			$target_file = $op['stage'] . substr( $relative, strlen( $op['path'] ) );
			CSM_Progress::update(
				array(
					'phase'     => 'Building replacement component',
					'component' => $relative,
					'count'     => $state['index'],
					'total'     => count( $state['files'] ),
					'unit'      => 'files',
				)
			);
			// Unchanged entries still belong in a complete component snapshot.
			$file['mtime'] ??= filemtime( $source );
			$file['mode']  ??= fileperms( $source ) & 0777;
			if ( ! empty( $file['dir'] ) ) {
				if ( ! is_dir( $target_file ) && ! wp_mkdir_p( $target_file ) ) {
					throw new RuntimeException( 'Cannot restore component directory.' ); }
			} elseif ( ! self::copy( $source, $target_file, $file, $state['copy'] ) ) {
				return false; }
			self::record_incoming( $op, $relative, $file );
			++$state['index'];
			if ( CSM_Support::due() ) {
				return false; }
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create private staging with explicit permissions; no FTP backend may replace it.
		if ( ! file_exists( $op['stage'] ) && ! mkdir( $op['stage'], 0755 ) ) {
			throw new RuntimeException( 'Cannot create empty replacement component.' ); }
		if ( is_dir( $op['stage'] ) && ! isset( $op['incoming'][ $op['path'] ] ) ) {
			self::record_incoming( $op, $op['path'] );
		}
		return true;
	}

	/**
	 * Publish a prepared component tree through its durable replacement journal.
	 *
	 * @param array $op Journaled component replacement or restoration operation.
	 * @param array $selection Approved database, component and media selection with transfer policies.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function replace( array $op, array $selection ): bool {
		CSM_Support::check_cancel();
		$target = CSM_Files::destination( $op['path'], $selection );
		$state  = self::journal( $op );
		if ( 'ready' === $state['phase'] ) {
			if ( file_exists( $target ) !== $op['existed'] ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Destination component changed before replacement: ' . $op['path'] ); }
			if ( ! empty( $op['copy_backend'] ) && ! self::removal_ready( $op, $target, $state['removal_check'] ) ) {
				CSM_Support::atomic_json( $op['journal'], $state );
				return false; }
			$state = array( 'phase' => 'moving' );
			CSM_Support::atomic_json( $op['journal'], $state );
		}
		if ( 'moving' === $state['phase'] ) {
			if ( ! empty( $op['copy_backend'] ) ) {
				if ( $op['existed'] && ! file_exists( $op['backup'] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Complete component backup is missing: ' . $op['path'] ); }
				if ( ! self::remove_tree( $op, $target, $state ) ) {
					return false; }
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-filesystem rename is the atomic publication/recovery boundary.
			} elseif ( $op['existed'] && ! file_exists( $op['backup'] ) && ! rename( $target, $op['backup'] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Cannot move destination component to backup: ' . $op['path'] ); }
			$state = array( 'phase' => 'installing' );
			CSM_Support::atomic_json( $op['journal'], $state );
		}
		if ( 'installing' === $state['phase'] ) {
			if ( empty( $op['remove_only'] ) ) {
				if ( ! empty( $op['copy_backend'] ) ) {
					if ( ! self::copy_tree(
						$op['incoming'],
						$op['path'],
						$op['stage'],
						$target,
						$state['copy'],
						static function ( $copy ) use ( &$state, $op ) {
							// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found -- This callback publishes durable progress; its assignment is not the surrounding condition.
							$state['copy'] = $copy;
							CSM_Support::atomic_json( $op['journal'], $state );
						}
					) ) {
						return false; }
				} elseif ( file_exists( $op['stage'] ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-filesystem rename is the atomic publication/recovery boundary.
					if ( file_exists( $target ) || ! rename( $op['stage'], $target ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
						throw new RuntimeException( 'Cannot install replacement component: ' . $op['path'] ); }
				} elseif ( ! file_exists( $target ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
					throw new RuntimeException( 'Replacement component is missing: ' . $op['path'] ); }
			}
			if ( function_exists( 'opcache_invalidate' ) ) {
				// Invalidate this snapshot, including removed files, without flushing other sites' code.
				$paths                   = array_keys( $op['manifest'] + $op['incoming'] );
				$state['cache_cursor'] ??= 0;
				$path_count              = count( $paths );
				while ( $state['cache_cursor'] < $path_count ) {
					CSM_Support::check_cancel();
					$started = hrtime( true );
					opcache_invalidate( $target . substr( $paths[ $state['cache_cursor'] ], strlen( $op['path'] ) ), true );
					CSM_Timing::add( 'filesystem.opcache_invalidate', $started );
					++$state['cache_cursor'];
					if ( CSM_Support::due() ) {
						CSM_Support::atomic_json( $op['journal'], $state );
						return false; }
				}
			} elseif ( function_exists( 'opcache_reset' ) ) {
				opcache_reset(); }
			CSM_Support::atomic_json( $op['journal'], array( 'phase' => 'done' ) );
		}
		return true;
	}

	/**
	 * Read and validate a component's replacement journal.
	 *
	 * @param array $op Journaled component replacement or restoration operation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function journal( array $op ): array {
		if ( ! is_file( $op['journal'] ) ) {
			return array( 'phase' => 'ready' ); }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local file or input-stream bytes; no outbound HTTP request is made.
		$data  = json_decode( file_get_contents( $op['journal'] ), true, 512, JSON_THROW_ON_ERROR );
		$phase = $data['phase'] ?? '';
		if ( ! in_array( $phase, array( 'ready', 'moving', 'installing', 'done' ), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
			throw new RuntimeException( 'Invalid component recovery journal: ' . $op['path'] ); }
		return $data;
	}

	/**
	 * Restore one journaled component operation within the recovery work budget.
	 *
	 * @param array &$job Destination job and its durable staging or recovery state.
	 * @param array $op Journaled component replacement or restoration operation.
	 * @param int   $index Zero-based recovery operation index.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function restore( array &$job, array $op, int $index ): bool {
		$target = CSM_Files::destination( $op['path'], $job['selection'] );
		// No rename occurred: there is nothing to undo, including a not-yet-installed new component.
		if ( ! is_file( $op['journal'] ) ) {
			if ( file_exists( $op['backup'] ) || ! file_exists( $op['stage'] ) || ( ! $op['existed'] && file_exists( $target ) ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( 'Component recovery journal is missing: ' . $op['path'] ); }
			return true;
		}
		$journal = self::journal( $op );
		$phase   = $journal['phase'];
		$temp    = $journal['copy']['file']['temp'] ?? null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the validated local file during cleanup or recoverable publication.
		if ( $temp && is_file( $temp ) && ! unlink( $temp ) ) {
			throw new RuntimeException( 'Cannot remove interrupted component copy.' ); }
		if ( 'ready' === $phase || ( 'moving' === $phase && ! file_exists( $op['backup'] ) ) ) {
			return true; }
		if ( $op['existed'] && ! file_exists( $op['backup'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
			throw new RuntimeException( 'Component backup is missing: ' . $op['path'] ); }
		$dir = dirname( $op['backup'] ) . '/restore-' . $job['id'] . '-' . $index;
		if ( ! isset( $job['directory_restore'] ) ) {
			$copy_backend             = self::storage( $dir, $target );
			$job['directory_restore'] = array(
				'op'    => array(
					'path'         => $op['path'],
					'directory'    => true,
					'backup'       => $dir . '/original',
					'stage'        => $dir . '/incoming',
					'journal'      => $dir . '/swap.json',
					'existed'      => file_exists( $target ),
					'copy_backend' => $copy_backend,
					'manifest'     => array(),
					'incoming'     => array(),
				),
				'build' => null,
			);
			CSM_Jobs::save( $job );
		}
		$restore = &$job['directory_restore'];
		if ( empty( $restore['built'] ) ) {
			$files = array();
			foreach ( $op['manifest'] as $relative => $file ) {
				if ( ! empty( $file['preserved'] ) || CSM_Files::skipped( $relative, $job['selection'] ) ) {
					continue; }
				$files[ $relative ] = $file + array( 'stage' => $op['backup'] . substr( $relative, strlen( $op['path'] ) ) );
			}
			if ( ! self::build( $restore['op'], $target, $files, $job['selection'], $restore['build'] ) ) {
				CSM_Jobs::save( $job );
				return false; }
			if ( ! empty( $restore['op']['copy_backend'] ) && ! self::snapshot( $restore['op'], $target, $restore['snapshot'] ) ) {
				CSM_Jobs::save( $job );
				return false; }
			$restore['built'] = true;
			CSM_Jobs::save( $job );
		}
		$preserved                    = array_filter( $restore['op']['manifest'], static fn( $file )=> ! empty( $file['preserved'] ) );
		$restore['op']['remove_only'] = ! $op['existed'] && ! $preserved;
		if ( ! self::replace( $restore['op'], $job['selection'] ) ) {
			CSM_Jobs::save( $job );
			return false; }
		unset( $job['directory_restore'] );
		return true;
	}
}

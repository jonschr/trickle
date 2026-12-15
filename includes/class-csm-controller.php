<?php
/**
 * Local administration requests and retained transfer orchestration.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/class-csm-timing.php';

/**
 * Local administration requests and retained transfer orchestration.
 */
final class CSM_Controller {
	/**
	 * Derive a site instance fingerprint for self-connection protection.
	 */
	public static function fingerprint(): string {
		return hash_hmac( 'sha256', ABSPATH . "\n" . (string) get_option( 'siteurl' ), wp_salt( 'auth' ) );
	}

	/**
	 * Normalize a site URL for self-connection comparisons.
	 *
	 * @param string $url WordPress installation URL to normalize or compare.
	 */
	private static function url_identity( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) ) {
			return ''; }
		$host = strtolower( rtrim( $parts['host'], '.' ) );
		$port = $parts['port'] ?? null;
		if ( ( strtolower( $parts['scheme'] ?? '' ) === 'https' ? 443 : 80 ) === $port ) {
			$port = null; }
		return $host . ( $port ? ':' . $port : '' ) . rtrim( rawurldecode( $parts['path'] ?? '' ), '/' );
	}

	/**
	 * Check whether a peer URL identifies this WordPress installation.
	 *
	 * @param string $url WordPress installation URL to normalize or compare.
	 */
	public static function is_self( string $url ): bool {
		$identity = self::url_identity( $url );
		if ( '' === $identity ) {
			return false; }
		foreach ( array( get_option( 'siteurl' ), get_option( 'home' ), site_url(), home_url() ) as $local ) {
			if ( self::url_identity( (string) $local ) === $identity ) {
				return true; }
		}
		return false;
	}

	/**
	 * Reject local or mirrored peer identities before starting a migration.
	 *
	 * @param array $peer Saved peer connection, including credentials for trusted internal transport use.
	 * @param array $manifest Peer identity or recorded filesystem entry metadata.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function assert_remote( array $peer, array $manifest = array() ): void {
		$fingerprint = $manifest['instance_fingerprint'] ?? $peer['instance_fingerprint'] ?? '';
		if ( self::is_self( $peer['url'] ) || self::is_self( $manifest['url'] ?? '' ) || self::is_self( $manifest['canonical_url'] ?? '' ) || ( '' !== $fingerprint && hash_equals( self::fingerprint(), $fingerprint ) ) ) {
			throw new RuntimeException( 'Choose a different site. This connection points back to the current WordPress installation.' );
		}
	}

	/**
	 * Derive the saved-site identifier from a normalized peer URL.
	 *
	 * @param string $url WordPress installation URL to normalize or compare.
	 */
	public static function site_id( string $url ): string {
		return substr( hash( 'sha256', CSM_Transport::url( $url ) ), 0, 16 );
	}

	/**
	 * Return saved peer metadata without exposing connection secrets to the dashboard.
	 */
	public static function peers(): array {
		$peers = get_option( '_csm_peers', array() );
		foreach ( array( get_option( '_csm_peer' ), get_option( '_csm_control' )['peer'] ?? null ) as $peer ) {
			if ( ! $peer ) {
				continue; }
			$id = self::site_id( $peer['url'] );
			if ( ! isset( $peers[ $id ] ) ) {
				$peers[ $id ] = $peer + array(
					'id'   => $id,
					'name' => $peer['url'],
					'icon' => '',
				);
				update_option( '_csm_peers', $peers, false );
			}
		}
		// Preserve saved choices; operation-level validation handles installation identity.
		return $peers;
	}

	/**
	 * Resolve a saved peer for trusted transport use, including its connection credentials.
	 *
	 * @param string $site Saved peer identifier; an empty string uses the selected connection.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function peer( string $site = '' ): array {
		$peers = self::peers();
		if ( '' === $site ) {
			$selected = get_option( '_csm_peer' );
			if ( $selected && isset( $peers[ self::site_id( $selected['url'] ) ] ) ) {
				$site = self::site_id( $selected['url'] ); } elseif ( count( $peers ) === 1 ) {
				return reset( $peers ); }
		}
		foreach ( $peers as $id => $peer ) {
			if ( $site === $id || $site === $peer['url'] ) {
				return $peer; }
		}
		$matches = array_filter( $peers, static fn( $peer ) => strcasecmp( $peer['name'] ?? '', $site ) === 0 );
		if ( count( $matches ) === 1 ) {
			return reset( $matches ); }
		if ( count( $matches ) > 1 ) {
			throw new RuntimeException( 'Several remote sites share that name; use the site ID or URL.' ); }
		throw new RuntimeException( 'Choose a saved remote site, or add its connection code.' );
	}

	/**
	 * Return retained controller state with compatible selection defaults.
	 */
	public static function session(): ?array {
		$control = get_option( '_csm_control' );
		if ( ! $control ) {
			return null; }
		return array(
			'cancel_requested' => CSM_Support::is_cancelled( $control['id'] ),
			'automatic'        => ! empty( $control['automatic'] ) && ! CSM_Support::is_cancelled( $control['id'] ),
			'plugin_version'   => $control['plugin_version'] ?? '',
			'id'               => $control['id'],
			'remote_id'        => self::site_id( $control['peer']['url'] ),
			'direction'        => $control['direction'],
			'selection'        => $control['selection'],
			'view_url'         => 'pull' === $control['direction'] ? home_url() : ( $control['destination_home'] ?? $control['peer']['url'] ),
			'source'           => 'pull' === $control['direction'] ? $control['peer']['url'] : site_url(),
			'destination'      => 'pull' === $control['direction'] ? site_url() : $control['peer']['url'],
		);
	}

	/**
	 * Build the dashboard's retained transfer and endpoint state.
	 */
	public static function state(): array {
		$peers    = self::peers();
		$session  = self::session();
		$selected = get_option( '_csm_peer' );
		$id       = $session['remote_id'] ?? ( $selected ? self::site_id( $selected['url'] ) : ( count( $peers ) === 1 ? array_key_first( $peers ) : '' ) );
		if ( ! $session && ! isset( $peers[ $id ] ) ) {
			$id = count( $peers ) === 1 ? array_key_first( $peers ) : ''; }
		$active     = get_option( '_csm_active_job' );
		$recovering = $active && in_array( get_option( '_csm_job_' . $active, array() )['status'] ?? '', array( 'applying', 'backup_copy', 'restoring' ), true );
		return array(
			'recovery_error'       => $active ? get_option( '_csm_recovery_blocked_' . $active, '' ) : '',
			'destination_recovery' => $recovering ? $active : null,
			'connections'          => array_values(
				array_map(
					static fn( $peer ) => array(
						'name'          => html_entity_decode( $peer['name'] ?? $peer['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
						'has_http_auth' => ! empty( $peer['http_auth'] ),
					) + array_intersect_key( $peer, array_flip( array( 'id', 'url', 'name', 'icon' ) ) ),
					$peers
				)
			),
			'selected'             => $id,
			'recents'              => array_values( array_map( static fn( $recent ) => array( 'remote_name' => html_entity_decode( $recent['remote_name'] ?? $recent['remote_url'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) + $recent, array_filter( get_option( '_csm_recents', array() ), static fn( $recent ) => ! self::is_self( $recent['remote_url'] ?? '' ) ) ) ),
			'session'              => $session,
		);
	}

	/**
	 * Build a recent-transfer record suitable for dashboard display.
	 *
	 * @param string $id Transfer identifier.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function recent( string $id ): array {
		$recent = get_option( '_csm_recents', array() )[ $id ] ?? null;
		if ( ! $recent ) {
			throw new RuntimeException( 'Recent transfer not found.' ); }
		$peer = self::peer( $recent['remote_id'] );
		if ( $peer['url'] !== $recent['remote_url'] ) {
			throw new RuntimeException( 'The saved remote site no longer matches this transfer.' ); }
		if ( empty( $recent['result']['transferred'] ) && 'pull' === $recent['direction'] && 'applied' === $recent['status'] ) {
			try {
				$recent['result']['transferred'] = CSM_Plugin::transferred( CSM_Jobs::get( $id ) );
			} catch ( RuntimeException | JsonException $error ) {
				// Older records may outlive their destination backup.
				$recent['result']['transferred'] = null;
			}
		}
		$recent['remote_name'] = html_entity_decode( $recent['remote_name'] ?? $recent['remote_url'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$errors                = array_values( array_filter( CSM_Log::entries( $id ), static fn( $entry ) => 'Dashboard request failed' === $entry['event'] ) );
		$recent['error']       = $errors ? end( $errors )['context']['error'] ?? '' : '';
		return $recent;
	}

	/**
	 * Fetch peer inventory with the supported refresh policy.
	 *
	 * @param array $peer Saved peer connection, including credentials for trusted internal transport use.
	 * @param bool  $refresh Whether to bypass or refresh reusable inventory state.
	 */
	public static function inventory( array $peer, bool $refresh = false ): array {
		self::assert_remote( $peer );
		$remote = CSM_Transport::request( $peer, 'manifest', array( 'refresh' => $refresh ) );
		self::assert_remote( $peer, $remote );
		$local = CSM_Plugin::manifest( $refresh );
		// WordPress stores HTML-escaped titles; JSON UI fields must contain plain text.
		$local['name']  = html_entity_decode( $local['name'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$remote['name'] = html_entity_decode( $remote['name'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$replacements   = isset( $remote['root'], $remote['content'] ) && ( $remote['replacement_rules'] ?? 0 ) === 1
			? array(
				'pull' => CSM_Database::replacement_defaults( $remote, $local ),
				'push' => CSM_Database::replacement_defaults( $local, $remote ),
			) : null;
		return array(
			'remote'       => self::compare_components( $remote, $local ),
			'local'        => self::compare_components( $local, $remote ),
			'replacements' => $replacements,
			'history'      => get_option( '_csm_history', array() ),
			'state'        => self::state(),
		);
	}

	/**
	 * Merge source and destination component metadata for the comparison view.
	 *
	 * @param array $source Source inventory or site identity used for comparison and replacement rules.
	 * @param array $destination Destination inventory or site identity used for comparison and replacements.
	 */
	private static function compare_components( array $source, array $destination ): array {
		foreach ( array( 'plugins', 'themes' ) as $kind ) {
			$lookup = array_column( $destination[ $kind ] ?? array(), null, 'id' );
			foreach ( $source[ $kind ] ?? array() as $index => $item ) {
				$problems = array();
				foreach ( array(
					'requires_wp'  => 'wordpress',
					'requires_php' => 'php',
				) as $requirement => $runtime ) {
					$required = $item[ $requirement ] ?? '';
					$actual   = $destination[ $runtime ] ?? '';
					if ( $required && $actual && version_compare( $actual, $required, '<' ) ) {
						$label      = 'requires_wp' === $requirement ? 'WordPress' : 'PHP';
						$problems[] = 'Requires ' . $label . ' ' . $required . '; destination runs ' . $actual . '.';
					}
				}
				$source[ $kind ][ $index ]['compatibility_error'] = implode( ' ', $problems );
				$incoming  = trim( (string) ( $item['version'] ?? '' ) );
				$installed = trim( (string) ( $lookup[ $item['id'] ]['version'] ?? '' ) );
				// Unknown/custom version labels must never get a guessed upgrade recommendation.
				$standard                                   = '/^\d+(?:[._-]\d+)*(?:[._+-]?(?:dev|alpha|a|beta|b|RC|rc|pl|p)[._-]?\d*)?$/';
				$source[ $kind ][ $index ]['version_order'] = '' !== $incoming && '' !== $installed && preg_match( $standard, $incoming ) && preg_match( $standard, $installed ) ? version_compare( $incoming, $installed ) : null;
			}
		}
		return $source;
	}

	/**
	 * Persist controller progress and its current destination summary.
	 *
	 * @param array $control Retained local controller state for this transfer.
	 * @param array $summary Current destination job summary.
	 */
	private static function remember( array $control, array $summary ): void {
		$recent = get_option( '_csm_recents', array() );
		$peer   = $control['peer'];
		$entry  = array(
			'id'           => $control['id'],
			'remote_id'    => self::site_id( $peer['url'] ),
			'remote_url'   => $peer['url'],
			'remote_name'  => $peer['name'] ?? $peer['url'],
			'direction'    => $control['direction'],
			'selection'    => $control['selection'],
			'started_at'   => $control['created'],
			'completed_at' => $summary['applied'] ?? ( $recent[ $control['id'] ]['completed_at'] ?? null ),
			'status'       => 'staging' === $summary['status'] && $summary['ready'] ? 'staged' : $summary['status'],
			'result'       => array_intersect_key( $summary, array_flip( array( 'tables', 'files', 'unchanged_files', 'bytes', 'rows', 'transferred', 'activation_skipped' ) ) ),
			'scope'        => $control['scope'] ?? ( $recent[ $control['id'] ]['scope'] ?? array() ),
		);
		unset( $entry['selection']['git_overrides'], $entry['selection']['skip_paths'], $entry['selection']['follow_symlinks'], $entry['selection']['overwrite_symlinks'], $entry['selection']['symlink_targets'], $entry['selection']['symlink_links'] );
		unset( $recent[ $control['id'] ] );
		$recent = array( $control['id'] => $entry ) + $recent;
		uasort( $recent, static fn( $a, $b ) => $b['started_at'] <=> $a['started_at'] );
		update_option( '_csm_recents', array_slice( $recent, 0, 20, true ), false );
	}

	/**
	 * Validate the selected components and explicit Git-folder approvals before preparation.
	 *
	 * @param array      $peer Saved peer connection, including credentials for trusted internal transport use.
	 * @param bool       $pull Whether the remote is the source rather than the destination.
	 * @param array      $selection Approved database, component and media selection with transfer policies.
	 * @param array      $confirmed Explicit Git-folder approvals supplied for this selection.
	 * @param array|null $remote Optional previously fetched remote manifest.
	 * @param bool       $measure_images Whether to measure the selected source images for start confirmation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function review( array $peer, bool $pull, array $selection, array $confirmed = array(), ?array $remote = null, bool $measure_images = false ): array {
		$remote ??= CSM_Transport::request(
			$peer,
			'file_policy',
			array(
				'selection'      => $selection,
				'source'         => $pull,
				'measure_images' => $pull && $measure_images,
			)
		);
		$local    = CSM_Files::git_folders( $selection, ! $pull );
		$folders  = $pull ? array_values( array_unique( array_merge( $local, $remote['git_folders'] ) ) ) : $remote['git_folders'];
		foreach ( $confirmed as $folder ) {
			if ( ! is_string( $folder ) || ! in_array( $folder, $folders, true ) ) {
				throw new RuntimeException( 'Git confirmation no longer matches the selected folders. Review the transfer again.' ); }
		}
		$images = $measure_images ? array( 'image_bytes' => $pull ? ( $remote['image_bytes'] ?? null ) : CSM_Files::image_bytes( $selection ) ) : array();
		return $images + array(
			'git_folders'        => array_map(
				static fn( $folder ) => array(
					'path'        => $folder,
					'source'      => $pull && in_array( $folder, $remote['git_folders'], true ),
					'destination' => in_array( $folder, $pull ? $local : $remote['git_folders'], true ),
				),
				$folders
			),
			'skip_paths'         => array_values( array_diff( $folders, $confirmed ) ),
			'git_overrides'      => array_values( $confirmed ),
			'protect_source_git' => $pull,
		);
	}

	/**
	 * Record source cleanup that must be retried after a completed destination apply.
	 *
	 * @param array  $peer Saved peer connection, including credentials for trusted internal transport use.
	 * @param string $id Transfer identifier.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	public static function defer_source_cleanup( array $peer, string $id ): void {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
			throw new RuntimeException( 'Invalid cleanup transfer ID.' ); }
		$peer_id = self::site_id( $peer['url'] );
		add_option(
			'_csm_cleanup_' . $id,
			array(
				'peer_id' => $peer_id,
				'created' => time(),
			),
			'',
			false
		);
		if ( ! wp_next_scheduled( 'trickle_cleanup_source', array( $peer_id, $id ) ) ) {
			wp_schedule_single_event( time() + 60, 'trickle_cleanup_source', array( $peer_id, $id ) );
		}
	}

	/**
	 * Retry a retained cancellation without starting another transfer.
	 *
	 * @param string $id Transfer identifier.
	 */
	public static function retry_cancel( string $id ): ?array {
		$control = get_option( '_csm_control' );
		if ( ! $control || ! hash_equals( $control['id'], $id ) || ! CSM_Support::is_cancelled( $id ) ) {
			delete_option( '_csm_cancel_attempts_' . $id );
			return null; }
		try {
			$result = self::execute(
				'recover',
				array(
					'id'     => $id,
					'cancel' => true,
				)
			);
			if ( empty( $result['continue'] ) ) {
				delete_option( '_csm_cancel_attempts_' . $id );
				wp_clear_scheduled_hook( 'trickle_cancel_transfer', array( $id ) );
				return $result; }
		} catch ( CSM_Network_Error $error ) {
			CSM_Log::write(
				'info',
				'Cancellation waiting for worker',
				array(
					'transfer_id' => $id,
					'error'       => $error->getMessage(),
				)
			);
		} catch ( Throwable $error ) {
			CSM_Log::write(
				'error',
				'Cancellation needs attention',
				array(
					'transfer_id' => $id,
					'error'       => $error->getMessage(),
				)
			);
			return null;
		}
		$attempts = (int) get_option( '_csm_cancel_attempts_' . $id, 0 ) + 1;
		update_option( '_csm_cancel_attempts_' . $id, $attempts, false );
		if ( $attempts < 30 ) {
			wp_schedule_single_event( time() + 10, 'trickle_cancel_transfer', array( $id ) ); } else {
			CSM_Log::write( 'error', 'Cancellation paused; server remains busy', array( 'transfer_id' => $id ) ); }
			return null;
	}

	/**
	 * Retry deferred cleanup for the specified saved peer and transfer.
	 *
	 * @param string $peer_id Saved peer identifier owning the deferred cleanup.
	 * @param string $id Transfer identifier.
	 */
	public static function retry_source_cleanup( string $peer_id, string $id ): void {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
			return; }
		$pending = get_option( '_csm_cleanup_' . $id );
		if ( ! $pending || $pending['peer_id'] !== $peer_id ) {
			return; }
		try {
			CSM_Transport::request( self::peer( $peer_id ), 'bundle_discard', array( 'id' => $id ) );
			delete_option( '_csm_cleanup_' . $id );
			wp_clear_scheduled_hook( 'trickle_cleanup_source', array( $peer_id, $id ) );
			CSM_Log::write( 'info', 'Deferred source packaging cleanup completed', array( 'transfer_id' => $id ) );
		} catch ( Throwable $e ) {
			CSM_Log::write(
				'error',
				'Deferred source packaging cleanup pending',
				array(
					'transfer_id' => $id,
					'error'       => $e->getMessage(),
				)
			);
			if ( time() - $pending['created'] < DAY_IN_SECONDS && ! wp_next_scheduled( 'trickle_cleanup_source', array( $peer_id, $id ) ) ) {
				wp_schedule_single_event( time() + 60, 'trickle_cleanup_source', array( $peer_id, $id ) );
			}
		}
	}

	/**
	 * Release a completed transfer while retaining required destination backup state.
	 *
	 * @param array $control Retained local controller state for this transfer.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function finish( array $control ): array {
		$timing = hrtime( true );
		try {
			$id      = $control['id'];
			$pull    = 'pull' === $control['direction'];
			$summary = $pull ? CSM_Plugin::summary( CSM_Jobs::get( $id ) ) : CSM_Transport::request( $control['peer'], 'status', array( 'id' => $id ) );
			if ( ! in_array( $summary['status'], array( 'applied', 'restored' ), true ) ) {
				throw new RuntimeException( 'Finish or cancel the active transfer before starting another.' ); }
			if ( $pull && 'applied' === $summary['status'] && ! in_array( $id, get_option( '_csm_backups', array() ), true ) ) {
				CSM_Backups::retain( CSM_Jobs::get( $id ) ); }
			try {
				if ( ! empty( $control['segmented'] ) ) {
					if ( $pull ) {
						CSM_Transport::request( $control['peer'], 'bundle_discard', array( 'id' => $id ) ); } else {
						CSM_Segments::cleanup( $id ); }
				}
			} catch ( Throwable $e ) {
				if ( $pull ) {
					self::defer_source_cleanup( $control['peer'], $id );
				} $summary['cleanup_warning'] = 'Transfer complete; source stream cleanup needs attention. ' . $e->getMessage();
				CSM_Log::write(
					'error',
					'Source stream cleanup failed',
					array(
						'transfer_id' => $id,
						'error'       => $e->getMessage(),
					)
				); }
			if ( 'restored' === $summary['status'] ) {
				if ( $pull ) {
					CSM_Plugin::discard( CSM_Jobs::get( $id ) ); } else {
					CSM_Transport::request( $control['peer'], 'discard', array( 'id' => $id ) ); }
			}
			self::remember( $control, $summary );
			delete_option( '_csm_control' );
			return $summary + array( 'state' => self::state() );
		} finally {
			CSM_Timing::add( 'cleanup.controller', $timing, 0 ); }
	}

	/**
	 * Run a dashboard action through the bounded transport retry policy.
	 *
	 * @param string $action Supported controller, peer or retained-transfer operation.
	 * @param array  $data Operation-specific request fields, validated by the receiving operation.
	 */
	public static function execute( string $action, array $data = array() ): array {
		$operation = static fn()=>self::attempt( $action, $data );
		return in_array( $action, array( 'preflight', 'transfer' ), true ) ? CSM_Transport::retry( $operation ) : $operation();
	}

	/**
	 * Dispatch one dashboard action and update its retained failure state when needed.
	 *
	 * @param string $action Supported controller, peer or retained-transfer operation.
	 * @param array  $data Operation-specific request fields, validated by the receiving operation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 * @throws Throwable If underlying migration work fails and its original error is rethrown.
	 */
	private static function attempt( string $action, array $data ): array {
		CSM_Timing::begin( $data['id'] ?? '', $action );
		CSM_Plugin::supported();
		CSM_Support::long_request();
		if ( in_array( $action, array( 'commit', 'rollback', 'recover', 'recover_destination', 'restore_backup' ), true ) ) {
			ignore_user_abort( true ); }
		if ( in_array( $action, array( 'recover', 'rollback', 'restore_backup' ), true ) && ! empty( $data['id'] ) ) {
			CSM_Support::work( $data['id'], false ); }
		$locked = ! in_array( $action, array( 'state', 'recent', 'manifest', 'media', 'progress', 'backup_progress', 'backups', 'status', 'logs', 'diagnostics', 'cancel', 'retry_state', 'estimates', 'compare_component', 'warm_media', 'preset' ), true );
		if ( $locked ) {
			CSM_Support::lock(); }
		$record  = ! in_array( $action, array( 'state', 'recent', 'media', 'progress', 'status', 'logs', 'diagnostics' ), true );
		$started = microtime( true );
		$context = array(
			'operation'   => $action,
			'transfer_id' => $data['id'] ?? null,
			'direction'   => $data['direction'] ?? null,
			'stream_kind' => $data['kind'] ?? null,
		);
		if ( $record ) {
			CSM_Log::write( 'info', 'Dashboard/CLI operation started', $context ); }
		try {
			$result = self::operate( $action, $data );
			CSM_Timing::begin( $result['id'] ?? '', $action );
			if ( $record ) {
				CSM_Log::write(
					'info',
					'Dashboard/CLI operation completed',
					array(
						'transfer_id' => $result['id'] ?? $context['transfer_id'],
						'duration_ms' => (int) ( ( microtime( true ) - $started ) * 1000 ),
					) + $context
				); }
			return $result;
		} catch ( CSM_Yield $e ) {
			if ( $record ) {
				CSM_Log::write( 'info', 'Dashboard/CLI operation checkpointed', array( 'duration_ms' => (int) ( ( microtime( true ) - $started ) * 1000 ) ) + $context ); }
			return array(
				'id'       => $data['id'] ?? null,
				'continue' => true,
				'state'    => self::state(),
			);
		} catch ( Throwable $e ) {
			if ( 'logs' !== $action ) {
				CSM_Log::write(
					'error',
					'Dashboard/CLI operation failed',
					$context + array(
						'duration_ms' => (int) ( ( microtime( true ) - $started ) * 1000 ),
						'error'       => $e->getMessage(),
					)
				); }
			if ( in_array( $action, array( 'preflight', 'transfer', 'commit', 'rollback' ), true ) ) {
				CSM_Progress::fail( $e->getMessage() );
				$control  = get_option( '_csm_control' );
				$progress = $control ? CSM_Progress::read( $control['id'] ) : array();
				$failure  = $progress['failure'] ?? $progress;
				$context  = trim( ( $failure['phase'] ?? '' ) . ': ' . ( $failure['component'] ?? '' ), ': ' );
				if ( $e instanceof CSM_Network_Error ) {
					throw $e; }
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and context-escaped UI handlers own output encoding.
				throw new RuntimeException( $e->getMessage() . ( $context ? ' Last activity: ' . $context . '.' : '' ), (int) $e->getCode(), $e );
			}
			throw $e;
		} finally {
			if ( $locked ) {
				CSM_Support::unlock(); }
			if ( $locked && in_array( $action, array( 'preflight', 'transfer', 'commit' ), true ) && preg_match( '/^[a-f0-9]{32}$/D', $data['id'] ?? '' ) ) {
				try {
					if ( CSM_Support::is_cancelled( $data['id'] ) ) {
						self::retry_cancel( $data['id'] ); }
				} catch ( Throwable $cleanup ) {
					CSM_Log::write(
						'error',
						'Cancellation cleanup deferred',
						array(
							'transfer_id' => $data['id'],
							'error'       => $cleanup->getMessage(),
						)
					); }
			}
			CSM_Timing::flush();
		}
	}

	/**
	 * Build phase timing and progress information for the retained transfer.
	 *
	 * @param array $control Retained local controller state for this transfer.
	 */
	private static function timeline( array $control ): array {
		$streams    = array();
		$components = $control['estimates'] ?? array(
			'database' => 0,
			'plugins'  => 0,
			'themes'   => 0,
			'media'    => 0,
		);
		$measured   = array();
		foreach ( CSM_Plugin::kinds( $control['selection'] ) as $kind ) {
			$bundle   = $control['bundles'][ $kind ] ?? null;
			$received = $control['checkpoints'][ $kind ]['offset'] ?? 0;
			if ( 'pull' === $control['direction'] && ( $control['selection']['transport'] ?? '' ) === 'stream' ) {
				$received = max( $received, CSM_Segments::received_bytes( $control['id'], $kind ) ); }
			$streams[ $kind ] = array(
				'size'             => $bundle['size'] ?? null,
				'received'         => $received,
				'component_ranges' => $bundle['component_ranges'] ?? null,
			);
			// Each snapshot measures only its own components; other zero fields are placeholders.
			foreach ( 'database' === $kind ? array( 'database' ) : array( 'plugins', 'themes', 'media' ) as $component ) {
				if ( $bundle && empty( $bundle['continue'] ) && isset( $bundle['size'], $bundle['components'][ $component ] ) ) {
					$components[ $component ] = $bundle['components'][ $component ];
					$measured[ $component ]   = true;
				}
			}
		}
		$estimated = array();
		foreach ( $components as $component => $size ) {
			$estimated[ $component ] = ! isset( $measured[ $component ] ); }
		return array(
			'id'         => $control['id'],
			'started'    => $control['created'],
			'elapsed'    => max( 0, microtime( true ) - $control['created'] ),
			'components' => $components,
			'estimated'  => $estimated,
			'streams'    => $streams,
			'selected'   => array_keys(
				array_filter(
					array(
						'database' => ! empty( $control['selection']['tables'] ),
						'plugins'  => ! empty( $control['selection']['plugins'] ),
						'themes'   => ! empty( $control['selection']['themes'] ),
						'media'    => ( $control['selection']['media'] ?? 'none' ) !== 'none',
					)
				)
			),
			'ready'      => ! in_array( null, array_column( $streams, 'size' ), true ),
		);
	}

	/**
	 * Read current progress from the transfer's active execution side.
	 *
	 * @param array $control Retained local controller state for this transfer.
	 */
	private static function progress( array $control ): array {
		return self::activity( $control ) + array( 'timeline' => self::timeline( $control ) );
	}

	/**
	 * Read activity from the transfer's active execution side.
	 *
	 * @param array $control Retained local controller state for this transfer.
	 */
	private static function activity( array $control ): array {
		$local = CSM_Progress::read( $control['id'] );
		try {
			self::assert_remote( $control['peer'] ); } catch ( Throwable $e ) {
			return $local + array( 'poll_error' => $e->getMessage() ); }
			// Once all source snapshots exist, a pull's receiving/apply work runs entirely on this site.
			if ( 'pull' === $control['direction'] && ! array_diff( CSM_Plugin::kinds( $control['selection'] ), array_keys( $control['bundles'] ?? array() ) ) ) {
				return $local; }
			try {
				$remote = CSM_Transport::request( $control['peer'], 'progress', array( 'id' => $control['id'] ), null, null, 5 ); } catch ( CSM_Pacing_Error $e ) {
						return $local + array( 'poll_retry_after' => $e->retry_after ); } catch ( Throwable $e ) {
					return $local + array(
						'poll_error'       => 'Remote progress is unavailable; the transfer may still be running.',
						'poll_retry_after' => $e instanceof CSM_Network_Error ? $e->retry_after : 0,
					); }
						// Match operations, rather than comparing timestamps from two different server clocks.
						if ( ( $remote['run'] ?? '' ) !== ( $local['run'] ?? '' ) ) {
							return $local; }
						if ( ! empty( $remote['failure'] ) ) {
							return $remote; }
						if ( ! empty( $local['failure']['component'] ) || ( $local['state'] ?? '' ) === 'complete' ) {
							return $local; }
						return ! empty( $remote['component'] ) ? $remote : $local;
	}

	/**
	 * Build the source selection and reuse recorded comparison decisions.
	 *
	 * @param array  &$control Retained local controller state for this transfer.
	 * @param string $kind Component or stream kind selected by the caller.
	 */
	private static function export_selection( array &$control, string $kind ): array {
		$peer      = $control['peer'];
		$pull      = 'pull' === $control['direction'];
		$id        = $control['id'];
		$selection = $control['exports'][ $kind ] ?? null;
		if ( ! $selection ) {
			$selection                  = $control['selection'];
			$selection['comparison_id'] = $id;
			unset( $selection['replacements'] );
			if ( 'files' === $kind && CSM_Files::compare_media( $selection ) ) {
				$comparison                  = CSM_Media::compare( $peer, $pull, false, $selection );
				$selection['media']          = 'compare';
				$selection['media_delta']    = $comparison['delta'];
				$control['media_comparison'] = $comparison['stats'];
			}
			if ( 'files' === $kind && ( ! empty( $selection['plugins'] ) || ! empty( $selection['themes'] ) ) ) {
				$comparison = CSM_Components::compare( $peer, $pull, $selection );
				$selection  = CSM_Components::selection( $selection, $comparison );
			}
			$control['exports'][ $kind ] = $selection;
			update_option( '_csm_control', $control, false );
		}
		return $selection;
	}

	/**
	 * Advance one resumable live-file transfer step.
	 *
	 * @param array $control Retained local controller state for this transfer.
	 * @param bool  $preflight Whether to perform this step’s preparation checks before transfer.
	 * @throws CSM_Network_Error If the operation fails validation or cannot complete safely.
	 */
	private static function live_step( array $control, bool $preflight ): array {
		$id                            = $control['id'];
		$peer                          = $control['peer'];
		$pull                          = 'pull' === $control['direction'];
		$selection                     = self::export_selection( $control, 'files' );
		$control['bundles']['files'] ??= array(
			'format'   => 3,
			'size'     => null,
			'continue' => true,
		);
		update_option( '_csm_control', $control, false );
		if ( $preflight ) {
			return ( $pull ? CSM_Plugin::summary( CSM_Jobs::get( $id ) ) : CSM_Transport::request( $peer, 'status', array( 'id' => $id ) ) ) + array( 'timeline' => self::timeline( $control ) );
		}
		if ( $pull ) {
			$summary = CSM_Live_Stream::pull( $peer, CSM_Jobs::get( $id ), $selection ); } else {
			$state = $control['live_checkpoint'] ?? array();
			if ( ! $state && empty( $control['live_pending'] ) && ( $control['initial_checkpoints']['files'] ?? null ) === array( 'offset' => 0 ) ) {
				$state = array(
					'seq'       => 0,
					'bytes'     => 0,
					'chain'     => '',
					'done'      => false,
					'selection' => hash( 'sha256', CSM_Support::json( $selection ) ),
				);
			}
			unset( $control['initial_checkpoints']['files'] );
			$acknowledged = empty( $control['live_pending'] ) && ( $state['selection'] ?? '' ) === hash( 'sha256', CSM_Support::json( $selection ) )
				&& is_int( $state['seq'] ?? null ) && $state['seq'] >= 0 && is_int( $state['bytes'] ?? null ) && $state['bytes'] >= 0
				&& is_bool( $state['done'] ?? null ) && ( ! isset( $state['offset'] ) || ( is_int( $state['offset'] ) && $state['offset'] >= 0 ) );
			if ( ! $acknowledged ) {
				$state = CSM_Transport::request( $peer, 'live_state', array( 'id' => $id ) ); }
			// Persist uncertainty before uploading; a lost reply must rediscover receiver state.
			$control['live_pending'] = true;
			update_option( '_csm_control', $control, false );
			$input = empty( $state['done'] ) ? CSM_Live_Stream::source( $id, $selection, $state['seq'], $state['offset'] ?? 0 ) : ( static function () {
				yield '';
			} )();
			try {
				$summary = CSM_Transport::request(
					$peer,
					'live_receive',
					array(
						'id'             => $id,
						'seq'            => $state['seq'],
						'offset'         => $state['offset'] ?? 0,
						'selection_hash' => hash( 'sha256', CSM_Support::json( $selection ) ),
						'progress_run'   => CSM_Progress::run(),
					),
					$input,
					null,
					40,
					0,
					empty( $state['done'] ) ? CSM_Live_Stream::lookahead( $id, $selection, $state['seq'] ) : null
				);
			} catch ( CSM_Network_Error $error ) {
				// A lost response may still have committed frames. Confirm progress before retrying.
				try {
					$after = CSM_Transport::request( $peer, 'live_state', array( 'id' => $id ), null, null, 5 ); } catch ( Throwable $probe ) {
					throw $error; }
					if ( $after['seq'] < $state['seq'] || ( $after['seq'] === $state['seq'] && ( $after['offset'] ?? 0 ) <= ( $state['offset'] ?? 0 ) ) ) {
						throw $error; }
					$summary = CSM_Transport::request( $peer, 'status', array( 'id' => $id ), null, null, 5 ) + array(
						'continue'   => true,
						'checkpoint' => array(
							'offset' => $after['bytes'],
							'size'   => ! empty( $after['done'] ) ? $after['bytes'] : null,
						),
						'live_files' => $after,
					);
			}
			}
			$state = $summary['live_files'];
			if ( ! $pull ) {
				$control['live_checkpoint'] = $state;
				unset( $control['live_pending'] ); }
			$control['bundles']['files']     = array(
				'format'     => 3,
				'size'       => ! empty( $state['done'] ) ? $state['bytes'] : null,
				'continue'   => empty( $state['done'] ),
				'components' => $state['components'] ?? array(),
			);
			$control['checkpoints']['files'] = $summary['checkpoint'];
			update_option( '_csm_control', $control, false );
			$extra = array();
			if ( empty( $summary['continue'] ) ) {
				self::remember( $control, $summary );
				$extra = array( 'state' => self::state() ); }
			return $summary + array( 'timeline' => self::timeline( $control ) ) + $extra;
	}

	/**
	 * Advance one bounded snapshot transfer or staging step.
	 *
	 * @param array  $control Retained local controller state for this transfer.
	 * @param string $kind Component or stream kind selected by the caller.
	 * @param bool   $preflight Whether to perform this step’s preparation checks before transfer.
	 * @throws CSM_Yield If bounded work must resume from its saved checkpoint.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 * @throws Throwable If underlying migration work fails and its original error is rethrown.
	 */
	private static function segment_step( array $control, string $kind, bool $preflight = false ): array {
		if ( ! in_array( $kind, CSM_Plugin::kinds( $control['selection'] ), true ) ) {
			throw new RuntimeException( 'Invalid stream kind.' ); }
		$peer = $control['peer'];
		$pull = 'pull' === $control['direction'];
		$id   = $control['id'];
		CSM_Support::step();
		CSM_Progress::start( $id, ( empty( $control['bundles'][ $kind ] ) ? 'Preparing ' : 'Transferring ' ) . $kind . ' stream' );
		if ( 'files' === $kind && ! empty( $control['live_files'] ) && ( $control['selection']['transport'] ?? 'stream' ) === 'stream' ) {
			return self::live_step( $control, $preflight ); }
		if ( empty( $control['bundles'][ $kind ] ) ) {
			$selection = self::export_selection( $control, $kind );
			try {
				$control['bundles'][ $kind ] = $pull ? CSM_Transport::request(
					$peer,
					'bundle',
					array(
						'id'           => $id,
						'kind'         => $kind,
						'format'       => 2,
						'selection'    => $selection,
						'progress_run' => CSM_Progress::run(),
					)
				) : CSM_Segments::bundle( $id, $kind, $selection );
			} catch ( Throwable $error ) {
				if ( str_contains( $error->getMessage(), 'inventory changed' ) || str_contains( $error->getMessage(), 'inventory changed or expired' ) ) {
					// No immutable snapshot exists yet: discard the old partial package and recompare once from current inventories.
					if ( $pull ) {
						CSM_Transport::request( $peer, 'bundle_discard', array( 'id' => $id ) );
					} else {
						CSM_Segments::cleanup_source( $id ); }
					unset( $control['exports'][ $kind ] );
					update_option( '_csm_control', $control, false );
					throw new CSM_Yield( 'Refreshing expired comparison.' );
				}
				throw $error;
			}
			if ( ! empty( $control['bundles'][ $kind ]['continue'] ) ) {
				unset( $control['bundles'][ $kind ] );
				return array(
					'id'       => $id,
					'continue' => true,
					'progress' => self::progress( $control ),
					'timeline' => self::timeline( $control ),
				); }
			update_option( '_csm_control', $control, false );
			// Start large downloads in a fresh request with their own time window.
			if ( $pull && ! $preflight && ( $control['bundles'][ $kind ]['size'] > CSM_Segments::DOWNLOAD_SIZE || CSM_Support::due() ) ) {
				return array(
					'id'       => $id,
					'continue' => true,
					'progress' => self::progress( $control ),
					'timeline' => self::timeline( $control ),
				);
			}
		}
		if ( $preflight ) {
			$summary = $pull ? CSM_Plugin::summary( CSM_Jobs::get( $id ) ) : CSM_Transport::request( $peer, 'status', array( 'id' => $id ) );
			return $summary + array( 'timeline' => self::timeline( $control ) );
		}
		$bundle     = $control['bundles'][ $kind ];
		$checkpoint = $control['checkpoints'][ $kind ] ?? array();
		if ( ! $pull && ! $checkpoint && empty( $control['checkpoint_pending'][ $kind ] ) && ( $control['initial_checkpoints'][ $kind ] ?? null ) === array( 'offset' => 0 ) ) {
			$checkpoint = array(
				'offset' => 0,
				'size'   => $bundle['size'],
				'sha256' => $bundle['sha256'],
			);
		}
		unset( $control['initial_checkpoints'][ $kind ] );
		$acknowledged = empty( $control['checkpoint_pending'][ $kind ] ) && ( $checkpoint['sha256'] ?? '' ) === $bundle['sha256'] && ( $checkpoint['size'] ?? null ) === $bundle['size']
			&& is_int( $checkpoint['offset'] ?? null ) && $checkpoint['offset'] >= 0 && $checkpoint['offset'] <= $bundle['size'];
		$state        = $pull ? CSM_Segments::state( CSM_Jobs::get( $id ), $kind, $bundle )
			: ( $acknowledged ? $checkpoint : CSM_Transport::request(
				$peer,
				'segment_state',
				array(
					'id'     => $id,
					'kind'   => $kind,
					'bundle' => $bundle,
				)
			) );
		if ( ! $pull ) {
			// A lost reply must force offset discovery, rather than replaying an uncertain upload window.
			$control['checkpoint_pending'][ $kind ] = true;
			update_option( '_csm_control', $control, false );
		}
		CSM_Progress::update(
			array(
				'phase'     => 'Transferring ' . $kind . ' stream',
				'component' => $kind,
				'count'     => $state['offset'],
				'total'     => $bundle['size'],
				'unit'      => 'bytes',
				'bytes'     => $state['offset'],
			),
			true
		);
		if ( ( $control['selection']['transport'] ?? 'stream' ) === 'stream' ) {
			$length  = min( CSM_Segments::UPLOAD_SIZE, $bundle['size'] - $state['offset'] );
			$summary = $pull ? CSM_Segments::pull( $peer, CSM_Jobs::get( $id ), $kind, $bundle )
				: CSM_Transport::request(
					$peer,
					'stream_data',
					array(
						'id'           => $id,
						'kind'         => $kind,
						'bundle'       => $bundle,
						'offset'       => $state['offset'],
						'length'       => $length,
						'progress_run' => CSM_Progress::run(),
					),
					CSM_Segments::source( $id, $kind, $state['offset'], $bundle, $length )
				);
		} else {
			$bytes = '';
			if ( $state['offset'] < $bundle['size'] ) {
				if ( $pull ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native handles retain offsets and locks across bounded streaming steps.
					$fp = fopen( 'php://temp', 'w+b' );
					try {
						CSM_Transport::request(
							$peer,
							'bundle_chunk',
							array(
								'id'     => $id,
								'kind'   => $kind,
								'offset' => $state['offset'],
							),
							null,
							$fp,
							45
						);
						rewind( $fp );
						$bytes = stream_get_contents( $fp, CSM_Segments::SIZE + 1 ); } finally {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native handle owned by this stream or lock.
						fclose( $fp ); }
				} else {
					$bytes = CSM_Segments::chunk( $id, $kind, $state['offset'] ); }
				if ( '' === $bytes || strlen( $bytes ) > CSM_Segments::SIZE ) {
					throw new RuntimeException( 'Source returned an invalid stream segment.' ); }
			}
			$summary = $pull ? CSM_Segments::receive( CSM_Jobs::get( $id ), $kind, $bundle, $state['offset'], $bytes, hash( 'sha256', $bytes ) )
				: CSM_Transport::request(
					$peer,
					'segment_data',
					array(
						'id'     => $id,
						'kind'   => $kind,
						'bundle' => $bundle,
						'offset' => $state['offset'],
						'sha256' => hash( 'sha256', $bytes ),
					),
					( static function () use ( $bytes ) {
						yield $bytes;
					} )()
				);
		}
		$control['checkpoints'][ $kind ] = $summary['checkpoint'] + array( 'sha256' => $bundle['sha256'] );
		unset( $control['checkpoint_pending'][ $kind ] );
		update_option( '_csm_control', $control, false );
		// Keep checkpoint replies small; recent settings and full UI state change only when staging finishes.
		$state = array();
		if ( empty( $summary['continue'] ) ) {
			self::remember( $control, $summary );
			$state = array( 'state' => self::state() ); }
		return $summary + array(
			'timeline'         => self::timeline( $control ),
			'health'           => $control['health'] ?? null,
			'media_comparison' => $control['media_comparison'] ?? null,
		) + $state;
	}

	/**
	 * Validate peer identities and selections before preparing a new destination job.
	 *
	 * @param array $data Operation-specific request fields, validated by the receiving operation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function prepare_transfer( array $data ): array {
		if ( get_option( '_csm_control' ) ) {
			throw new RuntimeException( 'Discard the retained transfer and its backup before starting another.' ); }
		$peer      = self::peer( $data['site'] ?? '' );
		$direction = $data['direction'] ?? '';
		if ( ! in_array( $direction, array( 'pull', 'push' ), true ) ) {
			throw new RuntimeException( 'Choose push or pull.' ); }
		self::assert_remote( $peer );
		$selection = CSM_Activation::selection( CSM_Files::media_selection( CSM_Database::replacement_selection( $data['selection'] ?? array() ) ) );
		// Never replay an old approval from recent settings or trust client-provided exclusions.
		unset( $selection['symlink_targets'], $selection['symlink_links'], $selection['git_overrides'], $selection['skip_paths'], $selection['protect_source_git'], $selection['media_source'], $selection['media_paths'] );
		$remote = CSM_Transport::request(
			$peer,
			'manifest',
			array(
				'selection' => $selection,
				'source'    => 'pull' === $direction,
			)
		);
		self::assert_remote( $peer, $remote );
		CSM_Updates::assert_version( $remote['plugin_version'] ?? null );
		CSM_Updates::assert_build( $remote );
		if ( ( $remote['bounded_work'] ?? 0 ) !== 2 || empty( $remote['metadata_compare'] ) ) {
			throw new RuntimeException( 'Install this Trickle build on both sites before transferring.' ); }
		unset( $selection['comparison_only'] );
		$selection += array(
			'tables'  => array(),
			'plugins' => array(),
			'themes'  => array(),
		);
		// Saved comparison selections now use the all-media scope; the wire format stays compatible.
		if ( 'compare' === $selection['media'] ) {
			$selection['media'] = 'all'; }
		$selection['transport'] = $selection['transport'] ?? 'stream';
		if ( ! in_array( $selection['transport'], array( 'stream', 'chunks' ), true ) ) {
			throw new RuntimeException( 'Choose streaming or chunked transport.' ); }
		if ( 'stream' === $selection['transport'] && empty( $remote['resumable_stream'] ) ) {
			throw new RuntimeException( 'Update Trickle on both sites before using resumable streaming.' ); }
		if ( CSM_Plugin::kinds( $selection ) !== array( 'database' ) ) {
			if ( empty( $remote['file_policy'] ) || empty( $remote['component_compare'] ) ) {
				throw new RuntimeException( 'Update Trickle on both sites before transferring files with mandatory exclusions and Git protection.' ); }
			$selection['file_policy'] = 1;
			// The authenticated manifest already contains the same fresh folder-policy scan.
			$selection = array_merge( $selection, self::review( $peer, 'pull' === $direction, $selection, $data['git_confirmed'] ?? array(), isset( $remote['git_folders'] ) ? $remote : null ) );
			unset( $selection['git_folders'] );
		}
		if ( CSM_Files::compare_media( $selection ) && empty( $remote['media_manifest'] ) ) {
			throw new RuntimeException( 'Install this Trickle build on both sites before comparing media.' ); }
		if ( CSM_Files::compare_media( $selection ) && empty( $remote['media_compare'] ) ) {
			throw new RuntimeException( 'Update Trickle on both sites before comparing media metadata.' ); }
		if ( 'push' === $direction && ! empty( $selection['tables'] ) && array_key_exists( 'replacements', $selection ) ) {
			if ( ( $remote['replacement_rules'] ?? 0 ) !== 1 ) {
				throw new RuntimeException( 'Update Trickle on the destination before transferring a database with explicit replacement rules.' ); }
		}
		if ( 'push' === $direction ) {
			$selection = CSM_Files::selection( $selection );
			CSM_Database::validate( $selection['tables'] ?? array() ); }
		if ( 'pull' === $direction && isset( $remote['media_source'] ) ) {
			$selection['media_source'] = $remote['media_source'];
		} elseif ( 'push' === $direction && ( ( $selection['media'] ?? 'none' ) !== 'none' || ! empty( $selection['tables'] ) ) ) {
			$selection['media_source'] = CSM_Media_Paths::source( $selection );
		}
		$local_runtime = array(
			'wordpress' => get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
		);
		$components    = self::compare_components( 'pull' === $direction ? $remote : ( $selection['plugins'] || $selection['themes'] ? CSM_Files::inventory( false, false ) : array() ), 'pull' === $direction ? $local_runtime : $remote );
		foreach ( array( 'plugins', 'themes' ) as $kind ) {
			foreach ( $components[ $kind ] ?? array() as $item ) {
				if ( in_array( $item['id'], $selection[ $kind ], true ) && ! CSM_Files::skipped( $kind . '/' . $item['id'], $selection ) && $item['compatibility_error'] ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is data; JSON/CLI and escaped UI handlers own output encoding.
					throw new RuntimeException( $item['name'] . ': ' . $item['compatibility_error'] . ' Deselect this component or update the destination before retrying. Transfer not started.' );
				}
			}
		}
		$destination_selection = $selection;
		if ( empty( $selection['tables'] ) ) {
			unset( $destination_selection['replacements'] ); }
		$context   = array( 'source' => 'pull' === $direction ? $peer['url'] : site_url() );
		$sizes     = ( 'pull' === $direction ? $remote : array( 'estimates' => CSM_Estimates::read() ) )['estimates'] ?? array();
		$estimates = array(
			'database' => array_sum( array_column( array_filter( ( 'pull' === $direction ? $remote['tables'] : CSM_Database::inventory() ), static fn( $table )=>in_array( $table['id'], $selection['tables'], true ) ), 'bytes' ) ),
			'plugins'  => 0,
			'themes'   => 0,
			'media'    => ( $selection['media'] ?? 'none' ) === 'none' ? 0 : ( $sizes['bytes']['media'] ?? 0 ),
		);
		foreach ( array( 'plugins', 'themes' ) as $kind ) {
			foreach ( $selection[ $kind ] as $component ) {
				$estimates[ $kind ] += $sizes['items'][ $kind ][ $component ] ?? 0; }
		}
		$summary = 'pull' === $direction ? CSM_Plugin::prepare( $selection, $context ) : CSM_Transport::request(
			$peer,
			'prepare',
			array(
				'selection' => $destination_selection,
				'context'   => $context,
			)
		);
		// The destination retains the filename plan; source comparison and stream requests do not need it.
		unset( $selection['media_source'] );
		$source_inventory = $components;
		$scope            = array();
		foreach ( array( 'plugins', 'themes' ) as $kind ) {
			$lookup = array_column( $source_inventory[ $kind ] ?? array(), null, 'id' );
			foreach ( $selection[ $kind ] as $component ) {
				$scope[ $kind ][] = array(
					'id'      => $component,
					'name'    => $lookup[ $component ]['name'] ?? $component,
					'version' => $lookup[ $component ]['version'] ?? '',
				); }
		}
		$control                        = array(
			'scope'            => $scope,
			'estimates'        => $estimates,
			'destination_home' => $remote['home'] ?? $peer['url'],
			'automatic'        => ! empty( $data['automatic'] ),
			'plugin_version'   => CSM_VERSION,
			'segmented'        => ! empty( $remote['segments'] ),
			'live_files'       => ! empty( $remote['live_files'] ),
			'direction'        => $direction,
			'selection'        => $selection,
			'id'               => $summary['id'],
			'peer'             => $peer,
			'created'          => time(),
			'previous_history' => get_option( '_csm_history', array() ),
		);
		$control['initial_checkpoints'] = $summary['initial_checkpoints'] ?? array();
		$control['combined_setup']      = ! empty( $remote['combined_setup'] );
		update_option( '_csm_peer', $peer, false );
		update_option( '_csm_control', $control, false );
		self::remember( $control, $summary );
		CSM_Log::write(
			'info',
			'Transfer selection prepared',
			array(
				'transfer_id'   => $summary['id'],
				'direction'     => $direction,
				'site'          => $peer['url'],
				'transport'     => $selection['transport'],
				'tables'        => count( $selection['tables'] ),
				'plugins'       => count( $selection['plugins'] ),
				'themes'        => count( $selection['themes'] ),
				'media_mode'    => $selection['media'],
				'plugins_force' => ! empty( $selection['plugins_force'] ) || ! empty( $selection['file_force'] ),
				'themes_force'  => ! empty( $selection['themes_force'] ) || ! empty( $selection['file_force'] ),
				'media_force'   => ! empty( $selection['media_force'] ),
			)
		);
		return $summary + array(
			'timeline' => self::timeline( $control ),
			'state'    => self::state(),
		);
	}

	/**
	 * Invalidate component comparison state after a plugin build update.
	 *
	 * @param array $data Operation-specific request fields, validated by the receiving operation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function clear_update_comparisons( array $data ): array {
		if ( get_option( '_csm_control' ) || get_option( '_csm_active_job' ) ) {
			throw new RuntimeException( 'Finish or cancel the current transfer before clearing comparisons.' ); }
		$peer = self::peer( $data['site'] ?? '' );
		self::assert_remote( $peer );
		$version = CSM_Transport::request( $peer, 'version' );
		if ( empty( $version['can_update_trickle'] ) ) {
			throw new RuntimeException( 'Use an administrator or read/write connection key to resolve remote update blockers.' ); }
		$ids = array();
		foreach ( array_merge( (array) glob( CSM_Support::private_dir() . '/*.comparison-*.json' ), (array) glob( CSM_Support::private_dir() . '/media-compare-*.json' ) ) as $path ) {
			if ( filemtime( $path ) < time() - DAY_IN_SECONDS || ! preg_match( '/(?:comparison-|media-compare-)([a-f0-9]{32})\.json$/D', $path, $match ) ) {
				continue; }
			$id = $match[1];
			if ( isset( get_option( '_csm_recents', array() )[ $id ] ) || get_option( '_csm_job_' . $id ) || get_option( '_csm_cleanup_' . $id ) ) {
				continue; }
			$ids[ $id ] = true;
		}
		$ids = array_keys( $ids );
		sort( $ids, SORT_STRING );
		$offset  = max( 0, (int) ( $data['offset'] ?? 0 ) );
		$batch   = array_slice( $ids, $offset, 2 );
		$cleared = 0;
		foreach ( $batch as $id ) {
			$progress = CSM_Transport::request( $peer, 'progress', array( 'id' => $id ), null, null, 8 );
			if ( ( $progress['id'] ?? '' ) !== $id || ( $progress['state'] ?? '' ) !== 'complete' || ! in_array( $progress['phase'] ?? '', array( 'Plugin and theme metadata ready', 'Media metadata ready', 'Plugin and theme checksums ready', 'Media checksums ready' ), true ) ) {
				continue; }
			// A checksum result is not permission to discard a migration's source snapshot.
			$phases = array_column( $progress['events'] ?? array(), 'phase' );
			if ( preg_grep( '/snapshot|source stream|export|packaging|staging|replacing|restor|backup|apply/i', $phases ) ) {
				continue; }
			CSM_Transport::request( $peer, 'cancel', array( 'id' => $id ), null, null, 8 );
			$released = CSM_Transport::request(
				$peer,
				'bundle_discard',
				array(
					'id'              => $id,
					'comparison_only' => true,
				),
				null,
				null,
				8
			);
			if ( ( $released['comparison_cleared'] ?? true ) !== false ) {
				++$cleared; }
		}
		return array(
			'cleared'  => $cleared,
			'checked'  => $offset + count( $batch ),
			'total'    => count( $ids ),
			'continue' => $offset + count( $batch ) < count( $ids ),
		);
	}

	/**
	 * Check or install a peer Trickle build through its supported update protocol.
	 *
	 * @param string $action Supported controller, peer or retained-transfer operation.
	 * @param array  $data Operation-specific request fields, validated by the receiving operation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 * @throws Throwable If underlying migration work fails and its original error is rethrown.
	 */
	private static function update_remote( string $action, array $data ): array {
		$peer = self::peer( $data['site'] ?? '' );
		self::assert_remote( $peer );
		try {
			$remote = CSM_Transport::request( $peer, 'version', array( 'update_check' => 'remote_update_info' === $action ) ); } catch ( Throwable $e ) {
			if ( ! str_contains( $e->getMessage(), 'Unknown action' ) && ! str_contains( $e->getMessage(), 'HTTP 404' ) ) {
				throw $e; }
			$remote = CSM_Transport::request( $peer, 'manifest' );
			}
			self::assert_remote( $peer, $remote );
			if ( ! empty( $remote['remote_build_update'] ) ) {
				if ( 'remote_update_info' === $action ) {
					$info     = array_key_exists( 'ready', $remote ) ? $remote : CSM_Transport::request( $peer, 'build_info' );
					$eligible = ! empty( $info['ready'] ) && ! empty( $info['can_update_trickle'] ) && ! get_option( '_csm_control' );
					return $info + array(
						'target'               => CSM_VERSION,
						'target_build'         => CSM_Updates::fingerprint(),
						'can_update_to_target' => $eligible,
						'reason'               => $info['blocked_reason'] ? $info['blocked_reason'] : 'Install the exact local Trickle build.',
					);
				}
				if ( get_option( '_csm_control' ) ) {
					throw new RuntimeException( 'Finish the retained transfer before updating Trickle.' );
				}
				$binary  = ! empty( $remote['binary_build_update'] );
				$package = CSM_Updates::package( $binary );
				if ( ( $remote['plugin_version'] ?? null ) === $package['target'] && ( $remote['trickle_build'] ?? null ) === $package['build'] ) {
					return array(
						'installed'     => CSM_VERSION,
						'updated'       => false,
						'trickle_build' => $package['build'],
					);
				}
				$data = $package + array(
					'from'       => $remote['plugin_version'],
					'from_build' => $remote['trickle_build'],
				);
				if ( $binary ) {
					$bytes = $data['package'];
					unset( $data['package'] );
					CSM_Transport::request(
						$peer,
						'update_trickle_zip',
						$data,
						( static function () use ( $bytes ) {
							yield $bytes;
						} )()
					);
				} else {
					CSM_Transport::request( $peer, 'update_trickle_build', $data ); }
				$fresh = CSM_Transport::request( $peer, 'version' );
				self::assert_remote( $peer, $fresh );
				if ( ( $fresh['plugin_version'] ?? null ) !== CSM_VERSION || ! hash_equals( $package['build'], $fresh['trickle_build'] ?? '' ) ) {
					throw new RuntimeException( 'Remote build verification failed. Refresh versions before migrating.' );
				}
				if ( ! hash_equals( $package['build'], CSM_Updates::fingerprint() ) ) {
					throw new RuntimeException( 'Local Trickle files changed during installation. Install the local build again.' );
				}
				return array(
					'installed'     => $fresh['plugin_version'],
					'updated'       => true,
					'trickle_build' => $fresh['trickle_build'],
				);
			}
			if ( ( $remote['remote_update'] ?? 0 ) !== 1 ) {
				throw new RuntimeException( 'This remote Trickle version does not support remote updates. Install the current Trickle ZIP there once to enable this feature.' ); }
			if ( 'remote_update_info' === $action ) {
				$info     = CSM_Transport::request( $peer, 'update_info' );
				$eligible = ! empty( $info['ready'] ) && ! empty( $info['can_update_trickle'] ) && ! empty( $info['file_modifications'] ) && CSM_VERSION === $info['release'] && version_compare( $info['installed'], CSM_VERSION, '<' );
				if ( empty( $info['ready'] ) ) {
					$reason = $info['blocked_reason']; } elseif ( CSM_VERSION !== $info['release'] ) {
								$reason = 'The JSON feed publishes ' . $info['release'] . '; this site requires ' . CSM_VERSION . '. Publish the matching release or update both sites manually.'; } elseif ( version_compare( $info['installed'], CSM_VERSION, '>' ) ) {
						$reason = 'The remote is newer. Update this site first; remote downgrades are not allowed.'; } elseif ( empty( $info['file_modifications'] ) ) {
									$reason = 'WordPress disallows file modifications on the remote site.'; } elseif ( empty( $info['can_update_trickle'] ) ) {
							$reason = 'Use an administrator or read/write connection key to update Trickle.'; } else {
										$reason = 'The matching published release is available. Updating Trickle does not start a migration.'; }
							return $info + array(
								'target'               => CSM_VERSION,
								'can_update_to_target' => $eligible,
								'reason'               => $reason,
							);
			}
			if ( get_option( '_csm_control' ) ) {
				throw new RuntimeException( 'Finish and discard the retained transfer before updating the remote plugin.' ); }
			if ( ( $remote['plugin_version'] ?? '' ) === CSM_VERSION ) {
				return array(
					'installed' => CSM_VERSION,
					'updated'   => false,
				); }
			if ( version_compare( $remote['plugin_version'], CSM_VERSION, '>' ) ) {
				throw new RuntimeException( 'The remote Trickle is newer. Update this site first; remote downgrades are not allowed.' ); }
			CSM_Transport::request(
				$peer,
				'update_trickle',
				array(
					'target' => CSM_VERSION,
					'from'   => $remote['plugin_version'],
				)
			);
		$version = CSM_Transport::request( $peer, 'version' );
		self::assert_remote( $peer, $version );
		CSM_Updates::assert_version( $version['plugin_version'] ?? null );
		return array(
			'installed' => $version['plugin_version'],
			'updated'   => true,
		);
	}

	/**
	 * Advance a retained transfer using the compatibility transport.
	 *
	 * @param array  &$control Retained local controller state for this transfer.
	 * @param string $kind Component or stream kind selected by the caller.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function transfer_legacy( array &$control, string $kind ): array {
		$peer = $control['peer'];
		$pull = 'pull' === $control['direction'];
		$id   = $control['id'];
		if ( ! in_array( $kind, CSM_Plugin::kinds( $control['selection'] ), true ) ) {
			throw new RuntimeException( 'Invalid stream.' ); }
		$export_selection = $control['selection'];
		if ( 'files' === $kind && CSM_Files::compare_media( $export_selection ) ) {
			CSM_Progress::start( $id, 'Comparing media years, then differing months and files' );
			$comparison                      = CSM_Media::compare( $peer, $pull, false, $export_selection );
			$export_selection['media']       = 'compare';
			$export_selection['media_delta'] = $comparison['delta'];
			$control['media_comparison']     = $comparison['stats'];
			update_option( '_csm_control', $control, false );
		}
		if ( 'files' === $kind && ( ! empty( $export_selection['plugins'] ) || ! empty( $export_selection['themes'] ) ) ) {
			CSM_Progress::start( $id, 'Comparing plugin and theme files' );
			$comparison       = CSM_Components::compare( $peer, $pull, $export_selection );
			$export_selection = CSM_Components::selection( $export_selection, $comparison );
		}
		if ( $pull ) {
			CSM_Progress::start( $id, 'Downloading stream' );
			$path = CSM_Support::private_dir() . '/' . $id . '-incoming';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native handles retain offsets and locks across bounded streaming steps.
			$fp = fopen( $path, 'w+b' );
			if ( ! $fp ) {
				throw new RuntimeException( 'Cannot create incoming stream storage.' ); }
			try {
				unset( $export_selection['replacements'] );
				CSM_Transport::request(
					$peer,
					'export',
					array(
						'selection'    => $export_selection,
						'kind'         => $kind,
						'progress_id'  => $id,
						'progress_run' => CSM_Progress::run(),
					),
					null,
					$fp
				);
				rewind( $fp );
				$summary = CSM_Plugin::summary( CSM_Plugin::receive( CSM_Jobs::get( $id ), $kind, $fp ) );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native handle owned by this stream or lock.
				fclose( $fp );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the validated local file during cleanup or recoverable publication.
				unlink( $path ); }
		} else {
			CSM_Progress::start( $id, 'Exporting stream' );
			$generator = 'database' === $kind ? CSM_Database::stream( $control['selection'] ) : CSM_Files::stream( $export_selection );
			$summary   = CSM_Transport::request(
				$peer,
				'receive',
				array(
					'id'           => $id,
					'kind'         => $kind,
					'progress_run' => CSM_Progress::run(),
				),
				CSM_Support::gzip( $generator )
			);
			CSM_Progress::finish( ucfirst( $kind ) . ' sent and verified' );
		}
		return $summary;
	}

	/**
	 * Dispatch supported connection, selection, transfer and settings operations.
	 *
	 * @param string $action Supported controller, peer or retained-transfer operation.
	 * @param array  $data Operation-specific request fields, validated by the receiving operation.
	 * @throws RuntimeException If the operation fails validation or cannot complete safely.
	 */
	private static function operate( string $action, array $data ): array {
		// A cancellation can clear control between retries in this same PHP request.
		wp_cache_delete( '_csm_control', 'options' );
		if ( 'recover_destination' === $action ) {
			$id = get_option( '_csm_active_job' );
			if ( ! $id ) {
				return array( 'status' => 'idle' ); }
			$job = CSM_Jobs::get( $id );
			if ( ! in_array( $job['status'], array( 'applying', 'backup_copy', 'restoring' ), true ) ) {
				return CSM_Plugin::summary( $job ); }
			delete_option( '_csm_recovery_blocked_' . $id );
			delete_option( '_csm_recovery_attempts_' . $id );
			CSM_Support::work( $id, false );
			CSM_Progress::start( $id, 'Recovering interrupted transfer' );
			$restore = get_option( '_csm_backup_restore' );
			return ( $restore['job_id'] ?? '' ) === $id ? CSM_Backups::restore( $restore['backup_id'] ) : CSM_Plugin::rollback( $job );
		}
		if ( in_array( $action, array( 'prepare', 'select', 'update_remote', 'restore_backup' ), true ) ) {
			$previous = get_option( '_csm_control' );
			if ( $previous ) {
				self::finish( $previous );
			}
		}
		if ( in_array( $action, array( 'backups', 'restore_backup', 'backup_progress' ), true ) ) {
			$site = $data['site'] ?? '';
			if ( 'backups' === $action ) {
				return '' === $site ? CSM_Backups::listing() : CSM_Transport::request( self::peer( $site ), 'backups' ); }
			if ( 'backup_progress' === $action ) {
				return '' === $site ? CSM_Progress::read( $data['id'] ?? '' ) : CSM_Transport::request( self::peer( $site ), 'progress', array( 'id' => $data['id'] ?? '' ) ); }
			CSM_Progress::start( $data['id'] ?? '', 'Restoring saved backup' );
			return '' === $site ? CSM_Backups::restore( $data['id'] ?? '' ) : CSM_Transport::request(
				self::peer( $site ),
				'restore_backup',
				array(
					'id'           => $data['id'] ?? '',
					'progress_run' => CSM_Progress::run(),
				)
			);
		}
		if ( 'compare_component' === $action ) {
			if ( self::session() || get_option( '_csm_active_job' ) ) {
				throw new RuntimeException( 'Finish the retained transfer before comparing files.' ); }
			$kind       = $data['kind'] ?? '';
			$id         = $data['component'] ?? '';
			$comparison = $data['comparison'] ?? '';
			if ( ! in_array( $data['direction'] ?? '', array( 'push', 'pull' ), true ) || ! in_array( $kind, array( 'plugins', 'themes' ), true ) || ! is_string( $id ) || ! is_string( $comparison ) || ! preg_match( '/^[a-f0-9]{32}$/D', $comparison ) ) {
				throw new RuntimeException( 'Invalid component comparison.' ); }
			$inventory = CSM_Files::inventory( false, false );
			if ( ! in_array( $id, array_column( array_filter( $inventory[ $kind ], static fn( $item )=>empty( $item['protected'] ) ), 'id' ), true ) ) {
				// A new component being pulled may not exist locally yet. Validate it against the authenticated source.
				if ( ( $data['direction'] ?? '' ) !== 'pull' || in_array( $id, array_column( $inventory[ $kind ], 'id' ), true ) ) {
					throw new RuntimeException( 'Component cannot be compared on this site.' ); }
				$remote_inventory = CSM_Transport::request( self::peer( $data['site'] ?? '' ), 'manifest', array(), null, null, 15 );
				if ( ! in_array( $id, array_column( array_filter( $remote_inventory[ $kind ] ?? array(), static fn( $item )=>empty( $item['protected'] ) ), 'id' ), true ) ) {
					throw new RuntimeException( 'Component cannot be compared on the source site.' ); }
			}
			$selection = array(
				$kind             => array( $id ),
				'media'           => 'none',
				'comparison_id'   => $comparison,
				'comparison_only' => true,
			);
			$peer      = self::peer( $data['site'] ?? '' );
			$local     = CSM_Components::inventory(
				array(
					'selection' => $selection,
					'source'    => ( $data['direction'] ?? '' ) === 'push',
				)
			);
			$remote    = CSM_Transport::request(
				$peer,
				'component_hashes',
				array(
					'selection' => $selection,
					'source'    => ( $data['direction'] ?? '' ) === 'pull',
				),
				null,
				null,
				15
			);
			if ( ! empty( $remote['continue'] ) ) {
				return array( 'continue' => true ); }
			$key  = $kind . '/' . $id;
			$pull = ( $data['direction'] ?? '' ) === 'pull';
			return array(
				'source'      => ( $pull ? $remote : $local )['components'][ $key ] ?? null,
				'destination' => ( $pull ? $local : $remote )['components'][ $key ] ?? null,
			);
		}
		if ( 'warm_media' === $action ) {
			if ( self::session() || get_option( '_csm_active_job' ) ) {
				throw new RuntimeException( 'Finish the retained transfer before comparing media.' ); }
			$id        = $data['comparison'] ?? '';
			$direction = $data['direction'] ?? '';
			if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! in_array( $direction, array( 'push', 'pull' ), true ) ) {
				throw new RuntimeException( 'Invalid media comparison.' ); }
			$result = CSM_Media::compare(
				self::peer( $data['site'] ?? '' ),
				'pull' === $direction,
				false,
				array(
					'media'           => 'all',
					'comparison_id'   => $id,
					'comparison_only' => true,
				)
			);
			return array( 'stats' => $result['stats'] );
		}
		if ( 'preset' === $action ) {
			$name    = $data['preset'] ?? '';
			$catalog = CSM_Presets::catalog();
			if ( ! is_string( $name ) || ! isset( $catalog[ $name ] ) ) {
				throw new RuntimeException( 'Choose a supported preset.' ); }
			$inventory = self::inventory( self::peer( $data['site'] ?? '' ) );
			$flags     = CSM_Presets::resolve( $name, $inventory );
			$selection = array(
				'media'     => 'none',
				'media_ids' => array(),
				'replace'   => true,
			);
			foreach ( array( 'tables', 'plugins', 'themes' ) as $kind ) {
				$selection[ $kind ] = '' === $flags[ $kind ] ? array() : explode( ',', $flags[ $kind ] ); }
			return array(
				'direction' => $catalog[ $name ]['direction'],
				'selection' => $selection,
			);
		}
		if ( in_array( $action, array( 'cancel', 'retry_state' ), true ) ) {
			$control = get_option( '_csm_control' );
			if ( ! $control || ! hash_equals( $control['id'], $data['id'] ?? '' ) ) {
				throw new RuntimeException( 'This transfer is not the current local session.' ); }
			$id = $control['id'];
			if ( 'cancel' === $action ) {
				CSM_Support::cancel( $id );
				delete_option( '_csm_cancel_attempts_' . $id );
				if ( ! wp_next_scheduled( 'trickle_cancel_transfer', array( $id ) ) ) {
					wp_schedule_single_event( time() + 5, 'trickle_cancel_transfer', array( $id ) ); }
				self::defer_source_cleanup( $control['peer'], $id );
				try {
					CSM_Transport::request( $control['peer'], 'cancel', array( 'id' => $id ), null, null, 5 ); } catch ( Throwable $e ) {
					CSM_Log::write(
						'error',
						'Remote cancellation pending',
						array(
							'transfer_id' => $id,
							'error'       => $e->getMessage(),
						)
					); }
					return array(
						'cancel_requested' => true,
						'state'            => self::state(),
					);
			}
			$path = CSM_Support::private_dir() . '/' . $id . '-retry.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local file or input-stream bytes; no outbound HTTP request is made.
			$state = is_file( $path ) ? json_decode( file_get_contents( $path ), true ) : array(
				'since'    => time(),
				'failures' => 0,
				'stamp'    => '',
			);
			$p     = CSM_Progress::read( $id );
			$stamp = CSM_Support::json( array( $p['phase'] ?? '', $p['component'] ?? '', $p['count'] ?? 0, CSM_Segments::received_bytes( $id, 'database' ), CSM_Segments::received_bytes( $id, 'files' ) ) );
			if ( $stamp !== $state['stamp'] ) {
				$state = array(
					'since'    => time(),
					'failures' => 0,
					'stamp'    => $stamp,
				); }
			if ( ! empty( $data['failed'] ) ) {
				++$state['failures']; }
			$stalled = $state['failures'] >= 5 || time() - $state['since'] >= 180;
			if ( $stalled ) {
				self::operate( 'cancel', array( 'id' => $id ) ); }
			CSM_Support::atomic_json( $path, $state );
			return array(
				'stopped'  => $stalled,
				'failures' => $state['failures'],
			);
		}
		if ( 'diagnostics' === $action ) {
			return CSM_Log::report( $data['details'] ?? array() ); }
		if ( 'logs' === $action ) {
			return array( 'entries' => CSM_Log::entries() ); }
		if ( 'state' === $action ) {
			return self::state(); }
		if ( 'recent' === $action ) {
			return self::recent( $data['id'] ?? '' ); }
		if ( 'keys' === $action ) {
			return array( 'keys' => CSM_Access::list() ); }
		if ( 'issue_key' === $action ) {
			return CSM_Access::issue( $data['name'] ?? '', ! empty( $data['read'] ), ! empty( $data['write'] ), (int) ( $data['days'] ?? 30 ) ); }
		if ( 'revoke_key' === $action ) {
			CSM_Access::revoke( $data['id'] ?? '' );
			return array( 'keys' => CSM_Access::list() ); }
		if ( 'transfer_settings' === $action ) {
			$defaults = get_option( '_csm_transfer_defaults', array() ) + array( 'transport' => 'stream' );
			if ( array_key_exists( 'transport', $data ) ) {
				if ( get_option( '_csm_control' ) ) {
					throw new RuntimeException( 'Finish the current transfer before changing its transfer method.' ); }
				if ( ! in_array( $data['transport'], array( 'stream', 'chunks' ), true ) ) {
					throw new RuntimeException( 'Choose automatic or chunked transport.' ); }
				$defaults['transport'] = $data['transport'];
			}
			foreach ( array( 'request_interval', 'setup_request_interval' ) as $key ) {
				if ( ! array_key_exists( $key, $data ) ) {
					continue; }
				$value = $data[ $key ];
				if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < 0 || (float) $value > 60 ) {
					throw new RuntimeException( 'Request spacing must be between 0 and 60 seconds.' ); }
				$defaults[ $key ] = (float) $value;
			}
			update_option( '_csm_transfer_defaults', $defaults, false );
			return $defaults;
		}
		if ( 'settings' === $action ) {
			update_option(
				'_csm_settings',
				array(
					'pull' => ! empty( $data['pull'] ),
					'push' => ! empty( $data['push'] ),
				),
				false
			);
			if ( ! empty( $data['rotate'] ) ) {
				update_option( '_csm_key', bin2hex( random_bytes( 32 ) ), false );
				delete_option( '_csm_tokens' ); }
			return array( 'pairing' => CSM_Plugin::pairing() );
		}
		if ( 'connect' === $action ) {
			$peer  = CSM_Plugin::parse_pairing( $data['pairing'] ?? '' );
			$id    = self::site_id( $peer['url'] );
			$peers = self::peers();
			if ( isset( $data['site'] ) && ( ! is_string( $data['site'] ) || ! isset( $peers[ $data['site'] ] ) || $data['site'] !== $id ) ) {
				throw new RuntimeException( 'This code is for a different URL. Add a new connection instead.' ); }
			$auth = array_key_exists( 'http_auth', $data ) ? $data['http_auth'] : ( $peers[ $id ]['http_auth'] ?? array() );
			if ( ! is_array( $auth ) ) {
				throw new RuntimeException( 'Invalid HTTP Basic Auth settings.' ); }
			CSM_Transport::http_auth( $auth );
			if ( $auth ) {
				$peer['http_auth'] = array_intersect_key( $auth, array_flip( array( 'username', 'password' ) ) ); }
			self::assert_remote( $peer );
			$remote = CSM_Transport::request( $peer, 'manifest' );
			self::assert_remote( $peer, $remote );
			$name         = sanitize_text_field( $data['name'] ?? '' );
			$peer        += array(
				'id'                   => $id,
				'name'                 => $name ? $name : ( $peers[ $id ]['name'] ?? ( ( $remote['name'] ?? '' ) ? $remote['name'] : $peer['url'] ) ),
				'icon'                 => esc_url_raw( $remote['icon'] ?? '', array( 'http', 'https' ) ),
				'instance_fingerprint' => $remote['instance_fingerprint'] ?? '',
			);
			$peers[ $id ] = $peer;
			update_option( '_csm_peers', $peers, false );
			$control = get_option( '_csm_control' );
			if ( ! $control || $control['peer']['url'] === $peer['url'] ) {
				update_option( '_csm_peer', $peer, false );
				if ( $control ) {
					$control['peer'] = $peer;
					update_option( '_csm_control', $control, false ); }
			}
			return array(
				'saved' => $id,
				'state' => self::state(),
			);
		}
		if ( in_array( $action, array( 'rename_connection', 'remove_connection' ), true ) ) {
			if ( get_option( '_csm_control' ) || get_option( '_csm_active_job' ) ) {
				throw new RuntimeException( 'Finish and discard the retained transfer before managing saved connections.' ); }
			$peers = self::peers();
			$id    = $data['site'] ?? '';
			if ( ! is_string( $id ) || ! isset( $peers[ $id ] ) ) {
				throw new RuntimeException( 'Saved connection not found. Refresh the site list.' ); }
			$selected = get_option( '_csm_peer' );
			if ( 'rename_connection' === $action ) {
				$name = $data['name'] ?? '';
				if ( ! is_string( $name ) || strlen( $name ) > 480 ) {
					throw new RuntimeException( 'Enter a connection label.' );
				}
				$name = trim( sanitize_text_field( $name ) );
				if ( '' === $name ) {
					throw new RuntimeException( 'Enter a connection label.' ); }
				$peers[ $id ]['name'] = $name;
				if ( $selected && self::site_id( $selected['url'] ) === $id ) {
					update_option( '_csm_peer', $peers[ $id ], false ); }
			} else {
				unset( $peers[ $id ] );
				// Remove the legacy selected record too, or peers() would recreate the connection.
				if ( $selected && self::site_id( $selected['url'] ) === $id ) {
					delete_option( '_csm_peer' );
					if ( $peers ) {
						update_option( '_csm_peer', reset( $peers ), false ); }
				}
			}
			update_option( '_csm_peers', $peers, false );
			return array( 'state' => self::state() );
		}
		if ( 'select' === $action ) {
			if ( get_option( '_csm_control' ) ) {
				throw new RuntimeException( 'Finish and discard the retained transfer before changing remote sites. Its recovery controls stay attached to its original site.' ); }
			$peer = self::peer( $data['site'] ?? '' );
			update_option( '_csm_peer', $peer, false );
			return self::state();
		}
		if ( 'estimates' === $action ) {
			$peer = self::peer( $data['site'] ?? '' );
			self::assert_remote( $peer );
			return array(
				'local'  => CSM_Estimates::read( true ),
				'remote' => CSM_Transport::request( $peer, 'estimates' ),
			);
		}
		if ( 'manifest' === $action ) {
			$session = self::session();
			$peer    = self::peer( $session['remote_id'] ?? ( $data['site'] ?? '' ) );
			return self::inventory( $peer, ! empty( $data['refresh'] ) );
		}
		if ( in_array( $action, array( 'retained_sources', 'discard_source_preparation' ), true ) ) {
			$previous = $GLOBALS['_csm_credential'] ?? null;
			if ( null === $previous ) {
				$GLOBALS['_csm_credential'] = array(
					'id'     => 'local',
					'master' => true,
				); }
			try {
				if ( 'discard_source_preparation' === $action ) {
					CSM_Segments::discard_preparation( $data['id'] ?? '' ); }
				return array( 'sources' => CSM_Segments::retained_sources() );
			} finally {
				if ( null === $previous ) {
					unset( $GLOBALS['_csm_credential'] );
				} else {
					$GLOBALS['_csm_credential'] = $previous; }
			}
		}
		if ( 'clear_update_comparisons' === $action ) {
			return self::clear_update_comparisons( $data ); }
		if ( in_array( $action, array( 'remote_update_info', 'update_remote' ), true ) ) {
			return self::update_remote( $action, $data ); }
		if ( 'media' === $action ) {
			$session   = self::session();
			$direction = $session['direction'] ?? ( $data['direction'] ?? '' );
			if ( ! in_array( $direction, array( 'push', 'pull' ), true ) ) {
				throw new RuntimeException( 'Choose push or pull.' ); }
			$query = array(
				'page' => (int) ( $data['page'] ?? 1 ),
				'ids'  => $data['ids'] ?? array(),
			);
			return 'push' === $direction ? CSM_Files::media( $query['page'], $query['ids'] ) : CSM_Transport::request( self::peer( $session['remote_id'] ?? ( $data['site'] ?? '' ) ), 'media', $query );
		}
		if ( 'review' === $action ) {
			$peer = self::peer( $data['site'] ?? '' );
			self::assert_remote( $peer );
			if ( ! in_array( $data['direction'] ?? '', array( 'push', 'pull' ), true ) ) {
				throw new RuntimeException( 'Choose push or pull.' ); }
			return self::review( $peer, 'pull' === $data['direction'], $data['selection'] ?? array(), $data['git_confirmed'] ?? array(), null, ! empty( $data['measure_images'] ) );
		}
		if ( 'prepare' === $action ) {
			return self::prepare_transfer( $data ); }
		$control = get_option( '_csm_control' );
		if ( ! $control && 'recover' === $action && ! empty( $data['cancel'] ) && preg_match( '/^[a-f0-9]{32}$/D', $data['id'] ?? '' ) && CSM_Support::is_cancelled( $data['id'] ) ) {
			return array(
				'status' => 'cancelled',
				'state'  => self::state(),
			); }
		if ( ! $control || ! hash_equals( $control['id'], $data['id'] ?? '' ) ) {
			throw new RuntimeException( 'This transfer is not the current local session.' ); }
		$peer = $control['peer'];
		$pull = 'pull' === $control['direction'];
		$id   = $control['id'];
		if ( 'finish' === $action ) {
			return self::finish( $control ); }
		if ( 'recover' === $action ) {
			if ( ! empty( $data['cancel'] ) ) {
				CSM_Support::cancel( $id );
				try {
					CSM_Transport::request( $peer, 'cancel', array( 'id' => $id ), null, null, 5 ); } catch ( Throwable $error ) {
					self::defer_source_cleanup( $peer, $id ); }
			}
			CSM_Support::work( $id, false );
			try {
				$current = $pull ? CSM_Plugin::summary( CSM_Jobs::get( $id ) ) : CSM_Transport::request( $peer, 'status', array( 'id' => $id ) );
			} catch ( RuntimeException $error ) {
				// A restored peer can lose its job while this controller still retains the session.
				if ( empty( $data['cancel'] ) || $error instanceof CSM_Network_Error || 'Transfer not found.' !== $error->getMessage() || ( $pull && ( get_option( '_csm_active_job' ) === $id || ( get_option( '_csm_maintenance', array() )['id'] ?? '' ) === $id ) ) ) {
					throw $error;
				}
				if ( ! empty( $control['segmented'] ) ) {
					if ( $pull ) {
						self::defer_source_cleanup( $peer, $id );
					} else {
						CSM_Segments::cleanup( $id );
					}
				}
				CSM_Progress::remove( $id );
				self::remember( $control, array( 'status' => 'cancelled' ) );
				delete_option( '_csm_cancel_attempts_' . $id );
				wp_clear_scheduled_hook( 'trickle_cancel_transfer', array( $id ) );
				delete_option( '_csm_control' );
				return array(
					'status' => 'cancelled',
					'notice' => 'Destination transfer no longer exists. Local session cleared; destination recovery was not verified.',
					'state'  => self::state(),
				);
			}
			if ( in_array( $current['status'], array( 'applying', 'restoring' ), true ) ) {
				return self::operate( 'rollback', array( 'id' => $id ) ); }
			if ( 'staging' === $current['status'] && ! empty( $data['cancel'] ) ) {
				self::operate( 'discard', array( 'id' => $id ) );
				return array(
					'status' => 'cancelled',
					'state'  => self::state(),
				); }
			return $current + array( 'state' => self::state() );
		}
		if ( in_array( $action, array( 'preflight', 'transfer', 'commit' ), true ) ) {
			CSM_Support::work( $id );
			CSM_Support::check_cancel();
			self::assert_remote( $peer );
			CSM_Updates::assert_job( $control ); }
		if ( 'commit' === $action && ( $pull || empty( $control['combined_setup'] ) ) ) {
			$version = CSM_Transport::request( $peer, 'version', array( 'id' => $id ) );
			self::assert_remote( $peer, $version );
			CSM_Updates::assert_version( $version['plugin_version'] ?? null );
			CSM_Updates::assert_build( $version ); }
		if ( 'preview' === $action ) {
			return $pull ? CSM_Plugin::preview_page( CSM_Jobs::get( $id ), (int) ( $data['offset'] ?? 0 ) ) : CSM_Transport::request(
				$peer,
				'preview',
				array(
					'id'     => $id,
					'offset' => (int) ( $data['offset'] ?? 0 ),
				)
			); }
		if ( 'progress' === $action ) {
			return self::progress( $control ); }
		if ( 'preflight' === $action ) {
			return self::segment_step( $control, $data['kind'] ?? '', true ); }
		if ( 'transfer' === $action && ! empty( $control['segmented'] ) ) {
			return self::segment_step( $control, $data['kind'] ?? '' ); }
		if ( 'transfer' === $action ) {
			$summary = self::transfer_legacy( $control, $data['kind'] ?? '' );
		} elseif ( 'commit' === $action ) {
			CSM_Progress::start( $id, 'Waiting for destination' );
			$summary = $pull ? CSM_Plugin::commit( CSM_Jobs::get( $id ) ) : CSM_Transport::request(
				$peer,
				'commit',
				array(
					'id'           => $id,
					'progress_run' => CSM_Progress::run(),
				)
			);
			if ( 'applied' === $summary['status'] ) {
				CSM_Progress::finish( 'Transfer complete' );
				$history = get_option( '_csm_history', array() );
				if ( in_array( $control['selection']['media'] ?? 'none', array( 'all', 'changed' ), true ) && ! isset( $control['media_comparison'] ) ) {
					$history[ $control['direction'] . ':' . $peer['url'] ] = $summary['media_watermark']; }
				update_option( '_csm_history', $history, false );
			}
		} elseif ( 'rollback' === $action ) {
			CSM_Progress::start( $id, 'Restoring destination backup' );
			$summary = $pull ? CSM_Plugin::rollback( CSM_Jobs::get( $id ) ) : CSM_Transport::request(
				$peer,
				'rollback',
				array(
					'id'           => $id,
					'progress_run' => CSM_Progress::run(),
				)
			);
			if ( 'restored' === $summary['status'] ) {
				CSM_Progress::finish( 'Destination restored' );
				update_option( '_csm_history', $control['previous_history'], false ); }
		} elseif ( 'discard' === $action ) {
			if ( $pull ) {
				CSM_Plugin::discard( CSM_Jobs::get( $id ) );
				if ( ! empty( $control['segmented'] ) ) {
					try {
						CSM_Transport::request( $peer, 'bundle_discard', array( 'id' => $id ) ); } catch ( Throwable $e ) {
						self::defer_source_cleanup( $peer, $id );
						CSM_Log::write(
							'error',
							'Source stream cleanup deferred',
							array(
								'transfer_id' => $id,
								'error'       => $e->getMessage(),
							)
						); }
				}
			} else {
				CSM_Transport::request( $peer, 'discard', array( 'id' => $id ) );
				if ( ! empty( $control['segmented'] ) ) {
					CSM_Segments::cleanup( $id ); }
			}
			CSM_Progress::remove( $id );
			if ( CSM_Support::is_cancelled( $id ) ) {
				$recent = get_option( '_csm_recents', array() );
				if ( isset( $recent[ $id ] ) ) {
					$recent[ $id ]['status'] = 'cancelled';
					update_option( '_csm_recents', $recent, false ); }
			}
			delete_option( '_csm_cancel_attempts_' . $id );
			wp_clear_scheduled_hook( 'trickle_cancel_transfer', array( $id ) );
			delete_option( '_csm_control' );
			return array();
		} elseif ( 'status' === $action ) {
			$summary             = $pull ? CSM_Plugin::summary( CSM_Jobs::get( $id ) ) : CSM_Transport::request( $peer, 'status', array( 'id' => $id ) );
			$summary['progress'] = self::progress( $control );
			$summary['timeline'] = self::timeline( $control );
			return $summary + array(
				'health'           => $control['health'] ?? null,
				'media_comparison' => $control['media_comparison'] ?? null,
				'state'            => self::state(),
			);
		} else {
			throw new RuntimeException( 'Unknown operation.' ); }
		self::remember( $control, $summary );
		return $summary + array(
			'health'           => $control['health'] ?? null,
			'media_comparison' => $control['media_comparison'] ?? null,
			'state'            => self::state(),
		);
	}
}

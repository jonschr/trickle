<?php
/**
 * Source plugin activation selection, application and recovery.
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;

/**
 * Source plugin activation selection, application and recovery.
 */
final class CSM_Activation {
	/**
	 * Validate and deduplicate relative plugin entry-point filenames.
	 *
	 * @param array $plugins Relative plugin entry-point filenames.
	 *
	 * @return array Unique relative plugin entry-point filenames.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function validate( $plugins ): array {
		if ( ! is_array( $plugins ) ) {
			throw new RuntimeException( 'Invalid source plugin activation list.' ); }
		foreach ( $plugins as $plugin ) {
			if ( ! is_string( $plugin ) || ! str_ends_with( $plugin, '.php' ) ) {
				throw new RuntimeException( 'Invalid active plugin filename.' ); }
			CSM_Files::safe_relative( $plugin );
		}
		return array_values( array_unique( $plugins ) );
	}

	/**
	 * Read the real active-plugin list outside the migration isolation filter.
	 *
	 * @return array Actual destination active-plugin filenames.
	 */
	public static function current(): array {
		$filter = $GLOBALS['_csm_active_plugins_filter'] ?? null;
		if ( ! $filter && defined( 'CSM_ORIGINAL_ACTIVE_PLUGINS' ) ) {
			return self::validate( CSM_ORIGINAL_ACTIVE_PLUGINS ); }
		if ( $filter ) {
			remove_filter( 'option_active_plugins', $filter, PHP_INT_MAX ); }
		try {
			return self::validate( get_option( 'active_plugins', array() ) ); } finally {
			if ( $filter ) {
				add_filter( 'option_active_plugins', $filter, PHP_INT_MAX ); }
			}
	}

	/**
	 * Validate and default the active-plugin synchronization preference.
	 *
	 * @param array $selection Approved component selection and activation preferences.
	 *
	 * @return array Selection with a validated synchronization preference.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	public static function selection( array $selection ): array {
		if ( isset( $selection['sync_active_plugins'] ) && ! is_bool( $selection['sync_active_plugins'] ) ) {
			throw new RuntimeException( 'Plugin activation setting must be true or false.' ); }
		$selection['sync_active_plugins'] = ! empty( $selection['tables'] ) && ( $selection['sync_active_plugins'] ?? true );
		return $selection;
	}

	/**
	 * Capture the approved source active-plugin list in the destination job.
	 *
	 * @param array &$job Destination transfer record, including recovery state.
	 * @param array $header Verified source stream metadata.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	public static function source( array &$job, array $header ): void {
		if ( empty( $job['selection']['tables'] ) || empty( $job['selection']['sync_active_plugins'] ) || ! array_key_exists( 'active_plugins', $header ) ) {
			return; }
		$plugins    = self::validate( $header['active_plugins'] );
		$own        = plugin_basename( CSM_FILE );
		$source_own = $header['trickle_plugin'] ?? $own;
		$plugins    = array_values( array_unique( array_map( static fn( $plugin ) => $plugin === $source_own ? $own : $plugin, $plugins ) ) );
		if ( ! in_array( $own, $plugins, true ) ) {
			$plugins[] = $own; }
		if ( isset( $job['source_active_plugins'] ) && $job['source_active_plugins'] !== $plugins ) {
			throw new RuntimeException( 'Source plugin activation changed between streams. Start the transfer again.' ); }
		$job['source_active_plugins'] = $plugins;
	}

	/**
	 * Identify linked destination plugins whose activation must stay local.
	 *
	 * @param array $selection Approved transfer selection.
	 * @param array $plugins Destination plugin inventory, including broken shortcuts.
	 * @return array Protected plugin component identifiers.
	 */
	public static function preserved( array $selection, array $plugins ): array {
		return array_values(
			array_column(
				array_filter(
					$plugins,
					static function ( $plugin ) use ( $selection ) {
						$component = 'plugins/' . $plugin['id'];
						return ! empty( $plugin['symlinks'] ) && ( ! in_array( $plugin['id'], $selection['plugins'] ?? array(), true ) || ! in_array( $component, $selection['overwrite_symlinks'] ?? array(), true ) || CSM_Files::skipped( $component, $selection ) );
					}
				),
				'id'
			)
		);
	}

	/**
	 * Record destination activation state before changing installed plugins.
	 *
	 * @param array &$job Destination transfer record, including recovery state.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	public static function capture( array &$job ): void {
		if ( empty( $job['selection']['tables'] ) || empty( $job['selection']['sync_active_plugins'] ) ) {
			return; }
		if ( ! isset( $job['source_active_plugins'] ) ) {
			throw new RuntimeException( 'Source plugin activation is unavailable. Update both sites and start the transfer again.' ); }
		$job['active_plugins_before'] = self::current();
		$job['activation_preserved']  = self::preserved( $job['selection'], CSM_Files::inventory( false, false )['plugins'] );
	}

	/**
	 * Compute the exact activation list shared by apply and installed-state verification.
	 *
	 * @param array $job Destination job with source, missing and preserved plugin state.
	 * @return array Expected active plugin entry points in their stored order.
	 */
	public static function expected( array $job ): array {
		$preserved = static fn( $plugin ) => in_array( explode( '/', $plugin )[0], $job['activation_preserved'] ?? array(), true );
		$active    = array_values( array_filter( array_diff( $job['source_active_plugins'], $job['activation_missing'] ?? array(), array_keys( $job['activation_skipped'] ?? array() ) ), static fn( $plugin ) => ! $preserved( $plugin ) ) );
		$active    = array_values( array_unique( array_merge( $active, array_values( array_filter( $job['active_plugins_before'], $preserved ) ) ) ) );
		$own       = plugin_basename( CSM_FILE );
		if ( ! in_array( $own, $active, true ) ) {
			$active[] = $own; }
		return $active;
	}

	/**
	 * Apply source activation while retaining Trickle and skipped linked-plugin settings.
	 *
	 * @param array &$job Destination transfer record, including recovery state.
	 *
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	public static function apply( array &$job ): void {
		if ( empty( $job['selection']['tables'] ) || ! isset( $job['active_plugins_before'] ) ) {
			return; }
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_clean_plugins_cache( false );
		$installed = get_plugins();
		$missing   = array();
		$preserved = static fn( $plugin ) => in_array( explode( '/', $plugin )[0], $job['activation_preserved'] ?? array(), true );
		foreach ( $job['source_active_plugins'] as $plugin ) {
			if ( $preserved( $plugin ) ) {
				continue; }
			if ( ! isset( $installed[ $plugin ] ) ) {
				$missing[] = $plugin;
				continue; }
		}
		$job['activation_missing'] = $missing;
		// Each retry removes at least one plugin. Recheck dependents against the reduced set.
		do {
			$active = self::expected( $job );
			$retry  = false;
			// Dependency checks must see the complete proposed set, rather than the isolated RPC list.
			$proposed = static fn() => $active;
			add_filter( 'pre_option_active_plugins', $proposed, PHP_INT_MAX );
			try {
				foreach ( $active as $index => $plugin ) {
					// A skipped development plugin keeps its existing state, even when its link is broken.
					if ( $preserved( $plugin ) ) {
						continue; }
					CSM_Progress::update(
						array(
							'phase'     => 'Checking plugin activation',
							'component' => $plugin,
							'unit'      => 'plugins',
							'count'     => $index,
							'total'     => count( $active ),
						)
					);
					$valid = validate_plugin_requirements( $plugin );
					if ( is_wp_error( $valid ) ) {
						if ( plugin_basename( CSM_FILE ) === $plugin ) {
							throw new RuntimeException( 'Trickle does not meet the destination requirements.' ); }
						$job['activation_skipped'][ $plugin ] = 'Unmet requirements';
						$retry                                = true;
					}
				}
			} finally {
				remove_filter( 'pre_option_active_plugins', $proposed, PHP_INT_MAX ); }
			if ( $retry ) {
				continue;
			}
			CSM_Jobs::save( $job );
			CSM_Progress::update(
				array(
					'phase'     => 'Updating plugin activation',
					'component' => '',
					'unit'      => 'plugins',
					'count'     => 0,
					'total'     => count( $active ),
				),
				true
			);
			foreach ( self::store( $active, true ) as $plugin ) {
				if ( $preserved( $plugin ) ) {
					throw new RuntimeException( 'The destination changed protected plugin activation.' );
				}
				$job['activation_skipped'][ $plugin ] = 'Disabled by destination';
				$retry                                = true;
			}
		} while ( $retry );
		foreach ( $job['activation_skipped'] ?? array() as $plugin => $reason ) {
			CSM_Log::write(
				'warning',
				$reason,
				array(
					'component'   => $plugin,
					'transfer_id' => $job['id'],
				)
			);
		}
		foreach ( $missing as $plugin ) {
			CSM_Log::write(
				'info',
				'Source plugin unavailable on destination',
				array(
					'component'   => $plugin,
					'transfer_id' => $job['id'],
				)
			); }
	}

	/**
	 * Restore the destination active-plugin list from its recovery record.
	 *
	 * @param array $job Destination transfer record, including recovery state.
	 */
	public static function restore( array $job ): void {
		if ( isset( $job['active_plugins_before'] ) ) {
			self::store( $job['active_plugins_before'] ); }
	}

	/**
	 * Persist the active-plugin list and refresh the corresponding option cache.
	 *
	 * @param array $plugins     Relative plugin entry-point filenames.
	 * @param bool  $allow_skips Allow destination omissions during apply only.
	 * @return array Plugins omitted by the destination.
	 * @throws RuntimeException If validation or the protected operation fails.
	 */
	private static function store( array $plugins, bool $allow_skips = false ): array {
		$plugins = self::validate( $plugins );
		$own     = plugin_basename( CSM_FILE );
		if ( ! in_array( $own, $plugins, true ) ) {
			$plugins[] = $own; }
		$filter = $GLOBALS['_csm_active_plugins_filter'] ?? null;
		if ( $filter ) {
			remove_filter( 'option_active_plugins', $filter, PHP_INT_MAX ); }
		try {
			$written = update_option( 'active_plugins', $plugins );
			$actual  = get_option( 'active_plugins' );
			if ( is_array( $actual ) && array_values( $actual ) === $plugins ) {
				return array();
			}
			// Only accept a confirmed write with an ordered subset. Restore must always be exact.
			if ( $allow_skips && $written && is_array( $actual ) && in_array( $own, $actual, true ) ) {
				$actual  = array_values( $actual );
				$skipped = array_values( array_diff( $plugins, $actual ) );
				if ( $skipped && array_values( array_diff( $plugins, $skipped ) ) === $actual ) {
					wp_cache_delete( 'active_plugins', 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					if ( array_values( (array) get_option( 'active_plugins' ) ) === $actual ) {
						return $skipped;
					}
				}
			}
			throw new RuntimeException( 'The destination could not save plugin activation.' );
		} finally {
			if ( $filter ) {
				add_filter( 'option_active_plugins', $filter, PHP_INT_MAX ); }
		}
	}
}

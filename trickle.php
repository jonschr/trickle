<?php
/**
 * Plugin Name: Trickle
 * Plugin URI: https://github.com/jonschr/trickle
 * Description: Selective, locally controlled push/pull migrations using continuous database and file streams.
 * Version: 1.0.20
 * Update URI: https://github.com/jonschr/trickle
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: Elodin
 * License: GPL-2.0-or-later
 *
 * @package Trickle
 */

defined( 'ABSPATH' ) || exit;
define( 'CSM_FILE', __FILE__ );
define( 'CSM_VERSION', '1.0.20' );

// Match Guest Key's static JSON updater in admin, cron, AJAX, REST and WP-CLI.
if ( ! defined( 'CSM_UPDATE_URL' ) ) {
	define( 'CSM_UPDATE_URL', 'https://raw.githubusercontent.com/jonschr/trickle/master/update.json' );
}
// Keep a damaged Trickle installation from breaking unrelated site requests.
$csm_start_failure = static function ( Throwable $error ): void {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Startup cannot depend on Trickle's storage or logging classes.
	error_log( 'Trickle startup paused: ' . $error->getMessage() );
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		throw $error;
	}
	$maintenance = get_option( '_csm_maintenance', array() );
	$job         = get_option( '_csm_active_job' );
	$protected   = false;
	foreach ( array_filter( array( $job, $maintenance['id'] ?? '' ) ) as $id ) {
		$protected = $protected || in_array( get_option( '_csm_job_' . $id, array() )['status'] ?? '', array( 'applying', 'backup_copy', 'restoring' ), true );
	}
	// Stop isolated transfer requests instead of continuing with other plugins or the theme suppressed.
	if ( $protected || ( $maintenance['until'] ?? 0 ) > time() || defined( 'CSM_ORIGINAL_ACTIVE_PLUGINS' ) ) {
		status_header( 503 );
		header( 'Retry-After: 60' );
		header( 'Cache-Control: no-store' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Site update needs attention</title></head><body><h1>Site update needs attention</h1><p>Please try again shortly. The site administrator needs to check Trickle recovery.</p></body></html>';
		exit;
	}
	add_action(
		'admin_notices',
		static function (): void {
			if ( current_user_can( 'manage_options' ) ) {
				printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( 'Trickle could not start and is paused for this request. Check the PHP error log and repair the Trickle installation or its private storage before migrating.' ) );
			}
		}
	);
};
try {
	if ( isset( $GLOBALS['_csm_bootstrap_error'] ) ) {
		throw $GLOBALS['_csm_bootstrap_error'];
	}
	foreach ( array( 'support', 'jobs', 'access', 'log', 'progress', 'database', 'activation', 'media-paths', 'files', 'components', 'package', 'live-stream', 'estimates', 'segments', 'media', 'host-auth', 'transport', 'updates', 'backups', 'presets', 'controller', 'plugin' ) as $csm_part ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing runtime dependencies are caught below without printing warnings into the site response.
		@require_once __DIR__ . '/includes/class-csm-' . $csm_part . '.php';
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing updater files are handled by the same startup guard.
	@require_once __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';
	$GLOBALS['trickle_update_checker'] = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker( CSM_UPDATE_URL, CSM_FILE, 'trickle' );
	add_action(
		'plugins_loaded',
		static function () use ( $csm_start_failure ): void {
			try {
				CSM_Plugin::boot();
			} catch ( Throwable $error ) {
				$csm_start_failure( $error );
			}
		},
		1
	);
	register_activation_hook( __FILE__, array( 'CSM_Plugin', 'activate' ) );
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once __DIR__ . '/includes/class-csm-cli.php';
		WP_CLI::add_command( 'trickle', CSM_CLI::class );
	}
} catch ( Throwable $error ) {
	$csm_start_failure( $error );
}
unset( $csm_start_failure, $csm_part );

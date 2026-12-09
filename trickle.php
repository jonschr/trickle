<?php
/**
 * Plugin Name: Trickle
 * Plugin URI: https://github.com/jonschr/trickle
 * Description: Selective, locally controlled push/pull migrations using continuous database and file streams.
 * Version: 1.0.13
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
define( 'CSM_VERSION', '1.0.13' );

// Match Guest Key's static JSON updater in admin, cron, AJAX, REST and WP-CLI.
if ( ! defined( 'CSM_UPDATE_URL' ) ) {
	define( 'CSM_UPDATE_URL', 'https://raw.githubusercontent.com/jonschr/trickle/master/update.json' );
}
require_once __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';
$GLOBALS['trickle_update_checker'] = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker( CSM_UPDATE_URL, CSM_FILE, 'trickle' );

foreach ( array( 'support', 'jobs', 'access', 'log', 'progress', 'database', 'activation', 'media-paths', 'files', 'components', 'package', 'live-stream', 'estimates', 'segments', 'media', 'transport', 'updates', 'backups', 'presets', 'controller', 'plugin' ) as $csm_part ) {
	require_once __DIR__ . '/includes/class-csm-' . $csm_part . '.php';
}
add_action( 'plugins_loaded', array( 'CSM_Plugin', 'boot' ), 1 );
register_activation_hook( __FILE__, array( 'CSM_Plugin', 'activate' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-csm-cli.php';
	WP_CLI::add_command( 'trickle', CSM_CLI::class );
}

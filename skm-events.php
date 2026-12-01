<?php
/**
 * Plugin Name:       SKM Events
 * Description:       Events calendar with venues, organizers, series, recurrence, calendar views, RSVP registration, REST and iCal. Works with any theme; no other plugins required.
 * Version:           1.9.1
 * Requires PHP:      8.1
 * Requires at least: 6.5
 * Author:            SKM
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       skm-events
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'SKM_EVENTS_VERSION', '1.9.1' );
define( 'SKM_EVENTS_FILE', __FILE__ );
define( 'SKM_EVENTS_DIR', plugin_dir_path( __FILE__ ) );
define( 'SKM_EVENTS_URL', plugin_dir_url( __FILE__ ) );

require_once SKM_EVENTS_DIR . 'src/Autoloader.php';
\SkmEvents\Autoloader::register();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'skm-events migrate-tec', \SkmEvents\Cli\MigrateCommand::class );
	\WP_CLI::add_command( 'skm-events reindex', [ \SkmEvents\Events\Maintenance::class, 'cli' ] );
}

register_activation_hook( __FILE__, [ \SkmEvents\Activation::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \SkmEvents\Activation::class, 'deactivate' ] );

add_action( 'plugins_loaded', static function (): void {
	\SkmEvents\Plugin::instance()->init();
} );

<?php
declare( strict_types = 1 );

namespace SkmEvents;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Wires every service. Nothing here depends on ACF or on the active theme:
 * fields are read and written through WordPress metadata (Fields\FieldStore),
 * edited on the plugin's own screens, and rendered by the plugin's own
 * templates. ACF, when present, is an optional integration only.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	public static function instance(): Plugin {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function init(): void {
		// --- Content model ---
		( new Acf\PostTypes() )->hooks();
		( new Acf\Taxonomies() )->hooks();

		// --- Data: derived index + cache invalidation, for every writer ---
		( new Events\EventSync() )->hooks();
		( new Events\Maintenance() )->hooks();

		// --- Optional integrations (inert unless the plugin is active) ---
		( new Integrations\Acf() )->hooks();

		// --- Admin: editors, settings, list columns, migration ---
		( new Admin\EventEditor() )->hooks();
		( new Admin\SettingsPage() )->hooks();
		( new Admin\TermColors() )->hooks();
		( new Admin\Columns() )->hooks();
		( new Admin\MigratePage() )->hooks();

		// --- Frontend ---
		( new Frontend\Shortcodes() )->hooks();
		( new Frontend\Assets() )->hooks();
		( new Frontend\Pages() )->hooks();
		( new Frontend\SingleTemplate() )->hooks();
		( new Frontend\Archive() )->hooks();
		( new Frontend\TecUrls() )->hooks();

		// --- RSVP ---
		// The table is created on activation; maybe_install() here covers installs
		// upgraded in place (new files, no re-activation) and is a no-op once the
		// stored schema version is current.
		Rsvp\RsvpTable::maybe_install();
		( new Rsvp\RsvpForm() )->hooks();
		if ( is_admin() ) {
			( new Rsvp\RsvpAdmin() )->hooks();
		}

		// --- REST ---
		( new Rest\EventsController() )->hooks();

		// --- Feeds ---
		( new Feeds\IcsFeed() )->hooks();
	}
}

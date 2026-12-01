<?php
declare( strict_types = 1 );

namespace SkmEvents;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Activation / deactivation behavior.
 *
 * On the activation request, our `init` callbacks have NOT run for this plugin
 * (it was not active when `init`/`plugins_loaded` fired earlier in the request).
 * flush_rewrite_rules() persists whatever rules are currently registered, so we
 * must register EVERY rewrite-affecting rule here first — CPT/taxonomy rewrites
 * AND the ICS feed rule — otherwise the .ics route 404s until a manual flush.
 * The same goes for filters that change those rules' slugs (TecUrls).
 *
 * Keep this list in sync with the rewrite-registering hooks in Plugin::init().
 */
final class Activation {

	public static function activate(): void {
		// These classes exist from Phase 2 on; the class_exists guard keeps
		// activation safe in every phase (no fatal if a class isn't written yet)
		// and auto-includes the ICS rule once Phase 5 lands — no edits required.
		// Plugin::init() has already fired, so TecUrls::hooks() never ran: hook its
		// slug filter now, or the flush persists the default slugs and the TEC
		// addresses 404 when the "Use The Events Calendar's URLs" setting is on.
		if ( class_exists( Frontend\TecUrls::class ) ) {
			add_filter( 'skm_events_rewrite_slug', [ new Frontend\TecUrls(), 'filter_slug' ], 5, 2 );
		}
		if ( class_exists( Acf\PostTypes::class ) ) {
			( new Acf\PostTypes() )->register();
		}
		if ( class_exists( Acf\Taxonomies::class ) ) {
			( new Acf\Taxonomies() )->register();
		}
		if ( class_exists( Feeds\IcsFeed::class ) ) {
			( new Feeds\IcsFeed() )->add_rewrite(); // register .ics rule before flush
		}
		if ( class_exists( Rsvp\RsvpTable::class ) ) {
			Rsvp\RsvpTable::maybe_install(); // RSVP storage; no-op once current
		}
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		flush_rewrite_rules();
	}
}

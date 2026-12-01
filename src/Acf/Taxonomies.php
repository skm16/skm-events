<?php
declare( strict_types = 1 );

namespace SkmEvents\Acf;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registers the event category (hierarchical) and tag (flat) taxonomies,
 * both attached to skm_event only.
 */
final class Taxonomies {

	public function hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
	}

	public function register(): void {
		register_taxonomy( 'skm_event_category', 'skm_event', [
			'label'             => __( 'Event Categories', 'skm-events' ),
			'labels'            => [ 'singular_name' => __( 'Event Category', 'skm-events' ) ],
			'hierarchical'      => true,
			'show_admin_column' => true,
			'show_in_rest'      => true,
			'rewrite'           => [ 'slug' => 'event-category', 'with_front' => false ],
		] );

		register_taxonomy( 'skm_event_tag', 'skm_event', [
			'label'             => __( 'Event Tags', 'skm-events' ),
			'labels'            => [ 'singular_name' => __( 'Event Tag', 'skm-events' ) ],
			'hierarchical'      => false,
			'show_admin_column' => true,
			'show_in_rest'      => true,
			'rewrite'           => [ 'slug' => 'event-tag', 'with_front' => false ],
		] );
	}
}

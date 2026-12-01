<?php
declare( strict_types = 1 );

namespace SkmEvents\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

/**
 * Adds Start / End / Status / Featured / Venue / Series columns and an Event
 * Category filter to the skm_event admin list, and makes Start sortable via
 * _skm_start_ts.
 */
final class Columns {

	private const TAXONOMY = 'skm_event_category';

	public function hooks(): void {
		add_filter( 'manage_skm_event_posts_columns', [ $this, 'columns' ] );
		add_action( 'manage_skm_event_posts_custom_column', [ $this, 'render' ], 10, 2 );
		add_filter( 'manage_edit-skm_event_sortable_columns', [ $this, 'sortable' ] );
		add_action( 'pre_get_posts', [ $this, 'orderby' ] );
		add_action( 'restrict_manage_posts', [ $this, 'category_filter' ] );
	}

	public function columns( array $cols ): array {
		$new = [];
		foreach ( $cols as $key => $label ) {
			$new[ $key ] = $label;
			if ( $key === 'title' ) {
				$new['skm_start']    = __( 'Start', 'skm-events' );
				$new['skm_end']      = __( 'End', 'skm-events' );
				$new['skm_status']   = __( 'Status', 'skm-events' );
				$new['skm_featured'] = __( 'Featured', 'skm-events' );
				$new['skm_venue']    = __( 'Venue', 'skm-events' );
				$new['skm_series']   = __( 'Series', 'skm-events' );
			}
		}
		return $new;
	}

	public function render( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'skm_start':
				$this->date_cell( $post_id, '_skm_start_ts' );
				break;
			case 'skm_end':
				$this->date_cell( $post_id, '_skm_end_ts' );
				break;
			case 'skm_status':
				$status = (string) Helpers::get_field( 'event_status', $post_id, 'scheduled' );
				echo esc_html( ucfirst( $status ) );
				break;
			case 'skm_featured':
				echo Helpers::get_field( 'featured', $post_id, 0 )
					? '<span class="dashicons dashicons-star-filled" aria-label="' . esc_attr__( 'Featured', 'skm-events' ) . '"></span>'
					: '<span aria-hidden="true">—</span>';
				break;
			case 'skm_venue':
				$this->relation_titles_cell( $post_id, 'venues' );
				break;
			case 'skm_series':
				$this->relation_titles_cell( $post_id, 'series' );
				break;
		}
	}

	/**
	 * The time in the EVENT's own timezone — what staff typed in the editor and
	 * the event page shows — not the site's, with the zone abbreviation when it
	 * differs from the calendar's (a 10:00 Los Angeles event on a New York site
	 * reads "10:00 am PST", not "1:00 pm").
	 */
	private function date_cell( int $post_id, string $key ): void {
		$ts = (int) get_post_meta( $post_id, $key, true );
		if ( $ts <= 0 ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}
		$tz = Helpers::tz( (string) Helpers::get_field( 'timezone', $post_id, '' ) );
		echo esc_html( wp_date( 'M j, Y g:i a' . ( $tz->getName() !== Helpers::tz()->getName() ? ' T' : '' ), $ts, $tz ) );
	}

	/**
	 * Titles of the related posts the viewer may read: the list is open to
	 * Contributors, who must not learn another user's private or draft venue
	 * from an event that links it.
	 */
	private function relation_titles_cell( int $post_id, string $field ): void {
		$ids    = array_filter( array_map( 'intval', (array) Helpers::get_field( $field, $post_id, [] ) ), static fn( int $id ) => $id > 0 && current_user_can( 'read_post', $id ) );
		$titles = array_filter( array_map( 'get_the_title', $ids ) );
		echo $titles === [] ? '<span aria-hidden="true">—</span>' : esc_html( implode( ', ', $titles ) );
	}

	public function sortable( array $cols ): array {
		$cols['skm_start'] = 'skm_start';
		return $cols;
	}

	public function orderby( \WP_Query $q ): void {
		if ( ! is_admin() || ! $q->is_main_query() ) {
			return;
		}
		if ( $q->get( 'orderby' ) === 'skm_start' ) {
			$q->set( 'meta_key', '_skm_start_ts' );
			$q->set( 'orderby', 'meta_value_num' );
		}
	}

	/**
	 * An Event Category dropdown beside core's list filters. It submits the
	 * taxonomy's own query var (?skm_event_category=slug, the same link the
	 * Event Categories column uses), so WordPress applies it and the Start
	 * sort, which the filter form carries along, still works with it.
	 *
	 * @param string $post_type
	 */
	public function category_filter( $post_type ): void {
		if ( $post_type !== 'skm_event' || ! taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}
		$current = get_query_var( self::TAXONOMY );
		printf( '<label class="screen-reader-text" for="%s">%s</label>', esc_attr( self::TAXONOMY ), esc_html__( 'Filter by event category', 'skm-events' ) );
		wp_dropdown_categories( [
			'taxonomy'        => self::TAXONOMY,
			'name'            => self::TAXONOMY,
			'value_field'     => 'slug',
			'selected'        => is_string( $current ) ? sanitize_title( $current ) : '',
			'show_option_all' => __( 'All event categories', 'skm-events' ),
			'hierarchical'    => true,
			'hide_empty'      => false,
			'orderby'         => 'name',
		] );
	}
}

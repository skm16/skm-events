<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registers [skm_events] (and [client_events] alias) and renders the shared
 * Calendar component with the shortcode's attributes. Toolbar/state logic is
 * shared with the archive via Calendar/ViewState/ViewController — this class
 * only wires the shortcode.
 *
 * from / to: each must be a real date written YYYY-MM-DD; an invalid value
 * (2026-02-30, "next week") is ignored and that bound falls back to the
 * default window. A from later than to shows no events. They apply to the
 * list-like views (list, summary, photo, map); month/week/day show the period
 * being browsed.
 *
 * Several shortcodes on one page browse independently: each gets its own URL
 * params (see Calendar). On the event archive and term pages, the page's own
 * calendar keeps the legacy skm_* params; an embed there uses skm2_* and up.
 */
final class Shortcodes {

	/** True once a shortcode has rendered on this request (scopes the toolbar KSES allowance below). */
	public static bool $used = false;

	public function hooks(): void {
		add_shortcode( 'skm_events', [ $this, 'render' ] );
		add_shortcode( 'client_events', [ $this, 'render' ] );
		// Let the toolbar's search and filter forms through a content filter
		// that runs wp_kses_post() over the_content (one site strips <form> and
		// <input> that way; the archive, which bypasses the_content, was fine).
		add_filter( 'wp_kses_allowed_html', [ $this, 'allow_toolbar_html' ], 10, 2 );
	}

	/**
	 * Permit the form controls the toolbar prints, in context 'post', only
	 * while a front-end page runs the_content after our shortcode rendered.
	 *
	 * Never while content is being SAVED: wp_filter_post_kses() uses the same
	 * 'post' context to strip what users without unfiltered_html submit, so an
	 * allowance that outlived the render let an Author store a fake login form
	 * (<form action=…><input type=password>) through a REST batch whose first
	 * request rendered [skm_events]. Hence: not in wp-admin, not in a REST
	 * request, only inside the_content, never inside content_save_pre. Only the
	 * attributes the toolbar uses are added, and an input's type is limited to
	 * the toolbar's own (search, hidden, checkbox).
	 *
	 * @param mixed  $tags
	 * @param string $context
	 * @return mixed
	 */
	public function allow_toolbar_html( $tags, $context ) {
		if ( ! self::$used || $context !== 'post' || ! is_array( $tags )
			|| is_admin() || wp_is_serving_rest_request()
			|| ! doing_filter( 'the_content' ) || doing_filter( 'content_save_pre' ) ) {
			return $tags;
		}
		$tags['form']  = array_merge( $tags['form'] ?? [], [ 'class' => true, 'method' => true, 'action' => true, 'role' => true, 'autocomplete' => true ] );
		$tags['input'] = [
			'type'        => [ 'values' => [ 'search', 'hidden', 'checkbox' ] ],
			'name'        => true,
			'id'          => true,
			'value'       => true,
			'placeholder' => true,
			'class'       => true,
			'checked'     => true,
		];
		$tags['label'] = array_merge( $tags['label'] ?? [], [ 'for' => true, 'class' => true ] );
		return $tags;
	}

	public function render( $atts ): string {
		$atts = shortcode_atts( [
			'view'     => 'list',
			'category' => '',
			'tag'      => '',
			'organizer' => '',
			'featured' => '',
			'limit'    => '',
			'from'     => '',
			'to'       => '',
			'search'   => '',
			'toolbar'  => 'true', // allow embeds to suppress the toolbar
		], is_array( $atts ) ? $atts : [], 'skm_events' );

		self::$used = true;

		return Calendar::render( $atts, [ 'embed' => true ] );
	}
}

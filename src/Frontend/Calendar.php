<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

/**
 * The browsable calendar — toolbar plus the selected view — as one component.
 * The shortcode, the event archive, the category/tag archives and the optional
 * events archive page all render it, so browsing behaves the same everywhere
 * and page wrappers (classic or block theme) only add their own heading.
 *
 * Time. The calendar is displayed in the CALENDAR timezone, Helpers::tz(): the
 * plugin's default_timezone, else the WordPress site timezone (a named zone or
 * a fixed UTC offset), else America/New_York. render() resolves it and the
 * clock ("now") once and injects both into ViewState, so "today", the default
 * period, the toolbar labels, the query window and the cell a timed event lands
 * in all agree, near midnight included. Each timed occurrence is placed by its
 * start instant converted to the calendar timezone; an all-day occurrence keeps
 * its own dates. Where an event's own timezone shows a different wall clock,
 * the day view adds its local time with a zone abbreviation
 * (ViewState::zoneNote()). Period arithmetic is calendar-date arithmetic, never
 * +86400 seconds, so weeks and multi-day bars stay whole across daylight-saving
 * changes.
 *
 * Several calendars on one page. Each render is an instance, marked
 * data-skm-instance="N" on its root. Instance 1 keeps the legacy params
 * (skm_view, skm_month, skm_week, skm_day, skm_s, skm_page, skm_cat, skm_tag,
 * skm_org), so existing links keep working; instance N >= 2 uses its own prefix
 * (skm2_view, skm2_month, …), so a URL param affects only the calendar it names.
 * Instance 1 belongs to the page's own calendar: on the event archive, a
 * category/tag archive and the events archive page (when its content does not
 * embed the shortcode) that is the template's calendar, even when a shortcode in
 * a header widget or template part renders first — embeds there are numbered
 * from 2. Elsewhere calendars are numbered in render order, so the first
 * [skm_events] on a page is instance 1. Every instance builds its links and
 * forms on the current URL minus ITS OWN params only, so navigating one
 * calendar preserves the others' state (and any non-calendar query args). The
 * enhancement script fetches the new URL and swaps only the root with the same
 * instance number.
 *
 * Fixed constraints (opts['fixed']) are the page's identity — a term archive's
 * own term. They are applied after the URL: a facet param for the same key is
 * ignored (never replaces or widens it), the toolbar does not offer that facet,
 * and generated links never carry it. Other facets still narrow the results.
 */
final class Calendar {

	/**
	 * Browse params the first calendar on a page owns; stripped from base URLs.
	 * Same list as ViewState::paramNames( 'skm' ); later calendars use theirs.
	 */
	public const PARAMS = [ 'skm_view', 'skm_month', 'skm_week', 'skm_day', 'skm_date', 'skm_s', 'skm_page', 'skm_cat', 'skm_tag', 'skm_org' ];

	/** Instance numbers taken on this request (number => true). */
	private static array $taken = [];

	/**
	 * Number calendars from 1 again. A web request renders one document, so
	 * only code that renders several independent documents in one PHP process
	 * (tests, a CLI export) needs this.
	 */
	public static function reset(): void {
		self::$taken = [];
	}

	/**
	 * The lowest free instance number: from 1 for the page's own calendar,
	 * and for embeds on pages that have none; from 2 for an embed on a page
	 * whose template renders the calendar (see the class docblock).
	 */
	private static function claim( bool $embed ): int {
		$n = $embed && self::page_has_own_calendar() ? 2 : 1;
		while ( isset( self::$taken[ $n ] ) ) {
			$n++;
		}
		self::$taken[ $n ] = true;
		return $n;
	}

	/**
	 * Whether the plugin's page body renders this request's calendar itself:
	 * the archive, a term page or the archive page, wrapped by Pages (classic
	 * wrapper, or a block template holding the content block). A theme's own
	 * SKM template may place [skm_events] wherever it likes, so there the
	 * first calendar rendered keeps instance 1.
	 */
	private static function page_has_own_calendar(): bool {
		global $template, $_wp_current_template_content;
		$route   = Pages::current();
		$ours    = ( is_string( $template ) && wp_normalize_path( $template ) === wp_normalize_path( SKM_EVENTS_DIR . 'templates/page-classic.php' ) )
			|| ( is_string( $_wp_current_template_content ) && str_contains( $_wp_current_template_content, '<!-- wp:' . Pages::BLOCK ) );
		if ( ! $ours ) {
			return false;
		}
		if ( $route === 'archive-page' ) {
			// Same test as content/archive.php: an embedded shortcode IS the calendar.
			$content = (string) get_post_field( 'post_content', (int) get_queried_object_id() );
			return ! has_shortcode( $content, 'skm_events' ) && ! has_shortcode( $content, 'client_events' );
		}
		return $route === 'archive' || $route === 'taxonomy';
	}

	/**
	 * @param array<string,mixed> $atts shortcode-style attributes: view, category,
	 *        tag, organizer, featured, limit, from, to, search, toolbar.
	 * @param array<string,mixed> $opts
	 *        base_url  URL the toolbar links build on (default: the current URL).
	 *                  This calendar's own params are always stripped from it.
	 *        fixed     constraints a URL facet must not override, e.g.
	 *                  ['category' => 'yoga'] on that category's archive.
	 *        embed     true for a shortcode: on a page whose template renders
	 *                  its own calendar, an embed never takes instance 1, and
	 *                  its toolbar shows only in list/month/week/day.
	 */
	public static function render( array $atts = [], array $opts = [] ): string {
		$instance = self::claim( ! empty( $opts['embed'] ) );
		$prefix   = $instance === 1 ? 'skm' : 'skm' . $instance;
		$base_url = remove_query_arg(
			ViewState::paramNames( $prefix ),
			isset( $opts['base_url'] ) ? (string) $opts['base_url'] : false
		);

		$tz    = Helpers::tz();
		$state = ViewState::fromRequest(
			$atts,
			wp_unslash( $_GET ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only browse params, validated in ViewState
			$base_url,
			null,
			new \DateTimeImmutable( 'now', $tz ),
			$tz,
			$prefix,
			(array) ( $opts['fixed'] ?? [] )
		);
		$handled = ( new ViewController() )->handle( $state );
		$atts    = $state->atts();

		// The page's own calendar (archive, term page, archive page) shows the
		// toolbar in every view, as 1.8.0's archive did: a menu link to
		// ?skm_view=photo must still offer search, filters and a way back. An
		// embed shows it only in the switcher's views, so a [skm_events
		// view="summary"] in a sidebar stays a plain list.
		$show_toolbar = in_array( strtolower( (string) ( $atts['toolbar'] ?? 'true' ) ), [ 'true', '1', 'yes' ], true )
			&& ( empty( $opts['embed'] ) || in_array( $state->view(), ViewState::SWITCHER, true ) );

		Assets::enqueue();

		$inner = '';
		if ( $show_toolbar ) {
			$inner .= TemplateLoader::render( 'partials/toolbar.php', [ 'state' => $state ] );
		}
		$inner .= TemplateLoader::render( 'views/' . $state->view() . '.php', [
			'result'  => $handled['result'],
			'atts'    => $atts,
			'cursor'  => $state->cursor(),
			'state'   => $state,
			'toolbar' => $show_toolbar,
		] );
		// data-skm-updated / data-skm-page: the enhancement script's polite
		// announcement after an in-place update, translated here.
		return sprintf(
			'<div class="skm-events-root" id="skm-events-%1$d" data-skm-instance="%1$d" data-skm-prefix="%2$s" data-skm-updated="%3$s" data-skm-page="%4$s">%5$s</div>',
			$instance,
			esc_attr( $prefix ),
			esc_attr__( 'Events updated', 'skm-events' ),
			/* translators: %s: page number, announced after a calendar is updated in place. */
			esc_attr__( 'page %s', 'skm-events' ),
			$inner
		);
	}

	/**
	 * Numbered pagination for a results view, built from the calendar's state so
	 * every page link keeps the view, search and facets (and other calendars'
	 * params) and nothing stale. Same markup classes as paginate_links(), so
	 * theme styling for WordPress pagination applies.
	 */
	public static function pagination( ViewState $state, int $current, int $total ): string {
		if ( $total <= 1 ) {
			return '';
		}
		$current = max( 1, min( $current, $total ) );
		$link    = static fn( int $n, string $class, string $text, string $rel = '' ): string => sprintf(
			'<a class="%s" href="%s" data-skm-nav="page"%s>%s</a>',
			esc_attr( $class ),
			esc_url( $state->pageUrl( $n ) ),
			$rel !== '' ? ' rel="' . esc_attr( $rel ) . '"' : '',
			$text
		);

		$out = [];
		if ( $current > 1 ) {
			$out[] = $link( $current - 1, 'prev page-numbers', wp_kses_post( __( '&laquo; Previous', 'skm-events' ) ), 'prev' );
		}
		// First, last and two either side of the current page; gaps become dots.
		$gap = false;
		for ( $n = 1; $n <= $total; $n++ ) {
			if ( $n !== 1 && $n !== $total && abs( $n - $current ) > 2 ) {
				if ( ! $gap ) {
					$out[] = '<span class="page-numbers dots">&hellip;</span>';
					$gap   = true;
				}
				continue;
			}
			$gap   = false;
			$out[] = $n === $current
				? '<span aria-current="page" class="page-numbers current">' . esc_html( (string) $n ) . '</span>'
				: $link( $n, 'page-numbers', esc_html( (string) $n ) );
		}
		if ( $current < $total ) {
			$out[] = $link( $current + 1, 'next page-numbers', wp_kses_post( __( 'Next &raquo;', 'skm-events' ) ), 'next' );
		}

		return '<nav class="skm-events__pagination" aria-label="' . esc_attr__( 'Events pagination', 'skm-events' ) . '">' . implode( "\n", $out ) . '</nav>';
	}
}

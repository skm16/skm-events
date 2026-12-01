<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\FieldStore;
use SkmEvents\Support\Helpers;
use DateTimeImmutable;
use DateTimeZone;
use WP_Query;

/**
 * Unified query layer. query() returns a structured result of Occurrence objects
 * for a window, applying taxonomy/featured/search filters and pagination.
 */
final class EventRepository {

	/**
	 * Hard ceiling (years from today) on any caller-supplied query window. Honors
	 * legitimate future requests while preventing a pathological ?to from making
	 * recurrence expansion walk for millennia. See resolve_window().
	 */
	private const MAX_WINDOW_YEARS = 5;

	/**
	 * Highest page number honored. Far beyond any real calendar; it keeps the
	 * slice offset ((page - 1) * per_page) an integer for a crafted ?page.
	 */
	private const MAX_PAGE = 100000;

	/**
	 * @param array{
	 *   from?:string, to?:string, category?:string, tag?:string,
	 *   featured?:bool, search?:string, limit?:int, page?:int, paginate?:bool,
	 *   post_id?:int, series?:int, exclude_post_id?:int
	 * } $args  post_id scopes the query to a single event (used by single_event).
	 *          series limits to events whose series field is that series post;
	 *          exclude_post_id omits one event (used for "related events" lists).
	 * @return array{occurrences:Occurrence[], total:int, page:int, per_page:int, pages:int}
	 */
	public function query( array $args ): array {
		$tz       = Helpers::tz();
		$window   = $this->resolve_window( $args, $tz );
		$per_page = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : Helpers::int_option( 'events_per_page', 10, 1, 100 );
		$page     = isset( $args['page'] ) && is_scalar( $args['page'] ) ? max( 1, min( self::MAX_PAGE, (int) $args['page'] ) ) : 1;
		$paginate = $args['paginate'] ?? true;

		// Key on DATE strings, never second-resolution timestamps. The default
		// window is derived from "now"; if its raw timestamps entered the key the
		// hash would change every second and the cache would never hit on the
		// common (no from/to) path — defeating the whole cache. resolve_window()
		// already floors the default window to day granularity, so Y-m-d here is
		// both stable across a day and sufficiently precise for a calendar.
		// The effective settings and timezone ride in the key too, so a result is
		// never served under settings it was not computed with.
		$cache_args = $args + [
			'_w'   => [ $window->start->format( 'Y-m-d' ), $window->end->format( 'Y-m-d' ) ],
			'_ctx' => [ $per_page, self::horizon(), $tz->getName() ],
		];
		$cache_key  = Cache::key( $cache_args );
		$cached     = Cache::get( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$occurrences = $this->collect( $window, $args, $tz );

		// Sort by start, then title for stability.
		usort( $occurrences, function ( Occurrence $a, Occurrence $b ) {
			return [ $a->start->getTimestamp(), $a->title ] <=> [ $b->start->getTimestamp(), $b->title ];
		} );

		$total = count( $occurrences );
		$pages = $paginate ? (int) ceil( $total / $per_page ) : 1;
		// A huge limit (an embed's limit="99999999999999999999") times a page
		// number overflows to a float, which array_slice() rejects under strict
		// types; such a page lies past the end anyway.
		$offset = $page - 1 > intdiv( PHP_INT_MAX, $per_page ) ? $total : ( $page - 1 ) * $per_page;
		$slice  = $paginate
			? array_slice( $occurrences, $offset, $per_page )
			: $occurrences;

		$result = [
			'occurrences' => $slice,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'pages'       => max( 1, $pages ),
		];

		Cache::set( $cache_key, $result );
		return $result;
	}

	/**
	 * The occurrence to feature on an event's single page: the soonest occurrence
	 * from today forward, or — if the whole series is in the past — the most recent
	 * past one. For a non-recurring event this is just its single occurrence.
	 * Returns null only when the event has no resolvable occurrences at all.
	 */
	public function next_occurrence( int $post_id ): ?Occurrence {
		$tz    = Helpers::tz();
		$today = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0, 0 )->format( 'Y-m-d' );

		// Upcoming: from today to the horizon; first (soonest) wins.
		$upcoming = $this->query( [ 'post_id' => $post_id, 'from' => $today, 'paginate' => false ] );
		if ( ! empty( $upcoming['occurrences'] ) ) {
			return $upcoming['occurrences'][0];
		}

		// Past fallback: a wide historical window; last (most recent) wins.
		$horizon = self::horizon();
		$past    = $this->query( [
			'post_id'  => $post_id,
			'from'     => ( new DateTimeImmutable( 'now', $tz ) )->modify( '-' . ( $horizon * 5 ) . ' months' )->format( 'Y-m-d' ),
			'to'       => $today,
			'paginate' => false,
		] );
		$occ = $past['occurrences'];
		return $occ === [] ? null : $occ[ count( $occ ) - 1 ];
	}

	/**
	 * Related upcoming occurrences for an event's single page: other events in the
	 * same series, or — when the event has no series — the same first category.
	 * Excludes the current event, soonest first, capped at $limit.
	 *
	 * @return Occurrence[]
	 */
	public function related_upcoming( int $post_id, int $limit = 3 ): array {
		$tz    = Helpers::tz();
		$today = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0, 0 )->format( 'Y-m-d' );

		$args = [
			'exclude_post_id' => $post_id,
			// Pin the lower bound to today so the list is genuinely UPCOMING even
			// when the "Show past events" option shifts the default window back.
			'from'            => $today,
			'paginate'        => false, // fetch all; we dedupe to distinct events below
		];

		$series = (int) Helpers::get_field( 'series', $post_id, 0 );
		if ( $series > 0 ) {
			$args['series'] = $series;
		} else {
			$cats = get_the_terms( $post_id, 'skm_event_category' );
			if ( is_array( $cats ) && $cats !== [] ) {
				$args['category'] = $cats[0]->slug;
			} else {
				return []; // no series and no category -> nothing to relate to
			}
		}

		return $this->first_per_event( $this->query( $args )['occurrences'], $limit );
	}

	/**
	 * Upcoming featured events for the list view's pinned strip: each featured
	 * event once, at its next occurrence, soonest first, capped at $limit.
	 *
	 * Honors the caller's facets (category/tag/organizer/search) so a filtered
	 * list never pins an event the filter excludes, but always runs from today —
	 * the caller's list window and pagination do not apply to a pinned strip.
	 *
	 * @return Occurrence[]
	 */
	public function featured_upcoming( array $args, int $limit = 3 ): array {
		$tz    = Helpers::tz();
		$today = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0, 0 )->format( 'Y-m-d' );

		unset( $args['to'], $args['page'], $args['limit'] );
		$args = [ 'featured' => true, 'from' => $today, 'paginate' => false ] + $args;

		return $this->first_per_event( $this->query( $args )['occurrences'], $limit );
	}

	/**
	 * Keep the earliest occurrence of each distinct event, so a weekly event
	 * doesn't fill every slot. Expects occurrences sorted soonest-first.
	 *
	 * @param Occurrence[] $occurrences
	 * @return Occurrence[]
	 */
	private function first_per_event( array $occurrences, int $limit ): array {
		$seen = [];
		$out  = [];
		foreach ( $occurrences as $occ ) {
			if ( isset( $seen[ $occ->post_id ] ) ) {
				continue;
			}
			$seen[ $occ->post_id ] = true;
			$out[]                 = $occ;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** The recurrence horizon setting in months, clamped to 1..60 (the 5-year window ceiling). */
	public static function horizon(): int {
		return Helpers::int_option( 'recurrence_max_months', 12, 1, self::MAX_WINDOW_YEARS * 12 );
	}

	/**
	 * Resolve the requested window, defaulting to today .. today + horizon.
	 *
	 * The default bounds are floored to DAY granularity (start-of-day / end-of-day),
	 * NOT the raw "now" instant. This is what makes the cache usable: a default
	 * window is identical for every request on the same calendar day, so the
	 * cache key (which encodes the window as Y-m-d) is stable across the day
	 * instead of changing every second. Caller-supplied from/to are already dates.
	 *
	 * Input is never trusted to be well formed: from/to must each be a real
	 * Y-m-d date (FieldStore::date(), the shared strict parser); anything else —
	 * 2026-02-30, an array, garbage — is treated as absent, so that bound takes
	 * its default. Nothing here throws. The public REST route rejects such input
	 * with a 400 before it gets here; this guard covers every other caller.
	 *
	 * Bounds: a from later than the default end moves the default end to
	 * from + horizon. `to` is clamped to the ceiling (today + MAX_WINDOW_YEARS).
	 * A window that is still inverted — an explicit from after to, or a from
	 * beyond the ceiling — is returned as is and matches nothing: collect()
	 * returns no occurrences rather than inventing a window.
	 */
	private function resolve_window( array $args, DateTimeZone $tz ): DateRange {
		$show_past = (bool) Helpers::get_option( 'show_past_events', 0 );
		$months    = self::horizon();

		// "Today" at midnight in the calendar timezone — the stable anchor for defaults.
		$today   = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0, 0 );
		$from_in = FieldStore::date( $args['from'] ?? '' );
		$to_in   = FieldStore::date( $args['to'] ?? '' );

		$from = $from_in !== ''
			? new DateTimeImmutable( $from_in . ' 00:00:00', $tz )
			: ( $show_past
				? $today->modify( '-' . $months . ' months' )
				: $today );

		if ( $to_in !== '' ) {
			$to = new DateTimeImmutable( $to_in . ' 23:59:59', $tz );
		} else {
			$to = $today->modify( '+' . $months . ' months' )->setTime( 23, 59, 59 );
			if ( $from > $to ) {
				$to = $from->modify( '+' . $months . ' months' )->setTime( 23, 59, 59 );
			}
		}

		// Hard ceiling on caller-supplied windows. An explicit ?to far in the future
		// (e.g. viewing 2027 in 2026) is honored — that is a legitimate request and
		// the recurrence expander walks exactly to it. But a pathological ?to=9999
		// would make daily/weekly expansion walk for millennia, so the upper bound is
		// clamped to a generous ceiling well beyond any real calendar use. This is the
		// single place runaway windows are bounded; the expander trusts $window->end.
		$ceiling = $today->modify( '+' . self::MAX_WINDOW_YEARS . ' years' )->setTime( 23, 59, 59 );
		if ( $to > $ceiling ) {
			$to = $ceiling;
		}

		return new DateRange( $from, $to );
	}

	/** Run both query passes and expand. @return Occurrence[] */
	private function collect( DateRange $window, array $args, DateTimeZone $tz ): array {
		if ( $window->start > $window->end ) {
			return []; // an inverted window holds nothing (see resolve_window)
		}

		$expander = new RecurrenceExpander( self::horizon() );
		$tax_query = $this->tax_query( $args );

		// Shared WP_Query base for both passes. When the caller scopes to a single
		// event (single_event REST), restrict BOTH passes to that post via post__in
		// so we don't expand the whole calendar just to return one event's dates.
		$base = [
			'post_type'      => 'skm_event',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			's'              => $args['search'] ?? '',
			'tax_query'      => $tax_query,
		];
		if ( ! empty( $args['post_id'] ) ) {
			$base['post__in'] = [ (int) $args['post_id'] ];
		}
		if ( ! empty( $args['exclude_post_id'] ) ) {
			$base['post__not_in'] = [ (int) $args['exclude_post_id'] ];
		}

		// Bypass Relevanssi's front-end SQL neutering for OUR internal skm_event
		// queries only. Relevanssi hooks `posts_request` (relevanssi_prevent_default_request)
		// with no is_main_query() guard, so any front-end WP_Query carrying a non-empty
		// `s` has its SQL rewritten to "WHERE 1=2" and returns zero rows. (REST escapes
		// this because Relevanssi removes that filter on rest_api_init.) Returning false
		// from Relevanssi's own opt-out filter — applied just before it rewrites the SQL —
		// lets these two passes run their real WP_Query `s` SQL in every context, matching
		// REST. Scoped to post_type skm_event so site-wide search is untouched; a harmless
		// no-op when Relevanssi is inactive (the hook simply never fires).
		$allow_native_search = static function ( $prevent, $query ) {
			$pt = $query->query_vars['post_type'] ?? '';
			if ( 'skm_event' === $pt || ( is_array( $pt ) && in_array( 'skm_event', $pt, true ) ) ) {
				return false;
			}
			return $prevent;
		};
		add_filter( 'relevanssi_prevent_default_request', $allow_native_search, 10, 2 );

		$out = [];

		// Pass 1: one-off events (not recurring) intersecting the window.
		// _skm_recurring is the normalized 1/0 flag written by EventSync. An event
		// without index rows has NONE of _skm_recurring/_skm_start_ts/_skm_end_ts,
		// so the NUMERIC start/end clauses below exclude it (a missing meta row
		// can't satisfy <=/>=). Maintenance back-fills such events in batches.
		$oneoff = new WP_Query( $base + [
			'meta_query'     => array_filter( [
				'relation' => 'AND',
				[ 'key' => '_skm_recurring', 'value' => '1', 'compare' => '!=' ],
				[ 'key' => '_skm_start_ts', 'value' => $window->end->getTimestamp(), 'compare' => '<=', 'type' => 'NUMERIC' ],
				[ 'key' => '_skm_end_ts', 'value' => $window->start->getTimestamp(), 'compare' => '>=', 'type' => 'NUMERIC' ],
				$this->featured_clause( $args ),
				$this->series_clause( $args ),
				$this->relation_clause( $args, 'organizer', '_skm_organizer_id' ),
				$this->relation_clause( $args, 'venue', '_skm_venue_id' ),
			] ),
		] );
		foreach ( $oneoff->posts as $pid ) {
			$out = array_merge( $out, $this->expand_post( (int) $pid, $expander, $tz, $window ) );
		}

		// Pass 2: recurring events whose horizon reaches into the window.
		$recurring = new WP_Query( $base + [
			'meta_query'     => array_filter( [
				'relation' => 'AND',
				[ 'key' => '_skm_recurring', 'value' => '1', 'compare' => '=' ],
				[ 'key' => '_skm_start_ts', 'value' => $window->end->getTimestamp(), 'compare' => '<=', 'type' => 'NUMERIC' ],
				[ 'key' => '_skm_recurrence_until_ts', 'value' => $window->start->getTimestamp(), 'compare' => '>=', 'type' => 'NUMERIC' ],
				$this->featured_clause( $args ),
				$this->series_clause( $args ),
				$this->relation_clause( $args, 'organizer', '_skm_organizer_id' ),
				$this->relation_clause( $args, 'venue', '_skm_venue_id' ),
			] ),
		] );
		foreach ( $recurring->posts as $pid ) {
			$out = array_merge( $out, $this->expand_post( (int) $pid, $expander, $tz, $window ) );
		}

		// Both passes have executed; drop the Relevanssi opt-out so it never affects
		// any other query in this request. Same callable + priority as the add_filter.
		remove_filter( 'relevanssi_prevent_default_request', $allow_native_search, 10 );

		// Dedupe by occurrence key (defensive — the two passes are mutually exclusive).
		$byKey = [];
		foreach ( $out as $occ ) {
			$byKey[ $occ->key() ] = $occ;
		}
		return array_values( $byKey );
	}

	/** Expand a single event post into occurrences. @return Occurrence[] */
	private function expand_post( int $post_id, RecurrenceExpander $expander, DateTimeZone $tz, DateRange $window ): array {
		$ev_tz   = Helpers::tz( (string) Helpers::get_field( 'timezone', $post_id, '' ) );
		$start   = Helpers::parse( (string) Helpers::get_field( 'start_at', $post_id, '' ), $ev_tz );
		if ( $start === null ) {
			return [];
		}
		$end     = Helpers::parse( (string) Helpers::get_field( 'end_at', $post_id, '' ), $ev_tz ) ?? $start;
		$all_day = (bool) Helpers::get_field( 'all_day', $post_id, 0 );
		$status  = (string) Helpers::get_field( 'event_status', $post_id, 'scheduled' );
		$title   = (string) get_the_title( $post_id );
		$link    = (string) get_permalink( $post_id );

		$rule = RecurrenceRule::fromReader(
			fn( string $field, $default ) => Helpers::get_field( $field, $post_id, $default )
		);

		return $expander->expand( $post_id, $title, $link, $status, $ev_tz, $start, $end, $all_day, $rule, $window );
	}

	/**
	 * Taxonomy clauses for the category/tag filters.
	 *
	 * Each arg accepts a single slug or a list. A list is OR-ed within its own
	 * facet (an event matching any selected category qualifies) while the facets
	 * are AND-ed together, which is how a faceted filter is expected to behave —
	 * and how the Filter Bar this replaces behaved.
	 */
	private function tax_query( array $args ): array {
		$tq = [];
		foreach ( [ 'category' => 'skm_event_category', 'tag' => 'skm_event_tag' ] as $arg => $taxonomy ) {
			$terms = $this->slug_list( $args[ $arg ] ?? '' );
			if ( $terms === [] ) {
				continue;
			}
			$tq[] = [
				'taxonomy' => $taxonomy,
				'field'    => 'slug',
				'terms'    => $terms,
				'operator' => 'IN', // OR within the facet
			];
		}
		if ( count( $tq ) > 1 ) {
			$tq['relation'] = 'AND'; // AND across facets
		}
		return $tq;
	}

	/**
	 * Normalize a slug arg to a clean list.
	 *
	 * Accepts an array, or a comma-separated string (how the filter form and the
	 * shortcode pass multiple values). Slugs are sanitized because they arrive
	 * from a query string.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private function slug_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return [];
		}
		$out = [];
		foreach ( $value as $slug ) {
			$slug = sanitize_title( (string) $slug );
			if ( $slug !== '' && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}
		return $out;
	}

	/** @return array|null a meta clause limiting to featured events, or null */
	private function featured_clause( array $args ): ?array {
		if ( empty( $args['featured'] ) ) {
			return null;
		}
		return [ 'key' => 'featured', 'value' => '1', 'compare' => '=' ];
	}

	/**
	 * Filter by organizer ("Host") or venue.
	 *
	 * Matches the flat `_skm_organizer_id` / `_skm_venue_id` rows EventSync
	 * mirrors from the relation field — the serialized value itself is not
	 * safely queryable. Several ids OR together within the facet.
	 */
	private function relation_clause( array $args, string $arg, string $meta_key ): ?array {
		$ids = $args[ $arg ] ?? '';
		if ( is_int( $ids ) ) {
			$ids = [ $ids ]; // query( [ 'venue' => 6 ] ) — an ID, not "no filter"
		}
		if ( is_string( $ids ) ) {
			$ids = $ids === '' ? [] : explode( ',', $ids );
		}
		if ( ! is_array( $ids ) ) {
			return null;
		}
		$clean = [];
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $clean, true ) ) {
				$clean[] = $id;
			}
		}
		if ( $clean === [] ) {
			return null;
		}
		return [
			'key'     => $meta_key,
			'value'   => $clean,
			'compare' => 'IN',
			'type'    => 'NUMERIC',
		];
	}

	/**
	 * @return array|null a meta clause limiting to events in a given series, or
	 * null. The `series` field (single relation) stores a bare post-ID string in
	 * postmeta, so an equality compare matches directly.
	 */
	private function series_clause( array $args ): ?array {
		if ( empty( $args['series'] ) ) {
			return null;
		}
		return [ 'key' => 'series', 'value' => (string) (int) $args['series'], 'compare' => '=' ];
	}
}

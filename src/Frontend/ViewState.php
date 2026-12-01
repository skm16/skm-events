<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

// Loaded explicitly so the standalone tests (no WordPress, no autoloader) can
// use the shared strict date parser. require_once is a no-op when the
// autoloader already loaded it.
require_once __DIR__ . '/../Fields/FieldStore.php';

use DateTimeImmutable;
use DateTimeZone;
use SkmEvents\Events\Occurrence;
use SkmEvents\Fields\FieldStore;

/**
 * Immutable browse-state for one calendar on the page. Parses request params
 * layered over shortcode atts (URL > att > default), exposes state-preserving
 * URL and form building and a per-view range label. Kept WordPress-light: the
 * URL string assembly is an injected callable so the pure merge/override logic
 * is unit-testable without WP.
 *
 * Params are namespaced by a PREFIX so several calendars on one page do not
 * steer each other: the first calendar uses the legacy names (skm_view,
 * skm_month, …) and later ones skm2_view, skm3_view, … (see Calendar). Every
 * public method that takes or returns a param name uses the full, prefixed name
 * — param( 'month' ) gives it.
 *
 * Dates: the cursor and "today" are in the CALENDAR timezone ($tz), which
 * production callers resolve with Helpers::tz(); the America/New_York default
 * here exists only so the standalone tests need no WordPress. Every cursor read
 * from a URL is parsed strictly (a real day or month, round-trip checked);
 * anything else, including arrays, silently falls back to the current period.
 */
final class ViewState {

	public const VIEWS    = [ 'list', 'month', 'week', 'day', 'summary', 'photo', 'map' ];
	public const SWITCHER = [ 'list', 'month', 'week', 'day' ];

	/** Facet query params (first calendar's names) -> the att key each one feeds. */
	public const FACETS = [
		'skm_cat' => 'category',
		'skm_tag' => 'tag',
		'skm_org' => 'organizer',
	];

	/** Facet param suffixes -> att keys, for any prefix. */
	private const FACET_KEYS = [
		'cat' => 'category',
		'tag' => 'tag',
		'org' => 'organizer',
	];

	/**
	 * Every param suffix a calendar owns. 'date' is not generated any more; it
	 * is read as an alias of 'day' (1.8.0's month/week day links used it) and
	 * stripped from base URLs like the rest.
	 */
	private const KEYS = [ 'view', 'month', 'week', 'day', 'date', 's', 'page', 'cat', 'tag', 'org' ];

	/** Cap selections per facet so a crafted URL cannot build a huge IN() clause. */
	private const MAX_FACET_VALUES = 30;

	/**
	 * @param callable $urlBuilder fn(string $base, array $args): string
	 */
	private function __construct(
		private readonly string $view,
		private readonly string $cursor,      // YYYY-MM (month) | YYYY-MM-DD (week/day) | '' (list)
		private readonly string $search,
		private readonly int $page,
		private readonly array $atts,         // category/tag/featured/limit/from/to passthrough
		private readonly string $baseUrl,
		private readonly DateTimeZone $tz,
		private readonly DateTimeImmutable $now,
		private $urlBuilder,
		private readonly string $prefix,
		private readonly array $fixed         // att keys a URL facet may not change
	) {}

	/**
	 * Build from atts + GET. $get is injected (in WP, pass wp_unslash( $_GET ));
	 * $urlBuilder, $now and $tz are injected by production callers (Calendar)
	 * and by tests.
	 *
	 * @param array         $atts       shortcode atts (may be empty on the archive)
	 * @param array         $get        request params
	 * @param string        $baseUrl    current page URL without this calendar's params
	 * @param callable|null $urlBuilder fn(string,array):string
	 * @param string        $prefix     param namespace: 'skm', 'skm2', …
	 * @param array         $fixed      constraints a URL facet must not override,
	 *                                  e.g. [ 'category' => 'yoga' ] on that term's archive
	 */
	public static function fromRequest(
		array $atts,
		array $get,
		string $baseUrl,
		?callable $urlBuilder = null,
		?DateTimeImmutable $now = null,
		?DateTimeZone $tz = null,
		string $prefix = 'skm',
		array $fixed = []
	): self {
		$tz     = $tz ?? new DateTimeZone( 'America/New_York' );
		$now    = $now !== null ? $now->setTimezone( $tz ) : new DateTimeImmutable( 'now', $tz );
		$prefix = preg_match( '/^skm\d*$/D', $prefix ) ? $prefix : 'skm';
		$in     = static fn( string $key ) => $get[ $prefix . '_' . $key ] ?? null;

		// View: URL > att > default 'list'. Validate against the known set.
		$view = self::scalar( $in( 'view' ) ?? ( $atts['view'] ?? 'list' ) );
		if ( ! in_array( $view, self::VIEWS, true ) ) {
			$view = 'list';
		}

		$search = $in( 's' ) !== null ? trim( self::scalar( $in( 's' ) ) ) : self::scalar( $atts['search'] ?? '' );
		$page   = max( 1, (int) self::scalar( $in( 'page' ) ?? '1' ) );

		// Fixed constraints are the page's identity (a category archive's own
		// term), so they are applied last-word: a URL facet for the same key is
		// ignored rather than allowed to replace them. Free facets ride in $atts,
		// which already carries category/tag through to the repository, and
		// inherit "URL param > shortcode att > default".
		$fixed = array_filter( $fixed, static fn( $v ) => is_scalar( $v ) && (string) $v !== '' );
		foreach ( self::FACET_KEYS as $key => $att ) {
			$raw = $in( $key );
			if ( $raw === null || isset( $fixed[ $att ] ) ) {
				continue;
			}
			$value = self::clean_facet( $raw );
			if ( $value !== '' ) {
				$atts[ $att ] = $value;
			} else {
				unset( $atts[ $att ] ); // an empty selection clears an att-set default
			}
		}
		$atts = array_map( 'strval', $fixed ) + $atts;

		$cursor = self::resolve_cursor( $view, $in, $now );

		if ( $urlBuilder === null ) {
			$urlBuilder = static function ( string $base, array $args ): string {
				// add_query_arg() does not encode values; a search for "rock & roll"
				// would otherwise end the query string at the ampersand.
				return \add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), $base );
			};
		}

		return new self( $view, $cursor, $search, $page, $atts, $baseUrl, $tz, $now, $urlBuilder, $prefix, array_keys( $fixed ) );
	}

	/**
	 * Every param a calendar with this prefix owns — what a base URL must be
	 * stripped of before this calendar adds its own state back.
	 *
	 * @return string[]
	 */
	public static function paramNames( string $prefix = 'skm' ): array {
		return array_map( static fn( string $key ): string => $prefix . '_' . $key, self::KEYS );
	}

	/**
	 * A strict month: 'Y-m' with a month of 01–12, else ''. Arrays, objects and
	 * anything with extra characters are rejected without a warning.
	 *
	 * @param mixed $value
	 */
	public static function month( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})$/D', $value, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], 1, (int) $m[1] ) ? $value : '';
	}

	/**
	 * The time-zone abbreviation to show beside an event's own local time when
	 * the calendar shows a different wall clock at that instant ('' otherwise),
	 * e.g. 'NZDT' for an Auckland event on a Los Angeles calendar. Compared by
	 * offset, so two zone names that agree at that moment add nothing.
	 */
	public static function zoneNote( DateTimeImmutable $local, DateTimeZone $calendar ): string {
		return $local->getOffset() === $local->setTimezone( $calendar )->getOffset() ? '' : $local->format( 'T' );
	}

	/** A scalar request value as a string; '' for arrays/objects (no warning). */
	private static function scalar( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Normalize a facet value from the query string.
	 *
	 * Accepts a repeated param (`skm_cat[]=a&skm_cat[]=b`) or a comma-separated
	 * string, and returns a comma-separated list. Values are passed through
	 * sanitize_title / intval downstream; this only fixes the shape and caps the
	 * count so a hand-crafted URL cannot build an enormous IN() clause. Nested
	 * arrays are dropped.
	 *
	 * @param mixed $raw
	 */
	private static function clean_facet( $raw ): string {
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return '';
		}
		$out = [];
		foreach ( $raw as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = trim( (string) $value );
			if ( $value !== '' && ! in_array( $value, $out, true ) ) {
				$out[] = $value;
			}
			if ( count( $out ) >= self::MAX_FACET_VALUES ) {
				break;
			}
		}
		return implode( ',', $out );
	}

	/**
	 * Resolve the date cursor per view; anything not a real date in a
	 * supported year (in_range()) is the current period.
	 */
	private static function resolve_cursor( string $view, callable $in, DateTimeImmutable $now ): string {
		switch ( $view ) {
			case 'month':
				$month = self::month( $in( 'month' ) );
				return self::in_range( $month ) ? $month : $now->format( 'Y-m' );
			case 'week':
				$day = FieldStore::date( $in( 'week' ) );
				return self::monday( self::in_range( $day ) ? $day : '', $now );
			case 'day':
				$day = FieldStore::date( $in( 'day' ) ?? $in( 'date' ) );
				return self::in_range( $day ) ? $day : $now->format( 'Y-m-d' );
			default:
				return '';
		}
	}

	/**
	 * Whether a Y-m / Y-m-d cursor lies in years 1000–9998 ('' does not). The
	 * views and the query window reach a few days past the period: from a
	 * cursor in 9999 that is year 10000, which PHP formats as '10000-01-01'
	 * but cannot parse back (the week view died with HTTP 500). Prev/next from
	 * the first or last supported period simply lands on the current one.
	 */
	private static function in_range( string $cursor ): bool {
		$year = (int) substr( $cursor, 0, 4 );
		return $year >= 1000 && $year <= 9998;
	}

	/** The Monday (Y-m-d) of the week containing $ymd, or of $now's week when $ymd is ''. */
	private static function monday( string $ymd, DateTimeImmutable $now ): string {
		$base = $ymd !== '' ? new DateTimeImmutable( $ymd . ' 00:00:00', $now->getTimezone() ) : $now;
		return $base->modify( '-' . ( (int) $base->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' );
	}

	public function view(): string { return $this->view; }
	public function cursor(): string { return $this->cursor; }
	public function search(): string { return $this->search; }
	public function page(): int { return $this->page; }
	public function atts(): array { return $this->atts; }
	public function is( string $view ): bool { return $this->view === $view; }
	public function tz(): DateTimeZone { return $this->tz; }
	public function prefix(): string { return $this->prefix; }

	/** Whether an att (category/tag/organizer) is fixed by the page, not a visitor facet. */
	public function isFixed( string $att ): bool {
		return in_array( $att, $this->fixed, true );
	}

	/** This calendar's full param name for a key: param( 'month' ) -> 'skm_month' / 'skm2_month'. */
	public function param( string $key ): string {
		return $this->prefix . '_' . $key;
	}

	/** The active date param name for the current view (or '' for list-like). */
	public function dateParam(): string {
		return self::dateKey( $this->view ) === '' ? '' : $this->param( self::dateKey( $this->view ) );
	}

	private static function dateKey( string $view ): string {
		return in_array( $view, [ 'month', 'week', 'day' ], true ) ? $view : '';
	}

	/**
	 * This calendar's current state as query args (full param names). Fixed
	 * constraints are not URL state, so they never appear here.
	 *
	 * @return array<string,string|int|null>
	 */
	private function args(): array {
		$args = [
			$this->param( 'view' )  => $this->view,
			$this->param( 'month' ) => $this->view === 'month' ? $this->cursor : null,
			$this->param( 'week' )  => $this->view === 'week' ? $this->cursor : null,
			$this->param( 'day' )   => $this->view === 'day' ? $this->cursor : null,
			$this->param( 's' )     => $this->search !== '' ? $this->search : null,
			$this->param( 'page' )  => $this->page > 1 ? $this->page : null,
		];
		// Keep the active facets on every generated link, so switching view or
		// paging does not silently drop the visitor's filters.
		foreach ( self::FACET_KEYS as $key => $att ) {
			$args[ $this->param( $key ) ] = ! $this->isFixed( $att ) && ( $this->atts[ $att ] ?? '' ) !== '' ? $this->atts[ $att ] : null;
		}
		return $args;
	}

	/** @return array<string,string|int> state args with $overrides applied, empties dropped */
	private function merged( array $overrides ): array {
		$args = $this->args();
		foreach ( $overrides as $k => $v ) {
			$args[ $k ] = $v;
		}
		return array_filter( $args, static fn( $v ) => $v !== null && $v !== '' );
	}

	/**
	 * Build a URL that preserves current state, applying $overrides (full param
	 * names). Passing a key with value '' or null drops it. The base URL keeps
	 * everything that is not this calendar's (other calendars' params, a
	 * page_id on plain permalinks), so those survive every link.
	 */
	public function url( array $overrides = [] ): string {
		return ( $this->urlBuilder )( $this->baseUrl, $this->merged( $overrides ) );
	}

	/**
	 * Build a switcher URL to $targetView. Carries search and facets, resets
	 * pagination and drops every date param the target does not own, so
	 * Month -> Week never leaves a stale month param behind. The visitor's place
	 * in time travels with them: the target opens on the period containing the
	 * day they were looking at — today when the current period contains it,
	 * otherwise its first day. From the list view (no period) the target opens
	 * on the current period.
	 */
	public function switchUrl( string $targetView ): string {
		$overrides = [ $this->param( 'view' ) => $targetView, $this->param( 'page' ) => null ];
		foreach ( [ 'month', 'week', 'day' ] as $key ) {
			$overrides[ $this->param( $key ) ] = null;
		}
		$anchor = $this->anchorDay();
		$target = self::dateKey( $targetView );
		if ( $anchor !== '' && $target !== '' ) {
			$overrides[ $this->param( $target ) ] = match ( $target ) {
				'month' => substr( $anchor, 0, 7 ),
				'week'  => self::monday( $anchor, $this->now ),
				default => $anchor,
			};
		}
		return $this->url( $overrides );
	}

	/** The day view URL for one date (Y-m-d), keeping search and facets. */
	public function dayUrl( string $ymd ): string {
		return $this->url( [
			$this->param( 'view' )  => 'day',
			$this->param( 'month' ) => null,
			$this->param( 'week' )  => null,
			$this->param( 'day' )   => $ymd,
			$this->param( 'page' )  => null,
		] );
	}

	/** The URL of results page $n (page 1 drops the param). */
	public function pageUrl( int $n ): string {
		return $this->url( [ $this->param( 'page' ) => $n > 1 ? $n : null ] );
	}

	/** The day that represents the current period: today when inside it, else its first day. */
	private function anchorDay(): string {
		$today = $this->now->format( 'Y-m-d' );
		switch ( $this->view ) {
			case 'month':
				return substr( $today, 0, 7 ) === $this->cursor ? $today : $this->cursor . '-01';
			case 'week':
				return self::monday( $today, $this->now ) === $this->cursor ? $today : $this->cursor;
			case 'day':
				return $this->cursor;
			default:
				return '';
		}
	}

	/**
	 * Where a GET form of this calendar submits: the base URL without its
	 * query string (a GET form replaces the query; hiddenFields() carries it).
	 */
	public function formAction(): string {
		return (string) preg_replace( '/[?#].*$/s', '', $this->baseUrl );
	}

	/**
	 * Hidden inputs a GET form needs so a submit keeps everything the form
	 * does not edit: the base URL's own query args (other calendars' state, a
	 * page_id on plain permalinks), then this calendar's state with $overrides
	 * applied. Pass null for every param the form's visible controls supply,
	 * and for the page so a new search or filter starts at page 1.
	 *
	 * @return array<int,array{0:string,1:string}> [name, value] pairs
	 */
	public function hiddenFields( array $overrides = [] ): array {
		$fields = [];
		$query  = (string) parse_url( $this->baseUrl, PHP_URL_QUERY );
		// Split by hand rather than parse_str(): parse_str rewrites '.' and ' '
		// in names, and the names must round-trip exactly.
		foreach ( $query === '' ? [] : explode( '&', $query ) as $pair ) {
			if ( $pair === '' ) {
				continue;
			}
			$parts    = explode( '=', $pair, 2 );
			$fields[] = [ urldecode( $parts[0] ), urldecode( $parts[1] ?? '' ) ];
		}
		foreach ( $this->merged( $overrides ) as $name => $value ) {
			$fields[] = [ (string) $name, (string) $value ];
		}
		return $fields;
	}

	/**
	 * Where the calendar places an occurrence: [start, end] in the calendar
	 * timezone. A timed occurrence is its instant converted to the calendar
	 * zone, so an Auckland 9 am talk lands on the Los Angeles calendar the
	 * afternoon before. An all-day occurrence names dates, not instants, so it
	 * keeps its own dates whatever the calendar's zone.
	 *
	 * @return array{0:DateTimeImmutable,1:DateTimeImmutable}
	 */
	public function place( Occurrence $occ ): array {
		if ( $occ->all_day ) {
			$start = new DateTimeImmutable( $occ->start->format( 'Y-m-d H:i:s' ), $this->tz );
			$end   = new DateTimeImmutable( $occ->end->format( 'Y-m-d H:i:s' ), $this->tz );
		} else {
			$start = $occ->start->setTimezone( $this->tz );
			$end   = $occ->end->setTimezone( $this->tz );
		}
		return [ $start, $end < $start ? $start : $end ];
	}

	/** Whether an occurrence, as placed, touches any day from $from to $to (Y-m-d, inclusive). */
	public function touches( Occurrence $occ, string $from, string $to ): bool {
		[ $start, $end ] = $this->place( $occ );
		return $start->format( 'Y-m-d' ) <= $to && $end->format( 'Y-m-d' ) >= $from;
	}

	/**
	 * The first and last day (Y-m-d) the current view shows, or null for the
	 * list-like views, which have no fixed period.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public function period(): ?array {
		switch ( $this->view ) {
			case 'month':
				$first = new DateTimeImmutable( $this->cursor . '-01', $this->tz );
				return [ $first->format( 'Y-m-d' ), $first->format( 'Y-m-t' ) ];
			case 'week':
				// Calendar-date arithmetic (wall clock), never +86400: a week that
				// crosses a daylight-saving change still ends on its Sunday.
				return [ $this->cursor, ( new DateTimeImmutable( $this->cursor, $this->tz ) )->modify( '+6 days' )->format( 'Y-m-d' ) ];
			case 'day':
				return [ $this->cursor, $this->cursor ];
			default:
				return null;
		}
	}

	/** Human range label for the toolbar, per view. */
	public function rangeLabel(): string {
		switch ( $this->view ) {
			case 'month':
				return ( new DateTimeImmutable( $this->cursor . '-01', $this->tz ) )->format( 'F Y' );
			case 'week':
				$mon = new DateTimeImmutable( $this->cursor . ' 00:00:00', $this->tz );
				$sun = $mon->modify( '+6 days' );
				return $mon->format( 'M j' ) . ' – ' . $sun->format( 'M j, Y' );
			case 'day':
				return ( new DateTimeImmutable( $this->cursor . ' 00:00:00', $this->tz ) )->format( 'l, F j, Y' );
			default:
				return 'Upcoming';
		}
	}

	/** The cursor value for stepping prev/next in the current view's units. */
	public function steppedCursor( int $direction ): string {
		switch ( $this->view ) {
			case 'month':
				return ( new DateTimeImmutable( $this->cursor . '-01', $this->tz ) )
					->modify( ( $direction >= 0 ? '+' : '-' ) . '1 month' )->format( 'Y-m' );
			case 'week':
				return ( new DateTimeImmutable( $this->cursor . ' 00:00:00', $this->tz ) )
					->modify( ( $direction >= 0 ? '+' : '-' ) . '7 days' )->format( 'Y-m-d' );
			case 'day':
				return ( new DateTimeImmutable( $this->cursor . ' 00:00:00', $this->tz ) )
					->modify( ( $direction >= 0 ? '+' : '-' ) . '1 day' )->format( 'Y-m-d' );
			default:
				return '';
		}
	}

	/** The cursor value representing "today/this period" for the current view. */
	public function todayCursor(): string {
		return match ( $this->view ) {
			'month' => $this->now->format( 'Y-m' ),
			'week'  => self::monday( '', $this->now ),
			'day'   => $this->now->format( 'Y-m-d' ),
			default => '',
		};
	}
}

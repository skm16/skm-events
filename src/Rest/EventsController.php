<?php
declare( strict_types = 1 );

namespace SkmEvents\Rest;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Events\EventRepository;
use SkmEvents\Events\Occurrence;
use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\Text;
use SkmEvents\Support\Helpers;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Read-only REST API: list + single. Routes register only when the
 * expose_rest_routes option is on. Output is a normalized occurrence shape that
 * NEVER includes the private join URL.
 *
 * What a public consumer may see matches the public pages:
 *   - excerpt is the plugin's plain text (Text::excerpt()), never the theme's;
 *   - related venues, organizers and series are published ones only
 *     (Links::related()); a password-protected venue or organizer is listed by
 *     name only (no address, coordinates or email);
 *   - a password-protected event keeps its title, dates, status and terms;
 *     its excerpt, related posts, virtual details and registration URL are
 *     what the password protects, so they are empty — for every requester,
 *     including one who entered the password: these responses are public and
 *     may be cached (the preview says so), so they never depend on the
 *     visitor's password cookie (Text::has_password(), not
 *     post_password_required());
 *   - select values (status, virtual mode and provider) are one of the
 *     field's choices: a stored value is not trusted to be one.
 */
final class EventsController {

	private const NS = 'skm-events/v1';

	public function hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		if ( ! (bool) Helpers::get_option( 'expose_rest_routes', 1 ) ) {
			return;
		}

		register_rest_route( self::NS, '/events', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true', // public, read-only
			'callback'            => [ $this, 'list_events' ],
			'args'                => [
				// Dates are validated here, at the route, so a malformed value is a
				// 400 rest_invalid_param naming the parameter — never an exception.
				'from'     => [
					'type'              => 'string',
					'description'       => 'First day of the window, YYYY-MM-DD (a real date; the compact YYYYMMDD is also accepted and surrounding whitespace ignored) in the calendar timezone. Default: today, or the horizon before today when past events are shown.',
					'validate_callback' => [ self::class, 'validate_date' ],
					'sanitize_callback' => [ self::class, 'sanitize_date' ],
				],
				'to'       => [
					'type'              => 'string',
					'description'       => 'Last day of the window, YYYY-MM-DD (or YYYYMMDD), on or after from. Default: the recurrence horizon after today (or after from, when from is later). Clamped to five years from today; a window that starts beyond that returns no events.',
					'validate_callback' => [ self::class, 'validate_date' ],
					'sanitize_callback' => [ self::class, 'sanitize_date' ],
				],
				'category' => [ 'type' => 'string' ],
				'tag'      => [ 'type' => 'string' ],
				'featured' => [ 'type' => 'boolean' ],
				'search'   => [ 'type' => 'string' ],
				// Clamp limit at the route layer. The endpoint is public; an unbounded
				// limit would let a caller force a huge JSON serialization. minimum/
				// maximum make WP reject out-of-range values before the callback runs.
				'limit'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
				'page'     => [ 'type' => 'integer', 'minimum' => 1 ],
			],
		] );

		register_rest_route( self::NS, '/events/(?P<id>\d+)', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'single_event' ],
			'args'                => [
				'id' => [ 'type' => 'integer', 'required' => true ],
			],
		] );

		// Calendar hover preview. Deliberately separate from /events/<id>:
		// that route returns UPCOMING occurrences, so a past event yields an
		// empty array — and the month grid routinely shows past months. This
		// returns the event's own fields, which do not depend on a date window.
		register_rest_route( self::NS, '/preview/(?P<id>\d+)', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'preview' ],
			'args'                => [
				'id' => [ 'type' => 'integer', 'required' => true ],
			],
		] );
	}

	/**
	 * Route validation for from/to: a string naming a real date (YYYY-MM-DD,
	 * leap years honored; 2026-02-30 and 2026-99-01 are rejected), and for `to`,
	 * not before a valid `from`. An empty string means "not given" (default
	 * bound), as it always has. Arrays and other shapes are rejected.
	 *
	 * @param mixed $value
	 * @return true|WP_Error
	 */
	public static function validate_date( $value, WP_REST_Request $request, string $param ) {
		if ( $value === '' || $value === null ) {
			return true;
		}
		if ( ! is_string( $value ) || FieldStore::date( $value ) === '' ) {
			/* translators: %s: parameter name */
			return new WP_Error( 'rest_invalid_param', sprintf( __( '%s must be a real date in the form YYYY-MM-DD (or YYYYMMDD).', 'skm-events' ), $param ), [ 'status' => 400 ] );
		}
		if ( $param === 'to' ) {
			$from = $request->get_param( 'from' );
			$from = is_string( $from ) ? FieldStore::date( $from ) : '';
			if ( $from !== '' && $from > FieldStore::date( $value ) ) {
				return new WP_Error( 'rest_invalid_param', __( 'to must be on or after from.', 'skm-events' ), [ 'status' => 400 ] );
			}
		}
		return true;
	}

	/** Normalize a validated date to YYYY-MM-DD ('' when not given). @param mixed $value */
	public static function sanitize_date( $value ): string {
		return FieldStore::date( $value );
	}

	/**
	 * Minimal payload for the calendar hover card: title, excerpt, image.
	 * Date/time is already in the calendar markup, so it is not repeated here.
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response {
		$id = (int) $request->get_param( 'id' );

		if ( get_post_type( $id ) !== 'skm_event' || get_post_status( $id ) !== 'publish' ) {
			return new WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		// Plain, decoded text: the consumer renders this with textContent,
		// which shows "&#8217;" literally rather than as an apostrophe. Never
		// a password-protected event's excerpt — not even for a visitor who
		// entered the password — because this response is publicly cacheable.
		$excerpt = Text::public_excerpt( $id );
		if ( mb_strlen( $excerpt ) > 260 ) {
			$excerpt = mb_substr( $excerpt, 0, 260 ) . '…';
		}

		$response = new WP_REST_Response( [
			'id'        => $id,
			'title'     => Text::plain( (string) get_the_title( $id ) ),
			'excerpt'   => $excerpt,
			'image'     => (string) ( get_the_post_thumbnail_url( $id, 'medium' ) ?: '' ),
			'permalink' => (string) get_permalink( $id ),
		], 200 );

		// Event copy changes rarely; let the browser reuse it across hovers and
		// page views rather than re-requesting on every pointer entry. Safe for
		// shared caches: nothing above depends on the requester.
		$response->header( 'Cache-Control', 'public, max-age=300' );

		return $response;
	}

	public function list_events( WP_REST_Request $request ): WP_REST_Response {
		$args = [
			'from'     => (string) $request->get_param( 'from' ),
			'to'       => (string) $request->get_param( 'to' ),
			'category' => sanitize_title( (string) $request->get_param( 'category' ) ),
			'tag'      => sanitize_title( (string) $request->get_param( 'tag' ) ),
			'featured' => (bool) $request->get_param( 'featured' ),
			'search'   => sanitize_text_field( (string) $request->get_param( 'search' ) ),
		];
		$limit = (int) $request->get_param( 'limit' );
		if ( $limit > 0 ) {
			$args['limit'] = $limit;
		}
		$page = (int) $request->get_param( 'page' );
		if ( $page > 0 ) {
			$args['page'] = $page;
		}

		$result = ( new EventRepository() )->query( $args );

		$data = array_map( [ $this, 'normalize' ], $result['occurrences'] );

		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) $result['pages'] );
		return $response;
	}

	public function single_event( WP_REST_Request $request ): WP_REST_Response {
		$id = (int) $request->get_param( 'id' );
		if ( get_post_type( $id ) !== 'skm_event' || get_post_status( $id ) !== 'publish' ) {
			return new WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}
		// Return all occurrences of this single event within the default horizon.
		// post_id scopes BOTH repository passes to this one post (post__in), so we
		// expand only this event's recurrence — not the whole calendar — then keep
		// every occurrence. The repository already filters by post, so no PHP
		// post-filter is needed.
		$months = EventRepository::horizon();
		$tz     = Helpers::tz();
		$from   = ( new \DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' );
		$to     = ( new \DateTimeImmutable( 'now', $tz ) )->modify( '+' . $months . ' months' )->format( 'Y-m-d' );

		$result = ( new EventRepository() )->query( [
			'post_id'  => $id,
			'from'     => $from,
			'to'       => $to,
			'paginate' => false,
		] );

		return new WP_REST_Response( array_map( [ $this, 'normalize' ], $result['occurrences'] ), 200 );
	}

	/** Per-post normalized data, memoized by post_id. */
	private array $post_cache = [];

	/**
	 * Normalize one occurrence to the public API shape. NO private join URL.
	 *
	 * The post-level fields (terms, venues, organizers, series, virtual, excerpt,
	 * thumbnail, cta) are identical for every occurrence of the same event, so a
	 * 52-week recurring event would otherwise re-read all of them 52×. We compute
	 * them once per post_id (post_data()) and merge only the per-occurrence fields
	 * (key/start/end/timezone/all_day/status) on top.
	 */
	private function normalize( Occurrence $occ ): array {
		return $this->post_data( $occ->post_id ) + [
			'occurrence_key' => $occ->key(),
			'start'          => $occ->start->format( 'c' ),
			'end'            => $occ->end->format( 'c' ),
			'timezone'       => $occ->timezone,
			'all_day'        => $occ->all_day,
			'status'         => self::choice( 'event_status', $occ->status, 'scheduled' ),
		];
	}

	/** $value when it is one of the event field's choices, else $fallback. */
	private static function choice( string $field, string $value, string $fallback ): string {
		return array_key_exists( $value, (array) ( Fields::find( Fields::EVENT, $field )['choices'] ?? [] ) ) ? $value : $fallback;
	}

	/** Build (and memoize) the per-post fields shared across all its occurrences. */
	private function post_data( int $post_id ): array {
		if ( isset( $this->post_cache[ $post_id ] ) ) {
			return $this->post_cache[ $post_id ];
		}

		// get_the_terms() returns terms keyed by term_id. array_values() is
		// REQUIRED so wp_json_encode emits a JSON array, not an id-keyed object.
		$cats = array_values( array_map(
			static fn( $t ) => [ 'slug' => $t->slug, 'name' => $t->name ],
			(array) ( get_the_terms( $post_id, 'skm_event_category' ) ?: [] )
		) );
		$tags = array_values( array_map(
			static fn( $t ) => [ 'slug' => $t->slug, 'name' => $t->name ],
			(array) ( get_the_terms( $post_id, 'skm_event_tag' ) ?: [] )
		) );

		// A password-protected event: title, dates, status and terms only.
		$locked = Text::has_password( $post_id );

		// Published related posts only; Links::related() returns a list, so
		// these encode as JSON arrays.
		$venues     = $locked ? [] : array_map( [ $this, 'venue_data' ], Links::related( Helpers::get_field( 'venues', $post_id, [] ), 'skm_event_venue' ) );
		$organizers = $locked ? [] : array_map( [ $this, 'organizer_data' ], Links::related( Helpers::get_field( 'organizers', $post_id, [] ), 'skm_event_organizer' ) );
		$series_id  = $locked ? 0 : ( Links::related( Helpers::get_field( 'series', $post_id, 0 ), 'skm_event_series' )[0] ?? 0 );
		$series     = $series_id > 0
			? [ 'id' => $series_id, 'title' => get_the_title( $series_id ), 'permalink' => get_permalink( $series_id ) ]
			: null;

		$cta_lbl = (string) Helpers::get_field( 'cta_label', $post_id, '' );
		if ( $cta_lbl === '' ) {
			$cta_lbl = (string) Helpers::get_option( 'default_cta_label', 'Learn more' );
		}

		$this->post_cache[ $post_id ] = [
			'post_id'           => $post_id,
			'title'             => get_the_title( $post_id ),
			'permalink'         => get_permalink( $post_id ),
			'excerpt'           => Text::public_excerpt( $post_id ),
			'featured_image_url'=> (string) ( get_the_post_thumbnail_url( $post_id, 'large' ) ?: '' ),
			'categories'        => $cats,
			'tags'              => $tags,
			'venues'            => $venues,
			'organizers'        => $organizers,
			'series'            => $series,
			'virtual'           => [
				'mode'             => self::choice( 'virtual_mode', (string) Helpers::get_field( 'virtual_mode', $post_id, 'in_person' ), 'in_person' ),
				'provider'         => $locked ? 'none' : self::choice( 'virtual_provider', (string) Helpers::get_field( 'virtual_provider', $post_id, 'none' ), 'none' ),
				'public_video_url' => $locked ? '' : (string) Helpers::get_field( 'public_video_url', $post_id, '' ),
				// NOTE: private_join_url is intentionally never included.
			],
			'registration_url'  => $locked ? '' : (string) Helpers::get_field( 'registration_url', $post_id, '' ),
			'cta_label'         => $cta_lbl,
		];
		return $this->post_cache[ $post_id ];
	}

	/** A published venue (see post_data()); a password-protected one by name only. */
	private function venue_data( int $id ): array {
		$open = ! Text::has_password( $id );
		return [
			'id'      => $id,
			'name'    => get_the_title( $id ),
			'address' => $open ? trim( implode( ', ', array_filter( [
				(string) Helpers::get_field( 'address_1', $id, '' ),
				(string) Helpers::get_field( 'city', $id, '' ),
				(string) Helpers::get_field( 'state', $id, '' ),
			] ) ) ) : '',
			'lat'     => $open ? Helpers::get_field( 'lat', $id, null ) : null,
			'lng'     => $open ? Helpers::get_field( 'lng', $id, null ) : null,
		];
	}

	/** A published organizer (see post_data()); a password-protected one by name only. */
	private function organizer_data( int $id ): array {
		return [
			'id'    => $id,
			'name'  => get_the_title( $id ),
			'email' => Text::has_password( $id ) ? '' : (string) Helpers::get_field( 'email', $id, '' ),
		];
	}
}

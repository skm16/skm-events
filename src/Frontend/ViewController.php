<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Events\EventRepository;
use SkmEvents\Fields\FieldStore;

/**
 * Turns a ViewState into a query result by resolving the per-view date window
 * and calling EventRepository. Single entry point for both the shortcode and the
 * archive, so window/pagination logic lives in exactly one place.
 */
final class ViewController {

	/**
	 * @return array{result: array, state: ViewState}
	 */
	public function handle( ViewState $state ): array {
		$atts = $state->atts();

		// category/tag/organizer may carry several comma-separated values from the
		// facet filters. They are passed through as-is because the repository
		// sanitizes each value individually — running sanitize_title() on the whole
		// list here would collapse "a,b" into the single slug "ab".
		$args = [
			'category'  => isset( $atts['category'] ) ? (string) $atts['category'] : '',
			'tag'       => isset( $atts['tag'] ) ? (string) $atts['tag'] : '',
			'organizer' => isset( $atts['organizer'] ) ? (string) $atts['organizer'] : '',
			'featured'  => isset( $atts['featured'] ) && in_array( strtolower( (string) $atts['featured'] ), [ 'true', '1', 'yes' ], true ),
			'search'    => sanitize_text_field( $state->search() ),
		];
		if ( isset( $atts['limit'] ) && $atts['limit'] !== '' ) {
			$args['limit'] = (int) $atts['limit'];
		}

		[ $from, $to, $paginate ] = $this->window( $state, $atts );
		if ( $from !== '' ) { $args['from'] = $from; }
		if ( $to !== '' )   { $args['to'] = $to; }
		if ( ! $paginate )  { $args['paginate'] = false; }
		if ( $paginate )    { $args['page'] = $state->page(); }

		// summary still defaults to a small limit when embedded with no explicit one.
		if ( $state->is( 'summary' ) && ! isset( $args['limit'] ) ) {
			$args['limit'] = 5;
		}

		$repo   = new EventRepository();
		$result = $repo->query( $args );

		// A page past the end (a bookmarked "page 5" after events have passed)
		// shows the last page, with its pagination, rather than "No upcoming
		// events." and no way back. Here, not in the repository: a REST client
		// paging until it gets an empty array must still get one.
		if ( $paginate && $result['page'] > $result['pages'] ) {
			$args['page'] = $result['pages'];
			$result       = $repo->query( $args );
		}

		// Month/week/day: keep exactly what the calendar places inside its period.
		// The query window is a day wider on each side (see window()), because an
		// all-day event keeps its own dates while its instants, in another
		// timezone, can sit outside the calendar-zone window.
		$period = $state->period();
		if ( $period !== null ) {
			$result['occurrences'] = array_values( array_filter(
				$result['occurrences'],
				static fn( $occ ): bool => $state->touches( $occ, $period[0], $period[1] )
			) );
			$result['total'] = count( $result['occurrences'] );
		}

		// Views read each event's categories (colours, pills): one query, not one per event.
		update_object_term_cache( array_unique( array_map( static fn( $o ) => $o->post_id, $result['occurrences'] ) ), 'skm_event' );

		// Pinned "Featured" strip: list view, first page only. Not when the list is
		// featured-only (it would repeat the list), nor when an embed pins its own
		// window or size (it would add cards outside the dates or over the limit).
		$bounded = isset( $args['from'] ) || isset( $args['to'] ) || isset( $args['limit'] );
		if ( $state->is( 'list' ) && $state->page() === 1 && ! $args['featured'] && ! $bounded ) {
			$result['featured'] = $repo->featured_upcoming( $args );
		}

		return [ 'result' => $result, 'state' => $state ];
	}

	/**
	 * Resolve [from, to, paginate] from the view + cursor. List/summary/photo/map
	 * use the default horizon (or the embed's own from/to) and paginate;
	 * month/week/day query their period padded by a day each side — handle()
	 * trims the result to the period as the calendar places it. Dates are
	 * calendar-date arithmetic in the calendar timezone, so a period that crosses
	 * a daylight-saving change keeps whole days.
	 *
	 * Embed from/to atts must each be a real Y-m-d date; anything else is
	 * ignored (that bound falls back to the default). A from after to is passed
	 * on as given and yields no events — see EventRepository::resolve_window().
	 *
	 * @return array{0:string,1:string,2:bool}
	 */
	private function window( ViewState $state, array $atts ): array {
		$period = $state->period();
		if ( $period !== null ) {
			$tz = $state->tz();
			return [
				( new \DateTimeImmutable( $period[0], $tz ) )->modify( '-1 day' )->format( 'Y-m-d' ),
				( new \DateTimeImmutable( $period[1], $tz ) )->modify( '+1 day' )->format( 'Y-m-d' ),
				false,
			];
		}
		return [ FieldStore::date( $atts['from'] ?? '' ), FieldStore::date( $atts['to'] ?? '' ), true ];
	}
}

<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use DateTimeImmutable;

/**
 * Builds a schema.org/Event JSON-LD blob for a single event post. Output is
 * encoded with wp_json_encode and printed inside a script tag by the caller.
 *
 * Text values are plain (Text::plain(), Text::excerpt()): JSON readers do not
 * decode HTML entities, and the theme's excerpt (with its "Continue reading"
 * link) is never used. location is the first PUBLISHED venue
 * (Links::related(); a password-protected one by name only) and, for a
 * virtual or hybrid event, a VirtualLocation with the PUBLIC video URL — never
 * the private join URL, and not for a password-protected event, whose page
 * hides its joining details.
 */
final class Schema {

	/**
	 * Return a ready-to-print <script type="application/ld+json"> string.
	 *
	 * @param DateTimeImmutable|null $start Override start (the featured occurrence).
	 *                                      When null, reads the base start_at field.
	 * @param DateTimeImmutable|null $end   Override end. When null, reads end_at.
	 */
	public static function event_jsonld( int $post_id, ?DateTimeImmutable $start = null, ?DateTimeImmutable $end = null ): string {
		$tz    = Helpers::tz( (string) Helpers::get_field( 'timezone', $post_id, '' ) );
		if ( $start === null ) {
			$start = Helpers::parse( (string) Helpers::get_field( 'start_at', $post_id, '' ), $tz );
			$end   = Helpers::parse( (string) Helpers::get_field( 'end_at', $post_id, '' ), $tz );
		}
		if ( $start === null ) {
			return '';
		}

		$status_map = [
			'scheduled' => 'https://schema.org/EventScheduled',
			'canceled'  => 'https://schema.org/EventCancelled',
			'postponed' => 'https://schema.org/EventPostponed',
		];
		$status = (string) Helpers::get_field( 'event_status', $post_id, 'scheduled' );
		$mode   = (string) Helpers::get_field( 'virtual_mode', $post_id, 'in_person' );

		$data = [
			'@context'        => 'https://schema.org',
			'@type'           => 'Event',
			'name'            => Text::plain( get_the_title( $post_id ) ),
			'startDate'       => $start->format( 'c' ),
			'eventStatus'     => $status_map[ $status ] ?? $status_map['scheduled'],
			'url'             => get_permalink( $post_id ),
			'eventAttendanceMode' => match ( $mode ) {
				'virtual' => 'https://schema.org/OnlineEventAttendanceMode',
				'hybrid'  => 'https://schema.org/MixedEventAttendanceMode',
				default   => 'https://schema.org/OfflineEventAttendanceMode',
			},
		];
		if ( $end !== null ) {
			$data['endDate'] = $end->format( 'c' );
		}
		$excerpt = Text::excerpt( $post_id ); // '' for a password-protected event
		if ( $excerpt !== '' ) {
			$data['description'] = $excerpt;
		}
		$thumb = get_the_post_thumbnail_url( $post_id, 'large' );
		if ( $thumb ) {
			$data['image'] = $thumb;
		}

		$places = [];
		$vid    = Links::related( Helpers::get_field( 'venues', $post_id, [] ), 'skm_event_venue' )[0] ?? 0;
		if ( $vid > 0 ) {
			// Imported addresses carry stray (non-breaking) spaces: trim like the
			// pages do. A password-protected venue: its name only.
			$open = ! post_password_required( $vid );
			$f    = static fn( string $name ): string => $open ? Links::text( Helpers::get_field( $name, $vid, '' ) ) : '';
			$addr = array_filter( [
				'@type'           => 'PostalAddress',
				'streetAddress'   => trim( $f( 'address_1' ) . ' ' . $f( 'address_2' ) ),
				'addressLocality' => $f( 'city' ),
				'addressRegion'   => $f( 'state' ),
				'postalCode'      => $f( 'postal_code' ),
				'addressCountry'  => $f( 'country' ),
			] );
			$places[] = array_filter( [
				'@type'   => 'Place',
				'name'    => Text::plain( get_the_title( $vid ) ),
				'address' => count( $addr ) > 1 ? $addr : null,
			] );
		}
		$video = $mode === 'in_person' || post_password_required( $post_id ) ? '' : esc_url_raw( (string) Helpers::get_field( 'public_video_url', $post_id, '' ) );
		if ( $video !== '' ) {
			$places[] = [ '@type' => 'VirtualLocation', 'url' => $video ];
		}
		if ( $places !== [] ) {
			$data['location'] = count( $places ) === 1 ? $places[0] : $places;
		}

		// JSON_HEX_TAG: stored values (often imported) are printed inside a
		// <script> element, so a literal "</script>" in a venue name or address
		// must not be able to close it. JSON readers decode the \u003C escape back to "<".
		return '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . '</script>';
	}
}

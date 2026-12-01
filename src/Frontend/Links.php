<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

/**
 * Where the plugin's own links point, and how stored contact/address values
 * become safe links and display text.
 *
 * Venue and organizer data mostly arrives by import, so it is untidy in ways a
 * template should not have to know about: addresses padded with non-breaking
 * spaces, websites typed without a scheme ("www.example.org"), phone numbers
 * with spaces ("+ 65 6332 4388"). Everything here returns '' rather than a
 * broken or unsafe link, so callers can simply skip empty values.
 */
final class Links {

	/**
	 * The page chosen as the events archive page (Settings → events_archive_page),
	 * or 0 when none is set or it is not a published page. A draft or trashed
	 * page must not become the target of every "all events" link and redirect.
	 * Neither may the site's Posts page: WordPress serves it as the blog index,
	 * not as a page, so the calendar would vanish behind the redirect.
	 */
	public static function archive_page_id(): int {
		$id = (int) Helpers::get_option( 'events_archive_page', 0 );
		if ( $id <= 0 || get_post_type( $id ) !== 'page' || get_post_status( $id ) !== 'publish' || $id === (int) get_option( 'page_for_posts' ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * The related venues, organizers or series ($type) that public output may
	 * name, in stored order: published posts of that type only. A private,
	 * draft, pending, scheduled or trashed one — or a stray ID of another
	 * post type written into the field — is never named, linked or described
	 * on pages, calendar views, JSON-LD, the REST API or the feed, whoever
	 * attached it. A password-protected one stays listed, but callers show
	 * only its name (post_password_required()): its page asks for the password.
	 *
	 * @param mixed $ids one ID or a list of IDs, as stored
	 * @return int[]
	 */
	public static function related( $ids, string $type ): array {
		$out = [];
		foreach ( (array) $ids as $id ) {
			$id = is_scalar( $id ) ? (int) $id : 0;
			if ( $id > 0 && get_post_type( $id ) === $type && get_post_status( $id ) === 'publish' ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** Where "all events" links go: the events archive page when set, else the event post-type archive. */
	public static function archive_url(): string {
		$page = self::archive_page_id();
		if ( $page > 0 ) {
			$url = get_permalink( $page );
			if ( is_string( $url ) && $url !== '' ) {
				return $url;
			}
		}
		return (string) get_post_type_archive_link( 'skm_event' );
	}

	/**
	 * Display text for a stored value: trimmed, including the non-breaking
	 * spaces (the character or the &nbsp; entity) that imported addresses carry.
	 *
	 * @param mixed $raw
	 */
	public static function text( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$s     = (string) $raw;
		$clean = preg_replace( '/^(?:\s|\x{00A0}|&nbsp;)+|(?:\s|\x{00A0}|&nbsp;)+$/u', '', $s );
		// preg_replace returns null on invalid UTF-8; fall back to a plain trim.
		return $clean === null ? trim( $s ) : $clean;
	}

	/**
	 * A stored website as an absolute http(s) URL, or ''. A scheme-less value
	 * ("www.example.org", "example.org/path", "example.org:8443/x") gets
	 * https://; anything with another scheme (javascript:, data:, ftp:) or no
	 * plausible host is refused. "host:8443" is a port, not a scheme: a scheme
	 * is never followed directly by a digit in a website value.
	 *
	 * @param mixed $raw
	 */
	public static function web( $raw ): string {
		$s = self::text( $raw );
		if ( $s === '' || preg_match( '/\s/', $s ) ) {
			return '';
		}
		if ( str_starts_with( $s, '//' ) ) {
			$s = 'https:' . $s;
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.-]*:(?!\d)#i', $s ) ) {
			$s = 'https://' . $s;
		}
		$host = (string) wp_parse_url( $s, PHP_URL_HOST );
		if ( ! preg_match( '#^https?://#i', $s ) || ! str_contains( $host, '.' ) ) {
			return '';
		}
		return esc_url_raw( $s, [ 'http', 'https' ] );
	}

	/** The visible text for a website link: the URL without its scheme or trailing slash. */
	public static function web_label( string $url ): string {
		return (string) preg_replace( '#^https?://#i', '', untrailingslashit( $url ) );
	}

	/**
	 * A tel: URI for a stored phone number, or '' when it has too few digits to
	 * dial. Keeps a leading + (international) and the digits; drops the rest.
	 * An extension ("ext. 12", "x89", "#2") is cut off, not merged into the
	 * number: the link dials the main line, the visible text keeps the extension.
	 *
	 * @param mixed $raw
	 */
	public static function tel( $raw ): string {
		$s      = self::text( $raw );
		$digits = (string) preg_replace( '/\D+/', '', (string) preg_split( '/\bext|\bx\s*\d|[#;,]/i', $s )[0] );
		if ( strlen( $digits ) < 3 ) {
			return '';
		}
		return 'tel:' . ( str_starts_with( $s, '+' ) ? '+' : '' ) . $digits;
	}

	/** A mailto: URI for a valid stored email address, or ''. @param mixed $raw */
	public static function mailto( $raw ): string {
		$email = self::text( $raw );
		return is_email( $email ) ? 'mailto:' . $email : '';
	}

	/**
	 * A Google Maps search link for an address (its non-empty parts, joined
	 * with commas), or '' when there is none. A link, not an embed: no API
	 * key, no script, no request to Google until the visitor follows it.
	 *
	 * @param list<mixed> $parts address lines, locality, country
	 */
	public static function map( array $parts ): string {
		$query = implode( ', ', array_filter( array_map( [ self::class, 'text' ], $parts ), 'strlen' ) );
		return $query === '' ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $query );
	}
}

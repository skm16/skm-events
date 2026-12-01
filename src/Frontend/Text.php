<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Text the plugin prints from post content and rich-text fields, built the
 * same way on cards, JSON-LD, the REST API and the .ics feed, whatever the
 * active theme does.
 *
 * excerpt(): not get_the_excerpt(). That runs the theme's excerpt_more and
 * excerpt_length filters, which exist for the theme's own loops: Twenty
 * Twenty-One's appends a "Continue reading" link built from the GLOBAL post,
 * so every card printed that markup as literal text, pointing at another
 * event, and JSON-LD, REST and the feed carried it too. For a protected post
 * it returns core's "There is no excerpt because this is a protected post."
 *
 * rich(): wysiwyg fields (series and organizer descriptions) formatted as ACF
 * formatted them (acf_the_content), so their shortcodes and pasted video URLs
 * keep working without ACF. Not apply_filters( 'the_content' ): other plugins'
 * content filters (share buttons, related posts) must not attach to a field.
 */
final class Text {

	/** Plain text: tags stripped, then entities decoded, for JSON, the feed and textContent consumers. */
	public static function plain( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Whether a post has a password — whoever is asking. Unlike
	 * post_password_required(), this does not change once a visitor has
	 * entered the password (their wp-postpass cookie), so a response decided
	 * by it is the same for everyone and safe for shared caches.
	 *
	 * @param int|\WP_Post $post
	 */
	public static function has_password( $post ): bool {
		$post = get_post( $post );
		return $post instanceof \WP_Post && (string) $post->post_password !== '';
	}

	/**
	 * The excerpt for output that is the same for every visitor and may be
	 * cached or shared — REST responses, the calendar feed: '' for any post
	 * that has a password, even for a visitor who entered it. (Pages, which
	 * WordPress already varies by that cookie, use excerpt().)
	 */
	public static function public_excerpt( int $post_id, int $words = 55 ): string {
		return self::has_password( $post_id ) ? '' : self::excerpt( $post_id, $words );
	}

	/**
	 * A post's excerpt as plain text: its manual excerpt, else the first $words
	 * words of its content (blocks, footnotes and shortcodes removed) and "…".
	 * '' while the post's password is required: its content is what the
	 * password protects. Varies with the visitor's password cookie — for
	 * shared or cached output use public_excerpt().
	 */
	public static function excerpt( int $post_id, int $words = 55 ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || post_password_required( $post ) ) {
			return '';
		}
		if ( has_excerpt( $post ) ) {
			return self::plain( $post->post_excerpt );
		}
		// Trim before decoding: wp_trim_words() strips tags, and a decoded
		// "&lt;b&gt;" in the text would otherwise be stripped as a tag.
		return self::plain( wp_trim_words( strip_shortcodes( excerpt_remove_footnotes( excerpt_remove_blocks( $post->post_content ) ) ), $words, '…' ) );
	}

	/**
	 * A stored wysiwyg value formatted for display, as acf_the_content did:
	 * [embed] shortcodes and bare URLs on their own line become embeds, then
	 * typography, paragraphs and shortcodes. The result is printed as is (ACF
	 * did not kses it either); sanitize the stored value before passing it in.
	 */
	public static function rich( string $html ): string {
		global $wp_embed;
		if ( $wp_embed instanceof \WP_Embed ) {
			$html = $wp_embed->autoembed( $wp_embed->run_shortcode( $html ) );
		}
		return do_shortcode( shortcode_unautop( wpautop( convert_chars( convert_smilies( wptexturize( $html ) ) ) ) ) );
	}
}

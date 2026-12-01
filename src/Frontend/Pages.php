<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The plugin's public pages — event, series, venue, organizer, the event
 * archive, the category/tag archives and the optional events archive page —
 * and how each is wrapped for the active theme.
 *
 * Every page body is ONE content partial, templates/content/{route}.php,
 * rendered through TemplateLoader (so a theme may still override it as
 * {theme}/skm-events/content/{route}.php). The routers (SingleTemplate,
 * Archive) decide WHETHER the plugin renders a request; this class decides HOW
 * it is wrapped, without any theme code:
 *
 *  - Classic theme: templates/page-classic.php — get_header(), the partial,
 *    get_footer().
 *  - Block theme: never get_header()/get_footer(). A block theme has no
 *    header.php, so WordPress would fall back to its deprecated theme-compat
 *    header and lose the site's real header and navigation. Instead the
 *    request renders through core's block template canvas with a template
 *    built from the theme's OWN header/footer template parts around a <main>
 *    holding the skm-events/content block, whose server render callback
 *    prints the partial. This uses only what WordPress 6.5 already has
 *    ($_wp_current_template_content + template-canvas.php); nothing from the
 *    newer block-template registration API is needed.
 *
 * A block theme can also place <!-- wp:skm-events/content /--> in its own
 * deliberate SKM template (e.g. templates/single-skm_event.html) to reuse the
 * plugin's page body inside its own layout.
 */
final class Pages {

	public const BLOCK = 'skm-events/content';

	public const TAXONOMIES = [ 'skm_event_category', 'skm_event_tag' ];

	/** Singular post type => content route (templates/content/{route}.php). */
	private const SINGLE = [
		'skm_event'           => 'single-event',
		'skm_event_series'    => 'single-series',
		'skm_event_venue'     => 'single-venue',
		'skm_event_organizer' => 'single-organizer',
	];

	public function hooks(): void {
		add_action( 'init', [ $this, 'register_block' ] );
	}

	/**
	 * The dynamic block that prints the current page's content. Server-only:
	 * it has no editor script, so it never appears in the inserter.
	 */
	public function register_block(): void {
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			return;
		}
		register_block_type( self::BLOCK, [
			'title'           => __( 'SKM Events page content', 'skm-events' ),
			'category'        => 'theme',
			'render_callback' => [ self::class, 'content' ],
			'supports'        => [ 'html' => false, 'inserter' => false ],
		] );
	}

	/**
	 * The content route of the main query: single-event, single-series,
	 * single-venue, single-organizer, archive, taxonomy or archive-page; '' when
	 * the request is not an SKM page.
	 *
	 * Never for an oEmbed (/embed/) request — core's embed card is the right
	 * output inside another site's iframe, not the whole themed page — nor for
	 * a search, which the theme's search results template answers (the
	 * calendar's own search is its skm_s parameter, not s).
	 */
	public static function current(): string {
		if ( is_embed() || is_search() ) {
			return '';
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( ! $post instanceof \WP_Post ) {
				return '';
			}
			if ( isset( self::SINGLE[ $post->post_type ] ) ) {
				return self::SINGLE[ $post->post_type ];
			}
			$page = Links::archive_page_id();
			return ( $page > 0 && $post->ID === $page ) ? 'archive-page' : '';
		}
		if ( is_post_type_archive( 'skm_event' ) ) {
			return 'archive';
		}
		if ( is_tax( self::TAXONOMIES ) ) {
			return 'taxonomy';
		}
		return '';
	}

	/**
	 * Render the current page's content partial. Used by the classic wrapper
	 * and as the block's render callback (which passes block arguments this
	 * ignores). Returns '' outside an SKM page.
	 *
	 * Not re-entrant: the page bodies call the_content(), so the block placed
	 * in an event's or the archive page's own content would render the page
	 * inside itself until PHP ran out of memory. A nested call prints nothing.
	 */
	public static function content(): string {
		static $rendering = false;
		$route = self::current();
		if ( $route === '' || $rendering ) {
			return '';
		}
		$rendering = true;
		try {
			return self::render_route( $route );
		} finally {
			$rendering = false;
		}
	}

	private static function render_route( string $route ): string {
		if ( $route === 'archive' ) {
			return TemplateLoader::render( 'content/archive.php', [ 'page_id' => 0 ] );
		}
		if ( $route === 'taxonomy' ) {
			$term = get_queried_object();
			return $term instanceof \WP_Term ? TemplateLoader::render( 'content/taxonomy.php', [ 'term' => $term ] ) : '';
		}

		// Singular: render inside the main loop, so the_content(), the_title()
		// and every filter on them see this post. On the block canvas core is
		// already in the loop; the classic wrapper is not, so enter it here.
		$render = static function () use ( $route ): string {
			$id = (int) get_the_ID();
			return $route === 'archive-page'
				? TemplateLoader::render( 'content/archive.php', [ 'page_id' => $id ] )
				: TemplateLoader::render( 'content/' . $route . '.php', [ 'post_id' => $id ] );
		};
		if ( in_the_loop() ) {
			return $render();
		}
		$html = '';
		rewind_posts();
		while ( have_posts() ) {
			the_post();
			$html .= $render();
		}
		return $html;
	}

	/**
	 * The theme's deliberate template for this request, or null. $names are
	 * SKM-specific template names without extension (single-skm_event,
	 * taxonomy-skm_event_category, …) — never a generic single/archive/taxonomy/
	 * index, which know nothing about events. Matches a PHP template in the
	 * theme, or, in a block theme, the block template WordPress already
	 * resolved for this request (then $template is core's canvas: keep it).
	 *
	 * @param string[] $names
	 */
	public static function theme_override( string $template, array $names ): ?string {
		if ( $names === [] ) {
			return null;
		}
		$php = locate_template( array_map( static fn( string $n ): string => $n . '.php', $names ) );
		if ( $php !== '' ) {
			return $php;
		}
		global $_wp_current_template_id;
		if ( is_string( $_wp_current_template_id ) && str_contains( $_wp_current_template_id, '//' ) ) {
			$slug = substr( $_wp_current_template_id, strpos( $_wp_current_template_id, '//' ) + 2 );
			if ( in_array( $slug, $names, true ) ) {
				return $template;
			}
		}
		return null;
	}

	/** The template_include result for a page the plugin renders. */
	public static function wrap( string $template ): string {
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			return self::block_canvas();
		}
		$classic = SKM_EVENTS_DIR . 'templates/page-classic.php';
		return is_file( $classic ) ? $classic : $template;
	}

	/**
	 * Print the classic theme's header and return the tags to wrap the page in.
	 *
	 * Some themes (Twenty Twenty-One among them) open <main> in header.php and
	 * close it in footer.php; a second <main> inside it would be invalid and
	 * duplicate the landmark, so the page is a <div> there. Themes that open
	 * <main> in their own page templates — most of them — get one from us.
	 *
	 * @return array{0:string,1:string} opening and closing wrapper tags
	 */
	public static function classic_header(): array {
		ob_start();
		get_header();
		$header = (string) ob_get_clean();
		echo $header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the theme's own header markup, unchanged

		if ( preg_match_all( '/<main\b/i', $header ) > preg_match_all( '#</main\s*>#i', $header ) ) {
			return [ '<div class="skm-events-page">', '</div>' ];
		}
		$id = preg_match( '/\sid\s*=\s*["\']main["\']/i', $header ) ? '' : ' id="main"';
		return [ '<main class="skm-events-page"' . $id . '>', '</main>' ];
	}

	/**
	 * Point core's block template canvas at a template made of the theme's
	 * header/footer template parts around the content block, and return the
	 * canvas. The current template ID is left alone: core then still runs the
	 * main loop for singular pages, and "Edit site" opens the theme's template.
	 */
	private static function block_canvas(): string {
		global $_wp_current_template_content;
		[ $head, $foot ] = self::template_parts( is_string( $_wp_current_template_content ) ? $_wp_current_template_content : '' );

		$_wp_current_template_content = $head
			. '<!-- wp:group {"tagName":"main","className":"skm-events-page","layout":{"type":"default"}} -->'
			. '<main class="wp-block-group skm-events-page"><!-- wp:' . self::BLOCK . ' /--></main>'
			. '<!-- /wp:group -->'
			. $foot;

		return ABSPATH . WPINC . '/template-canvas.php';
	}

	/**
	 * The header and footer template parts the theme itself uses for this
	 * request: the top-level template-part blocks before and after the body of
	 * the template WordPress resolved (single.html, archive.html, index.html…),
	 * so a theme with several header variants keeps the one it chose. Falls
	 * back to the theme's header/footer area parts when the template nests
	 * its parts inside a wrapper.
	 *
	 * @return array{0:string,1:string} serialized header blocks, footer blocks
	 */
	private static function template_parts( string $template ): array {
		$head = '';
		$foot = '';
		$body = false;
		foreach ( parse_blocks( $template ) as $block ) {
			if ( $block['blockName'] === null ) {
				continue; // whitespace between blocks
			}
			if ( $block['blockName'] !== 'core/template-part' ) {
				$body = true;
				continue;
			}
			// Before 6.6 the part renders only with an explicit theme attribute.
			$block['attrs']['theme'] = $block['attrs']['theme'] ?? get_stylesheet();
			if ( $body ) {
				$foot .= serialize_block( $block );
			} else {
				$head .= serialize_block( $block );
			}
		}
		return [
			$head !== '' ? $head : self::area_part( 'header' ),
			$foot !== '' ? $foot : self::area_part( 'footer' ),
		];
	}

	/** The theme's template part for an area (preferring the one named after it), or ''. */
	private static function area_part( string $area ): string {
		$slugs = wp_list_pluck( get_block_templates( [ 'area' => $area ], 'wp_template_part' ), 'slug' );
		if ( $slugs === [] ) {
			return '';
		}
		$slug = in_array( $area, $slugs, true ) ? $area : (string) reset( $slugs );
		return get_comment_delimited_block_content( 'core/template-part', [ 'slug' => $slug, 'theme' => get_stylesheet() ], '' );
	}
}

<?php
/**
 * @var \SkmEvents\Frontend\ViewState $state
 *
 * Shared toolbar. Emits two sibling blocks:
 *   .skm-events__bar-top   search + view switcher + date nav (full width)
 *   .skm-events__sidebar   facet filters + whatever the theme hangs below them
 * The archive lays these out as a sidebar + content grid; embedded shortcodes
 * stack them. Splitting here rather than in the archive template keeps the
 * shortcode path working without duplicating markup.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\ViewState;

$labels = [
	'list'  => __( 'List', 'skm-events' ),
	'month' => __( 'Month', 'skm-events' ),
	'week'  => __( 'Week', 'skm-events' ),
	'day'   => __( 'Day', 'skm-events' ),
];
$has_date_nav = in_array( $state->view(), [ 'month', 'week', 'day' ], true );

/**
 * Facet filters: Host (organizer), Topics (tag), Event Type (category).
 *
 * Collapsed <details> rather than open lists: this site has ~350 organizers and
 * ~200 tags, so an expanded sidebar would be many screens long. <details> is
 * collapsible and keyboard-accessible with no JavaScript, and the whole thing
 * is a plain GET form, so filtering works with JS disabled.
 */
$atts         = $state->atts();
$selected_for = static function ( string $att ) use ( $atts, $state ): array {
	$raw = $state->isFixed( $att ) ? '' : (string) ( $atts[ $att ] ?? '' );
	return $raw === '' ? [] : array_map( 'trim', explode( ',', $raw ) );
};

// A facet the page fixes (a category archive's own category) is not offered:
// the page's term is not the visitor's to change.
$facet_terms = static function ( string $taxonomy, string $att ) use ( $state ): array {
	if ( $state->isFixed( $att ) ) {
		return [];
	}
	$terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => true, 'orderby' => 'name' ] );
	return is_wp_error( $terms ) ? [] : $terms;
};

$categories = $facet_terms( 'skm_event_category', 'category' );
$tags       = $facet_terms( 'skm_event_tag', 'tag' );

/**
 * Hosts that actually have a published event.
 *
 * `get_terms( hide_empty )` does this for the taxonomies, but organizers are a
 * post type with no equivalent, so an organizer created before its first event
 * — or one whose only event was unpublished — would sit in the list as a dead
 * option that returns "no events found".
 *
 * Read straight from the `_skm_organizer_id` index (the same rows the facet
 * query filters on) rather than asking per organizer, so this stays one query.
 */
global $wpdb;
$organizers = $state->isFixed( 'organizer' ) ? [] : $wpdb->get_results(
	"SELECT o.ID, o.post_title
	 FROM {$wpdb->posts} o
	 JOIN {$wpdb->postmeta} m ON m.meta_key = '_skm_organizer_id' AND m.meta_value = o.ID
	 JOIN {$wpdb->posts} e ON e.ID = m.post_id
	   AND e.post_type = 'skm_event' AND e.post_status = 'publish'
	 WHERE o.post_type = 'skm_event_organizer' AND o.post_status = 'publish'
	 GROUP BY o.ID, o.post_title
	 ORDER BY o.post_title ASC
	 LIMIT 500"
);

$selected_cats = $selected_for( 'category' );
$selected_tags = $selected_for( 'tag' );
$selected_orgs = $selected_for( 'organizer' );
$has_filters   = $selected_cats || $selected_tags || $selected_orgs;
$show_facets   = $categories || $tags || $organizers;

/**
 * One facet block. Opens automatically when it has an active selection, so a
 * filtered page never hides the reason its results are narrowed.
 *
 * @param array<int,array{value:string,label:string}> $options
 */
$facet = static function ( string $id, string $name, string $label, array $options, array $selected ): void {
	if ( ! $options ) {
		return;
	}
	$count = count( $selected );
	?>
	<details class="skm-events__facet"<?php echo $count ? ' open' : ''; ?>>
		<summary class="skm-events__facet-summary">
			<span class="skm-events__facet-label"><?php echo esc_html( $label ); ?></span>
			<?php if ( $count ) : ?>
				<span class="skm-events__facet-count"><?php echo esc_html( (string) $count ); ?></span>
			<?php endif; ?>
		</summary>
		<ul class="skm-events__facet-options">
			<?php foreach ( $options as $i => $opt ) : ?>
				<li>
					<label class="skm-events__facet-option">
						<input type="checkbox" name="<?php echo esc_attr( $name ); ?>"
							value="<?php echo esc_attr( $opt['value'] ); ?>"
							<?php checked( in_array( $opt['value'], $selected, true ) ); ?>>
						<span><?php echo esc_html( $opt['label'] ); ?></span>
					</label>
				</li>
			<?php endforeach; ?>
		</ul>
	</details>
	<?php
};

$org_options = array_map(
	static fn( $o ): array => [ 'value' => (string) $o->ID, 'label' => $o->post_title ],
	$organizers
);
$term_options = static fn( array $terms ): array => array_map(
	static fn( $t ): array => [ 'value' => $t->slug, 'label' => $t->name ],
	$terms
);

/**
 * Both forms are plain GET forms, so they work with JavaScript off. A GET
 * submit REPLACES the query string, so each form carries, as hidden fields,
 * everything it does not edit: the page's own query args (another calendar's
 * state, a page_id on plain permalinks) and this calendar's view, date,
 * search and facets. Each resets only the page, since its results change.
 * Fixed constraints (a term archive's own term) are not URL state: they are
 * re-applied on the server and never offered as a facet here.
 */
$hidden = static function ( array $overrides ) use ( $state ): void {
	foreach ( $state->hiddenFields( $overrides ) as [ $name, $value ] ) {
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
	}
};
// The first calendar keeps 1.8.0's id (themes style #skm-events-s); later
// calendars on the page get their own.
$search_id = $state->prefix() === 'skm' ? 'skm-events-s' : 'skm-events-s-' . $state->prefix();
?>
<div class="skm-events__bar-top">
	<form class="skm-events__search" method="get" role="search" action="<?php echo esc_url( $state->formAction() ); ?>">
		<?php $hidden( [ $state->param( 's' ) => null, $state->param( 'page' ) => null ] ); ?>
		<label class="screen-reader-text" for="<?php echo esc_attr( $search_id ); ?>"><?php esc_html_e( 'Search for events', 'skm-events' ); ?></label>
		<input type="search" id="<?php echo esc_attr( $search_id ); ?>" name="<?php echo esc_attr( $state->param( 's' ) ); ?>" value="<?php echo esc_attr( $state->search() ); ?>" placeholder="<?php esc_attr_e( 'Search for events', 'skm-events' ); ?>" class="skm-events__search-input">
		<button type="submit" class="skm-events__search-btn"><?php esc_html_e( 'Find Events', 'skm-events' ); ?></button>
	</form>

	<nav class="skm-events__switcher" aria-label="<?php esc_attr_e( 'Event views', 'skm-events' ); ?>">
		<?php foreach ( ViewState::SWITCHER as $v ) : ?>
			<a class="skm-events__switcher-link<?php echo $state->is( $v ) ? ' is-active' : ''; ?>"
				href="<?php echo esc_url( $state->switchUrl( $v ) ); ?>"
				data-skm-view="<?php echo esc_attr( $v ); ?>"
				<?php echo $state->is( $v ) ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $labels[ $v ] ?? $v ); ?></a>
		<?php endforeach; ?>
	</nav>

	<?php if ( $has_date_nav ) : ?>
		<div class="skm-events__datenav">
			<a class="skm-events__datenav-prev" rel="prev" data-skm-nav="<?php echo esc_attr( $state->view() ); ?>"
				href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->steppedCursor( -1 ) ] ) ); ?>"
				aria-label="<?php esc_attr_e( 'Previous', 'skm-events' ); ?>">‹</a>
			<a class="skm-events__datenav-today" data-skm-nav="today"
				href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->todayCursor() ] ) ); ?>"><?php esc_html_e( 'Today', 'skm-events' ); ?></a>
			<a class="skm-events__datenav-next" rel="next" data-skm-nav="<?php echo esc_attr( $state->view() ); ?>"
				href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->steppedCursor( 1 ) ] ) ); ?>"
				aria-label="<?php esc_attr_e( 'Next', 'skm-events' ); ?>">›</a>
			<h2 class="skm-events__range"><?php echo esc_html( $state->rangeLabel() ); ?></h2>
		</div>
	<?php endif; ?>
	<?php
	/**
	 * The list view's "Upcoming" heading is NOT rendered here.
	 *
	 * Month/week/day keep their label inside the date nav above, because it is
	 * the subject of the prev/next arrows either side of it. List has no nav,
	 * so its label is simply a heading for the results — it belongs above the
	 * listings in the content column, not inside the search and filter bar.
	 * The list view renders it itself.
	 */
	?>
</div>

<aside class="skm-events__sidebar">
	<?php if ( $show_facets ) : ?>
		<?php // autocomplete off: the URL is the state; a browser restoring old checkbox states on Reload/Back would show filters that are not applied. ?>
		<form class="skm-events__filters" method="get" autocomplete="off" action="<?php echo esc_url( $state->formAction() ); ?>">
			<?php
			// Keep view, date, search and other calendars' state; the checkboxes
			// below supply the facets, and a new filter starts at page 1.
			$hidden( [ $state->param( 'cat' ) => null, $state->param( 'tag' ) => null, $state->param( 'org' ) => null, $state->param( 'page' ) => null ] );
			?>

			<h2 class="skm-events__filters-title"><?php esc_html_e( 'Filters', 'skm-events' ); ?></h2>

			<?php
			$facet( 'org', $state->param( 'org' ) . '[]', __( 'Host', 'skm-events' ), $org_options, $selected_orgs );
			$facet( 'tag', $state->param( 'tag' ) . '[]', __( 'Topics', 'skm-events' ), $term_options( $tags ), $selected_tags );
			$facet( 'cat', $state->param( 'cat' ) . '[]', __( 'Event Type', 'skm-events' ), $term_options( $categories ), $selected_cats );
			?>

			<p class="skm-events__filter-actions">
				<button type="submit" class="skm-events__filter-btn"><?php esc_html_e( 'Apply filters', 'skm-events' ); ?></button>
				<?php if ( $has_filters ) : ?>
					<a class="skm-events__filter-clear" data-skm-nav="clear"
						href="<?php echo esc_url( $state->url( [ $state->param( 'cat' ) => null, $state->param( 'tag' ) => null, $state->param( 'org' ) => null, $state->param( 'page' ) => null ] ) ); ?>">
						<?php esc_html_e( 'Clear', 'skm-events' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</form>
	<?php endif; ?>

	<?php
	/**
	 * Render extra content beneath the filters.
	 *
	 * Fired outside the `$show_facets` check on purpose, so a site with no
	 * facets still gets it, for example a membership call to action — the
	 * same slot The Events Calendar's Filter Bar offered.
	 */
	do_action( 'skm_events_after_toolbar_filters', $state );
	?>
</aside>

<?php
/**
 * Event category / tag archive body: the term's name and description, then
 * the calendar pre-filtered to the term, so a category or tag page browses
 * like the main archive (search, view switcher, expanded recurring
 * occurrences, pagination). Override as {theme}/skm-events/content/taxonomy.php.
 *
 * @var \WP_Term $term The queried term.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\Calendar;

// The page's own term is a FIXED constraint: a facet in the URL cannot turn
// this category's archive into another category's list. Links build on the
// current URL (Calendar strips only its own params), so another calendar's
// params on the page survive without JavaScript.
$filter_key = $term->taxonomy === 'skm_event_category' ? 'category' : 'tag';

$description = term_description( $term );
?>
<div class="skm-events-archive skm-events-taxonomy">
	<header class="skm-events-archive__header">
		<h1 class="skm-events-archive__title"><?php echo esc_html( $term->name ); ?></h1>
		<?php if ( $description !== '' ) : ?>
			<div class="skm-events-archive__desc"><?php echo wp_kses_post( $description ); ?></div>
		<?php endif; ?>
	</header>
	<?php echo Calendar::render( [], [ 'fixed' => [ $filter_key => $term->slug ] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in its templates ?>
</div>

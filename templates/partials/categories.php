<?php
/**
 * @var int $post_id
 * Category pills, each in its own category colour: the plugin's term meta
 * `category_color`, edited under Events → Event Categories (imported colours
 * are kept). Uncoloured categories fall back to a neutral pill.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

$terms = get_the_terms( $post_id, 'skm_event_category' );
if ( ! is_array( $terms ) || $terms === [] ) {
	return;
}
?>
<ul class="skm-events__cats" aria-label="<?php esc_attr_e( 'Categories', 'skm-events' ); ?>">
	<?php foreach ( $terms as $term ) : ?>
		<?php $vars = Helpers::color_vars( (string) get_term_meta( $term->term_id, 'category_color', true ) ); ?>
		<li><a class="skm-events__cat" href="<?php echo esc_url( (string) get_term_link( $term ) ); ?>"<?php echo $vars === '' ? '' : ' style="' . esc_attr( $vars ) . '"'; ?>><?php echo esc_html( $term->name ); ?></a></li>
	<?php endforeach; ?>
</ul>

<?php
/**
 * @var \SkmEvents\Events\Occurrence $occurrence
 * A single event card used by list and photo views.
 *
 * The excerpt is the plugin's own plain text (Text::excerpt()), never the
 * theme's: a theme's excerpt_more link printed here as literal markup. A
 * password-protected event shows no excerpt and no registration link, as its
 * page does until the password is entered; its venue, like every related post,
 * is shown only when published (Links::related()).
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\TemplateLoader;
use SkmEvents\Frontend\Text;

$post_id  = $occurrence->post_id;
$featured = (bool) Helpers::get_field( 'featured', $post_id, 0 );
$thumb    = get_the_post_thumbnail_url( $post_id, 'medium_large' );
$venues   = Links::related( Helpers::get_field( 'venues', $post_id, [] ), 'skm_event_venue' );
$cta_url  = post_password_required( $post_id ) ? '' : (string) Helpers::get_field( 'registration_url', $post_id, '' );
$excerpt  = Text::excerpt( $post_id );
$cta_lbl  = (string) Helpers::get_field( 'cta_label', $post_id, '' );
if ( $cta_lbl === '' ) {
	$cta_lbl = (string) Helpers::get_option( 'default_cta_label', __( 'Learn more', 'skm-events' ) );
}
?>
<article class="skm-events__card<?php echo $featured ? ' skm-events__card--featured' : ''; ?><?php echo $thumb ? '' : ' skm-events__card--no-media'; ?>">
	<?php if ( $thumb ) : ?>
		<a class="skm-events__card-media" href="<?php echo esc_url( $occurrence->permalink ); ?>" tabindex="-1" aria-hidden="true">
			<img src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy">
		</a>
	<?php endif; ?>
	<div class="skm-events__card-body">
		<?php echo TemplateLoader::render( 'partials/event-meta.php', [ 'occurrence' => $occurrence ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<h3 class="skm-events__card-title">
			<a href="<?php echo esc_url( $occurrence->permalink ); ?>"><?php echo esc_html( $occurrence->title ); ?></a>
		</h3>
		<?php if ( ! empty( $venues ) ) : ?>
			<?php echo TemplateLoader::render( 'partials/venue.php', [ 'post_id' => $venues[0] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php endif; ?>
		<?php echo TemplateLoader::render( 'partials/categories.php', [ 'post_id' => $post_id ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php if ( $excerpt !== '' ) : ?>
			<p class="skm-events__card-excerpt"><?php echo esc_html( $excerpt ); ?></p>
		<?php endif; ?>
		<?php if ( $cta_url !== '' ) : ?>
			<a class="skm-events__card-cta" href="<?php echo esc_url( $cta_url ); ?>"><?php echo esc_html( $cta_lbl ); ?></a>
		<?php endif; ?>
	</div>
</article>

<?php
/**
 * Event archive body: the post-type archive, or the events archive page
 * chosen in the settings. Override as {theme}/skm-events/content/archive.php.
 *
 * On the archive page the page's own title and content come first, then the
 * full calendar — unless the content already embeds [skm_events] /
 * [client_events], which then is the calendar (never two on one page).
 *
 * @var int $page_id The events archive page, or 0 on the post-type archive.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\Calendar;

$page_id  = (int) ( $page_id ?? 0 );
$content  = $page_id > 0 ? (string) get_post_field( 'post_content', $page_id ) : '';
$embedded = $content !== '' && ( has_shortcode( $content, 'skm_events' ) || has_shortcode( $content, 'client_events' ) );
?>
<div class="skm-events-archive">
	<header class="skm-events-archive__header">
		<h1 class="skm-events-archive__title"><?php echo $page_id > 0 ? esc_html( get_the_title( $page_id ) ) : esc_html( post_type_archive_title( '', false ) ); ?></h1>
		<?php if ( ! $embedded && trim( $content ) !== '' ) : ?>
			<div class="skm-events-archive__desc"><?php the_content(); ?></div>
		<?php endif; ?>
	</header>
	<?php if ( $embedded ) : ?>
		<?php // Full width, not the narrow introduction column: it holds the calendar. ?>
		<div class="skm-events-archive__content"><?php the_content(); ?></div>
	<?php else : ?>
		<?php echo Calendar::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in its templates ?>
	<?php endif; ?>
</div>

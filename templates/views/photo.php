<?php
/**
 * @var array  $result
 * @var array  $atts
 * @var string $cursor
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\Calendar;
use SkmEvents\Frontend\TemplateLoader;
use SkmEvents\Frontend\ViewState;
use SkmEvents\Support\Helpers;

wp_enqueue_style( 'skm-events' );
wp_enqueue_script( 'skm-events' );

// Rendered without a state (an older caller or theme code): rebuild one.
if ( ! isset( $state ) || ! $state instanceof ViewState ) {
	$state = ViewState::fromRequest( [ 'view' => 'photo' ] + (array) ( $atts ?? [] ), [], remove_query_arg( ViewState::paramNames() ), null, null, Helpers::tz() );
}

$occurrences = $result['occurrences'];
?>
<div class="skm-events skm-events--photo">
	<?php if ( empty( $occurrences ) ) : ?>
		<p class="skm-events__empty"><?php esc_html_e( 'No upcoming events.', 'skm-events' ); ?></p>
	<?php else : ?>
		<div class="skm-events__photo-grid">
			<?php foreach ( $occurrences as $occurrence ) : ?>
				<?php echo TemplateLoader::render( 'partials/event-card.php', [ 'occurrence' => $occurrence ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endforeach; ?>
		</div>
		<?php echo Calendar::pagination( $state, (int) $result['page'], (int) $result['pages'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Calendar::pagination ?>
	<?php endif; ?>
</div>

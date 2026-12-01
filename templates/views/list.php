<?php
/**
 * @var array  $result  Repository result: occurrences,total,page,per_page,pages
 * @var array  $atts    Shortcode atts
 * @var string $cursor  Unused in list view
 *
 * Month headings follow the calendar timezone (where the calendar places each
 * occurrence); each card shows the event's own date and time.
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
	$state = ViewState::fromRequest( [ 'view' => 'list' ] + (array) ( $atts ?? [] ), [], remove_query_arg( ViewState::paramNames() ), null, null, Helpers::tz() );
}

$occurrences = $result['occurrences'];
$featured    = $result['featured'] ?? [];
$current_ym  = '';
?>
<div class="skm-events skm-events--list">
	<?php if ( $featured !== [] ) : ?>
		<?php
		// Named after this calendar's prefix, not wp_unique_id(): the enhancement
		// script swaps one calendar in from a freshly rendered page, whose
		// numbering need not match the other calendars left on this one.
		$featured_id = 'skm-featured-' . $state->prefix();
		?>
		<section class="skm-events__featured" aria-labelledby="<?php echo esc_attr( $featured_id ); ?>">
			<h2 id="<?php echo esc_attr( $featured_id ); ?>" class="skm-events__range skm-events__range--list"><?php esc_html_e( 'Featured', 'skm-events' ); ?></h2>
			<div class="skm-events__list">
				<?php foreach ( $featured as $occurrence ) : ?>
					<?php echo TemplateLoader::render( 'partials/event-card.php', [ 'occurrence' => $occurrence ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php endforeach; ?>
			</div>
		</section>
	<?php endif; ?>

	<?php
	/**
	 * Heading for the results.
	 *
	 * Rendered here rather than in the shared toolbar: it is a label for the
	 * listings below it, not part of the search and filter controls, and inside
	 * the toolbar box it read as a stray caption. Month/week/day keep their
	 * label in the toolbar because it sits between the prev/next arrows.
	 */
	?>
	<h2 class="skm-events__range skm-events__range--list"><?php esc_html_e( 'Upcoming', 'skm-events' ); ?></h2>

	<?php if ( empty( $occurrences ) ) : ?>
		<p class="skm-events__empty"><?php esc_html_e( 'No upcoming events.', 'skm-events' ); ?></p>
	<?php else : ?>
		<div class="skm-events__list">
			<?php foreach ( $occurrences as $occurrence ) : ?>
				<?php
				// Emit a month header whenever the occurrence's month changes.
				$at = $state->place( $occurrence )[0];
				$ym = $at->format( 'Y-m' );
				if ( $ym !== $current_ym ) :
					$current_ym = $ym;
					?>
					<h2 class="skm-events__monthgroup"><?php echo esc_html( $at->format( 'F Y' ) ); ?></h2>
				<?php endif; ?>
				<?php echo TemplateLoader::render( 'partials/event-card.php', [ 'occurrence' => $occurrence ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endforeach; ?>
		</div>
		<?php echo Calendar::pagination( $state, (int) $result['page'], (int) $result['pages'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Calendar::pagination ?>
	<?php endif; ?>
</div>

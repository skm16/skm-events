<?php
/**
 * @var array  $result
 * @var array  $atts
 * @var string $cursor
 *
 * Dates are the calendar's (where month/week/day place the event); when the
 * event's own timezone shows a different wall clock, its local time and zone
 * follow the title, as in the day view.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\ViewState;
use SkmEvents\Support\Helpers;

wp_enqueue_style( 'skm-events' );

// Rendered without a state (an older caller or theme code): rebuild one.
if ( ! isset( $state ) || ! $state instanceof ViewState ) {
	$state = ViewState::fromRequest( [ 'view' => 'summary' ] + (array) ( $atts ?? [] ), [], '', null, null, Helpers::tz() );
}

$occurrences = $result['occurrences'];
?>
<div class="skm-events skm-events--summary">
	<?php if ( empty( $occurrences ) ) : ?>
		<p class="skm-events__empty"><?php esc_html_e( 'No upcoming events.', 'skm-events' ); ?></p>
	<?php else : ?>
		<ul class="skm-events__summary-list">
			<?php foreach ( $occurrences as $occ ) : ?>
				<?php
				[ $start, $end ] = $state->place( $occ );
				$zone            = $occ->all_day ? '' : ViewState::zoneNote( $occ->start, $state->tz() );
				?>
				<li class="skm-events__summary-item"<?php echo Helpers::category_style( $occ->post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper ?>>
					<a class="skm-events__summary-link" href="<?php echo esc_url( $occ->permalink ); ?>">
						<time class="skm-events__summary-date" datetime="<?php echo esc_attr( $occ->start->format( 'c' ) ); ?>">
							<?php
							// Compact range for multi-day events — "Sep 15–21"
							// fits this narrow column where a full date pair
							// would not, and drops the repeated month when both
							// ends fall in the same one.
							$ends_later = $end->setTime( 0, 0 ) > $start->setTime( 0, 0 );

							if ( $ends_later ) {
								$same_month = $start->format( 'Y-m' ) === $end->format( 'Y-m' );
								echo esc_html(
									$start->format( 'M j' ) . '–' .
									$end->format( $same_month ? 'j' : 'M j' )
								);
							} else {
								echo esc_html( $start->format( 'M j' ) );
							}
							?>
						</time>
						<span class="skm-events__summary-title"><?php echo esc_html( $occ->title ); ?>
							<?php if ( $zone !== '' ) : ?>
								<small class="skm-events__summary-local">
									<?php
									echo esc_html( sprintf(
										/* translators: 1: start date and time in the event's own timezone, 2: that timezone's abbreviation. */
										__( 'Local time: %1$s %2$s', 'skm-events' ),
										$occ->start->format( 'M j, g:i a' ),
										$zone
									) );
									?>
								</small>
							<?php endif; ?>
						</span>
						<?php if ( $occ->status !== 'scheduled' ) : ?>
							<span class="skm-events__status skm-events__status--<?php echo esc_attr( $occ->status ); ?>"><?php echo esc_html( ucfirst( $occ->status ) ); ?></span>
						<?php endif; ?>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>

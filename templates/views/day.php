<?php
/**
 * @var array  $result  Repository result (paginate=false, single day)
 * @var array  $atts
 * @var string $cursor  YYYY-MM-DD of the day shown
 *
 * Times are the calendar's (the timezone the whole calendar is shown in). When
 * an event's own timezone shows a different wall clock, its local time and
 * zone abbreviation follow, e.g. "Local time: Nov 10, 9:00 am NZDT", so a
 * visitor in the event's city is not misled.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\ViewState;
use SkmEvents\Support\Helpers;

wp_enqueue_style( 'skm-events' );
wp_enqueue_script( 'skm-events' );

// Rendered without a state (an older caller or theme code): rebuild one.
if ( ! isset( $state ) || ! $state instanceof ViewState ) {
	$state = ViewState::fromRequest( [ 'view' => 'day' ] + (array) ( $atts ?? [] ), [ 'skm_day' => (string) $cursor ], remove_query_arg( ViewState::paramNames() ), null, null, Helpers::tz() );
}

// Bucket by start time in the calendar timezone; all-day first. Keys: 'allday' or an 'Hi' sort key.
$buckets = [];
$placed  = []; // occurrence key => [start, end] in the calendar timezone
foreach ( $result['occurrences'] as $occ ) {
	$placed[ $occ->key() ] = $state->place( $occ );
	if ( $occ->all_day ) {
		$buckets['allday'][] = $occ;
	} else {
		$buckets[ $placed[ $occ->key() ][0]->format( 'Hi' ) ][] = $occ;
	}
}
uksort( $buckets, static function ( $a, $b ) {
	if ( $a === 'allday' ) { return -1; }
	if ( $b === 'allday' ) { return 1; }
	return (int) $a <=> (int) $b;
} );
?>
<div class="skm-events skm-events--day">
	<?php if ( empty( $result['occurrences'] ) ) : ?>
		<p class="skm-events__empty"><?php esc_html_e( 'No events on this day.', 'skm-events' ); ?></p>
	<?php else : ?>
		<?php foreach ( $buckets as $key => $list ) : ?>
			<section class="skm-events__daygroup">
				<h3 class="skm-events__daygroup-time">
					<?php
					echo $key === 'allday'
						? esc_html__( 'All day', 'skm-events' )
						: esc_html( $placed[ $list[0]->key() ][0]->format( 'g:i a' ) );
					?>
				</h3>
				<ul class="skm-events__daygroup-list">
					<?php foreach ( $list as $occ ) : ?>
						<?php
						[ $start, $end ] = $placed[ $occ->key() ];
						$zone            = $occ->all_day ? '' : ViewState::zoneNote( $occ->start, $state->tz() );
						?>
						<li class="skm-events__daygroup-event skm-events__daygroup-event--<?php echo esc_attr( $occ->status ); ?>"<?php echo Helpers::category_style( $occ->post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper ?>>
							<a href="<?php echo esc_url( $occ->permalink ); ?>"><?php echo esc_html( $occ->title ); ?></a>
							<?php
							// This view is already scoped to one date by its own
							// heading, so the end DATE is only worth showing when
							// the event runs past it — otherwise it is noise.
							$ends_later = $end->setTime( 0, 0 ) > $start->setTime( 0, 0 );
							?>
							<?php if ( $ends_later ) : ?>
								<span class="skm-events__daygroup-range">
									<?php
									echo esc_html( $occ->all_day
										? sprintf(
											/* translators: %s: the date a multi-day event ends. */
											__( 'through %s', 'skm-events' ),
											$end->format( 'M j' )
										)
										: $start->format( 'g:i a' ) . ' – ' . $end->format( 'M j, g:i a' ) );
									?>
								</span>
							<?php elseif ( ! $occ->all_day && $end > $start ) : ?>
								<span class="skm-events__daygroup-range"><?php echo esc_html( $start->format( 'g:i a' ) . ' – ' . $end->format( 'g:i a' ) ); ?></span>
							<?php endif; ?>
							<?php if ( $zone !== '' ) : ?>
								<span class="skm-events__daygroup-range skm-events__daygroup-local">
									<?php
									echo esc_html( sprintf(
										/* translators: 1: start date and time in the event's own timezone, 2: that timezone's abbreviation. */
										__( 'Local time: %1$s %2$s', 'skm-events' ),
										$occ->start->format( 'M j, g:i a' ),
										$zone
									) );
									?>
								</span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endforeach; ?>
	<?php endif; ?>
</div>

<?php
/**
 * @var \SkmEvents\Events\Occurrence $occurrence
 * Renders the date/time + status line for an occurrence.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

$start  = $occurrence->start;
$end    = $occurrence->end;
$allday = $occurrence->all_day;
$status = $occurrence->status;

$date_fmt = 'D, M j, Y';
$time_fmt = 'g:i a';

/**
 * Does this occurrence span more than one calendar day?
 *
 * Compared on the DATE, not the timestamp. The previous check was `$end >
 * $start`, which is true for any event with a duration, so a run from Sep 2
 * 8:30 pm to Sep 3 5:00 am printed "Sep 2 · 8:30 pm–5:00 am" — it read as one
 * evening ending before it began. An all-day event spanning a week showed only
 * its first day, contradicting the calendar views, which drew it as a bar
 * across all seven.
 */
$multi_day = $end instanceof \DateTimeInterface
	&& $end->setTime( 0, 0 ) > $start->setTime( 0, 0 );

// Times print in the event's own timezone; name the zone when the calendar's
// clock differs at that moment (see Frontend\Calendar on the time convention).
$zone = $allday ? '' : \SkmEvents\Frontend\ViewState::zoneNote( $start, \SkmEvents\Support\Helpers::tz() );
?>
<div class="skm-events__meta">
	<time class="skm-events__date" datetime="<?php echo esc_attr( $start->format( 'c' ) ); ?>">
		<?php
		echo esc_html( $start->format( $date_fmt ) );

		if ( $multi_day ) {
			// Lead with the date range; it is the defining fact about the event.
			echo ' – ' . esc_html( $end->format( $date_fmt ) );
			if ( ! $allday ) {
				// Times only make sense attached to their own day here.
				echo ' · ' . esc_html( $start->format( $time_fmt ) )
					. ' – ' . esc_html( $end->format( $time_fmt ) );
			} else {
				echo ' · ' . esc_html__( 'All day', 'skm-events' );
			}
		} elseif ( ! $allday ) {
			echo ' · ' . esc_html( $start->format( $time_fmt ) );
			if ( $end > $start ) {
				echo '–' . esc_html( $end->format( $time_fmt ) );
			}
		} else {
			echo ' · ' . esc_html__( 'All day', 'skm-events' );
		}
		if ( $zone !== '' ) {
			echo ' ' . esc_html( $zone );
		}
		?>
	</time>
	<?php if ( $status !== 'scheduled' ) : ?>
		<span class="skm-events__status skm-events__status--<?php echo esc_attr( $status ); ?>">
			<?php echo esc_html( ucfirst( $status ) ); ?>
		</span>
	<?php endif; ?>
</div>

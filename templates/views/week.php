<?php
/**
 * Week grid.
 *
 * @var array  $result
 * @var array  $atts
 * @var string $cursor  YYYY-MM-DD of the Monday starting the week
 *
 * Mirrors the month view's two fixes, for the same reasons: multi-day events
 * render as bars spanning the days they cover (bucketing by start date alone
 * hid them on every day but the first), and a busy day caps its list with a
 * "+N more" link rather than stretching the row.
 *
 * A week is one grid: the bar lanes are the top rows, the day columns the last.
 *
 * Occurrences are placed in the calendar timezone ($state->place()). Column
 * offsets come from calendar dates, never from elapsed seconds: the week a
 * daylight-saving change falls in is 167 or 169 hours long, and dividing by
 * 86400 would put the last day's bar in the wrong column.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\ViewState;
use SkmEvents\Support\Helpers;

wp_enqueue_style( 'skm-events' );
wp_enqueue_script( 'skm-events' );

// Rendered without a state (an older caller or theme code): rebuild one.
if ( ! isset( $state ) || ! $state instanceof ViewState ) {
	$state = ViewState::fromRequest( [ 'view' => 'week' ] + (array) ( $atts ?? [] ), [ 'skm_week' => (string) $cursor ], remove_query_arg( ViewState::paramNames() ), null, null, Helpers::tz() );
}

/** Week columns are taller than month cells, so they can show a few more. */
$max_per_day = 5;

$tz     = $state->tz();
$monday = new \DateTimeImmutable( $state->cursor() . ' 00:00:00', $tz );
$sunday = $monday->modify( '+6 days' );

// Y-m-d of each column => its 0-based offset, built by calendar-date steps;
// $days keeps each column's date, so a heading is never re-parsed from text.
$columns = [];
$days    = [];
for ( $d = 0; $d < 7; $d++ ) {
	$days[ $d ]                                = $monday->modify( '+' . $d . ' days' );
	$columns[ $days[ $d ]->format( 'Y-m-d' ) ] = $d;
}

$by_day = [];
$spans  = [];
$placed = []; // occurrence key => [start, end] in the calendar timezone

foreach ( $result['occurrences'] as $occ ) {
	[ $p_start, $p_end ]   = $state->place( $occ );
	$placed[ $occ->key() ] = [ $p_start, $p_end ];
	$start_day             = $p_start->setTime( 0, 0 );
	$end_day               = $p_end->setTime( 0, 0 );

	if ( $start_day == $end_day ) {
		$by_day[ $p_start->format( 'Y-m-d' ) ][] = $occ;
		continue;
	}

	// Clamp to this week, then convert to 0-based column offsets.
	$from = $start_day < $monday ? $monday : $start_day;
	$to   = $end_day > $sunday ? $sunday : $end_day;
	if ( $to < $monday || $from > $sunday ) {
		continue;
	}

	$spans[] = [
		'occ'    => $occ,
		'from'   => $columns[ $from->format( 'Y-m-d' ) ],
		'to'     => $columns[ $to->format( 'Y-m-d' ) ],
		'cont_l' => $start_day < $monday,
		'cont_r' => $end_day > $sunday,
	];
}

// Longest first so they take the top lanes.
usort( $spans, static fn( array $a, array $b ): int => ( $b['to'] - $b['from'] ) <=> ( $a['to'] - $a['from'] ) );

$bars  = [];
$lanes = [];
foreach ( $spans as $span ) {
	$lane = 0;
	while ( true ) {
		$clash = false;
		foreach ( $lanes[ $lane ] ?? [] as [ $a, $b ] ) {
			if ( $span['from'] <= $b && $span['to'] >= $a ) { $clash = true; break; }
		}
		if ( ! $clash ) { break; }
		$lane++;
	}
	$lanes[ $lane ][] = [ $span['from'], $span['to'] ];

	$bars[] = [
		'occ'       => $span['occ'],
		'col_start' => $span['from'] + 1,
		'col_end'   => $span['to'] + 2, // exclusive
		'lane'      => $lane,
		'cont_l'    => $span['cont_l'],
		'cont_r'    => $span['cont_r'],
	];
}
$lane_rows = $bars ? max( array_column( $bars, 'lane' ) ) + 1 : 0;

$day_url = static fn( \DateTimeImmutable $date ): string => $state->dayUrl( $date->format( 'Y-m-d' ) );
?>
<div class="skm-events skm-events--week">
	<?php // The toolbar carries the same prev/next and label; show them here only without it. ?>
	<?php if ( empty( $toolbar ) ) : ?>
		<nav class="skm-events__weeknav" aria-label="<?php esc_attr_e( 'Week navigation', 'skm-events' ); ?>">
			<a href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->steppedCursor( -1 ) ] ) ); ?>" data-skm-nav="week" rel="prev"><?php esc_html_e( '&laquo; Prev week', 'skm-events' ); ?></a>
			<h2 class="skm-events__weeknav-title"><?php echo esc_html( $monday->format( 'M j' ) . ' – ' . $sunday->format( 'M j, Y' ) ); ?></h2>
			<a href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->steppedCursor( 1 ) ] ) ); ?>" data-skm-nav="week" rel="next"><?php esc_html_e( 'Next week &raquo;', 'skm-events' ); ?></a>
		</nav>
	<?php endif; ?>

	<div class="skm-events__weekgrid" style="--skm-lanes: <?php echo (int) $lane_rows; ?>">
		<?php foreach ( $columns as $key => $d ) : ?>
			<?php
			$day      = $days[ $d ];
			$list     = $by_day[ $key ] ?? [];
			$shown    = array_slice( $list, 0, $max_per_day );
			$overflow = count( $list ) - count( $shown );
			?>
			<div class="skm-events__weekday" style="grid-column:<?php echo (int) $d + 1; ?>">
				<h3 class="skm-events__weekday-head">
					<a data-skm-nav="day" href="<?php echo esc_url( $day_url( $day ) ); ?>"><?php echo esc_html( $day->format( 'D j' ) ); ?></a>
				</h3>
				<?php if ( ! $shown && ! $bars ) : ?>
					<p class="skm-events__weekday-empty" aria-hidden="true">—</p>
				<?php endif; ?>
				<?php if ( $shown ) : ?>
					<ul class="skm-events__weekday-list">
						<?php foreach ( $shown as $occ ) : ?>
							<?php $at = $placed[ $occ->key() ][0]; ?>
							<li class="skm-events__weekday-event skm-events__weekday-event--<?php echo esc_attr( $occ->status ); ?>"<?php echo Helpers::category_style( $occ->post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper ?>>
								<a href="<?php echo esc_url( $occ->permalink ); ?>" title="<?php echo esc_attr( wp_strip_all_tags( $occ->title ) ); ?>"
									data-skm-preview="<?php echo esc_attr( (string) $occ->post_id ); ?>"
									data-skm-when="<?php echo esc_attr( $occ->all_day
										? $at->format( 'F j, Y' ) . ' · ' . __( 'All day', 'skm-events' )
										: $at->format( 'F j, Y · g:i a' ) ); ?>">
									<?php if ( ! $occ->all_day ) : ?><span class="skm-events__weekday-time"><?php echo esc_html( $at->format( 'g:i a' ) ); ?></span> <?php endif; ?>
									<span class="skm-events__cell-name"><?php echo esc_html( $occ->title ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $overflow > 0 ) : ?>
					<a class="skm-events__cell-more" data-skm-nav="day" href="<?php echo esc_url( $day_url( $day ) ); ?>">
						<?php
						printf(
							/* translators: %d: number of additional events on this day. */
							esc_html( _n( '+ %d more', '+ %d more', $overflow, 'skm-events' ) ),
							(int) $overflow
						);
						?>
					</a>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>

		<?php foreach ( $bars as $bar ) : ?>
			<?php
			$occ                 = $bar['occ'];
			[ $b_start, $b_end ] = $placed[ $occ->key() ];
			?>
			<a class="skm-events__bar skm-events__bar--<?php echo esc_attr( $occ->status ); ?><?php echo $bar['cont_l'] ? ' is-cont-left' : ''; ?><?php echo $bar['cont_r'] ? ' is-cont-right' : ''; ?>"
				href="<?php echo esc_url( $occ->permalink ); ?>"
				title="<?php echo esc_attr( wp_strip_all_tags( $occ->title ) ); ?>"
				data-skm-preview="<?php echo esc_attr( (string) $occ->post_id ); ?>"
				data-skm-when="<?php echo esc_attr( $b_start->format( 'F j' ) . ' – ' . $b_end->format( 'F j, Y' ) ); ?>"
				style="grid-column: <?php echo (int) $bar['col_start']; ?> / <?php echo (int) $bar['col_end']; ?>; --skm-lane: <?php echo (int) $bar['lane']; ?>; <?php echo esc_attr( Helpers::color_vars( Helpers::category_color( $occ->post_id ) ) ); ?>">
				<?php if ( $bar['cont_l'] ) : ?><span class="skm-events__bar-cont" aria-hidden="true">&laquo;</span> <?php endif; ?>
				<span class="skm-events__bar-title"><?php echo esc_html( $occ->title ); ?></span>
				<?php if ( $bar['cont_r'] ) : ?> <span class="skm-events__bar-cont" aria-hidden="true">&raquo;</span><?php endif; ?>
			</a>
		<?php endforeach; ?>
	</div>
</div>

<?php
/**
 * Month grid.
 *
 * @var array  $result  Repository result (paginate=false, whole month)
 * @var array  $atts
 * @var string $cursor  YYYY-MM being displayed
 *
 * Two things this view has to get right that a naive calendar does not:
 *
 * 1. Multi-day events must appear on EVERY day they run, not just their start
 *    day. Bucketing by start date alone hides a three-day conference on days
 *    two and three. They render as bars spanning the week row.
 * 2. A busy day must not stretch its row. One September day holds twelve
 *    events; rendering them all made a 1,486px-tall cell and pushed the rest of
 *    the calendar off screen. Single-day entries are capped, with the overflow
 *    behind a "+N more" link to that day's Day view.
 *
 * Each week is a CSS grid of seven columns rather than a table row with
 * colspan, because spanning bars need to sit ABOVE the per-day lists, not
 * replace the cells they cross.
 *
 * Every occurrence is placed in the calendar timezone ($state->place()): a
 * timed event by its start instant, an all-day event on its own dates. Day
 * arithmetic is calendar-date arithmetic, so a daylight-saving change inside
 * the month never shifts a cell.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\ViewState;
use SkmEvents\Support\Helpers;

wp_enqueue_style( 'skm-events' );
wp_enqueue_script( 'skm-events' );

// Rendered without a state (an older caller or theme code): rebuild one.
if ( ! isset( $state ) || ! $state instanceof ViewState ) {
	$state = ViewState::fromRequest( [ 'view' => 'month' ] + (array) ( $atts ?? [] ), [ 'skm_month' => (string) $cursor ], remove_query_arg( ViewState::paramNames() ), null, null, Helpers::tz() );
}

/** How many single-day events to show in a cell before collapsing the rest. */
$max_per_day = 3;

$tz    = $state->tz();
$first = new \DateTimeImmutable( $state->cursor() . '-01 00:00:00', $tz );

$days_in_month = (int) $first->format( 't' );
$last          = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'm' ), $days_in_month );
// ISO: Monday=1..Sunday=7. Grid starts Monday.
$lead = (int) $first->format( 'N' ) - 1;

/**
 * Split occurrences into single-day (listed in their cell) and multi-day
 * (drawn as spanning bars). Day numbers are clamped to this month, so an event
 * running Sept 10 - Dec 10 becomes "day 10 to day 30" here.
 */
$by_day = [];
$spans  = [];
$placed = []; // occurrence key => [start, end] in the calendar timezone

foreach ( $result['occurrences'] as $occ ) {
	[ $p_start, $p_end ]       = $state->place( $occ );
	$placed[ $occ->key() ]     = [ $p_start, $p_end ];
	$start_day                 = $p_start->setTime( 0, 0 );
	$end_day                   = $p_end->setTime( 0, 0 );

	if ( $start_day == $end_day ) {
		if ( $start_day >= $first && $start_day <= $last ) {
			$by_day[ (int) $p_start->format( 'j' ) ][] = $occ;
		}
		continue;
	}

	// Clamp to the visible month.
	$from = $start_day < $first ? $first : $start_day;
	$to   = $end_day > $last ? $last : $end_day;
	if ( $to < $first || $from > $last ) {
		continue; // entirely outside this month
	}

	$spans[] = [
		'occ'       => $occ,
		'from'      => (int) $from->format( 'j' ),
		'to'        => (int) $to->format( 'j' ),
		'clipped_l' => $start_day < $first,
		'clipped_r' => $end_day > $last,
	];
}

// Longest bars first so they settle into the top lanes and short ones fill in.
usort(
	$spans,
	static fn( array $a, array $b ): int => ( $b['to'] - $b['from'] ) <=> ( $a['to'] - $a['from'] )
);

/** Build the week rows: each is a list of 7 slots (day number, or null). */
$weeks = [];
$week  = array_fill( 0, 7, null );
$col   = $lead;
for ( $day = 1; $day <= $days_in_month; $day++ ) {
	$week[ $col ] = $day;
	$col++;
	if ( $col === 7 ) {
		$weeks[] = $week;
		$week    = array_fill( 0, 7, null );
		$col     = 0;
	}
}
if ( $col > 0 ) {
	$weeks[] = $week;
}

/**
 * Assign each span to a lane within each week it touches, so overlapping bars
 * stack instead of colliding. Lanes are per-week: a bar can sit in lane 0 one
 * week and lane 1 the next, which is fine and is what a calendar looks like.
 *
 * @return array<int, array<int, array>> week index => list of placed bars
 */
$bars_by_week = [];
foreach ( $weeks as $w => $slots ) {
	$days = array_values( array_filter( $slots, static fn( $d ) => $d !== null ) );
	if ( ! $days ) {
		continue;
	}
	$week_from = min( $days );
	$week_to   = max( $days );

	$lanes = []; // lane index => array of [from,to] already occupied
	foreach ( $spans as $span ) {
		if ( $span['to'] < $week_from || $span['from'] > $week_to ) {
			continue; // not in this week
		}
		$from = max( $span['from'], $week_from );
		$to   = min( $span['to'], $week_to );

		// Grid columns are 1-based and offset by any leading blank cells.
		$col_start = array_search( $from, $slots, true );
		$col_end   = array_search( $to, $slots, true );
		if ( $col_start === false || $col_end === false ) {
			continue;
		}

		// First lane with no overlap.
		$lane = 0;
		while ( true ) {
			$clash = false;
			foreach ( $lanes[ $lane ] ?? [] as [ $a, $b ] ) {
				if ( $from <= $b && $to >= $a ) { $clash = true; break; }
			}
			if ( ! $clash ) { break; }
			$lane++;
		}
		$lanes[ $lane ][] = [ $from, $to ];

		$bars_by_week[ $w ][] = [
			'occ'       => $span['occ'],
			'col_start' => (int) $col_start + 1,
			'col_end'   => (int) $col_end + 2, // grid-column-end is exclusive
			'lane'      => $lane,
			// Only flag a clipped edge where the event really continues.
			'cont_l'    => $span['clipped_l'] || $from > $span['from'],
			'cont_r'    => $span['clipped_r'] || $to < $span['to'],
		];
	}
}

$day_url = static fn( \DateTimeImmutable $date ): string => $state->dayUrl( $date->format( 'Y-m-d' ) );
?>
<div class="skm-events skm-events--month">
	<?php // The toolbar carries the same prev/next and label; show them here only without it. ?>
	<?php if ( empty( $toolbar ) ) : ?>
		<nav class="skm-events__monthnav" aria-label="<?php esc_attr_e( 'Month navigation', 'skm-events' ); ?>">
			<a class="skm-events__monthnav-prev" href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->steppedCursor( -1 ) ] ) ); ?>" data-skm-nav="month" rel="prev"><?php esc_html_e( '&laquo; Prev', 'skm-events' ); ?></a>
			<h2 class="skm-events__monthnav-title"><?php echo esc_html( $first->format( 'F Y' ) ); ?></h2>
			<a class="skm-events__monthnav-next" href="<?php echo esc_url( $state->url( [ $state->dateParam() => $state->steppedCursor( 1 ) ] ) ); ?>" data-skm-nav="month" rel="next"><?php esc_html_e( 'Next &raquo;', 'skm-events' ); ?></a>
		</nav>
	<?php endif; ?>

	<div class="skm-events__monthgrid">
		<div class="skm-events__monthgrid-head" aria-hidden="true">
			<?php foreach ( [ 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' ] as $dow ) : ?>
				<span class="skm-events__monthgrid-dow"><?php echo esc_html( $dow ); ?></span>
			<?php endforeach; ?>
		</div>

		<?php foreach ( $weeks as $w => $slots ) : ?>
			<?php
			$bars      = $bars_by_week[ $w ] ?? [];
			$lane_rows = $bars ? max( array_column( $bars, 'lane' ) ) + 1 : 0;
			?>
			<div class="skm-events__week<?php echo $lane_rows ? ' has-bars' : ''; ?>"
				style="--skm-lanes: <?php echo (int) $lane_rows; ?>">

				<?php // Day cells first: the bars overlay them. ?>
				<?php foreach ( $slots as $slot_i => $day ) : ?>
					<?php
					if ( $day === null ) {
						printf(
							'<div class="skm-events__cell skm-events__cell--empty" style="grid-column:%d" aria-hidden="true"></div>',
							(int) $slot_i + 1
						);
						continue;
					}
					$day_date = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'm' ), $day );
					$events   = $by_day[ $day ] ?? [];
					$shown    = array_slice( $events, 0, $max_per_day );
					$overflow = count( $events ) - count( $shown );
					$has_bar  = false;
					foreach ( $bars as $b ) {
						if ( $b['col_start'] <= $slot_i + 1 && $b['col_end'] > $slot_i + 1 ) { $has_bar = true; break; }
					}
					?>
					<div class="skm-events__cell<?php echo ( $events || $has_bar ) ? ' skm-events__cell--has-events' : ''; ?>"
						style="grid-column:<?php echo (int) $slot_i + 1; ?>">
						<a class="skm-events__cell-num" data-skm-nav="day" href="<?php echo esc_url( $day_url( $day_date ) ); ?>">
							<span class="screen-reader-text"><?php echo esc_html( $day_date->format( 'l, F j' ) ); ?></span>
							<span aria-hidden="true"><?php echo esc_html( (string) $day ); ?></span>
						</a>
						<?php if ( $shown ) : ?>
							<ul class="skm-events__cell-list">
								<?php foreach ( $shown as $occ ) : ?>
									<?php $at = $placed[ $occ->key() ][0]; ?>
									<li class="skm-events__cell-event skm-events__cell-event--<?php echo esc_attr( $occ->status ); ?>"<?php echo Helpers::category_style( $occ->post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper ?>>
										<a href="<?php echo esc_url( $occ->permalink ); ?>" title="<?php echo esc_attr( wp_strip_all_tags( $occ->title ) ); ?>"
											data-skm-preview="<?php echo esc_attr( (string) $occ->post_id ); ?>"
											data-skm-when="<?php echo esc_attr( $occ->all_day
												? $at->format( 'F j, Y' ) . ' · ' . __( 'All day', 'skm-events' )
												: $at->format( 'F j, Y · g:i a' ) ); ?>">
											<?php if ( ! $occ->all_day ) : ?><span class="skm-events__cell-time"><?php echo esc_html( $at->format( 'g:i a' ) ); ?></span> <?php endif; ?>
											<span class="skm-events__cell-name"><?php echo esc_html( $occ->title ); ?></span>
										</a>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( $overflow > 0 ) : ?>
							<a class="skm-events__cell-more" data-skm-nav="day" href="<?php echo esc_url( $day_url( $day_date ) ); ?>">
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
		<?php endforeach; ?>
	</div>
</div>

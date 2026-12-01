<?php
/**
 * A month-grouped list of upcoming occurrences, shared by the series, venue
 * and organizer pages. Month labels are real headings (<h3>) with a list per
 * month, so screen readers can jump between months.
 *
 * @var \SkmEvents\Events\Occurrence[] $occurrences Soonest first.
 * @var string                         $empty       Message when there are none.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

if ( empty( $occurrences ) ) : ?>
	<p class="skm-events__empty"><?php echo esc_html( $empty ); ?></p>
	<?php
	return;
endif;

$current_ym = '';
$open       = false;
foreach ( $occurrences as $occ ) :
	$ym = $occ->start->format( 'Y-m' );
	if ( $ym !== $current_ym ) :
		$current_ym = $ym;
		if ( $open ) :
			?>
			</ul>
		<?php endif; ?>
		<h3 class="skm-events-series__monthgroup"><?php echo esc_html( $occ->start->format( 'F Y' ) ); ?></h3>
		<ul class="skm-events__summary-list skm-events-series__list">
		<?php
		$open = true;
	endif;
	?>
	<li class="skm-events__summary-item"<?php echo Helpers::category_style( $occ->post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr ?>>
		<a class="skm-events__summary-link" href="<?php echo esc_url( $occ->permalink ); ?>">
			<time class="skm-events__summary-date" datetime="<?php echo esc_attr( $occ->start->format( 'c' ) ); ?>">
				<?php echo esc_html( $occ->start->format( 'D, M j' ) ); ?>
			</time>
			<span class="skm-events__summary-title">
				<?php echo esc_html( $occ->title ); ?>
				<?php if ( ! $occ->all_day ) : ?>
					<span class="skm-events-series__time"><?php echo esc_html( $occ->start->format( 'g:i a' ) ); ?></span>
				<?php endif; ?>
			</span>
			<?php if ( $occ->status !== 'scheduled' ) : ?>
				<span class="skm-events__status skm-events__status--<?php echo esc_attr( $occ->status ); ?>"><?php echo esc_html( ucfirst( $occ->status ) ); ?></span>
			<?php endif; ?>
		</a>
	</li>
<?php endforeach; ?>
<?php if ( $open ) : ?></ul><?php endif; ?>

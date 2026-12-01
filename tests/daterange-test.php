<?php
declare( strict_types = 1 );

// Standalone test — no WordPress. Run: php tests/daterange-test.php
require __DIR__ . '/../src/Events/DateRange.php';

use SkmEvents\Events\DateRange;

$tz   = new DateTimeZone( 'America/New_York' );
$fail = 0;

function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$jul = new DateRange(
	new DateTimeImmutable( '2026-07-01 00:00:00', $tz ),
	new DateTimeImmutable( '2026-07-31 23:59:59', $tz )
);

check( 'contains mid-month', $jul->contains( new DateTimeImmutable( '2026-07-15 10:00:00', $tz ) ), $fail );
check( 'excludes before',    ! $jul->contains( new DateTimeImmutable( '2026-06-30 10:00:00', $tz ) ), $fail );
check( 'excludes after',     ! $jul->contains( new DateTimeImmutable( '2026-08-01 00:00:00', $tz ) ), $fail );

$overlap = new DateRange(
	new DateTimeImmutable( '2026-07-20 00:00:00', $tz ),
	new DateTimeImmutable( '2026-08-10 00:00:00', $tz )
);
$after = new DateRange(
	new DateTimeImmutable( '2026-09-01 00:00:00', $tz ),
	new DateTimeImmutable( '2026-09-30 00:00:00', $tz )
);
check( 'intersects overlapping', $jul->intersects( $overlap ), $fail );
check( 'does not intersect disjoint', ! $jul->intersects( $after ), $fail );

echo $fail === 0 ? "ALL PASS" . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );

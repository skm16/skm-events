<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/category-color-test.php
require __DIR__ . '/../src/Support/Helpers.php';

use SkmEvents\Support\Helpers;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

// --- pick_color: first category that actually HAS a colour wins ---
// TEC took the first term even when it had none (-> grey). With only 2 of 7
// categories coloured on one migrated site, that would hide the colour on most events.
check( 'skips blank and invalid, takes first valid', Helpers::pick_color( [ '', 'nope', '#024686', '#ff6b18' ] ) === '#024686', $fail );
check( 'none valid -> empty', Helpers::pick_color( [ '', 'red' ] ) === '', $fail );
check( 'no terms -> empty', Helpers::pick_color( [] ) === '', $fail );
check( 'normalizes case', Helpers::pick_color( [ '#FF6B18' ] ) === '#ff6b18', $fail );
check( 'accepts 3-digit hex', Helpers::pick_color( [ '#abc' ] ) === '#abc', $fail );
// `$` alone also matches before a trailing newline; that value would reach ink().
check( 'rejects trailing newline', Helpers::pick_color( [ "#fff\n" ] ) === '', $fail );

// --- ink: readable text colour on the category background (WCAG contrast) ---
// White on this orange is ~2.9:1 and fails AA; black is ~7.4:1.
check( 'orange #ff6b18 -> black text', Helpers::ink( '#ff6b18' ) === '#000', $fail );
check( 'navy #024686 -> white text', Helpers::ink( '#024686' ) === '#fff', $fail );
check( 'white -> black text', Helpers::ink( '#fff' ) === '#000', $fail );
check( 'black -> white text', Helpers::ink( '#000000' ) === '#fff', $fail );

// --- color_vars: the inline CSS custom properties, or nothing ---
check( 'valid colour -> both vars', Helpers::color_vars( '#FF6B18' ) === '--skm-cat:#ff6b18;--skm-cat-ink:#000', $fail );
check( 'empty -> empty', Helpers::color_vars( '' ) === '', $fail );
// It lands in a style attribute: anything but a bare hex must be refused.
check( 'css injection refused', Helpers::color_vars( '#fff;background:url(x)' ) === '', $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );

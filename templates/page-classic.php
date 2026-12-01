<?php
/**
 * Classic-theme wrapper for every SKM page: the theme's own header and footer
 * around the page body (templates/content/*.php, via Pages::content()).
 * Block themes never load this file; they render through core's block
 * template canvas instead — see Pages::wrap().
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\Pages;

[ $skm_open, $skm_close ] = Pages::classic_header();
echo $skm_open . Pages::content() . $skm_close; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed wrapper tags; the body is escaped in its partials
get_footer();

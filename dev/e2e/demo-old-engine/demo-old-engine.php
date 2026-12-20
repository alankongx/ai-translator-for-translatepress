<?php
/**
 * Plugin Name: Demo Old Translator (e2e)
 * Description: Bench only: a stand-in for another translation engine plugin that also adds page code and sets dir="rtl".
 */
add_filter( 'trp_machine_translation_engines', function ( $e ) { $e[] = array( 'value' => 'demo_old', 'label' => 'Demo Old Translator' ); return $e; } );
add_filter( 'trp_automatic_translation_engines_classes', function ( $c ) {
	if ( ! class_exists( 'Demo_Old_Engine' ) && class_exists( 'TRP_Machine_Translator' ) ) {
		require_once __DIR__ . '/engine.php';
	}
	$c['demo_old'] = 'Demo_Old_Engine';
	return $c;
} );
add_action( 'wp_head', function () { echo "<style id='demo-old'>.x{}</style>\n"; } );
add_filter( 'language_attributes', function ( $out ) {
	global $TRP_LANGUAGE;
	return ( is_string( $TRP_LANGUAGE ) && strpos( $TRP_LANGUAGE, 'ar' ) === 0 && strpos( $out, 'dir=' ) === false ) ? $out . ' dir="rtl"' : $out;
} );

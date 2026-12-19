<?php
/**
 * The function of the stand-alone plugin "Alan Multilingual Sitemap Sync", kept for code
 * that already calls it. Loaded only while that plugin's files are not on the site (see
 * AITP_Sitemap::hook()). New code calls aitp_sitemap_record().
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'amss_record_verified_changes' ) ) {
	/**
	 * @param array $rows    Rows (see aitp_sitemap_record()).
	 * @param bool  $dry_run Only check.
	 * @return array|WP_Error Errors keep the stand-alone plugin's codes: amss_setup, amss_invalid, amss_failed.
	 */
	function amss_record_verified_changes( array $rows, $dry_run = false ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- the stand-alone plugin's name.
		$out = AITP_Sitemap::record( $rows, 'api', (bool) $dry_run );
		if ( is_wp_error( $out ) ) {
			$map = array( 'aitp_sitemap_inactive' => 'amss_setup', 'aitp_sitemap_invalid' => 'amss_invalid', 'aitp_sitemap_failed' => 'amss_failed' );
			$c   = $out->get_error_code();
			return new WP_Error( isset( $map[ $c ] ) ? $map[ $c ] : 'amss_failed', $out->get_error_message() );
		}
		return $out;
	}
}

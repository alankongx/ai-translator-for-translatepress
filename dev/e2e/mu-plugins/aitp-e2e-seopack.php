<?php
/**
 * E2E only: stands in for the multilingual sitemap output of TranslatePress SEO Pack (a paid
 * add-on that is not part of this repository). For every <url> Yoast SEO writes, it writes
 * the original and one <url> per published language, each with the hreflang alternates, and
 * passes the group through the add-on's filter trp_xml_sitemap_output_for_url.
 *
 * The shape follows what the stand-alone sitemap plugin's own test double produced; the real
 * add-on is checked separately on a copy of a real site.
 *
 * Off unless the option aitp_e2e_seopack is set. When on, it also declares the add-on's loader
 * function, one of the two names the plugin tells SEO Pack by (AITP_Sitemap::seo_pack()). Not its
 * class TRP_IN_Seo_Pack: TranslatePress itself changes how it builds addresses when that exists.
 */
if ( get_option( 'aitp_e2e_seopack' ) && ! function_exists( 'trp_in_sp_run' ) ) {
	function trp_in_sp_run() {} // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
}
add_filter(
	'wpseo_sitemap_url',
	function ( $original, $url ) {
		if ( ! get_option( 'aitp_e2e_seopack' ) || ! class_exists( 'TRP_Translate_Press' ) || empty( $url['loc'] ) ) {
			return $original;
		}
		$settings = get_option( 'trp_settings', array() );
		$conv     = TRP_Translate_Press::get_trp_instance()->get_component( 'url_converter' );
		$links    = array();
		foreach ( (array) $settings['publish-languages'] as $code ) {
			$loc = $code === $settings['default-language'] ? $url['loc'] : str_replace( '#TRPLINKPROCESSED', '', (string) $conv->get_url_for_language( $code, $url['loc'], '' ) );
			$links[ str_replace( '_', '-', $code ) ] = $loc;
		}
		$alt = '';
		foreach ( $links as $hreflang => $loc ) {
			$alt .= "\t\t" . '<xhtml:link rel="alternate" hreflang="' . esc_attr( $hreflang ) . '" href="' . htmlspecialchars( $loc, ENT_XML1 ) . '"/>' . "\n";
		}
		$xml = '';
		foreach ( $links as $loc ) {
			$body = preg_replace( '~<loc>[^<]+</loc>~', '<loc>' . htmlspecialchars( $loc, ENT_XML1 ) . '</loc>', $original, 1 );
			$xml .= str_replace( '</url>', $alt . "\t</url>", $body );
		}
		return apply_filters( 'trp_xml_sitemap_output_for_url', $xml, $original, $settings, $alt, $links, $url );
	},
	10,
	2
);
add_filter(
	'wpseo_sitemap_urlset',
	function ( $root ) {
		return get_option( 'aitp_e2e_seopack' ) ? str_replace( '<urlset ', '<urlset xmlns:xhtml="http://www.w3.org/1999/xhtml" ', $root ) : $root;
	},
	5
);

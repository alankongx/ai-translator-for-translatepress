<?php
/**
 * Sitemap sync: read every sitemap file of this site once.
 *
 * The translated addresses of a sitemap file are noted when the file is built (see
 * AITP_Sitemap_Bridge), that is, when someone asks for it. This asks for the index and each
 * file in it, from the server, so the list is complete without waiting for a search engine.
 * Only addresses of this site's own sitemaps are requested; nothing is changed by reading.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Sitemap_Scan {

	const OPTION = 'aitp_sitemap_scan';

	/** Files read in one run at most. */
	const MAX_FILES = 2000;

	/** @return array State: status (idle|running|done|failed), list, i, ok, failed, started, finished, error. */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array( 'status' => 'idle', 'list' => array(), 'i' => 0, 'ok' => 0, 'failed' => 0, 'started' => 0, 'finished' => 0, 'error' => '' ),
			is_array( $s ) ? $s : array()
		);
	}

	/** @param array $s State. */
	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Ask for one address of this site from the server.
	 *
	 * @param string $url Address.
	 * @return array{http:int,body:string}
	 */
	private static function get( $url ) {
		$req = array(
			'url'  => add_query_arg( 'aitp_read', substr( md5( (string) wp_rand() ), 0, 8 ), $url ), // A cached copy would not build the file.
			'args' => array(
				'timeout'             => 25,
				'redirection'         => 0,
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook for loopbacks.
				'user-agent'          => 'AITP-Sitemap/' . AITP_VERSION,
				'limit_response_size' => 20 * MB_IN_BYTES,
				'headers'             => array( 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache' ),
			),
		);
		if ( defined( 'AITP_LOOPBACK_AUTH' ) && is_string( AITP_LOOPBACK_AUTH ) && AITP_LOOPBACK_AUTH !== '' ) {
			$req['args']['headers']['Authorization'] = 'Basic ' . base64_encode( AITP_LOOPBACK_AUTH ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic credentials, set by the site owner.
		}
		/** This filter is documented in AITP_Queue::visit(). */
		$req  = apply_filters( 'aitp_queue_request', $req, '' );
		$resp = wp_remote_get( $req['url'], $req['args'] );
		return array(
			'http' => is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp ),
			'body' => is_wp_error( $resp ) ? '' : (string) wp_remote_retrieve_body( $resp ),
		);
	}

	/**
	 * Start: read the index and list its files.
	 *
	 * @return array State.
	 */
	public static function start() {
		$s = array_merge( self::state(), array( 'status' => 'failed', 'list' => array(), 'i' => 0, 'ok' => 0, 'failed' => 0, 'started' => time(), 'finished' => 0, 'error' => '' ) );
		if ( ! AITP_Sitemap::owner() || ! class_exists( 'WPSEO_Sitemaps_Router' ) ) {
			$s['error'] = 'inactive';
			self::save( $s );
			return $s;
		}
		$index = (string) WPSEO_Sitemaps_Router::get_base_url( 'sitemap_index.xml' );
		$r     = self::get( $index );
		$list  = $r['http'] === 200 ? AITP_Sitemap_Logic::index_files( $r['body'], $index ) : array();
		if ( ! $list ) {
			$s['error'] = $r['http'] === 200 ? 'empty' : 'http_' . $r['http'];
			self::save( $s );
			AITP_Sitemap::log( 'warning', 'sitemap_read', array( 'error' => $s['error'] ) );
			return $s;
		}
		$s['status'] = 'running';
		$s['list']   = array_slice( $list, 0, self::MAX_FILES );
		self::save( $s );
		return $s;
	}

	/**
	 * Read the next files.
	 *
	 * @param int $seconds Time for this step.
	 * @return array State.
	 */
	public static function step( $seconds = 8 ) {
		$s = self::state();
		if ( $s['status'] !== 'running' ) {
			return $s;
		}
		$end = microtime( true ) + max( 1, (int) $seconds );
		while ( $s['i'] < count( $s['list'] ) && microtime( true ) < $end ) {
			$r = self::get( (string) $s['list'][ $s['i'] ] );
			if ( $r['http'] === 200 && strpos( $r['body'], '<urlset' ) !== false ) {
				$s['ok']++;
			} else {
				$s['failed']++;
			}
			$s['i']++;
			self::save( $s );
		}
		if ( $s['i'] >= count( $s['list'] ) ) {
			$s['status']   = 'done';
			$s['finished'] = time();
			self::save( $s );
			AITP_Sitemap::log( 'notice', 'sitemap_read', array( 'files' => count( $s['list'] ), 'ok' => $s['ok'], 'failed' => $s['failed'] ) );
		}
		return $s;
	}

	/**
	 * Read everything in this request (WP-CLI).
	 *
	 * @param int $seconds Time limit.
	 * @return array State.
	 */
	public static function run( $seconds = 600 ) {
		$s   = self::start();
		$end = time() + (int) $seconds;
		while ( $s['status'] === 'running' && time() < $end ) {
			$s = self::step( 20 );
		}
		return $s;
	}

	/**
	 * @param array $s State.
	 * @return string One line for people.
	 */
	public static function text( array $s ) {
		if ( $s['status'] === 'idle' ) {
			return '';
		}
		if ( $s['status'] === 'failed' ) {
			if ( $s['error'] === 'empty' ) {
				return __( 'The sitemap index lists no files. Check that XML sitemaps are enabled in Yoast SEO.', 'ai-translator-for-translatepress' );
			}
			if ( $s['error'] === 'inactive' ) {
				return AITP_Sitemap::explain( 'inactive' );
			}
			/* translators: %s: HTTP status, or 0 when the request did not get through */
			return sprintf( __( 'The server could not open its own sitemap index (HTTP %s). The site may block requests from itself; open the sitemap index in a browser instead, then each file in it.', 'ai-translator-for-translatepress' ), (string) (int) substr( (string) $s['error'], 5 ) );
		}
		/* translators: 1: files read, 2: files, 3: files that could not be read */
		$t = sprintf( __( '%1$s of %2$s sitemap files read (%3$s could not be read)', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['i'] ), number_format_i18n( count( (array) $s['list'] ) ), number_format_i18n( (int) $s['failed'] ) );
		return $s['status'] === 'done' ? $t . ' — ' . __( 'finished', 'ai-translator-for-translatepress' ) : $t;
	}
}

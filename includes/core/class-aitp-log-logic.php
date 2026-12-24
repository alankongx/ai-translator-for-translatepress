<?php
/**
 * Log lines for people: what a line is about, and its data as one line of text.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Log_Logic {

	/** Topic => events ("*" at the end: every event starting like this). */
	const EVENTS = array(
		'translate' => array( 'call', 'request', 'capability' ),
		'repair'    => array( 'audit*', 'repair', 'quick_fix', 'rollback*', 'autofix*', 'ai_check', 'journal*', 'month_cut', 'agent*' ),
		'pages'     => array( 'queue*', 'target_done', 'map*' ),
		'cache'     => array( 'cache*' ),
		'sitemap'   => array( 'sitemap*' ),
	);

	/**
	 * @param string $event Event.
	 * @return string Topic ('' unknown).
	 */
	public static function topic( $event ) {
		foreach ( self::EVENTS as $topic => $events ) {
			foreach ( $events as $e ) {
				if ( substr( $e, -1 ) === '*' ? strpos( (string) $event, substr( $e, 0, -1 ) ) === 0 : $e === $event ) {
					return $topic;
				}
			}
		}
		return '';
	}

	/**
	 * @param string $json Data of a line.
	 * @param int    $max  Longest text in bytes (0 = all of it).
	 * @return string "key=value key=value"; empty values and the language (its own column) are left out.
	 */
	public static function summary( $json, $max = 0 ) {
		$d = json_decode( $json, true );
		if ( ! is_array( $d ) ) {
			return '';
		}
		unset( $d['target'] );
		$parts = array();
		foreach ( $d as $k => $v ) {
			if ( $v === '' || $v === null || $v === array() ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$v = json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			} elseif ( is_bool( $v ) ) {
				$v = $v ? 'yes' : 'no';
			}
			$parts[] = $k . '=' . $v;
		}
		$s = implode( ' ', $parts );
		return $max > 0 && strlen( $s ) > $max ? self::cut( $s, $max ) . '…' : $s;
	}

	/**
	 * @param string $s   UTF-8 text.
	 * @param int    $max Bytes.
	 * @return string At most $max bytes, never half a character.
	 */
	private static function cut( $s, $max ) {
		$s = substr( $s, 0, $max );
		return preg_match( '//u', $s ) ? $s : (string) preg_replace( '~[\xC0-\xFF][\x80-\xBF]*$~', '', $s );
	}
}

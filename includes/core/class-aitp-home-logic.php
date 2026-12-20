<?php
/**
 * Home page rules (0.7.0): which view the plain home page shows, which steps are done, which
 * problem banner comes first, and the words the home page must never show. Pure logic: the
 * WordPress layer (AITP_Admin_Home) collects the facts and renders.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Home_Logic {

	/**
	 * Facts the views depend on, with their defaults. The WordPress layer fills them in.
	 *
	 * @return array
	 */
	public static function blank_facts() {
		return array(
			'tp_active'       => true,  // TranslatePress installed and active.
			'tp_supported'    => true,  // New enough.
			'languages'       => 1,     // Number of languages to translate into.
			'configured'      => false, // Service, key and model filled in.
			'key_unreadable'  => false, // A key is stored but cannot be decrypted any more.
			'tested'          => false, // A test exists for the current connection settings.
			'tested_ok'       => false, // ... and every language passed.
			'engine_selected' => false, // TranslatePress translates with this plugin.
			'mt_on'           => false, // TranslatePress' automatic translation is on.
			'breaker'         => 'closed', // closed | open (waiting a moment) | paused.
			'breaker_reason'  => '',
			'switched'        => false, // This plugin switched TranslatePress over and was not switched back.
			'onboarding'      => '',    // 'done' while step 3 of the first setup is still on screen.
			'checked_at'      => 0,     // Last pre-launch check.
			'loopback_ok'     => null,  // null: not tried yet.
			'quota_full'      => false, // TranslatePress' daily limit reached.
		);
	}

	/**
	 * @param array $f Facts.
	 * @return string no_tp | old_tp | setup | normal
	 */
	public static function view( array $f ) {
		$f = array_merge( self::blank_facts(), $f );
		if ( ! $f['tp_active'] ) {
			return 'no_tp';
		}
		if ( ! $f['tp_supported'] ) {
			return 'old_tp';
		}
		if ( $f['engine_selected'] && $f['configured'] && $f['onboarding'] !== 'done' ) {
			return 'normal';
		}
		return 'setup';
	}

	/**
	 * State of the three setup steps. Read from what is true now, never from "how far the user
	 * clicked", so an upgraded site that already translates with this plugin is simply done.
	 *
	 * @param array $f Facts.
	 * @return array{1:string,2:string,3:string} done | current | locked
	 */
	public static function steps( array $f ) {
		$f   = array_merge( self::blank_facts(), $f );
		$one = $f['configured'] && $f['tested_ok'] ? 'done' : 'current';
		if ( $f['engine_selected'] && $f['mt_on'] && $f['configured'] ) {
			$two = 'done';
		} else {
			$two = $one === 'done' ? 'current' : 'locked';
		}
		return array(
			1 => $one,
			2 => $two,
			3 => $two === 'done' ? 'current' : 'locked',
		);
	}

	/**
	 * Problem banners, most important first. The page shows the first one and "N more".
	 *
	 * @param array $f Facts.
	 * @return string[] Codes: no_lang, key_unreadable, key_rejected, service_refused, quota_full,
	 *                  not_used, mt_off, unstable, no_check, loopback.
	 */
	public static function banners( array $f ) {
		$f    = array_merge( self::blank_facts(), $f );
		$view = self::view( $f );
		if ( $view === 'no_tp' || $view === 'old_tp' ) {
			return array();
		}
		$out = array();
		if ( (int) $f['languages'] < 1 ) {
			$out[] = 'no_lang';
		}
		if ( $f['key_unreadable'] ) {
			$out[] = 'key_unreadable';
		}
		$in_use = $f['engine_selected'] && $f['mt_on'];
		if ( $in_use && $f['breaker'] === 'paused' ) {
			$out[] = in_array( $f['breaker_reason'], array( 'auth', 'billing' ), true ) ? 'key_rejected' : 'service_refused';
		}
		if ( $in_use && $f['quota_full'] ) {
			$out[] = 'quota_full';
		}
		if ( $f['switched'] && ! $f['engine_selected'] ) {
			$out[] = 'not_used';
		}
		if ( $f['engine_selected'] && ! $f['mt_on'] ) {
			$out[] = 'mt_off';
		}
		if ( $in_use && $f['breaker'] === 'open' ) {
			$out[] = 'unstable';
		}
		if ( $view === 'normal' && ! $f['checked_at'] ) {
			$out[] = 'no_check';
		}
		if ( $in_use && $f['loopback_ok'] === false ) {
			$out[] = 'loopback';
		}
		return $out;
	}

	/**
	 * Words the home page must not show (technical terms and language codes). Used by the tests
	 * on every home page text, English and Chinese.
	 *
	 * @param string $text Visible text.
	 * @return string[] What was found.
	 */
	public static function jargon( $text ) {
		$text  = (string) $text;
		$found = array();
		foreach ( array( 'token', 'gettext', 'json', 'api', 'engine', 'batch' ) as $w ) {
			if ( preg_match( '~\b' . $w . 's?\b~i', $text ) ) {
				$found[] = $w;
			}
		}
		foreach ( array( '引擎', '批', '接口', '令牌' ) as $w ) {
			if ( strpos( $text, $w ) !== false ) {
				$found[] = $w;
			}
		}
		if ( preg_match( '~\b[a-z]{2,3}_[A-Z]{2}\b~', $text, $m ) ) {
			$found[] = $m[0];
		}
		return $found;
	}
}

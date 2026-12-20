<?php
/**
 * 0.7.0 batch 4: the plain home page (AITP_Home_Logic) and its wording.
 */

/**
 * Strings of the home page (English source) with their zh_CN translations.
 *
 * @return array<string,string> source => translation ('' when not translated yet).
 */
function home_strings() {
	$root  = dirname( __DIR__, 2 );
	$files = array( "$root/includes/wp/class-aitp-admin-home.php" );
	foreach ( array( 'class-aitp-switch.php', 'class-aitp-selfcheck.php' ) as $extra ) {
		if ( is_file( "$root/includes/wp/$extra" ) ) {
			$files[] = "$root/includes/wp/$extra";
		}
	}
	$po  = (string) file_get_contents( "$root/languages/ai-translator-for-translatepress-zh_CN.po" );
	$tr  = array();
	preg_match_all( '~^msgid "((?:[^"\\\\]|\\\\.)*)"\Rmsgstr "((?:[^"\\\\]|\\\\.)*)"~m', $po, $m, PREG_SET_ORDER );
	foreach ( $m as $e ) {
		$tr[ stripcslashes( $e[1] ) ] = stripcslashes( $e[2] );
	}
	$out = array();
	foreach ( $files as $file ) {
		$code = (string) file_get_contents( $file );
		// Only strings meant for the page: _e/__/esc_html__/esc_attr__/_n( 'text', ...
		preg_match_all( "~(?:__|esc_html__|esc_attr__)\(\s*'((?:[^'\\\\]|\\\\.)*)'~", $code, $s );
		foreach ( $s[1] as $src ) {
			$src         = stripslashes( $src );
			$out[ $src ] = isset( $tr[ $src ] ) ? $tr[ $src ] : '';
		}
	}
	return $out;
}

test( 'home view: TranslatePress missing / too old / setup / normal', function () {
	eq( 'no_tp', AITP_Home_Logic::view( array( 'tp_active' => false ) ) );
	eq( 'old_tp', AITP_Home_Logic::view( array( 'tp_supported' => false ) ) );
	eq( 'setup', AITP_Home_Logic::view( array() ) );
	eq( 'setup', AITP_Home_Logic::view( array( 'configured' => true ) ), 'configured but TranslatePress uses another service' );
	eq( 'normal', AITP_Home_Logic::view( array( 'configured' => true, 'engine_selected' => true ) ), 'upgraded site already in use: straight to normal' );
	eq( 'setup', AITP_Home_Logic::view( array( 'configured' => true, 'engine_selected' => true, 'onboarding' => 'done' ) ), 'step 3 stays on screen after the first setup' );
	eq( 'setup', AITP_Home_Logic::view( array( 'engine_selected' => true ) ), 'selected but key removed' );
} );

test( 'home steps follow what is true now', function () {
	eq( array( 1 => 'current', 2 => 'locked', 3 => 'locked' ), AITP_Home_Logic::steps( array() ) );
	eq( array( 1 => 'current', 2 => 'locked', 3 => 'locked' ), AITP_Home_Logic::steps( array( 'configured' => true ) ), 'saved but not tested' );
	eq( array( 1 => 'done', 2 => 'current', 3 => 'locked' ), AITP_Home_Logic::steps( array( 'configured' => true, 'tested_ok' => true ) ) );
	eq( array( 1 => 'done', 2 => 'done', 3 => 'current' ), AITP_Home_Logic::steps( array( 'configured' => true, 'tested_ok' => true, 'engine_selected' => true, 'mt_on' => true ) ) );
	eq( 'current', AITP_Home_Logic::steps( array( 'configured' => true, 'tested_ok' => true, 'engine_selected' => true ) )[2], 'selected but automatic translation off: step 2 again' );
} );

test( 'home banners: most important first, only when they apply', function () {
	$use = array( 'configured' => true, 'tested_ok' => true, 'engine_selected' => true, 'mt_on' => true, 'checked_at' => 1 );
	eq( array(), AITP_Home_Logic::banners( $use ), 'all fine' );
	eq( array(), AITP_Home_Logic::banners( array( 'tp_active' => false ) ), 'TranslatePress missing: the whole page says it, no banner' );
	eq( array( 'key_rejected' ), AITP_Home_Logic::banners( array_merge( $use, array( 'breaker' => 'paused', 'breaker_reason' => 'auth' ) ) ) );
	eq( array( 'key_rejected' ), AITP_Home_Logic::banners( array_merge( $use, array( 'breaker' => 'paused', 'breaker_reason' => 'billing' ) ) ) );
	eq( array( 'service_refused' ), AITP_Home_Logic::banners( array_merge( $use, array( 'breaker' => 'paused', 'breaker_reason' => 'not_found' ) ) ) );
	eq( array( 'unstable' ), AITP_Home_Logic::banners( array_merge( $use, array( 'breaker' => 'open', 'breaker_reason' => 'server' ) ) ) );
	eq( array( 'quota_full' ), AITP_Home_Logic::banners( array_merge( $use, array( 'quota_full' => true ) ) ) );
	eq( array( 'mt_off' ), AITP_Home_Logic::banners( array_merge( $use, array( 'mt_on' => false ) ) ) );
	eq( array( 'not_used' ), AITP_Home_Logic::banners( array( 'configured' => true, 'tested_ok' => true, 'switched' => true, 'mt_on' => true ) ), 'someone changed the service in TranslatePress' );
	eq( array(), AITP_Home_Logic::banners( array( 'configured' => true, 'tested_ok' => true ) ), 'never switched: no "not used" banner, step 2 says it' );
	eq( array( 'no_check' ), AITP_Home_Logic::banners( array_merge( $use, array( 'checked_at' => 0 ) ) ), 'upgraded site: check not run' );
	eq( array( 'loopback' ), AITP_Home_Logic::banners( array_merge( $use, array( 'loopback_ok' => false ) ) ) );
	eq( array(), AITP_Home_Logic::banners( array_merge( $use, array( 'loopback_ok' => null ) ) ), 'not tried yet: no banner' );
	eq( array( 'no_lang', 'key_unreadable' ), AITP_Home_Logic::banners( array( 'languages' => 0, 'key_unreadable' => true ) ) );
	eq( array( 'key_rejected', 'quota_full', 'no_check', 'loopback' ), AITP_Home_Logic::banners( array_merge( $use, array( 'breaker' => 'paused', 'breaker_reason' => 'auth', 'quota_full' => true, 'checked_at' => 0, 'loopback_ok' => false ) ) ), 'order' );
	eq( array(), AITP_Home_Logic::banners( array( 'configured' => true, 'breaker' => 'paused', 'breaker_reason' => 'auth' ) ), 'not in use yet: a paused service is no banner (step 1 tests it)' );
} );

test( 'jargon finder', function () {
	eq( array(), AITP_Home_Logic::jargon( 'Translation is working. 本月约花 0.42 美元。' ) );
	has( 'token', AITP_Home_Logic::jargon( '120 tokens' ) );
	has( 'api', AITP_Home_Logic::jargon( 'API key' ) );
	has( 'json', AITP_Home_Logic::jargon( 'download JSON' ) );
	has( 'gettext', AITP_Home_Logic::jargon( 'gettext rows' ) );
	has( '引擎', AITP_Home_Logic::jargon( '翻译引擎' ) );
	has( '批', AITP_Home_Logic::jargon( '这一批' ) );
	has( 'fr_FR', AITP_Home_Logic::jargon( 'Language: fr_FR' ) );
	eq( array(), AITP_Home_Logic::jargon( 'Rapid capital' ), 'no false hit inside words' );
} );

test( 'home page wording: no technical terms, every string translated', function () {
	$strings = home_strings();
	ok( count( $strings ) > 20, 'strings found: ' . count( $strings ) );
	$bad     = array();
	$missing = array();
	foreach ( $strings as $src => $zh ) {
		if ( AITP_Home_Logic::jargon( $src ) ) {
			$bad[] = $src . ' [' . implode( ',', AITP_Home_Logic::jargon( $src ) ) . ']';
		}
		if ( $zh === '' ) {
			$missing[] = $src;
		} elseif ( AITP_Home_Logic::jargon( $zh ) ) {
			$bad[] = $zh . ' [' . implode( ',', AITP_Home_Logic::jargon( $zh ) ) . ']';
		}
	}
	eq( array(), $bad, 'technical terms on the home page' );
	eq( array(), $missing, 'home page strings without a Chinese translation' );
} );

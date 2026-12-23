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
	foreach ( array( 'class-aitp-connection-test.php', 'class-aitp-switch.php', 'class-aitp-selfcheck.php' ) as $extra ) {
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

test( 'home service drop-down: settings per service (D08: address emptied)', function () {
	$p   = AITP_Provider_OpenAI::presets();
	$old = array( 'provider' => 'openai', 'preset' => 'custom', 'base_url' => 'https://relay.example/v1', 'model' => 'my-model' );
	eq( array( 'provider' => 'gemini', 'preset' => 'custom', 'base_url' => '', 'model' => 'gemini-3.8-flash' ), AITP_Home_Logic::service_settings( 'gemini', $old, array(), $p, 'gemini-3.8-flash' ) );
	eq( array( 'provider' => 'openai', 'preset' => 'deepseek', 'base_url' => '', 'model' => 'deepseek-flash' ), AITP_Home_Logic::service_settings( 'deepseek', $old, array(), $p, 'x' ), 'other service: its model, address emptied' );
	$ds = array( 'provider' => 'openai', 'preset' => 'deepseek', 'base_url' => '', 'model' => 'deepseek-chat' );
	eq( 'deepseek-chat', AITP_Home_Logic::service_settings( 'deepseek', $ds, array(), $p, 'x' )['model'], 'same service: model kept' );
	$g = array( 'provider' => 'gemini', 'preset' => 'openai', 'base_url' => '', 'model' => 'gemini-3.5-flash' );
	eq( 'gemini-3.5-flash', AITP_Home_Logic::service_settings( 'gemini', $g, array(), $p, 'gemini-3.8-flash' )['model'], 'existing Gemini site keeps its model' );
	$relay = array_merge( $g, array( 'base_url' => 'https://gemini-relay.example/v1beta' ) );
	eq( 'https://gemini-relay.example/v1beta', AITP_Home_Logic::service_settings( 'gemini', $relay, array(), $p, 'x' )['base_url'], 'same service saved again: address kept' );
	eq( '', AITP_Home_Logic::service_settings( 'openai', $relay, array(), $p, 'x' )['base_url'], 'other service: address emptied' );
	eq( 'hunyuan-turbos-latest', AITP_Home_Logic::service_settings( 'hunyuan', $g, array(), $p, 'x' )['model'] );
	eq( array( 'provider' => 'openai', 'preset' => 'custom', 'base_url' => 'https://r.example/v1', 'model' => 'm1' ), AITP_Home_Logic::service_settings( 'custom', $g, array( 'base_url' => ' https://r.example/v1 ', 'model' => 'm1' ), $p, 'x' ) );
	eq( null, AITP_Home_Logic::service_settings( 'nonsense', $g, array(), $p, 'x' ) );
	eq( 'gemini', AITP_Home_Logic::service_of( array( 'provider' => 'gemini', 'preset' => 'deepseek' ) ) );
	eq( 'zhipu', AITP_Home_Logic::service_of( array( 'provider' => 'openai', 'preset' => 'zhipu' ) ) );
} );

test( 'home test counts only for the settings it was made with (D07)', function () {
	$s   = array( 'provider' => 'gemini', 'preset' => 'openai', 'base_url' => '', 'model' => 'gemini-3.8-flash', 'thinking' => 'off', 'structured' => 'auto' );
	$fp  = AITP_Home_Logic::fingerprint( $s, '', 'enc1' );
	ok( $fp !== AITP_Home_Logic::fingerprint( $s, '', 'enc2' ), 'new key' );
	ok( $fp !== AITP_Home_Logic::fingerprint( array_merge( $s, array( 'model' => 'gemini-3.5-flash' ) ), '', 'enc1' ), 'other model' );
	ok( strpos( $fp, 'enc1' ) === false && strlen( $fp ) === 20, 'no key in it' );
	$rec = array( 'fp' => $fp, 'results' => array( 'fr_FR' => array( 'ok' => true ), 'ja' => array( 'ok' => false ) ) );
	$st  = AITP_Home_Logic::test_state( $rec, $fp, array( 'fr_FR', 'ja', 'ar' ) );
	eq( array( true, false, array( 'fr_FR' ), array( 'ja' ), array( 'ar' ) ), array( $st['tested'], $st['ok'], $st['passed'], $st['failed'], $st['untested'] ) );
	eq( true, AITP_Home_Logic::test_state( $rec, $fp, array( 'fr_FR' ) )['ok'] );
	eq( false, AITP_Home_Logic::test_state( $rec, 'other', array( 'fr_FR' ) )['tested'], 'settings changed: not tested' );
	eq( false, AITP_Home_Logic::test_state( $rec, $fp, array() )['ok'], 'no language: not ok' );
} );

test( 'home test sentence: site language, neutral, no numbers', function () {
	eq( 'zh_CN', AITP_Home_Logic::test_sentence( 'zh_CN' )['src'] );
	eq( 'en_US', AITP_Home_Logic::test_sentence( 'sv_SE' )['src'], 'unknown: English' );
	foreach ( array( 'en_US', 'zh_CN', 'es_ES', 'fr_FR', 'de_DE', 'ja', 'pt_BR', 'it_IT', 'ru_RU', 'ko_KR' ) as $l ) {
		$t = AITP_Home_Logic::test_sentence( $l )['text'];
		ok( ! preg_match( '~\d~', $t ), "no digits ($l)" );
		ok( stripos( $t, 'okay' ) === false && stripos( $t, 'sunglass' ) === false, "neutral ($l)" );
	}
	eq( 'key', AITP_Home_Logic::test_problem( 'auth' ) );
	eq( 'balance', AITP_Home_Logic::test_problem( 'billing' ) );
	eq( 'network', AITP_Home_Logic::test_problem( 'timeout' ) );
	eq( 'other', AITP_Home_Logic::test_problem( 'misaligned' ) );
} );

test( 'right-to-left: detection, <html dir>, the fix, the verdict', function () {
	ok( AITP_Home_Logic::is_rtl( 'ar' ) && AITP_Home_Logic::is_rtl( 'he_IL' ) && AITP_Home_Logic::is_rtl( 'fa_IR' ) && AITP_Home_Logic::is_rtl( 'ur' ) );
	ok( ! AITP_Home_Logic::is_rtl( 'fr_FR' ) && ! AITP_Home_Logic::is_rtl( 'arn' ), 'Mapudungun is not Arabic' );
	eq( 'rtl', AITP_Home_Logic::html_dir( '<!doctype html><html lang="ar" dir="rtl"><head>' ) );
	eq( 'rtl', AITP_Home_Logic::html_dir( "<html dir='rtl' lang='ar'>" ) );
	eq( 'none', AITP_Home_Logic::html_dir( '<html lang="ar">' ) );
	eq( 'ltr', AITP_Home_Logic::html_dir( '<HTML lang="ar" DIR="LTR">' ) );
	eq( '', AITP_Home_Logic::html_dir( 'no tag' ) );
	eq( '<html dir="rtl" lang="ar"><body dir="ltr">', AITP_Home_Logic::force_rtl( '<html lang="ar" dir="ltr"><body dir="ltr">' ), 'only the html tag' );
	eq( '<html dir="rtl" lang="ar" class="x">', AITP_Home_Logic::force_rtl( '<html lang="ar" class="x">' ) );
	eq( 'ok', AITP_Home_Logic::rtl_verdict( 'rtl', 'rtl' ) );
	eq( 'ok', AITP_Home_Logic::rtl_verdict( 'rtl', '' ), 'no old plugin' );
	eq( 'ltr_after', AITP_Home_Logic::rtl_verdict( 'rtl', 'none' ), 'OKAY: right to left only thanks to the old plugin' );
	eq( 'ltr_now', AITP_Home_Logic::rtl_verdict( 'none', '' ) );
	eq( 'unknown', AITP_Home_Logic::rtl_verdict( '', '' ) );
} );

test( 'old plugin hooks in plain kinds; check counts', function () {
	eq( 'page_code', AITP_Home_Logic::hook_kind( 'wp_head' ) );
	eq( 'translated_page', AITP_Home_Logic::hook_kind( 'trp_translated_html' ) );
	eq( 'translated_page', AITP_Home_Logic::hook_kind( 'language_attributes' ) );
	eq( 'mail', AITP_Home_Logic::hook_kind( 'pre_wp_mail' ) );
	eq( 'content', AITP_Home_Logic::hook_kind( 'the_content' ) );
	eq( 'other', AITP_Home_Logic::hook_kind( 'shutdown' ) );
	eq( array( 'red' => 1, 'warn' => 2, 'ok' => 1 ), AITP_Home_Logic::check_counts( array( 'a' => array( 'level' => 'red' ), 'b' => array( 'level' => 'warn' ), 'c' => array( 'level' => 'warn' ), 'd' => array( 'level' => 'ok' ) ) ) );
} );

test( 'switching back: keys read back differently are named', function () {
	$want = array( 'translation-engine' => 'hhg', 'machine-translation' => 'yes', 'machine_translation_limit' => 1000000 );
	eq( array(), AITP_Home_Logic::changed_keys( $want, $want ) );
	eq( array( 'machine_translation_limit' ), AITP_Home_Logic::changed_keys( $want, array_merge( $want, array( 'machine_translation_limit' => '1000000' ) ) ), 'type counts: the value must come back as it was' );
	eq( array( 'machine-translation', 'extra' ), AITP_Home_Logic::changed_keys( $want, array( 'translation-engine' => 'hhg', 'machine_translation_limit' => 1000000, 'extra' => 1 ) ), 'missing and added keys' );
} );

test( 'prices: default list, reading lines, matching the model', function () {
	$p = AITP_Home_Logic::parse_prices( AITP_Home_Logic::default_prices() );
	eq( array(), $p['errors'] );
	eq( array( 1.5, 7.5 ), $p['prices']['gemini-3.8-flash'], 'the 2027 price (0.75 / 3.75 only until 2026-12-31)' );
	$q = AITP_Home_Logic::parse_prices( "# comment\nMy-Model = $1.5 / $6\nbad line\nother=0.1,0.4\n\n" );
	eq( array( 'bad line' ), $q['errors'] );
	eq( array( 1.5, 6.0 ), AITP_Home_Logic::price_for( 'my-model', $q['prices'] ), 'case ignored, $ allowed' );
	eq( array( 0.1, 0.4 ), AITP_Home_Logic::price_for( 'other', $q['prices'] ), 'comma between the two' );
	eq( array( 1.5, 7.5 ), AITP_Home_Logic::price_for( 'google/gemini-3.8-flash', $p['prices'] ), 'OpenRouter name' );
	eq( array(), AITP_Home_Logic::parse_prices( AITP_Home_Logic::old_default_prices() )['errors'] );
	eq( false, AITP_Home_Logic::old_default_prices() === AITP_Home_Logic::default_prices() );
	eq( null, AITP_Home_Logic::price_for( 'gpt-unknown', $p['prices'] ) );
} );

test( 'costs: thinking billed as output, month total, rough range', function () {
	eq( 4.5, AITP_Home_Logic::cost( array( 'input' => 1000000, 'output' => 500000, 'thinking' => 500000 ), array( 0.5, 4.0 ) ) );
	$all = array(
		'2026-11-30' => array( 'fr_FR' => array( 'input' => 999, 'output' => 999 ) ),
		'2026-12-01' => array( 'fr_FR' => array( 'input' => 10, 'output' => 5, 'thinking' => 1, 'requests' => 1 ), 'ja' => array( 'input' => 20, 'output' => 7, 'requests' => 2 ) ),
		'2026-12-19' => array( 'ar' => array( 'input' => 3, 'output' => 1, 'requests' => 1 ) ),
	);
	eq( array( 'input' => 33, 'output' => 13, 'thinking' => 1, 'requests' => 4 ), AITP_Home_Logic::month_usage( $all, '2026-12' ) );
	list( $lo, $hi ) = AITP_Home_Logic::estimate_cost( 1000000, array( 0.75, 3.75 ) );
	ok( $lo > 0 && $hi > $lo * 2, 'a range, not one number' );
	eq( array( 0.0, 0.0 ), AITP_Home_Logic::estimate_cost( -5, array( 1, 1 ) ) );
} );

test( 'dollars and durations in plain form', function () {
	eq( '0', AITP_Home_Logic::usd( 0 ) );
	eq( '< 0.01', AITP_Home_Logic::usd( 0.004 ) );
	eq( '0.42', AITP_Home_Logic::usd( 0.4249 ) );
	eq( '12.5', AITP_Home_Logic::usd( 12.46 ) );
	eq( '1,235', AITP_Home_Logic::usd( 1234.7 ) );
	eq( array( 1, 'minutes' ), AITP_Home_Logic::duration( 0.001 ) );
	eq( array( 45, 'minutes' ), AITP_Home_Logic::duration( 0.74 ) );
	eq( array( 3, 'hours' ), AITP_Home_Logic::duration( 2.2 ) );
	eq( array( 2, 'days' ), AITP_Home_Logic::duration( 40 ) );
} );

test( 'CDN in front of the site, from response headers', function () {
	eq( 'Cloudflare', AITP_Home_Logic::cdn_name( array( 'Server' => 'cloudflare', 'CF-RAY' => '8a1-LAX' ) ) );
	eq( 'Amazon CloudFront', AITP_Home_Logic::cdn_name( array( 'Via' => '1.1 abc.cloudfront.net (CloudFront)' ) ) );
	eq( 'Fastly', AITP_Home_Logic::cdn_name( array( 'x-served-by' => 'cache-lax123-LAX' ) ) );
	eq( 'QUIC.cloud', AITP_Home_Logic::cdn_name( array( 'x-qc-pop' => array( 'NA-US-LAX-12' ) ) ) );
	eq( 'Tencent EdgeOne', AITP_Home_Logic::cdn_name( array( 'EO-Cache-Status' => 'HIT' ) ) );
	eq( '', AITP_Home_Logic::cdn_name( array( 'Server' => 'nginx', 'X-Powered-By' => 'PHP/8.2', 'x-served-by' => 'web-1' ) ), 'a plain server is no CDN' );
} );

test( 'spreadsheet cells are never formulas', function () {
	eq( "'=HYPERLINK(1)", AITP_Home_Logic::csv_cell( '=HYPERLINK(1)' ) );
	eq( "'+1", AITP_Home_Logic::csv_cell( '+1' ) );
	eq( "'@x", AITP_Home_Logic::csv_cell( '@x' ) );
	eq( 'Bonjour', AITP_Home_Logic::csv_cell( 'Bonjour' ) );
	eq( '', AITP_Home_Logic::csv_cell( '' ) );
} );

test( 'home model drop-down: choices, the recommended one is the preset, prices known', function () {
	$c = AITP_Home_Logic::model_choices();
	$p = AITP_Provider_OpenAI::presets();
	$prices = AITP_Home_Logic::parse_prices( AITP_Home_Logic::default_prices() )['prices'];
	foreach ( $c as $service => $list ) {
		eq( 'recommended', reset( $list ), $service . ': recommended first' );
		eq( 1, count( array_keys( $list, 'recommended', true ) ), $service . ': one recommended' );
		$first = (string) key( $list );
		eq( $service === 'gemini' ? 'gemini-3.8-flash' : (string) $p[ $service ]['model'], $first, $service . ': same as the preset' );
		foreach ( $list as $m => $tag ) {
			eq( $m, AITP_Home_Logic::clean_model( $m ), $m . ' is a valid name' );
			if ( $service !== 'hunyuan' ) {
				eq( true, AITP_Home_Logic::price_for( $m, $prices ) !== null, $m . ': price known' );
			}
		}
	}
	preg_match( "~const GEMINI_MODEL = '([^']+)'~", (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/wp/class-aitp-settings.php' ), $m );
	eq( (string) key( $c['gemini'] ), $m[1], 'Gemini: same as AITP_Settings::GEMINI_MODEL' );
} );

test( 'home model drop-down: what was picked or typed', function () {
	eq( 'gpt-6-luna', AITP_Home_Logic::picked_model( 'openai', 'gpt-6-luna', '' ) );
	eq( '', AITP_Home_Logic::picked_model( 'deepseek', 'gpt-6-luna', '' ), 'a model of another service: nothing picked' );
	eq( 'my-model:free', AITP_Home_Logic::picked_model( 'openrouter', 'own', '  my-model:free ' ) );
	eq( null, AITP_Home_Logic::picked_model( 'gemini', 'own', '' ), 'own without a name' );
	eq( null, AITP_Home_Logic::picked_model( 'gemini', 'own', 'gpt 6; drop' ), 'own with spaces' );
	eq( '', AITP_Home_Logic::clean_model( str_repeat( 'a', 121 ) ) );
	eq( '', AITP_Home_Logic::clean_model( array( 'x' ) ) );
	$p   = AITP_Provider_OpenAI::presets();
	$ds  = array( 'provider' => 'openai', 'preset' => 'deepseek', 'base_url' => '', 'model' => 'deepseek-chat' );
	eq( 'deepseek-v4-pro', AITP_Home_Logic::service_settings( 'deepseek', $ds, array( 'model' => 'deepseek-v4-pro' ), $p, 'x' )['model'], 'picked model wins over the kept one' );
	eq( 'gemini-4-neon', AITP_Home_Logic::service_settings( 'gemini', $ds, array( 'model' => 'gemini-4-neon' ), $p, 'gemini-3.8-flash' )['model'] );
	eq( 'gpt-6.1-terra', AITP_Home_Logic::service_settings( 'openai', $ds, array( 'model' => 'bad name!' ), $p, 'x' )['model'], 'an unusable name: the recommended one' );
	eq( 'm1', AITP_Home_Logic::service_settings( 'custom', $ds, array( 'base_url' => 'https://r.example/v1', 'model' => 'm1' ), $p, 'x' )['model'], 'custom unchanged' );
} );

test( 'home model drop-down: price against the recommended one', function () {
	eq( 'deepseek-v4.1-flash', AITP_Home_Logic::model_short( 'deepseek/deepseek-v4.1-flash' ) );
	eq( 'gpt-6-luna', AITP_Home_Logic::model_short( 'gpt-6-luna' ) );
	foreach ( AITP_Home_Logic::model_choices() as $list ) {
		foreach ( array_keys( $list ) as $m ) {
			eq( true, strlen( AITP_Home_Logic::model_short( $m ) ) <= 23, $m . ': fits a closed drop-down on a phone' );
		}
	}
	eq( array( 'accurate', 2 ), AITP_Home_Logic::model_tag( 'accurate', array( 3.0, 15.0 ), array( 1.5, 7.5 ) ) );
	eq( array( 'cheapest', 3 ), AITP_Home_Logic::model_tag( 'cheapest', array( 0.3, 2.5 ), array( 1.5, 7.5 ) ) );
	eq( array( 'cheapest', 0 ), AITP_Home_Logic::model_tag( 'cheapest', array( 1.2, 6.0 ), array( 1.5, 7.5 ) ), 'not much cheaper: no figure' );
	eq( array( 'accurate', 0 ), AITP_Home_Logic::model_tag( 'accurate', null, array( 1.5, 7.5 ) ), 'price unknown' );
	eq( array( 'recommended', 0 ), AITP_Home_Logic::model_tag( 'recommended', array( 1.5, 7.5 ), array( 1.5, 7.5 ) ) );
} );

test( 'admin script and style can be printed inside the page', function () {
	$dir = dirname( __DIR__, 2 ) . '/admin/assets/';
	eq( 0, preg_match( '~</(script|style)~i', (string) file_get_contents( $dir . 'admin.js' ) . file_get_contents( $dir . 'admin.css' ) ), 'nothing that would end the tag early' );
	eq( 0, preg_match( '~url\(|@import~i', (string) file_get_contents( $dir . 'admin.css' ) ), 'no address relative to the style file' );
	eq( true, filesize( $dir . 'admin.js' ) <= 20480, 'script at most 20 KB' );
} );

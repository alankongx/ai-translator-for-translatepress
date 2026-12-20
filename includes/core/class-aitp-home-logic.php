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

	/* -------------------------------------------------------------------------------------
	 * Step 1: the AI service and the test.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Connection settings for a service chosen in the home page's drop-down. Switching to another
	 * service always empties the address (D08) and takes that service's recommended model; address
	 * and model are kept when the service stays the same (they may have been set in all settings).
	 *
	 * @param string $service      gemini | a preset key of the OpenAI-compatible provider | custom.
	 * @param array  $old          Current settings.
	 * @param array  $fields       base_url, model (only used for custom).
	 * @param array  $presets      AITP_Provider_OpenAI::presets().
	 * @param string $gemini_model Recommended Gemini model.
	 * @return array{provider:string,preset:string,base_url:string,model:string}|null Null: unknown service.
	 */
	public static function service_settings( $service, array $old, array $fields, array $presets, $gemini_model ) {
		$old_service = self::service_of( $old );
		if ( $service === 'gemini' ) {
			$keep = $old_service === 'gemini' && stripos( (string) $old['model'], 'gemini' ) !== false;
			return array(
				'provider' => 'gemini',
				'preset'   => isset( $old['preset'] ) ? (string) $old['preset'] : 'openai',
				'base_url' => $old_service === 'gemini' && isset( $old['base_url'] ) ? (string) $old['base_url'] : '',
				'model'    => $keep ? (string) $old['model'] : (string) $gemini_model,
			);
		}
		if ( ! isset( $presets[ $service ] ) ) {
			return null;
		}
		if ( $service === 'custom' ) {
			return array(
				'provider' => 'openai',
				'preset'   => 'custom',
				'base_url' => trim( (string) ( isset( $fields['base_url'] ) ? $fields['base_url'] : '' ) ),
				'model'    => trim( (string) ( isset( $fields['model'] ) ? $fields['model'] : '' ) ),
			);
		}
		$keep = $old_service === $service && trim( (string) $old['model'] ) !== '';
		return array(
			'provider' => 'openai',
			'preset'   => $service,
			'base_url' => $old_service === $service && isset( $old['base_url'] ) ? (string) $old['base_url'] : '',
			'model'    => $keep ? (string) $old['model'] : (string) $presets[ $service ]['model'],
		);
	}

	/**
	 * @param array $s Settings.
	 * @return string gemini | preset key.
	 */
	public static function service_of( array $s ) {
		if ( ! isset( $s['provider'] ) || $s['provider'] !== 'openai' ) {
			return 'gemini';
		}
		return isset( $s['preset'] ) && $s['preset'] !== '' ? (string) $s['preset'] : 'custom';
	}

	/**
	 * Identifies the connection a test was made with: a test only counts for exactly these
	 * settings (D07). Never contains the key itself.
	 *
	 * @param array  $s        Settings.
	 * @param string $base_url Address actually used.
	 * @param string $key_id   Something that changes with the key (its stored, encrypted form).
	 * @return string
	 */
	public static function fingerprint( array $s, $base_url, $key_id ) {
		$parts = array( self::service_of( $s ), (string) $base_url, (string) $s['model'], (string) $s['thinking'], (string) $s['structured'], hash( 'sha256', (string) $key_id ) );
		return substr( hash( 'sha256', implode( '|', $parts ) ), 0, 20 );
	}

	/**
	 * What the stored test says about the current settings and languages.
	 *
	 * @param mixed    $record    {fp, results: {lang: {ok, ...}}}.
	 * @param string   $fp        Current fingerprint.
	 * @param string[] $languages Languages to translate into now.
	 * @return array{tested:bool,ok:bool,passed:string[],failed:string[],untested:string[]}
	 */
	public static function test_state( $record, $fp, array $languages ) {
		$out = array( 'tested' => false, 'ok' => false, 'passed' => array(), 'failed' => array(), 'untested' => array() );
		$res = is_array( $record ) && isset( $record['fp'], $record['results'] ) && $record['fp'] === $fp && is_array( $record['results'] ) ? $record['results'] : array();
		foreach ( $languages as $l ) {
			if ( ! isset( $res[ $l ] ) ) {
				$out['untested'][] = $l;
			} elseif ( ! empty( $res[ $l ]['ok'] ) ) {
				$out['passed'][] = $l;
			} else {
				$out['failed'][] = $l;
			}
		}
		$out['tested'] = (bool) ( $out['passed'] || $out['failed'] );
		$out['ok']     = $languages && ! $out['failed'] && ! $out['untested'];
		return $out;
	}

	/**
	 * One neutral test sentence in the site's language (D05, D22). No numbers, names or claims, so
	 * a correct answer always passes the checks. Other languages: English, sent as English.
	 *
	 * @param string $source_locale Site language (TranslatePress default language).
	 * @return array{src:string,text:string}
	 */
	public static function test_sentence( $source_locale ) {
		$s    = array(
			'en' => 'Thank you for your message. We will reply as soon as possible.',
			'zh' => '感谢您的留言，我们会尽快回复。',
			'es' => 'Gracias por su mensaje. Le responderemos lo antes posible.',
			'fr' => 'Merci pour votre message. Nous vous répondrons dès que possible.',
			'de' => 'Vielen Dank für Ihre Nachricht. Wir antworten so schnell wie möglich.',
			'ja' => 'お問い合わせありがとうございます。できるだけ早くご返信いたします。',
			'pt' => 'Obrigado pela sua mensagem. Responderemos o mais rápido possível.',
			'it' => 'Grazie per il tuo messaggio. Ti risponderemo il prima possibile.',
			'ru' => 'Спасибо за ваше сообщение. Мы ответим как можно скорее.',
			'ko' => '메시지를 보내 주셔서 감사합니다. 최대한 빨리 답변드리겠습니다.',
		);
		$base = strtolower( substr( (string) $source_locale, 0, 2 ) );
		if ( isset( $s[ $base ] ) ) {
			return array( 'src' => (string) $source_locale, 'text' => $s[ $base ] );
		}
		return array( 'src' => 'en_US', 'text' => $s['en'] );
	}

	/**
	 * Why a test failed, as one of a few plain cases.
	 *
	 * @param string $reason Stop reason, breaker reason or failure code.
	 * @return string key | balance | model | busy | network | server | other
	 */
	public static function test_problem( $reason ) {
		$map = array(
			'auth'          => 'key',
			'billing'       => 'balance',
			'not_found'     => 'model',
			'bad_request'   => 'model',
			'rate_limit'    => 'busy',
			'quota_daily'   => 'busy',
			'network'       => 'network',
			'timeout'       => 'network',
			'deferred'      => 'network',
			'server'        => 'server',
			'not_configured' => 'key',
		);
		return isset( $map[ $reason ] ) ? $map[ $reason ] : 'other';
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

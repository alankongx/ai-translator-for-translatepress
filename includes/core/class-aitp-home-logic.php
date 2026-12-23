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
			'month_cap'       => false, // The owner's monthly spending limit reached.
			'cap_unpriced'    => false, // A limit is set, but the model's price is not in the list.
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
		if ( $in_use && $f['month_cap'] ) {
			$out[] = 'month_cap';
		} elseif ( $in_use && $f['cap_unpriced'] ) {
			$out[] = 'cap_unpriced';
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
		// A model picked in the form (its drop-down, or typed in); otherwise as before.
		$picked = $service === 'custom' ? '' : self::clean_model( isset( $fields['model'] ) ? $fields['model'] : '' );
		if ( $service === 'gemini' ) {
			$keep = $old_service === 'gemini' && stripos( (string) $old['model'], 'gemini' ) !== false;
			return array(
				'provider' => 'gemini',
				'preset'   => isset( $old['preset'] ) ? (string) $old['preset'] : 'openai',
				'base_url' => $old_service === 'gemini' && isset( $old['base_url'] ) ? (string) $old['base_url'] : '',
				'model'    => $picked !== '' ? $picked : ( $keep ? (string) $old['model'] : (string) $gemini_model ),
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
			'model'    => $picked !== '' ? $picked : ( $keep ? (string) $old['model'] : (string) $presets[ $service ]['model'] ),
		);
	}

	/**
	 * Models offered in the home page's drop-down, per service: model => recommended | cheapest |
	 * accurate. The first is the recommended one and the same as the service's preset (unit test).
	 * Checked on the providers' own pages 2026-12-21; "Another model" lets the owner type any other.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function model_choices() {
		return array(
			'gemini'     => array( 'gemini-3.8-flash' => 'recommended', 'gemini-3.5-flash-lite' => 'cheapest', 'gemini-4-neon' => 'accurate' ),
			'openai'     => array( 'gpt-6.1-terra' => 'recommended', 'gpt-6-luna' => 'cheapest', 'gpt-6.2-sol' => 'accurate' ),
			'deepseek'   => array( 'deepseek-flash' => 'recommended', 'deepseek-v4-pro' => 'accurate' ),
			'zhipu'      => array( 'glm-5.3-flash' => 'recommended', 'glm-5.4' => 'accurate' ),
			'openrouter' => array( 'google/gemini-3.8-flash' => 'recommended', 'deepseek/deepseek-v4.1-flash' => 'cheapest' ),
			'hunyuan'    => array( 'hunyuan-turbos-latest' => 'recommended' ),
		);
	}

	/**
	 * A model name as typed: letters, digits and . _ - / : @ +, at most 120 characters.
	 *
	 * @param mixed $m Input.
	 * @return string The name, or '' when it is not one.
	 */
	public static function clean_model( $m ) {
		$m = trim( is_scalar( $m ) ? (string) $m : '' );
		return strlen( $m ) <= 120 && preg_match( '~^[A-Za-z0-9][A-Za-z0-9._:/@+-]*$~', $m ) ? $m : '';
	}

	/**
	 * The model chosen in the form: one of the service's choices, or the one typed in ("own").
	 *
	 * @param string $service Service key.
	 * @param string $pick    Option value: a model of model_choices(), or "own".
	 * @param string $own     The typed model name.
	 * @return string|null The model; '' nothing picked (keep as before); null "own" without a usable name.
	 */
	public static function picked_model( $service, $pick, $own ) {
		$pick = (string) $pick;
		if ( $pick === 'own' ) {
			$m = self::clean_model( $own );
			return $m !== '' ? $m : null;
		}
		$c = self::model_choices();
		return isset( $c[ $service ][ $pick ] ) ? $pick : '';
	}

	/**
	 * @param string $m Model, for OpenRouter "maker/model".
	 * @return string The name shown in the drop-down, without the maker.
	 */
	public static function model_short( $m ) {
		return (string) substr( (string) strrchr( '/' . $m, '/' ), 1 );
	}

	/**
	 * How a model is described in the drop-down, against the recommended one's price.
	 *
	 * @param string $tag    recommended | cheapest | accurate.
	 * @param float[]|null $price       [input, output] of this model.
	 * @param float[]|null $recommended [input, output] of the recommended model.
	 * @return array{0:string,1:int} Kind, and how many times (accurate) or what fraction 1/n (cheapest) the price is; 0 unknown.
	 */
	public static function model_tag( $tag, $price, $recommended ) {
		$n = 0;
		if ( $price && $recommended && ( $price[0] + $price[1] ) > 0 && ( $recommended[0] + $recommended[1] ) > 0 ) {
			$r = ( $price[0] + $price[1] ) / ( $recommended[0] + $recommended[1] );
			$n = $tag === 'cheapest' ? (int) round( 1 / $r ) : (int) round( $r );
			$n = $n >= 2 ? $n : 0;
		}
		return array( $tag, $tag === 'recommended' ? 0 : $n );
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

	/* -------------------------------------------------------------------------------------
	 * Pre-launch check (D01) and right-to-left languages (E07).
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param string $code TranslatePress / WordPress language code.
	 * @return bool Written right to left.
	 */
	public static function is_rtl( $code ) {
		$base = strtolower( (string) strtok( (string) $code, '_-' ) );
		return in_array( $base, array( 'ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'yi', 'ckb', 'dv', 'azb', 'haz' ), true );
	}

	/**
	 * Direction a page's <html> tag declares.
	 *
	 * @param string $html Page or just its <html> tag.
	 * @return string rtl | ltr | '' (no tag found) | none (tag without dir).
	 */
	public static function html_dir( $html ) {
		if ( ! preg_match( '~<html\b[^>]*>~i', (string) $html, $m ) ) {
			return '';
		}
		if ( preg_match( '~\sdir\s*=\s*(["\']?)(rtl|ltr|auto)\1~i', $m[0], $d ) ) {
			return strtolower( $d[2] );
		}
		return 'none';
	}

	/**
	 * Make the page's <html> tag say dir="rtl" (replaces another direction, adds it if missing).
	 *
	 * @param string $html Page.
	 * @return string
	 */
	public static function force_rtl( $html ) {
		return (string) preg_replace_callback(
			'~<html\b[^>]*>~i',
			function ( $m ) {
				$tag = preg_replace( '~\sdir\s*=\s*(["\']?)[a-z]*\1~i', '', $m[0] );
				return preg_replace( '~^<html\b~i', '<html dir="rtl"', $tag );
			},
			(string) $html,
			1
		);
	}

	/**
	 * What the check says about one right-to-left language.
	 *
	 * @param string $now     html_dir() of the page as visitors see it now.
	 * @param string $without html_dir() with the old translation plugin's page functions removed ('' when not tried).
	 * @return string ok | ltr_now | ltr_after | unknown
	 */
	public static function rtl_verdict( $now, $without ) {
		if ( $now === '' ) {
			return 'unknown';
		}
		if ( $now !== 'rtl' ) {
			return 'ltr_now';
		}
		if ( $without !== '' && $without !== 'rtl' ) {
			return 'ltr_after';
		}
		return 'ok';
	}

	/**
	 * Plain kind of a hook another translation plugin still uses on the site's pages.
	 *
	 * @param string $hook Hook name.
	 * @return string page_code | translated_page | content | mail | other
	 */
	public static function hook_kind( $hook ) {
		$hook = (string) $hook;
		if ( in_array( $hook, array( 'wp_head', 'wp_footer', 'wp_enqueue_scripts', 'wp_print_styles', 'wp_print_scripts', 'wp_body_open', 'body_class', 'style_loader_tag', 'script_loader_tag' ), true ) ) {
			return 'page_code';
		}
		if ( $hook === 'language_attributes' || strpos( $hook, 'trp_' ) === 0 || $hook === 'locale' ) {
			return 'translated_page';
		}
		if ( in_array( $hook, array( 'wp_mail', 'pre_wp_mail', 'phpmailer_init', 'wp_mail_from', 'wp_mail_from_name' ), true ) ) {
			return 'mail';
		}
		if ( in_array( $hook, array( 'the_content', 'the_title', 'the_excerpt', 'widget_text', 'nav_menu_item_title', 'gettext', 'ngettext', 'gettext_with_context' ), true ) ) {
			return 'content';
		}
		return 'other';
	}

	/* -------------------------------------------------------------------------------------
	 * Costs (D12, D15). Prices are USD per million tokens; thinking tokens are billed as output.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Prices of the models in the drop-down (checked on the providers' own pages 2026-12-21; they
	 * are authoritative, the owner can change these in all settings). Where a price changes soon or
	 * by the hour the higher one is used, so estimates are not too low: Gemini 3.8 Flash costs
	 * 0.75 / 3.75 until 2026-12-31, DeepSeek half the peak price off-peak. Zhipu's prices are in
	 * yuan; converted at 7.1.
	 *
	 * @return string One "model = input / output" per line.
	 */
	public static function default_prices() {
		return "gemini-3.8-flash = 1.50 / 7.50\ngemini-3.5-flash-lite = 0.30 / 2.50\ngemini-4-neon = 3.00 / 15.00\ngemini-3.5-flash = 1.50 / 9.00\ngpt-6.1-terra = 1.00 / 5.00\ngpt-6-luna = 0.10 / 0.50\ngpt-6.2-sol = 2.00 / 10.00\ndeepseek-flash = 0.30 / 1.20\ndeepseek-v4-pro = 1.32 / 3.96\ndeepseek-v4.1-flash = 0.13 / 0.59\nglm-5.3-flash = 0.12 / 0.40\nglm-5.4 = 1.13 / 3.95";
	}

	/**
	 * The price list shipped before 0.7.0's final build; a site that still has it unchanged gets the
	 * new one (AITP_Settings::get()).
	 *
	 * @return string
	 */
	public static function old_default_prices() {
		return "gemini-3.8-flash = 0.75 / 3.75\ngemini-3.5-flash = 1.50 / 9.00\ngemini-3.5-flash-lite = 0.30 / 2.50\ndeepseek-flash = 0.15 / 0.60";
	}

	/**
	 * @param string $text One "model = input / output" per line.
	 * @return array{prices:array<string,float[]>,errors:string[]}
	 */
	public static function parse_prices( $text ) {
		$out = array( 'prices' => array(), 'errors' => array() );
		foreach ( preg_split( '~\R~', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( $line === '' || $line[0] === '#' ) {
				continue;
			}
			if ( preg_match( '~^([^=]+?)\s*=\s*\$?\s*([0-9]+(?:\.[0-9]+)?)\s*[/,]\s*\$?\s*([0-9]+(?:\.[0-9]+)?)\s*$~', $line, $m ) ) {
				$out['prices'][ strtolower( trim( $m[1] ) ) ] = array( (float) $m[2], (float) $m[3] );
			} else {
				$out['errors'][] = $line;
			}
		}
		return $out;
	}

	/**
	 * @param string $model  Model in use (OpenRouter names like google/gemini-3.8-flash match too).
	 * @param array  $prices parse_prices()['prices'].
	 * @return float[]|null [input, output] per million tokens, or null when unknown.
	 */
	public static function price_for( $model, array $prices ) {
		$model = strtolower( trim( (string) $model ) );
		if ( isset( $prices[ $model ] ) ) {
			return $prices[ $model ];
		}
		$base = substr( (string) strrchr( '/' . $model, '/' ), 1 );
		return isset( $prices[ $base ] ) ? $prices[ $base ] : null;
	}

	/**
	 * @param array   $usage {input, output, thinking}.
	 * @param float[] $price [input, output].
	 * @return float USD.
	 */
	public static function cost( array $usage, array $price ) {
		$in  = isset( $usage['input'] ) ? (int) $usage['input'] : 0;
		$out = ( isset( $usage['output'] ) ? (int) $usage['output'] : 0 ) + ( isset( $usage['thinking'] ) ? (int) $usage['thinking'] : 0 );
		return ( $in * $price[0] + $out * $price[1] ) / 1000000;
	}

	/**
	 * Rough cost of translating text that has not been translated yet, as a range: per source
	 * byte about 0.25 to 0.55 input tokens (the text plus the instructions sent with every
	 * request) and 0.2 to 0.5 output tokens (languages differ a lot).
	 *
	 * A repair translates rows scattered over many pages, so its requests are small and the
	 * instructions (about 560 tokens a request) weigh more than the text: one request for 5
	 * rows at best, nearly one for each at worst (hosted test site: 24 requests for 77 rows).
	 *
	 * @param int     $bytes     Source bytes still to translate.
	 * @param float[] $price     [input, output].
	 * @param int     $scattered Rows of a repair; 0 for whole pages.
	 * @return float[] [low, high] USD.
	 */
	public static function estimate_cost( $bytes, array $price, $scattered = 0 ) {
		$bytes = max( 0, (int) $bytes );
		$extra = 560 * max( 0, (int) $scattered );
		$low   = ( ( $bytes * 0.25 + $extra * 0.2 ) * $price[0] + $bytes * 0.2 * $price[1] ) / 1000000;
		$high  = ( ( $bytes * 0.55 + $extra * 0.8 ) * $price[0] + $bytes * 0.5 * $price[1] ) / 1000000;
		return array( $low, $high );
	}

	/**
	 * Dollars for the home page: two decimals, more for small amounts, "< 0.01" below a cent.
	 *
	 * @param float $usd Amount.
	 * @return string
	 */
	public static function usd( $usd ) {
		$usd = (float) $usd;
		if ( $usd <= 0 ) {
			return '0';
		}
		if ( $usd < 0.01 ) {
			return '< 0.01';
		}
		return number_format( $usd, $usd < 10 ? 2 : ( $usd < 1000 ? 1 : 0 ), '.', ',' );
	}

	/**
	 * Hours in the largest whole unit the home page uses.
	 *
	 * @param float $hours Hours.
	 * @return array{0:int,1:string} [amount, minutes|hours|days].
	 */
	public static function duration( $hours ) {
		$hours = max( 0, (float) $hours );
		if ( $hours < 1 ) {
			return array( max( 1, (int) ceil( $hours * 60 ) ), 'minutes' );
		}
		if ( $hours < 36 ) {
			return array( (int) ceil( $hours ), 'hours' );
		}
		return array( (int) ceil( $hours / 24 ), 'days' );
	}

	/**
	 * The CDN in front of the site, from the response headers of one of its pages.
	 *
	 * @param array $headers Header name => value (or list of values), any case.
	 * @return string Name, or '' when no CDN is recognised.
	 */
	public static function cdn_name( array $headers ) {
		$h = array();
		foreach ( $headers as $k => $v ) {
			$h[ strtolower( (string) $k ) ] = strtolower( is_array( $v ) ? implode( ' ', array_map( 'strval', $v ) ) : (string) $v );
		}
		$has    = function ( $k ) use ( $h ) {
			return isset( $h[ $k ] );
		};
		$server = isset( $h['server'] ) ? $h['server'] : '';
		$via    = isset( $h['via'] ) ? $h['via'] : '';
		if ( $has( 'cf-ray' ) || $has( 'cf-cache-status' ) || strpos( $server, 'cloudflare' ) !== false ) {
			return 'Cloudflare';
		}
		if ( $has( 'x-amz-cf-id' ) || strpos( $via, 'cloudfront' ) !== false ) {
			return 'Amazon CloudFront';
		}
		if ( $has( 'x-fastly-request-id' ) || ( isset( $h['x-served-by'] ) && strpos( $h['x-served-by'], 'cache-' ) === 0 ) ) {
			return 'Fastly';
		}
		if ( $has( 'x-akamai-transformed' ) || $has( 'akamai-grn' ) || strpos( $server, 'akamai' ) !== false ) {
			return 'Akamai';
		}
		if ( $has( 'x-sucuri-id' ) || $has( 'x-sucuri-cache' ) ) {
			return 'Sucuri';
		}
		if ( strpos( $server, 'bunnycdn' ) !== false || $has( 'cdn-pullzone' ) ) {
			return 'Bunny CDN';
		}
		if ( $has( 'x-qc-cache' ) || $has( 'x-qc-pop' ) ) {
			return 'QUIC.cloud';
		}
		if ( $has( 'eo-cache-status' ) || $has( 'eo-log-uuid' ) ) {
			return 'Tencent EdgeOne';
		}
		if ( $has( 'ali-swift-global-savetime' ) || $has( 'eagleid' ) ) {
			return 'Alibaba Cloud CDN';
		}
		return '';
	}

	/**
	 * Whether a host is this machine or in a private network, judged by its spelling only (no DNS).
	 *
	 * @param string $host Host name or IP address ("[::1]" too).
	 * @return bool
	 */
	public static function is_private_host( $host ) {
		$h = strtolower( trim( (string) $host, "[]. \t" ) );
		if ( $h === '' ) {
			return false;
		}
		if ( filter_var( $h, FILTER_VALIDATE_IP ) ) {
			return ! filter_var( $h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return strpos( $h, '.' ) === false || (bool) preg_match( '~\.(?:localhost|local|lan|internal|intranet|home|corp|home\.arpa)$~', $h );
	}

	/**
	 * A spreadsheet cell that is never run as a formula.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public static function csv_cell( $v ) {
		$v = (string) $v;
		return $v !== '' && strpos( "=+-@\t\r", $v[0] ) !== false ? "'" . $v : $v;
	}

	/**
	 * Keys that differ between what was written and what was read back (switching back, D02).
	 *
	 * @param array $want Written.
	 * @param array $now  Read back.
	 * @return string[] Key names.
	 */
	public static function changed_keys( array $want, array $now ) {
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $want ), array_keys( $now ) ) ) as $k ) {
			if ( ! array_key_exists( $k, $want ) || ! array_key_exists( $k, $now ) || $want[ $k ] !== $now[ $k ] ) {
				$out[] = (string) $k;
			}
		}
		return $out;
	}

	/**
	 * @param array $items id => {level: ok|warn|red}.
	 * @return array{red:int,warn:int,ok:int}
	 */
	public static function check_counts( array $items ) {
		$out = array( 'red' => 0, 'warn' => 0, 'ok' => 0 );
		foreach ( $items as $it ) {
			$l = isset( $it['level'] ) ? $it['level'] : 'ok';
			if ( isset( $out[ $l ] ) ) {
				$out[ $l ]++;
			}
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

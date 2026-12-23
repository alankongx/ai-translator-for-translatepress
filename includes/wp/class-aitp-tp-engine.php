<?php
/**
 * TranslatePress machine translation engine "AI Translator".
 *
 * TranslatePress saves exactly the keys this engine returns (status "machine translated") and
 * leaves every other string untranslated, to be retried on a later page view. The engine
 * therefore returns only translations that passed validation.
 *
 * Loaded only when TRP_Machine_Translator exists.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AITP_TP_Engine extends TRP_Machine_Translator {

	const ENGINE = 'aitp';

	/** Seconds the single texts may use on a page view before the page text had its turn. */
	const FEW_SECONDS = 3;

	/** Calls with more texts than this are never held back. */
	const FEW = 10;

	/** @var float Seconds used by single texts so far on this page view. */
	private static $few_spent = 0.0;

	/**
	 * @param array       $new_strings          key => decoded string (keys preserved).
	 * @param string      $target_language_code TranslatePress language code, e.g. es_MX.
	 * @param string|null $source_language_code Source language code.
	 * @return array key => translation (only validated translations).
	 */
	public function translate_array( $new_strings, $target_language_code, $source_language_code = null ) {
		if ( $source_language_code === null ) {
			$source_language_code = isset( $this->settings['default-language'] ) ? $this->settings['default-language'] : '';
		}
		if ( empty( $new_strings ) || ! is_array( $new_strings ) || ! $this->verify_request_parameters( $target_language_code, $source_language_code ) ) {
			return array();
		}
		$translator = AITP_Plugin::instance()->translator( $this->machine_translator_logger );
		if ( ! $translator ) {
			/**
			 * The engine was asked to translate but has no usable key or model (for example the
			 * key cannot be decrypted after a move to another server).
			 *
			 * @param string $reason Always 'not_configured'.
			 */
			do_action( 'aitp_engine_unavailable', 'not_configured' );
			return array();
		}

		// Language codes the plugin's table does not know (e.g. "bel", "fil") but TranslatePress
		// maps to an ISO code that it does: treat them as that language.
		foreach ( array( $source_language_code, $target_language_code ) as $code ) {
			if ( isset( $this->machine_translation_codes[ $code ] ) ) {
				AITP_Languages::alias( $code, $this->machine_translation_codes[ $code ] );
			}
		}

		// The address, the page title and each text of the structured data come one by one before
		// the page text, and TranslatePress (3.3.5+) stops translating a page after 10 seconds in
		// all. On a page with a few questions and answers in its structured data they used up the
		// time, and the visitor got the whole page text untranslated (hosted test site,
		// 2026-12-22: 5 requests, 13 s, not one line of the text). So once they used FEW_SECONDS
		// together, no further one starts until the page text had its turn.
		$few = ! AITP_Plugin::$page_text && count( $new_strings ) <= self::FEW && AITP_Plugin::visitor_waits();
		if ( $few && self::$few_spent >= self::FEW_SECONDS ) {
			return array(); // These stay untranslated until the next view.
		}
		$began    = microtime( true );
		$lock     = method_exists( $this, 'get_machine_translation_lock_timeout' ) ? (int) $this->get_machine_translation_lock_timeout() : 60;
		$budget   = AITP_Plugin::instance()->time_budget( $lock );
		$names    = array(
			'source' => $this->english_name( $source_language_code ),
			'target' => $this->english_name( $target_language_code ),
		);
		$result   = $translator->translate( $new_strings, $source_language_code, $target_language_code, microtime( true ) + $budget, $names );
		if ( $few ) {
			self::$few_spent += microtime( true ) - $began;
		}

		/**
		 * Fires after a batch was processed (for monitoring).
		 *
		 * @param array  $result Translations, failed (key => reason), flagged, stats.
		 * @param string $target Target language code.
		 */
		do_action( 'aitp_translated_batch', $result, $target_language_code );

		AITP_Journal::translated( $target_language_code ); // The page-text save that follows is recorded by row (AITP_Journal::on_save()).

		return $result['translations'];
	}

	/**
	 * @param string $code TranslatePress language code.
	 * @return string|null
	 */
	private function english_name( $code ) {
		if ( $this->trp_languages && method_exists( $this->trp_languages, 'get_language_names' ) ) {
			$names = $this->trp_languages->get_language_names( array( $code ), 'english_name' );
			if ( is_array( $names ) && ! empty( $names[ $code ] ) ) {
				return (string) $names[ $code ];
			}
		}
		return null;
	}

	/** @return int Strings per call; one call can run several API requests in parallel. */
	public function get_chunk_size() {
		$s = AITP_Settings::get();
		return (int) $s['chunk_size'];
	}

	/**
	 * TranslatePress only checks that a key exists; the real key never leaves this plugin.
	 *
	 * @return string|false
	 */
	public function get_api_key() {
		return AITP_Settings::is_configured() ? 'aitp-configured' : false;
	}

	/** @return array{message:string,error:bool} */
	public function check_api_key_validity() {
		if ( AITP_Settings::is_configured() ) {
			return array(
				'message' => '',
				'error'   => false,
			);
		}
		return array(
			'message' => __( 'AI Translator is not configured yet: add the API key and model under Settings → AI Translator.', 'ai-translator-for-translatepress' ),
			'error'   => true,
		);
	}

	/** @return array Language models handle any language; report the site's languages as supported. */
	public function get_supported_languages() {
		$codes = array_values( (array) $this->machine_translation_codes );
		return array_values( array_unique( array_merge( AITP_Languages::base_codes(), $codes ) ) );
	}

	/**
	 * @param array $languages TranslatePress language codes.
	 * @return array
	 */
	public function get_engine_specific_language_codes( $languages ) {
		$out = array();
		foreach ( (array) $languages as $l ) {
			$out[] = isset( $this->machine_translation_codes[ $l ] ) ? $this->machine_translation_codes[ $l ] : $l;
		}
		return $out;
	}

	/**
	 * TranslatePress' "Test API" button (D04): translates one sentence into the first language,
	 * and fails with the reason in plain words. TranslatePress prints the request it captured;
	 * nothing is captured here, so the key is never shown.
	 *
	 * @return array|WP_Error
	 */
	public function test_request() {
		global $wp_filter;
		$langs = AITP_Queue::tp_languages();
		if ( ! $langs ) {
			return new WP_Error( 'aitp_test', __( 'Saved. Add a language to translate into in TranslatePress first, then test.', 'ai-translator-for-translatepress' ) );
		}
		$saved = isset( $wp_filter['http_api_debug'] ) ? $wp_filter['http_api_debug'] : null;
		unset( $wp_filter['http_api_debug'] );
		$r = AITP_Connection_Test::run( $langs[0], true );
		if ( $saved !== null ) {
			$wp_filter['http_api_debug'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		if ( ! $r['ok'] ) {
			return new WP_Error( 'aitp_test', AITP_Connection_Test::problem_text( $r['problem'] ) );
		}
		return array(
			'model'       => $r['model'],
			'source'      => $r['source'],
			'translation' => $r['text'],
			'ms'          => $r['ms'],
		);
	}
}

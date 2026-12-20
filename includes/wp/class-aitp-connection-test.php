<?php
/**
 * Connection test of the home page (0.7.0, D05–D07): one short sentence per language to
 * translate into, with the settings as saved. The result is kept with a fingerprint of those
 * settings and stops counting as soon as they change.
 *
 * Also used by TranslatePress' own "Test API" button (D04).
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Connection_Test {

	const OPTION = 'aitp_home_test';

	/** @return string Fingerprint of the connection settings in use. */
	public static function fingerprint() {
		$s   = AITP_Settings::get();
		$key = AITP_Settings::key_from_constant() ? 'const:' . AITP_API_KEY : (string) $s['api_key_enc'];
		return AITP_Home_Logic::fingerprint( $s, AITP_Settings::effective_base_url(), $key );
	}

	/** @return array{fp:string,at:int,results:array} The stored test of the current settings. */
	public static function record() {
		$r  = get_option( self::OPTION, array() );
		$fp = self::fingerprint();
		if ( ! is_array( $r ) || ! isset( $r['fp'] ) || $r['fp'] !== $fp || ! isset( $r['results'] ) || ! is_array( $r['results'] ) ) {
			return array( 'fp' => $fp, 'at' => 0, 'results' => array() );
		}
		return $r;
	}

	/** @return array AITP_Home_Logic::test_state() for now. */
	public static function state() {
		return AITP_Home_Logic::test_state( self::record(), self::fingerprint(), AITP_Queue::tp_languages() );
	}

	/** Forget the stored test. */
	public static function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * Translate the test sentence into one language. Nothing is saved to TranslatePress.
	 *
	 * @param string $lang  Language to translate into.
	 * @param bool   $fresh Detect the service's abilities afresh (first language of a test).
	 * @return array{ok:bool,lang:string,text:string,source:string,ms:int,problem:string,model:string}
	 */
	public static function run( $lang, $fresh = false ) {
		$out      = array( 'ok' => false, 'lang' => (string) $lang, 'text' => '', 'source' => '', 'ms' => 0, 'problem' => '', 'model' => '' );
		$provider = AITP_Settings::provider();
		if ( ! $provider ) {
			$out['problem'] = 'key';
			return self::keep( $out );
		}
		$trp  = get_option( 'trp_settings', array() );
		$site = is_array( $trp ) && isset( $trp['default-language'] ) ? (string) $trp['default-language'] : 'en_US';
		$sent = AITP_Home_Logic::test_sentence( $site );
		if ( $fresh ) {
			AITP_WP_Caps::clear();
		}
		$breaker = new AITP_Circuit_Breaker( new AITP_Memory_State() );
		$t       = new AITP_Translator(
			$provider,
			AITP_Settings::rules(),
			array(
				'transport' => new AITP_WP_Transport(),
				'breaker'   => $breaker,
				'log'       => new AITP_Memory_Log(),
				'caps'      => new AITP_WP_Caps(),
				'usage'     => new AITP_WP_Usage(),
			),
			array_merge( AITP_Settings::translator_options(), array( 'soft_retry' => false ) )
		);
		$start         = microtime( true );
		$r             = $t->translate( array( $sent['text'] ), $sent['src'], (string) $lang, microtime( true ) + 25 );
		$out['ms']     = (int) round( ( microtime( true ) - $start ) * 1000 );
		$out['model']  = $provider->model();
		$out['source'] = $sent['text'];
		if ( count( $r['translations'] ) === 1 ) {
			$out['ok']   = true;
			$out['text'] = (string) reset( $r['translations'] );
			AITP_Plugin::breaker()->reset(); // A paused site works again once the test passes.
		} else {
			$b      = $breaker->state();
			$reason = isset( $r['stats']['stop_reason'] ) ? (string) $r['stats']['stop_reason'] : '';
			if ( $reason === '' || $reason === 'breaker' ) {
				$reason = (string) $b['reason'];
			}
			if ( $reason === '' && $r['failed'] ) {
				$reason = (string) reset( $r['failed'] );
			}
			$out['problem'] = AITP_Home_Logic::test_problem( $reason );
		}
		return self::keep( $out );
	}

	/**
	 * @param array $res Result of run().
	 * @return array
	 */
	private static function keep( array $res ) {
		$rec                           = self::record();
		$rec['at']                     = time();
		$rec['results'][ $res['lang'] ] = array_intersect_key( $res, array_flip( array( 'ok', 'text', 'ms', 'problem', 'model' ) ) );
		update_option( self::OPTION, $rec, false );
		return $res;
	}

	/**
	 * @param string $problem AITP_Home_Logic::test_problem().
	 * @return string What happened and what to do, in plain words.
	 */
	public static function problem_text( $problem ) {
		switch ( $problem ) {
			case 'key':
				return __( 'The key is not right. Copy it again from the service\'s website (without spaces) and save once more.', 'ai-translator-for-translatepress' );
			case 'balance':
				return __( 'The account has no balance or paid use is not switched on. Top up or switch it on at the service\'s website.', 'ai-translator-for-translatepress' );
			case 'model':
				return __( 'The service does not offer the chosen model. Choose the service again, or correct the model name in all settings.', 'ai-translator-for-translatepress' );
			case 'busy':
				return __( 'The service says there were too many requests. Wait a minute and try again.', 'ai-translator-for-translatepress' );
			case 'network':
				return __( 'The service could not be reached in time. Your web host may block it; try again, or ask the host.', 'ai-translator-for-translatepress' );
			case 'server':
				return __( 'The service had an error on its side. Try again in a few minutes.', 'ai-translator-for-translatepress' );
		}
		return __( 'Nothing came back that could be used. The details are in pro tools → Status & log.', 'ai-translator-for-translatepress' );
	}
}

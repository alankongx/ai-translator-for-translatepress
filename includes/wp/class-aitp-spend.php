<?php
/**
 * The monthly spending limit (setting month_cap, US dollars, empty = none).
 *
 * Asked before every round of paid requests of the translator (visitors, backfill queue, auto
 * repair) and of the AI check. When it is reached nothing more is sent this month (UTC);
 * translations already made are shown as before. Page views running at the same moment may
 * still finish the requests they had begun, so the month can end slightly above the limit.
 * The connection test (one sentence per language, on the owner's click) is recorded but not refused.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Spend implements AITP_Spend_Limit {

	/** Source bytes assumed per row of a repair batch, for "is there room for one more batch". */
	const ROW_BYTES = 400;

	/** @return float US dollars a month, 0 = no limit. */
	public static function cap() {
		return (float) AITP_Settings::get()['month_cap'];
	}

	/**
	 * Price of the model in use.
	 *
	 * @return float[]|null [input, output] USD per million tokens; null when it is not in the list.
	 */
	public static function price() {
		$s = AITP_Settings::get();
		return AITP_Home_Logic::price_for( (string) $s['model'], AITP_Home_Logic::parse_prices( (string) $s['prices'] )['prices'] );
	}

	/** @return float[] The model's price, or the dearest known one (the limit must not silently stop working). */
	public static function counting_price() {
		$p = self::price();
		if ( ! $p ) {
			$p = AITP_Spend_Logic::dearest( AITP_Home_Logic::parse_prices( (string) AITP_Settings::get()['prices'] )['prices'] );
		}
		return $p ? $p : AITP_Spend_Logic::dearest( AITP_Home_Logic::parse_prices( AITP_Home_Logic::default_prices() )['prices'] );
	}

	/** @return array Usage records, read past this request's cache. */
	private static function records() {
		wp_cache_delete( AITP_WP_Usage::OPTION, 'options' );
		$all = get_option( AITP_WP_Usage::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/** @return float US dollars this month, for the limit. */
	public static function month() {
		return AITP_Spend_Logic::sum( self::records(), gmdate( 'Y-m' ), self::counting_price() )[0];
	}

	/** @return float|null US dollars this month as shown; null when the price is not known. */
	public static function month_shown() {
		list( $usd, $full ) = AITP_Spend_Logic::sum( self::records(), gmdate( 'Y-m' ), self::price() );
		return $full && ( $usd > 0 || self::price() ) ? $usd : null;
	}

	/** @return float|null US dollars left under the limit this month; null without a limit. */
	public static function left() {
		$cap = self::cap();
		return $cap > 0 ? max( 0.0, $cap - self::month() ) : null;
	}

	/**
	 * Whether the limit leaves no room.
	 *
	 * @param int   $bytes   Source bytes about to be sent (0: only what was spent counts).
	 * @param array $pending Tokens used by this request and not recorded yet.
	 * @return bool
	 */
	public static function reached( $bytes = 0, array $pending = array() ) {
		$cap = self::cap();
		if ( $cap <= 0 ) {
			return false;
		}
		$price = self::counting_price();
		$usd   = self::month() + AITP_Home_Logic::cost( $pending, $price );
		if ( $bytes > 0 ) {
			$usd += AITP_Home_Logic::estimate_cost( $bytes, $price )[1];
		}
		return $usd >= $cap;
	}

	/** @return int Unix time when the limit starts anew. */
	public static function next_month() {
		return AITP_Spend_Logic::next_month( time() );
	}

	/** {@inheritdoc} */
	public function blocked( array $pending = array() ) {
		return self::reached( 0, $pending );
	}
}

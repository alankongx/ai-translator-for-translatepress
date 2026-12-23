<?php
/**
 * Money arithmetic for the monthly spending limit (0.7.0): what the recorded tokens cost, how
 * an entered limit is read, when the next month begins. No WordPress calls.
 *
 * A usage row (one day, one language) holds input, output, thinking, requests; since 0.7.0 also
 * usd (the cost at the price known at that moment) and pin / pout (the tokens that usd covers),
 * so changing the model or a price later does not change what was already spent.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Spend_Logic {

	const FIELDS = array( 'input', 'output', 'thinking', 'requests' );

	/**
	 * Add one call to a usage row.
	 *
	 * @param array        $row   Row so far.
	 * @param array        $usage input, output, thinking, requests.
	 * @param float[]|null $price [input, output] USD per million tokens, null when not known.
	 * @return array
	 */
	public static function add( array $row, array $usage, $price ) {
		foreach ( self::FIELDS as $k ) {
			$row[ $k ] = ( isset( $row[ $k ] ) ? (int) $row[ $k ] : 0 ) + ( isset( $usage[ $k ] ) ? max( 0, (int) $usage[ $k ] ) : 0 );
		}
		if ( $price ) {
			$row['usd']  = round( ( isset( $row['usd'] ) ? (float) $row['usd'] : 0.0 ) + AITP_Home_Logic::cost( $usage, $price ), 6 );
			$row['pin']  = ( isset( $row['pin'] ) ? (int) $row['pin'] : 0 ) + ( isset( $usage['input'] ) ? max( 0, (int) $usage['input'] ) : 0 );
			$row['pout'] = ( isset( $row['pout'] ) ? (int) $row['pout'] : 0 ) + self::out( $usage );
		}
		return $row;
	}

	/**
	 * Tokens of a request that got no answer in time. Most providers finish and charge it all the
	 * same, so the limit counts it: the text sent, and an answer about as long as the texts.
	 *
	 * @param string $sent   Everything sent (instructions and texts).
	 * @param int    $answer Tokens expected back.
	 * @return array{input:int,output:int}
	 */
	public static function unanswered( $sent, $answer ) {
		return array( 'input' => AITP_Text::estimate_tokens( (string) $sent ), 'output' => max( 0, (int) $answer ) );
	}

	/**
	 * Tokens a translation of these texts takes, roughly.
	 *
	 * @param string[] $texts Source texts.
	 * @return int
	 */
	public static function answer_tokens( array $texts ) {
		$n = 0;
		foreach ( $texts as $t ) {
			$n += (int) ceil( 1.3 * AITP_Text::estimate_tokens( (string) $t ) ) + 12;
		}
		return $n;
	}

	/**
	 * What a usage row cost.
	 *
	 * @param array        $row   Row.
	 * @param float[]|null $price Price for tokens recorded without one.
	 * @return array{0:float,1:bool} USD, and whether every token has a price.
	 */
	public static function row_cost( array $row, $price ) {
		$usd  = isset( $row['usd'] ) ? (float) $row['usd'] : 0.0;
		$in   = max( 0, ( isset( $row['input'] ) ? (int) $row['input'] : 0 ) - ( isset( $row['pin'] ) ? (int) $row['pin'] : 0 ) );
		$out  = max( 0, self::out( $row ) - ( isset( $row['pout'] ) ? (int) $row['pout'] : 0 ) );
		$rest = $in + $out;
		if ( $rest && $price ) {
			$usd += ( $in * $price[0] + $out * $price[1] ) / 1000000;
		}
		return array( $usd, ! $rest || (bool) $price );
	}

	/**
	 * Cost of the days that begin with a prefix ("2026-12" = a month, "2026-12-22" = a day).
	 *
	 * @param array        $all    Day => language => row.
	 * @param string       $prefix Y-m or Y-m-d.
	 * @param float[]|null $price  See row_cost().
	 * @param string       $lang   Only this language ('' = all).
	 * @return array{0:float,1:bool} USD, and whether every token has a price.
	 */
	public static function sum( array $all, $prefix, $price, $lang = '' ) {
		$usd  = 0.0;
		$full = true;
		foreach ( $all as $day => $langs ) {
			if ( ! is_array( $langs ) || ( (string) $day !== (string) $prefix && strpos( (string) $day, $prefix . '-' ) !== 0 ) ) {
				continue;
			}
			foreach ( $langs as $l => $row ) {
				if ( ! is_array( $row ) || ( $lang !== '' && (string) $l !== $lang ) ) {
					continue;
				}
				$c    = self::row_cost( $row, $price );
				$usd += $c[0];
				$full = $full && $c[1];
			}
		}
		return array( $usd, $full );
	}

	/**
	 * Totals per language of the days of a month, most requests first.
	 *
	 * @param array        $all   Day => language => row.
	 * @param string       $month Y-m.
	 * @param float[]|null $price See row_cost().
	 * @return array<string,array{input:int,output:int,thinking:int,requests:int,usd:float,full:bool}>
	 */
	public static function by_language( array $all, $month, $price ) {
		$out = array();
		foreach ( $all as $day => $langs ) {
			if ( ! is_array( $langs ) || strpos( (string) $day, $month . '-' ) !== 0 ) {
				continue;
			}
			foreach ( $langs as $l => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( ! isset( $out[ $l ] ) ) {
					$out[ $l ] = array( 'input' => 0, 'output' => 0, 'thinking' => 0, 'requests' => 0, 'usd' => 0.0, 'full' => true );
				}
				foreach ( self::FIELDS as $k ) {
					$out[ $l ][ $k ] += isset( $row[ $k ] ) ? (int) $row[ $k ] : 0;
				}
				$c                  = self::row_cost( $row, $price );
				$out[ $l ]['usd'] += $c[0];
				$out[ $l ]['full'] = $out[ $l ]['full'] && $c[1];
			}
		}
		uasort(
			$out,
			function ( $a, $b ) {
				return $b['requests'] - $a['requests'];
			}
		);
		return $out;
	}

	/**
	 * The price to count with when the model's own is not in the list: the dearest input and the
	 * dearest output of the list, so the limit is reached early rather than never.
	 *
	 * @param array<string,float[]> $prices parse_prices()['prices'].
	 * @return float[]|null
	 */
	public static function dearest( array $prices ) {
		$max = null;
		foreach ( $prices as $p ) {
			$max = $max === null ? array( (float) $p[0], (float) $p[1] ) : array( max( $max[0], (float) $p[0] ), max( $max[1], (float) $p[1] ) );
		}
		return $max;
	}

	/**
	 * A limit as typed: "20", "US$ 20", "12.50", "12,50", "1,000". Empty or 0: no limit.
	 *
	 * @param mixed $v Input.
	 * @return string|null '' no limit, otherwise a number with at most 2 decimals; null not a number.
	 */
	public static function clean_cap( $v ) {
		$v = trim( is_scalar( $v ) ? (string) $v : '' );
		$v = (string) preg_replace( '~^(?:us)?\s*\$\s*|\s*(?:usd|us\$|\$|美元|美金)$~iu', '', $v );
		$v = (string) preg_replace( '~\s+~u', '', $v );
		if ( $v === '' ) {
			return '';
		}
		if ( preg_match( '~^\d{1,3}(?:,\d{3})+(?:\.\d+)?$~', $v ) ) {
			$v = str_replace( ',', '', $v );
		} elseif ( preg_match( '~^\d+,\d{1,2}$~', $v ) ) {
			$v = str_replace( ',', '.', $v );
		}
		if ( ! preg_match( '~^(?:\d+(?:\.\d*)?|\.\d+)$~', $v ) ) {
			return null;
		}
		$n = round( min( 1000000.0, (float) $v ), 2 );
		if ( $n <= 0 ) {
			return (float) $v > 0 ? '0.01' : ''; // A fraction of a cent is a limit, not "none".
		}
		return rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * @param int $now Unix time.
	 * @return int A minute into the next month (UTC, like the usage records).
	 */
	public static function next_month( $now ) {
		return (int) gmmktime( 0, 1, 0, (int) gmdate( 'n', $now ) + 1, 1, (int) gmdate( 'Y', $now ) );
	}

	/** @return int Billed output tokens (thinking is billed as output). */
	private static function out( array $u ) {
		return ( isset( $u['output'] ) ? max( 0, (int) $u['output'] ) : 0 ) + ( isset( $u['thinking'] ) ? max( 0, (int) $u['thinking'] ) : 0 );
	}
}

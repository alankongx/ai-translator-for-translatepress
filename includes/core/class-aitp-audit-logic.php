<?php
/**
 * Pure rules of the audit (no WordPress): judging translations already stored by
 * TranslatePress, spotting one translation shared by unrelated originals, deciding
 * whether a row may be reset or restored, reading import lists and AI verdicts.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Audit_Logic {

	/** Severity: the translation is wrong in a way the checks can prove. */
	const ERROR = 'error';

	/** Severity: probably attached to the wrong original; needs a person or the AI check. */
	const SUSPECT = 'suspect';

	/** Severity: possible meaning change (added claim, glossary); a person decides. */
	const REVIEW = 'review';

	/** Most rows one repair or AI-check action may touch. */
	const MAX_ACTION_ROWS = 1000;

	/** Tiers: certainly wrong (repaired automatically), a person should look, for reference only. */
	const TIER_A   = 'a';
	const TIER_B   = 'b';
	const TIER_REF = 'ref';

	/** Categories of a batch check restored by "roll back only what did not come out well". */
	const BAD_ROWS = array( 'left', 'refused', 'wrong', 'english' );

	/**
	 * Codes that prove a stored translation broken: an error with one of these is certainly wrong.
	 * Checked against 4,220 translations people reviewed on a real site: one false alarm.
	 * Any other code (and any code added later) leaves the row for a person: better to repair
	 * too little than to throw away a good translation.
	 */
	const TIER_A_CODES = array( 'empty', 'untranslated', 'english_residue', 'too_short', 'too_long', 'sentences_missing', 'no_letters', 'protected_term_missing', 'placeholder_mismatch', 'link_changed', 'markup_mismatch', 'markup_unbalanced', 'no_translate_changed', 'foreign_script', 'source_residue', 'wrong_script', 'format_leak', 'control_chars', 'ai_mismatch', 'code_changed', 'lead_lost', 'extra_period', 'date_changed' );

	/** Damage a rule undoes without the AI, each proven by the row itself (see quick_fix()). */
	const QUICK_CODES = array( 'lead_lost', 'extra_period', 'date_changed' );

	/** Codes a page visit cannot repair: always for a person. */
	const TIER_B_FORCE = array( 'structured_broken' );

	/**
	 * Codes that alone are only a hint: rows next to errors; 0.8.5: a text stored in several rows whose
	 * translations differ (the page shows one of them), and a short text the owner's AI is asked to
	 * look at although no rule doubts it.
	 */
	const TIER_REF_CODES = array( 'near_misaligned', 'twin_differs', 'short_unchecked' );

	/**
	 * Tier of a finding.
	 *
	 * @param string   $severity error | suspect | review.
	 * @param string[] $codes    Codes.
	 * @return string a | b | ref
	 */
	public static function tier( $severity, array $codes ) {
		$codes = array_values( array_filter( array_map( 'strval', $codes ), 'strlen' ) );
		if ( $severity === self::ERROR ) {
			if ( array_intersect( $codes, self::TIER_B_FORCE ) ) {
				return self::TIER_B;
			}
			return array_intersect( $codes, self::TIER_A_CODES ) ? self::TIER_A : self::TIER_B;
		}
		if ( $codes && ! array_diff( $codes, self::TIER_REF_CODES ) ) {
			return self::TIER_REF;
		}
		return self::TIER_B;
	}

	/**
	 * The same rule as tier() as an SQL expression over the columns severity and codes
	 * (used to fill the tier of findings stored before it existed).
	 *
	 * @return string
	 */
	public static function tier_sql() {
		$set = function ( array $codes ) {
			return '(' . implode( ' OR ', array_map( function ( $c ) { return "FIND_IN_SET('" . $c . "', codes)"; }, $codes ) ) . ')';
		};
		$ref = "codes IN ('" . implode( "','", self::TIER_REF_CODES ) . "')";
		return "CASE WHEN severity = 'error' AND " . $set( self::TIER_B_FORCE ) . " THEN 'b'"
			. " WHEN severity = 'error' AND " . $set( self::TIER_A_CODES ) . " THEN 'a'"
			. " WHEN severity = 'error' THEN 'b'"
			. " WHEN $ref THEN 'ref' ELSE 'b' END";
	}

	/**
	 * SQL over the column codes: a finding a rule can repair (see quick_fix()).
	 *
	 * @param string $col Column, with its table alias if any.
	 * @return string
	 */
	public static function quick_sql( $col = 'codes' ) {
		return '(' . implode( ' OR ', array_map( function ( $c ) use ( $col ) { return "FIND_IN_SET('" . $c . "', $col)"; }, self::QUICK_CODES ) ) . ')';
	}

	/**
	 * SQL over the column codes: a finding a rule repairs for good, so the AI is not needed
	 * for it (nothing else in it is wrong for sure).
	 *
	 * @param string $col Column, with its table alias if any.
	 * @return string
	 */
	public static function quick_only_sql( $col = 'codes' ) {
		$other = array_diff( self::TIER_A_CODES, self::QUICK_CODES );
		return '(' . self::quick_sql( $col ) . ' AND NOT (' . implode( ' OR ', array_map( function ( $c ) use ( $col ) { return "FIND_IN_SET('" . $c . "', $col)"; }, $other ) ) . '))';
	}

	/**
	 * Judge one stored machine translation.
	 *
	 * @param AITP_Validator $v          Validator with the site's rules.
	 * @param string         $original   Original text (TranslatePress `original`).
	 * @param mixed          $translated Stored translation.
	 * @param array          $si         Source language info.
	 * @param array          $ti         Target language info.
	 * @return array{severity:string,codes:string[],details:array}|null Null when nothing was found.
	 */
	public static function check_row( AITP_Validator $v, $original, $translated, array $si, array $ti ) {
		$original = (string) $original;
		if ( ! is_string( $translated ) || trim( $translated ) === '' ) {
			if ( AITP_Markup::is_markup_only( $original ) ) {
				return null; // Bare tags: TranslatePress keeps nothing of them, and there is nothing to translate.
			}
			return array( 'severity' => self::ERROR, 'codes' => array( 'empty' ), 'details' => array() );
		}
		if ( AITP_Text::is_structured_data( $original ) && self::json( $original ) !== null ) {
			$why = self::structured_problem( $original, $translated );
			return $why === '' ? null : array( 'severity' => self::ERROR, 'codes' => array( 'structured_broken' ), 'details' => array( 'why' => $why ) );
		}
		// Half a tag left over from broken page code: nothing in it to translate.
		if ( AITP_Text::is_tag_fragment( $original ) && AITP_Text::fold( $original ) === AITP_Text::fold( $translated ) ) {
			return null;
		}
		// A date for programs: right only as it was. Nothing else is looked at.
		if ( AITP_Text::is_machine_date( $original ) ) {
			return self::quick_fix( $v, $original, $translated, $si, $ti ) ? array( 'severity' => self::ERROR, 'codes' => array( 'date_changed' ), 'details' => array() ) : null;
		}
		list( $src, $tgt ) = self::as_stored( $original, $translated );
		$res               = $v->check( $src, $tgt, $si, $ti );
		$soft              = array_values( array_diff( $res['soft'], array( AITP_Validator::CONFIRM_IDENTICAL ) ) );
		if ( in_array( 'protected_pattern_missing', $res['hard'], true ) && ( ( AITP_Rules::is_code_only( $src ) && ! self::code_kept( AITP_Markup::text_only( $src ), $tgt ) ) || self::product_code_missing( $res['details'], $tgt ) ) ) {
			$res['hard'][] = 'code_changed';
		}
		// Damage with one known repair (a dropped opening number, a doubled full stop): wrong for sure.
		$quick = self::quick_fix( $v, $original, $translated, $si, $ti, $res );
		if ( $quick ) {
			$res['hard'] = array_merge( $res['hard'], $quick['kinds'] );
		}
		if ( $res['hard'] ) {
			return array( 'severity' => self::ERROR, 'codes' => array_values( array_unique( array_merge( $res['hard'], $soft ) ) ), 'details' => self::small( $res['details'] ) );
		}
		if ( $soft ) {
			return array( 'severity' => self::REVIEW, 'codes' => $soft, 'details' => self::small( $res['details'] ) );
		}
		// Left exactly as the original. Fine for a name; for a phrase of several words it may
		// be untranslated text the rules cannot prove (titles full of codes and brands). Product
		// codes are not words: "OK-11092 - Okay Eyewear" is a code and a name.
		if ( in_array( AITP_Validator::CONFIRM_IDENTICAL, $res['soft'], true ) && preg_match_all( '~\p{L}{2,}~u', AITP_Rules::strip_codes( AITP_Markup::text_only( $src ) ) ) >= 3 ) {
			return array( 'severity' => self::SUSPECT, 'codes' => array( 'identical' ), 'details' => array() );
		}
		// 0.8.4: a word or two whose translation is a whole sentence. The length check above begins
		// at 20 letters, so a heading that holds the translation of the paragraph next to it passed.
		// For reference only: an abbreviation may be written out in full.
		$sl = AITP_Text::letter_count( AITP_Markup::text_only( $src ) );
		if ( $sl >= 3 && $sl < 20 && AITP_Text::letter_count( AITP_Markup::text_only( $tgt ) ) > max( 40, 5 * $sl * ( $ti['factor'] / max( 0.1, $si['factor'] ) ) ) ) {
			return array( 'severity' => self::SUSPECT, 'codes' => array( 'near_misaligned' ), 'details' => array( 'long' => 1 ) );
		}
		return null;
	}

	/**
	 * Whether a product code of the original ("OK-NEW18") is gone from the translation: it was
	 * translated ("OK-NOUVEAU18"), or the translation belongs to other text.
	 *
	 * @param array  $details    Validator details.
	 * @param string $translated Translation.
	 * @return bool
	 */
	private static function product_code_missing( array $details, $translated ) {
		foreach ( isset( $details['missing_patterns'] ) ? (array) $details['missing_patterns'] : array() as $p ) {
			if ( AITP_Rules::is_code_only( (string) $p ) && ! self::code_kept( (string) $p, $translated ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a code counts as kept although it is not there letter for letter: only spaced
	 * another way ("RAL7035" → "RAL 7035", "CES2025" → "CES 2025"). That stays for a person to
	 * look at. (Not: any name with a year. "OK-1943" is a product, and "حسناً-1943" is wrong.)
	 *
	 * @param string $code       A code of the original.
	 * @param string $translated Translation.
	 * @return bool
	 */
	private static function code_kept( $code, $translated ) {
		// The same letters and digits in the same groups ("AB-12-345" is not "AB-123-45" nor
		// "AB-12345"), and not inside a longer word or number ("RAL 70351", "OK 194.5").
		// Marks nobody sees (the direction marks of Arabic and Hebrew text, soft hyphens) and
		// full-width forms ("ＯＫ－１１０９２") are not a change.
		$plain = function ( $s ) {
			$s = (string) preg_replace( '~[\p{Cf}\x{00AD}]+~u', '', AITP_Text::normalize_digits( (string) $s ) );
			return function_exists( 'mb_convert_kana' ) ? str_replace( '－', '-', mb_convert_kana( $s, 'as', 'UTF-8' ) ) : $s;
		};
		$sep   = '[\s\x{00A0}\x{202F}\-‐-―]';
		$parts = preg_split( '~' . $sep . '+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})~u', $plain( trim( (string) $code ) ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parts ) {
			return false;
		}
		$parts = array_values( $parts );
		$text  = $plain( AITP_Markup::text_only( (string) $translated ) );
		$end   = '(?![A-Za-z0-9]|[\-.,]\d)';
		$re    = '';
		$alts  = array();
		foreach ( $parts as $i => $p ) {
			if ( $i ) {
				// Two groups of digits, or two of letters, were apart and stay apart.
				$re .= $sep . ( ctype_digit( $p ) === ctype_digit( $parts[ $i - 1 ] ) ? '+' : '*' );
			}
			// One letter alone is that letter, not a word of the sentence ("A1001", "da 100 a 1001 pezzi").
			$q    = preg_quote( $p, '~' );
			$q    = preg_match( '~^\p{L}$~u', $p ) ? '(?-i:' . $q . ')' : $q;
			$re    .= $q;
			$alts[] = '(?<![A-Za-z0-9])' . $q . $end;
		}
		if ( preg_match( '~(?<![A-Za-z0-9])' . $re . $end . '~iu', $text ) ) {
			return true;
		}
		// Two groups, both there, in another order or with a short word between them and no
		// other number ("2025年CES", "RAL Nr. 7035"): written another way, for a person to look at.
		if ( count( $alts ) === 2 ) {
			return (bool) preg_match( '~' . $alts[0] . '[^0-9]{0,8}?' . $alts[1] . '|' . $alts[1] . '[^0-9]{0,8}?' . $alts[0] . '~iu', $text );
		}
		return false;
	}

	/**
	 * Repair a stored translation by rule, without the AI. Two kinds of damage older engines
	 * left on real sites (2026-12, six languages, about 42,000 rows of 530,000):
	 *
	 * - lead_lost: the number the text opens with was cut off as if it were the engine's own
	 *   list numbering ("4. Background" → "Hintergrund", "0.4 mm" → "4 mm", "1,000+ pcs" →
	 *   "000+ uds"). The opening of the original is put back.
	 * - date_changed: a date written for programs (the pubDate of a feed) was put into words of
	 *   the language. The original goes back.
	 * - extra_period: a full stop added after the translation's own closing mark ("…です。.").
	 *   The added one goes.
	 *
	 * A repair counts only when the checks say the result is better: the lost number is no
	 * longer missing, and nothing new is found. Otherwise the row is left as it is.
	 *
	 * @param AITP_Validator $v          Validator with the site's rules.
	 * @param string         $original   Original text.
	 * @param mixed          $translated Stored translation.
	 * @param array          $si         Source language info.
	 * @param array          $ti         Target language info.
	 * @param array|null     $res        Validator result for the two, when already known.
	 * @return array{translated:string,kinds:string[]}|null Null when no rule applies.
	 */
	public static function quick_fix( AITP_Validator $v, $original, $translated, array $si, array $ti, $res = null ) {
		$original = (string) $original;
		if ( ! is_string( $translated ) || trim( $translated ) === '' || AITP_Text::is_structured_data( $original ) ) {
			return null;
		}
		if ( AITP_Text::is_machine_date( $original ) ) {
			return trim( $translated ) === trim( $original ) ? null : array( 'translated' => $original, 'kinds' => array( 'date_changed' ) );
		}
		$check = function ( $t ) use ( $v, $original, $si, $ti ) {
			list( $src, $tgt ) = self::as_stored( $original, $t );
			return $v->check( $src, $tgt, $si, $ti );
		};
		$worse = function ( array $old, array $new ) {
			// (Not: equal to the original now. "4. Logo" is "4. Logo" in any language.)
			return (bool) ( array_diff( $new['hard'], $old['hard'] ) || array_diff( $new['soft'], $old['soft'], array( AITP_Validator::CONFIRM_IDENTICAL ) ) );
		};
		$lost  = function ( array $r ) {
			return isset( $r['details']['missing_numbers'] ) ? (array) $r['details']['missing_numbers'] : array();
		};
		$kinds = array();
		$cur   = $translated;
		$res   = is_array( $res ) ? $res : $check( $cur );
		if ( $lost( $res ) ) {
			$cand = self::restore_lead( self::as_stored( $original, $cur )[0], $cur, isset( $si['base'] ) ? $si['base'] : '', isset( $ti['base'] ) ? $ti['base'] : '' );
			$new  = $cand === null ? null : $check( $cand );
			if ( $new && ! $worse( $res, $new ) && count( $lost( $new ) ) < count( $lost( $res ) ) && ! array_diff( $lost( $new ), $lost( $res ) ) ) {
				$cur     = $cand;
				$res     = $new;
				$kinds[] = 'lead_lost';
			}
		}
		$cand = self::drop_extra_period( self::as_stored( $original, $cur )[0], $cur );
		$new  = $cand === null ? null : $check( $cand );
		if ( $new && ! $worse( $res, $new ) ) {
			$cur     = $cand;
			$kinds[] = 'extra_period';
		}
		return $kinds ? array( 'translated' => $cur, 'kinds' => $kinds ) : null;
	}

	/**
	 * The translation with the opening number of the original put back, when the translation
	 * does not open with it.
	 *
	 * @param string $src    Original, written as the translation is (see as_stored()).
	 * @param string $tgt    Stored translation.
	 * @param string $s_base Source language ("en"), when known.
	 * @param string $t_base Target language ("de"), when known.
	 * @return string|null Null when the original opens with no such number, the translation still has it, or it is not sure that it was cut off.
	 */
	public static function restore_lead( $src, $tgt, $s_base = '', $t_base = '' ) {
		$src  = (string) $src;
		$tgt  = (string) $tgt;
		$head = '((?:\s*<[^<>]+>)*\s*)';
		if ( ! preg_match( '~^' . $head . '(.*)$~us', $tgt, $t ) || $t[2] === '' ) {
			return null;
		}
		$body  = $t[2];
		$open  = AITP_Text::normalize_digits( mb_substr( $body, 0, 12 ) );
		$ascii = (bool) preg_match( '~^[0-9]~', $body ); // Not "٤" or "４": the number is put back in plain digits.
		if ( preg_match( '~^[\p{No}\p{Nl}(\[（【]~u', $open ) ) {
			return null; // Numbered another way ("①", "(4)"): nothing was cut off.
		}
		// Numbered in words ("一、", "Premièrement,"): the number was translated, not cut off.
		// Unless the original has such a word after its number too ("1) First, check" → "Erstens prüfen").
		$rest = (string) preg_replace( '~^(?:\s*<[^<>]+>)*\s*[0-9]{1,4}[.)\]]\s*~u', '', $src );
		if ( self::numbered_in_words( mb_substr( $body, 0, 40 ) ) && ! self::numbered_in_words( mb_substr( $rest, 0, 40 ) ) ) {
			return null;
		}
		// The same for a word this plugin does not know: the translation opens with one or two
		// words and a colon ("Elftens:", "سابعًا:", "Punkt vier:") and the original does not. It
		// may be the number, in words. (Not with a comma: "Technische Ressource, die …" is a
		// plain sentence, and thousands of numbers cut off real rows stand in front of such.)
		$word = '[\p{Latin}\p{Cyrillic}\p{Greek}\p{Arabic}\p{Hebrew}\p{Hangul}\p{Thai}\p{Devanagari}\p{M}\'’\-]{2,20}';
		$lead = '~^(?:' . $word . '[\s\x{00A0}]+)?' . $word . '[\s\x{00A0}]?[:：]~u';
		if ( preg_match( $lead, AITP_Markup::text_only( $body ) ) && ! preg_match( $lead, AITP_Markup::text_only( $rest ) ) ) {
			return null;
		}
		if ( preg_match( '~^' . $head . '([0-9]{1,4})([.)\]])(\s*)([0-9]*)~u', $src, $m ) ) {
			if ( preg_match( '~^' . $m[2] . '(?!\d)~', $open ) ) {
				return null;
			}
			$after = (string) substr( $src, strlen( $m[0] ) );
			if ( $m[4] === '' && $m[5] !== '' ) {
				// "0.4 mm", "1.59 (high-index)": only when the translation opens with exactly what
				// came after the point.
				$tail = (string) substr( $body, strlen( $m[5] ) );
				if ( ! $ascii || strpos( $open, $m[5] ) !== 0 || preg_match( '~^(?:\d|[.,]\d)~', $tail ) ) {
					return null;
				}
				// And only when what follows is the same on both sides, and surely so: "0.5 cm" may
				// be "5 mm", "1.25x" may be "25 %", "0.30 dollars" may be "30 Cent", "1.5 meters"
				// may be "5 pieds", "12.25 Christmas" may be "25 décembre", "5.1" may be "1er mai".
				// Two words this plugin does not know are left alone.
				$month = 'january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|okt|nov|dec|dez|déc|dic|janv|févr|fév|fev|avr|juil'
					. '|janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre|enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre'
					. '|janeiro|fevereiro|março|maio|junho|julho|setembro|outubro|novembro|dezembro|gennaio|febbraio|aprile|maggio|giugno|luglio|settembre|ottobre|dicembre'
					. '|januar|februar|märz|juni|juli|oktober|dezember|januari|februari|maart|mei|augustus|января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря|янв|фев|мар|апр|авг|сен|окт|ноя|дек'
					. '|يناير|فبراير|مارس|أبريل|ابريل|مايو|يونيو|يوليو|أغسطس|اغسطس|سبتمبر|أكتوبر|اكتوبر|نوفمبر|ديسمبر|ocak|şubat|mart|nisan|mayıs|haziran|temmuz|ağustos|eylül|ekim|kasım|aralık'
					. '|stycznia|lutego|marca|kwietnia|maja|czerwca|lipca|sierpnia|września|października|listopada|grudnia|tháng';
				$is_month = '~^[\s\x{00A0}]*(?:er |re |e |º |ª |st |nd |rd |th |\. ?)?(?:de |di |of |d[\'’])?(?:' . $month . ')(?![\p{L}])~iu';
				if ( preg_match( $is_month, $tail ) || preg_match( $is_month, $after ) ) {
					return null;
				}
				// A note in brackets and nothing else ("1.50 (standard plastic)", "50 (plástico
				// padrão)"): the same, unless either note is a unit ("0.5 (cm)", "5 (Millimeter)").
				$note = '~^\s*[(（]\s*([^()（）]+)[)）]\s*$~u';
				if ( preg_match( $note, $after, $na ) && preg_match( $note, $tail, $nb ) ) {
					$ua = self::unit_of( $na[1] );
					$ub = self::unit_of( $nb[1] );
					$plain = function ( $u ) {
						return $u === null || strpos( $u, ':' ) === 1 || $u === 'idx'; // No unit of measure.
					};
					$no    = $plain( $ua ) && $plain( $ub );
					return $no || ( $ua !== null && $ua === $ub ) ? $t[1] . $m[2] . $m[3] . $body : null;
				}
				return self::same_unit( $after, $tail ) ? $t[1] . $m[2] . $m[3] . $body : null;
			}
			if ( $m[4] === '' && ! preg_match( '~^\p{L}~u', $after ) ) {
				return null; // "1.</strong> Choose", "4.) Shipping": where and how to put it back is not sure.
			}
			// "1. Platz", "19. Jahrhundert", "10. Oktober": in these languages a number with a point
			// is also "first", "19th", a date. A translation without the number may be right as it is.
			if ( $m[3] === '.' && in_array( $s_base, array( 'de', 'da', 'nb', 'nn', 'no', 'fi', 'et', 'lv', 'cs', 'sk', 'pl', 'hu', 'sl', 'hr', 'sr', 'bs', 'tr', 'is', 'eu', 'sv' ), true ) ) {
				return null;
			}
			if ( strpos( $m[1], '<' ) === false ) {
				// The number stands in front of everything in the original ("1. <strong>Choose</strong>"),
				// so it does in the translation: not inside its first tag.
				$ws = strlen( $tgt ) - strlen( ltrim( $tgt ) );
				return substr( $tgt, 0, $ws ) . $m[2] . $m[3] . $m[4] . substr( $tgt, $ws );
			}
			return $t[1] . $m[2] . $m[3] . $m[4] . $body;
		}
		// "1,000+ pcs" written "1.000+ uds", cut to "000+ uds". Only where thousands are written
		// with a point: elsewhere "1.000" reads as one.
		$point = array( 'de', 'es', 'pt', 'it', 'nl', 'id', 'tr', 'da', 'nb', 'nn', 'no', 'el', 'ro', 'hr', 'sl', 'sr', 'bs', 'vi', 'ca', 'gl', 'eu', 'is' );
		if ( $ascii && ( $t_base === '' || in_array( $t_base, $point, true ) ) && preg_match( '~^' . $head . '([0-9]{1,3}),([0-9]{3})(?![0-9])~u', $src, $m ) && preg_match( '~^' . $m[3] . '(?!\d)~', $open ) ) {
			return $t[1] . $m[2] . '.' . $body;
		}
		return null;
	}

	/**
	 * Whether what follows a number in the original and in the translation is the same unit.
	 * Only when that is sure: the same word or sign on both sides, or two known ways to write
	 * one unit ("mm", "мм", "毫米"). Anything else may be a number that was converted
	 * ("0.5 cm" → "5 мм", "0.30 dollars" → "30 Cent").
	 *
	 * @param string $a Original, after the number.
	 * @param string $b Translation, after the number.
	 * @return bool
	 */
	private static function same_unit( $a, $b ) {
		$ua = self::unit_of( $a );
		$ub = self::unit_of( $b );
		if ( $ua === null || $ub === null ) {
			return false;
		}
		if ( $ua === $ub ) {
			return true;
		}
		// "–1.15 g/cm³" and "–1.15 Gramm": the same number after the same sign, and a unit this
		// plugin knows on one side at most.
		if ( strpos( $ua, 's:' ) === 0 && strpos( $ub, 's:' ) === 0 ) {
			$x = explode( '|', $ua, 2 );
			$y = explode( '|', $ub, 2 );
			return $x[0] === $y[0] && preg_match( '~\d~', $x[0] ) && ! ( isset( $x[1] ) && isset( $y[1] ) );
		}
		return false;
	}

	/**
	 * What follows a number, in a form that is the same for the same thing in any language.
	 * Only what is sure: a unit from the list ("mm", "мм", "毫米"; "g/cm³"), a word as it is
	 * (the same word on both sides: "USD", "inch"), signs with the number and unit after them
	 * ("–0.8 mm"), a linking word and the number after it ("or 1.74", "ou 1.74"). Null for
	 * anything else: two words this plugin does not know may be two units ("meters" and
	 * "pieds"), a factor and a per cent, a month.
	 *
	 * @param string $s     Text after a number.
	 * @param int    $depth Used by the function itself.
	 * @return string|null
	 */
	private static function unit_of( $s, $depth = 0 ) {
		static $flat = null;
		if ( $flat === null ) {
			$map  = array(
				'%'   => array( '%', 'percent', 'per cent', 'prozent', 'pour cent', 'por ciento', 'por cento', 'per cento', 'procent', 'процент', 'процента', 'процентов', 'パーセント', '퍼센트', 'بالمئة', 'بالمائة', 'في المئة', 'في المائة', '٪', '％' ),
				'in'  => array( '"', 'in', 'inch', 'inches', 'zoll', 'pouce', 'pouces', 'pulgada', 'pulgadas', 'polegada', 'polegadas', 'pollice', 'pollici', 'дюйм', 'дюйма', 'дюймов', 'インチ', '英寸', '吋', '인치', 'بوصة', 'بوصات', '″', '”' ),
				'mm'  => array( 'mm', 'millimeter', 'millimeters', 'millimetre', 'millimetres', 'millimètre', 'millimètres', 'milímetro', 'milímetros', 'millimetro', 'millimetri', 'миллиметр', 'миллиметра', 'миллиметров', 'мм', 'ミリメートル', 'ミリ', '毫米', 'مم', 'ملم', 'مليمتر', 'ملليمتر', '밀리미터' ),
				'cm'  => array( 'cm', 'centimeter', 'centimeters', 'centimetre', 'centimetres', 'centimètre', 'centimètres', 'zentimeter', 'centímetro', 'centímetros', 'centimetro', 'centimetri', 'сантиметр', 'сантиметра', 'сантиметров', 'см', 'センチメートル', 'センチ', '厘米', '公分', 'سم', 'سنتيمتر', '센티미터' ),
				'm'   => array( 'm', 'meter', 'meters', 'metre', 'metres', 'mètre', 'mètres', 'metro', 'metros', 'metri', 'метр', 'метра', 'метров', 'متر', 'أمتار', 'м', 'メートル', '米', '미터' ),
				'km'  => array( 'km', 'kilometer', 'kilometers', 'kilometre', 'kilometres', 'kilomètre', 'kilomètres', 'kilómetro', 'kilómetros', 'quilómetro', 'quilômetro', 'quilômetros', 'chilometro', 'chilometri', 'километр', 'километра', 'километров', 'км', 'キロメートル', '公里', '千米', 'كم', '킬로미터' ),
				'g'   => array( 'g', 'gram', 'grams', 'gramm', 'gramme', 'grammes', 'gramo', 'gramos', 'grama', 'gramas', 'grammo', 'grammi', 'грамм', 'грамма', 'граммов', 'г', 'グラム', '克', '그램', 'غ', 'جم', 'غرام', 'جرام' ),
				'mg'  => array( 'mg', 'мг', 'ミリグラム', '毫克', 'ملغ', 'مجم', '밀리그램' ),
				'µg'  => array( 'µg', 'μg', 'mcg', 'мкг', 'マイクログラム', '微克', 'ميكروجرام', 'ميكروغرام', '마이크로그램' ),
				'kg'  => array( 'kg', 'kilogram', 'kilograms', 'kilogramm', 'kilogramme', 'kilogrammes', 'kilogramo', 'kilogramos', 'quilograma', 'quilogramas', 'chilogrammo', 'chilogrammi', 'килограмм', 'килограмма', 'килограммов', 'kilo', 'kilos', 'кг', 'キログラム', '千克', '公斤', 'كغ', 'كجم', '킬로그램' ),
				'ml'  => array( 'ml', 'milliliter', 'milliliters', 'millilitre', 'millilitres', 'mililitro', 'mililitros', 'millilitro', 'millilitri', 'миллилитр', 'миллилитра', 'миллилитров', 'мл', 'ミリリットル', '毫升', 'مل', '밀리리터' ),
				'l'   => array( 'l', 'liter', 'liters', 'litre', 'litres', 'litro', 'litros', 'litri', 'литр', 'литра', 'литров', 'لتر', 'л', 'リットル', '升', '리터' ),
				'x'   => array( 'x', '×', 'times', 'fois', 'fach', 'mal', 'veces', 'vezes', 'volte', 'keer', 'раза', 'раз', '倍', '배', 'مرة', 'مرات' ),
				'mo'  => array( 'months', 'month', 'mois', 'monate', 'monaten', 'monat', 'meses', 'mes', 'mês', 'mesi', 'mese', 'maanden', 'maand', 'месяцев', 'месяца', 'месяц', 'か月', 'ヶ月', 'カ月', 'ケ月', '个月', '個月', '개월', 'شهر', 'أشهر', 'اشهر', 'شهور' ),
				'yr'  => array( 'years', 'year', 'ans', 'an', 'jahre', 'jahren', 'jahr', 'años', 'año', 'anos', 'ano', 'anni', 'anno', 'jaar', 'лет', 'года', 'год', '年', '년', 'سنة', 'سنوات', 'عام', 'أعوام' ),
				'd'   => array( 'days', 'day', 'jours', 'jour', 'tage', 'tagen', 'tag', 'días', 'día', 'dias', 'dia', 'giorni', 'giorno', 'dagen', 'dag', 'дней', 'дня', 'день', '日', '天', '일', 'يوم', 'أيام', 'ايام' ),
				'h'   => array( 'hours', 'hour', 'heures', 'heure', 'stunden', 'stunde', 'horas', 'hora', 'ore', 'ora', 'uur', 'часов', 'часа', 'час', '時間', '小时', '小時', '시간', 'ساعة', 'ساعات' ),
				'ft'  => array( 'ft', 'foot', 'feet', 'fuß', 'fuss', 'pied', 'pieds', 'pie', 'pies', 'pé', 'pés', 'piede', 'piedi', 'voet', 'фут', 'фута', 'футов', 'フィート', '英尺', '呎', '피트', 'قدم', 'أقدام' ),
				'lb'  => array( 'lb', 'lbs', 'pound', 'pounds', 'pfund', 'livre', 'livres', 'libra', 'libras', 'libbra', 'libbre', 'фунт', 'фунта', 'фунтов', 'ポンド', '磅', '파운드', 'رطل', 'أرطال' ),
				'oz'  => array( 'oz', 'ounce', 'ounces', 'unze', 'unzen', 'once', 'onces', 'onza', 'onzas', 'onça', 'onças', 'oncia', 'once', 'унция', 'унции', 'унций', 'オンス', '盎司', '온스', 'أونصة', 'أوقية' ),
				'min' => array( 'min', 'minute', 'minutes', 'minuten', 'minuto', 'minutos', 'minuti', 'minuut', 'minuten', 'минута', 'минуты', 'минут', '分間', '分钟', '分鐘', '분', 'دقيقة', 'دقائق' ),
				'wk'  => array( 'week', 'weeks', 'semaine', 'semaines', 'woche', 'wochen', 'semana', 'semanas', 'settimana', 'settimane', 'week', 'weken', 'неделя', 'недели', 'недель', '週間', '周', '週', '주', 'أسبوع', 'أسابيع' ),
				'usd' => array( 'usd', 'us$', '$', 'dollar', 'dollars', 'dólar', 'dólares', 'dollaro', 'dollari', 'доллар', 'доллара', 'долларов', 'ドル', '美元', '달러', 'دولار', 'دولارات' ),
				'ct'  => array( 'cent', 'cents', 'centavo', 'centavos', 'centime', 'centimes', 'centesimo', 'centesimi', 'цент', 'цента', 'центов', 'セント', '美分', '센트', 'سنت', 'سنتات' ),
				'eur' => array( 'eur', '€', 'euro', 'euros', 'евро', 'ユーロ', '欧元', '歐元', '유로', 'يورو' ),
				// Words that are no unit of measure, so nothing converts them: a lens index, a count.
				'idx' => array( 'index', 'indices', 'high-index', 'mid-index', 'índice', 'índices', 'indice', 'indices', 'indeks', 'индекс', 'индекса', 'مؤشر', 'معامل', '屈折率', '高屈折率', '折射率', '高折射率', '굴절률', '고굴절률' ),
				'mn'  => array( 'million', 'millions', 'millionen', 'millón', 'millones', 'milhão', 'milhões', 'milione', 'milioni', 'miljoen', 'milyon', 'миллион', 'миллиона', 'миллионов', 'млн', 'مليون', 'ملايين' ),
				'bn'  => array( 'billion', 'billions', 'milliard', 'milliards', 'milliarde', 'milliarden', 'mil millones', 'mil milhões', 'bilhão', 'bilhões', 'miliardo', 'miliardi', 'miljard', 'milyar', 'миллиард', 'миллиарда', 'миллиардов', 'млрд', 'مليار', 'مليارات' ),
			);
			$flat = array();
			foreach ( $map as $unit => $ways ) {
				foreach ( $ways as $w ) {
					$flat[ $w ] = $unit;
				}
			}
			uksort(
				$flat,
				function ( $x, $y ) {
					return strlen( $y ) - strlen( $x );
				}
			);
		}
		$s    = (string) preg_replace( '~^[\s\x{00A0}\x{202F}]~u', '', (string) $s, 1 );
		$low  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$wide = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}';
		foreach ( $flat as $w => $unit ) {
			$w = (string) $w;
			if ( strpos( $low, $w ) !== 0 ) {
				continue;
			}
			$rest = (string) substr( $low, strlen( $w ) );
			if ( ! preg_match( '~^[' . $wide . ']~u', $w ) && preg_match( '~^(?![²³])[\p{Latin}\p{Cyrillic}\p{Arabic}\p{N}]~u', $rest ) ) {
				continue; // The start of a longer word ("m" in "meters", "an" in "angle").
			}
			// "x" between two numbers ("0.5 x 0.3 cm", "0.5 × 1 cm") is no unit: see below.
			if ( $unit === 'x' && preg_match( '~^\s*\d~', $rest ) ) {
				break;
			}
			// "cm³", and what it is per: "g/cm³" is not "g/l".
			if ( preg_match( '~^[²³]~u', $rest, $p ) ) {
				$unit .= $p[0];
				$rest  = (string) substr( $rest, strlen( $p[0] ) );
			}
			if ( $depth < 2 && preg_match( '~^\s*/\s*(?=\S)~u', $rest, $p ) ) {
				// One level: "µg/cm²/week" is compared as "µg/cm²".
				$under = (string) substr( $rest, strlen( $p[0] ) );
				$per   = self::unit_of( $under, 2 );
				if ( $per === null || strpos( $per, ':' ) === 1 ) {
					preg_match( '~^[^\s,;:)\]]+~u', $under, $q );
					$per = isset( $q[0] ) ? $q[0] : '';
				}
				$unit .= '/' . $per;
			}
			return $unit;
		}
		if ( ! preg_match( '~^[\p{L}\p{N}]~u', $low ) ) {
			// No word follows: the signs, written one way ("–2.0", "〜2.0"), and the number after
			// them with its unit when that is a known one ("0.1-1 cm" is not "1-1 mm").
			preg_match( '~^((?:[^\p{L}\p{N}\s]\s*){0,3})([\d.,]*)~u', $low, $m );
			$after = (string) substr( $low, strlen( $m[0] ) );
			$next  = $depth < 1 ? self::unit_of( $after, 1 ) : null;
			$known = $next !== null && strpos( $next, ':' ) !== 1;
			$sign  = strtr( (string) preg_replace( '#[‐-―−~〜～]#u', '-', (string) preg_replace( '~\s+~u', '', $m[1] ) ), array( '（' => '(', '）' => ')' ) );
			if ( $m[2] === '' && ! $known && preg_match( '~^\s*\p{L}~u', $after ) ) {
				// A word right after the sign ("0.5-centimeter", "5-Millimeter-Linse", "0.5 (cm)"):
				// the same only when it is the same word ("0.5-inch", "5-inch").
				return $next !== null && strpos( $next, 'w:' ) === 0 ? 's:' . $sign . '|' . $next : null;
			}
			return 's:' . $sign . $m[2] . ( $known ? '|' . $next : '' );
		}
		// A linking word and then a number ("or 1.74", "ou 1.74", "または1.74", "x 0.3"): that number.
		$link = 'or|and|to|x|ou|et|à|a|y|o|e|und|oder|bis|of|en|tot|lub|i|do|ve|veya|ile|или|и|до|по|أو|او|و|إلى|الى|hoặc|và|đến|atau|dan';
		$cjk  = 'または|もしくは|および|及び|から|や|と|或|或者|和|与|與|及|至|到|또는|및|와|과|에서';
		if ( preg_match( '~^(?:(?:' . $link . ')(?![\p{L}\p{M}\p{N}])\s*|(?:' . $cjk . ')\s*)([\d.,]*\d)~u', $low, $m ) ) {
			return 'n:' . $m[1];
		}
		if ( preg_match( '~^[' . $wide . ']~u', $low ) ) {
			return null;
		}
		// A word, with what it is per ("N/mm" is not "N/cm").
		if ( preg_match( '~^\p{L}[\p{L}\p{M}]{0,19}(?![\p{L}\p{M}\p{N}])(?:\s*/\s*[^\s,;:)\]]+)?~u', $low, $m ) ) {
			return 'w:' . preg_replace( '~\s+~u', '', $m[0] );
		}
		return null;
	}

	/**
	 * Whether a text opens with numbering written its own way: Chinese or Japanese numerals
	 * ("一、", "第一步"), a letter or Roman numeral ("a)", "II.", "أ."), a word that only counts
	 * or orders ("Premièrement", "Erstens", "أولاً", "Ensuite"), a word for a place in a row used
	 * as a label ("First:", "Première :"), or "step" with its number ("Schritt eins:", "步骤一：").
	 * Then the number of the original was not cut off: it was translated. A word for a place in
	 * a row in front of its noun ("Erste Schritte", "Prima della spedizione", "Segunda a sexta")
	 * is ordinary text.
	 *
	 * @param string $open How the text opens (after its tags).
	 * @return bool
	 */
	private static function numbered_in_words( $open ) {
		// Words that only count or order.
		$sure  = 'firstly|secondly|thirdly|fourthly|fifthly|sixthly|first of all|next|then|finally|lastly|after that'
			. '|premi[eè]rement|deuxi[eè]mement|troisi[eè]mement|quatri[eè]mement|cinqui[eè]mement|sixi[eè]mement|septi[eè]mement|huiti[eè]mement|neuvi[eè]mement|dixi[eè]mement|onzi[eè]mement|douzi[eè]mement|(?:tout )?d[\'’]abord|en (?:premier|second|dernier) lieu|en (?:deuxi|troisi|quatri|cinqui|sixi)[eè]me lieu|primo|secundo|tertio|ensuite|puis|enfin'
			. '|erstens|zweitens|drittens|viertens|fünftens|sechstens|siebtens|achtens|neuntens|zehntens|elftens|zwölftens|zum ersten|zum zweiten|zum dritten|als erstes|als zweites|als nächstes|als letztes|zuerst|zunächst|anschließend|danach|schließlich|zuletzt'
			. '|en (?:primer|segundo|tercer|cuarto|quinto|sexto|[uú]ltimo) lugar|lo primero|primeramente|luego|después|por último|finalmente'
			. '|em (?:primeiro|segundo|terceiro|quarto|quinto|[uú]ltimo) lugar|primeiramente|em seguida|depois|por fim'
			. '|innanzitutto|per prima cosa|in (?:primo|secondo|terzo|quarto|quinto|ultimo) luogo|per primo|poi|infine|ten eerste|ten tweede|vervolgens|ten slotte'
			. '|во-первых|во-вторых|в-третьих|в-четв[её]ртых|в-пятых|в-шестых|в-седьмых|в-восьмых|в-девятых|в-десятых|первым делом|прежде всего|сначала|затем|наконец|по-перше|по-друге'
			. '|po pierwsze|po drugie|po trzecie|najpierw|następnie|za prvé|za druhé|în primul rând|în al doilea rând|för det första|för det andra|först|sedan'
			. '|pertama|kedua|ketiga|selanjutnya|terakhir|birincisi|ikincisi|üçüncüsü|dördüncüsü|beşincisi|altıncısı|yedincisi|sekizincisi|dokuzuncusu|onuncusu|ilk olarak|ilk önce|(?:birinci|ikinci|üçüncü|dördüncü|beşinci|altıncı|yedinci|sekizinci|dokuzuncu|onuncu) olarak|öncelikle|sonra|son olarak'
			. '|thứ nhất|thứ hai|thứ ba|đầu tiên|trước tiên|trước hết|tiếp theo|cuối cùng'
			. '|πρώτον|δεύτερον|τρίτον|ראשית|שנית|पहला|दूसरा|तीसरा|सबसे पहले'
			. '|أولا|ثانيا|ثالثا|رابعا|خامسا|سادسا|سابعا|ثامنا|تاسعا|عاشرا|ثم|أخيرا|첫째|둘째|셋째|넷째|다섯째|여섯째|일곱째|여덟째|아홉째|열째|(?:첫|두|세|네|다섯|여섯|일곱|여덟|아홉|열) 번째|우선|먼저|다음으로|마지막으로';
		// The same in writing without spaces between words.
		$run   = '其の[一二三四五六七八九十]|その[一二三四五六七八九十]|まず|最初に|第一に|次に|最後に|首先|其次|再次|然后|然後|最后|最後|其[一二三四五六七八九十]|[一二三四五六七八九十]是|ประการแรก|ประการที่สอง|ประการที่สาม|ข้อหนึ่ง|ข้อสอง|ข้อสาม|ข้อที่';
		// Words for a number or a place in a row: numbering only when used alone, as a label.
		$count = 'one|two|three|four|five|six|seven|eight|nine|ten|un|une|deux|trois|quatre|cinq|six|sept|huit|neuf|dix'
			. '|eins|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez'
			. '|quattro|cinque|sei|sette|otto|nove|dieci|quatro|oito|dez|vijf|zes|zeven|negen|tien'
			. '|um|uma|dois|duas|três|due|tre|een|twee|drie|ett|två|jeden|dwa|trzy|bir|iki|üç|một|hai|ba|satu|dua|tiga'
			. '|один|два|три|एक|दो|तीन|واحد|اثنان|ثلاثة|하나|둘|셋';
		$label = $count . '|first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth'
			. '|premi[eè]re?|deuxi[eè]me|troisi[eè]me|quatri[eè]me|erste[rsn]?|zweite[rsn]?|dritte[rsn]?|vierte[rsn]?'
			. '|primer[oa]?|segund[oa]|tercer[oa]?|cuart[oa]|quint[oa]|primeir[oa]|terceir[oa]|quart[oa]|prim[oa]|second[oa]|terz[oa]|eerste|tweede|derde'
			. '|перв(?:ый|ая|ое)|втор(?:ой|ая|ое)|трет(?:ий|ья|ье)'
			. '|الأولى?|الثاني(?:ة)?|الثالث(?:ة)?|الرابع(?:ة)?|첫 번째|두 번째|세 번째';
		$step  = 'step|schritt|étape|etape|paso|passo|stap|steg|trin|шаг|крок|krok|bước|adım|langkah|βήμα|الخطوة|चरण|ขั้นตอนที่|ขั้นตอน|ขั้นที่|步骤|步驟|ステップ|手順|단계';
		// Marks that move about ("أولًا", "أولاً") are left out before comparing, here and in the words.
		$bare  = function ( $x ) {
			return (string) preg_replace( '~\p{Mn}+~u', '', (string) $x );
		};
		$han   = '一二三四五六七八九十百壱弐参壹贰貳叁參';
		return (bool) preg_match(
			'~^(?:[' . $han . ']+\s?[、．.，,：:)）]|[' . $han . ']つ目|第\s?[' . $han . '0-9]+\s?(?:[、．.，,：:)）\s]|[步章节節条條部点點回項项个個段]|に|階段|阶段|ステップ)'
			. '|[一二三四五六七八九十]{1,3}[\s\x{3000}]|\p{L}[.):：]\s|[IVXLCivxlc]{1,5}[.)]\s|(?-i:[IVX]{1,4})\s[–—\-]\s'
			. '|(?:' . $bare( $sure ) . ')(?![\p{L}\p{N}])|(?:' . $bare( $run ) . ')'
			. '|(?:' . $bare( $label ) . ')\s?[,:：.)–—]'
			. '|(?:' . $bare( $step ) . ')\s?(?:[0-9]+|[' . $han . ']+|(?:' . $bare( $count ) . ')(?![\p{L}\p{N}]))'
			// "Zweiter Schritt:", "الخطوة الأولى:", "ขั้นตอนแรก:": a label with the word for a step in it.
			. '|[^:：.!?。\n]{0,24}(?:' . $bare( $step ) . ')[^:：.!?。\n]{0,16}[:：])~iu',
			// (The Turkish capital İ is no "i" to a case-blind comparison.)
			str_replace( 'İ', 'i', $bare( AITP_Text::normalize_digits( (string) $open ) ) )
		);
	}

	/**
	 * The translation without a full stop added after its own closing mark ("…です。." → "…です。"),
	 * when the original ends with one plain full stop.
	 *
	 * @param string $src Original, written as the translation is (see as_stored()).
	 * @param string $tgt Stored translation.
	 * @return string|null Null when there is no such full stop.
	 */
	public static function drop_extra_period( $src, $tgt ) {
		$tail = '((?:\s|</[a-zA-Z][^<>]*>)*)$';
		if ( ! preg_match( '~[。！？｡؟!?]\.' . $tail . '~u', (string) $tgt, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		if ( ! preg_match( '~(?<![.!?。！？…])\.' . $tail . '~u', (string) $src ) ) {
			return null;
		}
		// "…mit Yahoo!." for "…with Yahoo! and others.": the mark belongs to a name of the original,
		// and the full stop after it is the sentence's own.
		if ( preg_match( '~([\p{L}\p{N}]+)([!?])\.' . $tail . '~u', (string) $tgt, $w ) && mb_stripos( (string) $src, $w[1] . $w[2], 0, 'UTF-8' ) !== false ) {
			return null;
		}
		$end = $m[1][1]; // Byte offset of the tail: the full stop is the byte before it.
		return substr( $tgt, 0, $end - 1 ) . substr( $tgt, $end );
	}

	/**
	 * Original and translation written the same way, so they can be compared.
	 *
	 * TranslatePress stores an original with escaped tags as it is ("&lt;trp-post-container
	 * …&gt;Title&lt;/trp-post-container&gt;", its wrapper around post titles), but the translation
	 * with real tags; and at times only one of the two has the wrapper. Compared as they are,
	 * every translated post title would look as if its tags were wrong (real site, 2026-12:
	 * 5,740 of 9,075 "certainly wrong" rows, all of them false alarms).
	 *
	 * Only for this wrapper, and only when the translation has real tags and no escaped ones, or
	 * exactly the original's escaped wrapper (then both are compared without it; real site,
	 * 2026-12: 779 of 4,145): a translation that lost its tags, or has other tags, is still found.
	 *
	 * @param string $original   Original text.
	 * @param string $translated Stored translation.
	 * @return string[] Original, translation.
	 */
	public static function as_stored( $original, $translated ) {
		$tag = '~&(?:lt|\#0*60|\#x0*3c);/?[a-z]~i';
		// Both with the same escaped wrapper: compare what is inside. Its own words ("trp", "post",
		// "container") would count as source text left in a Japanese or Arabic title.
		$esc = '~&(?:lt|\#0*60|\#x0*3c);/?trp-post-container\b(?:(?!&(?:lt|gt|\#0*6[02]|\#x0*3[ce]);)[^<>])*&(?:gt|\#0*62|\#x0*3e);~i';
		if ( preg_match_all( $esc, $original, $a ) && preg_match_all( $esc, $translated, $b )
			&& array_map( array( 'AITP_Text', 'decode_entities' ), $a[0] ) === array_map( array( 'AITP_Text', 'decode_entities' ), $b[0] ) ) {
			return array( (string) preg_replace( $esc, '', $original ), (string) preg_replace( $esc, '', $translated ) );
		}
		if ( stripos( $original, 'trp-post-container' ) !== false && preg_match( $tag, $original ) && ! preg_match( $tag, $translated ) && preg_match( '~</?[a-z]~i', $translated ) ) {
			$original = AITP_Text::decode_entities( $original );
		}
		$wrap = '~</?trp-post-container\b[^<>]*>~i';
		if ( preg_match( $wrap, $translated ) && ! preg_match( $wrap, $original ) ) {
			$translated = (string) preg_replace( $wrap, '', $translated );
		}
		return array( $original, $translated );
	}

	/**
	 * Structured data (JSON-LD and similar) must stay valid JSON with the same shape:
	 * same keys, same value types, and identifiers, types and links unchanged.
	 *
	 * @param string $original   Original JSON.
	 * @param string $translated Stored translation.
	 * @return string '' when fine, otherwise a short reason.
	 */
	public static function structured_problem( $original, $translated ) {
		$a = self::json( $original );
		if ( $a === null ) {
			return ''; // Not JSON after all; nothing to compare.
		}
		$b = self::json( $translated );
		if ( $b === null ) {
			return 'invalid_json';
		}
		return self::same_shape( $a, $b, '' );
	}

	/**
	 * Decode JSON that may be wrapped in a script tag, HTML-encoded or have its quotes
	 * turned into typographic quotes by WordPress.
	 *
	 * @param string $s Text.
	 * @return mixed|null
	 */
	private static function json( $s ) {
		$s = trim( (string) $s );
		if ( preg_match( '~^<script[^>]*>(.*)</script>$~is', $s, $m ) ) {
			$s = trim( $m[1] );
		}
		$d = json_decode( $s, true );
		if ( $d === null ) {
			$d = json_decode( strtr( AITP_Text::decode_entities( $s ), array( '“' => '"', '”' => '"', '″' => '"' ) ), true );
		}
		return is_array( $d ) ? $d : null;
	}

	/**
	 * @param mixed  $a    Original value.
	 * @param mixed  $b    Translated value.
	 * @param string $path Key path.
	 * @return string
	 */
	private static function same_shape( $a, $b, $path ) {
		if ( gettype( $a ) !== gettype( $b ) ) {
			return 'type:' . $path;
		}
		if ( is_array( $a ) ) {
			if ( array_keys( $a ) !== array_keys( $b ) ) {
				return 'keys:' . $path;
			}
			foreach ( $a as $k => $va ) {
				$why = self::same_shape( $va, $b[ $k ], $path . '/' . $k );
				if ( $why !== '' ) {
					return $why;
				}
			}
			return '';
		}
		$key = (string) substr( strrchr( '/' . $path, '/' ), 1 );
		if ( is_string( $a ) && ( strpos( $key, '@' ) === 0 || in_array( strtolower( $key ), array( 'url', 'image', 'logo', 'sameas', 'contenturl', 'sku', 'gtin', 'mpn', 'pricecurrency', 'price', 'availability', 'telephone', 'email' ), true ) || preg_match( '~^(https?:)?//~', $a ) ) ) {
			return $a === $b ? '' : 'value:' . $path;
		}
		if ( ! is_string( $a ) && $a !== $b ) {
			return 'value:' . $path;
		}
		return '';
	}

	/**
	 * Rows that share one translation although their originals are unrelated.
	 * Short translations are skipped (different short labels often share one).
	 *
	 * @param string                $translation Shared translation.
	 * @param array<int|string,string> $originals Row id => original.
	 * @return array Row ids to flag (all of the group), or empty.
	 */
	public static function shared_suspects( $translation, array $originals ) {
		if ( count( $originals ) < 2 ) {
			return array();
		}
		$plain = trim( AITP_Text::decode_entities( AITP_Markup::text_only( (string) $translation ) ) );
		if ( AITP_Text::len( $plain ) < 20 && count( preg_split( '~\s+~u', $plain ) ) < 4 ) {
			return array();
		}
		$folded = array();
		foreach ( $originals as $id => $o ) {
			$folded[ $id ] = self::fold( $o );
		}
		$ids = array_keys( $folded );
		$n   = count( $ids );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				if ( ! self::similar( $folded[ $ids[ $i ] ], $folded[ $ids[ $j ] ] ) ) {
					return $ids;
				}
			}
		}
		return array();
	}

	/**
	 * @param string $a Folded text.
	 * @param string $b Folded text.
	 * @return bool
	 */
	public static function similar( $a, $b ) {
		if ( $a === $b ) {
			return true;
		}
		$la = strlen( $a );
		$lb = strlen( $b );
		if ( $la === 0 || $lb === 0 ) {
			return false;
		}
		if ( ( strpos( $a, $b ) !== false || strpos( $b, $a ) !== false ) && max( $la, $lb ) <= 1.5 * min( $la, $lb ) ) {
			return true;
		}
		if ( $la > 2000 || $lb > 2000 ) {
			$a = substr( $a, 0, 2000 );
			$b = substr( $b, 0, 2000 );
		}
		similar_text( $a, $b, $pct );
		return $pct >= 75;
	}

	/**
	 * Problem codes typical of a translation saved on the wrong string. Codes any bad
	 * translation may have (numbers, markup, patterns) are left out: with them, runs appeared
	 * wherever errors were frequent, misplaced or not. A neighbour's translation is as likely
	 * longer as shorter: both count.
	 */
	const SHIFT_CODES = array( 'too_short', 'too_long', 'sentences_missing', 'untranslated', 'protected_term_missing' );

	/**
	 * Runs of misplaced-looking rows. TranslatePress stores the strings of one page view
	 * with neighbouring ids, so when several nearby rows look misplaced, the rows between
	 * and around them were probably shifted too (short ones just pass the checks).
	 *
	 * A run counts only when it is much denser than such rows are in the table as a whole
	 * ($min_density): errors scattered at random also come close together now and then.
	 *
	 * @param int[] $ids         Row ids with misplacement-type errors.
	 * @param int   $gap         Largest id distance inside one run.
	 * @param int   $min         Rows needed for a run.
	 * @param int   $pad         Rows added before and after a run.
	 * @param float $min_density Share of misplaced-looking rows the run must reach (0 = none).
	 * @return array<int,array{0:int,1:int}> Id ranges [from, to] to look at.
	 */
	public static function neighbor_ranges( array $ids, $gap = 5, $min = 3, $pad = 2, $min_density = 0.0 ) {
		$ids  = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		$out  = array();
		$run  = array();
		$keep = function ( array $run ) use ( $min, $min_density ) {
			if ( count( $run ) < $min ) {
				return false;
			}
			return count( $run ) / ( end( $run ) - $run[0] + 1 ) >= $min_density;
		};
		foreach ( $ids as $id ) {
			if ( $run && $id - end( $run ) > $gap ) {
				if ( $keep( $run ) ) {
					$out[] = array( max( 1, $run[0] - $pad ), end( $run ) + $pad );
				}
				$run = array();
			}
			$run[] = $id;
		}
		if ( $run && $keep( $run ) ) {
			$out[] = array( max( 1, $run[0] - $pad ), end( $run ) + $pad );
		}
		return $out;
	}

	/** 0.8.4: signs that a translation is that of another text, by its length alone. */
	const LENGTH_CODES = array( 'too_short', 'too_long', 'sentences_missing' );

	/** 0.8.4: how far (row ids) from such a translation short texts are looked at as well, and how long they may be. */
	const BESIDE     = 3;
	const BESIDE_LEN = 80;

	/**
	 * 0.8.4: the row ids next to rows whose translation belonged to another text.
	 *
	 * @param int[] $ids Those rows.
	 * @param int   $max At most this many.
	 * @return int[] Without the rows themselves.
	 */
	public static function beside( array $ids, $max = 600 ) {
		$ids = array_unique( array_map( 'intval', $ids ) );
		$out = array();
		foreach ( $ids as $id ) {
			for ( $n = max( 1, $id - self::BESIDE ); $n <= $id + self::BESIDE; $n++ ) {
				$out[ $n ] = 1;
			}
		}
		return array_slice( array_keys( array_diff_key( $out, array_flip( $ids ) ) ), 0, $max );
	}

	/**
	 * 0.8.4: a short text (a heading, a label, a button) with a translation: such a one can hold the
	 * translation of its neighbour without any check noticing, because the lengths fit.
	 *
	 * @param array $row TranslatePress row.
	 * @return bool
	 */
	public static function short_text( array $row ) {
		$o = trim( html_entity_decode( strip_tags( (string) $row['original'] ) ) );
		return $o !== '' && trim( (string) $row['translated'] ) !== '' && ( function_exists( 'mb_strlen' ) ? mb_strlen( $o ) : strlen( $o ) ) <= self::BESIDE_LEN && preg_match( '~\pL{2}~u', $o );
	}

	/**
	 * @param string[] $codes Finding codes.
	 * @return bool Whether they look like a misplaced translation.
	 */
	public static function shift_like( array $codes ) {
		return (bool) array_intersect( $codes, self::SHIFT_CODES );
	}

	/**
	 * Lower case, markup removed, punctuation and spaces collapsed.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function fold( $s ) {
		$s = AITP_Text::lower( AITP_Text::decode_entities( AITP_Markup::text_only( (string) $s ) ) );
		$s = preg_replace( '~[^\p{L}\p{N}]+~u', ' ', $s );
		return trim( (string) $s );
	}

	/**
	 * Pages a repair may visit for one row. Pages where the page map saw the row come first:
	 * when there are any, pages only linked by TranslatePress (post_parent_id) are not used, so
	 * a repair of rows taken from mapped pages stays on those pages. With a list of allowed
	 * pages, only pages on that list are used.
	 *
	 * @param array<string,array>       $known   key => page (url, source_url, lang, from: map|meta).
	 * @param array<string,bool>|null   $allowed Keys from page_keys(), or null for no list.
	 * @return array<string,array> key => page
	 */
	public static function visit_pages( array $known, $allowed ) {
		$mapped = array_filter(
			$known,
			function ( $p ) {
				return isset( $p['from'] ) && $p['from'] === 'map';
			}
		);
		$use = $mapped ? $mapped : $known;
		if ( $allowed === null ) {
			return $use;
		}
		return array_filter(
			$use,
			function ( $p ) use ( $allowed ) {
				return isset( $allowed[ self::page_key( (string) $p['url'] ) ] ) || isset( $allowed[ self::page_key( isset( $p['source_url'] ) ? (string) $p['source_url'] : '' ) ] );
			}
		);
	}

	/**
	 * @param string[] $urls Page addresses (default-language or translated).
	 * @return array<string,bool> page key => true
	 */
	public static function page_keys( array $urls ) {
		$out = array();
		foreach ( $urls as $u ) {
			$k = self::page_key( (string) $u );
			if ( $k !== '' ) {
				$out[ $k ] = true;
			}
		}
		return $out;
	}

	/**
	 * Comparable form of a page address: path and query in the canonical spelling, without
	 * scheme, host, fragment and trailing slash.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function page_key( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		$url  = preg_replace( '~#.*$~s', '', $url );
		$path = preg_match( '~^[a-z][a-z0-9+.-]*://[^/?]*(.*)$~i', $url, $m ) ? $m[1] : $url;
		$q    = '';
		if ( strpos( $path, '?' ) !== false ) {
			list( $path, $q ) = explode( '?', $path, 2 );
		}
		$path = '/' . trim( $path, '/' );
		return AITP_Queue_Logic::canonical_path( $path . ( $q !== '' ? '?' . $q : '' ) );
	}

	/**
	 * A row stored unchanged whose original is not in the source language (TranslatePress
	 * keeps, for example, the language switcher labels of each language as originals of that
	 * language only). Only "untranslated" was found, the translation equals the original, and
	 * no other language has this original: a person should look, nothing needs retranslating.
	 * (A post title inside TranslatePress' wrapper is compared without it, see as_stored().)
	 *
	 * @param array|null $f            Finding from check_row().
	 * @param string     $original     Original.
	 * @param mixed      $translated   Stored translation.
	 * @param bool       $in_other     Whether another language's dictionary has this original.
	 * @return array|null The finding to record.
	 */
	public static function native_identical( $f, $original, $translated, $in_other ) {
		if ( ! $f || $in_other || $f['codes'] !== array( 'untranslated' ) || ! self::unchanged( $original, $translated ) ) {
			return $f;
		}
		return array( 'severity' => self::REVIEW, 'codes' => array( 'identical_native' ), 'details' => array() );
	}

	/**
	 * Whether a stored translation is the original as it was.
	 *
	 * @param string $original   Original.
	 * @param mixed  $translated Stored translation.
	 * @return bool
	 */
	public static function unchanged( $original, $translated ) {
		if ( ! is_string( $translated ) ) {
			return false;
		}
		if ( trim( $translated ) === trim( (string) $original ) ) {
			return true;
		}
		if ( stripos( (string) $original, 'trp-post-container' ) === false ) {
			return false;
		}
		list( $o, $t ) = self::as_stored( (string) $original, $translated );
		return trim( AITP_Text::decode_entities( AITP_Markup::text_only( $o ) ) ) === trim( AITP_Text::decode_entities( AITP_Markup::text_only( $t ) ) );
	}

	/**
	 * A stored finding looked at again with the current rules, just before it is repaired: the
	 * check may have been done by an older version. What others found (the AI, the comparison of
	 * neighbouring rows, an imported list) stays.
	 *
	 * @param string[]   $codes Stored codes.
	 * @param array|null $f     check_row() of the row now.
	 * @return array|null Finding to store instead; null: nothing is left of it.
	 */
	public static function again( array $codes, $f ) {
		$others = array_values( array_intersect( $codes, array( 'ai_mismatch', 'shared_translation', 'near_misaligned', 'twin_differs', 'short_unchecked', 'imported', 'auto_retried' ) ) );
		if ( ! $f && ! array_diff( $others, array( 'auto_retried' ) ) ) {
			return null;
		}
		return array(
			'severity' => in_array( 'ai_mismatch', $others, true ) ? self::ERROR : ( $f ? $f['severity'] : self::SUSPECT ),
			'codes'    => array_values( array_unique( array_merge( $f ? $f['codes'] : array(), $others ) ) ),
			'details'  => $f ? $f['details'] : array(),
		);
	}

	/**
	 * Whether a row may be reset: still machine translated and unchanged since the scan.
	 *
	 * @param array $finding Finding: original_hash, translated_hash.
	 * @param array|null $row Current TranslatePress row: original, translated, status.
	 * @param array      $accepted Accepted-list entries of this row ([original_hash, translated_hash] pairs).
	 * @return string '' when allowed, otherwise the reason (missing, manual, untranslated, changed, accepted).
	 */
	public static function reset_block( array $finding, $row, array $accepted = array() ) {
		if ( ! is_array( $row ) ) {
			return 'missing';
		}
		if ( (int) $row['status'] === 2 ) {
			return 'manual';
		}
		if ( (int) $row['status'] !== 1 ) {
			return 'untranslated';
		}
		if ( sha1( (string) $row['original'] ) !== $finding['original_hash'] || sha1( (string) $row['translated'] ) !== $finding['translated_hash'] ) {
			return 'changed';
		}
		if ( self::is_accepted( $row, $accepted ) ) {
			return 'accepted';
		}
		return '';
	}

	/**
	 * Whether the row's current text is on the accepted list (reviewed by people).
	 *
	 * A plural form of interface text is compared with its plural original since 0.7.0; entries
	 * made before hashed the singular (original_single), and still count.
	 *
	 * @param array $row      Current row: original, translated (original_single for interface text).
	 * @param array $accepted Accepted entries for this row: list of [original_hash, translated_hash].
	 * @return bool
	 */
	public static function is_accepted( array $row, array $accepted ) {
		$oh = array( sha1( (string) $row['original'] ) );
		if ( isset( $row['original_single'] ) && (string) $row['original_single'] !== (string) $row['original'] ) {
			$oh[] = sha1( (string) $row['original_single'] );
		}
		$th = sha1( (string) $row['translated'] );
		foreach ( $accepted as $a ) {
			if ( in_array( $a[0], $oh, true ) && $a[1] === $th ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fewest pages that together show every row (greedy set cover). A reset row is
	 * translated again on any page that shows it, so one such page per row is enough.
	 * On a tie the page listed first wins (the post the string belongs to comes first).
	 *
	 * @param array<string,array<string,array>> $pages_of row key => page key => page.
	 * @return array<string,array> page key => page
	 */
	public static function cover_pages( array $pages_of ) {
		$left    = array();
		$all     = array();
		$rows_of = array();
		foreach ( $pages_of as $rk => $list ) {
			if ( ! $list ) {
				continue;
			}
			$left[ $rk ] = true;
			foreach ( $list as $pk => $p ) {
				$all[ $pk ]            = $p;
				$rows_of[ $pk ][ $rk ] = true;
			}
		}
		$out = array();
		while ( $left ) {
			$best = '';
			$n    = 0;
			foreach ( $rows_of as $pk => $rs ) {
				$c = count( array_intersect_key( $rs, $left ) );
				if ( $c > $n ) {
					$n    = $c;
					$best = (string) $pk;
				}
			}
			if ( $best === '' ) {
				break;
			}
			$out[ $best ] = $all[ $best ];
			$left         = array_diff_key( $left, $rows_of[ $best ] );
			unset( $rows_of[ $best ] );
		}
		return $out;
	}

	/**
	 * Whether a backed-up row may be restored.
	 * Restored: rows still reset by us, or translated again by the machine.
	 * Never restored: manual translations, rows whose original changed, rows that are gone.
	 *
	 * @param array      $backup Backup: original, translated, status.
	 * @param array|null $row    Current row.
	 * @return string '' when allowed, otherwise the reason.
	 */
	public static function restore_block( array $backup, $row ) {
		if ( ! is_array( $row ) ) {
			return 'missing';
		}
		if ( ! self::same_original( $backup, $row ) ) {
			return 'changed';
		}
		$status = (int) $row['status'];
		if ( $status === 2 ) {
			return 'manual';
		}
		if ( $status === 0 || $status === 1 ) {
			return '';
		}
		return 'changed';
	}

	/**
	 * Backup rows of a batch that did not come out well ("roll back only what did not come
	 * out well"): still untranslated (refused by the engine, or not reached) and new
	 * translations failing the checks.
	 *
	 * @param array $backups Backup rows (kind, lang, row_id, ...).
	 * @param array $cats    "kind|lang|row id" => category (see AITP_Audit::batch_check()).
	 * @param string[] $which Categories to restore.
	 * @return array The backup rows to restore, keys kept.
	 */
	public static function only_bad( array $backups, array $cats, array $which = self::BAD_ROWS ) {
		return array_filter(
			$backups,
			function ( $b ) use ( $cats, $which ) {
				$k = $b['kind'] . '|' . $b['lang'] . '|' . (int) $b['row_id'];
				return isset( $cats[ $k ] ) && in_array( $cats[ $k ], $which, true );
			}
		);
	}

	/**
	 * Some entries from all over a list first, then the rest as it was. Backups of the same row keep their order.
	 *
	 * @param array[] $list Backup rows (row_id).
	 * @param int     $n    How many.
	 * @return array[]
	 */
	public static function spread( array $list, $n ) {
		$list  = array_values( $list );
		$step  = max( 1, intdiv( count( $list ), $n ) );
		$first = array();
		$rest  = array();
		$seen  = array();
		foreach ( $list as $i => $b ) {
			if ( ( $i + 1 ) % $step === 0 && count( $first ) < $n && ! isset( $seen[ (int) $b['row_id'] ] ) ) {
				$first[] = $b;
			} else {
				$rest[] = $b;
			}
			$seen[ (int) $b['row_id'] ] = true;
		}
		return array_merge( $first, $rest );
	}

	/**
	 * Whether a backup still belongs to the row: same original. Backups of plural interface
	 * texts made before 0.7.0 hold the singular (original_single).
	 *
	 * @param array $backup Backup: original.
	 * @param array $row    Current row: original (original_single for interface text).
	 * @return bool
	 */
	public static function same_original( array $backup, array $row ) {
		if ( (string) $row['original'] === (string) $backup['original'] ) {
			return true;
		}
		return isset( $row['original_single'] ) && (string) $row['original_single'] === (string) $backup['original'];
	}

	/**
	 * Read an AI verdict.
	 *
	 * @param mixed $text Model answer for one pair.
	 * @return string match, mismatch or unsure.
	 */
	public static function verdict( $text ) {
		$t = strtolower( trim( (string) $text, " \t\n\r\0\x0B.!\"'" ) );
		if ( in_array( $t, array( 'match', 'mismatch' ), true ) ) {
			return $t;
		}
		return 'unsure';
	}

	/**
	 * Parse an imported candidate list (JSON array or CSV with a header row).
	 * Recognised columns: language|lang|locale, id|row_id, original|source, old|translated|translation, table (dictionary|gettext).
	 *
	 * @param string $content File content.
	 * @return array{rows:array<int,array{lang:string,id:int,original:string,old:string,table:string}>,bad:int}
	 */
	public static function parse_import( $content, array $text_keys = array( 'old', 'translated', 'translation' ) ) {
		$content = preg_replace( '~^\xEF\xBB\xBF~', '', (string) $content );
		$records = array();
		$data    = json_decode( $content, true );
		if ( is_array( $data ) ) {
			foreach ( array( 'items', 'rows' ) as $wrap ) {
				if ( isset( $data[ $wrap ] ) && is_array( $data[ $wrap ] ) ) {
					$data = $data[ $wrap ];
					break;
				}
			}
			$records = array_values( array_filter( $data, 'is_array' ) );
		} else {
			$lines = self::csv_rows( $content );
			$head  = array_map( 'strtolower', array_map( 'trim', (array) array_shift( $lines ) ) );
			foreach ( $lines as $cells ) {
				if ( count( $cells ) === 1 && trim( (string) $cells[0] ) === '' ) {
					continue;
				}
				$rec = array();
				foreach ( $head as $i => $h ) {
					$rec[ $h ] = isset( $cells[ $i ] ) ? $cells[ $i ] : '';
				}
				$records[] = $rec;
			}
		}
		$pick = function ( array $r, array $names ) {
			foreach ( $names as $n ) {
				if ( isset( $r[ $n ] ) && ( is_string( $r[ $n ] ) || is_numeric( $r[ $n ] ) ) ) {
					return (string) $r[ $n ];
				}
			}
			return null;
		};
		$rows = array();
		$bad  = 0;
		foreach ( $records as $r ) {
			$lang = $pick( $r, array( 'language', 'lang', 'locale', 'target_locale' ) );
			$id   = $pick( $r, array( 'id', 'row_id' ) );
			$orig = $pick( $r, array( 'original', 'source' ) );
			$old  = $pick( $r, $text_keys );
			$tbl  = $pick( $r, array( 'table' ) );
			if ( $lang === null || $id === null || ! ctype_digit( trim( $id ) ) || $orig === null || $old === null || ! preg_match( '~^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,8})*$~', trim( $lang ) ) ) {
				$bad++;
				continue;
			}
			$rows[] = array(
				'lang'     => trim( $lang ),
				'id'       => (int) $id,
				'original' => $orig,
				'old'      => $old,
				'table'    => $tbl !== null && strtolower( trim( $tbl ) ) === 'gettext' ? 'gettext' : 'dictionary',
			);
		}
		return array( 'rows' => $rows, 'bad' => $bad );
	}

	/**
	 * @param string $content CSV text.
	 * @return array<int,array<int,string>>
	 */
	private static function csv_rows( $content ) {
		$fh = fopen( 'php://temp', 'r+' );
		fwrite( $fh, $content );
		rewind( $fh );
		$out = array();
		while ( ( $cells = fgetcsv( $fh, 0, ',', '"', '' ) ) !== false ) {
			$out[] = $cells;
		}
		fclose( $fh );
		return $out;
	}

	/**
	 * Keep finding details short.
	 *
	 * @param array $d Details.
	 * @return array
	 */
	private static function small( array $d ) {
		$json = (string) json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		return strlen( $json ) > 1500 ? array( 'truncated' => true ) : $d;
	}
}


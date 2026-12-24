<?php
/**
 * Checks one translation against its source.
 *
 * Hard problems reject the translation (it is retried, never saved). Soft problems
 * trigger one corrective retry and then, depending on settings, either save the
 * translation and put it on the review list or keep it unsaved.
 *
 * These checks catch structural damage, misalignment, truncation, untranslated text and
 * a few known meaning shifts. They cannot prove a translation is correct; human review
 * is still required for quality.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Validator {

	/** Soft code meaning "identical to the source, ask the model once to confirm". */
	const CONFIRM_IDENTICAL = 'identical_confirm';

	/**
	 * Soft review flag: returned unchanged, and the text itself already reads like the target
	 * language (TranslatePress stores some originals in other languages, e.g. language
	 * switcher labels). Asked once like CONFIRM_IDENTICAL, then kept for a person to look at.
	 */
	const ALREADY_TARGET = 'already_target';

	/**
	 * Soft review flag: the same words with more capitals ("Related products" → "Related
	 * Products" for German). Right for a borrowed term, wrong for plain English: asked once like
	 * CONFIRM_IDENTICAL, then kept for a person to look at.
	 */
	const CAPITALS = 'capitals_only';

	/** @var AITP_Rules */
	private $rules;

	/**
	 * Distinctive English function words (3+ letters) used to spot untranslated English
	 * in Latin-script targets.
	 *
	 * @var string[]
	 */
	private static $en_function_words = array(
		'the', 'and', 'with', 'your', 'our', 'you', 'this', 'that', 'these', 'those', 'which', 'from',
		'have', 'has', 'will', 'would', 'should', 'could', 'their', 'they', 'them', 'what', 'when',
		'where', 'while', 'into', 'than', 'then', 'there', 'here', 'about', 'after', 'before',
		'because', 'without', 'between', 'through', 'during', 'also', 'only', 'more', 'most', 'other',
		'such', 'each', 'every', 'both', 'very', 'just', 'been', 'being', 'were', 'was', 'are', 'its',
		'can', 'all', 'any', 'some', 'how', 'why', 'who', 'not', 'for', 'her', 'she', 'his', 'out',
		'over', 'under', 'does', 'did',
	);

	/**
	 * More words that show plain English in a short text (see adapted()).
	 *
	 * @var string[]
	 */
	private static $en_plain_words = array(
		'to', 'in', 'of', 'on', 'by', 'at', 'or', 'an', 'is', 'it', 'us', 'we', 'my', 'me', 'be', 'if', 'as', 'up', 'no', 'yes', 'off',
		'get', 'add', 'buy', 'see', 'shop', 'read', 'learn', 'view', 'order', 'contact', 'make', 'find', 'choose', 'download',
		'now', 'new', 'free', 'best', 'fast', 'need', 'made',
	);

	/**
	 * Words from the list above that are also ordinary words in the target language.
	 *
	 * @var array<string,string[]>
	 */
	private static $en_exempt = array(
		'de' => array( 'was', 'will', 'also' ),
		'nl' => array( 'was', 'over', 'been' ),
		'sv' => array( 'for', 'over', 'under' ),
		'da' => array( 'for', 'over', 'under' ),
		'nb' => array( 'for', 'over', 'under' ),
		'nn' => array( 'for', 'over', 'under' ),
		'no' => array( 'for', 'over', 'under' ),
		'pt' => array( 'for' ),
		'es' => array( 'has' ),
		'ro' => array( 'are' ),
		'it' => array( 'are' ),
		'tr' => array( 'her' ),
	);

	/**
	 * Short, frequent words that mark text as written in a language (two letters or more,
	 * none of them an ordinary English word), and that language's accented letters.
	 * Used only to recognise text that is already in the target language.
	 *
	 * @var array<string,array{words:string[],letters:string}>
	 */
	private static $markers = array(
		'fr' => array(
			'words'   => array( 'le', 'la', 'les', 'des', 'du', 'de', 'et', 'pour', 'avec', 'sur', 'dans', 'une', 'un', 'au', 'aux', 'est', 'sont', 'vos', 'votre', 'nos', 'notre', 'sans', 'ou', 'qui', 'que', 'nous', 'vous', 'ces', 'cette', 'leur', 'leurs', 'en' ),
			'letters' => 'àâæçéèêëîïôœùûüÿ',
		),
		'de' => array(
			'words'   => array( 'der', 'die', 'das', 'den', 'dem', 'des', 'und', 'für', 'mit', 'von', 'zu', 'zum', 'zur', 'ein', 'eine', 'einen', 'ist', 'sind', 'sie', 'wir', 'ihr', 'ihre', 'auf', 'bei', 'nach', 'oder', 'nicht', 'unser', 'unsere' ),
			'letters' => 'äöüß',
		),
		'es' => array(
			'words'   => array( 'el', 'la', 'los', 'las', 'del', 'de', 'para', 'con', 'por', 'en', 'una', 'un', 'su', 'sus', 'es', 'nuestro', 'nuestra', 'nuestros', 'que', 'más' ),
			'letters' => 'áéíóúñü¿¡',
		),
		'pt' => array(
			'words'   => array( 'de', 'da', 'dos', 'das', 'para', 'por', 'em', 'uma', 'seu', 'sua', 'seus', 'suas', 'nosso', 'nossa', 'ao', 'ou', 'que', 'mais' ),
			'letters' => 'ãõçáéíóúâêôà',
		),
		'it' => array(
			'words'   => array( 'il', 'la', 'gli', 'le', 'di', 'del', 'della', 'dei', 'con', 'una', 'un', 'che', 'sono', 'nostro', 'nostra' ),
			'letters' => 'àèéìòù',
		),
		'nl' => array(
			'words'   => array( 'de', 'het', 'een', 'en', 'uw', 'onze', 'naar', 'bij', 'niet' ),
			'letters' => 'ëï',
		),
	);

	/**
	 * @param AITP_Rules $rules Site rules.
	 */
	public function __construct( AITP_Rules $rules ) {
		$this->rules = $rules;
	}

	/**
	 * @param string $source Source string as sent to the engine.
	 * @param mixed  $target Candidate translation.
	 * @param array  $si     Source language info.
	 * @param array  $ti     Target language info.
	 * @return array{hard:string[],soft:string[],details:array<string,mixed>}
	 */
	public function check( $source, $target, array $si, array $ti ) {
		$hard    = array();
		$soft    = array();
		$details = array();

		if ( ! is_string( $target ) || trim( $target ) === '' ) {
			return self::result( array( 'empty' ), array(), array() );
		}

		$source = (string) $source;

		if ( preg_match( '~[\x00-\x08\x0B\x0C\x0E-\x1F]~', $target ) && ! preg_match( '~[\x00-\x08\x0B\x0C\x0E-\x1F]~', $source ) ) {
			$hard[] = 'control_chars';
		}

		// The answer format, a piece of the page's structured data, or TranslatePress's stand-in
		// for "%" ("1TP3T") given back as text. That stand-in also shows as a "1" before the sign:
		// "8% VLT" became "VLT 81%", "0.1%" became "0,11%" (real site, 2026-12).
		$leak = '~```|"translations"\s*:|\{\s*"id"\s*:|"@(?:context|type)"\s*:|(?<![A-Za-z])\d*TP\d+T(?![A-Za-z])~u';
		if ( ( preg_match( $leak, $target ) && ! preg_match( $leak, $source ) ) || self::percent_leak( $source, $target ) ) {
			$hard[] = 'format_leak';
		}

		// 1. Markup structure.
		$s_sig = AITP_Markup::signatures( $source );
		$t_sig = AITP_Markup::signatures( $target );
		if ( $s_sig !== $t_sig ) {
			$hard[]             = 'markup_mismatch';
			$details['markup'] = array(
				'missing' => array_slice( AITP_Text::missing_items( $s_sig, $t_sig ), 0, 5 ),
				'extra'   => array_slice( AITP_Text::missing_items( $t_sig, $s_sig ), 0, 5 ),
			);
		} elseif ( $s_sig && AITP_Markup::is_balanced( $source ) && ! AITP_Markup::is_balanced( $target ) ) {
			$hard[] = 'markup_unbalanced';
		}

		foreach ( AITP_Markup::no_translate_texts( $source ) as $inner ) {
			if ( strpos( $target, $inner ) === false ) {
				$hard[] = 'no_translate_changed';
				break;
			}
		}

		$s_raw  = AITP_Text::decode_entities( AITP_Markup::text_only( $source ) );
		$t_raw  = AITP_Text::decode_entities( AITP_Markup::text_only( $target ) );
		$s_text = AITP_Text::normalize_punct( $s_raw );
		$t_text = AITP_Text::normalize_punct( $t_raw );

		// 2. Placeholders, URLs and e-mail addresses.
		$ph  = AITP_Text::placeholder_patterns();
		$s_p = AITP_Text::matches( $s_text, $ph );
		$t_p = AITP_Text::matches( $t_text, $ph );
		if ( ! AITP_Text::same_multiset( $s_p, $t_p ) ) {
			$hard[]                   = 'placeholder_mismatch';
			$details['placeholders'] = array_slice( AITP_Text::missing_items( $s_p, $t_p ), 0, 5 );
		}
		$links = array_values( array_unique( AITP_Text::matches( $s_text, array( AITP_Text::URL_REGEX, AITP_Text::EMAIL_REGEX ) ) ) );
		foreach ( $links as $link ) {
			if ( strpos( $t_text, $link ) === false ) {
				// The source text may go on right behind the address: then $link has words or signs of the sentence
				// at its end. As it was written: "—" is a "-" in $link, and that may belong to an address.
				$as_is = $link;
				foreach ( AITP_Text::matches( $s_raw, array( AITP_Text::URL_REGEX ) ) as $raw ) {
					$as_is = AITP_Text::normalize_punct( $raw ) === $link ? $raw : $as_is;
				}
				if ( preg_match( '~[^\x00-\x7F]|\|~', $as_is ) && ! AITP_Text::addresses_not_in( $as_is, $si, $t_raw, $ti ) ) {
					continue;
				}
				$hard[]           = 'link_changed';
				$details['link'] = $link;
				break;
			}
		}

		// 3. Protected terms (brands, product names).
		$terms   = array();
		$missing = array();
		foreach ( $this->rules->protected_terms as $term ) {
			$term = trim( (string) $term );
			if ( $term === '' ) {
				continue;
			}
			$cs = AITP_Text::count_term( $s_text, $term );
			if ( $cs === 0 ) {
				continue;
			}
			$terms[] = $term;
			$ct      = AITP_Text::count_term( $t_text, $term );
			if ( $ct < $cs ) {
				$missing[] = $term;
			} elseif ( $ct > $cs ) {
				$soft[] = 'brand_added';
			}
		}
		if ( $missing ) {
			$hard[]                    = 'protected_term_missing';
			$details['missing_terms'] = $missing;
		}

		// 3b. Ordinary words written like the brand (e.g. "EYEWEAR" from "OKAY EYEWEAR").
		$case_hits = $this->brand_case_hits( $s_text, $t_text );
		if ( $case_hits ) {
			$hard[]                 = 'brand_case';
			$details['brand_case'] = $case_hits;
		}

		// 4. Protected patterns and codes.
		$needles = AITP_Text::matches( $s_text, $this->rules->patterns );
		if ( $this->rules->code_guard ) {
			$needles = array_merge( $needles, AITP_Rules::extract_codes( $s_text ) );
		}
		$needles     = array_values( array_unique( $needles ) );
		$missing_pat = array();
		foreach ( $needles as $needle ) {
			if ( AITP_Text::count_term( $t_text, $needle ) === 0 && strpos( $t_text, $needle ) === false ) {
				// "100MB" written "100 MB", as many languages do: still there.
				if ( preg_match( '~^\d+(?:[.,]\d+)?[A-Za-z]{1,4}$~', $needle ) && strpos( (string) preg_replace( '~(?<=\d)[\s\x{00A0}\x{202F}]+(?=\p{L})~u', '', $t_text ), $needle ) !== false ) {
					continue;
				}
				$missing_pat[] = $needle;
			}
		}
		if ( $missing_pat ) {
			$hard[]                       = 'protected_pattern_missing';
			$details['missing_patterns'] = array_slice( $missing_pat, 0, 5 );
		}

		if ( $this->rules->size_guard && AITP_Rules::is_size_string( $s_text ) && AITP_Text::squash( $s_text ) !== AITP_Text::squash( $t_text ) ) {
			$hard[] = 'size_changed';
		}

		// Text used for language analysis: everything that legitimately stays unchanged is removed.
		$s_an = $this->analysis_text( $s_text, $terms, $needles, $links );
		$t_an = $this->analysis_text( $t_text, $terms, $needles, $links );

		// 5. Numbers. 万/千/亿 are written out on the CJK side ("1万" = "10,000"); a time that
		// only moved from 12- to 24-hour writing ("5pm" → "17 Uhr") is not a lost number.
		// The other side writes them as words: "1亿" = "100 million", "3000万" = "30 million".
		$cjk   = array( 'ja', 'zh', 'ko' );
		$s_cjk = in_array( $si['base'], $cjk, true );
		$t_cjk = in_array( $ti['base'], $cjk, true );
		$s_num = array_values( array_unique( AITP_Text::numbers( $s_cjk ? AITP_Text::expand_cjk_units( $s_an ) : ( $t_cjk ? AITP_Text::expand_number_words( $s_an, $si['base'] ) : $s_an ) ) ) );
		$t_num = AITP_Text::numbers( $t_cjk ? AITP_Text::expand_cjk_units( $t_an ) : $t_an );
		if ( $s_cjk || $t_cjk ) {
			// A number word kept as it is ("10 Million Club 会員"), or written out on the other side.
			// (After the units: the bare "300" of "300万" is not a number of its own.)
			$t_num = array_merge( $t_num, AITP_Text::numbers( AITP_Text::expand_number_words( $t_cjk ? AITP_Text::expand_cjk_units( $t_an ) : $t_an, $ti['base'] ) ) );
		}
		if ( $t_cjk ) {
			// Several units, or numerals in characters: "3千万", "1万2千", "三万", "十大", "五种颜色".
			foreach ( AITP_Text::cjk_numbers( $t_an, true ) as $p ) {
				if ( $p['value'] !== null ) {
					$t_num[] = $p['value'];
				}
			}
		}
		$lost  = array_values( array_diff( $s_num, $t_num ) );
		if ( $lost && preg_match( '~\d\s*(?:p\.?\s?m\b|p\.m\.)~i', $s_an ) ) {
			$lost = array_values(
				array_filter(
					$lost,
					function ( $n ) use ( $t_num ) {
						return ! ( (int) $n >= 1 && (int) $n <= 12 && in_array( (string) ( (int) $n + 12 ), $t_num, true ) );
					}
				)
			);
		}
		$fine = false;
		if ( $lost && $s_cjk ) {
			// The same on the source side. For each number written with units: what it is worth,
			// and what reading it one unit at a time made of it ("3千万" was read as 3000).
			$open = array();
			foreach ( AITP_Text::cjk_numbers( $s_an ) as $p ) {
				$read = AITP_Text::numbers( AITP_Text::expand_cjk_units( $p['text'] ) );
				if ( $p['value'] !== null && in_array( $p['value'], $t_num, true ) ) {
					// Said right, in other words: nothing is lost.
					$lost = array_values( array_diff( $lost, array_diff( $read, array( $p['value'] ) ) ) );
				} elseif ( array_intersect( $lost, array_merge( $read, array( (string) $p['value'] ) ) ) ) {
					$open[] = array_merge( $p, array( 'read' => $read ) );
				}
			}
			// What is left may be written in words ("1.2亿" → "well over a hundred million"): that
			// is for a person, not refused. Only if every lost number is such a one, there is a
			// number word for each, and its bare digits are not what the translation says
			// ("300万" given as "300" is ten thousand times less).
			$w     = 'hundreds?|thousands?|millions?|billions?|trillions?|mille|milliers?|milliards?|tausend|millionen|milliarden|millones|millón|milhões|milhão|milhares|mila|milioni|miliardi|тысяч\w*|миллион\w*|миллиард\w*' . ( $ti['base'] === 'es' ? '|miles' : '' );
			$words = (int) preg_match_all( '~(?<!\d)(?<!\d[\s\x{00A0}])\b(?:' . $w . ')\b(?:\s+(?:(?:of|de|von|di)\s+)?(?:' . $w . ')\b)*~iu', $t_an );
			if ( $lost && $open && $words >= count( $open ) ) {
				$from = array();
				$bare = array();
				foreach ( $open as $p ) {
					$from = array_merge( $from, $p['read'], array( (string) $p['value'] ) );
					$bare = array_merge( $bare, AITP_Text::numbers( $p['text'] ) );
				}
				$fine = ! array_diff( $lost, $from ) && ! array_intersect( $bare, $t_num );
			}
		}
		if ( $lost ) {
			if ( $fine ) {
				$soft[] = 'number_format';
			} else {
				$hard[] = 'number_mismatch';
			}
			$details['missing_numbers'] = array_slice( $lost, 0, 5 );
		}

		// 6. Writing systems. Skipped for a language this plugin does not know (its writing
		// system is unknown). A short name in a third writing system returned as is (a language
		// switcher's "العربية" on an English site) is not left-over source text.
		$s_scripts = AITP_Text::script_counts( $s_an );
		$t_scripts = AITP_Text::script_counts( $t_an );
		$identical = AITP_Text::fold( $s_text ) === AITP_Text::fold( $t_text );
		$short     = count( preg_split( '~\s+~u', trim( $s_an ), -1, PREG_SPLIT_NO_EMPTY ) ) <= 3;
		foreach ( empty( $ti['known'] ) ? array() : $t_scripts as $script => $n ) {
			if ( $script === 'Latin' || in_array( $script, $ti['scripts'], true ) ) {
				continue;
			}
			if ( $identical && $short && ! in_array( $script, $si['scripts'], true ) ) {
				continue;
			}
			// Greek letters standing alone are symbols: "Delta E" as "ΔE", "beta-titanium" as "βチタン".
			if ( $script === 'Greek' && ! preg_match( '~\p{Greek}\p{M}*\p{Greek}~u', $t_an ) ) {
				continue;
			}
			if ( empty( $s_scripts[ $script ] ) ) {
				$hard[]                    = 'foreign_script';
				$details['foreign_script'] = $script;
				break;
			}
			// Words quoted from another language in the source ("a VAT invoice (增值税发票)") are kept
			// on purpose, as they are. Not the source language's own writing, not a source mostly
			// written in this script, nothing in this script that the source does not have, and not
			// the whole answer (only the quoted words given back for "VAT invoice (增值税发票)").
			$quoted = ! in_array( $script, $si['scripts'], true ) && 2 * $s_scripts[ $script ] <= array_sum( $s_scripts )
				&& $n <= $s_scripts[ $script ] && array_sum( $t_scripts ) > $n && AITP_Text::runs_within( $script, $t_an, $s_an );
			if ( ! $quoted && $n >= max( 4, 0.2 * $s_scripts[ $script ] ) ) {
				$hard[]                   = 'source_residue';
				$details['residue_script'] = $script;
				break;
			}
		}

		// 6b. Traditional / Simplified Chinese written in the other form; Korean without Hangul.
		$wrong = self::wrong_script( $t_an, $ti, $t_scripts, $identical, $s_an );
		if ( $wrong !== '' ) {
			if ( $wrong === 'no_kana' ) {
				$soft[] = $wrong;
			} else {
				$hard[] = $wrong;
			}
		}

		// 7. Untranslated source text.
		$untranslated = $this->untranslated( $s_text, $t_text, $s_an, $t_an, $si, $ti );
		if ( $untranslated === self::CONFIRM_IDENTICAL ) {
			$soft[] = self::CONFIRM_IDENTICAL;
		} elseif ( $untranslated === self::ALREADY_TARGET || $untranslated === self::CAPITALS ) {
			$soft[] = self::CONFIRM_IDENTICAL;
			$soft[] = $untranslated;
		} elseif ( $untranslated !== '' ) {
			$hard[] = $untranslated;
		}

		// 8. Length and completeness.
		$sl = AITP_Text::letter_count( $s_an );
		$tl = AITP_Text::letter_count( $t_an );
		if ( $sl >= 3 && $tl === 0 && $s_an !== '' && ! $needles && ! $terms ) {
			$hard[] = 'no_letters';
		} elseif ( $sl >= 20 ) {
			$expected = $sl * ( $ti['factor'] / max( 0.1, $si['factor'] ) );
			$ratio    = $tl / max( 1, $expected );
			$min      = $sl >= 80 ? 0.45 : 0.35;
			if ( $ratio < $min ) {
				$hard[] = 'too_short';
			} elseif ( $ratio > 3.0 && $tl > $expected + 30 ) {
				$hard[] = 'too_long';
			}
			$details['length_ratio'] = round( $ratio, 2 );
		}
		if ( $sl >= 200 && ! in_array( $ti['script'], array( 'Thai', 'Laoo', 'Khmr' ), true ) ) {
			$ss = AITP_Text::sentence_count( $s_an );
			$ts = AITP_Text::sentence_count( $t_an );
			if ( $ss >= 4 && $ts < (int) ceil( $ss * 0.5 ) ) {
				$hard[]                = 'sentences_missing';
				$details['sentences'] = array( $ss, $ts );
			}
		}

		// 9. Glossary (soft).
		foreach ( $this->rules->glossary_for( $s_text, $ti ) as $rule ) {
			if ( $rule['require'] ) {
				$ok = false;
				foreach ( $rule['require'] as $form ) {
					if ( AITP_Rules::contains_form( $t_text, $form ) ) {
						$ok = true;
						break;
					}
				}
				if ( ! $ok ) {
					$soft[]                  = 'glossary_required';
					$details['glossary'][] = $rule['term'];
				}
			}
			foreach ( $rule['forbid'] as $form ) {
				if ( AITP_Rules::contains_form( $t_text, $form ) && ! AITP_Rules::contains_form( $s_text, $form ) ) {
					$soft[]                  = 'glossary_forbidden';
					$details['glossary'][] = $rule['term'] . ' !' . $form;
				}
			}
		}

		// 10. Added claims (soft).
		if ( $this->rules->claim_checks ) {
			$t_con = AITP_Claims::concepts_in( $t_an, $ti['base'], true );
			$s_con = AITP_Claims::concepts_in( $s_an, $si['base'] );
			if ( is_array( $t_con ) && is_array( $s_con ) ) {
				foreach ( array_diff( $t_con, $s_con ) as $concept ) {
					$soft[] = 'added_claim:' . $concept;
				}
			}
		}

		return self::result( $hard, $soft, $details );
	}

	/**
	 * @param string   $text    Plain text.
	 * @param string[] $terms   Protected terms present in the source.
	 * @param string[] $needles Protected pattern matches and codes.
	 * @param string[] $links   Addresses of the source. Taken out as they are: in "https://example.com/をご覧ください" nothing else tells where the address ends.
	 * @return string
	 */
	private function analysis_text( $text, array $terms, array $needles, array $links = array() ) {
		$text = AITP_Text::remove_longest( $text, $links );
		$text = AITP_Text::remove( $text, array_merge( AITP_Text::placeholder_patterns(), array( AITP_Text::URL_REGEX, AITP_Text::EMAIL_REGEX ) ) );
		foreach ( $terms as $t ) {
			$text = AITP_Text::remove_term( $text, $t );
		}
		$text = AITP_Text::remove_longest( $text, $needles );
		return trim( (string) preg_replace( '~\s+~u', ' ', $text ) );
	}

	/**
	 * Detect ordinary words written in a multi-word brand's capitals.
	 *
	 * @param string $s_text Source text.
	 * @param string $t_text Target text.
	 * @return string[]
	 */
	private function brand_case_hits( $s_text, $t_text ) {
		$hits = array();
		foreach ( $this->rules->protected_terms as $term ) {
			$words = preg_split( '~\s+~u', trim( (string) $term ) );
			if ( count( $words ) < 2 ) {
				continue;
			}
			$s_rest = AITP_Text::remove_term( $s_text, $term );
			$t_rest = AITP_Text::remove_term( $t_text, $term );
			foreach ( $words as $w ) {
				if ( AITP_Text::len( $w ) < 4 || ! preg_match( '~^[\p{Lu}\p{N}&.-]+$~u', $w ) || ! preg_match( '~\p{Lu}~u', $w ) ) {
					continue;
				}
				if ( AITP_Text::count_term( $t_rest, $w ) > AITP_Text::count_term( $s_rest, $w ) ) {
					$hits[] = $w;
				}
			}
		}
		return array_values( array_unique( $hits ) );
	}

	/**
	 * Whether a capitalised English text reads like a headline or question rather than a name:
	 * ends with ? or !, has two or more function words ("How … Your …"), or seven words or more.
	 *
	 * @param string $s Text.
	 * @return bool
	 */
	private function sentence_like( $s ) {
		if ( preg_match( '~[?!؟]\s*$~u', $s ) ) {
			return true;
		}
		$all = preg_match_all( '~\p{L}+~u', $s, $m ) ? $m[0] : array();
		if ( count( $all ) >= 7 ) {
			return true;
		}
		$fw = 0;
		foreach ( $all as $w ) {
			if ( in_array( AITP_Text::lower( $w ), self::$en_function_words, true ) ) {
				$fw++;
			}
		}
		return $fw >= 2;
	}

	/**
	 * The same words, but written the way the target language writes them: German joins and
	 * capitalises borrowed nouns ("SKU management" → "SKU-Management", "landed cost" → "Landed
	 * Cost"), Spanish opens a question ("¿Reversible?"), French spaces it ("Certifications ?").
	 * That can be a translation. The model is asked once more, like for a name left as it is;
	 * where only capitals were added, a person should look as well.
	 *
	 * Only these signs count. English copied with other quotes, dashes or a small hyphen
	 * ("Contact sales-team") is still untranslated, and so is anything with a plain English word.
	 *
	 * @param string $s    Source text.
	 * @param string $t    Translation (same words as the source).
	 * @param string $s_an Source, analysis text.
	 * @param array  $ti   Target info.
	 * @return string '' (no), CONFIRM_IDENTICAL or CAPITALS.
	 */
	private function adapted( $s, $t, $s_an, array $ti ) {
		$all = preg_match_all( '~\p{L}+~u', $s_an, $m ) ? array_map( array( 'AITP_Text', 'lower' ), $m[0] ) : array();
		if ( count( $all ) > 5 || array_intersect( $all, self::$en_function_words ) || array_intersect( $all, self::$en_plain_words ) ) {
			return '';
		}
		$n = function ( $re, $x ) {
			return (int) preg_match_all( $re, $x );
		};
		$s = AITP_Text::normalize_punct( $s );
		$t = AITP_Text::normalize_punct( $t );
		switch ( $ti['base'] ) {
			case 'de':
				$cap = '~(?<![\p{L}\p{N}\'’])\p{Lu}~u';
				if ( $n( $cap, $t ) <= $n( $cap, $s ) || $n( '~-\p{Ll}~u', $t ) > $n( '~-\p{Ll}~u', $s ) ) {
					return '';
				}
				return $n( '~\p{L}-\p{Lu}~u', $t ) > $n( '~\p{L}-\p{Lu}~u', $s ) ? self::CONFIRM_IDENTICAL : self::CAPITALS;
			case 'es':
				return $n( '~[¿¡]~u', $t ) > $n( '~[¿¡]~u', $s ) ? self::CONFIRM_IDENTICAL : '';
			case 'fr':
				return $n( '~\s[?!:;]~u', $t ) > $n( '~\s[?!:;]~u', $s ) ? self::CONFIRM_IDENTICAL : '';
		}
		return '';
	}

	/**
	 * Whether a text shows clear signs of being written in the target language already and
	 * none of being English when the source language is English.
	 *
	 * Latin-script targets: at least one marker word or accented letter of the target language
	 * and no distinctive English function word. Other targets: more letters in the target's
	 * writing system than Latin letters, when the source language uses a different one.
	 *
	 * @param string $s  Source text without markup and protected terms.
	 * @param array  $si Source language info.
	 * @param array  $ti Target language info.
	 * @return bool
	 */
	private function already_in_target( $s, array $si, array $ti ) {
		if ( ! in_array( 'Latin', $ti['scripts'], true ) ) {
			if ( array_intersect( $si['scripts'], $ti['scripts'] ) ) {
				return false;
			}
			$counts = AITP_Text::script_counts( $s );
			$own    = 0;
			foreach ( $ti['scripts'] as $sc ) {
				$own += isset( $counts[ $sc ] ) ? $counts[ $sc ] : 0;
			}
			return $own > 0 && $own > ( isset( $counts['Latin'] ) ? $counts['Latin'] : 0 );
		}
		if ( ! isset( self::$markers[ $ti['base'] ] ) || ! in_array( 'Latin', $si['scripts'], true ) ) {
			return false;
		}
		$words = array_map( array( 'AITP_Text', 'lower' ), AITP_Text::latin_words( $s, 2 ) );
		if ( ! $words ) {
			return false;
		}
		if ( $si['base'] === 'en' ) {
			$exempt = isset( self::$en_exempt[ $ti['base'] ] ) ? self::$en_exempt[ $ti['base'] ] : array();
			foreach ( $words as $w ) {
				if ( in_array( $w, self::$en_function_words, true ) && ! in_array( $w, $exempt, true ) ) {
					return false;
				}
			}
		} elseif ( isset( self::$markers[ $si['base'] ] ) ) {
			// Source language with its own markers: words shared by both languages prove nothing.
			$own = array_diff( self::$markers[ $ti['base'] ]['words'], self::$markers[ $si['base'] ]['words'] );
			return (bool) array_intersect( $words, $own );
		}
		$m = self::$markers[ $ti['base'] ];
		if ( array_intersect( $words, $m['words'] ) ) {
			return true;
		}
		return (bool) preg_match( '~[' . $m['letters'] . ']~u', AITP_Text::lower( $s ) );
	}

	/** Characters used only in Simplified Chinese. */
	const SIMPLIFIED_ONLY = '们这个为说时会对发经过还进现么样买卖产东车门问间听见边让给关于开实质请应专业订单运费选购级标务图类条确认联网电话简镜销货优颜设计场帮欢';

	/** Their Traditional forms. */
	const TRADITIONAL_ONLY = '們這個為說時會對發經過還進現麼樣買賣產東車門問間聽見邊讓給關於開實質請應專業訂單運費選購級標務圖類條確認聯網電話簡鏡銷貨優顏設計場幫歡';

	/**
	 * Characters of Chinese that Japanese does not write: Simplified forms (not the ones Japanese
	 * shares, like 会 or 条) and words of Chinese grammar.
	 */
	const NOT_JAPANESE = '们这个为说时对发经过还进现么样买卖产东车门问间听见边让给关开实质请应专业订单运费选购级标务图类确认联网电话简镜销货优颜设计场帮欢儿岁动长无护击测试检验证书报厂价钱适远达连较轻软转输赛贸资贴账调课该详语读谁访评识许记讨议规视览观补虽蓝药节艺脸脑纸线组细终结络统继绩续维缩罚肤胜'
		. '响险获劳择举扩摄权归满稳丝兴卫丰赖辩递迟邻释显驱盐龙总压处变译铁觉从乐气广济营库环态构档饰风飞饮马鱼鸟齐齿龄层带师岛币团园围圆坏块坚备复够头夹夺奋奖妇妈娱孙宠审宪宽寻导尔尘尝'
		. '你您她它們這吗嗎呢吧啊哪怎麼很啦嘛咱沒妳哦喔呀嗯啥';

	/**
	 * Traditional forms Japanese writes another way (兒 for 児, 對 for 対). One of them makes
	 * all-kanji text Chinese, except those of NAME_FORMS: with only those, it is looked at.
	 */
	const OLD_FORMS = '會國學體實關點當發經應專產樣聽賣邊圖單條歡幫顏讓萬號區總壓廠價處變證讀譯歲鐵雙雖觀覺輕轉醫隨與對說兒從來樂氣廣濟險驗檢獨勞擇擔據舉擴攝斷舊權歸殘滿灣燈爭狀獻畫盡禮稱穩絲繼續聲臺藝蟲裝覽譽豐賴辯遞遲鄰釋顯驅鹽麥黃黨屬';

	/** Old forms Japanese still writes in names of people, schools and companies. */
	const NAME_FORMS = '會國學體實應廣圓讀賣醫藝萬樂濟聲豐黨邊龍澤濱齋榮德惠靜獨鐵雙來臺灣舊畫禮';

	/**
	 * Whether a percentage of the source shows with a "1" pushed in before its sign and the
	 * percentage itself is gone ("8%" → "81%", "0.1%" → "0,11 %").
	 *
	 * @param string $source Source.
	 * @param string $target Translation.
	 * @return bool
	 */
	private static function percent_leak( $source, $target ) {
		if ( strpos( $source, '%' ) === false || ! preg_match_all( '~(?<![\d.,])(\d+)(?:[.,](\d+))?\s?%~u', AITP_Text::normalize_digits( $source ), $m, PREG_SET_ORDER ) ) {
			return false;
		}
		$t   = AITP_Text::normalize_digits( $target );
		$own = array();
		foreach ( $m as $p ) {
			$own[ $p[1] . ( isset( $p[2] ) && $p[2] !== '' ? '.' . $p[2] : '' ) ] = true;
		}
		foreach ( $m as $p ) {
			$num = preg_quote( $p[1], '~' ) . ( isset( $p[2] ) && $p[2] !== '' ? '[.,]' . preg_quote( $p[2], '~' ) : '' );
			$pct = '[\s\x{00A0}\x{202F}]?[%٪％]';
			if ( isset( $own[ $p[1] . ( isset( $p[2] ) && $p[2] !== '' ? '.' . $p[2] : '' ) . '1' ] ) ) {
				continue; // "from 1% to 11%": the source has that percentage itself.
			}
			if ( preg_match( '~(?<![\d.,])' . $num . '1' . $pct . '~u', $t ) && ! preg_match( '~(?<![\d.,])' . $num . $pct . '~u', $t ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Writing-system problems within one language: 'wrong_script' (hard), 'no_kana' (soft)
	 * or ''.
	 *
	 * @param string $t_an      Translation (analysis text).
	 * @param array  $ti        Target info.
	 * @param array  $t_scripts Script counts of the translation.
	 * @param bool   $identical Translation equals the source.
	 * @param string $s_an      Source (analysis text).
	 * @return string
	 */
	private static function wrong_script( $t_an, array $ti, array $t_scripts, $identical, $s_an = '' ) {
		if ( $ti['base'] === 'zh' && in_array( $ti['script'], array( 'Hans', 'Hant' ), true ) ) {
			$other = $ti['script'] === 'Hant' ? self::SIMPLIFIED_ONLY : self::TRADITIONAL_ONLY;
			$hits  = preg_match_all( '~[' . $other . ']~u', $t_an );
			return $hits >= 2 ? 'wrong_script' : '';
		}
		$han = isset( $t_scripts['Han'] ) ? $t_scripts['Han'] : 0;
		if ( $ti['base'] === 'ko' && $han >= 2 && empty( $t_scripts['Hangul'] ) ) {
			return 'wrong_script';
		}
		if ( $ti['base'] === 'ja' && ! $identical && $han >= 6 && empty( $t_scripts['Hiragana'] ) && empty( $t_scripts['Katakana'] ) ) {
			// A character Japanese does not write makes it Chinese for sure ("儿童戴眼镜时应避免哪些
			// 危险行为？"), unless the source has it too (a quoted Chinese name). Long all-kanji
			// Japanese exists ("紫外線透過率、屈折力、光学放射線安全性"): that is only looked at.
			if ( preg_match_all( '~[' . self::NOT_JAPANESE . ']~u', $t_an, $m ) ) {
				foreach ( array_unique( $m[0] ) as $ch ) {
					if ( strpos( $s_an, $ch ) === false ) {
						return 'wrong_script';
					}
				}
			}
			// Traditional Chinese ("輸入時如何避免劣質 OEM 兒童太陽眼鏡？"): an old form Japanese no
			// longer writes. Not the ones it keeps in names (慶應義塾大学, 國學院大學醫學部, 獨協医科大学).
			if ( preg_match_all( '~[' . self::OLD_FORMS . ']~u', $t_an, $m ) ) {
				$old = array_filter(
					array_unique( $m[0] ),
					function ( $ch ) use ( $s_an ) {
						return strpos( $s_an, $ch ) === false;
					}
				);
				$sure = array_filter(
					$old,
					function ( $ch ) {
						return mb_strpos( self::NAME_FORMS, $ch, 0, 'UTF-8' ) === false;
					}
				);
				// (A rare name written the old way, 鹽竈神社, is taken for Chinese too: translated
				// once more it comes back the same, where Chinese left on a Japanese page stays wrong.)
				if ( $sure ) {
					return 'wrong_script';
				}
			}
			return 'no_kana';
		}
		return '';
	}

	/**
	 * @return string '' when fine, a hard code, CONFIRM_IDENTICAL, ALREADY_TARGET or CAPITALS.
	 */
	private function untranslated( $s_text, $t_text, $s_an, $t_an, array $si, array $ti ) {
		if ( $si['base'] === $ti['base'] ) {
			return '';
		}
		$words       = preg_match_all( '~\p{L}{3,}~u', $s_an, $m ) ? $m[0] : array();
		$lower_words = array();
		$name_words  = array();
		foreach ( $words as $w ) {
			if ( preg_match( '~^\p{Ll}+$~u', $w ) ) {
				$lower_words[] = $w;
			} elseif ( ! preg_match( '~^\p{Lu}+$~u', $w ) ) {
				$name_words[] = $w; // Capitalised: could be a name or a title-cased phrase.
			}
		}

		if ( AITP_Text::fold( $s_text ) === AITP_Text::fold( $t_text ) ) {
			// File names, slugs and identifiers (no spaces, with _ / \ or a file extension).
			$st = trim( $s_text );
			if ( ! preg_match( '~\s~u', $st ) && preg_match( '~[_/\\\\]|\.[A-Za-z0-9]{2,5}$~u', $st ) ) {
				return '';
			}
			// Source languages without capital letters (Chinese, Japanese, Arabic …): text in
			// the source language's own writing system returned unchanged is untranslated, at
			// any length. Chinese ↔ Japanese share Han characters: short names may stay.
			$s_counts = AITP_Text::script_counts( $s_an );
			$own      = 0;
			foreach ( $si['scripts'] as $sc ) {
				if ( $sc !== 'Latin' && isset( $s_counts[ $sc ] ) ) {
					$own += $s_counts[ $sc ];
				}
			}
			if ( $own > 0 ) {
				if ( ! array_intersect( $si['scripts'], $ti['scripts'] ) || $ti['base'] === 'ko' ) {
					return 'untranslated';
				}
				return $own >= 6 ? 'untranslated' : self::CONFIRM_IDENTICAL;
			}
			// A non-Latin source site with English strings, translated into English: those
			// strings are already in the target language.
			if ( $ti['base'] === 'en' && ! in_array( 'Latin', $si['scripts'], true ) && AITP_Text::latin_words( $s_an, 2 ) ) {
				return self::ALREADY_TARGET;
			}
			// Text that is already in the target language (no English function word, clear
			// signs of the target language): ask once, then keep it for review. Real English
			// left unchanged still falls through to the hard rules below.
			if ( $this->already_in_target( $s_an, $si, $ti ) ) {
				return self::ALREADY_TARGET;
			}
			$adapted = $this->adapted( $s_text, $t_text, $s_an, $ti );
			if ( $adapted !== '' ) {
				return $adapted;
			}
			if ( count( $lower_words ) >= 2 || ( count( $lower_words ) >= 1 && count( $words ) >= 2 ) ) {
				return 'untranslated';
			}
			if ( $si['base'] === 'en' && $this->sentence_like( $s_an ) ) {
				return 'untranslated'; // Title-cased headline or question, not a name.
			}
			if ( $lower_words || $name_words ) {
				return self::CONFIRM_IDENTICAL;
			}
			return '';
		}

		$t_is_latin = in_array( 'Latin', $ti['scripts'], true );
		if ( $t_is_latin ) {
			if ( $si['base'] !== 'en' ) {
				return '';
			}
			$s_tokens = AITP_Text::latin_words( $s_an, 2 );
			if ( count( $s_tokens ) < 6 ) {
				return '';
			}
			$exempt = isset( self::$en_exempt[ $ti['base'] ] ) ? self::$en_exempt[ $ti['base'] ] : array();
			$t_tok  = array_map( array( 'AITP_Text', 'lower' ), AITP_Text::latin_words( $t_an, 3 ) );
			$hits   = 0;
			foreach ( $t_tok as $w ) {
				if ( in_array( $w, self::$en_function_words, true ) && ! in_array( $w, $exempt, true ) ) {
					$hits++;
				}
			}
			if ( $hits >= 3 && $hits / max( 1, count( $t_tok ) ) >= 0.15 ) {
				return 'english_residue';
			}
			return '';
		}

		// Non-Latin target: lower-case source words copied into the translation.
		$src_low = array();
		foreach ( AITP_Text::latin_words( $s_an, 3 ) as $w ) {
			if ( preg_match( '~^\p{Ll}+$~u', $w ) ) {
				$src_low[ $w ] = true;
			}
		}
		if ( ! $src_low ) {
			return '';
		}
		$copied = 0;
		foreach ( AITP_Text::latin_words( $t_an, 3 ) as $w ) {
			if ( isset( $src_low[ AITP_Text::lower( $w ) ] ) ) {
				$copied++;
			}
		}
		if ( $copied >= 4 && $copied >= 0.25 * count( $src_low ) ) {
			return 'english_residue';
		}
		return '';
	}

	/**
	 * @return array{hard:string[],soft:string[],details:array}
	 */
	private static function result( array $hard, array $soft, array $details ) {
		return array(
			'hard'    => array_values( array_unique( $hard ) ),
			'soft'    => array_values( array_unique( $soft ) ),
			'details' => $details,
		);
	}

	/**
	 * Instruction sent back to the model when a translation is retried.
	 *
	 * @param string $code  Problem code.
	 * @param array  $details Details from check().
	 * @param array  $ti    Target language info.
	 * @return string
	 */
	public static function hint( $code, array $details, array $ti ) {
		$lang = $ti['name'];
		if ( strpos( $code, 'added_claim:' ) === 0 ) {
			return 'Do not add claims, promises or intensifiers that are not in the source (' . substr( $code, 12 ) . ').';
		}
		switch ( $code ) {
			case 'empty':
			case 'no_letters':
				return 'Return a complete translation of the text.';
			case 'markup_mismatch':
			case 'markup_unbalanced':
				return 'Keep every HTML tag and attribute exactly as in the source; only translate the text between tags.';
			case 'no_translate_changed':
				return 'Text inside elements marked translate="no" or notranslate must stay unchanged.';
			case 'placeholder_mismatch':
				return 'Keep placeholders, shortcodes and tokens exactly as in the source.';
			case 'link_changed':
				return 'Keep URLs and e-mail addresses exactly as in the source.';
			case 'protected_term_missing':
				return 'Keep these terms exactly as written: ' . implode( ', ', isset( $details['missing_terms'] ) ? $details['missing_terms'] : array() ) . '.';
			case 'brand_case':
				return 'Ordinary words must be translated normally; do not write them in capital letters like the brand name (' . implode( ', ', isset( $details['brand_case'] ) ? $details['brand_case'] : array() ) . ').';
			case 'protected_pattern_missing':
				return 'Copy these codes and references unchanged: ' . implode( ', ', isset( $details['missing_patterns'] ) ? $details['missing_patterns'] : array() ) . '.';
			case 'size_changed':
				return 'Size codes (XS, S, M, L, XL …) must stay exactly as in the source.';
			case 'number_mismatch':
			case 'number_format':
				return 'Keep every number from the source, written with digits' . ( ! empty( $details['missing_numbers'] ) ? ' (missing: ' . implode( ', ', $details['missing_numbers'] ) . ')' : '' ) . '.';
			case 'foreign_script':
			case 'source_residue':
				return 'Write only in ' . $lang . '; remove characters from other writing systems.';
			case 'wrong_script':
				return 'Write in ' . $lang . ' with its own characters' . ( $ti['base'] === 'zh' ? ( $ti['script'] === 'Hant' ? ' (Traditional Chinese characters, not Simplified)' : ' (Simplified Chinese characters, not Traditional)' ) : '' ) . '.';
			case 'no_kana':
				return 'Write natural Japanese, with hiragana and katakana where Japanese uses them; do not answer in Chinese.';
			case 'untranslated':
			case 'english_residue':
				return 'Translate all of the text into ' . $lang . '; keep only names, brands and codes unchanged.';
			case self::CONFIRM_IDENTICAL:
			case self::ALREADY_TARGET:
			case self::CAPITALS:
				return 'Your previous answer was identical to the source. If this is a name, brand or code that must stay unchanged, or the text is already written in ' . $lang . ', return it unchanged; otherwise translate it into ' . $lang . '.';
			case 'too_short':
			case 'sentences_missing':
				return 'Translate the whole text completely. Do not shorten, summarise or skip sentences.';
			case 'too_long':
				return 'Do not add content that is not in the source.';
			case 'glossary_required':
			case 'glossary_forbidden':
				return 'Follow the glossary entries for this text.';
			case 'brand_added':
				return 'Do not add brand names that are not in the source.';
			case 'format_leak':
			case 'control_chars':
				return 'Return only the translated text inside the JSON "text" field.';
			default:
				return 'Translate faithfully and completely.';
		}
	}
}

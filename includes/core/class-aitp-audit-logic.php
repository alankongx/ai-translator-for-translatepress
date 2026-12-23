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
	const TIER_A_CODES = array( 'empty', 'untranslated', 'english_residue', 'too_short', 'sentences_missing', 'no_letters', 'protected_term_missing', 'placeholder_mismatch', 'link_changed', 'markup_mismatch', 'markup_unbalanced', 'no_translate_changed', 'foreign_script', 'source_residue', 'wrong_script', 'format_leak', 'control_chars', 'ai_mismatch', 'code_changed' );

	/** Codes a page visit cannot repair: always for a person. */
	const TIER_B_FORCE = array( 'structured_broken' );

	/** Codes that alone are only a hint (rows next to errors). */
	const TIER_REF_CODES = array( 'near_misaligned' );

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
		list( $src, $tgt ) = self::as_stored( $original, $translated );
		$res               = $v->check( $src, $tgt, $si, $ti );
		$soft              = array_values( array_diff( $res['soft'], array( AITP_Validator::CONFIRM_IDENTICAL ) ) );
		if ( in_array( 'protected_pattern_missing', $res['hard'], true ) && AITP_Rules::is_code_only( $src ) ) {
			$res['hard'][] = 'code_changed';
		}
		if ( $res['hard'] ) {
			return array( 'severity' => self::ERROR, 'codes' => array_values( array_unique( array_merge( $res['hard'], $soft ) ) ), 'details' => self::small( $res['details'] ) );
		}
		if ( $soft ) {
			return array( 'severity' => self::REVIEW, 'codes' => $soft, 'details' => self::small( $res['details'] ) );
		}
		// Left exactly as the original. Fine for a name; for a phrase of several words it may
		// be untranslated text the rules cannot prove (titles full of codes and brands).
		if ( in_array( AITP_Validator::CONFIRM_IDENTICAL, $res['soft'], true ) && preg_match_all( '~\p{L}{2,}~u', AITP_Markup::text_only( $src ) ) >= 3 ) {
			return array( 'severity' => self::SUSPECT, 'codes' => array( 'identical' ), 'details' => array() );
		}
		return null;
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
	 * Only for this wrapper, and only when the translation has real tags and no escaped ones: a
	 * translation that lost its tags, or has other tags, is still found.
	 *
	 * @param string $original   Original text.
	 * @param string $translated Stored translation.
	 * @return string[] Original, translation.
	 */
	public static function as_stored( $original, $translated ) {
		$tag = '~&(?:lt|\#0*60|\#x0*3c);/?[a-z]~i';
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
		$others = array_values( array_intersect( $codes, array( 'ai_mismatch', 'shared_translation', 'near_misaligned', 'imported', 'auto_retried' ) ) );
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


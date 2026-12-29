<?php
/**
 * Text helpers shared by the validator, segmenter and batcher. Pure PHP.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Text {

	// Signs that never belong to an address: "…" and the punctuation of Chinese and Japanese.
	const CJK_MARKS = '\x{2026}\x{3001}\x{3002}\x{3008}-\x{3011}\x{3014}-\x{301B}\x{FF01}\x{FF08}\x{FF09}\x{FF0C}\x{FF1A}\x{FF1B}\x{FF1F}\x{FF3B}\x{FF3D}\x{FF5B}\x{FF5D}\x{FF61}-\x{FF64}';

	// Scripts that put no space between an address and the word after it ("https://example.comをご覧ください").
	const NO_SPACE = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

	// Stops at quotes of any kind and at an unbalanced ")" (markdown links), never ends on punctuation.
	// Letters of those scripts are part of an address after "/", "=" and the like, not right after a
	// Latin letter or digit; and no "\b" in front: right after them there is no word boundary.
	const URL_REGEX   = '~(?<![A-Za-z0-9_])(?:https?://|www\.)(?:[^\s<>"\'“”‘’«»()\[\]' . self::CJK_MARKS . self::NO_SPACE . ']|(?<![A-Za-z0-9])(?![' . self::CJK_MARKS . '])[' . self::NO_SPACE . ']|\([^\s<>"\'()]*\))*(?:[^\s<>"\'“”‘’«»()\[\].,;:!?}' . self::CJK_MARKS . self::NO_SPACE . ']|(?<![A-Za-z0-9])(?![' . self::CJK_MARKS . '])[' . self::NO_SPACE . ']|\([^\s<>"\'()]*\))~iu';
	const EMAIL_REGEX = '~[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}~u';

	// A sign that is no letter, mark or digit of any script (،  ।  —  ～  ★, an emoji, a zero-width space), and "|".
	// URL_REGEX takes it in, but behind an address it belongs to the sentence as a rule.
	const NO_ADDRESS = '~[^\x00-\x7F\p{L}\p{M}\p{N}]|\|~u';

	/**
	 * Placeholder / token patterns that must survive translation untouched.
	 *
	 * @return string[]
	 */
	/**
	 * Shortcode names registered on the site, or null when unknown (outside WordPress). With
	 * a list, a bare "[word]" is only protected when it is a real shortcode, so "[more]" in
	 * running text can be translated.
	 *
	 * @var string[]|null
	 */
	public static $shortcodes = null;

	public static function placeholder_patterns() {
		static $cache = array();
		$key = self::$shortcodes === null ? '-' : md5( implode( ',', self::$shortcodes ) );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		if ( self::$shortcodes === null ) {
			$short = array( '~\[/?[a-z_][a-z0-9_\-]*(?:\s+[^\]]*=[^\]]*)?/?\]~' ); // [shortcode attr="x"] [/shortcode] (not "[Silicone loop]")
		} else {
			$short = array( '~\[/?[a-z_][a-z0-9_\-]*\s+[^\]]*=[^\]]*/?\]~' ); // With attributes: always a shortcode.
			$names = array();
			foreach ( self::$shortcodes as $n ) {
				if ( preg_match( '~^[A-Za-z0-9_\-]+$~', (string) $n ) ) {
					$names[] = preg_quote( (string) $n, '~' );
				}
			}
			if ( $names ) {
				$short[] = '~\[/?(?:' . implode( '|', $names ) . ')\s*/?\]~';
			}
		}
		$cache[ $key ] = array_merge(
			array(
				'~%(?:\d+\$)?(?:\.\d+)?[sdfu]~',                // printf: %s %d %1$s %.2f
				'~%%~',                                          // escaped percent
				'~\{\{[^{}]+\}\}~',                              // {{var}}
				'~(?<!\{)\{[A-Za-z0-9_.\-]+\}(?!\})~',           // {name} {0}
			),
			$short,
			array(
				'~%%[A-Za-z_]+%%~',                              // %%title%% (SEO plugins)
				'~\b\d*TP\d+T\b~',                               // TranslatePress tokens (1TP0T ...)
				'~#!trpst#[^#]*#!trpen#~',                       // TranslatePress gettext wrappers
			)
		);
		return $cache[ $key ];
	}

	/**
	 * Whether a string is a date and time written for programs, not for readers: that of a feed
	 * ("Tue, 29 Dec 2026 07:00:00 +0000") or ISO 8601 ("2026-12-29T07:00:00+00:00"). TranslatePress
	 * finds them in feeds and in page code; a feed reader cannot read "mar, 29 dic 2026 07:00:00 +0000".
	 * With a time zone in letters only when it is written out in full, day of the week and seconds:
	 * "15 Jan 2027 10:00 GMT" may be the time of a webinar, for readers.
	 *
	 * @param string $s Input.
	 * @return bool
	 */
	public static function is_machine_date( $s ) {
		$s = trim( (string) $s );
		if ( strlen( $s ) < 16 || strlen( $s ) > 40 ) {
			return false;
		}
		$day  = '(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), ';
		$date = '\d{1,2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}';
		return (bool) preg_match( '~^(?:' . $day . ')?' . $date . '(?::\d{2})? [+-]\d{4}$~', $s )
			|| (bool) preg_match( '~^' . $day . $date . ':\d{2} (?:GMT|UTC?|Z|[ECMP][SD]T)$~', $s )
			|| (bool) preg_match( '~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?$~', $s );
	}

	/**
	 * Whether a string is a PHP date/time format ("F j, Y", "Y-m-d", "g:i a", "jS F Y").
	 * Such strings come from themes' __( 'F j, Y' ) and must not be translated into words.
	 *
	 * @param string $s Input.
	 * @return bool
	 */
	public static function is_date_format( $s ) {
		$s = trim( (string) $s );
		if ( $s === '' || strlen( $s ) > 40 || ! preg_match( '~^(?:[dDjlNSwzWFmMntLoYyaABgGhHisuveIOPTZcrUx]|\\\\.|[\s,.:/\-@|])+$~u', $s ) ) {
			return false;
		}
		$tokens = preg_split( '~[^A-Za-z]+~', preg_replace( '~\\\\.~', ' ', $s ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $tokens ) < 2 ) {
			return false;
		}
		$single_upper = false;
		foreach ( $tokens as $t ) {
			if ( strlen( $t ) > 2 ) {
				return false; // "Yes", "May", "Day" are words.
			}
			if ( strlen( $t ) === 1 && ctype_upper( $t ) ) {
				$single_upper = true;
			}
		}
		if ( ! $single_upper && ! preg_match( '~[,:/\-\\\\]~', $s ) ) {
			return false; // "do it", "is at".
		}
		// A real format names a year with a month or day, a month with a day, or a time
		// ("H:i"). "AM / PM", "Mo - Fr", "S, M, L", "Y/N", "A - Z" do not.
		$f = (string) preg_replace( '~\\\\.~', ' ', $s );
		$year  = (bool) preg_match( '~[Yy]~', $f );
		$month = (bool) preg_match( '~[FMmn]~', $f );
		$day   = (bool) preg_match( '~[dj]~', $f );
		$time  = (bool) preg_match( '~[gGhH]\s*:\s*i~', $f );
		return $time || ( $year && ( $month || $day ) ) || ( $month && $day );
	}

	/**
	 * Whether a string is only a tag cut off in the middle ('<span id="footnote'), left over
	 * from broken page code. There is nothing in it to translate.
	 *
	 * @param string $s Input.
	 * @return bool
	 */
	public static function is_tag_fragment( $s ) {
		$t = trim( self::decode_entities( $s ) );
		return (bool) preg_match( '~^<[a-z][a-z0-9-]*(?:\s+[a-z_:@][\w:.@-]*(?:\s*=\s*(?:"[^"<>]*"|\'[^\'<>]*\'|[^\s"\'<>]+))?)*\s+[a-z_:@][\w:.@-]*\s*=\s*(?:"[^"<>\s]*"?|\'[^\'<>\s]*\'?|[^\s"\'<>]*)\s*/?$~i', $t );
	}

	/**
	 * Case-, spacing-, punctuation- and entity-insensitive form used to compare texts
	 * ("TR90 &amp; TPEE" and "TR90 & TPEE", "Men's" and "Men’s" are the same text).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function fold( $s ) {
		$s = self::lower( self::decode_entities( (string) $s ) );
		return trim( (string) preg_replace( '~[\s\p{P}]+~u', ' ', $s ) );
	}

	/** "千" as a number, not of a measure ("5千克", "30千米"; "5千欧元", "5千米色镜框" are numbers). */
	const CJK_THOUSAND = '千(?!克|米(?!色)|瓦|卡(?![车車片])|伏|帕|赫|焦|安(?![全装裝排])|[欧歐](?![元洲式美]))';

	/**
	 * A range that names its unit once ("5-10万", "3~5千") with the unit on both numbers.
	 *
	 * @param string $s Input, digits normalized.
	 * @return string
	 */
	private static function cjk_ranges( $s ) {
		return (string) preg_replace(
			'~(\d+(?:[.,]\d+)?)(\s*(?:[\-–—\~〜～至到]|から|부터|에서)\s*)(\d+(?:[.,]\d+)?\s*[多余餘]?\s*)((?:' . self::CJK_THOUSAND . '|[百万萬亿億만천억백兆])+)~u',
			'$1$4$2$3$4',
			(string) $s
		);
	}

	/**
	 * Write 万 / 千 / 亿 out as digits, so that "1万" equals "10,000" and "1.2亿" equals
	 * "120,000,000". Korean 만 / 천 / 억 likewise. "300多万" counts as "300万".
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function expand_cjk_units( $s ) {
		$units = array( '千' => 1000, '万' => 10000, '萬' => 10000, '만' => 10000, '천' => 1000, '亿' => 100000000, '億' => 100000000, '억' => 100000000 );
		return (string) preg_replace_callback(
			'~(\d{1,3}(?:,\d{3})+|\d+(?:[.,]\d+)?)\s*[多余餘]?\s*(' . self::CJK_THOUSAND . '|万|萬|亿|億|만|천|억)~u',
			function ( $m ) use ( $units ) {
				// "3,000万": the comma groups thousands. "3,5万": it is a decimal comma.
				$n = preg_match( '~^\d{1,3}(?:,\d{3})+$~', $m[1] ) ? str_replace( ',', '', $m[1] ) : str_replace( ',', '.', $m[1] );
				$v = (float) $n * $units[ $m[2] ];
				return abs( $v - round( $v ) ) < 1e-6 ? (string) (int) round( $v ) : $m[0];
			},
			self::cjk_ranges( self::normalize_digits( (string) $s ) )
		);
	}

	/**
	 * Write number words out ("100 million" → "100000000", "1,5 Millionen" → "1500000"), so
	 * they compare with "1亿" on the other side.
	 *
	 * @param string $s    Input.
	 * @param string $base Language of the text (base code), when known.
	 * @return string
	 */
	public static function expand_number_words( $s, $base = '' ) {
		$units = array(
			// "mil" and "bin" only where they are the word for a thousand: in English "3 mil film"
			// is a thickness, "3 bin system" a row of bins.
			1000          => 'thousand|mille|tausend|mila|duizend|nghìn|ngàn|ribu|тыс|тысяч\\w*|tysiąc\\w*|tys|ألف|آلاف' . ( in_array( $base, array( 'es', 'pt', 'gl', 'ca' ), true ) ? '|mil' : '' ) . ( $base === 'tr' ? '|bin' : '' ),
			1000000       => 'millions?|millionen|mio|millones|millón|milhões|milhão|milioni|milione|миллион\\w*|млн|miljoen|milyon|triệu|juta|milion\\w*|mln|مليون|ملايين',
			1000000000    => 'billions?|milliarden?|mrd|milliards?|mil millones|bilhões|bilhão|miliardi|miliardo|миллиард\\w*|млрд|miljard|milyar|tỷ|tỉ|miliar|miliard\\w*|mld|مليار',
			1000000000000 => 'trillions?|billionen|billones|billón|trilhões|trilhão',
		);
		$s     = self::normalize_digits( (string) $s );
		// A range that names its unit once ("5-10 million", "1 to 2 million") gets it on both numbers.
		$s = (string) preg_replace(
			'~(\d+(?:[.,]\d+)?)(\s*[\-–—\~]\s*|\s+(?:to|bis|à|a|até|hasta|et|und|and|or|oder|ou|tot|до|إلى)\s+)(\d+(?:[.,]\d+)?[\s\x{00A0}]?)(' . implode( '|', $units ) . ')(?![\p{L}\p{N}])~iu',
			'$1 $4$2$3$4',
			$s
		);
		// "1.500 mil" where a point groups thousands, "1,500 million" elsewhere.
		$g = in_array( $base, array( 'de', 'es', 'pt', 'it', 'nl', 'id', 'tr', 'da', 'nb', 'nn', 'no', 'el', 'ro', 'hr', 'sl', 'sr', 'bs', 'vi', 'ca', 'gl' ), true ) ? '.' : ',';
		foreach ( $units as $mult => $words ) {
			$s = (string) preg_replace_callback(
				'~(\d{1,3}(?:' . preg_quote( $g, '~' ) . '\d{3})+|\d+(?:[.,]\d+)?)[\s\x{00A0}]?(?:' . $words . ')(?![\p{L}\p{N}])~iu',
				function ( $m ) use ( $mult, $g ) {
					$n = preg_match( '~^\d{1,3}(?:' . preg_quote( $g, '~' ) . '\d{3})+$~', $m[1] ) ? str_replace( $g, '', $m[1] ) : str_replace( ',', '.', $m[1] );
					$v = (float) $n * $mult;
					return abs( $v - round( $v ) ) < 1e-6 ? sprintf( '%.0f', $v ) : $m[0];
				},
				$s
			);
		}
		return $s;
	}

	/**
	 * Numbers written with Chinese, Japanese or Korean units, each with what it is worth:
	 * one unit ("300万", "300多万"), several ("3千万", "1万2千", "3만 5천"), numerals in
	 * characters ("三万", "五百"). Not a unit without a number ("千万不要", "十分"), not "千" of a
	 * measure ("5千克").
	 *
	 * With $loose also a unit alone in front of what it counts ("十大", "上千种", "百万副",
	 * "百分之百") and a year in characters ("二〇一〇年"). For the side where a number is looked
	 * for, not the side whose numbers must all be found.
	 *
	 * @param string $s     Input.
	 * @param bool   $loose See above.
	 * @return array<int,array{text:string,value:string|null}> Value in digits only, as numbers() gives them; null when it is not a whole number.
	 */
	public static function cjk_numbers( $s, $loose = false ) {
		$digit = array( '〇' => 0, '零' => 0, '一' => 1, '二' => 2, '两' => 2, '兩' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9 );
		$small = array( '十' => 10, '百' => 100, '千' => 1000, '천' => 1000, '백' => 100, '십' => 10 );
		$big   = array( '万' => 1e4, '萬' => 1e4, '만' => 1e4, '亿' => 1e8, '億' => 1e8, '억' => 1e8, '兆' => 1e12 );
		$han   = '[〇零一二两兩三四五六七八九]+';
		$num   = '\d{1,3}(?:,\d{3})+|\d+(?:\.\d+)?|' . $han;
		$unit  = '十|百|' . self::CJK_THOUSAND . '|천|백|십|万|萬|만|亿|億|억|兆';
		$one   = '(?:' . $num . ')?[多余餘]?\s?(?:' . $unit . ')';
		$out   = array();
		$s     = self::cjk_ranges( self::normalize_digits( (string) $s ) );
		preg_match_all( '~' . $one . '(?:\s?' . $one . ')*(?:' . $num . ')?~u', $s, $all );
		foreach ( $all[0] as $text ) {
			$text = trim( $text );
			preg_match_all( '~' . $num . '|' . $unit . '~u', $text, $t );
			$total   = 0.0;
			$section = 0.0;
			$n       = null;
			$seen    = false;
			foreach ( $t[0] as $tok ) {
				if ( isset( $big[ $tok ] ) ) {
					$section += $n === null ? 0 : $n;
					$total   += ( $section > 0 ? $section : 1 ) * $big[ $tok ];
					$section  = 0.0;
					$n        = null;
				} elseif ( isset( $small[ $tok ] ) ) {
					$section += ( $n === null ? 1 : $n ) * $small[ $tok ];
					$n        = null;
				} else {
					$seen = true;
					if ( preg_match( '~^[\d.,]+$~', $tok ) ) {
						$n = (float) str_replace( ',', '', $tok );
					} else {
						$n = 0.0;
						foreach ( preg_split( '~~u', $tok, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
							$n = $n * 10 + $digit[ $ch ];
						}
					}
				}
			}
			if ( ! $seen ) {
				continue;
			}
			$total += $section + ( $n === null ? 0 : $n );
			$out[]  = array(
				'text'  => $text,
				'value' => abs( $total - round( $total ) ) < 1e-6 ? sprintf( '%.0f', $total ) : null,
			);
		}
		if ( $loose ) {
			// A unit alone where it counts ("十大", "上千种", "百万副", "百分之百"), not where it is a
			// word ("十分", "千万不要"); a year in characters ("二〇一〇年"). Not single numerals:
			// "一般", "第三者" are words, and a list number lost from "1. …" must still be missed.
			$alone = '(?<![\d〇零一二两兩三四五六七八九十百千万萬亿億])(?:[十百千](?=[万萬亿億])[万萬亿億]|[十百千万萬亿億](?=[大个個种種倍年人件款多余餘名台本枚回次点項项色位家条條張张副双雙对對套箱のつ]))';
			if ( preg_match_all( '~' . $alone . '~u', $s, $a ) ) {
				$worth = $small + $big;
				foreach ( $a[0] as $text ) {
					$v = 1.0;
					foreach ( preg_split( '~~u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
						$v *= $worth[ $ch ];
					}
					$out[] = array(
						'text'  => $text,
						'value' => sprintf( '%.0f', $v ),
					);
				}
			}
			if ( strpos( $s, '百分之百' ) !== false ) {
				$out[] = array(
					'text'  => '百分之百',
					'value' => '100',
				);
			}
			if ( preg_match_all( '~[〇零一二两兩三四五六七八九]{3,}~u', $s, $a ) ) {
				foreach ( $a[0] as $text ) {
					$n = 0.0;
					foreach ( preg_split( '~~u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
						$n = $n * 10 + $digit[ $ch ];
					}
					$out[] = array(
						'text'  => $text,
						'value' => sprintf( '%.0f', $n ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a string is structured data (JSON / JSON-LD) rather than prose. Such strings
	 * are not sent to the model: a translation would break the structure.
	 *
	 * @param string $s Input.
	 * @return bool
	 */
	public static function is_structured_data( $s ) {
		$t = trim( self::decode_entities( $s ) );
		$t = strtr( $t, array( '“' => '"', '”' => '"' ) );
		if ( $t === '' || ! in_array( $t[0], array( '{', '[' ), true ) ) {
			return false;
		}
		if ( preg_match( '~"@(?:context|type)"\s*:~', $t ) ) {
			return true;
		}
		$last = substr( $t, -1 );
		return ( $last === '}' || $last === ']' ) && is_array( json_decode( $t, true ) ) && strlen( $t ) > 2;
	}

	/**
	 * @param string $s Input.
	 * @return string
	 */
	public static function decode_entities( $s ) {
		return html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Convert digits of other numeral systems to ASCII so numbers can be compared.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function normalize_digits( $s ) {
		static $map = null;
		if ( $map === null ) {
			$map    = array();
			$blocks = array( 0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0E50, 0x0ED0, 0x0F20, 0x1040, 0x17E0, 0x1810, 0xFF10 );
			foreach ( $blocks as $start ) {
				for ( $d = 0; $d < 10; $d++ ) {
					$map[ self::chr( $start + $d ) ] = (string) $d;
				}
			}
			// Arabic decimal and thousands separators.
			$map[ self::chr( 0x066B ) ] = '.';
			$map[ self::chr( 0x066C ) ] = ',';
		}
		return strtr( (string) $s, $map );
	}

	/**
	 * Normalise dashes and special spaces so codes like "EN ISO 12312-1" compare reliably.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function normalize_punct( $s ) {
		$s = preg_replace( '~[\x{2010}\x{2011}\x{2012}\x{2013}\x{2014}\x{2015}\x{2212}\x{FE63}\x{FF0D}]~u', '-', (string) $s );
		$s = preg_replace( '~[\x{00A0}\x{2007}\x{2009}\x{200A}\x{202F}\x{205F}\x{3000}]~u', ' ', $s );
		return (string) $s;
	}

	/**
	 * @param int $cp Code point.
	 * @return string
	 */
	public static function chr( $cp ) {
		if ( function_exists( 'mb_chr' ) ) {
			return mb_chr( $cp, 'UTF-8' );
		}
		return html_entity_decode( '&#' . (int) $cp . ';', ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Every match of the given patterns (deduplicated list of strings).
	 *
	 * @param string   $s        Input.
	 * @param string[] $patterns Regexes.
	 * @return string[]
	 */
	public static function matches( $s, array $patterns ) {
		$out = array();
		foreach ( $patterns as $p ) {
			if ( @preg_match_all( $p, $s, $m ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- user-supplied patterns are validated on save; stay defensive.
				foreach ( $m[0] as $hit ) {
					$out[] = $hit;
				}
			}
		}
		return $out;
	}

	/**
	 * Web and e-mail addresses in a text, to be compared: in lower case, without a "/" or a
	 * punctuation mark at their end. Right behind letters of a script without spaces, or a sign,
	 * another address may begin ("https://ja.wikipedia.org/wiki/眼鏡とhttps://example.com", "www.a.com|www.b.com").
	 *
	 * @param string $s Text (entities are decoded).
	 * @return string[]
	 */
	public static function addresses( $s ) {
		$out = array();
		foreach ( self::matches( self::decode_entities( $s ), array( self::URL_REGEX, self::EMAIL_REGEX ) ) as $a ) {
			foreach ( preg_split( '~(?<=[' . self::NO_SPACE . ']|[^\x00-\x7F\p{L}\p{M}\p{N}]|\|)(?=https?://|www\.)~iu', $a ) ?: array( $a ) as $one ) {
				$out[] = self::bare_address( $one );
			}
		}
		return $out;
	}

	/**
	 * Addresses of a text that another text does not have. Where an address ends is not certain in
	 * a language that goes on right behind it ("https://example.com/をご覧ください", but also
	 * "https://ja.wikipedia.org/wiki/眼鏡"): there it may end before any of these letters. In every
	 * language it may end before a sign that is no letter ("https://example.com، متجرنا").
	 *
	 * @param string $a  Text.
	 * @param array  $al Its language (AITP_Languages::info()).
	 * @param string $b  The other text.
	 * @param array  $bl Its language.
	 * @return string[]
	 */
	public static function addresses_not_in( $a, array $al, $b, array $bl ) {
		$has = array();
		foreach ( self::addresses( $b ) as $x ) {
			$has += self::readings( $x, $bl );
		}
		$out = array();
		foreach ( self::addresses( $a ) as $x ) {
			if ( ! array_intersect_key( self::readings( $x, $al ), $has ) ) {
				$out[] = $x;
			}
		}
		return $out;
	}

	/**
	 * @param string $x    Address, see addresses().
	 * @param array  $lang Language of the text it stands in.
	 * @return array<string,true> Everything it may be. The name of the website is never cut short
	 *         ("https://眼镜.中国"), but a sentence may begin behind its full stop ("https://example.com.详情").
	 */
	private static function readings( $x, array $lang ) {
		$out  = array( $x => true );
		$ends = array();
		if ( preg_match_all( self::NO_ADDRESS, $x, $hits, PREG_OFFSET_CAPTURE ) ) {
			$ends = $hits[0];
		}
		if ( AITP_Languages::runs_on( $lang['script'] ) && preg_match( '~^(?:https?://)?+(?:www\.)?+(?:(?:[a-z0-9\-]+\.)+[a-z]{2,}[^a-z0-9\x80-\xFF]|[^/?#]+[/?#])~', $x, $m ) && preg_match_all( '~[' . self::NO_SPACE . ']~u', $x, $hits, PREG_OFFSET_CAPTURE, strlen( $m[0] ) ) ) {
			$ends = array_merge( $ends, $hits[0] );
		}
		foreach ( $ends as $h ) {
			$cut = self::bare_address( substr( $x, 0, $h[1] ) );
			$out[ $cut ] = true;
			$out[ self::bare_address( rtrim( $cut, '-~&+*=%@_|(' ) ) ] = true; // "https://example.com(官网)".
		}
		return $out;
	}

	/**
	 * @param string $x Address.
	 * @return string
	 */
	private static function bare_address( $x ) {
		return rtrim( strtolower( $x ), '/.,;:!?' );
	}

	/**
	 * Put a space in the place of some strings, the longest first.
	 *
	 * @param string   $s    Input.
	 * @param string[] $list Strings.
	 * @return string
	 */
	public static function remove_longest( $s, array $list ) {
		usort(
			$list,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $list as $n ) {
			$s = str_replace( $n, ' ', $s );
		}
		return $s;
	}

	/**
	 * @param string   $s        Input.
	 * @param string[] $patterns Regexes.
	 * @return string
	 */
	public static function remove( $s, array $patterns ) {
		foreach ( $patterns as $p ) {
			$r = @preg_replace( $p, ' ', $s ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( is_string( $r ) ) {
				$s = $r;
			}
		}
		return $s;
	}

	/**
	 * Remove a literal term (word-boundary aware, case-sensitive).
	 *
	 * @param string $s    Input.
	 * @param string $term Term.
	 * @return string
	 */
	public static function remove_term( $s, $term ) {
		return (string) preg_replace( self::term_regex( $term ), ' ', self::normalize_punct( $s ) );
	}

	/**
	 * Count occurrences of a literal term (word-boundary aware, case-sensitive).
	 *
	 * @param string $s    Input.
	 * @param string $term Term.
	 * @return int
	 */
	public static function count_term( $s, $term ) {
		return (int) preg_match_all( self::term_regex( $term ), self::normalize_punct( $s ) );
	}

	/**
	 * @param string $term Term.
	 * @return string
	 */
	public static function term_regex( $term ) {
		$term  = trim( self::normalize_punct( $term ) );
		$parts = preg_split( '~\s+~u', $term );
		$q     = implode(
			'\s+',
			array_map(
				function ( $p ) {
					return preg_quote( $p, '~' );
				},
				$parts
			)
		);
		$first = preg_match( '~^.~us', $term, $m ) ? $m[0] : '';
		$last  = preg_match( '~.$~us', $term, $m ) ? $m[0] : '';
		$b     = self::edge_class( $first );
		$a     = self::edge_class( $last );
		return '~' . ( $b !== '' ? '(?<!' . $b . ')' : '' ) . $q . ( $a !== '' ? '(?!' . $a . ')' : '' ) . '~u';
	}

	/**
	 * Characters that must not touch a term at an edge starting/ending with $ch.
	 *
	 * Only characters of the same writing system count, so "OKAY EYEWEARは" (Japanese
	 * particle directly after a Latin brand) matches while "OKAYS" does not. Scripts written
	 * without spaces (Han, Kana, Thai …) have no word boundaries at all.
	 *
	 * @param string $ch Edge character.
	 * @return string Regex character class or ''.
	 */
	private static function edge_class( $ch ) {
		if ( $ch === '' ) {
			return '';
		}
		if ( preg_match( '~\p{N}~u', $ch ) ) {
			return '[\p{N}\p{Latin}]';
		}
		if ( ! preg_match( '~\p{L}~u', $ch ) ) {
			return '';
		}
		foreach ( array( 'Han', 'Hiragana', 'Katakana', 'Thai', 'Lao', 'Khmer', 'Myanmar' ) as $sc ) {
			if ( preg_match( '~\p{' . $sc . '}~u', $ch ) ) {
				return '';
			}
		}
		foreach ( AITP_Languages::all_scripts() as $sc ) {
			if ( preg_match( '~\p{' . $sc . '}~u', $ch ) ) {
				return '[\p{' . $sc . '}\p{N}\p{M}]';
			}
		}
		return '[\p{L}\p{N}\p{M}]';
	}

	/**
	 * Count letters/digits by Unicode script.
	 *
	 * Only letters and digits are counted, each by its own script (see script_class()): shared
	 * characters such as the ideographic comma "、" or the Arabic tatweel "ـ" would otherwise be
	 * counted as Hangul in Japanese text, or as Syriac in Arabic text.
	 *
	 * @param string $s Input (already stripped of markup).
	 * @return array<string,int>
	 */
	public static function script_counts( $s ) {
		$out = array();
		foreach ( AITP_Languages::all_scripts() as $script ) {
			$n = preg_match_all( '~(?=[\p{L}\p{N}])' . self::script_class( $script ) . '~u', $s );
			if ( $n ) {
				$out[ $script ] = (int) $n;
			}
		}
		return $out;
	}

	/**
	 * Whether every run of characters of one writing system in a text is also in another text.
	 *
	 * @param string $script Script name.
	 * @param string $s      Text.
	 * @param string $in     Text that may have them.
	 * @return bool
	 */
	public static function runs_within( $script, $s, $in ) {
		preg_match_all( '~' . self::script_class( $script ) . '+~u', $s, $m );
		foreach ( array_unique( $m[0] ) as $run ) {
			if ( strpos( $in, $run ) === false ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Pattern for the characters of one writing system. Since PCRE2 10.40, \p{Syriac} also matches
	 * characters other scripts share (the Arabic tatweel, Arabic-Indic digits), so an Arabic
	 * text counted as Syriac. \p{sc=...} matches a character's own script only; older PCRE
	 * versions do not know that form but already read \p{...} that way.
	 *
	 * @param string $script Script name.
	 * @return string
	 */
	private static function script_class( $script ) {
		static $own = null;
		if ( $own === null ) {
			$own = @preg_match( '~\p{sc=Latin}~u', 'a' ) === 1; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $own ? '\p{sc=' . $script . '}' : '\p{' . $script . '}';
	}

	/**
	 * Number of letters and digits.
	 *
	 * @param string $s Input.
	 * @return int
	 */
	public static function letter_count( $s ) {
		return (int) preg_match_all( '~[\p{L}\p{N}]~u', $s );
	}

	/**
	 * Latin words of the given minimum length.
	 *
	 * @param string $s       Input.
	 * @param int    $min_len Minimum letters.
	 * @return string[]
	 */
	public static function latin_words( $s, $min_len = 1 ) {
		if ( ! preg_match_all( '~\p{Latin}+(?:[\'’]\p{Latin}+)*~u', $s, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( $m[0] as $w ) {
			if ( self::len( $w ) >= $min_len ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	/**
	 * Canonical numbers (digit sequences without separators) found in a string.
	 *
	 * "10,000" and "10 000" and "10.000" all become "10000"; "3.5" and "3,5" become "35".
	 * This keeps locale formatting differences from looking like changed numbers.
	 *
	 * @param string $s Input.
	 * @return string[]
	 */
	public static function numbers( $s ) {
		$s = self::normalize_punct( self::normalize_digits( $s ) );
		// Indian grouping (1,00,000) first, then thousands groups, then plain numbers.
		if ( ! preg_match_all( '~(?<![\p{L}\d])\d{1,2}(?:,\d{2})+,\d{3}(?!\d)(?:\.\d+)?|(?<![\p{L}\d])\d{1,3}(?:[ .,\'](?=\d{3}(?!\d))\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)?~u', $s, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( $m[0] as $n ) {
			$out[] = preg_replace( '~\D~', '', $n );
		}
		return $out;
	}

	/**
	 * Sentence terminators.
	 *
	 * @param string $s Input.
	 * @return int
	 */
	public static function sentence_count( $s ) {
		// Includes the Urdu full stop ۔, Khmer ។, Tibetan ། and the Greek question mark ;.
		return (int) preg_match_all( '~[.!?\x{037E}](?=\s|$)|[。！？؟।။։።\x{06D4}\x{17D4}\x{0F0D}]~u', $s );
	}

	/**
	 * @param string $s Input.
	 * @return int
	 */
	public static function len( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( utf8_decode( $s ) );
	}

	/**
	 * @param string $s Input.
	 * @return string
	 */
	public static function lower( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/**
	 * Collapse whitespace.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function squash( $s ) {
		return trim( (string) preg_replace( '~\s+~u', ' ', self::normalize_punct( $s ) ) );
	}

	/**
	 * Rough token estimate. Deliberately conservative: bytes / 3 overestimates English
	 * (≈4 chars per token) and roughly matches CJK (3 bytes ≈ 1 token).
	 *
	 * @param string $s Input.
	 * @return int
	 */
	public static function estimate_tokens( $s ) {
		return (int) ceil( strlen( (string) $s ) / 3 );
	}

	/**
	 * Multiset equality for string lists.
	 *
	 * @param string[] $a List.
	 * @param string[] $b List.
	 * @return bool
	 */
	public static function same_multiset( array $a, array $b ) {
		sort( $a, SORT_STRING );
		sort( $b, SORT_STRING );
		return $a === $b;
	}

	/**
	 * Items of $needles that are missing from $haystack, honouring multiplicity.
	 *
	 * @param string[] $needles  Required items.
	 * @param string[] $haystack Available items.
	 * @return string[]
	 */
	public static function missing_items( array $needles, array $haystack ) {
		$count = array_count_values( $haystack );
		$miss  = array();
		foreach ( $needles as $n ) {
			if ( ! empty( $count[ $n ] ) ) {
				$count[ $n ]--;
			} else {
				$miss[] = $n;
			}
		}
		return $miss;
	}
}

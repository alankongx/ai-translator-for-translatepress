<?php
/**
 * Pure rules of the multilingual sitemap sync (no WordPress): address and date
 * normalisation, text fingerprints, and the byte-exact replacement of <lastmod> values in
 * the <url> groups TranslatePress SEO Pack adds to a Yoast SEO sitemap.
 *
 * Ported from "Alan Multilingual Sitemap Sync" 1.1.0 (same behaviour, same stored values:
 * both read the same tables). The XML of other plugins is never re-serialised: only the
 * bytes of a date are replaced, and anything unexpected leaves the XML as it was.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Input that cannot be recorded (a row, a file, a batch id). */
class AITP_Sitemap_Error extends InvalidArgumentException {

	/** @var string Reason code. */
	public $reason;

	/** @var int Line of the import the problem is on (0 = not about one line). */
	public $row_line;

	/** @var string Extra detail (a column name). */
	public $detail;

	/**
	 * @param string $reason Reason code.
	 * @param int    $line   Line number.
	 * @param string $detail Detail.
	 */
	public function __construct( $reason, $line = 0, $detail = '' ) {
		parent::__construct( $reason . ( $line ? ' (line ' . (int) $line . ')' : '' ) . ( $detail !== '' ? ': ' . $detail : '' ) );
		$this->reason   = (string) $reason;
		$this->row_line = (int) $line;
		$this->detail   = (string) $detail;
	}
}

/** The environment did not allow it (database, tables, a preview that went stale). */
class AITP_Sitemap_Failure extends RuntimeException {

	/** @var string Reason code. */
	public $reason;

	/** @param string $reason Reason code. */
	public function __construct( $reason ) {
		parent::__construct( (string) $reason );
		$this->reason = (string) $reason;
	}
}

final class AITP_Sitemap_Logic {

	/** Columns of an evidence file, in this order. */
	const COLUMNS = array( 'url', 'language', 'effective_at', 'before_sha256', 'after_sha256', 'evidence', 'verified' );

	/** Largest <url> group looked at (bytes). */
	const MAX_FRAGMENT = 4194304;

	/**
	 * @param mixed $code Language code ("fr_FR", "fr-fr", "fr").
	 * @return string Lower case with hyphens, '' when it is not a language code.
	 */
	public static function locale( $code ) {
		if ( ! is_string( $code ) || ! preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8}){0,3}$/iD', $code ) ) {
			return '';
		}
		return strtolower( str_replace( '_', '-', $code ) );
	}

	/**
	 * One spelling for an address: lower-case scheme and host, default port dropped,
	 * percent-encoding in upper case, encoded unreserved characters decoded, raw non-ASCII
	 * bytes encoded. Path case, trailing slash, reserved characters and the query stay.
	 *
	 * @param mixed $url Address.
	 * @return string '' when it is not a plain http(s) address.
	 */
	public static function url( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > 4096 || ! preg_match( '//u', $url )
			|| preg_match( '~[\x00-\x20\x7f#<>"\\\\]|%(?![a-fA-F0-9]{2})~', $url ) ) {
			return '';
		}
		// Some PHP builds replace single UTF-8 bytes in parse_url().
		if ( preg_match( '/[\x80-\xff]/', $url ) ) {
			$url = preg_replace_callback(
				'/[\x80-\xff]+/',
				static function ( $m ) {
					return rawurlencode( $m[0] );
				},
				$url
			);
		}
		if ( strlen( $url ) > 4096 ) {
			return '';
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- no WordPress here.
		if ( ! $parts || empty( $parts['host'] ) || isset( $parts['user'] )
			|| ! in_array( strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ), array( 'https', 'http' ), true ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? $parts['port'] : 0;
		$host   = strtolower( $parts['host'] );
		if ( ! preg_match( '~^[a-z0-9.\-]+$|^\[[0-9a-f:]+\]$~D', $host ) ) {
			return '';
		}
		if ( isset( $parts['port'] ) && ! $port ) {
			return '';
		}
		$authority = $scheme . '://' . $host . ( $port && $port !== ( $scheme === 'https' ? 443 : 80 ) ? ':' . $port : '' );
		$tail      = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		return $authority . preg_replace_callback(
			'/%[a-fA-F0-9]{2}/',
			static function ( $m ) {
				$c = chr( hexdec( substr( $m[0], 1 ) ) );
				return preg_match( '/[A-Za-z0-9_.~-]/', $c ) ? $c : strtoupper( $m[0] );
			},
			$tail
		);
	}

	/**
	 * @param mixed $value "YYYY-MM-DD" (a UTC day) or a full time with a time zone.
	 * @return int Unix time, 0 when the value is not a real date.
	 */
	public static function epoch( $value ) {
		if ( ! is_string( $value ) ) {
			return 0;
		}
		if ( preg_match( '/^\d{4}-\d\d-\d\d$/D', $value ) ) {
			$value .= 'T00:00:00Z';
		}
		if ( ! preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D', $value ) ) {
			return 0;
		}
		$dt     = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $value );
		$errors = DateTimeImmutable::getLastErrors();
		return ! $dt || ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) ? 0 : max( 0, $dt->getTimestamp() );
	}

	/**
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function iso( $time ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $time );
	}

	/**
	 * The stored integer only orders records: a day is not a claim of midnight.
	 *
	 * @param int  $stamp    Unix time.
	 * @param bool $day_only Whether only the day is known.
	 * @return string
	 */
	public static function format_stamp( $stamp, $day_only ) {
		return $day_only ? gmdate( 'Y-m-d', (int) $stamp ) : self::iso( $stamp );
	}

	/**
	 * The date an accepted record puts in place of the one in the sitemap, or null.
	 * Records to the second are integers, records to the day "YYYY-MM-DD" strings.
	 *
	 * @param mixed $event Record.
	 * @param int   $base  Date in the sitemap (0 = none).
	 * @param int   $now   Unix time.
	 * @return int|string|null
	 */
	private static function replacement( $event, $base, $now ) {
		$day_only = is_string( $event ) && strlen( $event ) === 10 && $event[4] === '-';
		if ( $day_only ) {
			$stamp = self::epoch( $event );
		} elseif ( is_int( $event ) || ( is_string( $event ) && preg_match( '/^\d+$/D', $event ) ) ) {
			$stamp = (int) $event;
		} else {
			return null;
		}
		// A day never replaces a time of the sitemap on that UTC day or later.
		if ( ! $stamp || $stamp <= (int) $base || $stamp > $now ) {
			return null;
		}
		return $day_only ? $event : $stamp;
	}

	/**
	 * Fingerprint of visible text: tags, entities, punctuation, white space and invisible
	 * format characters do not count.
	 *
	 * @param mixed $text Text.
	 * @return string SHA-256, '' when nothing is left.
	 */
	public static function fingerprint( $text ) {
		if ( ! is_string( $text ) || ! preg_match( '//u', $text ) ) {
			return '';
		}
		$text = html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- no WordPress here.
		$text = preg_replace( '/[\p{P}\p{Z}\s\p{Cf}]+/u', '', $text );
		return (string) $text !== '' ? hash( 'sha256', $text ) : '';
	}

	/**
	 * @param string $url    Translated address (normalised).
	 * @param string $locale Language (normalised).
	 * @param string $source Address of the original (normalised).
	 * @return string Route id.
	 */
	public static function id( $url, $locale, $source ) {
		return hash( 'sha256', $url . "\n" . $locale . "\n" . $source );
	}

	/**
	 * Languages of the site. A short hreflang value ("fr") stands for a language only when
	 * one published language can claim it.
	 *
	 * @param array $settings TranslatePress settings.
	 * @return array [default language, hreflang value => language], or [] when unknown.
	 */
	private static function locales( $settings ) {
		$default = self::locale( isset( $settings['default-language'] ) ? $settings['default-language'] : '' );
		$codes   = isset( $settings['publish-languages'] ) ? $settings['publish-languages'] : array();
		if ( ! $default || ! is_array( $codes ) ) {
			return array();
		}
		$names = array();
		foreach ( $codes as $code ) {
			$lang = self::locale( $code );
			if ( ! $lang ) {
				continue;
			}
			$names[ $lang ][ $lang ]                     = true;
			$names[ explode( '-', $lang )[0] ][ $lang ] = true;
		}
		$result = array();
		foreach ( $names as $name => $values ) {
			if ( count( $values ) === 1 ) {
				$result[ $name ] = key( $values );
			}
		}
		return array( $default, $result );
	}

	/**
	 * Reads a group the way read() does, without building a DOM, when it has the plain shape
	 * the SEO Pack and Yoast SEO write: each <url> holds <loc>, maybe <lastmod>, any number of
	 * <image:image><image:loc>…</image:loc></image:image>, then <xhtml:link .../> elements,
	 * in that order; values have no white space inside and character references only for
	 * & < > " '. A large sitemap file passes about a thousand groups here, so the common case
	 * is kept cheap: one match per <url>, and the links, which the SEO Pack repeats unchanged
	 * in every <url> of a group, are taken apart once. Anything else (another element or
	 * order, a numeric reference, an attribute twice, bytes XML does not allow) gives null,
	 * and read() decides.
	 *
	 * @param string $xml The group.
	 * @return array|null As read(), with a 4th value: the same number for <url> elements
	 *                    whose links are written the same.
	 */
	private static function scan( $xml ) {
		static $re = null;
		if ( $re === null ) {
			$s      = '[ \t\r\n]';
			$ref    = '&(?:amp|lt|gt|quot|apos);';
			$text   = '(?:[^<>&\x00-\x20]|' . $ref . ')++';
			$single = "(?:[^<>&'\\x00-\\x20]|$ref)*+";
			$double = '(?:[^<>&"\x00-\x20]|' . $ref . ')*+';
			$attr   = $s . '++[a-z]++' . $s . '*+=' . $s . "*+(?:'" . $single . "'|\"" . $double . '")';
			$link   = '<xhtml:link(?:' . $attr . ')*+' . $s . '*+/>';
			$image  = '<image:image>' . $s . '*+<image:loc>' . $s . '*+' . $text . $s . '*+</image:loc>' . $s . '*+</image:image>';
			$re     = array(
				// Groups: 1 loc, 2 lastmod, 3 the links.
				'url'  => '~\G' . $s . '*+<url>' . $s . '*+<loc>' . $s . '*+(' . $text . ')' . $s . '*+</loc>' . $s
					. '*+(?:<lastmod>' . $s . '*+(' . $text . ')' . $s . '*+</lastmod>' . $s . '*+)?(?:' . $image . $s . '*+)*+((?:' . $link . $s . '*+)*+)</url>~',
				'link' => '~<xhtml:link((?:' . $attr . ')*+)~',
				'attr' => '~' . $s . '++([a-z]++)' . $s . '*+=' . $s . "*+(?:'(" . $single . ")'|\"(" . $double . ')")~',
			);
		}
		if ( ! preg_match( '//u', $xml ) || strpos( $xml, "\xEF\xBF\xBE" ) !== false || strpos( $xml, "\xEF\xBF\xBF" ) !== false
			|| ! preg_match_all( $re['url'], $xml, $urls, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		$decode = static function ( $value ) {
			return strpos( $value, '&' ) === false ? $value : html_entity_decode( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
		};
		$blocks = array();
		$parsed = array(); // Links as written => [[hreflang, href] of the rel="alternate" ones, number].
		$length = 0;
		foreach ( $urls as $u ) {
			$length += strlen( $u[0] );
			if ( ! isset( $parsed[ $u[3] ] ) ) {
				$links = array();
				preg_match_all( $re['link'], $u[3], $found );
				foreach ( $found[1] as $raw ) {
					preg_match_all( $re['attr'], $raw, $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
					$attrs = array();
					foreach ( $pairs as $p ) {
						if ( isset( $attrs[ $p[1] ] ) ) {
							return null;
						}
						$attrs[ $p[1] ] = $decode( isset( $p[2] ) ? $p[2] : $p[3] );
					}
					if ( isset( $attrs['rel'] ) && $attrs['rel'] === 'alternate' ) {
						$links[] = array( isset( $attrs['hreflang'] ) ? $attrs['hreflang'] : '', isset( $attrs['href'] ) ? $attrs['href'] : '' );
					}
				}
				$parsed[ $u[3] ] = array( $links, count( $parsed ) );
			}
			list( $links, $set ) = $parsed[ $u[3] ];
			$blocks[] = array( $decode( $u[1] ), isset( $u[2] ) ? $decode( $u[2] ) : null, $links, $set );
		}
		// Only white space may follow the last <url>.
		return $length === strlen( $xml ) || strspn( $xml, " \t\r\n", $length ) === strlen( $xml ) - $length ? $blocks : null;
	}

	/**
	 * Reads a group with the DOM.
	 *
	 * @param string $xml The group.
	 * @return array|null One entry per <url>: [text of <loc> or null, text of <lastmod> or
	 *                    null, list of [hreflang, href] of its rel="alternate" links, null]; null
	 *                    when it is not well-formed XML, holds anything but <url> elements,
	 *                    or a <url> has two <loc> or two <lastmod>.
	 */
	private static function read( $xml ) {
		$doc  = new DOMDocument();
		$wrap = '<root xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">';
		$prev = libxml_use_internal_errors( true );
		try {
			$valid = $doc->loadXML( $wrap . $xml . '</root>', LIBXML_NONET | LIBXML_COMPACT );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
		}
		if ( ! $valid ) {
			return null;
		}
		$blocks = array();
		foreach ( $doc->documentElement->childNodes as $node ) {
			if ( $node->nodeType === XML_TEXT_NODE && trim( $node->textContent ) === '' ) {
				continue;
			}
			if ( $node->nodeName !== 'url' ) {
				return null;
			}
			$block = array( null, null, array(), null );
			foreach ( $node->childNodes as $child ) {
				if ( $child->nodeName === 'loc' || $child->nodeName === 'lastmod' ) {
					$k = $child->nodeName === 'loc' ? 0 : 1;
					if ( $block[ $k ] !== null ) {
						return null;
					}
					$block[ $k ] = $child->textContent;
				} elseif ( $child->nodeName === 'xhtml:link' && $child->getAttribute( 'rel' ) === 'alternate' ) {
					$block[2][] = array( $child->getAttribute( 'hreflang' ), $child->getAttribute( 'href' ) );
				}
			}
			$blocks[] = $block;
		}
		return $blocks;
	}

	/**
	 * One group of <url> elements (the original first, then its translations).
	 *
	 * @param mixed $xml      The group as the SEO Pack wrote it.
	 * @param mixed $settings TranslatePress settings (default-language, publish-languages).
	 * @param array $events   Route id => accepted date (see replacement()).
	 * @param int   $now      Unix time.
	 * @return array [the same bytes with some dates replaced, route id => translated route found]
	 */
	public static function fragment( $xml, $settings, $events, $now ) {
		$unchanged = array( $xml, array() );
		if ( ! is_string( $xml ) || ! is_array( $settings ) || ! class_exists( 'DOMDocument' )
			|| strlen( $xml ) > self::MAX_FRAGMENT || strpos( $xml, '<xhtml:link' ) === false ) {
			return $unchanged;
		}
		$langs = self::locales( $settings );
		if ( ! $langs ) {
			return $unchanged;
		}
		list( $default, $labels ) = $langs;
		// The plain shape the SEO Pack writes is read with patterns (they let no "<!" or "<?"
		// through); anything else by the DOM, never with a document type, entity, comment or
		// processing instruction.
		$blocks = self::scan( $xml );
		if ( $blocks === null ) {
			if ( strpos( $xml, '<!DOCTYPE' ) !== false || strpos( $xml, '<!ENTITY' ) !== false
				|| strpos( $xml, '<!--' ) !== false || strpos( $xml, '<?' ) !== false ) {
				return $unchanged;
			}
			$blocks = self::read( $xml );
			if ( $blocks === null ) {
				return $unchanged;
			}
		}
		$items = array();
		$refs  = array();
		$seen  = array(); // Address as written => normalised (the same few repeat in a group).
		$names = array(); // hreflang as written => language.
		$dates = array(); // Date as written => Unix time.
		$sets  = array(); // Links already counted (the SEO Pack repeats them in every <url>).
		foreach ( $blocks as $block ) {
			list( $text, $stamp, $links, $set ) = $block;
			if ( $set !== null ) {
				if ( isset( $sets[ $set ] ) ) {
					$links = array();
				}
				$sets[ $set ] = true;
			}
			$loc = '';
			if ( $text !== null ) {
				$text = trim( $text );
				if ( ! isset( $seen[ $text ] ) ) {
					$seen[ $text ] = self::url( $text );
				}
				$loc = $seen[ $text ];
			}
			$base = 0;
			if ( $stamp !== null ) {
				$stamp = trim( $stamp );
				if ( ! isset( $dates[ $stamp ] ) ) {
					$dates[ $stamp ] = self::epoch( $stamp );
				}
				$base = $dates[ $stamp ];
				if ( ! $base ) {
					return $unchanged;
				}
			}
			foreach ( $links as $link ) {
				list( $hreflang, $href ) = $link;
				if ( ! isset( $names[ $hreflang ] ) ) {
					$names[ $hreflang ] = self::locale( $hreflang );
				}
				$label = $names[ $hreflang ];
				if ( isset( $labels[ $label ] ) ) {
					if ( ! isset( $seen[ $href ] ) ) {
						$seen[ $href ] = self::url( $href );
					}
					if ( $seen[ $href ] ) {
						$refs[ $seen[ $href ] ][ $labels[ $label ] ] = true;
					}
				}
			}
			if ( ! $loc || isset( $items[ $loc ] ) ) {
				return $unchanged;
			}
			$items[ $loc ] = $base;
		}
		if ( count( $items ) < 2 ) {
			return $unchanged;
		}
		// TranslatePress writes the original first: its hreflang must say so, and only that.
		$source = array_key_first( $items );
		if ( ! isset( $refs[ $source ][ $default ] ) || count( $refs[ $source ] ) !== 1 ) {
			return $unchanged;
		}
		$routes = array();
		$edits  = array();
		$i      = 0;
		foreach ( $items as $url => $base ) {
			$i++;
			if ( $url === $source || count( isset( $refs[ $url ] ) ? $refs[ $url ] : array() ) !== 1 ) {
				continue;
			}
			$lang = key( $refs[ $url ] );
			if ( $lang === $default ) {
				continue;
			}
			$id            = self::id( $url, $lang, $source );
			$routes[ $id ] = array( 'url' => $url, 'lang' => $lang, 'source' => $source, 'base' => $base );
			$value         = self::replacement( isset( $events[ $id ] ) ? $events[ $id ] : 0, $base, $now );
			if ( $value !== null ) {
				$edits[ $i - 1 ] = is_int( $value ) ? self::iso( $value ) : $value;
			}
		}
		if ( ! $edits ) {
			return array( $xml, $routes );
		}
		// Only simple direct children are replaced, and every byte range is checked against the parsed XML.
		if ( preg_match_all( '~<url\s*>.*?</url\s*>~s', $xml, $matches, PREG_OFFSET_CAPTURE ) !== count( $items ) ) {
			return $unchanged;
		}
		$keys = array_keys( $items );
		foreach ( array_reverse( $edits, true ) as $i => $stamp ) {
			list( $chunk, $offset ) = $matches[0][ $i ];
			if ( ! preg_match( '~^<url\s*>\s*<loc>([^<]+)</loc>~s', $chunk, $m )
				|| self::url( trim( html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) ) ) !== $keys[ $i ] ) {
				return $unchanged;
			}
			$pos = strlen( $m[0] );
			if ( $items[ $keys[ $i ] ] ) {
				if ( ! preg_match( '~^\s*<lastmod>\s*([^\s<]+)\s*</lastmod>~', substr( $chunk, $pos ), $date, PREG_OFFSET_CAPTURE )
					|| self::epoch( $date[1][0] ) !== $items[ $keys[ $i ] ] ) {
					return $unchanged;
				}
				$xml = substr_replace( $xml, $stamp, $offset + $pos + $date[1][1], strlen( $date[1][0] ) );
			} else {
				$xml = substr_replace( $xml, '<lastmod>' . $stamp . '</lastmod>', $offset + $pos, 0 );
			}
		}
		return array( $xml, $routes );
	}

	/**
	 * What the accepted records change in one sitemap file, as one value: it moves only when
	 * the file's output does, not as time goes by.
	 *
	 * @param array $routes Route id => array with 'base'.
	 * @param array $events Route id => accepted date.
	 * @param int   $now    Unix time.
	 * @return string '' when nothing changes.
	 */
	public static function signature( $routes, $events, $now ) {
		$diff = array();
		foreach ( $routes as $id => $r ) {
			$value = self::replacement( isset( $events[ $id ] ) ? $events[ $id ] : 0, $r['base'], $now );
			if ( $value !== null ) {
				$diff[ $id ] = $value;
			}
		}
		ksort( $diff );
		return $diff ? hash( 'sha256', serialize( $diff ) ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- same value as the stand-alone plugin stored.
	}

	/**
	 * Date of a sitemap in the index: the later of Yoast's and the time this plugin last
	 * changed the file's output.
	 *
	 * @param mixed $base    What Yoast gives ("Y-m-d H:i:s" GMT, an ISO time, or nothing).
	 * @param int   $touched When the file's output last changed through accepted records.
	 * @param int   $now     Unix time.
	 * @return string|null New value, null to keep Yoast's.
	 */
	public static function index_date( $base, $touched, $now ) {
		if ( ! $base ) {
			$base = '';
		}
		if ( is_string( $base ) && preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $base ) ) {
			$base = str_replace( ' ', 'T', $base ) . 'Z';
		}
		if ( $base !== '' && ! self::epoch( $base ) ) {
			return null;
		}
		$touched = (int) $touched;
		return $touched > self::epoch( $base ) && $touched <= $now ? self::iso( $touched ) : null;
	}

	/* -------------------------------------------------------------------------------------
	 * Evidence rows.
	 * ----------------------------------------------------------------------------------- */

	/** Rows of one import. */
	const LIMIT = 1000;

	/**
	 * @param resource $fp Open CSV file.
	 * @return array<int,array<string,string>> Rows keyed by column.
	 * @throws AITP_Sitemap_Error When the file is not the template.
	 */
	public static function csv( $fp ) {
		if ( ! is_resource( $fp ) ) {
			throw new AITP_Sitemap_Error( 'csv_unreadable' );
		}
		$header = fgetcsv( $fp, 0, ',', '"', '' );
		if ( ! $header ) {
			throw new AITP_Sitemap_Error( 'csv_empty' );
		}
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );
		if ( $header !== self::COLUMNS ) {
			throw new AITP_Sitemap_Error( 'csv_header' );
		}
		$rows = array();
		while ( ( $fields = fgetcsv( $fp, 0, ',', '"', '' ) ) !== false ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition, WordPress.CodeAnalysis.AssignmentInCondition
			if ( $fields === array( null ) ) {
				continue;
			}
			if ( count( $fields ) !== count( $header ) ) {
				throw new AITP_Sitemap_Error( 'csv_columns', count( $rows ) + 2 );
			}
			if ( count( $rows ) >= self::LIMIT ) {
				throw new AITP_Sitemap_Error( 'csv_too_many' );
			}
			$rows[] = array_combine( $header, $fields );
		}
		return $rows;
	}

	/**
	 * Check a batch of evidence rows.
	 *
	 * @param array $input Rows keyed by column (see COLUMNS).
	 * @param int   $now   Unix time.
	 * @return array<string,array> sha256(address) => row (line, url, language, stamp, day_only, before_sha256, after_sha256, evidence)
	 * @throws AITP_Sitemap_Error On the first row that cannot be recorded: nothing of the batch is.
	 */
	public static function rows( array $input, $now ) {
		if ( ! $input || count( $input ) > self::LIMIT ) {
			throw new AITP_Sitemap_Error( 'batch_size' );
		}
		$rows = array();
		$line = 1;
		foreach ( $input as $r ) {
			$line++;
			if ( ! is_array( $r ) ) {
				throw new AITP_Sitemap_Error( 'row_format', $line );
			}
			foreach ( self::COLUMNS as $key ) {
				if ( ! is_string( isset( $r[ $key ] ) ? $r[ $key ] : null ) ) {
					throw new AITP_Sitemap_Error( 'row_field', $line, $key );
				}
				$r[ $key ] = trim( $r[ $key ] );
			}
			$url  = self::url( $r['url'] );
			$lang = self::locale( $r['language'] );
			if ( ! $url || ! $lang ) {
				throw new AITP_Sitemap_Error( 'row_url', $line );
			}
			if ( $r['verified'] !== 'YES' || ! preg_match( '~^[\p{L}\p{N}][\p{L}\p{N} _./:#-]{0,127}$~uD', $r['evidence'] ) ) {
				throw new AITP_Sitemap_Error( 'row_evidence', $line );
			}
			$before = strtolower( $r['before_sha256'] );
			$after  = strtolower( $r['after_sha256'] );
			foreach ( array( $before, $after ) as $h ) {
				if ( ! preg_match( '/^[0-9a-f]{64}$/D', $h ) || $h === hash( 'sha256', '' ) ) {
					throw new AITP_Sitemap_Error( 'row_hash', $line );
				}
			}
			if ( $before === $after ) {
				throw new AITP_Sitemap_Error( 'row_same', $line );
			}
			$t        = self::epoch( $r['effective_at'] );
			$day_only = strlen( $r['effective_at'] ) === 10;
			if ( ! $t || $t > $now ) {
				throw new AITP_Sitemap_Error( 'row_time', $line );
			}
			$key = hash( 'sha256', $url );
			if ( isset( $rows[ $key ] ) ) {
				throw new AITP_Sitemap_Error( 'row_duplicate', $line );
			}
			$rows[ $key ] = array(
				'line'          => $line,
				'url'           => $url,
				'language'      => $lang,
				'stamp'         => $t,
				'day_only'      => (int) $day_only,
				'before_sha256' => $before,
				'after_sha256'  => $after,
				'evidence'      => $r['evidence'],
			);
		}
		return $rows;
	}

	/**
	 * A row given with the visible text before and after: only the fingerprints are kept.
	 *
	 * @param array $row Row with before_text and after_text.
	 * @return array Row keyed by COLUMNS.
	 */
	public static function from_text( array $row ) {
		$row['before_sha256'] = self::fingerprint( isset( $row['before_text'] ) ? $row['before_text'] : '' );
		$row['after_sha256']  = self::fingerprint( isset( $row['after_text'] ) ? $row['after_text'] : '' );
		unset( $row['before_text'], $row['after_text'] );
		return array_intersect_key( $row, array_flip( self::COLUMNS ) );
	}

	/**
	 * Whether a new row may follow the record already current for its address.
	 *
	 * @param array|null $last Current record (stamp, day_only, body_hash), null when there is none.
	 * @param array      $row  Checked row (see rows()).
	 * @return string add | repeat (same text already recorded) | older
	 * @throws AITP_Sitemap_Error same_day / same_time: two different texts whose order cannot be told.
	 */
	public static function follow( $last, array $row ) {
		if ( ! $last ) {
			return 'add';
		}
		$same_day  = intdiv( (int) $last['stamp'], 86400 ) === intdiv( (int) $row['stamp'], 86400 );
		$same_text = $last['body_hash'] === $row['after_sha256'];
		$refine    = $same_day && $same_text && $last['day_only'] && ! $row['day_only'];
		if ( $same_text && ! $refine ) {
			return 'repeat';
		}
		if ( ! $same_text && $same_day && ( $last['day_only'] || $row['day_only'] ) ) {
			throw new AITP_Sitemap_Error( 'same_day', $row['line'] );
		}
		if ( (int) $row['stamp'] < (int) $last['stamp'] ) {
			return 'older';
		}
		if ( ! $refine && (int) $row['stamp'] === (int) $last['stamp'] ) {
			throw new AITP_Sitemap_Error( 'same_time', $row['line'] );
		}
		return 'add';
	}

	/**
	 * The sitemap files a sitemap index lists, on the index's own host only.
	 *
	 * @param string $xml   Body of the index.
	 * @param string $index Address of the index.
	 * @return string[] Addresses, in the order listed, each once.
	 */
	public static function index_files( $xml, $index ) {
		$home = parse_url( (string) $index ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- no WordPress here.
		if ( ! is_string( $xml ) || empty( $home['host'] ) || ! preg_match_all( '~<sitemap>.*?<loc>\s*([^<\s]+)\s*</loc>~s', $xml, $m ) ) {
			return array();
		}
		$port = isset( $home['port'] ) ? (int) $home['port'] : 0;
		$out  = array();
		foreach ( $m[1] as $loc ) {
			$loc = html_entity_decode( $loc, ENT_QUOTES | ENT_XML1, 'UTF-8' );
			$p   = parse_url( $loc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true )
				|| strtolower( $p['host'] ) !== strtolower( $home['host'] ) || ( isset( $p['port'] ) ? (int) $p['port'] : 0 ) !== $port
				|| isset( $p['user'] ) || isset( $p['query'] ) || ! isset( $p['path'] ) || ! preg_match( '~\.xml$~D', $p['path'] ) ) {
				continue;
			}
			$out[ $loc ] = true;
		}
		return array_keys( $out );
	}

	/* -------------------------------------------------------------------------------------
	 * Who handles the sitemap.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * The one state of the sitemap sync in a request (see AITP_Sitemap).
	 *
	 * @param array $f Facts: off (bool), standalone (bool: the stand-alone plugin is active),
	 *                 missing (string[]: what the site lacks), schema (value of the option
	 *                 amss_schema, '' = no tables), install_error (string).
	 * @return string off | standalone | missing | newer | upgrade | failed | install | ready
	 */
	public static function decide( array $f ) {
		if ( ! empty( $f['off'] ) ) {
			return 'off';
		}
		if ( ! empty( $f['standalone'] ) ) {
			return 'standalone'; // It hooks into the sitemap: two at once would both change it.
		}
		if ( ! empty( $f['missing'] ) ) {
			return 'missing';
		}
		$schema = isset( $f['schema'] ) ? (string) $f['schema'] : '';
		if ( $schema === '2' ) {
			return 'ready';
		}
		if ( $schema === '1' ) {
			return 'upgrade';
		}
		if ( $schema !== '' ) {
			return 'newer'; // Written by a version this code does not know: left alone.
		}
		return ! empty( $f['install_error'] ) ? 'failed' : 'install';
	}
}

<?php
/**
 * Sitemap sync: which rows of a repair batch become sitemap records. Pure (no WordPress).
 *
 * A record says "the visible text of this translated page changed, and the new text was
 * checked". So only what is certain counts:
 *   - rows of the page text (not interface strings, which show on every page);
 *   - rows whose new translation passed the checks ("ok": not still wrong, not left
 *     untranslated, not replaced by hand, not standing in for a duplicate);
 *   - on the pages TranslatePress itself links the row to (text inside the post content),
 *     not pages a row was merely seen on (menus, headers and footers show everywhere);
 *   - and only when the text of the page, punctuation and spaces aside, is not the same
 *     as before.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Sitemap_Feed_Logic {

	/** Rows of one page joined for the fingerprint: more than this is cut (bounded memory). */
	const MAX_ROWS = 2000;

	/**
	 * @param int $batch Repair batch.
	 * @return string Reference stored with the records.
	 */
	public static function evidence( $batch ) {
		return 'aitp-batch-' . (int) $batch;
	}

	/**
	 * @param string $evidence Reference of a record.
	 * @return int Repair batch (0 = not from a repair).
	 */
	public static function batch_of( $evidence ) {
		return preg_match( '/^aitp-batch-(\d{1,18})$/D', (string) $evidence, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Whether a row of a batch counts.
	 *
	 * @param string $kind     Table kind (dictionary, gettext).
	 * @param string $category Outcome of the re-check (see AITP_Audit::batch_check()).
	 * @return bool
	 */
	public static function counts( $kind, $category ) {
		return $kind === 'dictionary' && $category === 'ok';
	}

	/**
	 * Pages a row counts for: those TranslatePress links it to.
	 *
	 * @param array $pages Pages of the row (see AITP_Audit::row_pages()): url, lang, from.
	 * @return string[] Translated addresses.
	 */
	public static function own_pages( array $pages ) {
		$out = array();
		foreach ( $pages as $p ) {
			if ( is_array( $p ) && isset( $p['from'], $p['url'] ) && $p['from'] === 'meta' && (string) $p['url'] !== '' ) {
				$out[ (string) $p['url'] ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Records of a batch: one per translated page and language.
	 *
	 * @param array  $changes  Each: lang, row_id, old (translation before), new (now), pages (string[]).
	 * @param string $evidence Reference.
	 * @param int    $time     When the new translations were checked (Unix time).
	 * @return array{rows:array<int,array<string,string>>,meta:array<int,array{url:string,lang:string,rows:int}>,skipped:array<int,array{url:string,lang:string,reason:string}>}
	 *         rows: for AITP_Sitemap::record(); meta: the same order; skipped: pages with
	 *         nothing to record (same_text, empty_text).
	 */
	public static function records( array $changes, $evidence, $time ) {
		$groups = array();
		foreach ( $changes as $c ) {
			if ( ! is_array( $c ) || ! isset( $c['lang'], $c['row_id'] ) || empty( $c['pages'] ) || ! is_array( $c['pages'] ) ) {
				continue;
			}
			foreach ( $c['pages'] as $url ) {
				$k = (string) $c['lang'] . '|' . (string) $url;
				if ( ! isset( $groups[ $k ] ) ) {
					$groups[ $k ] = array( 'url' => (string) $url, 'lang' => (string) $c['lang'], 'rows' => array() );
				}
				$groups[ $k ]['rows'][ (int) $c['row_id'] ] = array( isset( $c['old'] ) ? (string) $c['old'] : '', isset( $c['new'] ) ? (string) $c['new'] : '' );
			}
		}
		ksort( $groups, SORT_STRING );
		$out   = array( 'rows' => array(), 'meta' => array(), 'skipped' => array() );
		$stamp = gmdate( 'Y-m-d\TH:i:s\Z', (int) $time );
		foreach ( $groups as $g ) {
			ksort( $g['rows'], SORT_NUMERIC );
			$rows   = array_slice( $g['rows'], 0, self::MAX_ROWS, true );
			$before = AITP_Sitemap_Logic::fingerprint( implode( "\n", array_column( $rows, 0 ) ) );
			$after  = AITP_Sitemap_Logic::fingerprint( implode( "\n", array_column( $rows, 1 ) ) );
			if ( $before === '' || $after === '' ) {
				$out['skipped'][] = array( 'url' => $g['url'], 'lang' => $g['lang'], 'reason' => 'empty_text' );
				continue;
			}
			if ( $before === $after ) {
				$out['skipped'][] = array( 'url' => $g['url'], 'lang' => $g['lang'], 'reason' => 'same_text' );
				continue;
			}
			$out['rows'][] = array(
				'url'           => $g['url'],
				'language'      => $g['lang'],
				'effective_at'  => $stamp,
				'before_sha256' => $before,
				'after_sha256'  => $after,
				'evidence'      => (string) $evidence,
				'verified'      => 'YES',
			);
			$out['meta'][] = array( 'url' => $g['url'], 'lang' => $g['lang'], 'rows' => count( $g['rows'] ) );
		}
		return $out;
	}

	/**
	 * Whether the pages of a hand-started repair were all visited again, so its new
	 * translations can be checked.
	 *
	 * @param array $urls    Pages of the batch: url, lang.
	 * @param array $entries Queue entries of those pages: url, lang, status, last_visit_at.
	 * @param int   $since   When the batch was made.
	 * @return bool
	 */
	public static function visited( array $urls, array $entries, $since ) {
		if ( ! $urls ) {
			return false;
		}
		$done = array();
		foreach ( $entries as $e ) {
			if ( isset( $e['url'], $e['lang'], $e['status'] ) && in_array( $e['status'], array( 'done', 'failed' ), true ) && (int) ( isset( $e['last_visit_at'] ) ? $e['last_visit_at'] : 0 ) >= (int) $since ) {
				$done[ $e['lang'] . '|' . $e['url'] ] = true;
			}
		}
		foreach ( $urls as $u ) {
			if ( ! isset( $u['url'], $u['lang'] ) || ! isset( $done[ $u['lang'] . '|' . $u['url'] ] ) ) {
				return false;
			}
		}
		return true;
	}
}

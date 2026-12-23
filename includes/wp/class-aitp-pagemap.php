<?php
/**
 * Page mapping: which page-text rows each translated page shows.
 *
 * TranslatePress links a string to a post only when it sits inside the post content
 * (`post_parent_id` in its original meta table), so headings, menus, theme and page-builder
 * text are linked to no page at all. Page mapping visits a page once with a signed internal
 * request in read-only mode (no machine translation, TranslatePress saves no strings) and
 * records the rows of that language's dictionary table that the rendered page shows, matched
 * by their complete original text.
 *
 * Repairs then know exactly which pages to visit again, and selected pages can be exported
 * as a candidate list for a page-by-page comparison.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Pagemap {

	const STATE     = 'aitp_map_state';
	const LOCK      = 'aitp_map_lock';
	const CRON      = 'aitp_map_tick';
	const GAP       = 5;    // Seconds between two map visits.
	const MAX_ITEMS = 3000; // Pages x languages of one run.
	const LIKELY_PAGES   = 200; // About this many pages one search for lost rows reads at a time (it goes on with the next ones).
	const LIKELY_SECONDS = 8;   // Seconds of looking through the posts' content per step.
	const ROW_PAGES = 20;   // Pages kept per row: one is enough to translate it again; a footer line is on every page.

	/** @var int Seconds between two map visits (WP-CLI --ignore-rate sets 0). */
	public static $gap = self::GAP;

	/** Hooks. */
	public static function boot() {
		add_action( self::CRON, array( __CLASS__, 'tick' ) );
	}

	/* -------------------------------------------------------------------------------------
	 * State.
	 * ----------------------------------------------------------------------------------- */

	/** @return array */
	public static function state() {
		wp_cache_delete( self::STATE, 'options' );
		$s = get_option( self::STATE, array() );
		return array_merge(
			array(
				'status'  => 'idle', // idle | running | stopped | done.
				'reason'  => '',
				'total'   => 0,
				'i'       => 0,
				'ok'      => 0,
				'failed'  => 0,
				'next_at' => 0,
				'started' => 0,
				'ended'   => 0,
			),
			is_array( $s ) ? $s : array()
		);
	}

	/** @param array $s State (the plan itself is in AITP_Tasks, job 'map'). */
	private static function save( array $s ) {
		unset( $s['items'] );
		update_option( self::STATE, $s, false );
	}

	/**
	 * Pages to map.
	 *
	 * @param string[] $urls  Default-language addresses of this site (empty = every page in
	 *                        the queue's page list).
	 * @param string[] $langs Languages (empty = all TranslatePress languages).
	 * @return array{items:array,bad:string[]}
	 */
	public static function plan( array $urls, array $langs ) {
		global $wpdb;
		$all   = AITP_Queue::published_languages(); // Internal visits are anonymous: unpublished languages answer 404.
		$langs = $langs ? array_values( array_intersect( $all, $langs ) ) : $all;
		$out   = array( 'items' => array(), 'bad' => array() );
		$seen  = array();
		$add   = function ( array $it ) use ( &$out, &$seen ) {
			$k = $it['lang'] . '|' . $it['url'];
			if ( ! isset( $seen[ $k ] ) ) {
				$seen[ $k ]     = true;
				$out['items'][] = $it;
			}
		};
		$urls = array_values( array_filter( array_map( 'trim', $urls ), 'strlen' ) );
		if ( ! $urls ) {
			if ( ! $langs ) {
				return $out;
			}
			$ph = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source_url, url, lang, object_type, object_id FROM ' . AITP_Schema::table( 'queue' ) . " WHERE lang IN ($ph) ORDER BY priority, id", $langs ), ARRAY_A );
			foreach ( $rows as $r ) {
				$add(
					array(
						'url'         => (string) $r['url'],
						'source_url'  => (string) $r['source_url'],
						'lang'        => (string) $r['lang'],
						'object_type' => (string) $r['object_type'],
						'object_id'   => (int) $r['object_id'],
					)
				);
			}
			return $out;
		}
		foreach ( $urls as $u ) {
			if ( ! wp_http_validate_url( $u ) || ! AITP_Queue::same_site( $u ) ) {
				$out['bad'][] = $u;
				continue;
			}
			$obj = self::object_of( $u );
			// The site's own spelling of the address (the one the queue and TranslatePress use),
			// however it was typed (percent-encoded or not, with or without the trailing slash).
			if ( $obj[0] === 'post' ) {
				$link = (string) get_permalink( $obj[1] );
				$u    = $link !== '' ? $link : $u;
			} elseif ( $obj[0] === 'home' ) {
				$u = home_url( '/' );
			}
			foreach ( $langs as $lang ) {
				$turl = AITP_Queue::translated_url( $u, $lang );
				if ( $turl === '' || $turl === $u ) {
					$out['bad'][] = $u;
					continue 2;
				}
				$add(
					array(
						'url'         => $turl,
						'source_url'  => $u,
						'lang'        => $lang,
						'object_type' => $obj[0],
						'object_id'   => $obj[1],
					)
				);
			}
		}
		return $out;
	}

	/**
	 * A few pages of one language to read, so the auto repair learns where wrong rows are
	 * shown: the home page and two pages of each kind (post type, taxonomy) from the queue's
	 * page list, leaving out pages read in the last 7 days.
	 *
	 * @param string $lang Language.
	 * @param int    $max  Pages.
	 * @return array Each url, source_url, lang, object_type, object_id.
	 */
	public static function sample_plan( $lang, $max = AITP_Autofix_Logic::SAMPLE_PAGES ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, source_url, lang, object_type, object_id FROM ' . AITP_Schema::table( 'queue' ) . ' WHERE lang = %s ORDER BY priority, id LIMIT 3000', $lang ), ARRAY_A );
		if ( ! $rows ) {
			return array();
		}
		$recent = self::read_lately( $rows );
		// Kind of each page.
		$posts = array();
		$terms = array();
		foreach ( $rows as $r ) {
			if ( $r['object_type'] === 'post' ) {
				$posts[] = (int) $r['object_id'];
			} elseif ( $r['object_type'] === 'term' ) {
				$terms[] = (int) $r['object_id'];
			}
		}
		$ptype = array();
		foreach ( array_chunk( array_unique( array_filter( $posts ) ), 500 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( 'SELECT ID, post_type FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode( ',', $chunk ) . ')', ARRAY_A ) as $p ) {
				$ptype[ (int) $p['ID'] ] = (string) $p['post_type'];
			}
		}
		$tax = array();
		foreach ( array_chunk( array_unique( array_filter( $terms ) ), 500 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( 'SELECT term_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_id IN (' . implode( ',', $chunk ) . ')', ARRAY_A ) as $t ) {
				$tax[ (int) $t['term_id'] ] = (string) $t['taxonomy'];
			}
		}
		// phpcs:enable
		$items = array();
		foreach ( $rows as $r ) {
			if ( isset( $recent[ sha1( $r['lang'] . '|' . $r['url'] ) ] ) ) {
				continue;
			}
			$id = (int) $r['object_id'];
			if ( $r['object_type'] === 'home' ) {
				$group = 'home';
			} elseif ( $r['object_type'] === 'post' ) {
				$group = 'pt:' . ( isset( $ptype[ $id ] ) ? $ptype[ $id ] : '' );
			} elseif ( $r['object_type'] === 'term' ) {
				$group = 'tax:' . ( isset( $tax[ $id ] ) ? $tax[ $id ] : '' );
			} else {
				$group = (string) $r['object_type'];
			}
			$items[] = array(
				'url'         => (string) $r['url'],
				'source_url'  => (string) $r['source_url'],
				'lang'        => (string) $r['lang'],
				'object_type' => (string) $r['object_type'],
				'object_id'   => $id,
				'group'       => $group,
			);
		}
		$out = array();
		foreach ( AITP_Autofix_Logic::sample_pages( $items, AITP_Autofix_Logic::SAMPLE_PER_TYPE, (int) $max ) as $it ) {
			unset( $it['group'] );
			$out[] = $it;
		}
		return $out;
	}

	/**
	 * Pages read in the last 7 days.
	 *
	 * @param array $pages  Each url, lang.
	 * @param int   $failed Also those that could not be read since this time (0 = no).
	 * @return array<string,true> Keys sha1( lang|url ).
	 */
	private static function read_lately( array $pages, $failed = 0 ) {
		global $wpdb;
		$out  = array();
		$when = "mapped_at >= %s AND http BETWEEN 200 AND 299 AND note = ''"; // With a note: it answered, but the plugin in it did not.
		$args = array( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) );
		if ( $failed ) {
			$when   = "( ( $when ) OR mapped_at >= %s )";
			$args[] = gmdate( 'Y-m-d H:i:s', (int) $failed );
		}
		foreach ( array_chunk( $pages, 500 ) as $chunk ) {
			$keys = array();
			foreach ( $chunk as $r ) {
				$keys[] = sha1( $r['lang'] . '|' . $r['url'] );
			}
			$ph = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT ukey FROM ' . AITP_Schema::table( 'pagemap' ) . " WHERE ukey IN ($ph) AND $when", array_merge( $keys, $args ) ) ) as $k ) {
				$out[ $k ] = true;
			}
		}
		return $out;
	}

	/** @return string Public post types as a list for SQL ("''" when there is none). */
	private static function post_types_sql() {
		return "'" . implode( "','", array_map( 'esc_sql', array_diff( array_values( get_post_types( array( 'public' => true ) ) ), array( 'attachment' ) ) ) ) . "'";
	}

	/**
	 * Published posts some texts belong to: the one a text names itself (see
	 * AITP_Autofix_Logic::post_id_in()), or those whose title it is. Pages the queue leaves out
	 * on purpose (cart, checkout) are left out here too.
	 *
	 * @param string[] $texts Key => original as stored.
	 * @return array<int|string,int[]> Key => post ids (the oldest and the newest with this title); texts that name none are left out.
	 */
	public static function posts_named( array $texts ) {
		global $wpdb;
		$skip = AITP_Queue::skipped_ids();
		$out  = array();
		$keys = array(); // Spelling, lower case => keys (the database compares titles without case).
		foreach ( $texts as $k => $text ) {
			$id = AITP_Autofix_Logic::post_id_in( $text );
			if ( $id ) {
				$out[ $k ] = array( $id );
				continue;
			}
			foreach ( AITP_Autofix_Logic::spellings( $text ) as $s ) {
				$keys[ strtolower( $s ) ][] = $k;
			}
		}
		$types = self::post_types_sql();
		foreach ( array_chunk( array_map( 'strval', array_keys( $keys ) ), 1000 ) as $chunk ) {
			$ph = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT MIN(ID) AS a, MAX(ID) AS b, MIN(post_title) AS t FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($types) AND post_title IN ($ph) GROUP BY BINARY post_title", $chunk ), ARRAY_A ) as $p ) {
				$s = strtolower( trim( (string) $p['t'] ) );
				foreach ( isset( $keys[ $s ] ) ? array_unique( $keys[ $s ] ) : array() as $k ) {
					$out[ $k ] = array_values( array_unique( array_merge( isset( $out[ $k ] ) ? $out[ $k ] : array(), array( (int) $p['a'], (int) $p['b'] ) ) ) );
				}
			}
		}
		foreach ( $out as $k => $ids ) {
			$out[ $k ] = array_values( array_diff( $ids, $skip ) );
		}
		return array_filter( $out );
	}

	/**
	 * Pages likely to show the wrong rows of a language that are on no known page. A product
	 * title is not linked to its page by TranslatePress, so on the hosted test site 630 of 672
	 * such rows were titles, shown on their own product page (2026-12-23). In this order: the
	 * post the text names itself, posts with this title, posts whose content has the text.
	 * Only a guess: the pages are read (nothing translated or saved), and a row is repaired
	 * only when its page did show it. Pages read lately are left out.
	 *
	 * Looking through the content takes a few seconds per call: $from says where the next call
	 * goes on. The search of a language is over when a call returns no page and $from is 0.
	 *
	 * @param string $lang Language.
	 * @param int    $max  Pages (about: the last posts looked at are not cut off).
	 * @param int    $from In: post id the content was looked through up to. Out: the same for the next call, 0 = all of it.
	 * @param int    $run  Start of the run: pages that failed since then are left out (not those of an
	 *                     earlier run: the owner may have repaired what kept them from loading).
	 * @return array Each url, source_url, lang, object_type, object_id.
	 */
	public static function likely_plan( $lang, $max = self::LIKELY_PAGES, &$from = 0, $run = 0 ) {
		global $wpdb;
		$last = max( 0, (int) $from );
		$from = 0;
		$out  = array();
		if ( ! in_array( $lang, AITP_Queue::published_languages(), true ) ) {
			return $out; // Visits are anonymous: 404.
		}
		$seen = array();
		$take = function ( array $ids ) use ( $lang, $run, &$out, &$seen ) {
			$new = array();
			foreach ( $ids as $id ) {
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$p           = AITP_Audit::post_page( $lang, (int) $id );
					if ( $p ) {
						$new[ $p['url'] ] = $p;
					}
				}
			}
			$recent = self::read_lately( array_values( $new ), $run );
			foreach ( $new as $url => $it ) {
				if ( ! isset( $recent[ sha1( $it['lang'] . '|' . $url ) ] ) ) {
					$out[] = $it;
				}
			}
		};
		// Texts that neither name a post nor are the title of one.
		$find = array();
		foreach ( array_chunk( array_values( array_unique( AITP_Audit::homeless( $lang ) ) ), 1000 ) as $part ) {
			$named = self::posts_named( $part );
			foreach ( $part as $i => $text ) {
				$forms = isset( $named[ $i ] ) ? array() : AITP_Autofix_Logic::spellings( $text );
				if ( $forms && strlen( $forms[0] ) >= 4 ) {
					$find[] = array( 'forms' => $forms, 'left' => 3 ); // Three posts per text are enough.
				}
			}
			if ( ! $last ) {
				$take( array_merge( array(), ...array_values( $named ) ) );
				if ( count( $out ) >= $max ) {
					return $out; // The next call finds these read and goes on with the others.
				}
			}
		}
		// Those: read the posts' content once and look for all of them at the same time.
		$types = self::post_types_sql();
		$skip  = AITP_Queue::skipped_ids();
		$end   = microtime( true ) + self::LIKELY_SECONDS;
		while ( $find ) {
			if ( count( $out ) >= $max || microtime( true ) > $end ) {
				$from = $last;
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ($types) AND post_content <> '' AND LENGTH(post_content) < 1000000 ORDER BY ID LIMIT 20", $last ), ARRAY_A );
			if ( ! $list ) {
				break;
			}
			$hits = array();
			foreach ( $list as $p ) {
				$last = (int) $p['ID'];
				foreach ( $find as $k => $f ) {
					foreach ( $f['forms'] as $s ) {
						if ( strpos( $p['post_content'], $s ) !== false ) {
							$hits[] = $last;
							if ( --$find[ $k ]['left'] < 1 ) {
								unset( $find[ $k ] );
							}
							break;
						}
					}
				}
			}
			$take( array_diff( $hits, $skip ) );
		}
		return $out;
	}

	/**
	 * @param string $url Default-language address.
	 * @return array{0:string,1:int} Object type and id.
	 */
	public static function object_of( $url ) {
		if ( untrailingslashit( strtok( $url, '?#' ) ) === untrailingslashit( home_url( '/' ) ) ) {
			return array( 'home', 0 );
		}
		$id = (int) url_to_postid( $url );
		return $id ? array( 'post', $id ) : array( 'url', 0 );
	}

	/**
	 * Start mapping.
	 *
	 * @param string[]   $urls  See plan().
	 * @param string[]   $langs See plan().
	 * @param array|null $items Pages to map instead of plan()'s (e.g. sample_plan()).
	 * @return array{error:string,pages:int,bad:string[]}
	 */
	public static function start( array $urls, array $langs, $items = null ) {
		$s = self::state();
		if ( $s['status'] === 'running' ) {
			return array( 'error' => 'running', 'pages' => 0, 'bad' => array() );
		}
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			return array( 'error' => 'no_translatepress', 'pages' => 0, 'bad' => array() );
		}
		$p = is_array( $items ) ? array( 'items' => array_values( $items ), 'bad' => array() ) : self::plan( $urls, $langs );
		if ( ! $p['items'] ) {
			return array( 'error' => 'no_pages', 'pages' => 0, 'bad' => $p['bad'] );
		}
		if ( count( $p['items'] ) > self::MAX_ITEMS ) {
			return array( 'error' => 'too_many', 'pages' => count( $p['items'] ), 'bad' => $p['bad'] );
		}
		AITP_Tasks::clear( 'map' );
		AITP_Tasks::add( 'map', $p['items'], array( 'AITP_Schema', 'map_key' ) );
		self::save(
			array(
				'status'  => 'running',
				'reason'  => '',
				'total'   => count( $p['items'] ),
				'i'       => 0,
				'ok'      => 0,
				'failed'  => 0,
				'next_at' => 0,
				'started' => time(),
				'ended'   => 0,
			)
		);
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 5, AITP_Queue::SCHEDULE, self::CRON );
		}
		( new AITP_WP_Log() )->log( 'notice', 'map_start', array( 'pages' => count( $p['items'] ), 'bad' => count( $p['bad'] ) ) );
		return array( 'error' => '', 'pages' => count( $p['items'] ), 'bad' => $p['bad'] );
	}

	/** @param string $reason Why. */
	public static function stop( $reason = 'manual' ) {
		$s = self::state();
		if ( $s['status'] === 'running' ) {
			$s['status'] = 'stopped';
			$s['reason'] = (string) $reason;
			$s['ended']  = time();
			self::save( $s );
		}
		AITP_Tasks::clear( 'map' );
		wp_clear_scheduled_hook( self::CRON );
	}

	/** WP-Cron tick. */
	public static function tick() {
		if ( self::state()['status'] !== 'running' ) {
			wp_clear_scheduled_hook( self::CRON );
			return;
		}
		$limit = (int) ini_get( 'max_execution_time' );
		self::step( $limit > 0 ? max( 20, min( 55, $limit - 10 ) ) : 55 );
	}

	/**
	 * Map pages for a while.
	 *
	 * @param int $seconds Wall time.
	 * @return array{result:string,wait:int,state:array} result: idle, busy, running, done, stopped.
	 */
	public static function step( $seconds ) {
		$s = self::state();
		if ( $s['status'] !== 'running' ) {
			return array( 'result' => 'idle', 'wait' => 0, 'state' => $s );
		}
		if ( ! self::lock( (int) $seconds + 120 ) ) {
			return array( 'result' => 'busy', 'wait' => 10, 'state' => $s );
		}
		$end    = time() + (int) $seconds;
		$result = 'running';
		$wait   = 0;
		$visits = 0;
		try {
			while ( true ) {
				$s = self::state();
				if ( $s['status'] !== 'running' ) {
					$result = $s['status'];
					break;
				}
				$next = AITP_Tasks::first( 'map', 1, true );
				if ( ! $next ) {
					$s['status'] = 'done';
					$s['ended']  = time();
					self::save( $s );
					wp_clear_scheduled_hook( self::CRON );
					( new AITP_WP_Log() )->log( 'notice', 'map_done', array( 'ok' => $s['ok'], 'failed' => $s['failed'] ) );
					$result = 'done';
					break;
				}
				$now = time();
				if ( $now < (int) $s['next_at'] ) {
					$w = (int) $s['next_at'] - $now;
					if ( $now + $w >= $end ) {
						$wait = $w;
						break;
					}
					sleep( $w );
					continue;
				}
				if ( $visits > 0 && time() + AITP_Queue::page_seconds() + 15 > $end ) {
					break; // Not enough time left for one more page in this request.
				}
				$visits++;
				$item = reset( $next );
				$ok   = is_array( $item ) && self::map_one( $item );
				AITP_Tasks::remove( array( key( $next ) ) );
				$s    = self::state();
				if ( $s['status'] !== 'running' ) {
					$result = $s['status'];
					break;
				}
				$s['i']       = (int) $s['i'] + 1;
				$s['next_at'] = time() + self::$gap;
				$s[ $ok ? 'ok' : 'failed' ]++;
				self::save( $s );
			}
		} finally {
			self::unlock();
		}
		return array( 'result' => $result, 'wait' => $wait, 'state' => self::state() );
	}

	/**
	 * Visit one page in read-only mode and store what it shows.
	 *
	 * @param array $item url, source_url, lang, object_type, object_id.
	 * @return bool Whether the page was read.
	 */
	public static function map_one( array $item ) {
		global $wpdb;
		$v     = AITP_Queue::visit( $item['url'], $item['lang'], AITP_Queue::page_seconds(), true );
		$ok    = $v['http'] >= 200 && $v['http'] < 300 && ! empty( $v['report'] );
		$rows  = $ok ? array_values( array_unique( array_map( 'intval', (array) $v['rows'] ) ) ) : array();
		$table = AITP_Schema::table( 'pagemap' );
		$ukey  = sha1( $item['lang'] . '|' . $item['url'] );
		$data  = array(
			'ukey'        => $ukey,
			'url'         => (string) $item['url'],
			'source_url'  => (string) $item['source_url'],
			'lang'        => (string) $item['lang'],
			'object_type' => (string) $item['object_type'],
			'object_id'   => (int) $item['object_id'],
			'http'        => (int) $v['http'],
			'note'        => $ok ? '' : ( $v['sig'] !== '' ? 'signature' : ( empty( $v['report'] ) && $v['http'] >= 200 && $v['http'] < 300 ? 'no_report' : 'http' ) ),
			'mapped_at'   => current_time( 'mysql', true ),
		);
		if ( $ok ) {
			$data['strings'] = (int) $v['strings'];
			$data['found']   = count( $rows );
			$data['unknown'] = (int) $v['unknown'];
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE ukey = %s", $ukey ) );
		if ( $id ) {
			$wpdb->update( $table, $data, array( 'id' => $id ) );
		} else {
			$wpdb->insert( $table, $data );
			$id = (int) $wpdb->insert_id;
		}
		if ( $ok && $id ) {
			// A failed visit keeps what an earlier visit found.
			$ps = AITP_Schema::table( 'pagestr' );
			$wpdb->delete( $ps, array( 'page_id' => $id ) );
			foreach ( array_chunk( $rows, 500 ) as $chunk ) {
				$vals = array();
				foreach ( $chunk as $r ) {
					$vals[] = $wpdb->prepare( '(%d,%s,%d)', $id, $item['lang'], $r );
				}
				$wpdb->query( "INSERT IGNORE INTO $ps (page_id, lang, row_id) VALUES " . implode( ',', $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}
		// phpcs:enable
		return $ok;
	}

	/**
	 * Whether a visit shows that the page no longer exists: WordPress answered (this plugin
	 * reported) and said so. A 404 without the report may come from a firewall or a cache.
	 *
	 * @param array $v Result of AITP_Queue::visit().
	 * @return bool
	 */
	public static function is_gone( array $v ) {
		return in_array( (int) $v['http'], array( 404, 410 ), true ) && ! empty( $v['report'] ) && $v['sig'] === '';
	}

	/**
	 * Remember that a page no longer exists: repairs do not go there any more. Reading the page
	 * map again brings it back should the page return.
	 *
	 * @param string $url  Address.
	 * @param string $lang Language.
	 * @param int    $http Answer (404 or 410).
	 */
	public static function mark_gone( $url, $lang, $http ) {
		global $wpdb;
		$wpdb->update( AITP_Schema::table( 'pagemap' ), array( 'http' => (int) $http, 'note' => 'http' ), array( 'ukey' => sha1( $lang . '|' . $url ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Read one page now (read-only visit) and say how much of it is translated.
	 *
	 * @param array $item url, source_url, lang, object_type, object_id.
	 * @param int   $list Untranslated strings to list (0 = none).
	 * @return array{ok:bool,http:int,note:string,strings:int,found:int,unknown:int,s0:int,s1:int,s2:int,untranslated:array}
	 *         untranslated: [text, reason] (reason '' when no failure is on record).
	 */
	public static function check( array $item, $list = 0 ) {
		global $wpdb;
		$out = array( 'ok' => false, 'http' => 0, 'note' => '', 'strings' => 0, 'found' => 0, 'unknown' => 0, 's0' => 0, 's1' => 0, 's2' => 0, 'untranslated' => array() );
		$ok  = self::map_one( $item );
		$id  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . AITP_Schema::table( 'pagemap' ) . ' WHERE ukey = %s', sha1( $item['lang'] . '|' . $item['url'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$p   = $id ? self::pages( array( 'ids' => array( $id ) ) )['rows'] : array();
		if ( ! $p ) {
			return $out;
		}
		$p   = $p[0];
		$out = array_merge( $out, array_intersect_key( $p, $out ) );
		foreach ( array( 'http', 'strings', 'found', 'unknown', 's0', 's1', 's2' ) as $k ) {
			$out[ $k ] = (int) $out[ $k ];
		}
		$out['ok'] = $ok;
		$dict      = self::dict_table( $item['lang'] );
		if ( $ok && $list > 0 && $dict !== '' && $out['s0'] > 0 ) {
			$tp  = get_option( 'trp_settings', array() );
			$src = is_array( $tp ) && isset( $tp['default-language'] ) ? (string) $tp['default-language'] : '';
			$ps  = AITP_Schema::table( 'pagestr' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT d.original FROM $ps p JOIN `$dict` d ON d.id = p.row_id WHERE p.page_id = %d AND d.status NOT IN (1,2) ORDER BY d.id LIMIT %d", $id, (int) $list ) );
			foreach ( $rows as $text ) {
				$reason = '';
				foreach ( array_unique( array( (string) $text, html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) ) as $t ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$r = $wpdb->get_var( $wpdb->prepare( 'SELECT reason FROM ' . AITP_Schema::table( 'failures' ) . ' WHERE fkey = %s', AITP_Translator::failure_key( $t, $src, $item['lang'] ) ) );
					if ( is_string( $r ) && $r !== '' ) {
						$reason = $r;
						break;
					}
				}
				$out['untranslated'][] = array( (string) $text, $reason );
			}
		}
		return $out;
	}

	/* -------------------------------------------------------------------------------------
	 * Reading the map.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Mapped pages with counts.
	 *
	 * meta    = rows TranslatePress links to the post (post_parent_id), whatever renders;
	 * found   = rows the rendered page shows; s1/s2/s0 = of those, machine / manual / not
	 * translated; unknown = page strings with no row in the dictionary table.
	 *
	 * @param array $f lang, q (address contains), ids (page ids), page, per_page.
	 * @return array{total:int,rows:array}
	 */
	public static function pages( array $f = array() ) {
		global $wpdb;
		$table = AITP_Schema::table( 'pagemap' );
		$where = array( '1=1' );
		if ( ! empty( $f['lang'] ) ) {
			$where[] = $wpdb->prepare( 'lang = %s', (string) $f['lang'] );
		}
		if ( ! empty( $f['q'] ) ) {
			$where[] = $wpdb->prepare( '(url LIKE %s OR source_url LIKE %s)', '%' . $wpdb->esc_like( (string) $f['q'] ) . '%', '%' . $wpdb->esc_like( (string) $f['q'] ) . '%' );
		}
		if ( isset( $f['ids'] ) ) {
			$ids     = array_values( array_filter( array_map( 'intval', (array) $f['ids'] ) ) );
			$where[] = $ids ? 'id IN (' . implode( ',', $ids ) . ')' : '0=1';
		}
		$w        = implode( ' AND ', $where );
		$per_page = isset( $f['per_page'] ) ? max( 1, (int) $f['per_page'] ) : 50;
		$page     = isset( $f['page'] ) ? max( 1, (int) $f['page'] ) : 1;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $w" );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $w ORDER BY source_url, lang LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		// phpcs:enable
		$meta = self::meta_table();
		foreach ( $rows as &$r ) {
			$r      += array( 'meta' => 0, 'meta_found' => 0, 's1' => 0, 's2' => 0, 's0' => 0 );
			$dict    = self::dict_table( $r['lang'] );
			if ( $dict === '' ) {
				continue;
			}
			$ps = AITP_Schema::table( 'pagestr' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$c = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(d.status = 1) s1, SUM(d.status = 2) s2, SUM(d.status NOT IN (1,2)) s0 FROM $ps p JOIN `$dict` d ON d.id = p.row_id WHERE p.page_id = %d", (int) $r['id'] ), ARRAY_A );
			if ( $c ) {
				$r['s1'] = (int) $c['s1'];
				$r['s2'] = (int) $c['s2'];
				$r['s0'] = (int) $c['s0'];
			}
			if ( $meta !== '' && $r['object_type'] === 'post' && (int) $r['object_id'] ) {
				$r['meta']       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT d.id) FROM `$dict` d JOIN `$meta` m ON m.original_id = d.original_id WHERE m.meta_key = 'post_parent_id' AND m.meta_value = %s", (string) (int) $r['object_id'] ) );
				$r['meta_found'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT d.id) FROM `$dict` d JOIN `$meta` m ON m.original_id = d.original_id JOIN $ps p ON p.row_id = d.id AND p.page_id = %d WHERE m.meta_key = 'post_parent_id' AND m.meta_value = %s", (int) $r['id'], (string) (int) $r['object_id'] ) );
			}
			// phpcs:enable
		}
		unset( $r );
		return array( 'total' => $total, 'rows' => $rows );
	}

	/**
	 * Candidate list of the machine-translated rows that some pages show (manual translations
	 * and untranslated rows are left out), in the format of "Import candidate list".
	 *
	 * @param int[] $page_ids Mapped page ids (empty = every mapped page).
	 * @return array{rows:array,pages:array}
	 */
	public static function export( array $page_ids ) {
		global $wpdb;
		$table = AITP_Schema::table( 'pagemap' );
		$ps    = AITP_Schema::table( 'pagestr' );
		$ids   = array_values( array_filter( array_map( 'intval', $page_ids ) ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$pages = (array) $wpdb->get_results( "SELECT id, url, source_url, lang, found, http, note, mapped_at FROM $table" . ( $ids ? ' WHERE id IN (' . implode( ',', $ids ) . ')' : '' ) . ' ORDER BY source_url, lang', ARRAY_A );
		$rows  = array();
		foreach ( $pages as $p ) {
			$dict = self::dict_table( $p['lang'] );
			if ( $dict === '' ) {
				continue;
			}
			$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT d.id, d.original, d.translated FROM $ps p JOIN `$dict` d ON d.id = p.row_id WHERE p.page_id = %d AND d.status = 1 ORDER BY d.id", (int) $p['id'] ), ARRAY_A );
			foreach ( $list as $r ) {
				$k = $p['lang'] . '|' . $r['id'];
				if ( ! isset( $rows[ $k ] ) ) {
					$rows[ $k ] = array(
						'language' => $p['lang'],
						'table'    => 'dictionary',
						'id'       => (string) $r['id'],
						'original' => (string) $r['original'],
						'old'      => (string) $r['translated'],
						'pages'    => array(),
					);
				}
				$rows[ $k ]['pages'][] = $p['url'];
			}
		}
		// phpcs:enable
		return array( 'rows' => array_values( $rows ), 'pages' => $pages );
	}

	/**
	 * Mapped pages that show some rows of one language, at most ROW_PAGES per row (pages that no
	 * longer exist are left out). Pages are counted first, so a footer line shown on 2,000 pages
	 * does not load 2,000 rows into memory.
	 *
	 * @param string $lang    Language.
	 * @param int[]  $row_ids Dictionary row ids.
	 * @param array  $wide    Filled: row id => true for rows shown on more pages than returned.
	 * @return array<int,array<int,array{url:string,source_url:string,lang:string,object_type:string,object_id:int}>> row id => pages
	 */
	public static function pages_of_rows( $lang, array $row_ids, &$wide = null ) {
		global $wpdb;
		$wide = array();
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $row_ids ) ) ) );
		$out  = array();
		if ( ! $ids ) {
			return $out;
		}
		$table = AITP_Schema::table( 'pagemap' );
		$ps    = AITP_Schema::table( 'pagestr' );
		$cols  = 'p.row_id, m.url, m.source_url, m.lang, m.object_type, m.object_id';
		$add   = function ( array $rows ) use ( &$out ) {
			foreach ( $rows as $r ) {
				$out[ (int) $r['row_id'] ][] = array(
					'url'         => (string) $r['url'],
					'source_url'  => (string) $r['source_url'],
					'lang'        => (string) $r['lang'],
					'object_type' => (string) $r['object_type'],
					'object_id'   => (int) $r['object_id'],
				);
			}
		};
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$n     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_id, COUNT(*) AS n FROM $ps WHERE lang = %s AND row_id IN (" . implode( ',', $chunk ) . ') GROUP BY row_id', $lang ), ARRAY_A );
			$few   = array();
			foreach ( $n as $c ) {
				if ( (int) $c['n'] <= self::ROW_PAGES ) {
					$few[] = (int) $c['row_id'];
					continue;
				}
				$wide[ (int) $c['row_id'] ] = true;
				// Pages of a post first (the post the text belongs to is usually among them), then the oldest mapped.
				$add( (array) $wpdb->get_results( $wpdb->prepare( "SELECT $cols FROM $ps p JOIN $table m ON m.id = p.page_id WHERE p.lang = %s AND p.row_id = %d AND m.http NOT IN (404,410) ORDER BY m.object_type = 'post' DESC, m.id LIMIT %d", $lang, (int) $c['row_id'], self::ROW_PAGES ), ARRAY_A ) );
			}
			if ( $few ) {
				$add( (array) $wpdb->get_results( $wpdb->prepare( "SELECT $cols FROM $ps p JOIN $table m ON m.id = p.page_id WHERE p.lang = %s AND m.http NOT IN (404,410) AND p.row_id IN (" . implode( ',', $few ) . ')', $lang ), ARRAY_A ) );
			}
		}
		// phpcs:enable
		return $out;
	}

	/** Forget every mapped page (TranslatePress data is not touched). */
	public static function clear() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'TRUNCATE TABLE ' . AITP_Schema::table( 'pagestr' ) );
		$wpdb->query( 'TRUNCATE TABLE ' . AITP_Schema::table( 'pagemap' ) );
		// phpcs:enable
	}

	/* -------------------------------------------------------------------------------------
	 * TranslatePress tables.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param string $lang Language.
	 * @return string Dictionary table ('' if none).
	 */
	private static function dict_table( $lang ) {
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			return '';
		}
		$q = TRP_Translate_Press::get_trp_instance()->get_component( 'query' );
		return $q ? (string) $q->get_table_name( $lang ) : '';
	}

	/** @return string TranslatePress original meta table ('' if none). */
	private static function meta_table() {
		global $wpdb;
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			return '';
		}
		$q    = TRP_Translate_Press::get_trp_instance()->get_component( 'query' );
		$meta = $q && method_exists( $q, 'get_table_name_for_original_meta' ) ? (string) $q->get_table_name_for_original_meta() : '';
		return $meta !== '' && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meta ) ) ) === $meta ? $meta : ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/* -------------------------------------------------------------------------------------
	 * Lock.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param int $ttl Seconds.
	 * @return bool
	 */
	private static function lock( $ttl ) {
		return AITP_Lock::acquire( self::LOCK, $ttl );
	}

	/** Release. */
	private static function unlock() {
		AITP_Lock::release( self::LOCK );
	}
}

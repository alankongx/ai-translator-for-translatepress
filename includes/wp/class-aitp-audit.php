<?php
/**
 * Audit and repair of translations already stored by TranslatePress.
 *
 * - Scan: reads machine translations (status 1) of every TranslatePress language table
 *   (regular strings and gettext) in small chunks and records findings in aitp_audit.
 *   Nothing in TranslatePress is changed by a scan.
 * - Repair: rows a person selected are backed up (aitp_repair) and set back to
 *   "not translated" (status 0) - only when still machine translated and unchanged since
 *   the scan. Their pages go back into the backfill queue, which has TranslatePress
 *   translate them again through the normal checks.
 * - Rollback: a repair batch is restored from its backup, except rows a person has
 *   translated manually in the meantime.
 *
 * Manual translations (status 2) are never read for changes, reset or restored over.
 * Rows are never deleted and tables are never emptied.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Audit {

	const STATE    = 'aitp_audit_state';
	const RECHECK  = 'aitp_recheck'; // A new check is due as soon as it can run (see recheck()).
	const LOCK     = 'aitp_audit_lock';
	const BATCHES  = 'aitp_repair_batches';
	const SETTINGS = 'aitp_audit_settings';
	const CRON     = 'aitp_audit_tick';
	const CHUNK    = 1000;
	const STUCK    = 600; // Seconds a check tries the same place before it is left out.

	/** @var bool The check under way keeps what was paid for (see start_scan()). */
	private static $keep = false;

	/** Hooks. */
	public static function boot() {
		add_action( self::CRON, array( __CLASS__, 'tick' ) );
		add_action( AITP_Spend::CUT, array( __CLASS__, 'month_cut' ), 10, 0 );
		add_action( 'update_option_' . AITP_Settings::OPTION, array( 'AITP_Spend', 'changed' ), 10, 2 );
	}

	/* -------------------------------------------------------------------------------------
	 * TranslatePress tables.
	 * ----------------------------------------------------------------------------------- */

	/** @return object|null TranslatePress query component. */
	private static function tp_query() {
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			return null;
		}
		$trp = TRP_Translate_Press::get_trp_instance();
		return $trp ? $trp->get_component( 'query' ) : null;
	}

	/**
	 * Whether the translations can be reached at all, asked before some are changed or put back.
	 *
	 * @return string '' = yes; no_tp (TranslatePress is not active) | database (it does not answer).
	 */
	public static function out_of_reach() {
		if ( ! self::tp_query() ) {
			return 'no_tp';
		}
		try {
			self::tables( true );
		} catch ( AITP_Db_Error $e ) {
			return 'database';
		}
		return '';
	}

	/** @return string TranslatePress default language. */
	public static function default_language() {
		$s = get_option( 'trp_settings', array() );
		return is_array( $s ) && ! empty( $s['default-language'] ) ? (string) $s['default-language'] : 'en_US';
	}

	/**
	 * Existing TranslatePress tables to audit.
	 *
	 * Many functions here have a last parameter $sure. A read the database did not answer looks like
	 * "nothing there"; for a page that only shows something that is good enough. Code that changes
	 * something, or notes something as finished, asks with $sure and gets an AITP_Db_Error instead.
	 *
	 * @param bool $sure Throw AITP_Db_Error when the database does not answer.
	 * @return array<int,array{kind:string,lang:string,table:string,originals:string}>
	 */
	public static function tables( $sure = false ) {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		$q = self::tp_query();
		if ( ! $q ) {
			return array();
		}
		$out    = array();
		$failed = false;
		foreach ( AITP_Queue::tp_languages() as $lang ) {
			foreach ( array( 'dictionary', 'gettext' ) as $kind ) {
				$t = self::table_entry( $q, $kind, $lang, $failed );
				if ( $t ) {
					$out[] = $t;
				}
			}
		}
		if ( $failed ) {
			if ( $sure ) {
				throw new AITP_Db_Error( 'SHOW TABLES' );
			}
			return $out; // Not kept: the next call looks again.
		}
		$cache = $out;
		return $out;
	}

	/**
	 * One table of TranslatePress.
	 *
	 * @param object $q      TranslatePress query component.
	 * @param string $kind   dictionary | gettext.
	 * @param string $lang   Language.
	 * @param bool   $failed Set when the database did not answer.
	 * @return array|null Table entry; null when there is none.
	 */
	private static function table_entry( $q, $kind, $lang, &$failed ) {
		$ask  = $kind === 'gettext' ? 'get_gettext_table_name' : 'get_table_name';
		$name = method_exists( $q, $ask ) ? (string) $q->$ask( $lang ) : '';
		if ( $name === '' || ! self::exists( $name, $failed ) ) {
			return null;
		}
		$ot = $kind === 'gettext' && method_exists( $q, 'get_table_name_for_gettext_original_strings' ) ? (string) $q->get_table_name_for_gettext_original_strings() : '';
		return array( 'kind' => $kind, 'lang' => $lang, 'table' => $name, 'originals' => $ot !== '' && self::exists( $ot, $failed ) ? $ot : '' );
	}

	/**
	 * @param string $table  Table name.
	 * @param bool   $failed Set when the database did not answer.
	 * @return bool
	 */
	private static function exists( $table, &$failed = false ) {
		global $wpdb;
		$found  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$failed = $failed || (string) $wpdb->last_error !== '';
		return $found === $table;
	}

	/**
	 * @param string $kind dictionary|gettext.
	 * @param string $lang Language.
	 * @return array|null Table entry.
	 */
	public static function table_for( $kind, $lang ) {
		$norm = strtolower( str_replace( '-', '_', (string) $lang ) );
		foreach ( self::tables() as $t ) {
			if ( $t['kind'] === $kind && strtolower( $t['lang'] ) === $norm ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * The table backups of a language belong to. TranslatePress keeps the table when a language is taken
	 * off the site, and shows its translations again when it comes back: it is asked for by its name then.
	 *
	 * @param string $kind dictionary|gettext.
	 * @param string $lang Language.
	 * @return array|null Table entry; null when there is no such table (any more).
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function table_of_backups( $kind, $lang ) {
		$t = self::table_for( $kind, $lang );
		$q = $t ? null : self::tp_query();
		if ( $q ) {
			$failed = false;
			$t      = self::table_entry( $q, $kind, $lang, $failed );
			if ( $failed ) {
				throw new AITP_Db_Error( 'SHOW TABLES' );
			}
		}
		return $t;
	}

	/**
	 * SELECT part returning id, original, translated, status (and original_id) for a table.
	 *
	 * @param array $t Table entry.
	 * @return string
	 */
	private static function select_rows( array $t ) {
		if ( $t['kind'] === 'gettext' && $t['originals'] !== '' ) {
			// A plural form (plural_form > 0) is the translation of the plural original: that is the
			// text TranslatePress sends to the engine, and what the check must compare with.
			// original_single: the singular, which backups made before 0.7.0 hold for such rows.
			$single = "COALESCE(NULLIF(ot.original, ''), tt.original)";
			return "SELECT tt.id, CASE WHEN tt.plural_form > 0 AND ot.original_plural IS NOT NULL AND ot.original_plural <> '' THEN ot.original_plural ELSE $single END AS original, $single AS original_single, tt.translated, tt.status, tt.original_id FROM `{$t['table']}` tt LEFT JOIN `{$t['originals']}` ot ON tt.original_id = ot.id";
		}
		return "SELECT tt.id, tt.original, tt.translated, tt.status, tt.original_id FROM `{$t['table']}` tt";
	}

	/**
	 * Current TranslatePress rows.
	 *
	 * @param array $t    Table entry.
	 * @param int[] $ids  Row ids.
	 * @param bool  $sure See tables().
	 * @return array<int,array> id => row
	 */
	public static function rows( array $t, array $ids, $sure = false ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( self::select_rows( $t ) . ' WHERE tt.id IN (' . implode( ',', $ids ) . ')', ARRAY_A );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		foreach ( $rows as $r ) {
			$out[ (int) $r['id'] ] = $r;
		}
		return $out;
	}

	/**
	 * @param string $kind Table kind.
	 * @return array Source language info.
	 */
	public static function source_info( $kind ) {
		return AITP_Languages::info( $kind === 'gettext' ? 'en_US' : self::default_language() );
	}

	/**
	 * Whether TranslatePress itself never sends this text to an engine (numbers, addresses,
	 * file names, code, very long texts...). It stores such text unchanged as the translation:
	 * not an error, and resetting it would only bring it back unchanged. TranslatePress's own
	 * rule is asked (a private method, read through reflection), so each version uses its own.
	 *
	 * @param string $text Original.
	 * @return bool False when it cannot be asked.
	 */
	public static function tp_skips( $text ) {
		static $m = null;
		if ( $m === null ) {
			$m = false;
			if ( class_exists( 'TRP_Machine_Translator' ) && method_exists( 'TRP_Machine_Translator', 'should_translate_string' ) ) {
				try {
					$obj = class_exists( 'TRP_Translate_Press' ) ? TRP_Translate_Press::get_trp_instance()->get_component( 'machine_translator' ) : null;
					if ( ! $obj instanceof TRP_Machine_Translator ) {
						$obj = ( new ReflectionClass( 'TRP_Machine_Translator' ) )->newInstanceWithoutConstructor();
					}
					$r = new ReflectionMethod( 'TRP_Machine_Translator', 'should_translate_string' );
					if ( PHP_VERSION_ID < 80100 ) {
						$r->setAccessible( true ); // Not needed any more since then, and a notice from PHP 8.5 on.
					}
					$m = array( $r, $obj );
				} catch ( Throwable $e ) {
					$m = false;
				}
			}
		}
		if ( ! $m ) {
			return false;
		}
		try {
			return ! $m[0]->invoke( $m[1], (string) $text );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * A row TranslatePress stored unchanged because it never translates such text.
	 *
	 * @param array $r Row: original, translated.
	 * @return bool
	 */
	public static function tp_kept( array $r ) {
		return is_string( $r['translated'] ) && trim( $r['translated'] ) === trim( (string) $r['original'] ) && self::tp_skips( (string) $r['original'] );
	}

	/* -------------------------------------------------------------------------------------
	 * Settings.
	 * ----------------------------------------------------------------------------------- */

	/** @return array */
	public static function settings() {
		$s = get_option( self::SETTINGS, array() );
		return array_merge( array( 'ai_check' => false, 'gettext' => true ), is_array( $s ) ? $s : array() );
	}

	/** @param array $in Raw input. */
	public static function save_settings( array $in ) {
		update_option(
			self::SETTINGS,
			array(
				'ai_check' => ! empty( $in['ai_check'] ),
				'gettext'  => ! empty( $in['gettext'] ),
			),
			false
		);
	}

	/* -------------------------------------------------------------------------------------
	 * Scan.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param bool $sure From the database itself, whatever a cache says; an error when it does not
	 *                   answer (it would look like "never checked").
	 * @return array
	 * @throws AITP_Db_Error With $sure.
	 */
	public static function state( $sure = false ) {
		global $wpdb;
		if ( $sure ) {
			$s = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			AITP_Db_Error::check();
		} else {
			$s = get_option( self::STATE, array() );
		}
		return array_merge(
			array(
				'status'   => 'idle',
				'scan'     => 0,
				'tables'   => array(),
				'ti'       => 0,
				'phase'    => 'shared',
				'last_id'  => 0,
				'scanned'  => 0,
				'started'  => 0,
				'finished' => 0,
				'rows'     => array(),
				'tp_kept'  => 0, // Rows TranslatePress stores unchanged on purpose (not recorded).
				'fails'    => 0, // Steps in a row that ended at the same place, because the database did not answer,
				'since'    => 0, // and when that began (see stuck()).
				'left'     => array(), // What was left out for it: kind:lang, or kind:lang:shared;
				'like'     => '',      // and the error it was last left out for.
			),
			is_array( $s ) ? $s : array()
		);
	}

	/** @param array $s State. */
	private static function set_state( array $s ) {
		update_option( self::STATE, $s, false );
	}

	/**
	 * The tables a check reads.
	 *
	 * @return array<int,array{0:string,1:string}> kind, language.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function to_scan() {
		$gettext = self::settings()['gettext'];
		$out     = array();
		foreach ( self::tables( true ) as $t ) {
			if ( $t['kind'] !== 'gettext' || $gettext ) {
				$out[] = array( $t['kind'], $t['lang'] );
			}
		}
		return $out;
	}

	/**
	 * Start a new scan of all tables.
	 *
	 * @param bool $keep_tried Started by an update, not by a person: what was paid for stays (rows
	 *                         the auto repair gave up on, and rows the AI check found wrong).
	 * @return array State.
	 */
	public static function start_scan( $keep_tried = false ) {
		delete_option( self::RECHECK );
		try {
			$tables = self::to_scan();
		} catch ( AITP_Db_Error $e ) {
			$tables = array(); // The first step asks again.
		}
		$s = array(
			'status'   => 'running',
			'scan'     => max( time(), (int) ( self::state()['scan'] ?? 0 ) + 1 ), // Never the same twice, also within one second.
			'tables'   => $tables,
			'ti'       => 0,
			'phase'    => 'shared',
			'last_id'  => 0,
			'scanned'  => 0,
			'started'  => time(),
			'finished' => 0,
			'rows'     => array(),
			'tp_kept'  => 0,
			'keep'     => (bool) $keep_tried,
			'fails'    => 0,
			'since'    => 0,
			'left'     => array(),
			'like'     => '',
		);
		self::set_state( $s );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 30, AITP_Queue::SCHEDULE, self::CRON );
		}
		return $s;
	}

	/**
	 * Check again after an update that changed the rules (read-only, no cost). A check that was
	 * under way starts over, since half of it used the old rules. Waits while a repair is running
	 * or paused, while TranslatePress is off (no tables to read), and while another request is in
	 * the middle of a step (it would write its old state over the new one): tried again with the
	 * next background step, on the home page and every day.
	 */
	public static function recheck() {
		try {
			$s = self::state( true );
		} catch ( AITP_Db_Error $e ) {
			update_option( self::RECHECK, 1, false );
			return;
		}
		if ( ! in_array( $s['status'], array( 'done', 'running' ), true ) ) {
			delete_option( self::RECHECK );
			return; // Never checked, or stopped by a person.
		}
		if ( ! self::tables() || AITP_Autofix::state()['status'] === 'running' || in_array( AITP_Fixall::stage(), array( 'trial', 'rest', 'paused' ), true ) || ! self::lock( 30 ) ) {
			update_option( self::RECHECK, 1, false );
			return;
		}
		if ( AITP_Fixall::stage() === 'undone' ) {
			delete_option( AITP_Fixall::OPTION ); // Says nothing about the new result. A stopped repair keeps its card: it can be undone there.
		}
		self::start_scan( true );
		self::unlock();
	}

	/** The new check that had to wait. */
	public static function recheck_due() {
		if ( get_option( self::RECHECK ) ) {
			self::recheck();
		}
	}

	/** Stop a running scan (findings so far are kept). */
	public static function stop_scan() {
		$s = self::state();
		if ( $s['status'] === 'running' ) {
			$s['status'] = 'stopped';
			self::set_state( $s );
		}
		wp_clear_scheduled_hook( self::CRON );
	}

	/** WP-Cron tick. */
	public static function tick() {
		self::recheck_due();
		try {
			$s = self::state( true );
		} catch ( AITP_Db_Error $e ) {
			return; // Next minute.
		}
		if ( $s['status'] !== 'running' ) {
			wp_clear_scheduled_hook( self::CRON );
			return;
		}
		self::step( 40 );
	}

	/**
	 * Advance the scan. A table that cannot be read now is not an empty one (what was found there would
	 * count as repaired): the step ends, and the next one goes on from the same place.
	 *
	 * @param int $seconds Wall time.
	 * @return array{result:string,state:array,why?:string} result: running, done, idle, busy; why (busy
	 *         only): other (another request is at it), no_tp or database (see out_of_reach()).
	 */
	public static function step( $seconds ) {
		try {
			$s = self::state( true );
		} catch ( AITP_Db_Error $e ) {
			return array( 'result' => 'busy', 'state' => self::state(), 'why' => 'database' );
		}
		if ( $s['status'] !== 'running' ) {
			return array( 'result' => 'idle', 'state' => $s );
		}
		$why = self::out_of_reach();
		if ( $why !== '' ) {
			return array( 'result' => 'busy', 'state' => $s, 'why' => $why );
		}
		if ( ! self::lock( $seconds + 60 ) ) {
			return array( 'result' => 'busy', 'state' => $s, 'why' => 'other' );
		}
		$end = microtime( true ) + $seconds;
		$v   = new AITP_Validator( AITP_Settings::rules() );
		$at  = null; // As saved: where the next step goes on.
		try {
			$s = self::state( true ); // Another request may have started the check anew just before.
			if ( ! $s['tables'] ) {
				$s['tables'] = self::to_scan();
			}
			self::$keep = ! empty( $s['keep'] );
			$at         = $s;
			while ( microtime( true ) < $end && $s['status'] === 'running' && $s['ti'] < count( $s['tables'] ) ) {
				list( $kind, $lang ) = $s['tables'][ $s['ti'] ];
				$t                   = self::table_for( $kind, $lang );
				if ( ! $t ) {
					$s = self::next_table( $s );
				} elseif ( $s['phase'] === 'shared' ) {
					self::scan_shared( $t, (int) $s['scan'] );
					$s['phase']   = 'twins';
					$s['last_id'] = 0;
					$s['twin_n']  = 0;
				} elseif ( $s['phase'] === 'twins' ) {
					// 0.8.5. In lots, and where it has come to is saved: a site with many such texts must not hold the step up.
					$m           = self::scan_twins( $t, (int) $s['scan'], (int) $s['last_id'], $end );
					$s['twin_n'] = ( isset( $s['twin_n'] ) ? (int) $s['twin_n'] : 0 ) + $m['n'];
					if ( ! $m['at'] || $s['twin_n'] >= self::TWIN_MAX ) {
						$s['phase']   = 'rows';
						$s['last_id'] = 0;
					} else {
						$s['last_id'] = $m['at'];
					}
				} elseif ( self::scan_chunk( $t, $v, $s ) < self::CHUNK ) {
					$key = $t['kind'] . ':' . $t['lang'];
					self::scan_neighbors( $t, (int) $s['scan'], isset( $s['rows'][ $key ] ) ? (int) $s['rows'][ $key ] : 0 );
					$s = self::next_table( $s );
				}
				$s['fails'] = 0;
				$s['since'] = 0;
				self::set_state( $s );
				$at = $s;
			}
			if ( $s['status'] === 'running' && $s['ti'] >= count( $s['tables'] ) ) {
				$s = self::finish( $s );
			}
		} catch ( AITP_Db_Error $e ) {
			$s = $at ? self::stuck( $at, $e->getMessage() ) : $s;
			return array( 'result' => 'busy', 'state' => $s, 'why' => 'database' );
		} finally {
			self::unlock();
		}
		return array( 'result' => $s['status'] === 'running' ? 'running' : 'done', 'state' => $s );
	}

	/**
	 * A step ended because the database did not answer. What keeps failing for ten minutes while the rest
	 * of the database answers (a damaged table, a query the server cuts off) is left out, so that the check
	 * comes to an end; what was found there before stays in the list (see finish()). The next place that
	 * fails in the very same way is left out after a minute.
	 *
	 * @param array  $s     State as saved last.
	 * @param string $error Error of the database.
	 * @return array State.
	 */
	private static function stuck( array $s, $error ) {
		$s['fails'] = (int) $s['fails'] + 1;
		$s['since'] = $s['since'] ? (int) $s['since'] : time();
		$like       = preg_replace( '~[\'"`][^\'"`]*[\'"`]|\d+~', '', (string) $error ); // Without the names of tables.
		if ( $s['fails'] >= 5 && time() - $s['since'] >= ( $s['left'] && $like === $s['like'] ? MINUTE_IN_SECONDS : self::STUCK ) ) {
			$s['like'] = $like;
			$at = $s['ti'] < count( $s['tables'] ) ? implode( ':', $s['tables'][ $s['ti'] ] ) : '';
			( new AITP_WP_Log() )->log( 'error', 'audit_left_out', array( 'table' => $at, 'part' => $at === '' ? 'end' : $s['phase'], 'error' => $error ) );
			$s['fails'] = 0;
			$s['since'] = 0;
			if ( $at === '' ) {
				return self::close( $s );
			}
			if ( in_array( $s['phase'], array( 'shared', 'twins' ), true ) ) {
				$s['left'][]  = $at . ':shared'; // The same text for unlike originals is not looked for; every text is still checked.
				$s['phase']   = 'rows';
				$s['last_id'] = 0;
			} else {
				$s['left'][] = $at;
				$s           = self::next_table( $s );
			}
		}
		self::set_state( $s );
		return $s;
	}

	/**
	 * @param array $s State.
	 * @return array
	 */
	private static function next_table( array $s ) {
		$s['ti']++;
		$s['phase']   = 'shared';
		$s['last_id'] = 0;
		return $s;
	}

	/**
	 * Check the next chunk of machine translations of one table.
	 *
	 * @param array          $t Table entry.
	 * @param AITP_Validator $v Validator.
	 * @param array          $s State (updated).
	 * @return int Rows read.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function scan_chunk( array $t, AITP_Validator $v, array &$s ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( self::select_rows( $t ) . ' WHERE tt.status = 1 AND tt.id > %d ORDER BY tt.id LIMIT %d', (int) $s['last_id'], self::CHUNK ), ARRAY_A );
		AITP_Db_Error::check();
		$si   = self::source_info( $t['kind'] );
		$ti   = AITP_Languages::info( $t['lang'] );
		$found = array();
		$same  = array(); // Originals stored unchanged and called untranslated.
		foreach ( $rows as $i => $r ) {
			$s['last_id'] = (int) $r['id'];
			$f            = AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], $si, $ti );
			if ( $f && self::tp_kept( $r ) ) {
				$s['tp_kept'] = ( isset( $s['tp_kept'] ) ? (int) $s['tp_kept'] : 0 ) + 1; // TranslatePress keeps it as is on purpose.
				continue;
			}
			if ( $f ) {
				$found[ $i ] = $f;
				if ( $f['codes'] === array( 'untranslated' ) && AITP_Audit_Logic::unchanged( $r['original'], $r['translated'] ) ) {
					$same[ (string) $r['original'] ] = true;
				}
			}
		}
		$elsewhere = $same && $t['kind'] === 'dictionary' ? self::originals_elsewhere( $t, array_keys( $same ) ) : array();
		foreach ( $found as $i => $f ) {
			$r = $rows[ $i ];
			if ( $t['kind'] === 'dictionary' && isset( $same[ (string) $r['original'] ] ) ) {
				$f = AITP_Audit_Logic::native_identical( $f, (string) $r['original'], $r['translated'], isset( $elsewhere[ (string) $r['original'] ] ) );
			}
			self::record( $t, $r, $f, 'scan', (int) $s['scan'], true );
		}
		$key               = $t['kind'] . ':' . $t['lang'];
		$s['rows'][ $key ] = ( isset( $s['rows'][ $key ] ) ? (int) $s['rows'][ $key ] : 0 ) + count( $rows );
		$s['scanned']     += count( $rows );
		return count( $rows );
	}

	/**
	 * Originals that also exist in another language's dictionary (so they are source text).
	 *
	 * @param array    $t         Dictionary table entry.
	 * @param string[] $originals Originals.
	 * @return array<string,bool>
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function originals_elsewhere( array $t, array $originals ) {
		$out = array();
		foreach ( self::tables() as $o ) {
			if ( $o['kind'] !== 'dictionary' || $o['table'] === $t['table'] || ! $originals ) {
				continue;
			}
			foreach ( array_chunk( $originals, 100 ) as $chunk ) {
				foreach ( self::by_text( "SELECT original FROM `{$o['table']}` WHERE original", $chunk ) as $r ) {
					if ( in_array( (string) $r['original'], $chunk, true ) ) {
						$out[ (string) $r['original'] ] = true; // Byte for byte (the IN there ignores case).
					}
				}
			}
			$originals = array_values( array_diff( $originals, array_keys( $out ) ) );
		}
		return $out;
	}

	/**
	 * Rows by a list of texts. WordPress refuses to ask a table for a text it cannot hold (an emoji, and
	 * a table in the old "utf8"), every time: such a text counts as not there, and the others are asked for
	 * without it. Texts too long for one query are asked for in smaller lots.
	 *
	 * @param string   $select SELECT up to the column the texts are looked for in.
	 * @param string[] $texts  Texts.
	 * @return array[] Rows.
	 * @throws AITP_Db_Error When the database does not answer whatever the text is.
	 */
	public static function by_text( $select, array $texts ) {
		global $wpdb;
		$ask = function ( array $list ) use ( $wpdb, $select ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			return (array) $wpdb->get_results( $wpdb->prepare( "$select IN (" . implode( ',', array_fill( 0, count( $list ), '%s' ) ) . ')', $list ), ARRAY_A );
		};
		$rows = $ask( $texts );
		if ( (string) $wpdb->last_error === '' ) {
			return $rows;
		}
		$ask( array( 'x' ) );
		AITP_Db_Error::check();
		if ( count( $texts ) === 1 ) {
			$rows = $ask( $texts ); // Once more: it may have been the database after all.
			return (string) $wpdb->last_error === '' ? $rows : array();
		}
		$half = (int) ceil( count( $texts ) / 2 );
		return array_merge( self::by_text( $select, array_slice( $texts, 0, $half ) ), self::by_text( $select, array_slice( $texts, $half ) ) );
	}

	/**
	 * Find translations shared by unrelated originals in one table.
	 *
	 * @param array $t    Table entry.
	 * @param int   $scan Scan id.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function scan_shared( array $t, $scan ) {
		global $wpdb;
		AITP_Db_Error::saved( $wpdb->query( 'SET SESSION group_concat_max_len = 1000000' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$orig = $t['kind'] === 'gettext' && $t['originals'] !== '' ? "COALESCE(NULLIF(ot.original, ''), tt.original)" : 'tt.original';
		$from = $t['kind'] === 'gettext' && $t['originals'] !== '' ? "`{$t['table']}` tt LEFT JOIN `{$t['originals']}` ot ON tt.original_id = ot.id" : "`{$t['table']}` tt";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$groups = (array) $wpdb->get_col( "SELECT GROUP_CONCAT(tt.id ORDER BY tt.id) FROM $from WHERE tt.status = 1 AND CHAR_LENGTH(tt.translated) >= 12 GROUP BY MD5(tt.translated) HAVING COUNT(DISTINCT MD5($orig)) > 1 LIMIT 20000" );
		AITP_Db_Error::check();
		foreach ( $groups as $g ) {
			$ids  = array_slice( array_map( 'intval', explode( ',', (string) $g ) ), 0, 50 );
			$rows = self::rows( $t, $ids, true );
			if ( count( $rows ) < 2 ) {
				continue;
			}
			$first     = reset( $rows );
			$originals = array();
			foreach ( $rows as $id => $r ) {
				$originals[ $id ] = (string) $r['original'];
			}
			$flag = AITP_Audit_Logic::shared_suspects( (string) $first['translated'], $originals );
			foreach ( $flag as $id ) {
				$others = array_values( array_diff( array_keys( $rows ), array( $id ) ) );
				self::record(
					$t,
					$rows[ $id ],
					array(
						'severity' => AITP_Audit_Logic::SUSPECT,
						'codes'    => array( 'shared_translation' ),
						'details'  => array( 'same_as' => array_slice( $others, 0, 10 ) ),
					),
					'scan',
					$scan,
					true
				);
			}
		}
	}

	/** 0.8.5: rows with a translation that count as "the same text stored again": not parts of a block taken apart. */
	const TWIN_SQL = "tt.status IN (1,2) AND tt.translated <> '' AND (tt.block_type IS NULL OR tt.block_type <> 2)";

	/** 0.8.5: short texts by a machine, as the database can tell them (AITP_Audit_Logic::short_text() decides). */
	const SHORT_SQL = "tt.status = 1 AND tt.translated <> '' AND CHAR_LENGTH(tt.original) <= 240 AND (tt.block_type IS NULL OR tt.block_type <> 2)";

	/** 0.8.5: texts stored several times, read in one go / marked in one table at most. */
	const TWIN_LOT = 400;
	const TWIN_MAX = 20000;

	/**
	 * 0.8.5: a text TranslatePress stored in several rows (two visitors opened a new page at the same
	 * moment) whose translations differ. The page shows one of them, and nobody knows which: a repair
	 * of the other row changes nothing anybody sees. The rows by a machine are marked "for reference";
	 * the owner's AI settles one of them, and the others take the same (AITP_Agent::sync_twins()).
	 *
	 * @param array $t    Table entry.
	 * @param int   $scan Scan id.
	 * @param int   $from Texts whose first row is above this one.
	 * @param float $end  When the time is up.
	 * @return array{at:int,n:int} at: where the next call goes on (0: this table is through); n: texts marked.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function scan_twins( array $t, $scan, $from, $end ) {
		global $wpdb;
		$out = array( 'at' => 0, 'n' => 0 );
		if ( $t['kind'] !== 'dictionary' ) {
			return $out;
		}
		AITP_Db_Error::saved( $wpdb->query( 'SET SESSION group_concat_max_len = 1000000' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$groups = (array) $wpdb->get_col( $wpdb->prepare( "SELECT GROUP_CONCAT(tt.id ORDER BY tt.id) FROM `{$t['table']}` tt WHERE " . self::TWIN_SQL . ' GROUP BY MD5(tt.original) HAVING COUNT(*) > 1 AND COUNT(DISTINCT MD5(tt.translated)) > 1 AND SUM(tt.status = 1) > 0 AND MIN(tt.id) > %d ORDER BY MIN(tt.id) LIMIT %d', (int) $from, self::TWIN_LOT ) );
		AITP_Db_Error::check();
		foreach ( $groups as $g ) {
			$ids  = array_slice( array_map( 'intval', explode( ',', (string) $g ) ), 0, 50 );
			$rows = self::rows( $t, $ids, true );
			foreach ( $rows as $id => $r ) {
				if ( (int) $r['status'] !== 1 || self::tp_kept( $r ) ) {
					continue; // What a person wrote is not doubted: the others take it.
				}
				self::record( $t, $r, array( 'severity' => AITP_Audit_Logic::SUSPECT, 'codes' => array( 'twin_differs' ), 'details' => array( 'twins' => array_slice( array_values( array_diff( array_keys( $rows ), array( $id ) ) ), 0, 10 ) ) ), 'scan', $scan, true );
			}
			$out['n']++;
			$out['at'] = (int) $ids[0];
			if ( microtime( true ) > $end ) {
				return $out; // The rest in the next step, from here.
			}
		}
		if ( count( $groups ) < self::TWIN_LOT ) {
			$out['at'] = 0;
		}
		return $out;
	}

	/**
	 * 0.8.5: every row with the same text as some rows (byte for byte), by text.
	 *
	 * @param array $t    Dictionary table entry.
	 * @param array $rows id => row.
	 * @return array<string,array<int,array>> original => id => row (only texts with more than one row)
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	public static function twin_rows( array $t, array $rows ) {
		global $wpdb;
		$out = $rows ? self::same_original_rows( $t, $rows, true ) : array();
		$ids = array();
		foreach ( $out as $g ) {
			$ids = array_merge( $ids, array_keys( $g ) );
		}
		if ( ! $ids ) {
			return $out;
		}
		// Parts of a block that was taken apart are on no page: they neither take a translation nor give one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$old = array_flip( array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM `{$t['table']}` WHERE block_type = 2 AND id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' ) ) );
		AITP_Db_Error::check();
		foreach ( $out as $text => $g ) {
			$out[ $text ] = array_diff_key( $g, $old );
		}
		return array_filter(
			$out,
			function ( $g ) {
				return count( $g ) > 1;
			}
		);
	}

	/**
	 * 0.8.5: the owner's AI settled a translation (found it right, or wrote it), and these rows hold
	 * the very same text with the very same translation. They go on the list of what it looked at,
	 * as accept_checked() does: what a check doubted about them is closed, and they are not handed
	 * out once more when every short text is looked at.
	 *
	 * @param string  $lang  Language.
	 * @param array[] $rows  Row id => row.
	 * @param string  $label Name of the list.
	 * @return int Rows.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	public static function twins_right( $lang, array $rows, $label ) {
		if ( ! $rows ) {
			return 0;
		}
		$open  = self::open_findings( 'dictionary', $lang, array_keys( $rows ) );
		$items = array();
		foreach ( $rows as $id => $r ) {
			$items[] = array( 'row' => $r, 'f' => isset( $open[ (int) $id ] ) ? (int) $open[ (int) $id ] : 0 );
		}
		self::accept_checked( $lang, $items, $label );
		return count( $items );
	}

	/**
	 * 0.8.5: a row that is to take the translation of its twin has a finding to go with its backup.
	 *
	 * @param array $t Dictionary table entry.
	 * @param array $r Row.
	 * @return int Finding id (0: the database did not take it).
	 */
	public static function twin_finding( array $t, array $r ) {
		global $wpdb;
		$audit = AITP_Schema::table( 'audit' );
		$find  = $wpdb->prepare( "SELECT id FROM $audit WHERE kind = %s AND lang = %s AND row_id = %d", $t['kind'], $t['lang'], (int) $r['id'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id    = (int) $wpdb->get_var( $find ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $id ) {
			self::record( $t, $r, array( 'severity' => AITP_Audit_Logic::SUSPECT, 'codes' => array( 'twin_differs' ), 'details' => array() ), 'scan', (int) self::state()['scan'] );
			$id = (int) $wpdb->get_var( $find ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		return $id;
	}

	/**
	 * 0.8.5, when the owner asked for it: the next short texts (headings, buttons, labels) by a
	 * machine, from the newest down, are marked for the owner's AI to look at, although no rule doubts
	 * them: a short translation that belongs to another text passes every check of lengths. Rows a
	 * check has anything on already (open, repaired, accepted) and rows on the accepted list are
	 * passed over. Only a few at a time, so that the list of findings does not fill with them.
	 *
	 * @param array $t     Dictionary table entry.
	 * @param int   $below Rows below this id.
	 * @param int   $limit Rows read at most.
	 * @return array{at:int,read:int,marked:int} at: the lowest row read (the next call goes on below it).
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	public static function flag_short( array $t, $below, $limit = 300 ) {
		global $wpdb;
		$out = array( 'at' => (int) $below, 'read' => 0, 'marked' => 0 );
		if ( $t['kind'] !== 'dictionary' ) {
			return $out;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( self::select_rows( $t ) . ' WHERE ' . self::SHORT_SQL . ' AND tt.id < %d ORDER BY tt.id DESC LIMIT %d', (int) $below, (int) $limit ), ARRAY_A );
		AITP_Db_Error::check();
		if ( ! $rows ) {
			return $out;
		}
		$ids   = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$audit = AITP_Schema::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$has = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_id, state, codes FROM $audit WHERE kind = %s AND lang = %s AND row_id IN (" . implode( ',', $ids ) . ')', $t['kind'], $t['lang'] ), ARRAY_A ) as $f ) {
			$has[ (int) $f['row_id'] ] = true;
			if ( $f['state'] === 'open' && $f['codes'] === 'short_unchecked' ) {
				$out['marked']++; // Marked by a request that was cut off before it could say so: still to look at.
			}
		}
		AITP_Db_Error::check();
		$acc  = self::accepted( $t['kind'], $t['lang'], $ids, true );
		$scan = (int) self::state( true )['scan'];
		$now  = current_time( 'mysql', true );
		$vals = array();
		foreach ( $rows as $r ) {
			$id           = (int) $r['id'];
			$out['at']    = $id;
			$out['read'] += 1;
			if ( isset( $has[ $id ] ) || ( isset( $acc[ $id ] ) && AITP_Audit_Logic::is_accepted( $r, $acc[ $id ] ) ) || ! AITP_Audit_Logic::short_text( $r ) || self::tp_kept( $r ) ) {
				continue;
			}
			$vals[] = $wpdb->prepare( "(%s, %s, %d, %s, %s, %s, 'short_unchecked', %s, '{}', 'scan', %d, 'open', '', %s)", $t['kind'], $t['lang'], $id, sha1( (string) $r['original'] ), sha1( (string) $r['translated'] ), AITP_Audit_Logic::SUSPECT, AITP_Audit_Logic::TIER_REF, $scan, $now );
		}
		foreach ( array_chunk( $vals, 100 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			AITP_Db_Error::saved( $wpdb->query( "INSERT IGNORE INTO $audit (kind, lang, row_id, original_hash, translated_hash, severity, codes, tier, details, source, scan, state, ai, updated_at) VALUES " . implode( ',', $chunk ) ) );
			$out['marked'] += count( $chunk );
		}
		return $out;
	}

	/**
	 * 0.8.5: how many short texts by a machine a table has (what flag_short() reads through).
	 *
	 * @param array $t Dictionary table entry.
	 * @return int
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	public static function short_count( array $t ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t['table']}` tt WHERE " . self::SHORT_SQL );
		AITP_Db_Error::check();
		return $n;
	}

	/** 0.8.5: the owner does not want short texts looked at any more: those marked and not looked at yet are taken off the list. */
	public static function drop_short() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'DELETE FROM ' . AITP_Schema::table( 'audit' ) . " WHERE state = 'open' AND codes = 'short_unchecked'" );
	}

	/**
	 * Rows around runs of misplaced-looking rows become suspects (for reference only).
	 *
	 * @param array $t       Table entry.
	 * @param int   $scan    Scan id.
	 * @param int   $scanned Rows of the table checked in this scan.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function scan_neighbors( array $t, $scan, $scanned ) {
		global $wpdb;
		$audit = AITP_Schema::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_id, codes FROM $audit WHERE kind = %s AND lang = %s AND scan = %d AND severity = 'error'", $t['kind'], $t['lang'], $scan ), ARRAY_A );
		AITP_Db_Error::check();
		// 0.8.4: also those an AI has replaced since. Else the rows around them would lose their mark with the next check, right when the run got thinner.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$done = (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_id, codes, tier FROM $audit WHERE kind = %s AND lang = %s AND state = 'fixed'", $t['kind'], $t['lang'] ), ARRAY_A );
		AITP_Db_Error::check();
		$ids  = array();
		// Replaced since, and its length alone had given it away, or an AI found it wrong when it looked: the short texts
		// beside it are marked one by one. Not beside what is still open: those are marked when it is replaced
		// (AITP_Agent::look_beside()), else every such finding would add up to six "for reference" for nobody.
		$by   = array();
		foreach ( array_merge( $rows, $done ) as $r ) {
			$codes = explode( ',', $r['codes'] );
			if ( AITP_Audit_Logic::shift_like( $codes ) ) {
				$ids[] = (int) $r['row_id'];
			}
			if ( isset( $r['tier'] ) && ( array_intersect( $codes, AITP_Audit_Logic::LENGTH_CODES ) || $r['tier'] !== AITP_Audit_Logic::TIER_A ) ) {
				$by[] = (int) $r['row_id'];
			}
		}
		self::flag_beside( $t, $by, $scan, true );
		// A run must be at least four times as dense as such rows are in the whole table.
		$density = $scanned > 0 ? 4 * count( $ids ) / $scanned : 0.0;
		foreach ( AITP_Audit_Logic::neighbor_ranges( $ids, 5, 3, 2, $density ) as $range ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$near = (array) $wpdb->get_results( $wpdb->prepare( self::select_rows( $t ) . ' WHERE tt.status = 1 AND tt.id BETWEEN %d AND %d LIMIT 200', $range[0], $range[1] ), ARRAY_A );
			AITP_Db_Error::check();
			foreach ( $near as $r ) {
				self::record(
					$t,
					$r,
					array(
						'severity' => AITP_Audit_Logic::SUSPECT,
						'codes'    => array( 'near_misaligned' ),
						'details'  => array( 'range' => $range ),
					),
					'scan',
					$scan,
					true
				);
			}
		}
	}

	/**
	 * 0.8.4: short texts right beside a translation that belonged to another text are marked "for
	 * reference": where one translation slipped, those next to it often did as well, and nothing in
	 * a short text shows it. Only rows no check has anything on yet; what the owner accepted stays so.
	 *
	 * @param array    $t    Table entry.
	 * @param int[]    $ids  Rows whose translation was that of another text.
	 * @param int|null $scan Scan id (null: that of the last check).
	 * @param bool     $sure See tables().
	 * @return int Rows marked.
	 * @throws AITP_Db_Error With $sure, when the database does not answer.
	 */
	public static function flag_beside( array $t, array $ids, $scan = null, $sure = false ) {
		global $wpdb;
		$near = AITP_Audit_Logic::beside( $ids );
		if ( ! $near || $t['kind'] !== 'dictionary' ) {
			return 0;
		}
		$audit = AITP_Schema::table( 'audit' );
		$scan  = $scan === null ? (int) self::state()['scan'] : (int) $scan;
		// Those marked like this by an earlier check are marked again: else the end of this check would take them for gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$has = (array) $wpdb->get_col( $wpdb->prepare( "SELECT row_id FROM $audit WHERE kind = %s AND lang = %s AND row_id IN (" . implode( ',', $near ) . ") AND NOT (state = 'open' AND codes = 'near_misaligned' AND scan <> %d)", $t['kind'], $t['lang'], $scan ) );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		$near = array_diff( $near, array_map( 'intval', $has ) );
		$n    = 0;
		foreach ( self::rows( $t, $near, $sure ) as $r ) {
			if ( (int) $r['status'] !== 1 || ! AITP_Audit_Logic::short_text( $r ) || self::tp_kept( $r ) ) {
				continue; // Not by a machine, or nothing an AI could compare.
			}
			self::record( $t, $r, array( 'severity' => AITP_Audit_Logic::SUSPECT, 'codes' => array( 'near_misaligned' ), 'details' => array( 'beside' => 1 ) ), 'scan', $scan, $sure );
			$n++;
		}
		return $n;
	}

	/**
	 * Store or merge a finding.
	 *
	 * @param array  $t      Table entry.
	 * @param array  $r      TranslatePress row.
	 * @param array  $f      Finding: severity, codes, details.
	 * @param string $source scan|import.
	 * @param int    $scan   Scan id.
	 * @param bool   $sure   See tables().
	 */
	private static function record( array $t, array $r, array $f, $source, $scan, $sure = false ) {
		global $wpdb;
		$table = AITP_Schema::table( 'audit' );
		$oh    = sha1( (string) $r['original'] );
		$th    = sha1( (string) $r['translated'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$old  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE kind = %s AND lang = %s AND row_id = %d", $t['kind'], $t['lang'], (int) $r['id'] ), ARRAY_A );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		$same = $old && $old['original_hash'] === $oh && $old['translated_hash'] === $th;
		$sev  = $f['severity'];
		$cod  = $f['codes'];
		$det  = $f['details'];
		if ( $same && ( (int) $old['scan'] === (int) $scan || $old['source'] === 'import' ) ) {
			// Same row seen twice in this scan (shared + row checks), or imported earlier: merge.
			$rank = array( 'review' => 1, 'suspect' => 2, 'error' => 3 );
			$sev  = $rank[ $old['severity'] ] >= $rank[ $sev ] ? $old['severity'] : $sev;
			$cod  = array_values( array_unique( array_merge( array_filter( explode( ',', $old['codes'] ) ), $cod ) ) );
			$det  = array_merge( (array) json_decode( (string) $old['details'], true ), $det );
		} elseif ( $same && $source === 'scan' && ( $sure ? self::$keep : ! empty( self::state()['keep'] ) ) ) {
			$paid = array_intersect( explode( ',', $old['codes'] ), array( 'ai_mismatch', 'auto_retried' ) );
			$cod  = array_values( array_unique( array_merge( $cod, $paid ) ) );
			$sev  = in_array( 'ai_mismatch', $paid, true ) ? AITP_Audit_Logic::ERROR : $sev;
		}
		$data = array(
			'kind'            => $t['kind'],
			'lang'            => $t['lang'],
			'row_id'          => (int) $r['id'],
			'original_hash'   => $oh,
			'translated_hash' => $th,
			'severity'        => $sev,
			'codes'           => substr( implode( ',', $cod ), 0, 255 ),
			'tier'            => AITP_Audit_Logic::tier( $sev, $cod ),
			'details'         => (string) wp_json_encode( $det ),
			'source'          => $old && $same && $old['source'] === 'import' ? 'import' : $source,
			'scan'            => (int) $scan,
			'updated_at'      => current_time( 'mysql', true ),
		);
		$fresh = AITP_Audit_Logic::is_accepted( $r, self::accepted( $t['kind'], $t['lang'], array( (int) $r['id'] ), $sure )[ (int) $r['id'] ] ?? array() ) ? 'accepted' : 'open';
		if ( ! $old ) {
			$data['state'] = $fresh;
			$data['ai']    = '';
			$done          = $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $sure ) {
				AITP_Db_Error::saved( $done );
			}
			return;
		}
		if ( ! $same ) {
			// The row changed since it was last recorded: a new finding.
			$data['state'] = $fresh;
			$data['ai']    = '';
			$data['batch'] = 0;
		} elseif ( $old['state'] !== 'dismissed' ) {
			// Also one noted as "changed": its row has the very text it was found with (again), or a
			// repair by rule set it aside until this check.
			$data['state'] = $fresh;
		}
		$done = $wpdb->update( $table, $data, array( 'id' => (int) $old['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $sure ) {
			AITP_Db_Error::saved( $done );
		}
	}

	/**
	 * End of a scan: open findings of earlier scans that were not seen again are gone. Those of a table
	 * that was left out stay (see stuck()).
	 *
	 * @param array $s State.
	 * @return array State.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function finish( array $s ) {
		global $wpdb;
		$table = AITP_Schema::table( 'audit' );
		$ai    = empty( $s['keep'] ) ? '1 = 0' : "FIND_IN_SET('ai_mismatch', codes) > 0"; // Found by the AI check (paid for): a check after an update keeps it.
		$kinds = array();
		foreach ( $s['tables'] as $tl ) {
			$key = implode( ':', $tl );
			if ( ! in_array( $key, $s['left'], true ) ) {
				$kinds[] = $wpdb->prepare( '(kind = %s AND lang = %s', $tl[0], $tl[1] ) . ( in_array( $key . ':shared', $s['left'], true ) ? " AND FIND_IN_SET('shared_translation', codes) = 0 AND FIND_IN_SET('twin_differs', codes) = 0)" : ')' );
			}
		}
		if ( $kinds ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			AITP_Db_Error::saved( $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE source = 'scan' AND state IN ('open','dismissed') AND scan <> %d AND NOT ($ai) AND codes <> 'short_unchecked' AND (" . implode( ' OR ', $kinds ) . ')', (int) $s['scan'] ) ) );
		}
		// Imported findings are kept until handled; those whose row no longer matches are moved aside.
		foreach ( $s['tables'] as $tl ) {
			$t = self::table_for( $tl[0], $tl[1] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$imp = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, row_id, original_hash, translated_hash FROM $table WHERE (source = 'import' OR $ai) AND state = 'open' AND kind = %s AND lang = %s", $tl[0], $tl[1] ), ARRAY_A );
			AITP_Db_Error::check();
			foreach ( array_chunk( $imp, 500 ) as $chunk ) {
				$cur = $t ? self::rows( $t, wp_list_pluck( $chunk, 'row_id' ), true ) : array();
				foreach ( $chunk as $f ) {
					$r = isset( $cur[ (int) $f['row_id'] ] ) ? $cur[ (int) $f['row_id'] ] : null;
					if ( AITP_Audit_Logic::reset_block( $f, $r ) !== '' ) {
						AITP_Db_Error::saved( $wpdb->update( $table, array( 'state' => 'changed' ), array( 'id' => (int) $f['id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					}
				}
			}
		}
		return self::close( $s );
	}

	/**
	 * @param array $s State.
	 * @return array State: finished.
	 */
	private static function close( array $s ) {
		$s['status']   = 'done';
		$s['finished'] = time();
		self::set_state( $s );
		wp_clear_scheduled_hook( self::CRON );
		( new AITP_WP_Log() )->log( 'info', 'audit', array( 'scanned' => (int) $s['scanned'], 'open' => self::counts()['open'] ) );
		return $s;
	}

	/* -------------------------------------------------------------------------------------
	 * Findings.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @return array{open:int,by:array,tiers:array,ref:int,accepted:int} by[lang][severity] and tiers[lang][tier]
	 *         for open findings; open leaves out the reference tier (rows next to errors, nothing to do).
	 */
	public static function counts() {
		global $wpdb;
		$table = AITP_Schema::table( 'audit' );
		$by    = array();
		$tiers = array();
		$open  = 0;
		$ref   = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_results( "SELECT lang, severity, tier, COUNT(*) n FROM $table WHERE state = 'open' GROUP BY lang, severity, tier", ARRAY_A ) as $r ) {
			$tier = $r['tier'] !== '' ? (string) $r['tier'] : AITP_Audit_Logic::TIER_B;
			$by[ $r['lang'] ][ $r['severity'] ]  = ( isset( $by[ $r['lang'] ][ $r['severity'] ] ) ? $by[ $r['lang'] ][ $r['severity'] ] : 0 ) + (int) $r['n'];
			$tiers[ $r['lang'] ][ $tier ]        = ( isset( $tiers[ $r['lang'] ][ $tier ] ) ? $tiers[ $r['lang'] ][ $tier ] : 0 ) + (int) $r['n'];
			if ( $tier === AITP_Audit_Logic::TIER_REF ) {
				$ref += (int) $r['n'];
			} else {
				$open += (int) $r['n'];
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$accepted = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE state = 'accepted'" );
		return array( 'open' => $open, 'by' => $by, 'tiers' => $tiers, 'ref' => $ref, 'accepted' => $accepted );
	}

	/**
	 * Build a WHERE clause from list filters.
	 *
	 * @param array $f lang, severity, tier, code, state, ai, source.
	 * @return string
	 */
	private static function where( array $f ) {
		global $wpdb;
		$w = array( '1=1' );
		$state = isset( $f['state'] ) && $f['state'] !== '' ? $f['state'] : 'open';
		if ( $state !== 'all' ) {
			$w[] = $wpdb->prepare( 'state = %s', $state );
		}
		foreach ( array( 'lang', 'severity', 'ai', 'source', 'kind', 'tier' ) as $k ) {
			if ( isset( $f[ $k ] ) && $f[ $k ] !== '' ) {
				$w[] = $wpdb->prepare( "$k = %s", $f[ $k ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		if ( ! empty( $f['code'] ) ) {
			$w[] = $wpdb->prepare( 'FIND_IN_SET(%s, codes)', $f['code'] );
		}
		if ( ! empty( $f['ids'] ) ) {
			$w[] = 'id IN (' . implode( ',', array_map( 'intval', (array) $f['ids'] ) ) . ')';
		}
		return implode( ' AND ', $w );
	}

	/**
	 * Findings with the current TranslatePress text.
	 *
	 * @param array $f        Filters.
	 * @param int   $page     Page (1-based).
	 * @param int   $per_page Rows per page.
	 * @return array{rows:array,total:int}
	 */
	public static function find( array $f, $page = 1, $per_page = 50 ) {
		global $wpdb;
		$table = AITP_Schema::table( 'audit' );
		$where = self::where( $f );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $where ORDER BY FIELD(severity,'error','suspect','review'), lang, row_id LIMIT %d OFFSET %d", $per_page, max( 0, ( $page - 1 ) * $per_page ) ), ARRAY_A );
		// phpcs:enable
		return array( 'rows' => self::with_text( $rows ), 'total' => $total );
	}

	/**
	 * @param array $rows Findings.
	 * @return array Findings with original, translated, status of the current row.
	 */
	private static function with_text( array $rows ) {
		$need = array();
		foreach ( $rows as $r ) {
			$need[ $r['kind'] . '|' . $r['lang'] ][] = (int) $r['row_id'];
		}
		$cur = array();
		foreach ( $need as $k => $ids ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			$cur[ $k ]           = $t ? self::rows( $t, $ids ) : array();
		}
		foreach ( $rows as &$r ) {
			$c              = isset( $cur[ $r['kind'] . '|' . $r['lang'] ][ (int) $r['row_id'] ] ) ? $cur[ $r['kind'] . '|' . $r['lang'] ][ (int) $r['row_id'] ] : null;
			$r['original']  = $c ? (string) $c['original'] : '';
			$r['translated'] = $c ? (string) $c['translated'] : '';
			$r['status']    = $c ? (int) $c['status'] : -1;
			$r['changed']   = ! $c || ( $r['state'] === 'open' && AITP_Audit_Logic::reset_block( $r, $c ) !== '' );
		}
		unset( $r );
		return $rows;
	}

	/**
	 * Findings matching filters, per language.
	 *
	 * @param array $f Filters (see where()).
	 * @return array<string,int> language => findings
	 */
	public static function lang_counts( array $f ) {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $wpdb->get_results( 'SELECT lang, COUNT(*) n FROM ' . AITP_Schema::table( 'audit' ) . ' WHERE ' . self::where( $f ) . ' GROUP BY lang ORDER BY lang', ARRAY_A ) as $r ) {
			$out[ (string) $r['lang'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Finding ids for an action: explicit ids, or every match of the filters (capped).
	 *
	 * @param array $f Filters (may hold ids).
	 * @return int[]
	 */
	public static function ids_for( array $f ) {
		global $wpdb;
		$table = AITP_Schema::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM $table WHERE " . self::where( $f ) . ' ORDER BY id LIMIT ' . AITP_Audit_Logic::MAX_ACTION_ROWS ) );
	}

	/**
	 * @param int[] $ids Finding ids.
	 * @return array Findings.
	 */
	private static function findings( array $ids ) {
		global $wpdb;
		$ids = array_slice( array_values( array_filter( array_map( 'intval', $ids ) ) ), 0, AITP_Audit_Logic::MAX_ACTION_ROWS );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (array) $wpdb->get_results( 'SELECT * FROM ' . AITP_Schema::table( 'audit' ) . ' WHERE id IN (' . implode( ',', $ids ) . ')', ARRAY_A );
	}

	/**
	 * Mark findings as not a problem (kept until the row changes).
	 *
	 * @param int[]  $ids   Finding ids.
	 * @param string $state dismissed|open.
	 * @return int
	 */
	public static function set_finding_state( array $ids, $state ) {
		global $wpdb;
		$ids = array_slice( array_values( array_filter( array_map( 'intval', $ids ) ) ), 0, AITP_Audit_Logic::MAX_ACTION_ROWS );
		if ( ! $ids || ! in_array( $state, array( 'dismissed', 'open' ), true ) ) {
			return 0;
		}
		$from = $state === 'open' ? 'dismissed' : 'open';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . AITP_Schema::table( 'audit' ) . " SET state = %s WHERE state = %s AND id IN (" . implode( ',', $ids ) . ')', $state, $from ) );
	}

	/* -------------------------------------------------------------------------------------
	 * Import of an external candidate list.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Match a candidate list against TranslatePress and record what still applies.
	 * A candidate counts only when id, original and old translation all match the
	 * current row and the row is still machine translated.
	 *
	 * @param string $content File content (JSON or CSV).
	 * @return array{read:int,bad:int,added:int,manual:int,changed:int,missing:int,untranslated:int}
	 */
	public static function import( $content ) {
		$p   = AITP_Audit_Logic::parse_import( $content );
		$out = array( 'read' => count( $p['rows'] ) + $p['bad'], 'bad' => $p['bad'], 'added' => 0, 'manual' => 0, 'changed' => 0, 'missing' => 0, 'untranslated' => 0, 'accepted' => 0 );
		$by  = array();
		foreach ( $p['rows'] as $c ) {
			$by[ $c['table'] . '|' . $c['lang'] ][] = $c;
		}
		$v    = new AITP_Validator( AITP_Settings::rules() );
		$scan = (int) self::state()['scan'];
		foreach ( $by as $k => $list ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			if ( ! $t ) {
				$out['missing'] += count( $list );
				continue;
			}
			foreach ( array_chunk( $list, 500 ) as $chunk ) {
				$cur = self::rows( $t, wp_list_pluck( $chunk, 'id' ) );
				$acc = self::accepted( $t['kind'], $t['lang'], wp_list_pluck( $chunk, 'id' ) );
				foreach ( $chunk as $c ) {
					$r     = isset( $cur[ $c['id'] ] ) ? $cur[ $c['id'] ] : null;
					$block = AITP_Audit_Logic::reset_block( array( 'original_hash' => sha1( $c['original'] ), 'translated_hash' => sha1( $c['old'] ) ), $r, isset( $acc[ $c['id'] ] ) ? $acc[ $c['id'] ] : array() );
					if ( $block !== '' ) {
						$out[ $block ]++;
						continue;
					}
					$f = AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], self::source_info( $kind ), AITP_Languages::info( $lang ) );
					if ( ! $f ) {
						$f = array( 'severity' => AITP_Audit_Logic::SUSPECT, 'codes' => array(), 'details' => array() );
					}
					$f['codes'][] = 'imported';
					self::record( $t, $r, $f, 'import', $scan );
					$out['added']++;
				}
			}
		}
		( new AITP_WP_Log() )->log( 'info', 'audit_import', $out );
		return $out;
	}

	/* -------------------------------------------------------------------------------------
	 * Accepted list: translations people have reviewed. Listed by the check, never repaired.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Whether a row's current text is on the accepted list (for the test journal's undo).
	 *
	 * @param string $kind dictionary|gettext.
	 * @param string $lang Language.
	 * @param array  $row  Row: id, original, translated.
	 * @return bool
	 */
	public static function row_accepted( $kind, $lang, array $row ) {
		if ( $kind === 'gettext' && ! isset( $row['original_single'] ) ) {
			// A raw row holds the singular: read it as the check does (plural original for plural forms).
			$t   = self::table_for( $kind, $lang );
			$cur = $t ? self::rows( $t, array( (int) $row['id'] ) ) : array();
			if ( isset( $cur[ (int) $row['id'] ] ) ) {
				$row = $cur[ (int) $row['id'] ];
			}
		}
		$acc = self::accepted( $kind, $lang, array( (int) $row['id'] ) );
		return AITP_Audit_Logic::is_accepted( $row, isset( $acc[ (int) $row['id'] ] ) ? $acc[ (int) $row['id'] ] : array() );
	}

	/**
	 * Accepted entries of some rows.
	 *
	 * @param string $kind dictionary|gettext.
	 * @param string $lang Language.
	 * @param int[]  $ids  Row ids.
	 * @param bool   $sure See tables().
	 * @return array<int,array<int,array{0:string,1:string}>> row id => [[original_hash, translated_hash]...]
	 */
	public static function accepted( $kind, $lang, array $ids, $sure = false ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		if ( ! $ids ) {
			return $out;
		}
		$table = AITP_Schema::table( 'protect' );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_id, original_hash, translated_hash FROM $table WHERE kind = %s AND lang = %s AND row_id IN (" . implode( ',', $chunk ) . ')', $kind, $lang ), ARRAY_A );
			if ( $sure ) {
				AITP_Db_Error::check();
			}
			foreach ( $rows as $a ) {
				$out[ (int) $a['row_id'] ][] = array( $a['original_hash'], $a['translated_hash'] );
			}
		}
		return $out;
	}

	/**
	 * Add reviewed translations to the accepted list. Only entries whose id, original and
	 * text still match the current row are kept; manual translations are protected anyway.
	 *
	 * @param string $content File content (JSON or CSV): language, id, original, translated (or new).
	 * @param string $label   Name of the list (shown in the admin page).
	 * Rows are found by id; when the id points elsewhere (copied site, other database), a
	 * page-text row is found by its exact original instead — only when exactly one row has it.
	 *
	 * @return array{read:int,bad:int,added:int,by_original:int,already:int,manual:int,changed:int,missing:int,untranslated:int,duplicate:int}
	 */
	public static function protect( $content, $label ) {
		global $wpdb;
		$label = substr( sanitize_text_field( (string) $label ), 0, 64 );
		$label = $label !== '' ? $label : gmdate( 'Y-m-d H:i' );
		$p     = AITP_Audit_Logic::parse_import( $content, array( 'new', 'translated', 'translation', 'text', 'old' ) );
		$out   = array( 'read' => count( $p['rows'] ) + $p['bad'], 'bad' => $p['bad'], 'added' => 0, 'by_original' => 0, 'already' => 0, 'manual' => 0, 'changed' => 0, 'missing' => 0, 'untranslated' => 0, 'duplicate' => 0 );
		$table = AITP_Schema::table( 'protect' );
		$by    = array();
		foreach ( $p['rows'] as $c ) {
			$by[ $c['table'] . '|' . $c['lang'] ][] = $c;
		}
		foreach ( $by as $k => $list ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			if ( ! $t ) {
				$out['missing'] += count( $list );
				continue;
			}
			foreach ( array_chunk( $list, 500 ) as $chunk ) {
				$cur = self::rows( $t, wp_list_pluck( $chunk, 'id' ) );
				foreach ( $chunk as $c ) {
					$r  = isset( $cur[ $c['id'] ] ) ? $cur[ $c['id'] ] : null;
					$by = 'id';
					if ( ( ! $r || (string) $r['original'] !== $c['original'] ) && $t['kind'] === 'dictionary' ) {
						$m = self::rows_by_original( $t, $c['original'] );
						if ( count( $m ) > 1 ) {
							$out['duplicate']++;
							continue;
						}
						$r  = $m ? $m[0] : null;
						$by = 'original';
					}
					if ( ! $r || (string) $r['original'] !== $c['original'] ) {
						$out['missing']++;
						continue;
					}
					if ( (string) $r['translated'] !== $c['old'] ) {
						$out['changed']++;
						continue;
					}
					if ( (int) $r['status'] === 2 ) {
						$out['manual']++;
						continue;
					}
					if ( (int) $r['status'] !== 1 ) {
						$out['untranslated']++;
						continue;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (kind, lang, row_id, original_hash, translated_hash, label, created_at) VALUES (%s, %s, %d, %s, %s, %s, %s)", $t['kind'], $t['lang'], (int) $r['id'], sha1( (string) $r['original'] ), sha1( (string) $r['translated'] ), $label, current_time( 'mysql', true ) ) );
					$out[ $n ? 'added' : 'already' ]++;
					if ( $n && $by === 'original' ) {
						$out['by_original']++;
					}
				}
			}
		}
		self::sync_accepted();
		( new AITP_WP_Log() )->log( 'info', 'audit_protect', array( 'label' => $label ) + $out );
		return $out;
	}

	/**
	 * Page-text rows with exactly this original (binary compare).
	 *
	 * @param array  $t        Table entry.
	 * @param string $original Original text.
	 * @return array[] Up to 2 rows (enough to tell unique from duplicate).
	 */
	private static function rows_by_original( array $t, $original ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( self::select_rows( $t ) . ' WHERE tt.original = %s AND BINARY tt.original = BINARY %s LIMIT 2', $original, $original ), ARRAY_A );
	}

	/**
	 * Remove one accepted list.
	 *
	 * @param string $label List name.
	 * @return int Entries removed.
	 */
	public static function unprotect( $label ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = (int) $wpdb->delete( AITP_Schema::table( 'protect' ), array( 'label' => (string) $label ) );
		self::sync_accepted();
		( new AITP_WP_Log() )->log( 'notice', 'audit_unprotect', array( 'label' => $label, 'removed' => $n ) );
		return $n;
	}

	/**
	 * Translations the owner's AI looked at and found right (0.8.4): on the accepted list under a
	 * name of their own, so that the owner sees them there and can take the whole list back; their
	 * findings are closed. As with every entry of that list, it holds until the row changes.
	 *
	 * @param string  $lang  Language.
	 * @param array[] $items row (TranslatePress row), f (finding id).
	 * @param string  $label Name of the list.
	 * @return int Findings closed.
	 */
	public static function accept_checked( $lang, array $items, $label ) {
		global $wpdb;
		$ids = array();
		foreach ( $items as $i ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . AITP_Schema::table( 'protect' ) . ' (kind, lang, row_id, original_hash, translated_hash, label, created_at) VALUES (%s, %s, %d, %s, %s, %s, %s)', 'dictionary', $lang, (int) $i['row']['id'], sha1( (string) $i['row']['original'] ), sha1( (string) $i['row']['translated'] ), substr( (string) $label, 0, 64 ), current_time( 'mysql', true ) ) );
			$ids[] = (int) $i['f'];
		}
		$ids = array_values( array_filter( $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->query( 'UPDATE ' . AITP_Schema::table( 'audit' ) . " SET state = 'accepted' WHERE state = 'open' AND id IN (" . implode( ',', $ids ) . ')' );
	}

	/** @return array<int,array{label:string,n:int,created:string}> */
	public static function protected_lists() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( 'SELECT label, COUNT(*) n, MIN(created_at) created FROM ' . AITP_Schema::table( 'protect' ) . ' GROUP BY label ORDER BY created', ARRAY_A );
	}

	/** Bring finding states in line with the accepted list. */
	private static function sync_accepted() {
		global $wpdb;
		$a = AITP_Schema::table( 'audit' );
		$p = AITP_Schema::table( 'protect' );
		$j = "$p p ON p.kind = a.kind AND p.lang = a.lang AND p.row_id = a.row_id AND p.original_hash = a.original_hash AND p.translated_hash = a.translated_hash";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE $a a JOIN $j SET a.state = 'accepted' WHERE a.state = 'open'" );
		$wpdb->query( "UPDATE $a a LEFT JOIN $j SET a.state = 'open' WHERE a.state = 'accepted' AND p.id IS NULL" );
		// phpcs:enable
	}

	/* -------------------------------------------------------------------------------------
	 * Repair and rollback.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Repair batches, newest first: the stored batch records, plus every batch that has backup
	 * rows but no complete record (a repair cut off before it finished, or a record lost).
	 * Such batches carry 'incomplete' => true; download and rollback work from the backup rows.
	 *
	 * Records are not capped since 0.7.0: callers ask only for what they show or need.
	 *
	 * @param int $since Only batches made since this Unix time (0: all).
	 * @param int $limit Only the newest ones (0: all).
	 * @param int $id    Only this batch (0: all).
	 * @param bool $sure See tables().
	 * @return array<int,array> batch id => batch info.
	 */
	public static function batches( $since = 0, $limit = 0, $id = 0, $sure = false ) {
		global $wpdb;
		$repair = AITP_Schema::table( 'repair' );
		$b      = AITP_Batches::all( $since, $limit, $id, $sure );
		$w      = array( '1=1' );
		if ( $id ) {
			$w[] = $wpdb->prepare( 'batch = %d', (int) $id );
		}
		if ( $since ) {
			$w[] = $wpdb->prepare( 'created_at >= %s', gmdate( 'Y-m-d H:i:s', (int) $since ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( 'SELECT batch, COUNT(*) AS n, MIN(created_at) AS t, SUM(restored = \'yes\') AS yes, SUM(restored = \'\') AS todo, GROUP_CONCAT(DISTINCT lang ORDER BY lang) AS langs FROM ' . $repair . ' WHERE ' . implode( ' AND ', $w ) . ' GROUP BY batch ORDER BY batch DESC' . ( $limit ? ' LIMIT ' . (int) $limit : '' ), ARRAY_A );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		$ids = array_map( 'intval', wp_list_pluck( $rows, 'batch' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$skips = $ids ? (array) $wpdb->get_results( 'SELECT batch, restored, COUNT(*) AS n FROM ' . $repair . ' WHERE batch IN (' . implode( ',', $ids ) . ') AND restored LIKE \'skip:%\' GROUP BY batch, restored', ARRAY_A ) : array();
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		$skip_of = array();
		foreach ( $skips as $s ) {
			$skip_of[ (int) $s['batch'] ][ substr( (string) $s['restored'], 5 ) ] = (int) $s['n'];
		}
		foreach ( $rows as $r ) {
			$bid = (int) $r['batch'];
			if ( isset( $b[ $bid ] ) && ( ! isset( $b[ $bid ]['state'] ) || $b[ $bid ]['state'] === 'done' ) ) {
				$info = $b[ $bid ];
			} else {
				$info               = isset( $b[ $bid ] ) ? $b[ $bid ] : array(
					'time'      => (int) strtotime( $r['t'] . ' UTC' ),
					'user'      => 0,
					'skipped'   => array(),
					'pages'     => 0,
					'no_record' => true, // Backup rows without any record (lost before 0.7.0): not a cut-off repair.
				);
				$info['incomplete'] = true;
				$info['reset']      = (int) $r['n'];
				$info['langs']      = (string) $r['langs'];
				if ( (int) $r['todo'] === 0 && empty( $info['rolled_back'] ) ) {
					$info['rolled_back'] = (int) strtotime( $r['t'] . ' UTC' ); // Every row handled by a rollback whose record is missing.
				}
			}
			// Rollback counts always come from the backup rows: every round marks the rows it handled
			// there, so rounds cut off, repeated or without a record are never counted twice or lost.
			$info['todo'] = (int) $r['todo'];
			if ( ! empty( $info['rolled_back'] ) || ! empty( $info['partial_rollback'] ) || (int) $r['yes'] || isset( $skip_of[ $bid ] ) ) {
				$info['restored']        = (int) $r['yes'];
				$info['restore_skipped'] = isset( $skip_of[ $bid ] ) ? $skip_of[ $bid ] : array();
			}
			$b[ $bid ] = $info;
		}
		krsort( $b );
		return $limit ? array_slice( $b, 0, (int) $limit, true ) : $b;
	}

	/**
	 * Batches older than one (those the admin page does not list).
	 *
	 * @param int $before Batch id.
	 * @return array{count:int,open:int} open: with backup rows not rolled back yet.
	 */
	public static function batches_before( $before ) {
		global $wpdb;
		$bt = AITP_Schema::table( 'batches' );
		$rp = AITP_Schema::table( 'repair' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT id FROM $bt WHERE id < %d UNION SELECT DISTINCT batch FROM $rp WHERE batch < %d) x", (int) $before, (int) $before ) );
		$open = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT batch) FROM $rp WHERE batch < %d AND restored = ''", (int) $before ) );
		// phpcs:enable
		return array( 'count' => $n, 'open' => $open );
	}

	/**
	 * @param int   $id   Batch id.
	 * @param array $info Batch info.
	 */
	private static function save_batch( $id, array $info ) {
		AITP_Batches::save( $id, $info );
	}

	/**
	 * Why a repair may not reset rows now ('' = it may). Reset rows are translated again by
	 * whatever engine TranslatePress uses, and only when automatic translation is on and the
	 * provider answers; otherwise they would just show the original text.
	 *
	 * @param int $rows Rows to reset: they must fit under the monthly spending limit.
	 * @return string engine_not_selected | automatic_off | not_configured | provider_paused | month_cap | ''
	 */
	public static function repair_blocker( $rows = 1 ) {
		if ( ! AITP_Plugin::engine_selected() ) {
			return 'engine_not_selected';
		}
		if ( ! AITP_Plugin::automatic_translation_on() ) {
			return 'automatic_off';
		}
		if ( ! AITP_Settings::provider() ) {
			return 'not_configured';
		}
		$b = AITP_Plugin::breaker()->state();
		if ( $b['status'] !== 'closed' && time() < (int) $b['until'] ) {
			return 'provider_paused';
		}
		if ( AITP_Spend::rows( max( 1, (int) $rows ) ) < max( 1, (int) $rows ) ) {
			return 'month_cap';
		}
		return '';
	}

	/**
	 * WP-Cron, after the monthly spending limit was reached: rows reset by a repair that no
	 * request was made for yet are put back as they were; they are listed again and can be
	 * repaired next month. Rows translated meanwhile, or refused by the provider, stay.
	 *
	 * @param int $seconds Time budget; the rest is done by the next event.
	 */
	public static function month_cut( $seconds = 40 ) {
		if ( ! AITP_Spend::reached() ) {
			return;
		}
		$why = self::out_of_reach();
		if ( $why !== '' ) {
			wp_schedule_single_event( time() + ( $why === 'no_tp' ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS ), AITP_Spend::CUT );
			return;
		}
		$end  = time() + max( 5, (int) $seconds );
		$at   = AITP_Spend::cut_state() + array( 'tries' => 0, 'again' => 0 ); // Newest batch first, from where the last event stopped.
		$wide = false;
		$sum  = array( 'batches' => 0, 'restored' => 0 );
		$more = ! AITP_Autofix::month_cut();
		$auto = AITP_Autofix::state()['batch'];
		try {
			$list = $more ? array() : AITP_Batches::since( time() - 45 * DAY_IN_SECONDS, false, false, true );
		} catch ( AITP_Db_Error $e ) {
			$list = array();
			$more = true;
		}
		foreach ( $list as $id ) {
			if ( ( $at['before'] && $id >= $at['before'] ) || ( $auto && (int) $auto['id'] === $id ) ) {
				continue;
			}
			if ( time() >= $end ) {
				$more = true;
				break;
			}
			$r = array( 'restored' => 0, 'failed' => 0 );
			try {
				if ( self::batch_check( $id, false, false, true, true )['left'] > 0 ) {
					$r = self::rollback( $id, array( 'only_left' => true, 'site_purge_later' => true ) );
					$sum['batches']++;
				}
			} catch ( AITP_Db_Error $e ) {
				$r['failed'] = 1;
			}
			$wide             = $wide || ! empty( $r['wide'] );
			$sum['restored'] += (int) $r['restored'];
			$bad              = self::db_failed( $r );
			if ( ! $bad && ! empty( $r['busy'] ) ) {
				$more = true;
				break;
			}
			if ( $bad && ( $r['restored'] || $at['tries'] < 5 ) ) {
				$at['tries'] = $r['restored'] ? 0 : (int) $at['tries'] + 1; // What the database did not answer or take: a few times more, then the other batches have their turn.
				$more        = true;
				break;
			}
			$at['again']  = $bad ? 1 : $at['again'];
			$at['before'] = $id;
			$at['tries']  = 0;
		}
		$wait = MINUTE_IN_SECONDS;
		if ( ! $more && $at['again'] ) { // The others are through: these have another go in an hour.
			$at   = array( 'before' => 0, 'again' => 0 ) + $at;
			$more = true;
			$wait = HOUR_IN_SECONDS;
		}
		if ( $wide ) {
			AITP_Cache_Purge::site( 'rollback' );
		}
		if ( $sum['restored'] ) {
			( new AITP_WP_Log() )->log( 'notice', 'month_cut', $sum );
		}
		$at['done'] = ! $more;
		update_option( AITP_Spend::CUT, $at, false );
		if ( $more ) {
			wp_schedule_single_event( time() + $wait, AITP_Spend::CUT );
		}
	}


	/**
	 * Whether a rollback left something undone because of the database (not because of another repair).
	 *
	 * @param array $r Result of rollback().
	 * @return bool
	 */
	public static function db_failed( array $r ) {
		return $r['failed'] > 0 || ( ! empty( $r['busy'] ) && $r['busy']['who'] === 'database' );
	}

	/**
	 * Back up and reset findings to "not translated", then queue their pages.
	 *
	 * Only rows on a known page are reset: a page TranslatePress links the string to
	 * (post content) or a mapped page that shows it. Other rows are skipped as "no_page"
	 * (the finding stays open) unless $opts['unlinked'] is set; then every page of that
	 * language is queued again.
	 *
	 * Page text is repaired by original: TranslatePress may keep one original in several rows
	 * and shows one of them (whichever it reads first). The other machine-translated rows of the
	 * same original are backed up and reset with the row, so the page cannot keep showing an
	 * old copy; manual translations and accepted rows of the group are left as they are (the
	 * page then shows them).
	 *
	 * @param int[] $ids  Finding ids (at most MAX_ACTION_ROWS are used).
	 * @param array $opts unlinked: also reset rows on no known page; pages: only these pages;
	 *                    auto: a batch of the auto repair; site_purge_later: do not clear the
	 *                    whole page cache now when rows show on very many pages (the auto repair
	 *                    does it once at the end).
	 * @return array{batch:int,reset:int,group:int,skipped:array<string,int>,pages:int,all_pages:string[],urls:array,no_page:int[],wide:bool,blocked?:string}
	 */
	public static function repair( array $ids, array $opts = array() ) {
		$batch = (int) round( microtime( true ) * 1000 );
		$out   = array( 'batch' => $batch, 'reset' => 0, 'group' => 0, 'skipped' => array(), 'pages' => 0, 'all_pages' => array(), 'urls' => array(), 'no_page' => array(), 'wide' => false );
		$why   = self::repair_blocker( min( count( $ids ), AITP_Audit_Logic::MAX_ACTION_ROWS ) );
		if ( $why !== '' ) {
			$out['skipped'][ $why ] = count( $ids );
			$out['blocked']         = $why;
			return $out;
		}
		$why = self::out_of_reach();
		if ( $why !== '' ) {
			$out['busy'] = array( 'who' => $why, 'since' => time() );
			return $out;
		}
		if ( ! self::write_lock( 'repair' ) ) {
			$out['busy'] = self::write_lock_holder();
			return $out;
		}
		try {
			return self::repair_locked( $ids, $opts, $out );
		} finally {
			self::write_unlock();
		}
	}

	/**
	 * @param int[] $ids  Finding ids.
	 * @param array $opts Options of repair().
	 * @param array $out  Result so far.
	 * @return array
	 */
	private static function repair_locked( array $ids, array $opts, array $out ) {
		global $wpdb;
		$batch    = $out['batch'];
		$unlinked = ! empty( $opts['unlinked'] );
		$auto     = ! empty( $opts['auto'] );
		// Finish even when the browser goes away; the batch record is written before any change.
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$allowed  = isset( $opts['pages'] ) && is_array( $opts['pages'] ) && $opts['pages'] ? AITP_Audit_Logic::page_keys( $opts['pages'] ) : null;
		$only     = $allowed !== null ? array_values( array_unique( array_filter( array_map( 'strval', $opts['pages'] ) ) ) ) : array(); // Kept with the batch.
		$audit    = AITP_Schema::table( 'audit' );
		$repair   = AITP_Schema::table( 'repair' );
		$held     = AITP_Plugin::breaker()->held_locales();
		$started  = false;
		$unsure   = false; // Of a row it is not known whether it was reset.
		$pages_of = array(); // row key => pages to visit for the row.
		$purge_of = array(); // row key => known pages showing the row (at most AITP_Pagemap::ROW_PAGES).
		$all_lang = array(); // Languages with reset rows on no known page.
		$langs    = array();
		$done     = array(); // row key => true: reset in this batch (a group is handled once).
		$failures = new AITP_WP_Failures();
		$skip     = function ( $why, $fid = 0 ) use ( &$out, $wpdb, $audit ) {
			$out['skipped'][ $why ] = ( isset( $out['skipped'][ $why ] ) ? $out['skipped'][ $why ] : 0 ) + 1;
			if ( $fid && in_array( $why, array( 'changed', 'manual', 'missing', 'untranslated' ), true ) ) {
				$wpdb->update( $audit, array( 'state' => 'changed' ), array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		};
		// Back up one row and reset it. False when it was not reset (counted in skipped).
		$reset = function ( array $t, array $r, $fid ) use ( &$started, &$unsure, &$out, &$done, $batch, $auto, $only, $wpdb, $audit, $repair, $failures, $skip ) {
			$kind = $t['kind'];
			$lang = $t['lang'];
			if ( ! $started ) {
				// Recorded before the first row changes: a cut-off repair can still be rolled back
				// (and an auto repair batch cut off here is picked up again: see AITP_Autofix).
				self::save_batch(
					$batch,
					array(
						'time'      => time(),
						'user'      => get_current_user_id(),
						'state'     => 'running',
						'auto'      => $auto ? 1 : 0,
						'lang'      => $lang,
						'reset'     => 0,
						'skipped'   => array(),
						'pages'     => 0,
						'urls'      => array(),
						'all_pages' => array(),
						'only'      => $only,
						'from'      => self::default_language(),
						'journal'   => AITP_Journal::max_id(), // Test journal entries after this one belong to the batch.
					)
				);
				$started = true;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			$backup_id = self::backup( $batch, $kind, $lang, $r, (int) $fid );
			if ( ! $backup_id ) {
				$skip( 'backup_failed' );
				return false;
			}
			$n = self::write_row( $t, $r, null );
			if ( $n !== 1 ) {
				if ( $n === null ) {
					$unsure = true; // Whether it was reset is not known: the backup stays, and so does the batch.
				} else {
					$wpdb->delete( $repair, array( 'id' => $backup_id ) );
				}
				if ( ! is_int( $n ) ) {
					$skip( 'not_saved' ); // The finding stays open.
				} else {
					$skip( 'changed', (int) $fid );
				}
				return false;
			}
			if ( $fid ) {
				$wpdb->update( $audit, array( 'state' => 'fixed', 'batch' => $batch ), array( 'id' => (int) $fid ) );
			}
			// phpcs:enable
			$src = $kind === 'gettext' ? 'en_US' : self::default_language();
			$failures->clear( AITP_Translator::failure_key( (string) $r['original'], $src, $lang ) );
			$decoded = html_entity_decode( (string) $r['original'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $decoded !== (string) $r['original'] ) {
				$failures->clear( AITP_Translator::failure_key( $decoded, $src, $lang ) ); // The engine is given decoded text.
			}
			$done[ $kind . '|' . $lang . '|' . (int) $r['id'] ] = true;
			$out['reset']++;
			return true;
		};
		$by = array();
		foreach ( self::findings( $ids ) as $f ) {
			if ( $f['state'] !== 'open' ) {
				$skip( $f['state'] === 'accepted' ? 'accepted' : 'not_open' );
				continue;
			}
			$by[ $f['kind'] . '|' . $f['lang'] ][] = $f;
		}
		foreach ( $by as $k => $list ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			if ( ! $t ) {
				foreach ( $list as $f ) {
					$skip( 'missing', (int) $f['id'] );
				}
				continue;
			}
			if ( isset( $held[ $t['lang'] ] ) ) {
				// The provider keeps failing for this language: reset rows would stay untranslated.
				$out['skipped']['language_paused'] = ( isset( $out['skipped']['language_paused'] ) ? $out['skipped']['language_paused'] : 0 ) + count( $list );
				continue;
			}
			try {
				$cur   = self::rows( $t, wp_list_pluck( $list, 'row_id' ), true );
				$acc   = self::accepted( $kind, $lang, wp_list_pluck( $list, 'row_id' ), true );
				$wide  = array();
				$pages = self::row_pages( $t, $cur, $wide );
				$group = $kind === 'dictionary' ? self::same_original_rows( $t, $cur, true ) : array();
				$g_ids = array();
				foreach ( $group as $rows ) {
					$g_ids = array_merge( $g_ids, array_keys( $rows ) );
				}
				$g_acc  = self::accepted( $kind, $lang, $g_ids, true );
				$g_find = self::open_findings( $kind, $lang, $g_ids );
				$g_dis  = self::dismissed( $kind, $lang, $g_ids );
			} catch ( AITP_Db_Error $e ) {
				// Which of them a person changed or accepted is not known: none is touched, all stay on the list.
				$out['skipped']['not_saved'] = ( isset( $out['skipped']['not_saved'] ) ? $out['skipped']['not_saved'] : 0 ) + count( $list );
				continue;
			}
			foreach ( $list as $f ) {
				$key = $kind . '|' . $lang . '|' . (int) $f['row_id'];
				if ( isset( $done[ $key ] ) ) {
					// Reset already in this batch, with another row of the same original.
					$wpdb->update( $audit, array( 'state' => 'fixed', 'batch' => $batch ), array( 'id' => (int) $f['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				$r     = isset( $cur[ (int) $f['row_id'] ] ) ? $cur[ (int) $f['row_id'] ] : null;
				$block = AITP_Audit_Logic::reset_block( $f, $r, isset( $acc[ (int) $f['row_id'] ] ) ? $acc[ (int) $f['row_id'] ] : array() );
				if ( $block === 'accepted' ) {
					$skip( 'accepted' );
					$wpdb->update( $audit, array( 'state' => 'accepted' ), array( 'id' => (int) $f['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				if ( $block !== '' ) {
					$skip( $block, (int) $f['id'] );
					continue;
				}
				if ( self::tp_kept( $r ) ) {
					// Would come back unchanged: TranslatePress never translates such text. A check made
					// before 0.7.0 recorded it as "untranslated": the finding goes (a new check would not
					// record it), so the auto repair and "reset all" never pick it again.
					$skip( 'tp_keeps' );
					$wpdb->delete( $audit, array( 'id' => (int) $f['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				$known = isset( $pages[ (int) $r['id'] ] ) ? $pages[ (int) $r['id'] ] : array();
				$rp    = AITP_Audit_Logic::visit_pages( $known, $allowed );
				if ( ! $rp && $allowed !== null && $known ) {
					$skip( 'outside_pages' ); // Shown only on pages outside the given list: left open.
					continue;
				}
				if ( ! $rp && ( ! $unlinked || $allowed !== null ) ) {
					$skip( 'no_page' ); // The finding stays open: map its page first, or opt in.
					$out['no_page'][] = (int) $f['id'];
					continue;
				}
				if ( ! $reset( $t, $r, (int) $f['id'] ) ) {
					continue;
				}
				$langs[ $lang ] = true;
				if ( $rp ) {
					$pages_of[ $key ] = $rp;
					$purge_of[ $key ] = $known;
				} else {
					$all_lang[ $lang ] = true;
				}
				if ( isset( $wide[ (int) $r['id'] ] ) ) {
					$out['wide'] = true; // Shown on more pages than were looked up: the whole cache needs clearing.
				}
				foreach ( isset( $group[ (string) $r['original'] ] ) ? $group[ (string) $r['original'] ] : array() as $sid => $sr ) {
					if ( (int) $sid === (int) $r['id'] || isset( $done[ $kind . '|' . $lang . '|' . (int) $sid ] ) || (int) $sr['status'] !== 1 ) {
						continue; // Manual (2) and untranslated (0) rows of the group are left alone.
					}
					if ( AITP_Audit_Logic::is_accepted( $sr, isset( $g_acc[ (int) $sid ] ) ? $g_acc[ (int) $sid ] : array() ) ) {
						continue;
					}
					if ( AITP_Audit_Logic::is_accepted( $sr, isset( $g_dis[ (int) $sid ] ) ? $g_dis[ (int) $sid ] : array() ) ) {
						continue; // A person marked this text "not a problem".
					}
					if ( $reset( $t, $sr, isset( $g_find[ (int) $sid ] ) ? $g_find[ (int) $sid ] : 0 ) ) {
						$out['group']++;
					}
				}
			}
		}
		if ( $out['reset'] || $unsure ) {
			$prev_info    = AITP_Batches::get( $batch );
			$prev_info    = is_array( $prev_info ) ? $prev_info : array();
			$visit        = AITP_Audit_Logic::cover_pages( $pages_of );
			$out['urls']  = array_values( array_map( function ( $p ) { return array( 'url' => $p['url'], 'lang' => $p['lang'] ); }, $visit ) );
			$out['pages'] = AITP_Queue::requeue_urls( array_values( $visit ) );
			foreach ( array_keys( $all_lang ) as $lang ) {
				$out['all_pages'][] = $lang;
				$out['pages']      += AITP_Queue::requeue_lang( $lang, null );
			}
			self::save_batch(
				$batch,
				array(
					'time'      => time(),
					'user'      => get_current_user_id(),
					'state'     => 'done',
					'auto'      => $auto ? 1 : 0,
					'lang'      => count( $langs ) === 1 ? (string) key( $langs ) : '',
					'reset'     => $out['reset'],
					'group'     => $out['group'],
					'skipped'   => $out['skipped'],
					'pages'     => $out['pages'],
					'urls'      => $out['urls'],
					'visit'     => array_values( $visit ), // Whole page entries, for "translate just these pages".
					'all_pages' => $out['all_pages'],
					'only'      => $only,
					'wide'      => $out['wide'],
					'journal'   => isset( $prev_info['journal'] ) ? $prev_info['journal'] : 0,
				) + array_intersect_key( $prev_info, array( 'from' => 1 ) )
			);
			// Cached copies of the pages showing the rows: cleared in the background, in small steps.
			$out['purge'] = AITP_Cache_Purge::urls( self::all_urls( $purge_of ) );
			if ( $out['wide'] && empty( $opts['site_purge_later'] ) ) {
				$out['purge_site'] = AITP_Cache_Purge::site( 'repair' );
			}
		} elseif ( $started ) {
			AITP_Batches::delete( $batch ); // Nothing was reset after all: no empty "running" batch is left behind.
		}
		( new AITP_WP_Log() )->log( 'notice', 'repair', $out );
		return $out;
	}

	/** @return AITP_Validator One validator with the site's rules for this request. */
	public static function rules_validator() {
		static $v = null;
		if ( $v === null ) {
			$v = new AITP_Validator( AITP_Settings::rules() );
		}
		return $v;
	}

	/** Rows of one batch of quick_fix(): a rollback reads a whole batch into memory. */
	const QUICK_BATCH = 2000;

	/**
	 * Open findings a rule can repair without the AI (page text only).
	 *
	 * @param bool   $only  Only those where nothing else is wrong for sure (the AI is not needed after).
	 * @param string $lang  Only this language.
	 * @param string $where Only those: SQL, as in quick_fix().
	 * @return int
	 */
	public static function quick_count( $only = false, $lang = '', $where = '' ) {
		global $wpdb;
		$sql = $only ? AITP_Audit_Logic::quick_only_sql() : AITP_Audit_Logic::quick_sql();
		if ( (string) $lang !== '' ) {
			$sql .= $wpdb->prepare( ' AND lang = %s', (string) $lang );
		}
		if ( (string) $where !== '' ) {
			$sql .= ' AND ' . $where;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'audit' ) . " WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary' AND $sql" );
	}

	/**
	 * Repair by rule, without the AI and at no cost: put back the number a translation lost at
	 * its start, take away a full stop added after its own (AITP_Audit_Logic::quick_fix()).
	 *
	 * The same safety rules as repair(): a backup row first, machine translations only, rows a
	 * person changed or accepted are left alone, and the batch can be rolled back. The new text
	 * is written at once (no page visit is needed), then checked again: what else is wrong with
	 * it stays an open finding.
	 *
	 * @param int   $limit Rows at most in this call.
	 * @param array $opts  auto: part of the auto repair; batch: go on with this batch (id) while
	 *                     it has room; langs: only these languages; where: only findings with this
	 *                     condition (SQL, with the name of the table before the columns);
	 *                     site_purge_later: the caller clears the page cache once at the end; begin:
	 *                     called with the id of a new batch before its first row is changed.
	 * @return array{batch:int,fixed:int,rows:int,more:bool,skipped:array<string,int>,busy?:array,rolled_back?:bool}
	 *         rows: rows now in the batch; more: findings of this kind are left; busy: nothing was
	 *         changed, because something else changes translations or the database does not answer.
	 */
	public static function quick_fix( $limit = 300, array $opts = array() ) {
		global $wpdb;
		$audit  = AITP_Schema::table( 'audit' );
		$repair = AITP_Schema::table( 'repair' );
		$batch  = isset( $opts['batch'] ) ? (int) $opts['batch'] : 0;
		$out    = array( 'batch' => $batch, 'fixed' => 0, 'clean' => 0, 'rows' => 0, 'more' => false, 'skipped' => array() );
		$langs = isset( $opts['langs'] ) ? array_values( array_filter( array_map( 'strval', (array) $opts['langs'] ) ) ) : array();
		$where = "state = 'open' AND kind = 'dictionary' AND " . AITP_Audit_Logic::quick_sql() . ( empty( $opts['where'] ) ? '' : ' AND ' . $opts['where'] );
		if ( $langs ) {
			$where .= ' AND lang IN (' . implode( ',', array_map( function ( $l ) use ( $wpdb ) { return $wpdb->prepare( '%s', $l ); }, $langs ) ) . ')';
		}
		$why = self::out_of_reach();
		if ( $why !== '' || ! self::write_lock( 'repair' ) ) {
			$out['busy'] = $why !== '' ? array( 'who' => $why, 'since' => time() ) : self::write_lock_holder();
			$out['more'] = true;
			return $out;
		}
		$mute    = false; // The database did not answer, or did not take something.
		$started = false; // A record of the batch is there.
		try {
			ignore_user_abort( true );
			// Looked at under the lock: a rollback of this batch may just have ended, and rows added
			// to a batch that counts as rolled back could not be undone with the rest.
			$have = 0;
			$info = null;
			if ( $batch ) {
				$info = AITP_Batches::get( $batch, true );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$have = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $repair WHERE batch = %d", $batch ) );
				AITP_Db_Error::check();
			}
			$gone = ! empty( $info['rolled_back'] );
			if ( $gone && ! empty( $opts['auto'] ) ) {
				// Somebody put the batch of this run back: the auto repair stops, it does not make
				// the same repairs again.
				$out['rolled_back'] = true;
				$out['more']        = true;
				return $out;
			}
			if ( ! $batch || $have >= self::QUICK_BATCH || $gone ) {
				$batch = (int) round( microtime( true ) * 1000 );
				$have  = 0;
			}
			$out['batch'] = $batch;
			$out['rows']  = $have;
			$v       = new AITP_Validator( AITP_Settings::rules() );
			$limit   = max( 1, min( (int) $limit, self::QUICK_BATCH - $have ) );
			$started = (bool) $have;
			$skip    = function ( $why ) use ( &$out ) {
				$out['skipped'][ $why ] = ( isset( $out['skipped'][ $why ] ) ? $out['skipped'][ $why ] : 0 ) + 1;
			};
			// Rows the database does not take while it takes others: they must not hold those up for
			// ever, so they leave the list until the next check.
			$aside = function ( array $fids ) use ( $skip, $wpdb, $audit ) {
				foreach ( $fids as $fid ) {
					$wpdb->update( $audit, array( 'state' => 'changed' ), array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$skip( 'not_saved' );
				}
			};
			$lost  = array(); // Findings of the last rows it did not take, and seconds spent on them.
			$secs  = 0.0;
			$held  = false;   // Of one it is not known: its backup stays.
			// Every finding read here leaves the list (repaired, or recorded as what it is now),
			// so the next call starts with new ones.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $audit WHERE $where ORDER BY id LIMIT %d", $limit ), ARRAY_A );
			AITP_Db_Error::check();
			$by   = array();
			foreach ( $list as $f ) {
				$by[ (string) $f['lang'] ][] = $f;
			}
			foreach ( $by as $lang => $items ) {
				$t = self::table_for( 'dictionary', $lang );
				if ( ! $t ) {
					foreach ( $items as $f ) {
						$wpdb->update( $audit, array( 'state' => 'changed' ), array( 'id' => (int) $f['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$skip( 'missing' );
					}
					continue;
				}
				$si  = self::source_info( 'dictionary' );
				$ti  = AITP_Languages::info( $t['lang'] );
				try {
					$cur = self::rows( $t, wp_list_pluck( $items, 'row_id' ), true );
					$acc = self::accepted( 'dictionary', $lang, wp_list_pluck( $items, 'row_id' ), true );
				} catch ( AITP_Db_Error $e ) {
					$mute = true; // They stay on the list.
					continue;
				}
				foreach ( $items as $f ) {
					$fid   = (int) $f['id'];
					$r     = isset( $cur[ (int) $f['row_id'] ] ) ? $cur[ (int) $f['row_id'] ] : null;
					$block = AITP_Audit_Logic::reset_block( $f, $r, isset( $acc[ (int) $f['row_id'] ] ) ? $acc[ (int) $f['row_id'] ] : array() );
					if ( $block !== '' ) {
						$wpdb->update( $audit, array( 'state' => $block === 'accepted' ? 'accepted' : 'changed' ), array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$skip( $block );
						continue;
					}
					if ( self::tp_kept( $r ) ) {
						$wpdb->delete( $audit, array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$skip( 'tp_keeps' );
						continue;
					}
					$q = AITP_Audit_Logic::quick_fix( $v, (string) $r['original'], $r['translated'], $si, $ti );
					if ( ! $q ) {
						// The rules see it another way now (an update, other settings): recorded as it is.
						self::set_finding( $fid, AITP_Audit_Logic::again( explode( ',', (string) $f['codes'] ), AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], $si, $ti ) ) );
						$skip( 'no_rule' );
						continue;
					}
					if ( ! $started ) {
						// Recorded before the first row changes: a cut-off run can still be rolled back.
						$info = array( 'time' => time(), 'user' => get_current_user_id(), 'state' => 'running', 'auto' => empty( $opts['auto'] ) ? 0 : 1, 'auto_result' => 'ok', 'quick' => 1, 'lang' => '', 'reset' => 0, 'skipped' => array(), 'pages' => 0, 'urls' => array(), 'all_pages' => array(), 'only' => array(), 'from' => self::default_language(), 'journal' => AITP_Journal::max_id() );
						self::save_batch( $batch, $info );
						$started = true;
						if ( isset( $opts['begin'] ) ) {
							call_user_func( $opts['begin'], $batch );
						}
					}
					// phpcs:disable WordPress.DB.DirectDatabaseQuery
					$backup_id = self::backup( $batch, 'dictionary', $lang, $r, $fid );
					if ( ! $backup_id ) { // Nothing is changed without its backup.
						if ( self::backup_error( $batch, 1000 ) === '' ) {
							$aside( array( $fid ) ); // Only this one: characters the table cannot hold, or far too long.
							continue;
						}
						$skip( 'backup_failed' );
						$out['more'] = true;
						break 2; // Tried again next time.
					}
					$from = microtime( true );
					$n    = self::write_row( $t, $r, $q['translated'] );
					if ( $n !== 1 ) {
						if ( $n === null ) {
							$held = true;
						} else {
							$wpdb->delete( $repair, array( 'id' => $backup_id ) );
						}
						if ( ! is_int( $n ) ) {
							$lost[] = $fid;
							$secs  += microtime( true ) - $from;
							if ( count( $lost ) >= 3 || $secs > 20 ) {
								$mute = true; // Nothing goes into this table now.
								break 2;
							}
							continue;
						}
						$wpdb->update( $audit, array( 'state' => 'changed' ), array( 'id' => $fid ) );
						$skip( 'changed' );
						continue;
					}
					// phpcs:enable
					$aside( $lost );
					$lost = array();
					$secs = 0.0;
					// What others found (the AI, a shared translation) is not undone by a number or a full stop.
					$after = AITP_Audit_Logic::again( explode( ',', (string) $f['codes'] ), AITP_Audit_Logic::check_row( $v, (string) $r['original'], $q['translated'], $si, $ti ) );
					if ( $after ) {
						self::set_finding( $fid, $after, sha1( $q['translated'] ) ); // Something else is wrong with it: still open.
					} else {
						$wpdb->update( $audit, array( 'state' => 'fixed', 'batch' => $batch ), array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$out['clean']++;
					}
					$out['fixed']++;
					$out['rows']++;
				}
			}
			if ( $lost && ! $mute && self::backup_error( $batch, 1000 ) === '' ) {
				$aside( $lost );
			} elseif ( $lost ) {
				$mute = true;
			}
			if ( $started ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$lg = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT lang FROM $repair WHERE batch = %d", $batch ) );
				if ( $out['rows'] || $held ) {
					self::save_batch( $batch, array_merge( (array) $info, array( 'state' => 'done', 'reset' => $out['rows'], 'lang' => count( $lg ) === 1 ? (string) $lg[0] : '', 'wide' => true ) ) );
				} else {
					AITP_Batches::delete( $batch ); // Nothing was changed after all.
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$more        = (bool) $wpdb->get_var( "SELECT 1 FROM $audit WHERE $where LIMIT 1" );
			$out['more'] = $out['more'] || $more || $mute || (string) $wpdb->last_error !== '';
			if ( $out['fixed'] && empty( $opts['site_purge_later'] ) ) {
				// The rows may show on any page (and on many): the whole page cache, once.
				$out['purge_site'] = AITP_Cache_Purge::site( 'repair' );
			}
		} catch ( AITP_Db_Error $e ) {
			$mute        = true; // Only thrown before the first row is changed.
			$out['more'] = true;
			if ( $started && ! $out['rows'] && ! $held ) {
				AITP_Batches::delete( $batch );
			}
		} finally {
			self::write_unlock();
		}
		if ( $mute && ! $out['fixed'] && ! $out['skipped'] ) {
			$out['busy'] = array( 'who' => 'database', 'since' => time() ); // Not "nothing left": to be tried again.
		}
		if ( $out['fixed'] || $out['skipped'] ) {
			( new AITP_WP_Log() )->log( 'notice', 'quick_fix', $out );
		}
		return $out;
	}

	/**
	 * Write one translation, if the row still is as it was read (and backed up).
	 *
	 * @param array       $t     Table entry.
	 * @param array       $r     Row as it was read.
	 * @param string|null $new   New text, stored as a machine translation; null: none, to be translated again.
	 * @param string      $error Set to what the database said when it did not take it.
	 * @return int|false|null 1 = written; 0 = somebody else changed the row meanwhile; false = the database did not
	 *         take it; null = nor does it tell whether it did: the backup must stay.
	 */
	public static function write_row( array $t, array $r, $new, &$error = '' ) {
		global $wpdb;
		$set = $new === null ? 'translated = ' . ( $t['kind'] === 'gettext' ? "''" : 'NULL' ) . ', status = 0' : $wpdb->prepare( 'translated = %s, status = 1', $new );
		$was = $r['translated'] === null ? 'translated IS NULL' : $wpdb->prepare( 'BINARY translated = BINARY %s', (string) $r['translated'] );
		$n   = self::write( "UPDATE `{$t['table']}` SET $set WHERE " . $wpdb->prepare( 'id = %d AND status = %d', (int) $r['id'], (int) $r['status'] ) . " AND $was" );
		if ( $n !== 1 ) {
			$error = $n === false ? (string) $wpdb->last_error : $error;
			// A connection that broke after the change says "nothing was changed" as well.
			try {
				$now = self::rows( $t, array( (int) $r['id'] ), true );
			} catch ( AITP_Db_Error $e ) {
				$error = $e->getMessage();
				return null;
			}
			$now = reset( $now );
			$n   = $now && (string) $now['translated'] === (string) $new && (int) $now['status'] === ( $new === null ? 0 : 1 ) ? 1 : $n;
		}
		return $n;
	}

	/**
	 * @param string $sql UPDATE of one row.
	 * @return int|false Rows changed; false = the database did not take it.
	 */
	private static function write( $sql ) {
		global $wpdb;
		$from = microtime( true );
		$n    = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( $n === false && microtime( true ) - $from < 5 ) {
			$n = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Once more: two writers may only have been in each other's way. (Not after a long wait: that would double it.)
		}
		return $n;
	}

	/**
	 * Save a row as it is, before it is changed.
	 *
	 * @param int    $batch   Batch.
	 * @param string $kind    dictionary | gettext.
	 * @param string $lang    Language.
	 * @param array  $r       Row as it was read.
	 * @param int    $finding Finding it is changed for (0 = none).
	 * @return int Id of the backup; 0 = the database did not take it.
	 */
	public static function backup( $batch, $kind, $lang, array $r, $finding ) {
		global $wpdb;
		$row  = array(
			'batch'      => (int) $batch,
			'kind'       => $kind,
			'lang'       => $lang,
			'row_id'     => (int) $r['id'],
			'finding_id' => (int) $finding,
			'original'   => (string) $r['original'],
			'translated' => $r['translated'], // NULL stays NULL.
			'status'     => (int) $r['status'],
			'exact'      => 1,
			'created_at' => current_time( 'mysql', true ),
		) + ( $r['original_id'] !== null && $r['original_id'] !== '' ? array( 'original_id' => (int) $r['original_id'] ) : array() );
		$from = microtime( true );
		if ( ! $wpdb->insert( AITP_Schema::table( 'repair' ), $row ) && microtime( true ) - $from < 5 ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert( AITP_Schema::table( 'repair' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Once more, as in write().
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Try to save a backup of this size with plain letters in it: is it only the text itself the
	 * database does not take, or anything?
	 *
	 * @param int $batch Batch.
	 * @param int $size  Bytes.
	 * @return string What the database says ('' = it takes it).
	 */
	public static function backup_error( $batch, $size ) {
		global $wpdb;
		$repair = AITP_Schema::table( 'repair' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( ! $wpdb->insert( $repair, array( 'batch' => (int) $batch, 'kind' => 'dictionary', 'lang' => '', 'row_id' => 0, 'finding_id' => 0, 'original' => str_repeat( 'x', max( 1, (int) $size ) ), 'translated' => null, 'status' => 0, 'exact' => 1, 'created_at' => current_time( 'mysql', true ) ) ) ) {
			return (string) $wpdb->last_error !== '' ? (string) $wpdb->last_error : '?';
		}
		$wpdb->delete( $repair, array( 'id' => (int) $wpdb->insert_id ) );
		// phpcs:enable
		return '';
	}

	/**
	 * Record what a finding's row is now: nothing found (the finding goes), or other codes.
	 *
	 * @param int         $id   Finding id.
	 * @param array|null  $f    check_row() result for the row as it is now.
	 * @param string|null $hash sha1 of the row's translation, when it changed.
	 */
	public static function set_finding( $id, $f, $hash = null ) {
		global $wpdb;
		$audit = AITP_Schema::table( 'audit' );
		if ( ! $f ) {
			$wpdb->delete( $audit, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$data = array(
			'severity'   => $f['severity'],
			'codes'      => substr( implode( ',', $f['codes'] ), 0, 255 ),
			'tier'       => AITP_Audit_Logic::tier( $f['severity'], $f['codes'] ),
			'details'    => (string) wp_json_encode( $f['details'] ),
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( $hash !== null ) {
			$data['translated_hash'] = (string) $hash;
		}
		$wpdb->update( $audit, $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Every row of a dictionary table with the same original as some rows (byte for byte).
	 *
	 * @param array $t    Dictionary table entry.
	 * @param array $rows id => row.
	 * @param bool  $sure See tables().
	 * @return array<string,array<int,array>> original => id => row (only originals with more than one row)
	 */
	private static function same_original_rows( array $t, array $rows, $sure = false ) {
		$originals = array();
		foreach ( $rows as $r ) {
			$originals[ (string) $r['original'] ] = true;
		}
		$out = array();
		foreach ( array_chunk( array_keys( $originals ), 50 ) as $chunk ) {
			try {
				$found = self::by_text( self::select_rows( $t ) . ' WHERE tt.original', array_map( 'strval', $chunk ) );
			} catch ( AITP_Db_Error $e ) {
				if ( $sure ) {
					throw $e;
				}
				$found = array();
			}
			foreach ( $found as $r ) {
				if ( isset( $originals[ (string) $r['original'] ] ) ) {
					$out[ (string) $r['original'] ][ (int) $r['id'] ] = $r; // Byte for byte (the IN there ignores case).
				}
			}
		}
		return array_filter(
			$out,
			function ( $g ) {
				return count( $g ) > 1;
			}
		);
	}

	/**
	 * Text people marked "not a problem" (dismissed findings), in the form of accepted entries.
	 *
	 * @param string $kind Table kind.
	 * @param string $lang Language.
	 * @param int[]  $ids  Row ids.
	 * @return array<int,array<int,array{0:string,1:string}>> row id => [[original_hash, translated_hash]...]
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	public static function dismissed( $kind, $lang, array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT row_id, original_hash, translated_hash FROM ' . AITP_Schema::table( 'audit' ) . " WHERE kind = %s AND lang = %s AND state = 'dismissed' AND row_id IN (" . implode( ',', $chunk ) . ')', $kind, $lang ), ARRAY_A );
			AITP_Db_Error::check();
			foreach ( $rows as $f ) {
				$out[ (int) $f['row_id'] ][] = array( $f['original_hash'], $f['translated_hash'] );
			}
		}
		return $out;
	}

	/**
	 * @param string $kind Table kind.
	 * @param string $lang Language.
	 * @param int[]  $ids  Row ids.
	 * @return array<int,int> row id => open finding id
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function open_findings( $kind, $lang, array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, row_id FROM ' . AITP_Schema::table( 'audit' ) . " WHERE kind = %s AND lang = %s AND state = 'open' AND row_id IN (" . implode( ',', $chunk ) . ')', $kind, $lang ), ARRAY_A );
			AITP_Db_Error::check();
			foreach ( $rows as $f ) {
				$out[ (int) $f['row_id'] ] = (int) $f['id'];
			}
		}
		return $out;
	}

	/**
	 * @param array $pages_of row key => pages.
	 * @return string[] Every address showing one of the rows.
	 */
	private static function all_urls( array $pages_of ) {
		$urls = array();
		foreach ( $pages_of as $list ) {
			foreach ( $list as $p ) {
				$urls[ $p['url'] ] = true;
			}
		}
		return array_keys( $urls );
	}

	/**
	 * Known pages that show some rows: pages TranslatePress links the string to (post
	 * content, via post_parent_id) and mapped pages (see AITP_Pagemap). Interface text
	 * (gettext) has no known page.
	 *
	 * At most AITP_Pagemap::ROW_PAGES pages are kept per row (one is enough to translate it
	 * again); rows shown on more pages (headers, footers, menus) are listed in $wide.
	 *
	 * @param array $t    Table entry.
	 * @param array $rows id => row (with original_id).
	 * @param array $wide Filled: row id => true for rows shown on more pages than were kept.
	 * @return array<int,array<string,array{url:string,source_url:string,lang:string,object_type:string,object_id:int}>> row id => key => page
	 */
	public static function row_pages( array $t, array $rows, &$wide = null ) {
		$wide = array();
		$out = array();
		if ( $t['kind'] !== 'dictionary' || ! $rows ) {
			return $out;
		}
		$lang = $t['lang'];
		$add  = function ( $row_id, array $p, $from ) use ( &$out ) {
			$k = sha1( $p['source_url'] . '|' . $p['lang'] );
			$p['from'] = isset( $out[ (int) $row_id ][ $k ]['from'] ) && $out[ (int) $row_id ][ $k ]['from'] === 'map' ? 'map' : $from;
			$out[ (int) $row_id ][ $k ] = $p;
		};
		$by_original = array();
		foreach ( $rows as $id => $r ) {
			$by_original[ (int) $r['original_id'] ][] = (int) $id;
		}
		$wide_oid = array();
		foreach ( self::meta_posts( array_keys( $by_original ), $wide_oid ) as $oid => $posts ) {
			if ( isset( $wide_oid[ $oid ] ) ) {
				foreach ( $by_original[ $oid ] as $row_id ) {
					$wide[ $row_id ] = true;
				}
			}
			foreach ( $posts as $post_id ) {
				$p = self::post_page( $lang, $post_id );
				if ( $p ) {
					foreach ( $by_original[ $oid ] as $row_id ) {
						$add( $row_id, $p, 'meta' );
					}
				}
			}
		}
		$wide_map = array();
		foreach ( AITP_Pagemap::pages_of_rows( $lang, array_keys( $rows ), $wide_map ) as $row_id => $list ) {
			foreach ( $list as $p ) {
				$add( $row_id, $p, 'map' );
			}
		}
		$wide += $wide_map;
		return $out;
	}

	/**
	 * One page that shows each of some texts, for links in lists.
	 *
	 * @param string   $lang      Language.
	 * @param string[] $originals Key => original text (at most a screenful).
	 * @return array<int|string,string> Key => address of the translated page; texts on no known page are left out.
	 */
	public static function page_of_texts( $lang, array $originals ) {
		$t = self::table_for( 'dictionary', $lang );
		if ( ! $t || ! $originals ) {
			return array();
		}
		$rows = array();
		$keys = array();
		foreach ( $originals as $k => $text ) {
			foreach ( self::rows_by_original( $t, (string) $text ) as $r ) {
				$rows[ (int) $r['id'] ]   = $r;
				$keys[ (int) $r['id'] ][] = $k;
			}
		}
		$out = array();
		foreach ( self::row_pages( $t, $rows ) as $id => $pages ) {
			$p = reset( $pages );
			foreach ( $p ? $keys[ $id ] : array() as $k ) {
				$out[ $k ] = $p['url'];
			}
		}
		return $out;
	}

	/**
	 * The pages whose own content holds each row: the posts TranslatePress links the text to.
	 * Unlike row_pages() this leaves the page map out (it also knows the pages that merely show
	 * the text: menus, footers), and a text in more posts than are kept counts for none.
	 *
	 * @param string $lang Language.
	 * @param array  $rows Row id => row (original_id).
	 * @return array<int,array<int,array>> row id => pages (url, lang, from = 'meta')
	 */
	private static function content_pages( $lang, array $rows ) {
		$by_original = array();
		foreach ( $rows as $id => $r ) {
			$by_original[ (int) $r['original_id'] ][] = (int) $id;
		}
		$out  = array();
		$wide = array();
		foreach ( self::meta_posts( array_keys( $by_original ), $wide ) as $oid => $posts ) {
			if ( isset( $wide[ $oid ] ) ) {
				continue;
			}
			foreach ( $posts as $post_id ) {
				$p = self::post_page( $lang, $post_id );
				if ( ! $p ) {
					continue;
				}
				$p['from'] = 'meta';
				foreach ( $by_original[ $oid ] as $row_id ) {
					$out[ (int) $row_id ][] = $p;
				}
			}
		}
		return $out;
	}

	/**
	 * Posts TranslatePress links some strings to.
	 *
	 * @param int[] $original_ids TranslatePress original ids.
	 * @param array $wide         Filled: original id => true when linked to more posts than kept.
	 * @return array<int,int[]> original id => post ids
	 */
	private static function meta_posts( array $original_ids, &$wide = null ) {
		$wide = array();
		global $wpdb;
		$meta = self::meta_table();
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $original_ids ) ) ) );
		$out  = array();
		if ( $meta === '' || ! $ids ) {
			return $out;
		}
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( "SELECT DISTINCT original_id, meta_value FROM `$meta` WHERE meta_key = 'post_parent_id' AND original_id IN (" . implode( ',', $chunk ) . ')', ARRAY_A );
			foreach ( $rows as $r ) {
				if ( (int) $r['meta_value'] <= 0 ) {
					continue;
				}
				if ( isset( $out[ (int) $r['original_id'] ] ) && count( $out[ (int) $r['original_id'] ] ) >= AITP_Pagemap::ROW_PAGES ) {
					$wide[ (int) $r['original_id'] ] = true;
					continue;
				}
				$out[ (int) $r['original_id'] ][] = (int) $r['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * Translated page of a published post (from the queue's page list, else its permalink).
	 *
	 * @param string $lang    Language.
	 * @param int    $post_id Post.
	 * @return array|null
	 */
	public static function post_page( $lang, $post_id ) {
		global $wpdb;
		static $cache = array();
		$k = $lang . '|' . $post_id;
		if ( array_key_exists( $k, $cache ) ) {
			return $cache[ $k ];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$q = $wpdb->get_row( $wpdb->prepare( 'SELECT q.source_url, q.url FROM ' . AITP_Schema::table( 'queue' ) . " q JOIN {$wpdb->posts} p ON p.ID = q.object_id AND p.post_status = 'publish' WHERE q.lang = %s AND q.object_type = 'post' AND q.object_id = %d LIMIT 1", $lang, (int) $post_id ), ARRAY_A );
		$p = null;
		if ( $q ) {
			$p = array( 'url' => (string) $q['url'], 'source_url' => (string) $q['source_url'], 'lang' => $lang, 'object_type' => 'post', 'object_id' => (int) $post_id );
		} elseif ( get_post_status( $post_id ) === 'publish' && ! post_password_required( $post_id ) ) {
			$src  = (string) get_permalink( $post_id );
			$turl = $src !== '' ? AITP_Queue::translated_url( $src, $lang ) : '';
			if ( $turl !== '' && $turl !== $src ) {
				$p = array( 'url' => $turl, 'source_url' => $src, 'lang' => $lang, 'object_type' => 'post', 'object_id' => (int) $post_id );
			}
		}
		$cache[ $k ] = $p;
		return $p;
	}

	/**
	 * Restore a repair batch from its backup.
	 *
	 * With $opts['only_bad'] only the rows that did not come out well are restored: still
	 * untranslated (refused by the engine or not reached) and new translations that fail the
	 * checks. The other backup rows stay as they are, so the whole batch can still be rolled
	 * back later. With $opts['only_left'] only rows nothing was asked for yet are restored (the
	 * monthly spending limit came in between).
	 *
	 * A backup is only crossed off when it is known what became of its row. Whatever the database
	 * does not answer or does not take, and rows whose table is not there now, stay for another round.
	 *
	 * @param int   $batch Batch id.
	 * @param array $opts  only_bad (bool), only_left (bool), site_purge_later (bool: report 'wide'
	 *                     instead of clearing the whole cache now).
	 * @return array{restored:int,skipped:array<string,int>,failed:int,total?:int,newer?:int[],busy?:array} restored, skipped
	 *         and failed (the database did not take them; to be done again): this round; total: rows of the
	 *         batch restored by all rounds; busy: nothing was done, and why.
	 */
	public static function rollback( $batch, array $opts = array() ) {
		$none = array( 'restored' => 0, 'skipped' => array(), 'failed' => 0 );
		$why  = self::out_of_reach();
		if ( $why === '' && empty( $opts['only_left'] ) && ! AITP_Agent::hold() ) {
			$why = 'agent';
		}
		if ( $why !== '' ) {
			return $none + array( 'busy' => array( 'who' => $why, 'since' => time() ) );
		}
		if ( ! self::write_lock( 'rollback' ) ) {
			return $none + array( 'busy' => self::write_lock_holder() );
		}
		try {
			$out = self::rollback_locked( (int) $batch, $opts );
		} catch ( AITP_Db_Error $e ) {
			( new AITP_WP_Log() )->log( 'error', 'rollback_failed', array( 'batch' => (int) $batch, 'error' => $e->getMessage() ) );
			return $none + array( 'busy' => array( 'who' => 'database', 'since' => time() ) ); // Before anything was changed.
		} finally {
			self::write_unlock();
		}
		$new = $out['new'];
		unset( $out['new'] );
		AITP_Agent::rolled_back( (int) $batch, $out['restored'], $new );
		return $out;
	}

	/**
	 * Roll back every repair batch made since a time, newest first (a person or the auto
	 * repair), until the time budget is used; the rest is returned to do next.
	 *
	 * @param int  $since     Unix time.
	 * @param bool $auto_only Only batches of the auto repair.
	 * @param int  $seconds   Time budget.
	 * @return array{batches:int[],left:int[],restored:int,skipped:array<string,int>,failed:int,busy?:array,purge_site?:array} failed: see rollback().
	 */
	public static function rollback_since( $since, $auto_only = true, $seconds = 50 ) {
		$out  = array( 'batches' => array(), 'left' => array(), 'restored' => 0, 'skipped' => array(), 'failed' => 0 );
		$end  = time() + max( 5, (int) $seconds );
		$wide = false;
		$idle = 0; // Batches that waited for another one and could put nothing back, in a row.
		try {
			$todo = AITP_Batches::since( (int) $since, (bool) $auto_only, true, true );
		} catch ( AITP_Db_Error $e ) {
			return $out + array( 'busy' => array( 'who' => 'database', 'since' => time() ) );
		}
		while ( $todo ) {
			$id = array_shift( $todo );
			if ( time() >= $end ) {
				$out['left'][] = $id;
				continue;
			}
			$r = self::rollback( $id, array( 'site_purge_later' => true ) );
			if ( ! empty( $r['busy'] ) ) {
				$out['busy']   = $r['busy'];
				$out['left'][] = $id;
				continue;
			}
			$idle = $r['restored'] ? 0 : $idle + 1;
			if ( $idle <= count( $todo ) && self::comes_again( $r, $todo ) ) {
				$todo[] = $id;
			} else {
				$out[ $r['failed'] || self::comes_again( $r, $out['left'] ) ? 'left' : 'batches' ][] = $id;
			}
			$out['restored'] += (int) $r['restored'];
			$out['failed']   += (int) $r['failed'];
			foreach ( $r['skipped'] as $k => $n ) {
				$out['skipped'][ $k ] = ( isset( $out['skipped'][ $k ] ) ? $out['skipped'][ $k ] : 0 ) + (int) $n;
			}
			$wide = $wide || ! empty( $r['wide'] );
		}
		if ( $wide ) {
			$out['purge_site'] = AITP_Cache_Purge::site( 'rollback' ); // Once for all of them.
		}
		( new AITP_WP_Log() )->log( 'notice', 'rollback_since', array( 'since' => (int) $since, 'auto_only' => (bool) $auto_only ) + $out );
		return $out;
	}

	/**
	 * Two batches can be open at the same time (repairs by rule, and what the owner's own AI
	 * translates), and each may hold the last change of some rows. When several batches are rolled
	 * back, one whose rows wait for another that is still to come is done once more after it.
	 *
	 * @param array $r    Result of rollback(). Rows that wait are not counted as kept.
	 * @param int[] $rest Batches still to come.
	 * @return bool
	 */
	public static function comes_again( array &$r, array $rest ) {
		if ( empty( $r['newer'] ) || ! array_intersect( $r['newer'], $rest ) ) {
			return false;
		}
		unset( $r['skipped']['newer_batch'] );
		return true;
	}

	/**
	 * @param int   $batch Batch id.
	 * @param array $opts  See rollback().
	 * @return array Also new: restored rows that had no translation before.
	 * @throws AITP_Db_Error When the database does not answer, before anything was changed.
	 */
	private static function rollback_locked( $batch, array $opts = array() ) {
		global $wpdb;
		$repair = AITP_Schema::table( 'repair' );
		$out    = array( 'restored' => 0, 'new' => 0, 'skipped' => array(), 'failed' => 0, 'newer' => array() );
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		// Rows already handled by an earlier (perhaps cut-off) rollback are skipped: running it again finishes it.
		// The last change first, should a batch have changed a row twice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $repair WHERE batch = %d AND restored = '' ORDER BY id DESC", (int) $batch ), ARRAY_A );
		AITP_Db_Error::check();
		$left = ! empty( $opts['only_left'] );
		$only = $left || ! empty( $opts['only_bad'] );
		if ( $only ) {
			// Which rows did not come out well (checked now, nothing recorded).
			$rows = AITP_Audit_Logic::only_bad( $rows, self::batch_check( $batch, ! $left, true, false, true )['rows'], $left ? array( 'left' ) : AITP_Audit_Logic::BAD_ROWS );
			$out['only_bad'] = true;
		}
		$by = array();
		foreach ( $rows as $b ) {
			$by[ $b['kind'] . '|' . $b['lang'] ][] = $b;
		}
		$mine     = (array) AITP_Batches::get( (int) $batch, true );
		$after    = isset( $mine['journal'] ) ? (int) $mine['journal'] : -1; // -1: batch from before 0.6.5.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$since    = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created_at) FROM $repair WHERE batch = %d", (int) $batch ) );
		AITP_Db_Error::check();
		$restored = array(); // kind|lang => row id => row as it was before.
		$tables   = array(); // kind|lang => table.
		$skip     = function ( $why ) use ( &$out ) {
			$out['skipped'][ $why ] = ( isset( $out['skipped'][ $why ] ) ? $out['skipped'][ $why ] : 0 ) + 1;
		};
		foreach ( $by as $k => $list ) {
			list( $kind, $lang ) = explode( '|', $k );
			$ids                 = wp_list_pluck( $list, 'row_id' );
			try {
				$t     = self::table_of_backups( $kind, $lang );
				$cur   = $t ? self::rows( $t, $ids, true ) : array();
				$newer = self::newer_batches( $kind, $lang, (int) $batch, $list );
				$acc   = self::accepted( $kind, $lang, $ids, true );
			} catch ( AITP_Db_Error $e ) {
				$out['failed'] += count( $list );
				continue;
			}
			$tables[ $k ] = $t;
			$here         = array(); // Backup id => its row is there, with the same text.
			foreach ( $list as $b ) {
				$r = isset( $cur[ (int) $b['row_id'] ] ) ? $cur[ (int) $b['row_id'] ] : null;
				if ( $r && AITP_Audit_Logic::same_original( $b, $r ) ) {
					$here[ (int) $b['id'] ] = true;
				}
			}
			// Is this the table they were changed in? The site may have another main language now. (Not known of
			// batches made before 0.8.0: then not even half of the texts are there.) Or it is empty, to be filled
			// again. If not, they stay, should that one come back.
			$other = ! $t || ! $here || ( isset( $mine['from'] ) ? $kind === 'dictionary' && $mine['from'] !== self::default_language() : 2 * count( $here ) < count( $list ) );
			$lost  = array(); // Rows the database did not take: an older backup of the same row must not go first.
			$fails = 0;       // How many since it took one.
			$secs  = 0.0;     // Spent on all of them, but for the slow ones (a row somebody else has locked): how many.
			$slow  = 0;
			$sound = false;   // It took some.
			$mixed = false;
			$fail  = function ( $id, $from ) use ( &$out, &$lost, &$secs, &$slow ) {
				$took = microtime( true ) - $from;
				$out['failed']++;
				$lost[ $id ] = true;
				$slow       += $took > 5 ? 1 : 0;
				$secs       += $took > 5 ? 0 : $took;
			};
			$list  = array_values( $list );
			$total = count( $list );
			for ( $i = 0; $i < $total; $i++ ) {
				if ( ! $sound && ! $mixed && ( $fails >= 3 || $slow ) ) {
					// Is it only these few, or the whole table? Some from all over the list tell.
					$list  = array_merge( array_slice( $list, 0, $i ), AITP_Audit_Logic::spread( array_slice( $list, $i ), 8 ) );
					$mixed = true;
				}
				$b  = $list[ $i ];
				$id = (int) $b['row_id'];
				if ( $fails >= ( $sound ? 500 : 11 ) || $slow > 1 || $secs > 30 || isset( $lost[ $id ] ) ) {
					$out['failed']++;
					continue;
				}
				if ( $other && ! isset( $here[ (int) $b['id'] ] ) ) {
					$skip( 'not_here' );
					continue;
				}
				if ( isset( $here[ (int) $b['id'] ], $newer[ (int) $b['id'] ] ) ) {
					// A later repair, not rolled back yet, also changed this row: its backup holds the text in
					// between. Left for a later round (not marked), after that batch is rolled back.
					$skip( 'newer_batch' );
					$out['newer'][ $newer[ (int) $b['id'] ] ] = true;
					continue;
				}
				$r     = isset( $cur[ $id ] ) ? $cur[ $id ] : null;
				$block = AITP_Audit_Logic::restore_block( $b, $r );
				if ( $block === '' && AITP_Audit_Logic::is_accepted( $r, isset( $acc[ $id ] ) ? $acc[ $id ] : array() ) ) {
					$block = 'accepted'; // People reviewed the text it has now: a rollback must not replace it.
				}
				$from = microtime( true );
				if ( $block === '' ) {
					$was   = $r;
					$block = self::put_back( $t, $b, $r );
					if ( $block === '' ) {
						$cur[ $id ]            = $r; // Should the batch have changed it twice.
						$restored[ $k ][ $id ] = isset( $restored[ $k ][ $id ] ) ? $restored[ $k ][ $id ] : $was;
						$sound                 = true;
						// Only its finding cannot be opened again: once more in the next round. Then the text was back
						// already, and it is left to the next check to find it.
						if ( ! self::reopen( $t, $b, ! empty( $mine['quick'] ) ) && ( (string) $was['translated'] !== (string) $b['translated'] || (int) $was['status'] !== (int) $b['status'] ) ) {
							$fail( $id, $from );
							continue;
						}
					}
				}
				// Crossed off last: should anything end this in the middle, the next round finds the row put back already.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$n = $block === 'failed' ? false : $wpdb->query( $wpdb->prepare( "UPDATE $repair SET restored = %s WHERE id = %d AND restored = ''", $block === '' ? 'yes' : 'skip:' . $block, (int) $b['id'] ) );
				if ( $n === false ) {
					$fails++;
					$fail( $id, $from );
					continue;
				}
				if ( $block !== '' ) {
					$skip( $block );
					continue;
				}
				$fails = 0;
				$sound = true;
				if ( $n ) { // Else handled by another round at the same time.
					$out['restored']++;
					$out['new'] += (int) $b['status'] === 0 && trim( (string) $b['translated'] ) === '' ? 1 : 0;
				}
			}
		}
		$out['newer'] = array_keys( $out['newer'] );
		rsort( $out['newer'] );
		foreach ( $restored as $k => $rows ) {
			list( $kind, $lang ) = explode( '|', $k );
			// Translations saved after the reset are replaced by the backup now: an undo must not touch them.
			AITP_Journal::rolled_back( $kind, $lang, array_keys( $rows ), $after, $since );
		}
		try {
			$info = self::batches( 0, 0, (int) $batch, true ); // Counts read from the backup rows, this round included.
		} catch ( AITP_Db_Error $e ) {
			$info = array(); // Its record stays as it is. What was put back is noted with the backups.
		}
		$did = $out['restored'] || ! $out['failed']; // Else nothing came of it.
		if ( isset( $info[ $batch ] ) && $did ) {
			if ( $only ) {
				if ( $out['restored'] ) {
					$info[ $batch ]['partial_rollback'] = time(); // The rest can still be rolled back.
				}
			} else {
				$info[ $batch ]['rolled_back'] = time();
				$info[ $batch ]['away']        = isset( $out['skipped']['not_here'] ) ? (int) $out['skipped']['not_here'] : 0; // Nothing can be done about these now.
				unset( $info[ $batch ]['todo'] );
			}
			$out['total'] = isset( $info[ $batch ]['restored'] ) ? (int) $info[ $batch ]['restored'] : 0; // Not set: every row waits for a later batch.
			self::save_batch( $batch, $info[ $batch ] );
		}
		if ( $restored ) {
			// Restored rows are translated: nothing to queue, only cached copies to refresh (in the background).
			$pages_of = array();
			$wide     = ! empty( $mine['quick'] ) || ! empty( $mine['agent'] ) || $out['failed']; // Repaired by rule or by the owner's own AI, wherever the rows show: no page list was made. A database in trouble may not tell the pages either.
			foreach ( $restored as $k => $rows ) {
				$w = false;
				foreach ( self::row_pages( $tables[ $k ], $rows, $w ) as $id => $list ) {
					$pages_of[ $k . '|' . $id ] = $list;
				}
				$wide = $wide || $w;
			}
			// Also the pages a later round added: they showed the new translation, but no row is known there.
			$out['purge'] = AITP_Cache_Purge::urls( array_values( array_unique( array_merge( self::all_urls( $pages_of ), array_column( isset( $mine['urls'] ) ? (array) $mine['urls'] : array(), 'url' ) ) ) ) );
			if ( $wide && ! empty( $opts['site_purge_later'] ) ) {
				$out['wide'] = true; // The caller clears the whole cache once for several batches.
			} elseif ( $wide ) {
				// Some rows show on more pages than the list holds (menus, footers): the whole cache, once.
				$out['purge_site'] = AITP_Cache_Purge::site( 'rollback' );
			}
		}
		( new AITP_WP_Log() )->log( 'notice', 'rollback', array( 'batch' => $batch ) + $out );
		/**
		 * A repair batch was rolled back.
		 *
		 * @param int  $batch Batch id.
		 * @param bool $whole The whole batch (false: only the rows that did not come out well).
		 */
		if ( $did ) {
			do_action( 'aitp_repair_rolled_back', (int) $batch, ! $only );
		}
		return $out;
	}

	/**
	 * Put the old text of a row back, if the row still is as it was read.
	 *
	 * @param array $t Table entry.
	 * @param array $b Backup.
	 * @param array $r Row as it was read; then as it is after this.
	 * @return string '' = it is as before; changed = somebody else was faster; failed = the database did not take it.
	 */
	private static function put_back( array $t, array $b, array &$r ) {
		global $wpdb;
		// A text that had no translation gets none again (NULL). An empty one would be another
		// thing: TranslatePress and the check of old translations tell the two apart.
		$old = array( 'translated' => $b['translated'], 'status' => $b['status'] );
		$set = 'translated = ' . ( $b['translated'] === null ? 'NULL' : $wpdb->prepare( '%s', (string) $b['translated'] ) ) . $wpdb->prepare( ', status = %d', (int) $b['status'] );
		$oid = ! empty( $b['exact'] ) && $t['kind'] === 'dictionary' && (string) $r['original_id'] !== (string) $b['original_id'];
		if ( $oid ) {
			// TranslatePress fills original_id when it saves a row that had none: put that back too.
			$old['original_id'] = $b['original_id'];
			$set               .= ', original_id = ' . ( $b['original_id'] === null ? 'NULL' : (string) (int) $b['original_id'] );
		}
		$n = self::write( "UPDATE `{$t['table']}` SET $set WHERE " . $wpdb->prepare( 'id = %d AND status = %d', (int) $b['row_id'], (int) $r['status'] ) . ' AND ' . ( $r['translated'] === null ? 'translated IS NULL' : $wpdb->prepare( 'BINARY translated = BINARY %s', (string) $r['translated'] ) ) );
		if ( $n === false ) {
			return 'failed';
		}
		// MySQL reports no change for a row that is like its backup already: nothing to undo.
		if ( $n !== 1 && ( $oid || (string) $r['translated'] !== (string) $b['translated'] || (int) $r['status'] !== (int) $b['status'] ) ) {
			return 'changed';
		}
		$r = $old + $r;
		return '';
	}

	/**
	 * The old text of a row is back: what was found in it is open again.
	 *
	 * @param array $t     Table entry.
	 * @param array $b     Backup.
	 * @param bool  $quick The batch repaired by rule.
	 * @return bool False: the database did not take it.
	 */
	private static function reopen( array $t, array $b, $quick ) {
		global $wpdb;
		$fid = (int) $b['finding_id'];
		if ( ! $fid ) {
			return true;
		}
		$audit = AITP_Schema::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->update( $audit, array( 'state' => 'open', 'batch' => 0, 'original_hash' => sha1( (string) $b['original'] ), 'translated_hash' => sha1( (string) $b['translated'] ) ), array( 'id' => $fid ) ) ) {
			return false;
		}
		if ( $quick ) {
			// A rule repair recorded what was left to find in the new text: the old text is back, with all it had.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$had = $wpdb->get_var( $wpdb->prepare( "SELECT codes FROM $audit WHERE id = %d", $fid ) );
			if ( $had === null ) {
				return (string) $wpdb->last_error === '';
			}
			$again = AITP_Audit_Logic::again( explode( ',', (string) $had ), AITP_Audit_Logic::check_row( self::rules_validator(), (string) $b['original'], (string) $b['translated'], self::source_info( $t['kind'] ), AITP_Languages::info( $t['lang'] ) ) );
			if ( $again ) {
				self::set_finding( $fid, $again );
			}
		}
		return true;
	}

	/**
	 * Other batches that changed some of these rows later and are not rolled back for them. The
	 * backups tell which change came later, not the batches: of two that were open at the same time,
	 * the one begun first may have changed a row last.
	 *
	 * @param string  $kind    Table kind.
	 * @param string  $lang    Language.
	 * @param int     $batch   This batch.
	 * @param array[] $backups Its backup rows (id, row_id).
	 * @return array<int,int> id of the backup => batch of the last change after it
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function newer_batches( $kind, $lang, $batch, array $backups ) {
		global $wpdb;
		$out  = array();
		$mine = array();
		foreach ( $backups as $b ) {
			$mine[ (int) $b['row_id'] ][] = (int) $b['id'];
		}
		unset( $mine[0] );
		foreach ( array_chunk( $mine, 500, true ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, row_id, batch FROM ' . AITP_Schema::table( 'repair' ) . " WHERE lang = %s AND kind = %s AND batch <> %d AND id > %d AND restored = '' AND row_id IN (" . implode( ',', array_keys( $chunk ) ) . ') ORDER BY id', (string) $lang, (string) $kind, (int) $batch, min( array_map( 'min', $chunk ) ) ), ARRAY_A );
			AITP_Db_Error::check();
			foreach ( $rows as $r ) {
				foreach ( $chunk[ (int) $r['row_id'] ] as $id ) {
					if ( (int) $r['id'] > $id ) {
						$out[ $id ] = (int) $r['batch'];
					}
				}
			}
		}
		return $out;
	}

	/* -------------------------------------------------------------------------------------
	 * Write lock: repairs, rollbacks and the undo of the test journal change TranslatePress rows
	 * one at a time (two at once could each back up or restore what the other just wrote).
	 * ----------------------------------------------------------------------------------- */

	const WRITE_LOCK = 'aitp_write_lock';

	/** @var int Depth of the write lock held by this request. */
	private static $write_depth = 0;

	/**
	 * @param string $who What takes it (repair, rollback, undo, agent).
	 * @param int    $ttl Seconds before a lock left by a request that died is taken over.
	 * @return bool
	 */
	public static function write_lock( $who, $ttl = 900 ) {
		if ( self::$write_depth > 0 ) {
			self::$write_depth++;
			return true;
		}
		$ok = AITP_Lock::acquire( self::WRITE_LOCK, $ttl, $who );
		if ( $ok ) {
			self::$write_depth = 1;
			static $hooked = false;
			if ( ! $hooked ) {
				$hooked = true;
				// Released even when the request ends in a fatal error or time limit.
				register_shutdown_function( array( __CLASS__, 'write_release_all' ) );
			}
		}
		return $ok;
	}

	/** Release one level of the write lock. */
	public static function write_unlock() {
		if ( self::$write_depth > 1 ) {
			self::$write_depth--;
			return;
		}
		self::write_release_all();
	}

	/** Release the write lock if this request holds it. */
	public static function write_release_all() {
		if ( self::$write_depth > 0 ) {
			self::$write_depth = 0;
			AITP_Lock::release( self::WRITE_LOCK );
		}
	}

	/** @return array{who:string,since:int} What holds the write lock now (who '' = nothing). */
	public static function write_lock_holder() {
		$h = AITP_Lock::holder( self::WRITE_LOCK );
		return array( 'who' => $h['who'], 'since' => $h['since'] );
	}

	/**
	 * Everything recorded for a batch, for download: the pages it queued, the "only these
	 * pages" list given for it (empty: none given), languages queued as a whole, backup rows.
	 *
	 * @param int $batch Batch id.
	 * @return array{batch:int,urls:array,only_pages:string[],all_pages:string[],rows:array}
	 */
	public static function backup_export( $batch ) {
		$all  = self::batches( 0, 0, (int) $batch );
		$info = isset( $all[ $batch ] ) ? $all[ $batch ] : array();
		return array(
			'batch'      => (int) $batch,
			'urls'       => isset( $info['urls'] ) ? array_values( (array) $info['urls'] ) : array(),
			'only_pages' => isset( $info['only'] ) ? array_values( (array) $info['only'] ) : array(),
			'all_pages'  => isset( $info['all_pages'] ) ? array_values( (array) $info['all_pages'] ) : array(),
			'rows'       => self::backup_rows( $batch ),
		);
	}

	/**
	 * Backup rows of a batch (for download).
	 *
	 * @param int $batch Batch id.
	 * @return array
	 */
	public static function backup_rows( $batch ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, lang, row_id, original, translated, status, restored, created_at FROM ' . AITP_Schema::table( 'repair' ) . ' WHERE batch = %d ORDER BY id', (int) $batch ), ARRAY_A );
	}

	/* -------------------------------------------------------------------------------------
	 * Helpers of the batch auto repair (AITP_Autofix).
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Add fields to the stored info of a repair batch.
	 *
	 * @param int   $batch Batch id.
	 * @param array $extra Fields.
	 */
	public static function tag_batch( $batch, array $extra ) {
		$info = AITP_Batches::get( (int) $batch ); // Only this record (batches() reads them all).
		if ( is_array( $info ) ) {
			self::save_batch( $batch, array_merge( $info, $extra ) );
		}
	}

	/**
	 * @return string TranslatePress table linking strings to the posts they appear on ('' if none).
	 */
	private static function meta_table() {
		$q    = self::tp_query();
		$meta = $q && method_exists( $q, 'get_table_name_for_original_meta' ) ? (string) $q->get_table_name_for_original_meta() : '';
		return $meta !== '' && self::exists( $meta ) ? $meta : '';
	}

	/**
	 * The next batch for the auto repair: open "wrong" findings of page text in one
	 * language (the first of $langs that has any), whose rows are on a known page (see
	 * row_pages()), so the batch can be translated again by visiting just those pages.
	 * Structured data and strings without such a page are left for a person.
	 *
	 * @param string[] $langs Languages in order (empty = all).
	 * @param int      $limit Rows.
	 * @return array{lang:string,ids:int[],structured:int,no_page:int,unmapped:string[],lost:string[]} ids:
	 *         finding ids; unmapped: languages looked at where most rows are on no known page;
	 *         lost: languages looked at with any such row.
	 */
	public static function autofix_pick( array $langs, $limit ) {
		global $wpdb;
		$audit = AITP_Schema::table( 'audit' );
		$out   = array( 'lang' => '', 'ids' => array(), 'structured' => 0, 'no_page' => 0, 'unmapped' => array(), 'lost' => array() );
		$v     = new AITP_Validator( AITP_Settings::rules() );
		if ( ! $langs ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$langs = (array) $wpdb->get_col( "SELECT DISTINCT lang FROM $audit WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary' AND NOT FIND_IN_SET('auto_retried', codes) ORDER BY lang" );
		}
		foreach ( $langs as $lang ) {
			$t = self::table_for( 'dictionary', $lang );
			if ( ! $t ) {
				continue;
			}
			$last    = 0;
			$skip    = array( 'structured' => 0, 'no_page' => 0 );
			$on_page = 0; // Rows looked at that are on a known page (not capped at the batch size).
			while ( count( $out['ids'] ) < $limit ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, row_id, codes FROM $audit WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary' AND lang = %s AND id > %d AND NOT FIND_IN_SET('auto_retried', codes) ORDER BY id LIMIT 1000", $t['lang'], $last ), ARRAY_A );
				if ( ! $list ) {
					break;
				}
				$last  = (int) end( $list )['id'];
				$cur   = self::rows( $t, wp_list_pluck( $list, 'row_id' ) );
				$pages = self::row_pages( $t, $cur );
				foreach ( $list as $f ) {
					$r = isset( $cur[ (int) $f['row_id'] ] ) ? $cur[ (int) $f['row_id'] ] : null;
					if ( ! $r ) {
						continue; // Gone: repair() will mark it.
					}
					if ( self::tp_kept( $r ) ) {
						continue; // Recorded by a check before 0.7.0; repair() removes the finding.
					}
					if ( AITP_Text::is_structured_data( (string) $r['original'] ) ) {
						$skip['structured']++;
						continue;
					}
					if ( empty( $pages[ (int) $r['id'] ] ) ) {
						$skip['no_page']++;
						continue;
					}
					if ( count( $out['ids'] ) < $limit ) {
						if ( ! self::still_wrong( $f, $r, $v, $t ) ) {
							continue;
						}
						$out['ids'][] = (int) $f['id'];
					}
					$on_page++;
				}
			}
			if ( $skip['no_page'] > $on_page ) {
				$out['unmapped'][] = $t['lang']; // Most rows looked at are on no known page.
			}
			if ( $skip['no_page'] ) {
				$out['lost'][] = $t['lang'];
			}
			if ( $out['ids'] ) {
				$out['lang']       = $t['lang'];
				$out['structured'] = $skip['structured'];
				$out['no_page']    = $skip['no_page'];
				return $out;
			}
			$out['structured'] += $skip['structured'];
			$out['no_page']    += $skip['no_page'];
		}
		return $out;
	}

	/**
	 * Original texts of the open "wrong" findings of one language that are on no known page
	 * (those autofix_pick() counts as no_page).
	 *
	 * @param string $lang Language.
	 * @param int    $max  Texts.
	 * @return string[]
	 */
	public static function homeless( $lang, $max = 20000 ) {
		global $wpdb;
		$t   = self::table_for( 'dictionary', $lang );
		$out = array();
		if ( ! $t ) {
			return $out;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT row_id FROM ' . AITP_Schema::table( 'audit' ) . " WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary' AND lang = %s AND NOT FIND_IN_SET('auto_retried', codes) ORDER BY id", $t['lang'] ) );
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$cur   = self::rows( $t, $chunk );
			$pages = self::row_pages( $t, $cur );
			foreach ( $cur as $id => $r ) {
				if ( empty( $pages[ (int) $id ] ) && ! self::tp_kept( $r ) && ! AITP_Text::is_structured_data( (string) $r['original'] ) ) {
					$out[] = (string) $r['original'];
				}
			}
			if ( count( $out ) >= $max ) {
				return array_slice( $out, 0, $max );
			}
		}
		return $out;
	}

	/**
	 * Whether a row about to be repaired is certainly wrong by the rules of today. The check may
	 * be older than the last update, or than a change of the protected words; a good translation
	 * must not be thrown away (and paid for again) because of it. The finding is corrected.
	 *
	 * @param array          $f Finding: id, codes.
	 * @param array          $r Current row.
	 * @param AITP_Validator $v Validator.
	 * @param array          $t Table entry.
	 * @return bool
	 */
	private static function still_wrong( array $f, array $r, AITP_Validator $v, array $t ) {
		global $wpdb;
		$new = AITP_Audit_Logic::again( explode( ',', (string) $f['codes'] ), AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], self::source_info( $t['kind'] ), AITP_Languages::info( $t['lang'] ) ) );
		if ( ! $new ) {
			$wpdb->delete( AITP_Schema::table( 'audit' ), array( 'id' => (int) $f['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false;
		}
		$tier = AITP_Audit_Logic::tier( $new['severity'], $new['codes'] );
		if ( $tier === AITP_Audit_Logic::TIER_A ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			AITP_Schema::table( 'audit' ),
			array(
				'severity' => $new['severity'],
				'codes'    => substr( implode( ',', $new['codes'] ), 0, 255 ),
				'tier'     => $tier,
				'details'  => (string) wp_json_encode( $new['details'] ),
			),
			array( 'id' => (int) $f['id'] )
		);
		return false;
	}

	/**
	 * "Translate just these pages" for a repair batch: only the pages that show its rows are
	 * visited now (the rest of the queue waits, then goes on as it was).
	 *
	 * @param int $batch Batch id.
	 * @return array{queued:int,all_pages:string[]} all_pages: languages whose rows had no known
	 *         page (they come back with the whole queue, not with these pages).
	 */
	public static function visit_batch( $batch ) {
		$info  = AITP_Batches::get( (int) $batch );
		$info  = is_array( $info ) ? $info : array();
		$pages = ! empty( $info['visit'] ) ? (array) $info['visit'] : AITP_Queue::entries_for( self::batch_urls( (int) $batch ) );
		return array(
			'queued'    => $pages ? AITP_Queue::start_pages( $pages ) : 0,
			'all_pages' => ! empty( $info['all_pages'] ) ? array_values( (array) $info['all_pages'] ) : array(),
		);
	}

	/**
	 * Translated addresses of the pages that show the rows of a repair batch.
	 *
	 * @param int $batch Batch id.
	 * @return array<int,array{url:string,lang:string}>
	 */
	public static function batch_urls( $batch ) {
		global $wpdb;
		$info = self::batches( 0, 0, (int) $batch );
		if ( ! empty( $info[ $batch ]['urls'] ) ) {
			return (array) $info[ $batch ]['urls']; // Chosen when the batch was reset.
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, lang, row_id FROM ' . AITP_Schema::table( 'repair' ) . ' WHERE batch = %d', (int) $batch ), ARRAY_A );
		$by   = array();
		foreach ( $rows as $b ) {
			$by[ $b['kind'] . '|' . $b['lang'] ][] = (int) $b['row_id'];
		}
		$pages_of = array();
		foreach ( $by as $k => $ids ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			if ( ! $t ) {
				continue;
			}
			foreach ( self::row_pages( $t, self::rows( $t, $ids ) ) as $id => $list ) {
				$pages_of[ $k . '|' . $id ] = AITP_Audit_Logic::visit_pages( $list, null );
			}
		}
		$out = array();
		foreach ( AITP_Audit_Logic::cover_pages( $pages_of ) as $p ) {
			$out[] = array( 'url' => $p['url'], 'lang' => $p['lang'] );
		}
		return $out;
	}

	/**
	 * State of the rows of a repair batch now.
	 *
	 * Rows still untranslated are told apart: "refused" (the engine refused the text: a
	 * failure is on record for it), "duplicate" (another row of the same original is
	 * translated, and TranslatePress shows that one: counted as ok) and "left" (nothing on
	 * record: no visit asked for it yet). "untranslated" is refused + left. A "duplicate" counts only
	 * when the row shown is good (manual, or passing the checks when judging).
	 *
	 * With $judge the new translations are checked with the audit rules and recorded as
	 * findings again when still wrong (so they show up in the list and are never picked
	 * by the auto repair twice without a new check).
	 *
	 * @param int  $batch  Batch id.
	 * @param bool $judge  Check new translations.
	 * @param bool $detail Also return 'rows': "kind|lang|row id" => ok | wrong | english |
	 *                     refused | left | duplicate | manual | gone.
	 * @param bool $record With $judge: record rows still wrong as findings.
	 * @param bool $sure   See tables().
	 * @return array{reset:int,ok:int,wrong:int,english:int,untranslated:int,refused:int,left:int,duplicate:int,manual:int,gone:int}
	 */
	public static function batch_check( $batch, $judge, $detail = false, $record = true, $sure = false ) {
		global $wpdb;
		$out  = array( 'reset' => 0, 'ok' => 0, 'wrong' => 0, 'english' => 0, 'untranslated' => 0, 'refused' => 0, 'left' => 0, 'duplicate' => 0, 'manual' => 0, 'gone' => 0 );
		$rows = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$list_all = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, lang, row_id, original FROM ' . AITP_Schema::table( 'repair' ) . ' WHERE batch = %d', (int) $batch ), ARRAY_A );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		$by       = array();
		foreach ( $list_all as $b ) {
			$by[ $b['kind'] . '|' . $b['lang'] ][ (int) $b['row_id'] ] = $b; // One entry per row (a row reset twice in a batch is counted once).
		}
		$v    = $judge ? new AITP_Validator( AITP_Settings::rules() ) : null;
		$scan = (int) self::state()['scan'];
		$put  = function ( $key, $cat ) use ( &$out, &$rows ) {
			$out[ $cat ]++;
			$rows[ $key ] = $cat;
		};
		foreach ( $by as $k => $list ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = $sure ? self::table_of_backups( $kind, $lang ) : self::table_for( $kind, $lang );
			$cur                 = $t ? self::rows( $t, array_keys( $list ), $sure ) : array();
			$zero                = array(); // Rows still untranslated: told apart below.
			foreach ( $list as $b ) {
				$out['reset']++;
				$key = $k . '|' . (int) $b['row_id'];
				$r   = isset( $cur[ (int) $b['row_id'] ] ) ? $cur[ (int) $b['row_id'] ] : null;
				if ( ! $r || ! AITP_Audit_Logic::same_original( $b, $r ) ) {
					$put( $key, 'gone' );
					continue;
				}
				if ( (int) $r['status'] === 2 ) {
					$put( $key, 'manual' );
					continue;
				}
				if ( (int) $r['status'] !== 1 || $r['translated'] === null || (string) $r['translated'] === '' ) {
					$zero[ (int) $r['id'] ] = $r;
					continue;
				}
				if ( ! $judge || self::tp_kept( $r ) ) {
					$put( $key, 'ok' );
					continue;
				}
				$f = AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], self::source_info( $kind ), AITP_Languages::info( $lang ) );
				if ( $f && $f['severity'] === AITP_Audit_Logic::ERROR ) {
					$put( $key, 'wrong' );
					if ( AITP_Autofix_Logic::is_english( $f['codes'] ) ) {
						$out['english']++;
						$rows[ $key ] = 'english';
					}
					if ( $record ) {
						$f['codes'][] = 'auto_retried'; // Not picked by the auto repair again; a person decides.
						self::record( $t, $r, $f, 'scan', $scan );
					}
					continue;
				}
				$put( $key, 'ok' );
			}
			if ( ! $zero ) {
				continue;
			}
			// Another row of the same original translated: TranslatePress shows that one. Counted as ok
			// only when that text is good (manual, or a machine translation passing the checks).
			$shown = array();
			if ( $kind === 'dictionary' ) {
				foreach ( self::same_original_rows( $t, $zero, $sure ) as $orig => $group ) {
					foreach ( $group as $sid => $sr ) {
						if ( isset( $zero[ (int) $sid ] ) || ! in_array( (int) $sr['status'], array( 1, 2 ), true ) || (string) $sr['translated'] === '' ) {
							continue;
						}
						if ( $judge && (int) $sr['status'] === 1 && ! self::tp_kept( $sr ) ) {
							$f = AITP_Audit_Logic::check_row( $v, (string) $sr['original'], $sr['translated'], self::source_info( $kind ), AITP_Languages::info( $lang ) );
							if ( $f && $f['severity'] === AITP_Audit_Logic::ERROR ) {
								continue;
							}
						}
						$shown[ (string) $orig ] = true;
					}
				}
			}
			$src     = $kind === 'gettext' ? 'en_US' : self::default_language();
			$refused = self::refused( $zero, $src, $lang, $sure );
			foreach ( $zero as $id => $r ) {
				$key = $k . '|' . (int) $id;
				if ( isset( $shown[ (string) $r['original'] ] ) ) {
					$out['ok']++;
					$put( $key, 'duplicate' );
				} elseif ( isset( $refused[ (int) $id ] ) ) {
					$out['untranslated']++;
					$put( $key, 'refused' );
				} else {
					$out['untranslated']++;
					$put( $key, 'left' );
				}
			}
		}
		if ( $detail ) {
			$out['rows'] = $rows;
		}
		return $out;
	}

	/**
	 * Pages for the next round of a batch: those that show its rows still untranslated. A row
	 * nothing asked for ("left") may have been seen on its page by chance only (WooCommerce
	 * shows other related products on every view), so the page of the post it is the title of
	 * is added, also when the batch did not have it (one a round; marked 'own', as it is a guess).
	 *
	 * @param array<string,string> $cats "kind|lang|row id" => state (batch_check() with details).
	 * @param array[]              $urls Pages of the batch (url, lang).
	 * @param string[]             $skip Added pages that did not load.
	 * @return array[] Some of $urls (all of them when such a row is on none that is known), and the added ones.
	 */
	public static function urls_left( array $cats, array $urls, array $skip = array() ) {
		$by = array();
		foreach ( $cats as $k => $cat ) {
			if ( $cat === 'left' || $cat === 'refused' ) {
				list( $kind, $lang, $id )     = explode( '|', $k );
				$by[ $kind . '|' . $lang ][] = (int) $id;
			}
		}
		$need = array();
		$new  = array();
		$all  = false;
		foreach ( $by as $k => $ids ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			$rows                = $t ? self::rows( $t, $ids ) : array();
			$pages               = $t ? self::row_pages( $t, $rows ) : array();
			$known               = array();
			foreach ( $urls as $u ) {
				if ( $u['lang'] === $lang ) {
					$known[ $u['url'] ] = true;
				}
			}
			$left = array();
			foreach ( $ids as $id ) {
				if ( $kind === 'dictionary' && $cats[ $k . '|' . $id ] === 'left' && isset( $rows[ $id ] ) ) {
					$left[ $id ] = (string) $rows[ $id ]['original'];
				}
			}
			$own = $left ? AITP_Pagemap::posts_named( $left ) : array();
			foreach ( $ids as $id ) {
				$on = array_intersect_key( $known, array_flip( array_column( isset( $pages[ $id ] ) ? $pages[ $id ] : array(), 'url' ) ) );
				$added = false;
				foreach ( isset( $own[ $id ] ) ? $own[ $id ] : array() as $post_id ) {
					$p = self::post_page( $lang, $post_id );
					if ( ! $p || in_array( $p['url'], $skip, true ) ) {
						continue;
					}
					if ( isset( $known[ $p['url'] ] ) ) {
						$on[ $p['url'] ] = true;
					} elseif ( ! $added ) {
						$added                          = true;
						$on[ $p['url'] ]                = true;
						$new[ $lang . '|' . $p['url'] ] = array( 'url' => $p['url'], 'lang' => $lang, 'own' => 1 );
					}
				}
				$all = $all || ! $on;
				foreach ( $on as $url => $x ) {
					$need[ $lang . '|' . $url ] = true;
				}
			}
		}
		$old = array_filter(
			$urls,
			function ( $u ) use ( $need, $all, $skip ) {
				return ! in_array( $u['url'], $skip, true ) && ( $all || isset( $need[ $u['lang'] . '|' . $u['url'] ] ) );
			}
		);
		return array_merge( array_values( $old ), array_values( $new ) );
	}

	/**
	 * What a repair batch changed on which pages, for the sitemap records (AITP_Sitemap_Feed):
	 * the page-text rows whose new translation passes the checks, with the translation
	 * before and now, and the pages TranslatePress links each row to (content_pages()). Reads only.
	 *
	 * @param int $batch Batch id.
	 * @return array{check:array,changes:array<int,array{lang:string,row_id:int,old:string,new:string,pages:string[]}>}
	 */
	public static function batch_changes( $batch ) {
		$check = self::batch_check( $batch, true, true, false );
		$cats  = $check['rows'];
		unset( $check['rows'] );
		$old = array();
		foreach ( self::backup_rows( $batch ) as $b ) {
			$k = $b['kind'] . '|' . $b['lang'] . '|' . (int) $b['row_id'];
			if ( ! isset( $old[ $k ] ) ) {
				$old[ $k ] = (string) $b['translated']; // The first backup of a row: what it was before the batch.
			}
		}
		$by = array();
		foreach ( $cats as $k => $cat ) {
			list( $kind, $lang, $id ) = explode( '|', $k );
			if ( AITP_Sitemap_Feed_Logic::counts( $kind, $cat ) ) {
				$by[ $lang ][] = (int) $id;
			}
		}
		$out = array();
		foreach ( $by as $lang => $ids ) {
			$t = self::table_for( 'dictionary', $lang );
			if ( ! $t ) {
				continue;
			}
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$cur   = self::rows( $t, $chunk );
				$pages = self::content_pages( $lang, $cur );
				foreach ( $cur as $id => $r ) {
					$own = AITP_Sitemap_Feed_Logic::own_pages( isset( $pages[ (int) $id ] ) ? $pages[ (int) $id ] : array() );
					$k   = 'dictionary|' . $lang . '|' . (int) $id;
					if ( $own && isset( $old[ $k ] ) ) {
						$out[] = array( 'lang' => $lang, 'row_id' => (int) $id, 'old' => $old[ $k ], 'new' => (string) $r['translated'], 'pages' => $own );
					}
				}
			}
		}
		return array( 'check' => $check, 'changes' => $out );
	}

	/**
	 * Rows whose text the engine refused (a failure is on record for it; running out of time is none).
	 *
	 * @param array  $rows Row id => row.
	 * @param string $src  Source language.
	 * @param string $lang Target language.
	 * @return array<int,bool> row id => true
	 */
	private static function refused( array $rows, $src, $lang, $sure = false ) {
		global $wpdb;
		$keys = array();
		foreach ( $rows as $id => $r ) {
			$o                                                       = (string) $r['original'];
			$keys[ AITP_Translator::failure_key( $o, $src, $lang ) ] = (int) $id;
			$decoded = html_entity_decode( $o, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $decoded !== $o ) {
				$keys[ AITP_Translator::failure_key( $decoded, $src, $lang ) ] = (int) $id; // The engine is given decoded text.
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $keys ), 200 ) as $chunk ) {
			$ph = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$found = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT fkey FROM ' . AITP_Schema::table( 'failures' ) . " WHERE reason <> 'deferred' AND fkey IN ($ph)", $chunk ) );
			if ( $sure ) {
				AITP_Db_Error::check();
			}
			foreach ( $found as $fk ) {
				$out[ $keys[ $fk ] ] = true;
			}
		}
		return $out;
	}

	/* -------------------------------------------------------------------------------------
	 * Optional AI check.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Ask the AI whether each selected translation belongs to its original.
	 * Mismatches become errors; nothing in TranslatePress is changed.
	 *
	 * @param int[] $ids     Finding ids.
	 * @param int   $seconds Time budget.
	 * @return array{checked:int,match:int,mismatch:int,unsure:int,skipped:int,stop:string,left:int[]}
	 */
	public static function ai_check( array $ids, $seconds = 40 ) {
		global $wpdb;
		$out = array( 'checked' => 0, 'match' => 0, 'mismatch' => 0, 'unsure' => 0, 'skipped' => 0, 'stop' => '', 'left' => array() );
		if ( ! self::settings()['ai_check'] ) {
			$out['stop'] = 'disabled';
			return $out;
		}
		$provider = AITP_Settings::provider();
		$tr       = AITP_Plugin::instance()->translator();
		if ( ! $provider || ! $tr ) {
			$out['stop'] = 'not_configured';
			return $out;
		}
		$logger = null;
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$logger = TRP_Translate_Press::get_trp_instance()->get_component( 'machine_translator_logger' );
		}
		$checker = new AITP_Pair_Checker(
			$provider,
			$tr->caps(),
			array(
				'transport' => new AITP_WP_Transport(),
				'quota'     => $logger && method_exists( $logger, 'increase_counter_with_value' ) ? new AITP_TP_Quota( $logger ) : new AITP_Memory_Quota(),
				'breaker'   => AITP_Plugin::breaker(),
				'usage'     => new AITP_WP_Usage(),
				'spend'     => new AITP_Spend(),
				'log'       => new AITP_WP_Log(),
			)
		);
		$audit    = AITP_Schema::table( 'audit' );
		$deadline = microtime( true ) + $seconds;
		$by       = array();
		foreach ( self::findings( $ids ) as $f ) {
			if ( $f['state'] === 'open' ) {
				$by[ $f['kind'] . '|' . $f['lang'] ][] = $f;
			}
		}
		foreach ( $by as $k => $list ) {
			list( $kind, $lang ) = explode( '|', $k );
			$t                   = self::table_for( $kind, $lang );
			if ( ! $t ) {
				continue;
			}
			foreach ( array_chunk( $list, 60 ) as $chunk ) {
				if ( $out['stop'] !== '' || microtime( true ) > $deadline - 10 ) {
					$out['left'] = array_merge( $out['left'], array_map( 'intval', wp_list_pluck( $chunk, 'id' ) ) );
					continue;
				}
				$cur   = self::rows( $t, wp_list_pluck( $chunk, 'row_id' ) );
				$pairs = array();
				$fmap  = array();
				foreach ( $chunk as $f ) {
					$r = isset( $cur[ (int) $f['row_id'] ] ) ? $cur[ (int) $f['row_id'] ] : null;
					if ( AITP_Audit_Logic::reset_block( $f, $r ) !== '' ) {
						$out['skipped']++;
						continue;
					}
					$pairs[ (string) $f['id'] ] = array( (string) $r['original'], (string) $r['translated'] );
					$fmap[ (string) $f['id'] ]  = $f;
				}
				$res = $checker->check( $pairs, self::source_info( $kind ), AITP_Languages::info( $lang ), $deadline );
				foreach ( $res['verdicts'] as $fid => $verdict ) {
					$f    = $fmap[ $fid ];
					$data = array( 'ai' => $verdict );
					if ( $verdict === 'mismatch' ) {
						$data['severity'] = AITP_Audit_Logic::ERROR;
						$codes            = array_values( array_unique( array_merge( array_filter( explode( ',', $f['codes'] ) ), array( 'ai_mismatch' ) ) ) );
						$data['codes']    = substr( implode( ',', $codes ), 0, 255 );
						$data['tier']     = AITP_Audit_Logic::tier( AITP_Audit_Logic::ERROR, $codes );
					}
					$wpdb->update( $audit, $data, array( 'id' => (int) $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$out[ $verdict ]++;
					$out['checked']++;
				}
				foreach ( array_diff( array_keys( $pairs ), array_map( 'strval', array_keys( $res['verdicts'] ) ) ) as $fid ) {
					$out['left'][] = (int) $fid;
				}
				if ( $res['stop'] !== '' && $res['stop'] !== 'deferred' ) {
					$out['stop'] = $res['stop'];
				}
			}
		}
		return $out;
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

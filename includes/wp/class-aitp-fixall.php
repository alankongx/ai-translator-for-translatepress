<?php
/**
 * "Fix them all" on the home page: the auto repair of the pro tools, run in two stages (one
 * trial batch of 50 rows in all languages, then batches of 200 until nothing is left; it
 * stops by itself when more than 5% of a batch is still wrong), and undone as one.
 *
 * Nothing new is stored but one option: the time the run started (what "undo this repair"
 * rolls back since), its stage, and the rows fixed and still wrong so far.
 *
 * @package AITP
 */

defined( 'ABSPATH' ) || exit;

class AITP_Fixall {

	const OPTION = 'aitp_fixall';
	const TRIAL  = 50;
	const REST   = 200;

	/** Hooks (every request: the auto repair runs from cron, AJAX and WP-CLI). */
	public static function boot() {
		add_action( 'aitp_repair_checked', array( __CLASS__, 'checked' ), 10, 2 );
		add_action( 'aitp_quick_fixed', array( __CLASS__, 'quick_fixed' ), 10, 2 );
	}

	/** @return array|null since, phase (trial|rest), wrong, fixed, quick (of fixed: by rule, no AI), still, cdn, undone. */
	public static function get() {
		wp_cache_delete( self::OPTION, 'options' );
		$f = get_option( self::OPTION, null );
		return is_array( $f ) && ! empty( $f['since'] ) ? $f : null;
	}

	/**
	 * Open findings the auto repair can fix (wrong for sure, on the page text), by language.
	 * What the AI already tried in vain is left out, unless a rule repairs it.
	 *
	 * @return array<string,int>
	 */
	public static function wrong_by_lang() {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_results( 'SELECT lang, COUNT(*) n FROM ' . AITP_Schema::table( 'audit' ) . " WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary' AND ( NOT FIND_IN_SET('auto_retried', codes) OR " . AITP_Audit_Logic::quick_sql() . ' ) GROUP BY lang ORDER BY lang', ARRAY_A ) as $r ) {
			$out[ (string) $r['lang'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * What fixing the rows of wrong_by_lang() costs, from their number and the length of their originals.
	 * Rows a rule repairs for good (AITP_Audit::quick_count()) cost nothing and are left out.
	 *
	 * @param array<string,int> $wrong wrong_by_lang().
	 * @return float[]|null [low, high] US dollars, null when the price is not known.
	 */
	public static function cost( array $wrong ) {
		$price = AITP_Spend::price();
		if ( ! $price || ! $wrong ) {
			return null;
		}
		$key = 'aitp_fix_est_' . md5( (string) wp_json_encode( array( AITP_Audit::state()['scan'], $wrong ) ) );
		$est = get_transient( $key ); // [bytes, rows] of what the AI repairs.
		if ( ! is_array( $est ) ) {
			global $wpdb;
			$est = array( 0, 0 );
			foreach ( AITP_Audit::tables() as $t ) {
				if ( $t['kind'] !== 'dictionary' || empty( $wrong[ $t['lang'] ] ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$r = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(LENGTH(d.original)) b, COUNT(*) n FROM ' . AITP_Schema::table( 'audit' ) . ' a JOIN ' . $t['table'] . " d ON d.id = a.row_id WHERE NOT " . AITP_Audit_Logic::quick_only_sql( 'a.codes' ) . " AND a.state = 'open' AND a.tier = 'a' AND a.kind = 'dictionary' AND a.lang = %s AND NOT FIND_IN_SET('auto_retried', a.codes)", $t['lang'] ), ARRAY_A );
				$est[0] += isset( $r['b'] ) ? (int) $r['b'] : 0;
				$est[1] += isset( $r['n'] ) ? (int) $r['n'] : 0;
			}
			set_transient( $key, $est, HOUR_IN_SECONDS );
		}
		return AITP_Home_Logic::estimate_cost( (int) $est[0], $price, (int) $est[1] );
	}

	/**
	 * Start: a trial batch of 50 rows, all languages; checked() goes on with batches of 200.
	 * The safety rules of the repair stay as they are (backup first, machine rows only, rows
	 * a person changed or accepted are left alone).
	 *
	 * @return string '' when started, otherwise why not (AITP_Autofix::start() reasons, nothing).
	 */
	public static function start() {
		if ( AITP_Audit::state()['status'] !== 'done' ) {
			return 'no_scan';
		}
		$wrong = array_sum( self::wrong_by_lang() );
		if ( ! $wrong ) {
			return 'nothing';
		}
		$few = min( AITP_Autofix::MIN_ROWS, $wrong );
		if ( AITP_Spend::rows( $few ) < $few && ! AITP_Audit::quick_count() ) {
			return 'month_cap'; // Nothing can be done for free either.
		}
		$before = AITP_Autofix::settings();
		$old    = get_option( self::OPTION, null );
		update_option(
			self::OPTION,
			array(
				'since'  => time() - 1,
				'phase'  => 'trial',
				'wrong'  => $wrong,
				'fixed'  => 0,
				'quick'  => 0,
				'still'  => 0,
				'cdn'    => self::cdn_probe(),
				'undone' => 0,
			),
			false
		);
		AITP_Autofix::save_settings( array( 'enabled' => 1, 'languages' => array(), 'batch' => self::TRIAL, 'cap' => $before['cap'], 'max_batches' => 1 ) );
		$why = AITP_Autofix::start();
		if ( $why !== '' ) {
			AITP_Autofix::save_settings( $before );
			if ( is_array( $old ) ) {
				update_option( self::OPTION, $old, false );
			} else {
				delete_option( self::OPTION );
			}
		}
		return $why;
	}

	/**
	 * A batch of the auto repair was judged: count it, and after a good trial go on with
	 * batches of 200 and no limit on their number (read again before the run would stop).
	 *
	 * @param int    $batch  Batch id (milliseconds).
	 * @param string $result ok, or why the run stops.
	 */
	public static function checked( $batch, $result ) {
		$f = self::get();
		if ( ! $f || ! empty( $f['undone'] ) || (int) floor( (int) $batch / 1000 ) < (int) $f['since'] ) {
			return;
		}
		foreach ( (array) AITP_Autofix::state()['history'] as $e ) {
			if ( isset( $e['batch'] ) && (int) $e['batch'] === (int) $batch ) {
				$f['fixed'] = (int) $f['fixed'] + (int) $e['ok'];
				$f['still'] = (int) $f['still'] + (int) $e['wrong'] + (int) $e['english'] + (int) ( isset( $e['refused'] ) ? $e['refused'] : $e['untranslated'] );
				break;
			}
		}
		if ( $f['phase'] === 'trial' && $result === 'ok' ) {
			$set = AITP_Autofix::settings();
			AITP_Autofix::save_settings( array( 'enabled' => 1, 'languages' => array(), 'batch' => self::REST, 'cap' => $set['cap'], 'max_batches' => 0 ) );
			$f['phase'] = 'rest';
		}
		update_option( self::OPTION, $f, false );
	}

	/**
	 * Rows repaired by rule (no AI) in this run: counted as fixed.
	 *
	 * @param int $fixed Rows.
	 * @param int $batch Batch id (milliseconds).
	 */
	public static function quick_fixed( $fixed, $batch ) {
		$f = self::get();
		if ( ! $f || ! empty( $f['undone'] ) || (int) floor( (int) $batch / 1000 ) < (int) $f['since'] ) {
			return;
		}
		$f['fixed'] = (int) $f['fixed'] + (int) $fixed;
		$f['quick'] = ( isset( $f['quick'] ) ? (int) $f['quick'] : 0 ) + (int) $fixed;
		update_option( self::OPTION, $f, false );
	}

	/**
	 * What the card shows: get(), plus the batch a pause or stop left unjudged. Its rows are
	 * already changed, but they are only counted when the batch is judged, so a pause between
	 * the two showed "fixed 0" (hosted test site, 2026-12-20). Counted here for the card only;
	 * the batch is judged and counted for real when fixing goes on.
	 *
	 * @return array|null
	 */
	public static function shown() {
		static $memo = false;
		if ( $memo !== false ) {
			return $memo;
		}
		$f = self::get();
		$a = AITP_Autofix::state();
		if ( $f && empty( $f['undone'] ) && $a['status'] !== 'running' && ! empty( $a['batch']['id'] ) && (int) floor( (int) $a['batch']['id'] / 1000 ) >= (int) $f['since'] ) {
			$judged = false;
			foreach ( (array) $a['history'] as $e ) {
				$judged = $judged || ( isset( $e['batch'] ) && (int) $e['batch'] === (int) $a['batch']['id'] );
			}
			if ( ! $judged ) {
				$c          = AITP_Audit::batch_check( (int) $a['batch']['id'], true, false, false );
				$f['fixed'] = (int) $f['fixed'] + (int) $c['ok'];
				$f['still'] = (int) $f['still'] + (int) $c['wrong'] + (int) $c['english'] + (int) $c['refused'];
			}
		}
		$memo = $f;
		return $f;
	}

	/** @return string trial | rest | paused | stopped | done | undone | '' (no run). */
	public static function stage() {
		$f = self::get();
		if ( ! $f ) {
			return '';
		}
		if ( ! empty( $f['undone'] ) ) {
			return 'undone';
		}
		$s = AITP_Autofix::state();
		if ( $s['status'] === 'running' ) {
			return (string) $f['phase'];
		}
		// no_page: all that could be found on a page is fixed; what is left is shown nowhere.
		if ( $s['status'] === 'done' || ( $s['status'] === 'stopped' && in_array( $s['reason'], array( 'max_batches', 'no_page' ), true ) ) ) {
			return 'done';
		}
		return $s['status'] === 'stopped' && $s['reason'] === 'manual' ? 'paused' : 'stopped';
	}

	/**
	 * Undo this repair: every batch of the run, newest first.
	 *
	 * @return array|null rollback_since() result; null without a run.
	 */
	public static function undo() {
		$f = self::get();
		if ( ! $f ) {
			return null;
		}
		AITP_Autofix::stop( 'manual' );
		$r = AITP_Audit::rollback_since( (int) $f['since'], true, 40 );
		if ( ! $r['left'] && empty( $r['busy'] ) ) {
			$f['undone'] = time();
			update_option( self::OPTION, $f, false );
		}
		return $r;
	}

	/**
	 * Addresses of the pages this run changed (for a CDN purge by hand).
	 *
	 * @param int $max At most.
	 * @return string[]
	 */
	public static function urls( $max = 2000 ) {
		$f   = self::get();
		$out = array();
		if ( ! $f ) {
			return array();
		}
		foreach ( AITP_Batches::since( (int) $f['since'], true ) as $id ) {
			foreach ( (array) AITP_Audit::batch_urls( $id ) as $u ) {
				$u = is_array( $u ) ? ( isset( $u['url'] ) ? (string) $u['url'] : '' ) : (string) $u;
				if ( $u !== '' ) {
					$out[ $u ] = true;
				}
				if ( count( $out ) >= $max ) {
					break 2;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * Which CDN, if any, answers for the home page (it may keep the old pages).
	 *
	 * @return string Name, or ''.
	 */
	public static function cdn_probe() {
		$r = wp_remote_head( home_url( '/' ), array( 'timeout' => 5, 'redirection' => 2 ) );
		if ( is_wp_error( $r ) ) {
			return '';
		}
		$h = wp_remote_retrieve_headers( $r );
		$h = is_object( $h ) && method_exists( $h, 'getAll' ) ? $h->getAll() : (array) $h;
		return AITP_Home_Logic::cdn_name( $h );
	}

	/**
	 * Why a row still counts as wrong, in words.
	 *
	 * @param string $codes Codes, comma separated.
	 * @return string
	 */
	private static function why( $codes ) {
		$codes = array_diff( array_filter( explode( ',', $codes ) ), array( 'auto_retried', 'near_misaligned' ) );
		return implode( '; ', array_map( array( 'AITP_Admin', 'code_label' ), $codes ) );
	}

	/** Send the rows the AI could not fix either, as a spreadsheet (CSV), and stop. */
	public static function send_list() {
		$r = AITP_Audit::find( array( 'code' => 'auto_retried', 'kind' => 'dictionary' ), 1, 5000 );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="not-fixed-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- So spreadsheet programs read UTF-8.
		AITP_Admin::csv_row( $out, array( 'language', 'original', 'translation', 'reason' ) );
		foreach ( $r['rows'] as $row ) {
			AITP_Admin::csv_row( $out, array( $row['lang'], $row['original'], $row['translated'], self::why( (string) $row['codes'] ) ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}

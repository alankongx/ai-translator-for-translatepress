<?php
/**
 * Sitemap sync: records made by themselves from repair batches.
 *
 * When the new translations of a repair batch were checked, the pages whose own text
 * changed are recorded for the sitemap (rules: AITP_Sitemap_Feed_Logic). A batch of the
 * auto repair is checked by the auto repair; a batch started by hand is checked here once
 * all its pages were visited again, or on request. Rolling a whole batch back takes its
 * records back.
 *
 * What a batch gave is kept with the batch (key "sitemap"); pages that could not be
 * recorded wait in the task list "sitemap" with the reason, and can be tried again.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Sitemap_Feed {

	const JOB = 'sitemap';

	/** Days a page that could not be recorded stays listed. */
	const KEEP_DAYS = 30;

	/** Hand-started batches older than this are no longer looked at. */
	const SWEEP_DAYS = 14;

	/** Hooks. */
	public static function boot() {
		add_action( 'aitp_repair_checked', array( __CLASS__, 'on_checked' ), 10, 1 );
		add_action( 'aitp_repair_rolled_back', array( __CLASS__, 'on_rollback' ), 10, 2 );
		add_action( 'aitp_daily', array( __CLASS__, 'daily' ) );
		add_action( AITP_Queue::CRON, array( __CLASS__, 'sweep_soon' ), 20 );
	}

	/** @return bool Whether records are made by themselves now. */
	public static function on() {
		return AITP_Sitemap::owner() && AITP_Sitemap::settings()['auto'];
	}

	/** @param int $batch Batch the auto repair finished. */
	public static function on_checked( $batch ) {
		if ( self::on() ) {
			self::feed( (int) $batch );
		}
	}

	/**
	 * @param int  $batch Batch rolled back.
	 * @param bool $whole The whole batch.
	 */
	public static function on_rollback( $batch, $whole ) {
		if ( ! $whole ) {
			return; // The rows that came out well stay, and so do their records.
		}
		$info = AITP_Batches::get( (int) $batch );
		$sm   = is_array( $info ) && isset( $info['sitemap'] ) && is_array( $info['sitemap'] ) ? $info['sitemap'] : null;
		self::forget( (int) $batch );
		if ( ! AITP_Sitemap::owner() ) {
			return;
		}
		// The ids noted with the repair, and whatever else was recorded for it alone (the note may be gone).
		$uuids = $sm && ! empty( $sm['batches'] ) ? array_map( 'strval', (array) $sm['batches'] ) : array();
		try {
			$uuids = array_merge( $uuids, AITP_Sitemap::store()->batches_for( AITP_Sitemap_Feed_Logic::evidence( (int) $batch ) ) );
		} catch ( Throwable $e ) {
			AITP_Sitemap::log( 'warning', 'sitemap_feed', array( 'batch' => (int) $batch, 'error' => 'db_read' ) );
		}
		$uuids = array_values( array_unique( $uuids ) );
		if ( ! $uuids ) {
			return;
		}
		$sm     = $sm ? $sm : array( 'batches' => $uuids );
		$undone = 0;
		foreach ( $uuids as $uuid ) {
			$n = AITP_Sitemap::undo( (string) $uuid );
			$undone += is_wp_error( $n ) ? 0 : (int) $n;
		}
		$sm['state']  = 'undone';
		$sm['undone'] = $undone + ( isset( $sm['undone'] ) ? (int) $sm['undone'] : 0 ); // Rows that had to wait come in a second round.
		AITP_Audit::tag_batch( (int) $batch, array( 'sitemap' => $sm ) );
	}

	/** Daily: drop old list entries, look at hand-started batches. */
	public static function daily() {
		$old = array();
		foreach ( AITP_Tasks::first( self::JOB, 2000, true ) as $id => $e ) {
			if ( ! is_array( $e ) || (int) ( isset( $e['time'] ) ? $e['time'] : 0 ) < time() - self::KEEP_DAYS * DAY_IN_SECONDS ) {
				$old[] = (int) $id;
			}
		}
		if ( $old ) {
			AITP_Tasks::remove( $old );
		}
		self::sweep();
	}

	/** With the queue's tick, at most every five minutes. */
	public static function sweep_soon() {
		if ( ! self::on() || get_transient( 'aitp_sm_sweep' ) ) {
			return;
		}
		set_transient( 'aitp_sm_sweep', 1, 5 * MINUTE_IN_SECONDS );
		self::sweep();
	}

	/**
	 * Hand-started batches whose pages were all visited again: check and record them.
	 *
	 * @param int $limit Batches per call.
	 * @return int Batches handled.
	 */
	public static function sweep( $limit = 3 ) {
		if ( ! self::on() ) {
			return 0;
		}
		$n = 0;
		foreach ( AITP_Batches::all( time() - self::SWEEP_DAYS * DAY_IN_SECONDS, 40, 0 ) as $id => $info ) {
			if ( ! is_array( $info ) || isset( $info['sitemap'] ) || ! empty( $info['auto'] ) || ! empty( $info['rolled_back'] ) || ( isset( $info['state'] ) && $info['state'] !== 'done' ) ) {
				continue;
			}
			$urls = ! empty( $info['urls'] ) ? (array) $info['urls'] : array();
			if ( ! AITP_Sitemap_Feed_Logic::visited( $urls, self::queue_entries( $urls ), (int) $info['time'] ) ) {
				continue;
			}
			self::feed( (int) $id );
			if ( ++$n >= $limit ) {
				break;
			}
		}
		return $n;
	}

	/**
	 * @param array $urls Each url, lang.
	 * @return array Queue entries: url, lang, status, last_visit_at.
	 */
	private static function queue_entries( array $urls ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $urls, 100 ) as $chunk ) {
			$or = array();
			foreach ( $chunk as $u ) {
				if ( ! empty( $u['url'] ) && ! empty( $u['lang'] ) ) {
					$or[] = $wpdb->prepare( '(url = %s AND lang = %s)', (string) $u['url'], (string) $u['lang'] );
				}
			}
			if ( $or ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$out = array_merge( $out, (array) $wpdb->get_results( 'SELECT url, lang, status, last_visit_at FROM ' . AITP_Schema::table( 'queue' ) . ' WHERE ' . implode( ' OR ', $or ), ARRAY_A ) );
			}
		}
		return $out;
	}

	/** @param int $batch Batch whose waiting pages are dropped. */
	private static function forget( $batch ) {
		$ids = array();
		foreach ( AITP_Tasks::first( self::JOB, 5000, true ) as $id => $e ) {
			if ( ! is_array( $e ) || (int) ( isset( $e['batch'] ) ? $e['batch'] : 0 ) === (int) $batch ) {
				$ids[] = (int) $id;
			}
		}
		if ( $ids ) {
			AITP_Tasks::remove( $ids );
		}
	}

	/**
	 * Check a repair batch and record the pages whose own text changed.
	 *
	 * @param int $batch Batch id.
	 * @return array{state:string,saved:int,repeat:int,older:int,failed:int,same:int,pages:int,batches:string[],time:int}
	 *         state: recorded | nothing (no page to record) | failed (none could be recorded)
	 *         | inactive (sitemap sync is not running) | rolled_back | unknown (no such batch).
	 */
	public static function feed( $batch ) {
		$batch = (int) $batch;
		$out   = array( 'state' => 'inactive', 'saved' => 0, 'repeat' => 0, 'older' => 0, 'failed' => 0, 'same' => 0, 'pages' => 0, 'batches' => array(), 'time' => time() );
		if ( ! AITP_Sitemap::owner() ) {
			return $out;
		}
		$info = AITP_Batches::get( $batch );
		if ( ! is_array( $info ) ) {
			$out['state'] = 'unknown';
			return $out;
		}
		if ( ! empty( $info['rolled_back'] ) ) {
			$out['state'] = 'rolled_back';
			return $out;
		}
		$prev = isset( $info['sitemap'] ) && is_array( $info['sitemap'] ) ? $info['sitemap'] : array();
		// A second try keeps the time of the first check: that is when the text was seen to be right.
		$out['time']    = ! empty( $prev['time'] ) ? (int) $prev['time'] : time();
		$out['batches'] = ! empty( $prev['batches'] ) ? array_values( (array) $prev['batches'] ) : array();
		try {
			$data    = AITP_Audit::batch_changes( $batch );
			$plan    = AITP_Sitemap_Feed_Logic::records( $data['changes'], AITP_Sitemap_Feed_Logic::evidence( $batch ), $out['time'] );
			$failed  = array();
			$rows    = $plan['rows'];
			$routes  = array();
			$hash_of = array();
			foreach ( $rows as $i => $r ) {
				$hash_of[ $i ] = hash( 'sha256', (string) AITP_Sitemap_Logic::url( $r['url'] ) );
			}
			if ( $rows ) {
				$routes = AITP_Sitemap::store()->routes_of( array_values( array_unique( $hash_of ) ) );
			}
			foreach ( $rows as $i => $r ) {
				$found = isset( $routes[ $hash_of[ $i ] ] ) ? $routes[ $hash_of[ $i ] ] : array();
				if ( count( $found ) !== 1 || $found[0]['lang'] !== AITP_Sitemap_Logic::locale( $r['language'] ) ) {
					$failed[] = array( 'url' => $r['url'], 'lang' => $r['language'], 'reason' => 'no_route' );
					unset( $rows[ $i ] );
				}
			}
			foreach ( array_chunk( array_values( $rows ), AITP_Sitemap_Logic::LIMIT ) as $chunk ) {
				// A row the records refuse (two texts on one day, …) is set aside; the others go in together.
				for ( $guard = 0; $chunk && $guard <= AITP_Sitemap_Logic::LIMIT; $guard++ ) {
					$res = AITP_Sitemap::record( $chunk, 'auto:' . $batch );
					if ( ! is_wp_error( $res ) ) {
						$out['saved']  += (int) $res['saved'];
						$out['repeat'] += (int) $res['repeat'];
						$out['older']  += (int) $res['older'];
						if ( $res['batch'] !== '' ) {
							$out['batches'][] = $res['batch'];
						}
						break;
					}
					$d    = (array) $res->get_error_data();
					$line = isset( $d['line'] ) ? (int) $d['line'] - 2 : -1;
					if ( $res->get_error_code() !== 'aitp_sitemap_invalid' || ! isset( $chunk[ $line ] ) ) {
						foreach ( $chunk as $r ) {
							$failed[] = array( 'url' => $r['url'], 'lang' => $r['language'], 'reason' => isset( $d['reason'] ) ? (string) $d['reason'] : 'db_write' );
						}
						break;
					}
					$failed[] = array( 'url' => $chunk[ $line ]['url'], 'lang' => $chunk[ $line ]['language'], 'reason' => (string) $d['reason'] );
					unset( $chunk[ $line ] );
					$chunk = array_values( $chunk );
				}
			}
			foreach ( $plan['skipped'] as $s ) {
				$out['same'] += $s['reason'] === 'same_text' ? 1 : 0;
			}
			$out['pages']  = count( $plan['rows'] );
			$out['failed'] = count( $failed );
			$out['state']  = $out['saved'] || $out['repeat'] || $out['older'] ? 'recorded' : ( $failed ? 'failed' : 'nothing' );
			self::forget( $batch );
			if ( $failed ) {
				$now = time();
				foreach ( $failed as $k => $f ) {
					$failed[ $k ] += array( 'batch' => $batch, 'time' => $now );
				}
				AITP_Tasks::add(
					self::JOB,
					$failed,
					function ( $f ) {
						return $f['batch'] . '|' . $f['lang'] . '|' . $f['url'];
					}
				);
			}
		} catch ( Throwable $e ) {
			$out['state'] = 'failed';
			$out['error'] = $e instanceof AITP_Sitemap_Failure ? $e->reason : get_class( $e );
			AITP_Sitemap::log( 'error', 'sitemap_feed', array( 'batch' => $batch, 'error' => $out['error'] ) );
		}
		$out['batches'] = array_values( array_unique( $out['batches'] ) );
		AITP_Audit::tag_batch( $batch, array( 'sitemap' => $out ) );
		AITP_Sitemap::log( 'info', 'sitemap_feed', array( 'batch' => $batch ) + array_diff_key( $out, array( 'batches' => 1 ) ) );
		return $out;
	}

	/**
	 * @param int $limit Entries.
	 * @return array<int,array{url:string,lang:string,reason:string,batch:int,time:int}> Pages that could not be recorded.
	 */
	public static function pending( $limit = 100 ) {
		$out = array();
		foreach ( AITP_Tasks::first( self::JOB, (int) $limit, true ) as $id => $e ) {
			if ( is_array( $e ) && isset( $e['url'], $e['lang'], $e['reason'], $e['batch'] ) ) {
				$out[ (int) $id ] = $e;
			}
		}
		return $out;
	}

	/** @return int Pages that could not be recorded. */
	public static function pending_count() {
		return AITP_Tasks::count( self::JOB );
	}

	/**
	 * Try the pages that could not be recorded again (their batches are checked again).
	 *
	 * @return array{batches:int,saved:int,left:int}
	 */
	public static function retry() {
		$batches = array();
		foreach ( self::pending( 5000 ) as $e ) {
			$batches[ (int) $e['batch'] ] = true;
		}
		$saved = 0;
		foreach ( array_slice( array_keys( $batches ), 0, 20 ) as $b ) {
			$r      = self::feed( $b );
			$saved += (int) $r['saved'];
		}
		return array( 'batches' => count( $batches ), 'saved' => $saved, 'left' => self::pending_count() );
	}

	/**
	 * A reason in words.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason_text( $reason ) {
		switch ( $reason ) {
			case 'no_route':
				return __( 'not among the translated addresses found in the sitemaps: read the sitemaps again, or the page is not in the sitemap at all', 'ai-translator-for-translatepress' );
			case 'same_day':
				return __( 'another text is already recorded for this address on the same UTC day, known to the day only; record this one by hand if it came last', 'ai-translator-for-translatepress' );
			case 'same_time':
				return __( 'a record with the same time but another text already exists', 'ai-translator-for-translatepress' );
			default:
				return __( 'the record could not be saved; try again', 'ai-translator-for-translatepress' );
		}
	}
}

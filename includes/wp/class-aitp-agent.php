<?php
/**
 * "Let my own AI do it" (0.8.0): the site's side of the work. Hands out packs of texts to the
 * owner's own AI tool, judges what comes back, saves it with a backup, and undoes it all.
 * The rules are in AITP_Agent_Logic, the address the tool calls is in AITP_Agent_Api.
 *
 * What is out for translation and what was given up on are rows of the task list (jobs "agent"
 * and "agent_no", unique per text), so two tools never get the same text. Everything saved goes
 * through the backup table and the batch records of the repairs: a run is undone batch by batch
 * with AITP_Audit::rollback(). No table of its own.
 *
 * One request at a time works on the run (lock aitp_agent_lock); translations are written
 * under the write lock all repairs share.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Agent {

	const OPTION = 'aitp_agent';       // The run: phase, counters, cursors, batches.
	const KEYS   = 'aitp_agent_keys';  // Connected tools (hashes of their keys).
	const OLD    = 'aitp_agent_old';   // Hashes of keys that were valid once.
	const TODO   = 'aitp_agent_todo';  // Count of texts without a translation.
	const TODO_V = 3;                  // Counted anew when what counts has changed (2: without old Chinese page titles; 3: without dates written for programs).
	const BADKEY = 'aitp_agent_badkey'; // Transient: when a tool last came with a key that is not valid any more.
	const LOCK   = 'aitp_agent_lock';
	const COUNT  = 'aitp_agent_count'; // Lock of the counting.
	const CRON   = 'aitp_agent_purge';

	const JOB    = 'agent';    // Texts handed out, or waiting to be handed out again.
	const JOB_NO = 'agent_no'; // Texts that stay as they are in this run: no work for an AI, or it tried in vain (the owner may let it try again).

	const CLAIM         = 1800;  // Seconds until a text that was not handed in is free again.
	const LOST          = 4;     // Times a text may be left behind by sessions that ended before it is left for a person.
	const BATCH_SECONDS = 21600; // A backup batch is closed after this time, so that a part can be undone.
	const PURGE_EVERY   = 1800;  // While the AI works, the page cache is cleared at most this often.
	const SEARCH        = 8;     // Seconds one call may look for texts.
	const PACKS_OUT     = 20;    // Packs one tool may have in hand (it may translate several side by side).
	const TRY_ITEMS     = 3;     // Texts of a pack as long as it is not known whether the database takes translations again. As many in a row that it does not take stop the run.
	const STUCK         = 600;   // Seconds an undo tries to put the rest of a batch back that the database does not take.
	const SHORT_LOT     = 300;   // 0.8.5: rows read at a time when all short texts are looked at.

	/** Register the background step: what is left to do when no AI and no page of the owner comes any more. */
	public static function boot() {
		add_action( self::CRON, array( __CLASS__, 'purge_tick' ) );
	}

	/** @return bool Whether the owner allows it at all (settings page). */
	public static function enabled() {
		return ! empty( AITP_Settings::get()['own_ai'] );
	}

	/** @return bool Whether tools may call: allowed, and at least one is connected (or the database does not tell: the call will say so). */
	public static function on() {
		return self::enabled() && ( self::keys() || self::$blind );
	}

	/* -------------------------------------------------------------------------------------
	 * State.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @var bool While the run is worked on, a read the database does not answer is an error
	 *           (AITP_Db_Error). It looks like "nothing there" otherwise: the run would be forgotten,
	 *           a text handed out twice, a list taken for finished. What only shows something may miss it.
	 */
	private static $sure = false;

	/** @var bool The last read of an option was not answered. */
	private static $blind = false;

	/**
	 * An option as the database has it: another request may have written since, and WordPress would
	 * remember one that could not be read as one that does not exist.
	 *
	 * @param string $name Option.
	 * @return array Empty when there is none.
	 */
	private static function stored( $name ) {
		global $wpdb;
		wp_cache_delete( $name, 'options' );
		$raw         = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$blind = (string) $wpdb->last_error !== '';
		if ( self::$sure ) {
			AITP_Db_Error::check();
		}
		$v = $raw === null ? null : maybe_unserialize( $raw );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * @param string $name  Option.
	 * @param array  $value Value.
	 * @return bool Whether the database took it.
	 */
	private static function store( $name, array $value ) {
		global $wpdb;
		wp_cache_delete( $name, 'options' ); // Compared with what is there now: what is equal is not written.
		// Once it is written, an error is one of another plugin that heard of it.
		return update_option( $name, $value, false ) || (string) $wpdb->last_error === '';
	}

	/**
	 * Read something for sure, outside the lock.
	 *
	 * @param callable $fn What to read.
	 * @return mixed Its result; null when the database did not answer.
	 */
	private static function surely( $fn ) {
		$was        = self::$sure;
		self::$sure = true;
		try {
			return call_user_func( $fn );
		} catch ( AITP_Db_Error $e ) {
			return null;
		} finally {
			self::$sure = $was;
		}
	}

	/** @return array */
	public static function state() {
		return array_merge( self::fresh(), self::stored( self::OPTION ) );
	}

	/** @return bool Whether the state can be read now: a card without it would show that nothing was ever done. */
	public static function readable() {
		return null !== self::surely( array( __CLASS__, 'state' ) );
	}

	/** @return array */
	private static function fresh() {
		return array(
			'phase'      => '',      // '' | trial | look | rest | paused | limit | stopped | done | undoing | undone.
			'halt'       => '',      // Why it is "stopped" ('' = too many refused texts): not_saved.
			'weak'       => 0,       // It was, and no translation could be saved since: only a few texts at a time.
			'trusted'    => 0,       // The owner looked at the first texts and went on.
			'run'        => 0,       // When the run began (Unix time).
			'ended'      => 0,
			'limit'      => 0,       // Texts per go (0 = no limit), and those of this go.
			'leg'        => 0,
			'fixed'      => 0,       // Wrong translations replaced.
			'added'      => 0,       // Texts translated that had no translation.
			'rule'       => 0,       // Repaired by rule, without the AI.
			'copied'     => 0,       // Of "added": those that took the translation of the same text in another spelling, without the AI.
			'copy_again' => 0,       // Times in a row such a translation did not get into the table.
			'of'         => array(), // Batch => how much of these it holds (add()).
			'back'       => 0,       // Times a translation was sent back.
			'gave_up'    => 0,       // Texts left for a person.
			'bad'        => 0,       // Packs in a row with too many refused texts.
			'poor'       => 0,       // Refused texts in packs too small to tell (AITP_Agent_Logic::tally()).
			'day'        => array( 'd' => '', 'n' => 0 ),
			'batch'      => 0,       // Backup batch being filled, its rows; all batches of the run.
			'batch_n'    => 0,
			'rule_batch' => 0,
			'batches'    => array(),
			'rules'      => array(), // Those of the batches that hold repairs by rule.
			'lang'       => '',      // Language of the last pack.
			'cur'        => array(), // Language => [at: go on below this row id (0 = from the top), hit: texts found in this pass].
			'fin'        => array(), // Language => when a whole pass found nothing.
			'low'        => array(), // Language => wrong translations of rows from this one up were looked at (trial only).
			'review'     => 0,       // 0.8.4, the owner's switch: the AI also looks at translations the check is not sure about.
			'seen'       => 0,       // Of those: the AI found the translation right, nothing was changed.
			'rlow'       => array(), // Language => such findings of rows from this one up were looked at.
			'short'      => 0,       // 0.8.5, the owner's switch: the AI looks at every short text by a machine once (take_short()).
			'slow'       => array(), // Language => rows from this one up were read for that.
			'sfin'       => array(), // Language => all of its rows were.
			'short_n'    => 0,       // Rows to read for it when it was switched on (0: not counted), and those read so far.
			'short_p'    => 0,
			'short_end'  => 0,       // When all languages were through.
			'twin'       => 0,       // 0.8.5, of "fixed": rows that took the translation of another row of the same text, without the AI.
			'off'        => array(), // Language => texts taken off the list of those without a translation, ever.
			'last'       => 0,       // When a tool last asked for or handed in texts (0: the card waits for a new one).
			'act'        => 0,       // The same, of the tools connected before the new one.
			'tool'       => '',      // Which tool got or handed in the last pack.
			'by'         => 0,       // Who connected a tool last.
			'went'       => 0,       // The owner said go on, and no tool has come since.
			'want'       => array(), // Key id => [language, work] the user of that tool asked for.
			'feed'       => array(), // Finished batches the sitemap records do not know yet.
			'recent'     => array(), // Packs handed in: id => [n: saved, next: pack given with the answer].
			'dirty'      => 0,       // Translations saved since the page cache was cleared.
			'purged'     => 0,
			'undo'       => null,    // left (batches), restored, stuck, idle, later (given up for now); at the end what became of the texts (outcome()).
		);
	}

	/**
	 * @param array $s    State.
	 * @param bool  $must Nothing may go on without it: a batch nobody knows of could not be undone.
	 * @return bool Whether the database took it.
	 * @throws AITP_Db_Error With $must, when it did not.
	 */
	private static function save( array $s, $must = false ) {
		global $wpdb;
		$ok = self::store( self::OPTION, $s );
		if ( ! $ok && $must ) {
			throw new AITP_Db_Error( (string) $wpdb->last_error );
		}
		return $ok;
	}

	/**
	 * Run something alone.
	 *
	 * @param callable $fn   What to do.
	 * @param int      $wait Seconds to wait for another request.
	 * @return mixed Its result; null when another request was still at work, or the database did not answer.
	 */
	private static function locked( $fn, $wait = 15 ) {
		static $hooked = false;
		$end = microtime( true ) + $wait;
		while ( ! AITP_Lock::acquire( self::LOCK, 120, 'agent' ) ) {
			if ( microtime( true ) >= $end ) {
				return null;
			}
			usleep( 200000 );
		}
		if ( ! $hooked ) {
			$hooked = true;
			register_shutdown_function( array( 'AITP_Lock', 'release' ), self::LOCK ); // Also after a fatal error.
		}
		try {
			ignore_user_abort( true );
			self::$sure = true;
			AITP_Audit::tables( true ); // Remembered: from here on "no such table" is the truth.
			return call_user_func( $fn );
		} catch ( AITP_Db_Error $e ) {
			( new AITP_WP_Log() )->log( 'error', 'agent_database', array( 'error' => $e->getMessage() ) );
			return null;
		} finally {
			self::$sure = false;
			AITP_Lock::release( self::LOCK );
		}
	}

	/**
	 * A request that died (a fatal error, the server's time limit) may have saved translations it
	 * could not count any more. Each has its backup: what the open batch holds beyond the last count
	 * is counted now. Inside the lock.
	 *
	 * @param array $s State (to be saved by the caller).
	 */
	private static function settle( array &$s ) {
		global $wpdb;
		if ( ! $s['batch'] || AITP_Audit::out_of_reach() !== '' ) {
			return;
		}
		$more = (int) self::rows_in( (int) $s['batch'] ) - (int) $s['batch_n'];
		AITP_Db_Error::check();
		if ( $more < 1 ) {
			return;
		}
		$repair = AITP_Schema::table( 'repair' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$last = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, lang, row_id, finding_id, translated, status FROM $repair WHERE batch = %d ORDER BY id DESC LIMIT %d", (int) $s['batch'], $more ), ARRAY_A );
		AITP_Db_Error::check();
		$by   = array();
		$rows = array();
		foreach ( $last as $b ) {
			$by[ (string) $b['lang'] ][] = $b;
		}
		foreach ( $by as $lang => $list ) { // Read all before anything is noted.
			$t             = $lang !== '' ? AITP_Audit::table_for( 'dictionary', $lang ) : null;
			$rows[ $lang ] = $t ? AITP_Audit::rows( $t, wp_list_pluck( $list, 'row_id' ), true ) : array();
		}
		$n = 0;
		foreach ( $by as $lang => $list ) {
			foreach ( $list as $b ) {
				$r = isset( $rows[ $lang ][ (int) $b['row_id'] ] ) ? $rows[ $lang ][ (int) $b['row_id'] ] : null;
				if ( ! (int) $b['row_id'] || ( $r && $r['translated'] === $b['translated'] && (int) $r['status'] === (int) $b['status'] ) ) {
					$wpdb->delete( $repair, array( 'id' => (int) $b['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The text was backed up, but not changed any more.
					continue;
				}
				self::add( $s, (int) $b['finding_id'] ? 'fixed' : 'added', 1, (int) $s['batch'] );
				$n++;
			}
		}
		$s['batch_n'] += $n;
		self::did( $s, $n );
		self::stops( $s );
	}

	/**
	 * @param int $batch Batch.
	 * @return int|null Backups in it; null when the database does not answer.
	 */
	private static function rows_in( $batch ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'repair' ) . ' WHERE batch = %d', (int) $batch ) );
		return $n === null ? null : (int) $n;
	}

	/**
	 * Count what a batch holds: for the card, and to take it off again should the batch be rolled back.
	 *
	 * @param array  $s     State.
	 * @param string $what  fixed | added | rule.
	 * @param int    $n     How many.
	 * @param int    $batch Batch.
	 */
	private static function add( array &$s, $what, $n, $batch ) {
		if ( $n ) {
			$s[ $what ]                 += $n;
			$s['of'][ $batch ][ $what ] = $n + ( isset( $s['of'][ $batch ][ $what ] ) ? $s['of'][ $batch ][ $what ] : 0 );
		}
	}

	/**
	 * Take off what batches of this run held before they were rolled back. Their backups tell, not the
	 * rollback: it may have died half way.
	 *
	 * @param array $s State.
	 * @return bool Whether anything was taken off.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function recount( array &$s ) {
		global $wpdb;
		$of = self::of_run( $s );
		if ( $of === '' ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( 'SELECT batch, SUM(finding_id = 0) AS added, SUM(finding_id > 0) AS found FROM ' . AITP_Schema::table( 'repair' ) . " WHERE $of AND restored = '' GROUP BY batch", ARRAY_A );
		AITP_Db_Error::check();
		$left = array();
		foreach ( $rows as $r ) {
			$left[ (int) $r['batch'] ] = $r;
		}
		$less = false;
		foreach ( $s['of'] as $batch => $has ) {
			foreach ( $has as $what => $n ) {
				// "copied" is part of "added": no more of them than are left of those.
				$now = isset( $left[ (int) $batch ] ) ? (int) $left[ (int) $batch ][ $what === 'added' || $what === 'copied' ? 'added' : 'found' ] : 0;
				if ( $now < $n ) {
					self::add( $s, $what, $now - $n, (int) $batch );
					$less = true;
				}
			}
		}
		return $less;
	}

	/**
	 * Count texts the AI did.
	 *
	 * @param array $s State.
	 * @param int   $n How many.
	 */
	private static function did( array &$s, $n ) {
		if ( $n ) {
			$today      = wp_date( 'Y-m-d' );
			$s['leg']  += $n;
			$s['day']   = array( 'd' => $today, 'n' => $n + ( $s['day']['d'] === $today ? (int) $s['day']['n'] : 0 ) );
			$s['dirty'] = 1;
		}
	}

	/**
	 * Stop at the end of the trial and at the limit.
	 *
	 * @param array $s State.
	 */
	private static function stops( array &$s ) {
		if ( $s['phase'] === 'trial' && self::trial_left( $s ) <= 0 ) {
			$s['phase'] = 'look';
			self::close_batch( $s );
		} elseif ( in_array( $s['phase'], array( 'trial', 'rest' ), true ) && $s['limit'] && $s['leg'] >= $s['limit'] ) {
			$s['phase'] = 'limit';
			self::close_batch( $s );
		}
	}

	/**
	 * Begin a run: counters, cursors and the list of given-up texts start anew.
	 *
	 * @param array $s State.
	 * @return array
	 */
	private static function new_run( array $s ) {
		AITP_Tasks::clear( self::JOB );
		AITP_Tasks::clear( self::JOB_NO );
		delete_option( self::TODO ); // What was given up on counts again.
		$keep = array_intersect_key( $s, array_flip( array( 'trusted', 'limit', 'review', 'short', 'slow', 'sfin', 'short_n', 'short_p', 'short_end', 'off', 'last', 'act', 'tool', 'by', 'want', 'feed', 'dirty', 'purged' ) ) );
		$n    = array_merge( self::fresh(), $keep );
		$n['phase'] = $n['trusted'] ? 'rest' : 'trial';
		$n['run']   = time();
		return $n;
	}

	/**
	 * 0.8.4: whether the AI also looks at translations the check is not sure about.
	 *
	 * @param bool $on The owner's choice.
	 * @return bool Whether it was saved.
	 */
	public static function set_review( $on ) {
		return true === self::locked(
			function () use ( $on ) {
				$s           = self::state();
				$s['review'] = $on ? 1 : 0;
				$s['rlow']   = array();
				if ( ! $on && ! empty( $s['short'] ) ) {
					$s['short'] = 0; // Looking at all short texts is a part of it.
					AITP_Audit::drop_short();
				}
				return self::save( $s );
			}
		);
	}

	/**
	 * 0.8.5: whether the AI looks at every short text (headings, buttons, labels) once, also those
	 * no rule doubts. Switching it on starts from the newest text again; what the AI found right
	 * before is on the accepted list and is not read twice.
	 *
	 * @param bool $on The owner's choice.
	 * @return bool Whether it was saved.
	 */
	public static function set_short( $on ) {
		return true === self::locked(
			function () use ( $on ) {
				$s = self::state();
				if ( ! $on ) {
					$s['short'] = 0;
					AITP_Audit::drop_short();
					return self::save( $s );
				}
				$n = 0;
				try {
					$end = microtime( true ) + 8;
					foreach ( AITP_Audit::tables( true ) as $t ) {
						if ( $t['kind'] !== 'dictionary' ) {
							continue;
						}
						if ( microtime( true ) > $end ) {
							$n = 0; // Too large a site to count here: the card names no number.
							break;
						}
						$n += AITP_Audit::short_count( $t );
					}
				} catch ( AITP_Db_Error $e ) {
					$n = 0;
				}
				$s = array( 'short' => 1, 'review' => 1, 'slow' => array(), 'sfin' => array(), 'short_n' => $n, 'short_p' => 0, 'short_end' => 0, 'rlow' => array() ) + $s;
				return self::save( $s );
			}
		);
	}

	/**
	 * 0.8.5: the texts the AI tried in vain (no translation that passed the checks after several
	 * tries, no answer, not saved) are handed out once more. What is no work for an AI stays aside.
	 *
	 * @return bool Whether it was saved.
	 */
	public static function retry() {
		return true === self::locked(
			function () {
				$s   = self::state();
				$ids = array();
				foreach ( AITP_Tasks::first( self::JOB_NO, 100000, true ) as $id => $c ) {
					if ( is_array( $c ) && ! empty( $c['tried'] ) ) {
						$ids[] = (int) $id;
					}
				}
				foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
					AITP_Tasks::remove( $chunk );
				}
				delete_option( self::TODO ); // Those without a translation count again.
				$s['gave_up'] = 0;
				self::from_the_top( $s );
				return self::save( $s );
			}
		);
	}

	/** @return int 0.8.5: texts set aside because they are no work for an AI (very long, data, code the site cannot store). */
	public static function not_for_ai( array $s ) {
		return max( 0, AITP_Tasks::count( self::JOB_NO ) - (int) $s['gave_up'] );
	}

	/** @return int Rows changed in this run. */
	public static function changed( array $s ) {
		return (int) $s['fixed'] + (int) $s['added'] + (int) $s['rule'];
	}

	/** @return string What the card shows (AITP_Agent_Logic::stage(), or undoing). */
	public static function stage() {
		$s = self::state();
		if ( $s['phase'] === 'undoing' ) {
			return 'undoing';
		}
		// A batch counts as "done" too: a request that died may have changed something before it was noted.
		return AITP_Agent_Logic::stage( array( 'keys' => count( self::keys() ), 'phase' => $s['phase'], 'last' => (int) $s['last'], 'went' => ! empty( $s['went'] ), 'now' => time(), 'done' => self::changed( $s ) + count( $s['batches'] ) ) );
	}

	/** @return bool Whether an AI is at work now: the site's own repair does not start then. */
	public static function busy() {
		if ( ! self::enabled() ) {
			return false;
		}
		$s = self::state();
		if ( $s['phase'] === 'undoing' ) {
			return true;
		}
		// Not only what the card shows: while it waits for a new tool, another one may be at work.
		$last = max( (int) $s['last'], (int) $s['act'] );
		return in_array( $s['phase'], array( 'trial', 'rest' ), true ) && ! $s['went'] && self::keys() && time() - $last <= AITP_Agent_Logic::SILENT;
	}

	/* -------------------------------------------------------------------------------------
	 * Keys.
	 * ----------------------------------------------------------------------------------- */

	/** @return array[] Connected tools: id, hash, tool, client, made, used, by. Expired ones are left out. */
	public static function keys() {
		$now = time();
		return array_values(
			array_filter(
				self::stored( self::KEYS ),
				function ( $k ) use ( $now ) {
					return is_array( $k ) && isset( $k['id'], $k['hash'], $k['made'], $k['used'] ) && ! AITP_Agent_Logic::key_expired( $k, $now );
				}
			)
		);
	}

	/**
	 * Save the connected tools. Keys that are gone now are remembered: when a tool still comes with
	 * one, the card can say what is wrong.
	 *
	 * @param array[] $keys Entries.
	 * @return bool Whether the database took it.
	 */
	private static function save_keys( array $keys ) {
		$gone = array_diff( array_column( self::stored( self::KEYS ), 'hash' ), array_column( $keys, 'hash' ) );
		if ( $gone ) {
			self::store( self::OLD, array_slice( array_values( array_unique( array_merge( self::stored( self::OLD ), $gone ) ) ), -20 ) );
		}
		return self::store( self::KEYS, $keys );
	}

	/**
	 * What tools had taken that are not connected any more, and did not hand in, is free again.
	 *
	 * @param array   $s      State.
	 * @param array[] $keys   Tools connected now.
	 * @param array[] $claims claims(), read before the keys were changed: nothing may fail after that.
	 */
	private static function let_go( array &$s, array $keys, array $claims ) {
		$ids  = array_column( $keys, 'id' );
		$free = array();
		foreach ( $claims as $task => $c ) {
			if ( ! in_array( $c['k'], $ids, true ) ) {
				$free[] = $task;
			}
		}
		AITP_Tasks::remove( $free );
		$s['want'] = array_intersect_key( $s['want'], array_flip( $ids ) );
		$s['low']  = array();
	}

	/**
	 * Connect a tool: a new key. Connecting Codex or Claude Code again replaces its old key.
	 *
	 * @param string $tool codex | claude | other.
	 * @param int    $user Who connects it: the key stops working when this person may no longer manage the site.
	 * @return array{error:string}|array{key:string,name:string,url:string,configs:array} The key is shown once and not kept.
	 */
	public static function connect( $tool, $user ) {
		$tool = in_array( $tool, array( 'codex', 'claude' ), true ) ? $tool : 'other';
		if ( ! self::enabled() ) {
			return array( 'error' => 'off' );
		}
		$out = self::locked(
			function () use ( $tool, $user ) {
				// The same tool again: its old key goes. A tool without a name ("other", and the text to paste): only keys nobody ever came with go, else making the text a few times would fill the list.
				$keys = array_values( array_filter( self::keys(), function ( $k ) use ( $tool ) { return $tool === 'other' ? ( $k['tool'] !== 'other' || (int) $k['used'] > 0 ) : $k['tool'] !== $tool; } ) );
				if ( count( $keys ) >= AITP_Agent_Logic::KEYS ) {
					return array( 'error' => 'too_many' );
				}
				$key    = AITP_Agent_Logic::new_key();
				$keys[] = array( 'id' => bin2hex( random_bytes( 4 ) ), 'hash' => AITP_Agent_Logic::key_hash( $key ), 'tool' => $tool, 'client' => '', 'made' => time(), 'used' => 0, 'by' => (int) $user );
				$s = self::state();
				self::settle( $s );
				$claims = self::claims();
				if ( ! self::save_keys( $keys ) ) {
					return null;
				}
				delete_transient( self::BADKEY );
				self::let_go( $s, $keys, $claims );
				if ( in_array( $s['phase'], array( '', 'undone' ), true ) ) {
					$s = self::new_run( $s );
				}
				$s['act']  = count( $keys ) > 1 ? max( (int) $s['act'], (int) $s['last'] ) : 0;
				$s['last'] = 0; // The card waits for the new tool.
				$s['by']   = (int) $user;
				self::save( $s );
				return array( 'key' => $key );
			}
		);
		if ( ! is_array( $out ) ) {
			return array( 'error' => 'busy' );
		}
		if ( isset( $out['key'] ) ) {
			$out['name']    = self::server_name();
			$out['url']     = AITP_Agent_Api::url();
			$out['configs'] = AITP_Agent_Logic::configs( $out['name'], $out['url'], $out['key'] );
			( new AITP_WP_Log() )->log( 'notice', 'agent_connect', array( 'tool' => $tool ) );
		}
		return $out;
	}

	/**
	 * The text the owner pastes to the own AI: with it the AI connects by itself (0.8.4).
	 * First way: no settings at all, the AI sends the requests from its terminal. Second way, when it
	 * cannot send web requests: it adds the site to its own settings and is started again.
	 * Written for the AI, in the language of the owner, so that it answers in that language.
	 *
	 * @param array $c AITP_Agent::connect().
	 * @return string
	 */
	public static function paste_text( array $c ) {
		$t = array(
			__( 'Please translate my website for me. The website hands out the texts and checks your translations itself; you only fetch them, translate them yourself and hand them in. Nothing has to be installed.', 'ai-translator-for-translatepress' ),
			'',
			// 0.8.6: which model to work with. An AI cannot always switch by itself, so it says where and goes on.
			__( 'Model and thinking depth: if you are ChatGPT or Codex, do this work with the newest GPT-Sol and thinking depth "high"; if you are Claude, with the newest Sonnet and thinking depth "high". If you are set to something else and can switch by yourself, switch first. If you cannot, tell me in one sentence where I choose it, and go on with the work without waiting for me.', 'ai-translator-for-translatepress' ),
			'',
			/* translators: %s: address of the website's interface */
			sprintf( __( 'Address: %s', 'ai-translator-for-translatepress' ), $c['url'] ),
			/* translators: %s: the key */
			sprintf( __( 'Key: %s', 'ai-translator-for-translatepress' ), $c['key'] ),
			__( '(Send the key with every request in the header "X-AITP-Key". Do not show it and do not pass it on.)', 'ai-translator-for-translatepress' ),
			'',
			__( 'How to work, from your terminal (JSON-RPC 2.0 over HTTP POST, header "Content-Type: application/json"):', 'ai-translator-for-translatepress' ),
			/* translators: keep the JSON as it is */
			__( '1. Say hello with {"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"<the name of the AI tool you are, for example Codex or Claude Code>","version":"1"}}} and read "instructions" in the answer: they say how the work goes.', 'ai-translator-for-translatepress' ),
			/* translators: keep the JSON as it is */
			__( '2. Ask for the tools with {"jsonrpc":"2.0","id":2,"method":"tools/list"}. You call one with {"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"next","arguments":{}}}; its answer is the JSON in result.content[0].text.', 'ai-translator-for-translatepress' ),
			__( '3. Go on, one pack after another, until the website says stop. Then tell me what it said.', 'ai-translator-for-translatepress' ),
			'',
			__( 'Make it easy for me: write one small helper that sends the request it finds in a file (so that quotes cannot break the command). Each time, first write the request into that file, then run the helper with a command of its own that is the same every time, so that I have to allow it only once. If you need my permission to reach the internet, ask me. The translating you do yourself, text by text. Use only this address; do not look around on my computer and do not change anything else.', 'ai-translator-for-translatepress' ),
			'',
			/* translators: %s: name of the connection, e.g. translate-example-com */
			sprintf( __( 'Only if you cannot send web requests at all: add the website to your own settings as an MCP server (over HTTP, name "%s", the same address and header), ask me to start you again, and then use its tools in the same way.', 'ai-translator-for-translatepress' ), $c['name'] ),
			__( 'Codex, at the end of ~/.codex/config.toml:', 'ai-translator-for-translatepress' ),
			$c['configs']['codex'],
			__( 'Claude Code, one command:', 'ai-translator-for-translatepress' ),
			$c['configs']['claude'],
		);
		return implode( "\n", $t );
	}

	/** @return string Name of this site in the tools. */
	public static function server_name() {
		$u = wp_parse_url( home_url( '/' ) );
		return AITP_Agent_Logic::server_name( ( isset( $u['host'] ) ? $u['host'] : '' ) . ( isset( $u['path'] ) ? $u['path'] : '' ) );
	}

	/**
	 * Disconnect a tool. What it had taken and not handed in is free again.
	 *
	 * @param string $id Key id ('' = all).
	 * @return bool
	 */
	public static function disconnect( $id = '' ) {
		return true === self::locked(
			function () use ( $id ) {
				$s = self::state();
				self::settle( $s );
				$claims = self::claims();
				$keys   = array_values( array_filter( self::keys(), function ( $k ) use ( $id ) { return $id !== '' && $k['id'] !== $id; } ) );
				if ( ! self::save_keys( $keys ) ) {
					return false;
				}
				self::let_go( $s, $keys, $claims );
				self::save( $s );
				( new AITP_WP_Log() )->log( 'notice', 'agent_disconnect', array( 'id' => $id ) );
				return true;
			}
		);
	}

	/**
	 * @param string $key Key of a request.
	 * @return array|null The connected tool; null when the key is wrong, or the person who made it may no longer manage the site.
	 */
	public static function auth( $key ) {
		$k = AITP_Agent_Logic::find_key( self::keys(), $key, time() );
		if ( $k && user_can( (int) $k['by'], 'manage_options' ) ) {
			return $k;
		}
		// The card says that a tool came with an old key. Not for any stranger who makes one up.
		if ( $key !== '' && ! get_transient( self::BADKEY ) && ( $k || in_array( AITP_Agent_Logic::key_hash( $key ), array_merge( self::stored( self::OLD ), array_column( self::stored( self::KEYS ), 'hash' ) ), true ) ) ) {
			set_transient( self::BADKEY, time(), HOUR_IN_SECONDS );
		}
		return null;
	}

	/**
	 * A tool introduced itself, or called. Inside the lock.
	 *
	 * @param string $id     Key id.
	 * @param string $client Name the tool gave of itself ('' = keep).
	 */
	private static function seen( $id, $client = '' ) {
		$keys = self::keys();
		$now  = time();
		foreach ( $keys as $i => $k ) {
			if ( $k['id'] === $id && ( $now - (int) $k['used'] >= 60 || ( $client !== '' && $client !== $k['client'] ) ) ) {
				$keys[ $i ]['used'] = $now;
				if ( $client !== '' ) {
					$keys[ $i ]['client'] = $client;
				}
				self::save_keys( $keys );
			}
		}
	}

	/**
	 * A tool with a valid key connected (it has not asked for anything yet).
	 *
	 * @param string $key    Key.
	 * @param string $client Its name.
	 */
	public static function hello( $key, $client ) {
		$k = $key !== '' && strpos( $client, 'aitp-selftest' ) !== 0 ? self::surely( function () use ( $key ) { return self::auth( $key ); } ) : null; // Not the test the home page makes.
		if ( $k ) {
			self::locked( function () use ( $k, $client ) { self::seen( $k['id'], $client ); }, 2 );
		}
	}

	/* -------------------------------------------------------------------------------------
	 * What the tools call.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param string $tool status | next | submit | release.
	 * @param array  $args Arguments.
	 * @param string $key  Key of the request.
	 * @return array Answer ("error" => true: the call failed).
	 */
	public static function call( $tool, array $args, $key ) {
		$busy = self::wait( 'The website is busy with another request, or its database did not answer. Make the same call again in half a minute.' );
		$k    = self::surely( function () use ( $key ) { return array( self::auth( $key ) ); } );
		if ( ! $k ) {
			return $busy; // A key that could not be looked up is not a wrong one.
		}
		$k = $k[0];
		if ( ! $k ) {
			return self::named( array( 'error' => true, 'stop' => true, 'say' => 'The key of this connection is not valid (any more). Tell the user: open the page "{page}" in the admin area of the website, connect this tool again there, and put the new settings in the place of the old ones.' ), (int) self::state()['by'] );
		}
		if ( $tool === 'status' ) {
			self::count_step( 6 ); // Not in the lock: other calls need not wait for it.
		}
		$out = self::locked(
			function () use ( $tool, $args, $k ) {
				self::$held = false;
				$s          = self::state();
				self::settle( $s );
				self::seen( $k['id'] );
				if ( $s['phase'] === 'stopped' && $s['halt'] !== '' && AITP_Audit::backup_error( 0, 1000 ) === '' ) {
					$s['phase'] = $s['trusted'] ? 'rest' : 'trial'; // The database takes entries again: nothing for the owner to decide.
					$s['halt']  = '';
				}
				if ( $tool === 'status' ) {
					self::save( $s );
					return self::status( $s );
				}
				$s['last'] = time();
				$s['went'] = 0;
				if ( $tool === 'release' ) {
					$out = self::release( isset( $args['pack'] ) && is_scalar( $args['pack'] ) ? (string) $args['pack'] : '' );
				} elseif ( $tool === 'submit' ) {
					$out = self::submit( $s, $k, $args );
				} else {
					$lang = isset( $args['language'] ) && is_string( $args['language'] ) ? trim( $args['language'] ) : '';
					$work = isset( $args['work'] ) && in_array( $args['work'], array( 'fix', 'new' ), true ) ? $args['work'] : '';
					if ( $lang !== '' && ! AITP_Audit::table_for( 'dictionary', $lang ) ) {
						$out = array( 'error' => true, 'say' => 'The website has no such language. Its codes: ' . implode( ', ', AITP_Queue::tp_languages() ) . '.' );
					} else {
						$s['want'][ $k['id'] ] = array( $lang, $work ); // Holds for the packs that come with "submit" too.
						$out                   = self::hand( $s, $k, microtime( true ) + self::SEARCH );
					}
				}
				self::save( $s );
				return $out;
			}
		);
		if ( ! is_array( $out ) ) {
			return self::jammed() ? self::named( array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'not_saved' ) ), (int) $k['by'] ) : $busy;
		}
		self::purge_if_due();
		return self::named( $out, (int) $k['by'] );
	}

	/**
	 * Not now, but soon. The AI itself counts how often it was told so: nobody pays for one that asks
	 * for ever.
	 *
	 * @param string $say What to do in a moment.
	 * @return array Answer.
	 */
	private static function wait( $say ) {
		return array( 'wait' => true, 'say' => $say . ' If the answer is this one ten times in a row, stop and tell the user.' );
	}

	/** @return bool Whether nobody holds the lock and it cannot be taken either: the database takes no entries. */
	private static function jammed() {
		if ( AITP_Lock::holder( self::LOCK )['until'] ) {
			return false;
		}
		if ( AITP_Lock::acquire( self::LOCK, 120, 'agent' ) ) {
			AITP_Lock::release( self::LOCK );
			return false;
		}
		return ! AITP_Lock::holder( self::LOCK )['until'];
	}

	/**
	 * What the AI passes on to the owner names the page and the button as the owner sees them.
	 *
	 * @param array $out Answer.
	 * @param int   $by  User who connected the tool.
	 * @return array
	 */
	private static function named( array $out, $by ) {
		if ( isset( $out['say'] ) && strpos( $out['say'], '{page}' ) !== false ) {
			AITP_Admin::owner_language( $by );
			$out['say'] = strtr( $out['say'], array( '{page}' => __( 'AI Translator', 'ai-translator-for-translatepress' ), '{go}' => __( 'Go on', 'ai-translator-for-translatepress' ) ) );
		}
		return $out;
	}

	/**
	 * @param array $s State.
	 * @return array
	 */
	private static function status( array $s ) {
		$todo  = self::todo( $s );
		$why   = self::gate( $s );
		$langs = array();
		foreach ( AITP_Queue::tp_languages() as $l ) {
			$langs[] = array( 'code' => $l, 'name' => AITP_Languages::info( $l )['name'], 'wrong' => isset( $todo['fix'][ $l ] ) ? $todo['fix'][ $l ] : 0, 'untranslated' => isset( $todo['new'][ $l ] ) ? $todo['new'][ $l ] : 0 );
		}
		$out = array( 'may_start' => $why === '', 'languages' => $langs, 'saved_so_far' => self::changed( $s ) );
		if ( $todo['review'] && ( $todo['unsure'] || $todo['short'] ) ) {
			// Else a tool that sees only zeros above tells the user there is nothing to do.
			$out['to_look_at'] = array( 'texts' => (int) $todo['unsure'] + (int) $todo['short'], 'say' => 'The user asked you to look at these translations as well: next brings them, each with the translation the website has in "current".' );
		}
		if ( $todo['counting'] ) {
			$out['still_counting'] = true;
		}
		if ( $why !== '' ) {
			return $out + array( 'stop' => true, 'say' => AITP_Agent_Logic::say( $why ) );
		}
		if ( self::is_over( $s ) ) {
			$s = array( 'fixed' => 0, 'added' => 0, 'leg' => 0 ) + $s;
		}
		$ahead = AITP_Agent_Logic::ahead( $s['trusted'] ? 0 : max( 1, self::trial_left( $s ) ), $s['limit'] ? max( 1, (int) $s['limit'] - (int) $s['leg'] ) : 0 );
		return $ahead === '' ? $out : $out + array( 'note' => $ahead );
	}

	/**
	 * More may come in after the end. Long after it that is a new run, so that "undo" means that one.
	 *
	 * @param array $s State.
	 * @return bool Whether the next text begins a new run.
	 */
	private static function is_over( array $s ) {
		return $s['phase'] === '' || ( $s['phase'] === 'done' && time() - (int) $s['ended'] > DAY_IN_SECONDS );
	}

	/**
	 * @param array $s State.
	 * @return int Texts left of the trial.
	 */
	private static function trial_left( array $s ) {
		return AITP_Agent_Logic::TRIAL - (int) $s['fixed'] - (int) $s['added'];
	}

	/**
	 * Why nothing is handed out now.
	 *
	 * @param array $s State.
	 * @return string '' = go on.
	 */
	private static function gate( array $s ) {
		if ( ! self::enabled() ) {
			return 'off';
		}
		if ( in_array( $s['phase'], array( 'look', 'paused', 'limit' ), true ) ) {
			return $s['phase'];
		}
		if ( $s['phase'] === 'stopped' ) {
			return $s['halt'] !== '' ? $s['halt'] : 'too_many';
		}
		if ( in_array( $s['phase'], array( 'undoing', 'undone' ), true ) ) {
			return 'undone';
		}
		if ( ! AITP_Queue::tp_languages() ) {
			return 'no_languages';
		}
		if ( ! AITP_Audit::tables() ) {
			return class_exists( 'TRP_Translate_Press' ) ? 'no_languages' : 'no_tp';
		}
		return AITP_Autofix::state()['status'] === 'running' ? 'repairing' : '';
	}

	/**
	 * Texts handed out, sent back, or left behind by a session that ended.
	 *
	 * @param string $pack Only this pack: also when it is late, as long as nobody else got its texts.
	 * @return array<int,array> Task id => data.
	 */
	private static function claims( $pack = '' ) {
		$out = array();
		$bad = array();
		$all = AITP_Tasks::first( self::JOB, 10000, true );
		AITP_Db_Error::check();
		foreach ( $all as $id => $c ) {
			if ( ! is_array( $c ) || ! isset( $c['p'], $c['l'], $c['r'], $c['u'], $c['k'] ) ) {
				$bad[] = $id;
			} elseif ( $pack === '' || $c['p'] === $pack ) {
				$out[ $id ] = $c;
			}
		}
		AITP_Tasks::remove( $bad );
		return $out;
	}

	/**
	 * @param array $c Claim.
	 * @return bool Whether a tool has it now: not sent back, and not out for too long.
	 */
	private static function is_out( array $c ) {
		return $c['p'] !== '' && (int) $c['u'] >= time();
	}

	/**
	 * What tools have in hand now.
	 *
	 * @param string $id Key id.
	 * @return array{texts:int,mine:array[],others:bool} texts: of all tools; mine: packs of this one, the oldest
	 *         first (pack => task id => data); others: whether another tool has some.
	 */
	private static function in_hand( $id ) {
		$out = array( 'texts' => 0, 'mine' => array(), 'others' => false );
		foreach ( self::claims() as $task => $c ) {
			if ( ! self::is_out( $c ) ) {
				continue;
			}
			$out['texts']++;
			if ( $c['k'] === $id ) {
				$out['mine'][ $c['p'] ][ $task ] = $c;
			} else {
				$out['others'] = true;
			}
		}
		return $out;
	}

	/**
	 * What waits to be handed out again, for one language: sent back, or left behind by a session
	 * that ended. A text left behind again and again may be what ends the sessions (an AI that
	 * refuses to go on, a text it cannot take): it must not hold up the others, so it waits until
	 * there is nothing else, comes in a small pack, and is left for a person in the end.
	 *
	 * @param array    $s     State.
	 * @param string[] $langs Languages, in turn.
	 * @param string   $work  fix | new | '' (both).
	 * @param int      $room  Texts at most.
	 * @param bool     $last  Those that were left behind repeatedly (else the others).
	 * @return array Language, items by row id.
	 */
	private static function waiting( array &$s, array $langs, $work, $room, $last ) {
		$by = array();
		$no = array();
		foreach ( self::claims() as $id => $c ) {
			if ( self::is_out( $c ) || ! in_array( $c['l'], $langs, true ) || ( $work !== '' && ( $work === 'fix' ) !== ( (int) $c['f'] > 0 ) ) ) {
				continue;
			}
			$c['z'] = ( isset( $c['z'] ) ? (int) $c['z'] : 0 ) + ( $c['p'] !== '' ? 1 : 0 );
			if ( $c['z'] >= self::LOST ) {
				$no[ $id ] = array( 'c' => 'no_answer', 'tried' => 1 ) + $c;
			} elseif ( $last === $c['z'] >= 2 ) {
				$by[ $c['l'] ][ $id ] = $c;
			}
		}
		if ( $no ) {
			self::give_up( $s, $no );
			self::save( $s );
		}
		foreach ( $langs as $l ) {
			$list = isset( $by[ $l ] ) ? self::reread( $s, $l, $by[ $l ] ) : array();
			if ( $list ) {
				$size = array_map( function ( $i ) { return strlen( $i['text'] ); }, array_values( $list ) );
				return array( $l, array_slice( $list, 0, AITP_Agent_Logic::fits( $size, $last ? min( $room, 5 ) : $room ), true ) );
			}
		}
		return array( '', array() );
	}

	/**
	 * Leave texts for a person: they are on the list of changes, and not handed out in this run.
	 *
	 * @param array $s    State.
	 * @param array $list Task id => data, with c (codes) and tried.
	 */
	private static function give_up( array &$s, array $list ) {
		AITP_Tasks::remove( array_keys( $list ) );
		AITP_Tasks::add( self::JOB_NO, $list, array( __CLASS__, 'task_key' ) );
		$s['gave_up'] += count( $list );
		self::off( $s, $list );
	}

	/**
	 * @param string $pack Pack.
	 * @return array
	 */
	private static function release( $pack ) {
		$list = $pack !== '' ? self::claims( $pack ) : array();
		foreach ( $list as $id => $c ) {
			AITP_Tasks::update( $id, array( 'u' => 0 ) + $c ); // As if it had been out for too long.
		}
		return array( 'given_back' => count( $list ), 'stop' => true, 'say' => 'The pack was given back. Nothing of it was saved.' );
	}

	/**
	 * Unique key of a text in the task list (the same expression as in not_in()).
	 *
	 * @param array $c Entry: l (language), r (row id).
	 * @return string
	 */
	public static function task_key( $c ) {
		return $c['l'] . '|' . (int) $c['r'];
	}

	/**
	 * What TranslatePress makes of a translation before it stores it, but for one thing: it also
	 * takes every "%20" out of addresses, which breaks them.
	 *
	 * @param string $s Translation.
	 * @return string
	 */
	public static function clean( $s ) {
		$s = trim( (string) preg_replace( '/<script\b[^>]*>(.*?)<\/script>/is', '', (string) $s ) );
		return function_exists( 'trp_wp_kses' ) ? (string) trp_wp_kses( $s ) : wp_kses_post( $s );
	}

	/**
	 * Why a text is not handed out ('' = it is).
	 *
	 * @param string $original Original as stored.
	 * @param string $text     As TranslatePress gives it to an engine.
	 * @param array  $ti       Language.
	 * @return string same | data | long | tags | tp | ''
	 */
	private static function unfit( $original, $text, array $ti ) {
		$why = AITP_Agent_Logic::needs_none( $text, $ti );
		if ( $why !== '' ) {
			return $why;
		}
		if ( AITP_Audit::tp_skips( $original ) ) {
			return 'tp';
		}
		// Tags, or parts of them, that a stored translation may not have (forms, drawings, onclick="…",
		// whatsapp: addresses): no translation of it could pass.
		return strpos( $text, '<' ) !== false && AITP_Markup::signatures( self::clean( $text ) ) !== AITP_Markup::signatures( $text ) ? 'tags' : '';
	}

	/** @return string The title templates of Yoast SEO, in one string: see AITP_Agent_Logic::is_old_title(). */
	private static function title_templates() {
		return implode( "\n", array_filter( (array) get_option( 'wpseo_titles', array() ), 'is_string' ) );
	}

	/** @return array The count of texts without a translation; one made by other rules counts as none. */
	private static function counted() {
		$c = self::stored( self::TODO );
		return isset( $c['v'] ) && (int) $c['v'] === self::TODO_V ? $c : array();
	}

	/* -------------------------------------------------------------------------------------
	 * Handing out.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * The next pack, or why there is none.
	 *
	 * @param array $s      State.
	 * @param array $k      Key entry. What its user asked for: want[id] = [language ('' = all in turn),
	 *                      fix | new | '' (wrong translations first, then what has none)].
	 * @param float $end    When the time for looking is up.
	 * @param bool  $finish The trial found nothing (more) for the AI: what needs no AI is done now.
	 * @return array
	 */
	private static function hand( array &$s, array $k, $end, $finish = false ) {
		global $wpdb;
		list( $only, $work ) = isset( $s['want'][ $k['id'] ] ) ? $s['want'][ $k['id'] ] : array( '', '' );
		if ( $s['phase'] === 'done' || $s['phase'] === '' ) {
			if ( self::is_over( $s ) ) {
				$s = self::new_run( $s );
			} else {
				$s['phase'] = $s['trusted'] ? 'rest' : 'trial';
			}
			self::from_the_top( $s );
		}
		self::stops( $s ); // The owner may have lowered the limit meanwhile.
		$why = self::gate( $s );
		if ( $why !== '' ) {
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( $why ) );
		}
		$rules = $finish || $s['phase'] !== 'trial'; // During the trial only what the owner is shown is changed.
		if ( $rules ) {
			self::by_rule( $s, 0 );
			if ( $s['phase'] === 'stopped' ) { // Something could not be saved just now.
				return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( self::gate( $s ) ) );
			}
		}
		// What is in hand counts as if it were done: several packs taken at once must not go past the trial or the limit.
		$has  = self::in_hand( $k['id'] );
		$room = $s['weak'] ? self::TRY_ITEMS : AITP_Agent_Logic::PACK_ITEMS;
		if ( $s['phase'] === 'trial' ) {
			$room = min( $room, AITP_Agent_Logic::TRIAL_ITEMS, self::trial_left( $s ) - $has['texts'] );
		}
		if ( $s['limit'] ) {
			$room = min( $room, (int) $s['limit'] - (int) $s['leg'] - $has['texts'] );
		}
		if ( $room < 1 || count( $has['mine'] ) >= self::PACKS_OUT || ( $s['weak'] && $has['mine'] ) ) {
			return self::once_more( $s, $has );
		}

		$t      = $only !== '' ? AITP_Audit::table_for( 'dictionary', $only ) : null; // Null: a language removed since.
		$langs  = $t ? array( $t['lang'] ) : self::turn( AITP_Queue::tp_languages(), $s['lang'] );
		$late   = false;
		// What was sent back or left behind goes first, filled up with more of the same language.
		list( $lang, $found ) = self::waiting( $s, $langs, $work, $room, false );
		$kinds = $work === '' ? array( 'fix', 'new' ) : array( $work );
		if ( ! empty( $s['review'] ) && $work !== 'new' && $rules ) {
			// Last: what is wrong for sure comes first. Not among the first texts the owner is shown: those are changes.
			$kinds[] = 'review';
			if ( ! empty( $s['short'] ) ) {
				$kinds[] = 'short'; // 0.8.5: then every short text, also those no rule doubts.
			}
		}
		foreach ( $kinds as $kind ) {
			foreach ( $found ? array( $lang ) : $langs as $l ) {
				if ( $found && $l !== $lang ) {
					continue;
				}
				$bytes = AITP_Agent_Logic::PACK_BYTES - array_sum( array_map( function ( $i ) { return strlen( $i['text'] ); }, $found ) );
				if ( count( $found ) >= $room || ( $found && $bytes < 200 ) ) {
					break 2;
				}
				if ( $kind === 'review' ) {
					$new = self::take_review( $s, $l, $room - count( $found ), $bytes, (bool) $found, $end, $late, true, $found );
				} elseif ( $kind === 'short' ) {
					$new = self::take_short( $s, $l, $room - count( $found ), $bytes, (bool) $found, $end, $late, $found );
				} else {
					$new = $kind === 'fix' ? self::take_fix( $s, $l, $room - count( $found ), $bytes, (bool) $found, $rules, $end, $late ) : self::take_new( $s, $l, $room - count( $found ), $bytes, (bool) $found, $end, $late, $rules );
				}
				if ( $new ) {
					$lang  = $l;
					$found = array_merge( array_values( $found ), $new );
				}
				if ( $late || $s['phase'] === 'stopped' ) {
					break 2;
				}
			}
		}
		if ( $s['phase'] === 'stopped' ) { // As above.
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( self::gate( $s ) ) );
		}
		if ( ! $found && ! $late ) {
			list( $lang, $found ) = self::waiting( $s, $langs, $work, $room, true );
		}
		if ( ! $found ) {
			return self::nothing( $s, $k, $only !== '' || $work !== '' ? $langs : array(), $late, $end, $finish );
		}
		$pack = bin2hex( random_bytes( 4 ) );
		$new  = array();
		$old  = array();
		foreach ( $found as $i ) {
			$i['c'] = array_merge( $i['c'], array( 'p' => $pack, 'k' => $k['id'], 'u' => time() + self::CLAIM ) );
			if ( ! empty( $i['task'] ) ) {
				$old[ $i['task'] ] = $i['c'];
			} else {
				$new[] = $i['c'];
			}
		}
		$ok    = AITP_Tasks::add( self::JOB, $new, array( __CLASS__, 'task_key' ) ) === count( $new );
		$error = (string) $wpdb->last_error;
		if ( ! $ok && $new && $error === '' ) {
			// 0.8.7: fewer entries than texts, and the database refused nothing. Then a text was found
			// twice, or it is noted for somebody else: the pack goes out without it. Only a text that
			// is noted nowhere was not taken by the database.
			$kept = self::noted( $pack, $found );
			if ( $kept !== null ) {
				( new AITP_WP_Log() )->log( 'info', 'agent_twice', array( 'texts' => count( $found ) - count( $kept ) ) );
				if ( ! $kept ) {
					return self::wait( 'Call next again now.' );
				}
				$found = $kept;
				$ok    = true;
			}
		}
		foreach ( $ok ? $old : array() as $task => $c ) {
			$ok = $ok && AITP_Tasks::update( $task, $c );
			if ( ! $ok ) {
				$error = (string) $wpdb->last_error;
			}
		}
		if ( ! $ok ) {
			// What is not noted as handed out could not be handed in: the AI would translate it for nothing.
			AITP_Tasks::remove( array_diff( array_keys( self::claims( $pack ) ), array_keys( $old ) ) );
			unset( $s['rlow'][ $lang ] ); // 0.8.7: the looking went past these texts; it begins from the top, or they would be passed over in this run.
			self::halt( $s, $error );
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'not_saved' ) );
		}
		$s['lang'] = $lang;
		$s['tool'] = $k['tool'];
		return self::render( $s, $pack, $lang, $found );
	}

	/**
	 * 0.8.7, after fewer entries were added to the list than a pack has new texts: which of its texts
	 * are noted for this pack. A text that was found twice is kept once; one that is noted for another
	 * pack is left out.
	 *
	 * @param string  $pack  Pack.
	 * @param array[] $found Its texts (see hand()).
	 * @return array[]|null The texts to hand out. Null: a text is noted nowhere, so the database did not take it.
	 */
	private static function noted( $pack, array $found ) {
		$mine = array();
		$held = array();
		foreach ( self::claims() as $c ) {
			if ( $c['p'] === $pack ) {
				$mine[ self::task_key( $c ) ] = true;
			} else {
				$held[ self::task_key( $c ) ] = true;
			}
		}
		$keep = array();
		$took = array();
		foreach ( $found as $i ) {
			$key = self::task_key( $i['c'] );
			if ( ! empty( $i['task'] ) ) {
				$keep[] = $i; // Noted before; it gets this pack below.
			} elseif ( isset( $took[ $key ] ) ) {
				continue;
			} elseif ( isset( $mine[ $key ] ) ) {
				$keep[]       = $i;
				$took[ $key ] = true;
			} elseif ( ! isset( $held[ $key ] ) ) {
				return null;
			}
		}
		return $keep;
	}

	/**
	 * Look for texts from the newest again, in every language.
	 *
	 * @param array $s State.
	 */
	private static function from_the_top( array &$s ) {
		$s['cur'] = array();
		$s['fin'] = array();
		$s['low'] = array();
		$s['rlow'] = array();
	}

	/**
	 * Nothing new may be handed out before something in hand comes back. A tool that has a pack gets
	 * its oldest one again (perhaps from a conversation that ended in the middle).
	 *
	 * @param array $s   State.
	 * @param array $has See in_hand().
	 * @return array
	 */
	private static function once_more( array &$s, array $has ) {
		if ( ! $has['mine'] ) {
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'others' ) );
		}
		$pack = (string) key( $has['mine'] );
		$list = reset( $has['mine'] );
		$lang = reset( $list )['l'];
		$list = self::reread( $s, $lang, $list );
		$no   = array();
		foreach ( $list as $id => $i ) {
			$c = $i['c'];
			if ( time() - ( (int) $c['u'] - self::CLAIM ) > 300 ) {
				$c['z'] = ( isset( $c['z'] ) ? (int) $c['z'] : 0 ) + 1; // Given long ago and asked for again: a session ended with it (see waiting()).
			}
			if ( isset( $c['z'] ) && $c['z'] >= self::LOST ) {
				$no[ $i['task'] ] = array( 'c' => 'no_answer', 'tried' => 1 ) + $c;
				unset( $list[ $id ] );
				continue;
			}
			$c['u']           = time() + self::CLAIM;
			$list[ $id ]['c'] = $c;
			AITP_Tasks::update( $i['task'], $c );
		}
		if ( $no ) {
			self::give_up( $s, $no );
		}
		if ( ! $list ) {
			return array( 'wait' => true, 'say' => 'Call next again now.' ); // Somebody else translated them meanwhile, or they are left for a person.
		}
		return array( 'note' => 'You have this pack already. Hand it in before you ask for another one.' ) + self::render( $s, $pack, $lang, $list );
	}

	/**
	 * The database takes nothing at the moment: stop, so that no more of the owner's allowance goes
	 * into translations that cannot be saved.
	 *
	 * @param array  $s     State.
	 * @param string $error What the database said.
	 */
	private static function halt( array &$s, $error ) {
		$s['weak'] = 1;
		if ( in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
			$s['phase'] = 'stopped';
			$s['halt']  = 'not_saved';
			self::close_batch( $s );
		}
		( new AITP_WP_Log() )->log( 'error', 'agent_not_saved', array( 'error' => $error ) );
	}

	/**
	 * @param string[] $langs Languages.
	 * @param string   $last  Language of the last pack.
	 * @return string[] The languages after it first.
	 */
	private static function turn( array $langs, $last ) {
		$i = array_search( $last, $langs, true );
		return $i === false ? $langs : array_merge( array_slice( $langs, $i + 1 ), array_slice( $langs, 0, $i + 1 ) );
	}

	/**
	 * Nothing found to hand out.
	 *
	 * @param array    $s      State.
	 * @param array    $k      Key entry.
	 * @param string[] $part   Only a part was asked for: the languages that were looked at.
	 * @param bool     $late   The time was up before everything was looked at.
	 * @param float    $end    When it is up.
	 * @param bool     $finish See hand().
	 * @return array
	 */
	private static function nothing( array &$s, array $k, array $part, $late, $end, $finish ) {
		if ( $late ) {
			return array( 'wait' => true, 'say' => 'The website is still looking for texts to translate. Call next again now.' );
		}
		if ( $part ) {
			foreach ( array( 'cur', 'fin', 'low', 'rlow' ) as $x ) {
				$s[ $x ] = array_diff_key( $s[ $x ], array_flip( $part ) ); // From the top the next time: there may be new texts by then.
			}
			if ( self::claims() || self::any( $s, $end ) ) {
				return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'part' ) );
			}
			$s['want'][ $k['id'] ] = array( '', '' ); // The rest is done as well: the end, as if everything had been asked for.
			return self::hand( $s, $k, $end, $finish );
		}
		$has = self::in_hand( $k['id'] );
		if ( $has['texts'] ) {
			return self::once_more( $s, $has );
		}
		if ( $s['phase'] === 'trial' && ! $finish ) {
			return self::hand( $s, $k, $end, true ); // Less to do than the trial holds: it need not wait for the owner.
		}
		$more = self::by_rule( $s, $end );
		if ( $more === 'busy' ) {
			return self::wait( 'The website is changing translations itself at the moment, or its database did not answer. Call next again in a minute.' );
		}
		if ( $more !== '' ) {
			return array( 'wait' => true, 'say' => 'There is nothing left for you, but the website is still repairing some translations by itself. Call next again now, until it says stop.' );
		}
		if ( $s['phase'] === 'stopped' ) {
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( self::gate( $s ) ) );
		}
		if ( self::$held && ! self::claims() ) {
			// What a text waited for was let go meanwhile (somebody else translated it): the text is looked at again.
			return array( 'wait' => true, 'say' => 'The website is still looking for texts to translate. Call next again now.' );
		}
		$s['phase'] = 'done';
		$s['ended'] = time();
		if ( ! empty( $s['short'] ) && ! array_diff( AITP_Queue::tp_languages(), array_keys( array_filter( (array) $s['sfin'] ) ) ) ) {
			$s['short']     = 0; // 0.8.5: every short text was read once. The owner may ask for it again.
			$s['short_end'] = time();
		}
		self::close_batch( $s );
		( new AITP_WP_Log() )->log( 'notice', 'agent_done', array( 'fixed' => $s['fixed'], 'added' => $s['added'], 'left' => $s['gave_up'] ) );
		return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'done' ), 'saved_in_all' => self::changed( $s ) );
	}

	/**
	 * Whether there is anything at all for an AI to do. Takes nothing.
	 *
	 * @param array $s   State. A copy: the search of the run itself goes on where it was.
	 * @param float $end When the time is up.
	 * @return bool Also when the time was up before everything was looked at.
	 */
	private static function any( array $s, $end ) {
		self::from_the_top( $s );
		$late = false;
		foreach ( AITP_Queue::tp_languages() as $l ) {
			if ( self::take_fix( $s, $l, 1, AITP_Agent_Logic::PACK_BYTES, false, false, $end, $late ) || $late || self::take_new( $s, $l, 1, AITP_Agent_Logic::PACK_BYTES, false, $end, $late, false ) || $late ) {
				return true;
			}
			if ( ! empty( $s['review'] ) && $s['phase'] !== 'trial' && ( self::take_review( $s, $l, 1, AITP_Agent_Logic::PACK_BYTES, false, $end, $late ) || $late ) ) {
				return true;
			}
			if ( ! empty( $s['review'] ) && ! empty( $s['short'] ) && $s['phase'] !== 'trial' && empty( $s['sfin'][ $l ] ) ) {
				return true; // 0.8.5: short texts of this language are still to be read.
			}
		}
		return false;
	}

	/**
	 * Read the rows of claimed texts again. Texts somebody else changed meanwhile are let go.
	 *
	 * @param array  $s    State.
	 * @param string $lang Language.
	 * @param array  $list Task id => data.
	 * @return array[] Items by row id: c (data), task, row, text.
	 */
	private static function reread( array &$s, $lang, array $list ) {
		$t     = AITP_Audit::table_for( 'dictionary', $lang );
		$ids   = wp_list_pluck( $list, 'r' );
		$rows  = $t ? AITP_Audit::rows( $t, $ids, true ) : array();
		$acc   = $t ? AITP_Audit::accepted( 'dictionary', $lang, $ids, true ) : array();
		$spare = $t ? self::spare( $t, wp_list_pluck( array_filter( $list, function ( $c ) { return ! (int) $c['f']; } ), 'r' ), false ) : array();
		$out   = array();
		$gone  = array();
		foreach ( $list as $task => $c ) {
			$id = (int) $c['r'];
			if ( isset( $rows[ $id ] ) && ! isset( $spare[ $id ] ) && self::same_row( $c, $rows[ $id ] ) && ! AITP_Audit_Logic::is_accepted( $rows[ $id ], isset( $acc[ $id ] ) ? $acc[ $id ] : array() ) ) {
				$out[ $id ] = array( 'c' => $c, 'task' => (int) $task, 'row' => $rows[ $id ], 'text' => html_entity_decode( (string) $rows[ $id ]['original'] ) );
			} else {
				$gone[ (int) $task ] = $c;
			}
		}
		AITP_Tasks::remove( array_keys( $gone ) );
		self::off( $s, $gone );
		return $out;
	}

	/**
	 * Texts that leave the list of those without a translation. One the count of its language
	 * (count_step()) has not come to yet is not in the number, so it is not taken off it.
	 *
	 * @param array   $s    State.
	 * @param array[] $list Claims.
	 */
	private static function off( array &$s, array $list ) {
		$list = array_filter( $list, function ( $c ) { return ! (int) $c['f']; } );
		if ( ! $list ) {
			return;
		}
		$was        = self::$sure;
		self::$sure = false; // They may be saved already: a number of the card must not keep that from being noted.
		$t          = self::counted();
		self::$sure = $was;
		foreach ( $list as $c ) {
			$l = $c['l'];
			if ( empty( $t['down'] ) || $t['at'] !== $l || (int) $c['r'] >= (int) $t['down'] ) {
				$s['off'][ $l ] = 1 + ( isset( $s['off'][ $l ] ) ? (int) $s['off'][ $l ] : 0 );
			}
		}
	}

	/**
	 * Whether a row is still as it was when it was handed out.
	 *
	 * @param array $c   Claim: h (hash of the original), t (of the translation), f (finding, 0 = no translation).
	 * @param array $row Current row.
	 * @return bool
	 */
	private static function same_row( array $c, array $row ) {
		if ( sha1( (string) $row['original'] ) !== $c['h'] ) {
			return false;
		}
		return (int) $c['f'] ? (int) $row['status'] === 1 && sha1( (string) $row['translated'] ) === $c['t'] : (int) $row['status'] === 0 && trim( (string) $row['translated'] ) === '';
	}

	/**
	 * @param string $lang    Language.
	 * @param array  $row     Row.
	 * @param int    $finding Finding (0: the text has no translation).
	 * @param string $note    What is wrong with the old translation, for the AI.
	 * @return array Data of a new claim.
	 */
	private static function claim( $lang, array $row, $finding, $note = '' ) {
		return array( 'p' => '', 'k' => '', 'u' => time() + self::CLAIM, 'l' => $lang, 'r' => (int) $row['id'], 'f' => (int) $finding, 'h' => sha1( (string) $row['original'] ), 't' => $finding ? sha1( (string) $row['translated'] ) : '', 'n' => 0, 'a' => '', 'w' => $note );
	}

	/**
	 * Translations that are wrong for sure (AITP_Audit), newest texts first. Looked at again as
	 * they are now: what a person changed or accepted, or the rules see another way, is recorded
	 * as that and not handed out.
	 *
	 * @param array  $s     State.
	 * @param string $lang  Language.
	 * @param int    $room  Texts at most.
	 * @param int    $bytes Bytes at most (a single longer text is taken when the pack is empty).
	 * @param bool   $begun The pack has texts already.
	 * @param bool   $rules Also repair what needs no AI (its translation is known).
	 * @param float  $end   When the time is up.
	 * @param bool   $late  Set when it was.
	 * @return array[] Items: c, row, text.
	 */
	private static function take_fix( array &$s, $lang, $room, $bytes, $begun, $rules, $end, &$late ) {
		global $wpdb;
		$t = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $t ) {
			return array();
		}
		$audit = AITP_Schema::table( 'audit' );
		$v     = AITP_Audit::rules_validator();
		$si    = AITP_Audit::source_info( 'dictionary' );
		$ti    = AITP_Languages::info( $lang );
		$out   = array();
		$sum   = 0;
		// What needs no AI stays on the list during the trial: go on below it, not through it every time.
		$at    = ! $rules && isset( $s['low'][ $lang ] ) ? (int) $s['low'][ $lang ] : PHP_INT_MAX;
		$begin = true;
		do {
			if ( ! $begin && microtime( true ) > $end ) {
				$late = ! $out;
				break;
			}
			$begin = false;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM $audit a WHERE " . self::fix_sql() . ' AND a.lang = %s AND a.row_id < %d ORDER BY a.row_id DESC LIMIT 60', $lang, $at ), ARRAY_A );
			AITP_Db_Error::check();
			$ids  = wp_list_pluck( $list, 'row_id' );
			$rows = AITP_Audit::rows( $t, $ids, true );
			$acc  = AITP_Audit::accepted( 'dictionary', $lang, $ids, true );
			$no   = array();
			$own  = array();
			foreach ( $list as $f ) {
				$at    = (int) $f['row_id'];
				$fid   = (int) $f['id'];
				$r     = isset( $rows[ $at ] ) ? $rows[ $at ] : null;
				$block = AITP_Audit_Logic::reset_block( $f, $r, isset( $acc[ $at ] ) ? $acc[ $at ] : array() );
				if ( $block !== '' ) {
					$wpdb->update( $audit, array( 'state' => $block === 'accepted' ? 'accepted' : 'changed' ), array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				if ( AITP_Audit::tp_kept( $r ) ) {
					$wpdb->delete( $audit, array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				$now = AITP_Audit_Logic::again( explode( ',', (string) $f['codes'] ), AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], $si, $ti ) );
				if ( ! $now || AITP_Audit_Logic::tier( $now['severity'], $now['codes'] ) !== AITP_Audit_Logic::TIER_A ) {
					AITP_Audit::set_finding( $fid, $now );
					continue;
				}
				$text = html_entity_decode( (string) $r['original'] );
				$why  = self::unfit( (string) $r['original'], $text, $ti );
				if ( $why === 'same' ) {
					// A product code, a date format: its translation is known, no AI needed.
					if ( $rules ) {
						$own[] = array( 'c' => self::claim( $lang, $r, $fid ), 'row' => $r, 'text' => $text, 'new' => AITP_Translator::fixed_translation( $text, $ti ) ?? $text, 'flags' => array() );
					}
					continue;
				}
				if ( $why !== '' ) {
					$no[] = self::claim( $lang, $r, $fid, $why );
					continue;
				}
				$size = strlen( $text );
				if ( ( $out || $begun ) && $sum + $size > $bytes ) {
					$at++; // This one comes first the next time.
					break 2;
				}
				// That a text was left in English says nothing new to somebody who translates it. What was broken in it does.
				$codes = array_values( array_diff( array_intersect( $now['codes'], AITP_Audit_Logic::TIER_A_CODES ), AITP_Translator::LANGUAGE_CODES ) );
				$out[] = array( 'c' => self::claim( $lang, $r, $fid, $codes ? AITP_Agent_Logic::why( $codes, (array) $now['details'], $ti ) : '' ), 'row' => $r, 'text' => $text );
				$sum  += $size;
				if ( count( $out ) >= $room ) {
					break 2;
				}
			}
			AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
			if ( $own ) {
				$no = array();
				$ok = array();
				foreach ( $own as $i ) {
					$f = AITP_Audit_Logic::check_row( $v, (string) $i['row']['original'], self::clean( $i['new'] ), $si, $ti );
					if ( $f && AITP_Audit_Logic::tier( $f['severity'], $f['codes'] ) === AITP_Audit_Logic::TIER_A ) {
						$no[] = array( 'w' => 'same' ) + $i['c'];
					} else {
						$ok[] = array( 'new' => self::clean( $i['new'] ) ) + $i;
					}
				}
				AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
				$w = self::write( $s, $lang, $ok );
				if ( $w ) {
					self::add( $s, 'rule', count( $w['done'] ), $w['batch'] );
					$no = array();
					foreach ( $ok as $i ) {
						if ( in_array( (int) $i['row']['id'], $w['failed'], true ) ) {
							$no[] = array( 'w' => 'same' ) + $i['c'];
						}
					}
					AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
					self::save( $s ); // Noted in small parts: a request may end at any time.
				}
				$no = array();
				if ( $s['phase'] === 'stopped' || $w === null ) {
					$late = ! $out; // Null: something else is changing translations. They are still on the list.
					break;
				}
			}
		} while ( count( $list ) === 60 );
		if ( ! empty( $no ) ) {
			AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
		}
		if ( ! $rules ) {
			$s['low'][ $lang ] = $at;
		}
		return $s['phase'] === 'stopped' ? array() : $out;
	}

	/**
	 * 0.8.4, when the owner switched it on: translations the check is not sure about ("needs a
	 * person", "for reference"), newest texts first. The AI gets the translation the site has along
	 * with the text and either hands it in unchanged (right: submit() notes that) or translates anew.
	 * What is no work for an AI is set aside and stays as it is (0.8.5: it does not count as left any more).
	 *
	 * 0.8.5: a text stored in several rows whose translations differ (twin_differs). If a person
	 * wrote one of them, this row takes it here and now (not when only looking: $rules); else the
	 * AI is told the other translation as well. What it settles, the other rows take (sync_twins()).
	 *
	 * @param array  $s     State.
	 * @param string $lang  Language.
	 * @param int    $room  Texts at most.
	 * @param int    $bytes Bytes at most.
	 * @param bool   $begun The pack has texts already.
	 * @param float  $end   When the time is up.
	 * @param bool   $late  Set when it was.
	 * @param bool   $rules Also save what needs no AI. Not when only looking (any()).
	 * @param array[] $have Texts the pack has already (0.8.7): they are not noted as handed out yet, so
	 *                      they are found here once more when the looking begins from the top (take_short()).
	 * @return array[] Items: c (with v = 1), row, text.
	 */
	private static function take_review( array &$s, $lang, $room, $bytes, $begun, $end, &$late, $rules = false, array $have = array() ) {
		global $wpdb;
		$t = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $t || $room < 1 ) {
			return array();
		}
		$audit = AITP_Schema::table( 'audit' );
		$v     = AITP_Audit::rules_validator();
		$si    = AITP_Audit::source_info( 'dictionary' );
		$ti    = AITP_Languages::info( $lang );
		$out   = array();
		$sum   = 0;
		$at    = isset( $s['rlow'][ $lang ] ) ? (int) $s['rlow'][ $lang ] : PHP_INT_MAX;
		$begin = true;
		$sent  = array(); // Texts in this pack.
		$skip  = array(); // Rows in this pack.
		foreach ( $have as $i ) {
			if ( $i['c']['l'] === $lang ) {
				$skip[ (int) $i['c']['r'] ] = true;
				if ( isset( $i['row']['original'] ) ) {
					$sent[ (string) $i['row']['original'] ] = true;
				}
			}
		}
		do {
			if ( ! $begin && microtime( true ) > $end ) {
				$late = ! $out;
				break;
			}
			$begin = false;
			$was   = array( $at, count( $out ), $sum );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM $audit a WHERE " . self::review_sql() . ' AND a.lang = %s AND a.row_id < %d ORDER BY a.row_id DESC LIMIT 60', $lang, $at ), ARRAY_A );
			AITP_Db_Error::check();
			$ids  = wp_list_pluck( $list, 'row_id' );
			$rows = AITP_Audit::rows( $t, $ids, true );
			$acc  = AITP_Audit::accepted( 'dictionary', $lang, $ids, true );
			$twin = array(); // Rows said to have a twin with another translation.
			foreach ( $list as $f ) {
				if ( in_array( 'twin_differs', explode( ',', (string) $f['codes'] ), true ) && isset( $rows[ (int) $f['row_id'] ] ) ) {
					$twin[ (int) $f['row_id'] ] = $rows[ (int) $f['row_id'] ];
				}
			}
			$twin = AITP_Audit::twin_rows( $t, $twin );
			$no   = array();
			$own  = array();
			$full = false;
			foreach ( $list as $f ) {
				$at    = (int) $f['row_id'];
				$fid   = (int) $f['id'];
				if ( isset( $skip[ $at ] ) ) {
					continue;
				}
				$r     = isset( $rows[ $at ] ) ? $rows[ $at ] : null;
				$block = AITP_Audit_Logic::reset_block( $f, $r, isset( $acc[ $at ] ) ? $acc[ $at ] : array() );
				if ( $block !== '' ) {
					$wpdb->update( $audit, array( 'state' => $block === 'accepted' ? 'accepted' : 'changed' ), array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				if ( AITP_Audit::tp_kept( $r ) ) {
					$wpdb->delete( $audit, array( 'id' => $fid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				$now = AITP_Audit_Logic::again( explode( ',', (string) $f['codes'] ), AITP_Audit_Logic::check_row( $v, (string) $r['original'], $r['translated'], $si, $ti ) );
				if ( ! $now || AITP_Audit_Logic::tier( $now['severity'], $now['codes'] ) === AITP_Audit_Logic::TIER_A ) {
					AITP_Audit::set_finding( $fid, $now ); // Nothing to doubt any more, or wrong for sure by now: then it is among the repairs.
					continue;
				}
				$text = html_entity_decode( (string) $r['original'] );
				$note = array_intersect( $now['codes'], array( 'near_misaligned', 'shared_translation', 'ai_mismatch' ) ) ? 'The website is not sure about "current": it may be the translation of another text.' : 'The website is not sure about "current".';
				if ( in_array( 'twin_differs', $now['codes'], true ) ) {
					list( $what, $other ) = AITP_Agent_Logic::twin_choice( $r, isset( $twin[ (string) $r['original'] ] ) ? $twin[ (string) $r['original'] ] : array() );
					if ( $what === 'person' ) {
						if ( $rules ) {
							$own[] = array( 'c' => self::claim( $lang, $r, $fid ), 'row' => $r, 'text' => $text, 'new' => $other, 'flags' => array() );
						}
						continue;
					}
					if ( $what === 'none' ) {
						// The rows agree by now. What else was doubted about it stays.
						$rest = array_values( array_diff( $now['codes'], array( 'twin_differs' ) ) );
						$now  = $rest ? array( 'codes' => $rest ) + $now : null;
						AITP_Audit::set_finding( $fid, $now );
						if ( ! $now ) {
							continue;
						}
					} else {
						$note = 'The website has two translations of this very text and shows one of them. "current" is one; the other is: "' . AITP_Translator::excerpt( html_entity_decode( $other ), 400 ) . '". If "current" is right, hand it in unchanged; else hand in the right one (the other, or your own).';
					}
				}
				$why = self::unfit( (string) $r['original'], $text, $ti );
				if ( $why !== '' ) {
					$no[] = self::claim( $lang, $r, $fid, $why ); // No work for an AI: it stays as it is, and is not counted as left.
					continue;
				}
				if ( isset( $sent[ (string) $r['original'] ] ) ) {
					// The very same text is in this pack already, from another row. One answer for a text: what
					// is settled there goes to this row as well (sync_twins()), or it is found here the next time.
					continue;
				}
				$size = strlen( $text ) + strlen( (string) $r['translated'] );
				if ( ( $out || $begun ) && $sum + $size > $bytes ) {
					$at++; // This one comes first the next time.
					$full = true;
					break;
				}
				$c      = self::claim( $lang, $r, $fid, $note );
				$c['v'] = 1;
				$out[]  = array( 'c' => $c, 'row' => $r, 'text' => $text );
				$sent[ (string) $r['original'] ] = true;
				$sum   += $size;
				if ( count( $out ) >= $room ) {
					$full = true;
					break;
				}
			}
			AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
			if ( $own ) {
				// As a person wrote it for the very same text. With a backup, in this run, like every change.
				$w = self::write( $s, $lang, $own );
				if ( $w ) {
					self::add( $s, 'rule', count( $w['done'] ), $w['batch'] );
					self::save( $s );
				}
				if ( $s['phase'] === 'stopped' || $w === null ) {
					// Null: something else is changing translations. Nothing of this stretch is passed over:
					// the next call reads it again.
					list( $at, $n, $sum ) = $was;
					$out                  = array_slice( $out, 0, $n );
					$late                 = ! $out;
					break;
				}
			}
			if ( $full ) {
				break;
			}
		} while ( count( $list ) === 60 );
		$s['rlow'][ $lang ] = $at;
		return $s['phase'] === 'stopped' ? array() : $out;
	}

	/**
	 * 0.8.5, when the owner asked for it: every short text by a machine (a heading, a button, a
	 * label) is looked at once, also those no rule doubts: a short translation that belongs to
	 * another text passes every check of lengths. The next rows are marked a few hundred at a time
	 * (AITP_Audit::flag_short()) and handed out like the other translations to look at; a language
	 * is finished when its last row was read.
	 *
	 * @param array  $s     State.
	 * @param string $lang  Language.
	 * @param int    $room  Texts at most.
	 * @param int    $bytes Bytes at most.
	 * @param bool   $begun The pack has texts already.
	 * @param float  $end   When the time is up.
	 * @param bool   $late  Set when it was.
	 * @param array[] $have Texts the pack has already (see take_review()).
	 * @return array[] Items, as take_review() gives them.
	 */
	private static function take_short( array &$s, $lang, $room, $bytes, $begun, $end, &$late, array $have = array() ) {
		$t = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $t ) {
			$s['sfin'][ $lang ] = 1; // Nothing to read there: the language is through.
		}
		if ( ! $t || $room < 1 || ! empty( $s['sfin'][ $lang ] ) ) {
			return array();
		}
		$begin = true;
		do {
			if ( ! $begin && microtime( true ) > $end ) {
				$late = true;
				return array();
			}
			$begin = false;
			$m     = AITP_Audit::flag_short( $t, isset( $s['slow'][ $lang ] ) ? (int) $s['slow'][ $lang ] : PHP_INT_MAX, self::SHORT_LOT );
			$s['slow'][ $lang ] = $m['at'];
			$s['short_p']      += $m['read'];
			if ( $m['read'] < self::SHORT_LOT ) {
				$s['sfin'][ $lang ] = 1;
			}
			if ( $m['marked'] ) {
				unset( $s['rlow'][ $lang ] ); // They are above where the looking has come to.
				$out = self::take_review( $s, $lang, $room, $bytes, $begun, $end, $late, true, $have );
				if ( $out || $late || $s['phase'] === 'stopped' ) {
					return $out;
				}
			}
		} while ( empty( $s['sfin'][ $lang ] ) );
		return array();
	}

	/** @return string SQL: findings (alias a) the check is not sure about, not handed out and not given up on. */
	private static function review_sql() {
		return "a.state = 'open' AND a.tier IN ('" . AITP_Audit_Logic::TIER_B . "','" . AITP_Audit_Logic::TIER_REF . "') AND a.kind = 'dictionary' AND " . self::not_in( 'a', array( self::JOB, self::JOB_NO ) );
	}

	/** @return string SQL: findings (alias a) for the AI, not handed out and not given up on. */
	private static function fix_sql() {
		return "a.state = 'open' AND a.tier = 'a' AND a.kind = 'dictionary' AND NOT " . AITP_Audit_Logic::quick_only_sql( 'a.codes' ) . ' AND ' . self::not_in( 'a', array( self::JOB, self::JOB_NO ) );
	}

	/**
	 * @param string   $a    The table of findings, as the query calls it.
	 * @param string[] $jobs JOB, JOB_NO.
	 * @return string SQL: findings whose text is on none of these lists (the same expression as in task_key()).
	 */
	private static function not_in( $a, array $jobs ) {
		return 'NOT EXISTS (SELECT 1 FROM ' . AITP_Schema::table( 'tasks' ) . " k WHERE k.job IN ('" . implode( "','", $jobs ) . "') AND k.ukey = SHA1(CONCAT($a.lang, '|', $a.row_id)))";
	}

	/** A text waited in this request because its other spelling was with an AI (take_new()). */
	private static $held = false;

	/** SQL: rows without a translation. Type 2: parts of a translation block that was taken apart, shown nowhere. */
	const NEW_SQL = "status = 0 AND (translated IS NULL OR translated = '') AND (block_type IS NULL OR block_type <> 2)";

	/**
	 * Texts without a translation, newest first. Goes on where the last call stopped; a language is
	 * finished when a whole pass from the top finds nothing.
	 *
	 * A text the site has a translation of in another spelling (twins()) takes that one here and
	 * now, with a backup like any other: it is not handed out.
	 *
	 * @param array  $s     State.
	 * @param string $lang  Language.
	 * @param int    $room  Texts at most.
	 * @param int    $bytes Bytes at most.
	 * @param bool   $begun The pack has texts already.
	 * @param float  $end   When the time is up.
	 * @param bool   $late  Set when it was.
	 * @param bool   $copy  Also save what needs no AI. Not during the trial, and not when only looking (any()).
	 * @return array[] Items: c, row, text.
	 */
	private static function take_new( array &$s, $lang, $room, $bytes, $begun, $end, &$late, $copy = false ) {
		global $wpdb;
		$t = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $t || ! empty( $s['fin'][ $lang ] ) ) {
			return array();
		}
		$ti  = AITP_Languages::info( $lang );
		$c   = isset( $s['cur'][ $lang ] ) ? $s['cur'][ $lang ] : array( 'at' => 0, 'hit' => 0 );
		$out = array();
		$sum = 0;
		$top = false; // Went back to the top in this call.
		$si  = AITP_Audit::source_info( 'dictionary' );
		$tpl = self::title_templates();
		$sent = array(); // Texts of this pack, by spell_key().
		while ( true ) {
			if ( microtime( true ) > $end ) {
				$late = true;
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( "SELECT id, original, translated, status, original_id FROM `{$t['table']}` WHERE " . self::NEW_SQL . ( $c['at'] ? ' AND id < ' . (int) $c['at'] : '' ) . ' ORDER BY id DESC LIMIT 200', ARRAY_A );
			AITP_Db_Error::check();
			if ( ! $rows ) {
				if ( ! $c['hit'] ) {
					$s['fin'][ $lang ] = time();
				}
				$again = $c['hit'] && ! $top && ! $out;
				$c     = array( 'at' => 0, 'hit' => 0 );
				if ( ! $again ) {
					break;
				}
				$top = true; // Once more: new texts, and packs that were given back.
				continue;
			}
			$known = self::known( $lang, wp_list_pluck( $rows, 'id' ) );
			$fit   = array(); // Row id => text.
			$by    = array();
			foreach ( $rows as $r ) {
				$id      = (int) $r['id'];
				$c['at'] = $id;
				if ( isset( $known[ $id ] ) ) {
					$c['hit'] = $c['hit'] || $known[ $id ] === self::JOB ? 1 : 0;
					continue;
				}
				$text = html_entity_decode( (string) $r['original'] );
				if ( trim( $text ) !== '' && ! AITP_Agent_Logic::is_old_title( $text, $si, $tpl ) && self::unfit( (string) $r['original'], $text, $ti ) === '' ) {
					$fit[ $id ] = $text;
					$by[ $id ]  = $r;
					if ( count( $out ) + count( $fit ) >= $room ) {
						break;
					}
				}
			}
			$spare = self::spare( $t, array_keys( $fit ) );
			$twin  = $copy ? self::twins( $t, $lang, array_diff_key( $by, $spare ) ) : array();
			$own   = array();
			$full  = false;
			foreach ( $fit as $id => $text ) {
				if ( isset( $spare[ $id ] ) ) {
					continue;
				}
				if ( isset( $twin[ $id ] ) && $twin[ $id ] !== true ) {
					$own[] = array( 'c' => self::claim( $lang, $by[ $id ], 0 ), 'row' => $by[ $id ], 'text' => $text, 'new' => $twin[ $id ], 'flags' => array() );
					continue;
				}
				$key = $copy ? AITP_Agent_Logic::spell_key( (string) $by[ $id ]['original'] ) : '';
				if ( isset( $twin[ $id ] ) || ( $key !== '' && isset( $sent[ $key ] ) ) ) {
					$c['hit']   = 1; // Its other spelling is with an AI: one translation for both, the next time round.
					self::$held = self::$held || isset( $twin[ $id ] );
					continue;
				}
				$size = strlen( $text );
				if ( ( $out || $begun ) && $sum + $size > $bytes ) {
					$c['at'] = $id + 1; // This one comes first the next time.
					$full    = true;
					break;
				}
				$out[]    = array( 'c' => self::claim( $lang, $by[ $id ], 0 ), 'row' => $by[ $id ], 'text' => $text );
				$sum     += $size;
				$c['hit'] = 1;
				if ( $key !== '' ) {
					$sent[ $key ] = true;
				}
			}
			if ( $own ) {
				$w = self::write( $s, $lang, $own );
				if ( $w ) {
					$done = array();
					foreach ( $own as $i ) {
						if ( in_array( (int) $i['row']['id'], $w['done'], true ) ) {
							$done[] = $i['c'];
						}
					}
					// (A request that dies before this is noted: settle() counts them as the AI's. Too few to matter.)
					self::add( $s, 'added', count( $done ), $w['batch'] );
					self::add( $s, 'copied', count( $done ), $w['batch'] );
					self::off( $s, $done );
					// What the table did not take just now is tried a few times; then, like what it cannot hold, it is left for a person.
					$s['copy_again'] = $w['again'] ? (int) $s['copy_again'] + 1 : 0;
					$no              = array();
					foreach ( $own as $i ) {
						$id = (int) $i['row']['id'];
						if ( in_array( $id, $w['failed'], true ) || ( $s['copy_again'] > self::TRY_ITEMS && in_array( $id, $w['again'], true ) ) ) {
							$no[] = array( 'x' => AITP_Translator::excerpt( $i['new'], 500 ), 'c' => 'not_saved', 'tried' => 1 ) + $i['c'];
						}
					}
					if ( $no ) {
						AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
						$s['gave_up']   += count( $no );
						$s['copy_again'] = 0;
						self::off( $s, $no );
					}
					self::save( $s ); // Noted in small parts: a request may end at any time.
				}
				if ( $s['phase'] === 'stopped' || $w === null || ( $w['again'] && $s['copy_again'] ) ) {
					$c['hit'] = 1;    // Null: something else is changing translations. They are still there the next time round.
					$late     = ! $out;
					break;
				}
			}
			if ( $full || count( $out ) >= $room ) {
				break;
			}
		}
		$s['cur'][ $lang ] = $c;
		return $out;
	}

	/**
	 * Rows that need no translation of their own, because the same text (byte for byte) has another
	 * row: TranslatePress may store a text twice when two visitors open a new page at once. Its pages
	 * show the translation any of them has. A second one could even take the place of what a person
	 * wrote. Of several without a translation the newest one gets it.
	 *
	 * @param array $t     Dictionary table entry.
	 * @param int[] $ids   Rows without a translation.
	 * @param bool  $twins Also when no row has a translation, but the text has a newer row.
	 * @return array<int,true>
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function spare( array $t, array $ids, $twins = true ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$other = "(o.status <> 0 AND o.translated <> '')" . ( $twins ? " OR (o.id > r.id AND o.status = 0 AND (o.translated IS NULL OR o.translated = '') AND (o.block_type IS NULL OR o.block_type <> 2))" : '' ); // The second part: NEW_SQL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$list = (array) $wpdb->get_col( "SELECT DISTINCT r.id FROM `{$t['table']}` r JOIN `{$t['table']}` o ON o.original = r.original AND o.id <> r.id WHERE r.id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ") AND BINARY o.original = BINARY r.original AND ($other)" );
		AITP_Db_Error::check();
		return array_fill_keys( array_map( 'intval', $list ), true );
	}

	/**
	 * Texts that need no AI: the site has a translation of the same text in another spelling
	 * (AITP_Agent_Logic::spell_key(): a title, and the same title in a meta tag or a feed). And
	 * texts that wait, because their other spelling is with an AI at the moment.
	 *
	 * A translation is taken only when it passes the checks for this text and nothing is known
	 * against it; that of a person before that of a machine, then the newest.
	 *
	 * @param array  $t    Dictionary table entry.
	 * @param string $lang Language.
	 * @param array  $rows Rows without a translation, by id.
	 * @return array<int,string|true> Row id => the translation to take; true = not now.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function twins( array $t, $lang, array $rows ) {
		global $wpdb;
		$key = array(); // Row id => key.
		$ask = array();
		foreach ( $rows as $id => $r ) {
			$all = AITP_Agent_Logic::spellings( (string) $r['original'] );
			if ( $all ) {
				$key[ (int) $id ] = AITP_Agent_Logic::spell_key( (string) $r['original'] );
				$ask             += array_fill_keys( $all, true );
			}
		}
		$has = array(); // Key => rows in other spellings: with a translation, and without.
		foreach ( array_chunk( array_map( 'strval', array_keys( $ask ) ), 300 ) as $part ) {
			// A spelling the table cannot hold (an emoji written out, in a table in the old "utf8") is not there: by_text().
			foreach ( AITP_Audit::by_text( "SELECT id, original, translated, status, block_type FROM `{$t['table']}` WHERE original", $part ) as $o ) {
				$k    = AITP_Agent_Logic::spell_key( (string) $o['original'] ); // The database compares more loosely than this.
				$done = (int) $o['status'] !== 0 && (string) $o['translated'] !== '';
				if ( $k !== '' && ( $done || ( (int) $o['status'] === 0 && (string) $o['translated'] === '' && (int) $o['block_type'] !== 2 ) ) ) { // The second: NEW_SQL.
					$has[ $k ][ $done ? 'done' : 'open' ][ (int) $o['id'] ] = $o;
				}
			}
		}
		$out = array();
		if ( ! $has ) {
			return $out;
		}
		$done = array();
		$open = array();
		foreach ( $has as $h ) {
			$done += isset( $h['done'] ) ? $h['done'] : array();
			$open += isset( $h['open'] ) ? $h['open'] : array();
		}
		$bad = array();
		if ( $done ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$bad = array_fill_keys( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT row_id FROM ' . AITP_Schema::table( 'audit' ) . " WHERE kind = 'dictionary' AND lang = %s AND state = 'open' AND row_id IN (" . implode( ',', array_keys( $done ) ) . ')', (string) $lang ) ) ), true );
			AITP_Db_Error::check();
		}
		$out_now = $open ? array_keys( self::known( $lang, array_keys( $open ) ), self::JOB, true ) : array();
		$v       = AITP_Audit::rules_validator();
		$si      = AITP_Audit::source_info( 'dictionary' );
		$ti      = AITP_Languages::info( $lang );
		foreach ( $key as $id => $k ) {
			if ( $k === '' || ! isset( $has[ $k ] ) ) {
				continue;
			}
			$list = isset( $has[ $k ]['done'] ) ? array_diff_key( $has[ $k ]['done'], $bad ) : array();
			uasort( $list, function ( $a, $b ) { return ( (int) $b['status'] === 2 ) - ( (int) $a['status'] === 2 ) ?: (int) $b['id'] - (int) $a['id']; } );
			foreach ( $list as $o ) {
				// Named entities become characters: this spelling may be the one of a feed, and XML knows five of them only.
				$new = self::clean( AITP_Agent_Logic::plain_entities( (string) $o['translated'] ) );
				$src = (string) $rows[ $id ]['original'];
				$f   = $new === '' ? null : AITP_Audit_Logic::check_row( $v, $src, $new, $si, $ti );
				if ( $new !== '' && ! $f && ! AITP_Text::addresses_not_in( $new, $ti, html_entity_decode( $src ), $si ) ) { // The last: as for what an AI hands in.
					$out[ $id ] = $new;
					break;
				}
			}
			if ( ! isset( $out[ $id ] ) && isset( $has[ $k ]['open'] ) && array_intersect( array_keys( array_diff_key( $has[ $k ]['open'], array( $id => 1 ) ) ), $out_now ) ) {
				$out[ $id ] = true;
			}
		}
		return $out;
	}

	/**
	 * @param string $lang Language.
	 * @param int[]  $ids  Rows.
	 * @return array<int,string> Those handed out or given up on: row id => job.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function known( $lang, array $ids ) {
		global $wpdb;
		$key = array();
		foreach ( $ids as $id ) {
			$key[ sha1( self::task_key( array( 'l' => $lang, 'r' => $id ) ) ) ] = (int) $id;
		}
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$list = (array) $wpdb->get_results( 'SELECT job, ukey FROM ' . AITP_Schema::table( 'tasks' ) . " WHERE job IN ('" . self::JOB . "','" . self::JOB_NO . "') AND ukey IN ('" . implode( "','", array_keys( $key ) ) . "')", ARRAY_A );
		AITP_Db_Error::check();
		foreach ( $list as $r ) {
			$out[ $key[ $r['ukey'] ] ] = $r['job'];
		}
		return $out;
	}

	/**
	 * What a rule repairs, without the AI (AITP_Audit::quick_fix()): a step with every pack, part
	 * of the same run. Not the texts a tool has in hand: its translations could not be saved then.
	 *
	 * @param array $s   State.
	 * @param float $end Until when (at least one step is done).
	 * @return string '' = nothing left it can do; more; busy (something else is changing translations, or the database does not answer).
	 */
	private static function by_rule( array &$s, $end ) {
		// Its batch is noted before the first row changes: a request that dies here can still be undone.
		$begin = function ( $batch ) use ( &$s ) {
			$s['rule_batch'] = (int) $batch;
			$s['batches']    = array_values( array_unique( array_merge( $s['batches'], array( (int) $batch ) ) ) );
			$s['rules']      = array_values( array_unique( array_merge( $s['rules'], array( (int) $batch ) ) ) );
			$s['dirty']      = 1;
			self::save( $s, true );
		};
		$free = self::not_in( AITP_Schema::table( 'audit' ), array( self::JOB ) );
		do {
			$n = AITP_Audit::quick_count( false, '', $free );
			AITP_Db_Error::check();
			if ( ! $n ) {
				return '';
			}
			$q = AITP_Audit::quick_fix( 300, array( 'batch' => (int) $s['rule_batch'], 'where' => $free, 'site_purge_later' => true, 'begin' => $begin ) );
			if ( ! empty( $q['busy'] ) ) {
				return 'busy';
			}
			if ( $q['fixed'] ) {
				self::add( $s, 'rule', (int) $q['clean'], (int) $q['batch'] ); // The others go to the AI and count when it is done with them.
				$s['dirty'] = 1;
			} elseif ( ! $q['rows'] && (int) $s['rule_batch'] === (int) $q['batch'] ) {
				$s['batches']    = array_values( array_diff( $s['batches'], array( (int) $q['batch'] ) ) ); // Nothing was changed after all.
				$s['rules']      = array_values( array_diff( $s['rules'], array( (int) $q['batch'] ) ) );
				$s['rule_batch'] = 0;
			}
			self::save( $s );
			$error = ! empty( $q['skipped']['backup_failed'] ) && ! $q['fixed'] ? AITP_Audit::backup_error( (int) $q['batch'], 1000 ) : '';
			if ( $error !== '' ) {
				self::halt( $s, $error );
				return '';
			}
			$moved = $q['fixed'] + array_sum( array_diff_key( $q['skipped'], array( 'backup_failed' => 1 ) ) );
		} while ( $q['more'] && $moved && microtime( true ) < $end );
		return $q['more'] && $moved ? 'more' : '';
	}

	/**
	 * A pack as the AI gets it.
	 *
	 * @param array   $s     State.
	 * @param string  $pack  Pack id.
	 * @param string  $lang  Language.
	 * @param array[] $items Items: c, row, text.
	 * @return array
	 */
	private static function render( array $s, $pack, $lang, array $items ) {
		$rules = AITP_Settings::rules();
		$ti    = AITP_Languages::info( $lang );
		usort( $items, function ( $a, $b ) { return $a['c']['r'] - $b['c']['r']; } ); // The order of the page.
		$all  = implode( "\n", wp_list_pluck( $items, 'text' ) );
		$near = self::near( $lang, $items );
		$out  = array( 'pack' => $pack, 'language' => $ti['name'], 'code' => $lang );
		if ( $ti['formal'] ) {
			$out['formal'] = true;
		}
		if ( trim( $rules->site_context ) !== '' ) {
			$out['site'] = AITP_Translator::excerpt( $rules->site_context, 300 );
		}
		$keep = array_values( array_filter( $rules->protected_terms, function ( $t ) use ( $all ) { return trim( $t ) !== '' && AITP_Text::count_term( $all, $t ) > 0; } ) );
		if ( $keep ) {
			$out['keep'] = $keep;
		}
		foreach ( $rules->glossary_for( $all, $ti ) as $g ) {
			$out['glossary'][] = array_filter( array( 'source' => $g['term'], 'use' => $g['require'], 'avoid' => $g['forbid'] ) );
		}
		$out['items'] = array();
		foreach ( $items as $i ) {
			$e = array( 'id' => (string) $i['c']['r'], 'text' => $i['text'] );
			if ( (string) $i['c']['w'] !== '' ) {
				$e['note'] = $i['c']['w'];
			}
			if ( ! empty( $i['c']['v'] ) ) {
				$e['current'] = html_entity_decode( (string) $i['row']['translated'] ); // To look at: see RULES.
			}
			if ( ! empty( $near[ $i['c']['r'] ] ) ) {
				$e['near'] = $near[ $i['c']['r'] ];
			}
			$out['items'][] = $e;
		}
		return $out;
	}

	/**
	 * The texts next to very short ones: "Lens" may be a part of glasses or of a camera.
	 *
	 * @param string  $lang  Language.
	 * @param array[] $items Items.
	 * @return array<int,string[]> Row id => up to two texts.
	 */
	private static function near( $lang, array $items ) {
		$in   = array_fill_keys( array_map( function ( $i ) { return (int) $i['c']['r']; }, $items ), true );
		$want = array();
		foreach ( $items as $i ) {
			if ( AITP_Text::len( $i['text'] ) < 40 ) {
				foreach ( array( $i['c']['r'] - 1, $i['c']['r'] + 1 ) as $id ) {
					if ( ! isset( $in[ $id ] ) ) {
						$want[ $i['c']['r'] ][] = $id;
					}
				}
			}
		}
		$t    = AITP_Audit::table_for( 'dictionary', $lang );
		$rows = $want && $t ? AITP_Audit::rows( $t, array_merge( ...array_values( $want ) ) ) : array();
		$out  = array();
		foreach ( $want as $r => $ids ) {
			foreach ( $ids as $id ) {
				$x = isset( $rows[ $id ] ) ? trim( AITP_Markup::text_only( html_entity_decode( (string) $rows[ $id ]['original'] ) ) ) : '';
				if ( preg_match( '~\p{L}{2}~u', $x ) ) {
					$out[ $r ][] = AITP_Translator::excerpt( $x, 80 );
				}
			}
		}
		return $out;
	}

	/* -------------------------------------------------------------------------------------
	 * Taking in.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Count a pack; too many bad ones in a row stop the AI.
	 *
	 * @param array $s State.
	 * @param array $j See AITP_Agent_Logic::tally().
	 */
	private static function tally( array &$s, array $j ) {
		list( $s['bad'], $s['poor'] ) = AITP_Agent_Logic::tally( (int) $s['bad'], (int) $s['poor'], $j );
		if ( $s['bad'] >= AITP_Agent_Logic::BAD_PACKS && in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
			$s['phase'] = 'stopped';
			$s['halt']  = '';
			self::close_batch( $s );
		}
	}

	/**
	 * @param array $s    State.
	 * @param array $k    Key entry.
	 * @param array $args pack, translations, last.
	 * @return array
	 */
	private static function submit( array &$s, array $k, array $args ) {
		$pack = isset( $args['pack'] ) && is_scalar( $args['pack'] ) ? trim( (string) $args['pack'] ) : '';
		$last = ! empty( $args['last'] );
		$keep = ' Keep your translations of this pack: when the user says to go on, hand in the same pack again first.';
		if ( AITP_Audit::out_of_reach() !== '' ) {
			return array( 'saved' => 0, 'stop' => true, 'say' => AITP_Agent_Logic::say( 'no_tp' ) . $keep ); // Else its texts would look as if they were gone.
		}
		$list = $pack !== '' ? self::claims( $pack ) : array();
		if ( ! $list ) {
			if ( $pack !== '' && isset( $s['recent'][ $pack ] ) ) {
				// The answer to the first call got lost: the same pack that came with it, once more.
				$r   = $s['recent'][ $pack ];
				$out = array( 'saved' => (int) $r['n'], 'note' => 'This pack was handed in already; nothing was saved twice.' );
				return $out + ( $last ? array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'last' ) ) : self::again( $s, $k, (string) $r['next'] ) );
			}
			$why = self::gate( $s );
			if ( $why !== '' ) {
				return array( 'saved' => 0, 'stop' => true, 'say' => AITP_Agent_Logic::say( $why ) );
			}
			return array( 'error' => true, 'saved' => 0, 'say' => 'This pack is not known (any more): it was out for more than 30 minutes and its texts went to somebody else, or the pack id is not the one you got. Nothing was saved. Call next for a new pack.' );
		}
		$e = AITP_Agent_Logic::entries( isset( $args['translations'] ) ? $args['translations'] : null );
		if ( ! $e['given'] ) {
			self::tally( $s, array( 'bad' => false, 'good' => false, 'none' => count( $list ) ) );
			return array( 'error' => true, 'saved' => 0, 'say' => 'No translation could be read. Hand in "translations" as a list like [{"id": "123", "text": "…"}], with the ids of the pack.' );
		}
		$lang  = reset( $list )['l'];
		$items = self::reread( $s, $lang, $list );
		$taken = count( $list ) - count( $items );
		$ask  = array();
		$seen = array(); // Given to look at, and handed in as it is: the AI finds the translation right. Not judged, not written.
		foreach ( $items as $id => $i ) {
			if ( ! empty( $i['c']['v'] ) && isset( $e['given'][ (string) $id ] ) && AITP_Agent_Logic::unchanged( (string) $e['given'][ (string) $id ], (string) $i['row']['translated'] ) ) {
				$seen[ $id ] = $i;
				continue;
			}
			$ask[ (string) $id ] = array( 'text' => $i['text'], 'original' => (string) $i['row']['original'], 'tried' => (int) $i['c']['n'], 'asked' => (string) $i['c']['a'] );
		}
		$items = array_diff_key( $items, $seen );
		$ti = AITP_Languages::info( $lang );
		$j  = AITP_Agent_Logic::judge( AITP_Audit::rules_validator(), $ask, $e['given'], AITP_Audit::source_info( 'dictionary' ), $ti, array( __CLASS__, 'clean' ) );
		$ok = array();
		$hold = array();
		foreach ( $items as $id => $i ) {
			$r = $j['rows'][ (string) $id ];
			if ( $r['state'] === 'ok' && ! empty( $i['c']['v'] ) && $r['text'] === (string) $i['row']['translated'] ) {
				$seen[ $id ] = $i; // As above, once the text is cleaned.
			} elseif ( $r['state'] === 'ok' && (int) $i['c']['f'] && $r['text'] === (string) $i['row']['translated'] ) {
				// 0.8.5: the AI translated it anew, without having seen the old translation, and came to the very same
				// words, which pass the checks for a new translation: it counts as found right (until 0.8.4 this was
				// left for a person, who as a rule cannot read the language).
				$seen[ $id ] = $i;
			} elseif ( $r['state'] === 'ok' && $r['flags'] && AITP_Settings::get()['soft_policy'] === 'strict' ) {
				// The owner wants to see these before they are saved: on the review list, not on the site.
				$hold[ (int) $id ] = array( 'source_locale' => AITP_Audit::default_language(), 'target_locale' => $lang, 'original' => $i['text'], 'translation' => $r['text'], 'flags' => $r['flags'], 'saved' => 0 );
			} elseif ( $r['state'] === 'ok' ) {
				$ok[ $id ] = array( 'new' => $r['text'], 'flags' => $r['flags'] ) + $i;
			}
		}
		$s['tool'] = $ok ? $k['tool'] : $s['tool'];
		$w         = self::write( $s, $lang, $ok );
		if ( $w === null ) {
			return array( 'saved' => 0 ) + self::wait( 'The website is changing translations itself at the moment. Submit the same pack again in a minute.' );
		}
		$free = array();
		$no   = array();
		$sent = 0;
		$left = 0;
		if ( $seen ) {
			/* translators: %s: date */
			AITP_Audit::accept_checked( $lang, array_map( function ( $i ) { return array( 'row' => $i['row'], 'f' => (int) $i['c']['f'] ); }, $seen ), sprintf( __( 'Checked by my AI, %s', 'ai-translator-for-translatepress' ), wp_date( 'Y-m-d', (int) $s['run'] ) ) );
			foreach ( $seen as $i ) {
				$free[ $i['task'] ] = $i['c'];
			}
			$s['seen'] += count( $seen );
		}
		$drop = function ( array $i, array $r, array $codes ) use ( &$no, &$left ) {
			$no[ $i['task'] ] = array( 'x' => AITP_Translator::excerpt( $r['text'], 500 ), 'c' => implode( ',', $codes ), 'tried' => 1 ) + $i['c'];
			$left++;
		};
		foreach ( $items as $id => $i ) {
			$r   = $j['rows'][ (string) $id ];
			$fix = (int) $i['c']['f'] > 0;
			if ( in_array( (int) $id, $w['kept'], true ) ) {
				continue; // It stays in this pack, to be handed in again when the database takes it.
			}
			if ( isset( $hold[ (int) $id ] ) ) {
				( new AITP_WP_Review() )->add( $hold[ (int) $id ] );
				$drop( $i, $r, $r['flags'] );
				continue;
			}
			if ( $r['state'] === 'no' || in_array( (int) $id, $w['failed'], true ) ) {
				$drop( $i, $r, $r['state'] === 'no' ? $r['codes'] : array( 'not_saved' ) );
				continue;
			}
			$lost = in_array( (int) $id, $w['again'], true ); // A good translation that did not get into the table just now, while others did.
			if ( $r['state'] === 'ok' && ! $lost ) {
				$free[ $i['task'] ] = $i['c'];
				if ( in_array( (int) $id, $w['done'], true ) ) {
					self::add( $s, $fix ? 'fixed' : 'added', 1, $w['batch'] );
				}
				continue;
			}
			$c      = $i['c'];
			$c['p'] = '';
			$c['u'] = time() + self::CLAIM;
			$c['w'] = $lost ? 'The website could not save the translation of this text. Hand it in once more.' : $r['why'];
			$c['z'] = 0;
			// Not its fault: the others of the pack were wrong, or the answer was cut off.
			$c['n'] = (int) $c['n'] + ( $r['codes'] === array( 'shifted' ) || ( $r['state'] === 'missing' && $j['partly'] ) ? 0 : 1 );
			$c['a'] = $r['state'] === 'ask' ? sha1( (string) $e['given'][ (string) $id ] ) : '';
			if ( $c['n'] >= AITP_Agent_Logic::TRIES ) {
				$drop( array( 'c' => $c ) + $i, $r, $lost ? array( 'not_saved' ) : $r['codes'] );
				continue;
			}
			AITP_Tasks::update( $i['task'], $c );
			$s['back'] += $lost ? 0 : 1;
			$sent++;
		}
		AITP_Tasks::remove( array_keys( $free ) );
		self::off( $s, $free );
		self::give_up( $s, $no );
		// 0.8.5: other rows of the same texts take what was settled just now.
		$final = array();
		foreach ( $seen as $id => $i ) {
			$final[ (int) $id ] = $i['row'];
		}
		foreach ( $w['done'] as $id ) {
			if ( isset( $ok[ $id ] ) && (int) $ok[ $id ]['c']['f'] ) {
				$final[ (int) $id ] = $ok[ $id ]['row'];
			}
		}
		$twins = self::sync_twins( $s, $lang, $final, $seen );
		if ( ! empty( $s['review'] ) && $w['done'] && self::look_beside( $lang, array_intersect_key( $items, array_flip( $w['done'] ) ) ) ) {
			unset( $s['rlow'][ $lang ] ); // Some of them are above where the looking has come to.
		}
		$n = count( $w['done'] );
		self::did( $s, $n + count( $seen ) ); // Looked at counts towards the limit like translated: both use the AI.
		self::tally( $s, $j );
		self::stops( $s );
		if ( ! in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
			self::close_batch( $s ); // Also for a pack handed in after "Pause".
		}
		( new AITP_WP_Log() )->log( 'info', 'agent_pack', array( 'target' => $lang, 'tool' => $k['tool'], 'texts' => count( $list ), 'saved' => $n, 'sent_back' => $sent, 'left' => $left, 'others' => $taken + $w['taken'], 'codes' => array_count_values( array_merge( array(), ...array_values( wp_list_pluck( $j['rows'], 'codes' ) ) ) ) ) );

		$out = array( 'saved' => $n );
		if ( $seen ) {
			$out['found_right'] = count( $seen );
		}
		if ( $sent ) {
			$out['sent_back'] = $sent;
		}
		if ( $twins ) {
			$out['same_text_rows_updated'] = $twins; // Other rows of the same texts: the website did that itself.
		}
		if ( $left ) {
			$out['kept_as_they_are'] = $left;
		}
		$odd = array_diff( array_map( 'strval', array_keys( $e['given'] ) ), array_map( 'strval', wp_list_pluck( $list, 'r' ) ) );
		if ( $odd || $e['twice'] || $e['bad'] ) {
			$out['not_used'] = array_filter( array( 'ids_not_in_the_pack' => array_slice( array_values( $odd ), 0, 10 ), 'ids_given_twice' => array_slice( $e['twice'], 0, 10 ), 'entries_without_id_or_text' => $e['bad'] ) );
		}
		if ( $w['kept'] ) {
			$out['not_saved'] = count( $w['kept'] );
			return $out + array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'not_saved' ) . $keep );
		}
		$s['recent'][ $pack ] = array( 'n' => $n, 'next' => '' );
		$s['recent']          = array_slice( $s['recent'], -self::PACKS_OUT, null, true );
		self::save( $s ); // Before the search for the next pack: should that take too long, this one is done.
		$next = $last ? array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'last' ) ) : self::again( $s, $k, '' );
		if ( isset( $next['next']['pack'] ) ) {
			$s['recent'][ $pack ]['next'] = $next['next']['pack'];
		}
		return $out + $next;
	}

	/**
	 * 0.8.5: a text may be stored in several rows (two visitors opened a new page at the same
	 * moment), and the page shows one of them: a translation settled in one row changes nothing
	 * anybody sees while the row shown keeps another. So the other rows by a machine take what was
	 * settled just now (replaced by the AI, or found right by it), each with its backup, in the batch
	 * of this run, so "undo" puts them back as well.
	 *
	 * Not touched: a row a person wrote or accepted. Where a person wrote one of the rows, that
	 * translation counts (take_review() gives it to the others), not the AI's. Nor a row of which a
	 * person said "not a problem", nor part of a block that was taken apart. Not before the owner
	 * has looked at the first texts: only what they are shown is changed until then.
	 *
	 * @param array   $s     State.
	 * @param string  $lang  Language.
	 * @param array[] $final Row id => row whose translation was settled.
	 * @param array   $right Row id => anything: those of them the AI found right as they are.
	 * @return int Rows that took the translation of their twin.
	 */
	private static function sync_twins( array &$s, $lang, array $final, array $right = array() ) {
		$t = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $t || ! $final || empty( $s['trusted'] ) ) {
			return 0;
		}
		ksort( $final );
		try {
			$groups = AITP_Audit::twin_rows( $t, $final ); // As the rows are now.
			$list   = array();
			$same   = array(); // The same translation as the one settled just now.
			$also   = array(); // … as one the AI found right as it was.
			foreach ( $groups as $g ) {
				$src = null;
				foreach ( $final as $id => $x ) {
					if ( isset( $g[ $id ] ) ) {
						$src = $g[ $id ];
						break;
					}
				}
				$human = array_filter( $g, function ( $r ) { return (int) $r['status'] === 2 && trim( (string) $r['translated'] ) !== ''; } );
				if ( ! $src || $human || (int) $src['status'] !== 1 || trim( (string) $src['translated'] ) === '' ) {
					continue;
				}
				$acc = AITP_Audit::accepted( 'dictionary', $lang, array_keys( $g ), true );
				$not = AITP_Audit::dismissed( 'dictionary', $lang, array_keys( $g ) ); // A person said "not a problem" of it.
				foreach ( $g as $id => $r ) {
					if ( (int) $id === (int) $src['id'] || (int) $r['status'] !== 1 || trim( (string) $r['translated'] ) === '' ) {
						continue;
					}
					if ( (string) $r['translated'] === (string) $src['translated'] ) {
						if ( ! isset( $final[ (int) $id ] ) ) {
							if ( isset( $right[ (int) $src['id'] ] ) ) {
								$also[ (int) $id ] = $r;
							} else {
								$same[ (int) $id ] = $r;
							}
						}
						continue;
					}
					$kept = array_merge( isset( $acc[ (int) $id ] ) ? $acc[ (int) $id ] : array(), isset( $not[ (int) $id ] ) ? $not[ (int) $id ] : array() );
					if ( isset( $final[ (int) $id ] ) || AITP_Audit_Logic::is_accepted( $r, $kept ) || AITP_Audit::tp_kept( $r ) ) {
						continue; // Settled on its own just now, or accepted as it is (by a list or by a person).
					}
					$fid = AITP_Audit::twin_finding( $t, $r );
					if ( $fid ) {
						$list[] = array( 'c' => self::claim( $lang, $r, $fid ), 'row' => $r, 'text' => html_entity_decode( (string) $r['original'] ), 'new' => (string) $src['translated'], 'flags' => array() );
					}
				}
			}
			/* translators: %s: date */
			$label      = sprintf( __( 'Checked by my AI, %s', 'ai-translator-for-translatepress' ), wp_date( 'Y-m-d', (int) $s['run'] ) );
			$s['seen'] += AITP_Audit::twins_right( $lang, $also, $label );
			AITP_Audit::twins_right( $lang, $same, $label );
			$w = $list ? self::write( $s, $lang, $list ) : null;
		} catch ( AITP_Db_Error $e ) {
			return 0; // They keep their mark: the next time one of them is looked at, the rest follows.
		}
		$n = $w ? count( $w['done'] ) : 0;
		if ( $n ) {
			self::add( $s, 'fixed', $n, $w['batch'] );
			$s['twin'] += $n;
		}
		return $n;
	}

	/**
	 * 0.8.4, with the owner's switch on: a translation that belonged to another text was replaced
	 * just now. Short texts right beside it are marked for the AI to look at as well. One it finds
	 * wrong draws a look at its own neighbours, so a whole run of slipped translations is found from
	 * one end, and the looking stops where the translations are right.
	 *
	 * @param string  $lang  Language.
	 * @param array[] $items Row id => item (c, row) saved just now.
	 * @return int Texts marked.
	 */
	private static function look_beside( $lang, array $items ) {
		global $wpdb;
		$t   = AITP_Audit::table_for( 'dictionary', $lang );
		$ids = array();
		$ask = array();
		foreach ( $items as $id => $i ) {
			if ( ! empty( $i['c']['v'] ) ) {
				$ids[] = (int) $id; // Looked at, and found wrong.
			} elseif ( (int) $i['c']['f'] ) {
				$ask[ (int) $i['c']['f'] ] = (int) $id;
			}
		}
		if ( $ask ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $wpdb->get_results( 'SELECT id, codes FROM ' . AITP_Schema::table( 'audit' ) . ' WHERE id IN (' . implode( ',', array_keys( $ask ) ) . ')', ARRAY_A ) as $f ) {
				if ( array_intersect( explode( ',', (string) $f['codes'] ), AITP_Audit_Logic::LENGTH_CODES ) ) {
					$ids[] = $ask[ (int) $f['id'] ];
				}
			}
		}
		return $t && $ids ? AITP_Audit::flag_beside( $t, $ids ) : 0;
	}

	/**
	 * The pack that goes with an answer.
	 *
	 * @param array  $s    State.
	 * @param array  $k    Key entry.
	 * @param string $pack This pack when it is still out ('' = a new one).
	 * @return array "next" => pack, or stop / wait.
	 */
	private static function again( array &$s, array $k, $pack ) {
		if ( $pack !== '' ) {
			$list = self::claims( $pack );
			$lang = $list ? reset( $list )['l'] : '';
			$list = $list ? self::reread( $s, $lang, $list ) : array();
			if ( $list ) {
				return array( 'next' => self::render( $s, $pack, $lang, $list ) );
			}
		}
		$n = self::hand( $s, $k, microtime( true ) + self::SEARCH );
		return isset( $n['pack'] ) ? array( 'next' => $n ) : $n;
	}

	/**
	 * Save translations: backup first, only rows that are still what they were, all under the
	 * write lock of the repairs.
	 *
	 * @param array   $s    State.
	 * @param string  $lang Language.
	 * @param array[] $list Items: c, row, new, flags.
	 * @return array{batch:int,done:int[],taken:int,failed:int[],again:int[],kept:int[]}|null Null: another change is running.
	 *         done: rows saved, in this batch; taken: number of rows somebody else changed; failed: rows whose text the
	 *         database cannot hold; again: rows it did not take just now, while it took others; kept: rows it did not
	 *         take, and those not tried after them, because it takes nothing now (then the run is stopped, too).
	 * @throws AITP_Db_Error When the database does not answer, before the first row is changed.
	 */
	private static function write( array &$s, $lang, array $list ) {
		global $wpdb;
		$out = array( 'batch' => 0, 'done' => array(), 'taken' => 0, 'failed' => array(), 'again' => array(), 'kept' => array() );
		$t   = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $list || ! $t ) {
			return $out;
		}
		$end = time() + 10;
		while ( ! AITP_Audit::write_lock( 'agent', 300 ) ) {
			if ( time() >= $end ) {
				return null;
			}
			usleep( 300000 );
		}
		try {
			$repair = AITP_Schema::table( 'repair' );
			$review = new AITP_WP_Review();
			$error  = '';
			$lost   = array(); // The last rows, in a row, that did not get into the table, and seconds spent on them.
			$secs   = 0.0;
			$info   = $s['batch'] ? AITP_Batches::get( (int) $s['batch'], true ) : null;
			if ( ! $info || ! empty( $info['rolled_back'] ) || $s['batch_n'] >= AITP_Audit::QUICK_BATCH || time() - (int) $info['time'] > self::BATCH_SECONDS ) {
				self::close_batch( $s );
				$s['batch']     = max( (int) round( microtime( true ) * 1000 ), $s['batches'] ? (int) max( $s['batches'] ) + 1 : 0 );
				$s['batch_n']   = 0;
				$s['batches'][] = (int) $s['batch'];
				$info           = array( 'time' => time(), 'user' => 0, 'state' => 'running', 'auto' => 0, 'agent' => 1, 'tool' => (string) $s['tool'], 'lang' => '', 'reset' => 0, 'skipped' => array(), 'pages' => 0, 'urls' => array(), 'all_pages' => array(), 'only' => array(), 'from' => AITP_Audit::default_language(), 'journal' => AITP_Journal::max_id(), 'wide' => true );
				// Both recorded before the first row changes: a request that dies here can still be undone.
				AITP_Batches::save( (int) $s['batch'], $info );
				self::save( $s, true );
			}
			$out['batch'] = (int) $s['batch'];
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			foreach ( $list as $i ) {
				$r  = $i['row'];
				$id = (int) $r['id'];
				$f  = (int) $i['c']['f'];
				if ( $out['kept'] ) {
					$out['kept'][] = $id;
					continue;
				}
				$backup = AITP_Audit::backup( (int) $s['batch'], 'dictionary', $lang, $r, $f );
				if ( ! $backup ) { // Nothing is changed without its backup.
					$error = AITP_Audit::backup_error( (int) $s['batch'], strlen( (string) $r['original'] . $r['translated'] ) );
					// Only this one: characters the table cannot hold. Else the database takes nothing now.
					$out[ $error === '' ? 'failed' : 'kept' ][] = $id;
					continue;
				}
				$from = microtime( true );
				$n    = AITP_Audit::write_row( $t, $r, $i['new'], $error );
				if ( $n !== 1 ) {
					if ( $n !== null ) {
						$wpdb->delete( $repair, array( 'id' => $backup ) );
					}
					if ( is_int( $n ) ) {
						$out['taken']++; // Another engine or a person was faster.
						continue;
					}
					$held = $wpdb->strip_invalid_text_for_column( $t['table'], 'translated', $i['new'] );
					if ( is_string( $held ) && $held !== $i['new'] ) {
						$out['failed'][] = $id; // Characters the table cannot hold.
						continue;
					}
					$lost[] = $id;
					$secs  += microtime( true ) - $from;
					if ( count( $lost ) >= self::TRY_ITEMS || $secs > 20 ) {
						$out['kept'] = $lost; // Nothing goes into this table now.
						$lost        = array();
					}
					continue;
				}
				$out['again'] = array_merge( $out['again'], $lost );
				$lost         = array();
				$secs         = 0.0;
				if ( $f ) {
					$wpdb->update( AITP_Schema::table( 'audit' ), array( 'state' => 'fixed', 'batch' => (int) $s['batch'] ), array( 'id' => $f ) );
				}
				if ( $i['flags'] ) {
					$review->add( array( 'source_locale' => AITP_Audit::default_language(), 'target_locale' => $lang, 'original' => $i['text'], 'translation' => $i['new'], 'flags' => $i['flags'], 'saved' => 1 ) );
				}
				$out['done'][] = $id;
				$s['batch_n']++;
			}
			// phpcs:enable
			$out['again'] = array_merge( $out['again'], $lost );
			AITP_Batches::save( (int) $s['batch'], array_merge( $info, array( 'state' => 'done', 'reset' => (int) $s['batch_n'] ) ) );
			$s['weak'] = $out['done'] ? 0 : $s['weak'];
			if ( $out['kept'] ) {
				self::halt( $s, $error );
			}
		} finally {
			AITP_Audit::write_unlock();
		}
		$s['dirty'] = $out['done'] ? 1 : $s['dirty'];
		return $out;
	}

	/**
	 * The batch being filled is finished: nothing more is added to it.
	 *
	 * @param array $s State.
	 */
	private static function close_batch( array &$s ) {
		$id = (int) $s['batch'];
		if ( ! $id ) {
			return;
		}
		$n            = self::rows_in( $id ); // Not what was counted: that may be from before a request that died.
		$s['batch']   = 0;
		$s['batch_n'] = 0;
		if ( $n === 0 ) {
			AITP_Batches::delete( $id ); // Nothing was changed after all.
			$s['batches'] = array_values( array_diff( $s['batches'], array( $id ) ) );
			return;
		}
		$info = $n ? AITP_Batches::get( $id ) : null;
		if ( $info && ( $info['state'] !== 'done' || (int) $info['reset'] !== $n ) ) {
			AITP_Batches::save( $id, array( 'state' => 'done', 'reset' => $n ) + $info );
		}
		if ( AITP_Sitemap_Feed::on() ) {
			$s['feed'][] = $id;
			self::later( 60 );
		}
	}

	/** @param int $seconds When the background step comes, unless it comes anyway. */
	private static function later( $seconds ) {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + $seconds, self::CRON );
		}
	}

	/* -------------------------------------------------------------------------------------
	 * The page cache.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * After a call: the pages show the new translations once their cached copies are gone. The
	 * texts may be on any page, so everything is cleared: every half hour while the AI works, at
	 * once when it stops. An event clears it when the AI just does not come back.
	 */
	private static function purge_if_due() {
		$s = self::state();
		if ( ! $s['dirty'] ) {
			return;
		}
		if ( ! $s['purged'] || time() - (int) $s['purged'] >= self::PURGE_EVERY || ! in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
			self::purge();
		} else {
			self::later( self::PURGE_EVERY );
		}
	}

	/** Clear it now. */
	public static function purge() {
		$ok = self::locked(
			function () {
				$s = self::state();
				$d = (bool) $s['dirty'];
				$s['dirty']  = 0;
				$s['purged'] = time();
				self::save( $s );
				return $d;
			}
		);
		if ( $ok ) {
			AITP_Cache_Purge::site( 'agent' );
		}
	}

	/**
	 * WP-Cron: the AI stopped coming; its last translations are shown too. Finished batches go to the
	 * sitemap records. An "undo" goes on when the owner closed the page.
	 */
	public static function purge_tick() {
		$s = self::surely( array( __CLASS__, 'state' ) );
		if ( ! $s ) {
			self::later( 60 ); // The database did not answer.
			return;
		}
		if ( $s['phase'] === 'undoing' ) {
			// The next step is set before this one begins: the server may end it in the middle.
			self::later( AITP_Audit::out_of_reach() === 'no_tp' ? 900 : 60 ); // Without TranslatePress nothing can be put back; it may be switched on again.
			self::undo_step( 20 );
			return;
		}
		if ( $s['dirty'] ) {
			self::purge();
		}
		foreach ( array_slice( (array) $s['feed'], 0, 5 ) as $id ) {
			AITP_Sitemap_Feed::on_checked( (int) $id );
			self::locked(
				function () use ( $id ) {
					$s         = self::state();
					$s['feed'] = array_values( array_diff( $s['feed'], array( (int) $id ) ) );
					self::save( $s );
				}
			);
		}
		if ( $s['feed'] && self::state()['feed'] ) {
			self::later( 60 );
		}
	}

	/* -------------------------------------------------------------------------------------
	 * What the owner does on the home page.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Go on: after the trial, a pause, the limit or a stop; after an undo it is a new run.
	 *
	 * @return bool
	 */
	public static function go_on() {
		return true === self::locked(
			function () {
				$s = self::state();
				switch ( $s['phase'] ) {
					case 'look':
						$s['trusted'] = 1;
						break;
					case 'stopped':
						if ( $s['halt'] !== '' ) {
							$s['halt'] = ''; // It had nothing to do with the AI: just go on.
							break;
						}
						AITP_Tasks::clear( self::JOB_NO ); // A stronger model may manage them, and gets all its tries.
						AITP_Tasks::clear( self::JOB );
						delete_option( self::TODO );
						$s['gave_up'] = 0;
						$s['bad']     = 0;
						self::from_the_top( $s );
						break;
					case 'done': // From a page that was open for long: the run is not forgotten, it can still be undone.
						self::from_the_top( $s );
						break;
					case 'paused':
					case 'limit':
						break;
					case 'undone':
					case '':
						$s         = self::new_run( $s );
						$s['went'] = time();
						return self::save( $s );
					default:
						return true; // At work already.
				}
				if ( self::recount( $s ) ) { // A rollback died before it could tell.
					self::from_the_top( $s );
					delete_option( self::TODO );
				}
				$s['phase'] = $s['trusted'] ? 'rest' : 'trial';
				$s['leg']   = 0;
				$s['went']  = time();
				( new AITP_WP_Log() )->log( 'notice', 'agent_go_on', array() );
				return self::save( $s );
			}
		);
	}

	/** @return bool Pause: what is out may still be handed in, nothing new is handed out. */
	public static function pause() {
		$ok = true === self::locked(
			function () {
				$s = self::state();
				self::settle( $s );
				if ( in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
					$s['phase'] = 'paused';
					self::close_batch( $s );
					( new AITP_WP_Log() )->log( 'notice', 'agent_pause', array() );
					return self::save( $s );
				}
				return true;
			}
		);
		self::purge_if_due();
		return $ok;
	}

	/**
	 * @param int $n Texts per go (0 = no limit).
	 * @return bool
	 */
	public static function set_limit( $n ) {
		return true === self::locked(
			function () use ( $n ) {
				$s          = self::state();
				$s['limit'] = max( 0, min( 1000000, (int) $n ) );
				if ( $s['phase'] === 'limit' && ( ! $s['limit'] || $s['leg'] < $s['limit'] ) ) {
					$s['phase'] = $s['trusted'] ? 'rest' : 'trial'; // As with "Go on": a new round, and the tool has to be told.
					$s['leg']   = 0;
					$s['went']  = time();
				}
				return self::save( $s );
			}
		);
	}

	/**
	 * Undo the run: every batch, newest first (undo_step()). From now on nothing is taken in.
	 *
	 * @return bool
	 */
	public static function undo_start() {
		return true === self::locked(
			function () {
				$s = self::state();
				if ( $s['phase'] === 'undoing' ) {
					return true;
				}
				self::settle( $s );
				self::close_batch( $s );
				AITP_Tasks::clear( self::JOB );
				$s['feed'] = array();
				$left = array_map( 'intval', $s['batches'] );
				rsort( $left );
				$s['phase'] = 'undoing';
				$s['undo']  = array( 'left' => $left, 'restored' => 0, 'stuck' => 0, 'idle' => 0, 'later' => array() );
				wp_clear_scheduled_hook( self::CRON );
				self::later( 2 * MINUTE_IN_SECONDS ); // Should the owner close the page.
				( new AITP_WP_Log() )->log( 'notice', 'agent_undo', array( 'batches' => $left ) );
				return self::save( $s );
			}
		);
	}

	/**
	 * Put the next batches back. Nothing is given up because TranslatePress is switched off, another
	 * repair is running or the database does not answer: the step ends, and the next one tries again.
	 * A batch the database does not take all of goes to the end of the line. Only when nothing at all
	 * could be put back for ten minutes, each of them having had its turn, it goes on without the rest of
	 * the first of them (after another minute the next); that rest stays in the backup, for the list of
	 * repairs, and is tried again here should the database take something after all.
	 *
	 * @param int $seconds Time budget (a batch that was begun is finished).
	 * @return bool Whether everything is done.
	 */
	public static function undo_step( $seconds = 15 ) {
		$end = time() + $seconds;
		$s   = self::surely( array( __CLASS__, 'state' ) );
		if ( ! $s ) {
			return false;
		}
		if ( $s['phase'] !== 'undoing' ) {
			return true;
		}
		$left = (array) $s['undo']['left'];
		while ( $left ) {
			$id  = (int) reset( $left );
			$r   = AITP_Audit::rollback( $id, array( 'site_purge_later' => true ) );
			$bad = AITP_Audit::db_failed( $r );
			if ( ! empty( $r['busy'] ) && ! $bad ) {
				return false;
			}
			$left = self::locked(
				function () use ( $id, $r, $bad ) {
					$s = self::state();
					if ( $s['phase'] !== 'undoing' ) {
						return array(); // Another request finished it.
					}
					$u              = $s['undo'] + array( 'later' => array() );
					$rest           = array_values( array_diff( $u['left'], array( $id ) ) );
					$u['restored'] += (int) $r['restored'];
					$u['idle']      = $r['restored'] ? 0 : $u['idle'] + 1; // Batches in a row nothing of was put back: they wait for one another, or the database does not take it.
					$u['stuck']     = $r['restored'] ? 0 : ( $bad && ! $u['stuck'] ? time() : $u['stuck'] ); // Since when it does not, and nothing gets any further.
					$turn           = $u['idle'] <= count( $rest );
					if ( ! in_array( $id, $u['left'], true ) ) {
						$rest = $u['left']; // Another request did it meanwhile.
					} elseif ( $bad && ( $turn || ! $u['stuck'] || time() - $u['stuck'] < self::STUCK ) ) {
						$rest[] = $id;
					} elseif ( $bad ) {
						$u['stuck']   = time() - self::STUCK + MINUTE_IN_SECONDS;
						$u['later'][] = $id;
					} elseif ( ( $turn || $u['stuck'] ) && AITP_Audit::comes_again( $r, $rest ) ) {
						$rest[] = $id;
					} elseif ( AITP_Audit::comes_again( $r, $u['later'] ) ) {
						$u['later'][] = $id; // It waits for one that was given up for now.
					}
					if ( $r['restored'] ) { // The database takes something again: those given up have another go.
						$rest       = array_merge( $rest, $u['later'] );
						$u['later'] = array();
					}
					$u['left'] = $rest;
					$s['undo'] = $u;
					self::save( $s );
					return $rest;
				}
			);
			if ( ! is_array( $left ) || $bad || ( $left && time() >= $end ) ) {
				return false;
			}
		}
		$done = self::locked(
			function () {
				$s = self::state();
				if ( $s['phase'] !== 'undoing' ) {
					return true;
				}
				if ( $s['undo']['left'] ) {
					return false;
				}
				$undo = self::outcome( $s ) + $s['undo']; // Texts, not changes.
				foreach ( $s['off'] as $l => $n ) {
					$s['off'][ $l ] = 0;
				}
				delete_option( self::TODO ); // Counted anew.
				$s['trusted'] = 0;
				$n            = self::new_run( $s );
				$n['phase']   = 'undone';
				$n['undo']    = $undo;
				$n['dirty']   = 1;
				return self::save( $n );
			}
		);
		if ( $done ) {
			self::purge();
		}
		return (bool) $done;
	}

	/**
	 * Somebody rolls back repairs (repair page, command line, "undo" of the site's own repair). An AI
	 * at work is paused first: it would change the same texts again at once. Not when the auto repair
	 * puts back something of its own: the AI waits for it anyway, and may do those texts later.
	 *
	 * @return bool False: another request is at work (or the database did not answer), nothing should be rolled back now.
	 */
	public static function hold() {
		$s = self::surely( array( __CLASS__, 'state' ) );
		if ( ! $s ) {
			return false;
		}
		if ( ! in_array( $s['phase'], array( 'trial', 'rest' ), true ) || ! self::on() || AITP_Autofix::state()['status'] === 'running' ) {
			return true;
		}
		return self::pause();
	}

	/** @return bool Whether an AI is connected that waits until the owner lets it go on after a pause. */
	public static function is_paused() {
		return self::on() && self::state()['phase'] === 'paused';
	}

	/**
	 * A batch was rolled back, not by undo_step(). Its texts are found again when the owner lets the
	 * AI go on, and those of this run do not count as done any more.
	 *
	 * @param int $batch    Batch.
	 * @param int $restored Texts put back now.
	 * @param int $new      Those of them that had no translation before.
	 */
	public static function rolled_back( $batch, $restored, $new ) {
		$s = $restored ? self::surely( array( __CLASS__, 'state' ) ) : null;
		if ( ! $restored || ( $s && in_array( $s['phase'], array( '', 'undoing', 'undone' ), true ) ) ) {
			return;
		}
		self::locked(
			function () use ( $batch, $restored, $new ) {
				$s = self::state();
				self::from_the_top( $s );
				if ( $new ) {
					delete_option( self::TODO ); // Counted anew.
				}
				if ( in_array( (int) $batch, array_map( 'intval', $s['batches'] ), true ) ) {
					self::recount( $s );
					if ( $s['phase'] === 'done' || ( $s['phase'] === 'look' && ! $s['fixed'] && ! $s['added'] ) ) {
						$s['phase'] = 'paused'; // There is something to do again; there is nothing to look at.
					}
				}
				self::save( $s );
			}
		);
	}

	/* -------------------------------------------------------------------------------------
	 * Numbers and lists for the card.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * What there is to do, by language.
	 *
	 * @param array|null $s State.
	 * @return array{fix:array<string,int>,new:array<string,int>,counting:bool}
	 */
	public static function todo( $s = null ) {
		global $wpdb;
		$s   = $s ? $s : self::state();
		$out = array( 'fix' => array(), 'new' => array(), 'rule' => 0, 'unsure' => 0, 'review' => ! empty( $s['review'] ), 'short' => 0, 'short_on' => ! empty( $s['review'] ) && ! empty( $s['short'] ), 'counting' => true );
		if ( $out['short_on'] ) {
			// 0.8.5: rows still to be read for short texts. With no count (a very large site): one, so that it shows as "something left".
			$out['short'] = (int) $s['short_n'] ? max( 0, (int) $s['short_n'] - (int) $s['short_p'] ) : 1;
			if ( ! array_diff( AITP_Queue::tp_languages(), array_keys( array_filter( (array) $s['sfin'] ) ) ) ) {
				$out['short'] = 0;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( 'SELECT a.lang, COUNT(*) AS n, SUM(CASE WHEN ' . AITP_Audit_Logic::quick_only_sql( 'a.codes' ) . ' THEN 1 ELSE 0 END) AS q FROM ' . AITP_Schema::table( 'audit' ) . " a WHERE a.state = 'open' AND a.tier = 'a' AND a.kind = 'dictionary' AND " . self::not_in( 'a', array( self::JOB_NO ) ) . ' GROUP BY a.lang', ARRAY_A );
		if ( self::$sure ) {
			AITP_Db_Error::check();
		}
		foreach ( $rows as $r ) {
			$out['fix'][ (string) $r['lang'] ] = (int) $r['n'];
			$out['rule']                      += (int) $r['q']; // Repaired by rule, without the AI (0.8.4: the card says so).
		}
		// 0.8.4: what the check is not sure about. The AI looks at these only when the owner said so.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$out['unsure'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'audit' ) . " a WHERE a.state = 'open' AND a.tier IN ('" . AITP_Audit_Logic::TIER_B . "','" . AITP_Audit_Logic::TIER_REF . "') AND a.kind = 'dictionary' AND " . self::not_in( 'a', array( self::JOB_NO ) ) );
		$c = self::counted();
		if ( isset( $c['n'], $c['base'] ) ) {
			$out['counting'] = empty( $c['done'] );
			foreach ( $c['n'] as $l => $n ) {
				$out['new'][ $l ] = max( 0, (int) $n - ( ( isset( $s['off'][ $l ] ) ? (int) $s['off'][ $l ] : 0 ) - ( isset( $c['base'][ $l ] ) ? (int) $c['base'][ $l ] : 0 ) ) );
			}
		}
		return $out;
	}

	/**
	 * Count the texts without a translation that need one, a few seconds at a time; anew once a day.
	 * From the newest down (at: the language, down: the last row looked at). What is taken off the
	 * list of a language later (state: off, against base) is in the number; see off().
	 *
	 * @param float $seconds Time budget.
	 * @return bool Whether the count is complete.
	 */
	public static function count_step( $seconds = 1.5 ) {
		global $wpdb;
		$c = self::counted();
		if ( ! empty( $c['done'] ) && time() - (int) $c['done'] < DAY_IN_SECONDS ) {
			return true;
		}
		if ( ! AITP_Lock::acquire( self::COUNT, 60, 'count' ) ) {
			return false;
		}
		$was        = self::$sure;
		self::$sure = true;
		try {
			$c = self::counted();
			if ( ! $c || ! empty( $c['done'] ) || ! isset( $c['down'] ) ) {
				$c = array( 'v' => self::TODO_V, 'ti' => 0, 'at' => '', 'down' => 0, 'n' => array(), 'base' => array(), 'done' => 0 );
			}
			$si     = AITP_Audit::source_info( 'dictionary' );
			$tpl    = self::title_templates();
			$end    = microtime( true ) + $seconds;
			$tables = array_values( array_filter( AITP_Audit::tables( true ), function ( $t ) { return $t['kind'] === 'dictionary'; } ) );
			while ( $c['ti'] < count( $tables ) && microtime( true ) < $end ) {
				$t  = $tables[ $c['ti'] ];
				$ti = AITP_Languages::info( $t['lang'] );
				if ( ! $c['down'] ) {
					$c['at']                 = $t['lang'];
					$off                     = self::state()['off'];
					$c['base'][ $t['lang'] ] = isset( $off[ $t['lang'] ] ) ? (int) $off[ $t['lang'] ] : 0;
					$c['n'][ $t['lang'] ]    = 0;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$rows = (array) $wpdb->get_results( "SELECT id, original FROM `{$t['table']}` WHERE " . self::NEW_SQL . ( $c['down'] ? ' AND id < ' . (int) $c['down'] : '' ) . ' ORDER BY id DESC LIMIT 300', ARRAY_A );
				AITP_Db_Error::check();
				$known = $rows ? self::known( $t['lang'], wp_list_pluck( $rows, 'id' ) ) : array();
				$spare = self::spare( $t, wp_list_pluck( $rows, 'id' ) );
				foreach ( $rows as $r ) {
					$text = html_entity_decode( (string) $r['original'] );
					$gone = isset( $spare[ (int) $r['id'] ] ) || ( isset( $known[ (int) $r['id'] ] ) && $known[ (int) $r['id'] ] === self::JOB_NO ); // Left for a person.
					$c['n'][ $t['lang'] ] += ! $gone && trim( $text ) !== '' && ! AITP_Agent_Logic::is_old_title( $text, $si, $tpl ) && self::unfit( (string) $r['original'], $text, $ti ) === '' ? 1 : 0;
					$c['down']             = (int) $r['id'];
				}
				if ( count( $rows ) < 300 ) {
					$c['ti']++;
					$c['down'] = 0;
				}
			}
			$c['done'] = $c['ti'] >= count( $tables ) ? time() : 0;
			return self::store( self::TODO, $c ) && $c['done'];
		} catch ( AITP_Db_Error $e ) {
			return false; // Nothing is noted: a text that could not be read is not one less.
		} finally {
			self::$sure = $was;
			AITP_Lock::release( self::COUNT );
		}
	}

	/** Batches of this run the AI filled (not those repaired by rule). */
	private static function ai_batches( array $s ) {
		return array_values( array_diff( array_map( 'intval', $s['batches'] ), array_map( 'intval', $s['rules'] ), array( 0 ) ) );
	}

	/** @return string Condition for the backups of this run ('' when it has none). */
	private static function of_run( array $s ) {
		$ids = array_filter( array_map( 'intval', $s['batches'] ) );
		return $ids ? 'batch IN (' . implode( ',', $ids ) . ')' : '';
	}

	/**
	 * What became of the texts of this run when it was undone. A text may have been changed twice: it
	 * counts once, as what was least good.
	 *
	 * @param array $s State.
	 * @return array{restored:int,kept:int,gone:int,lost:int} As before; left because somebody changed or
	 *         approved them; no longer in the table; still to be put back.
	 * @throws AITP_Db_Error When the database does not answer.
	 */
	private static function outcome( array $s ) {
		global $wpdb;
		$of  = self::of_run( $s );
		$out = array( 'restored' => 0, 'kept' => 0, 'gone' => 0, 'lost' => 0 );
		if ( $of === '' ) {
			return $out;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$list = (array) $wpdb->get_results( "SELECT x.what, COUNT(*) AS n FROM (SELECT MAX(CASE WHEN restored = '' THEN 4 WHEN restored = 'yes' THEN 1 WHEN restored = 'skip:missing' THEN 2 ELSE 3 END) AS what FROM " . AITP_Schema::table( 'repair' ) . " WHERE $of AND row_id > 0 GROUP BY lang, row_id) x GROUP BY x.what", ARRAY_A );
		AITP_Db_Error::check();
		foreach ( $list as $r ) {
			$out[ array( 1 => 'restored', 2 => 'gone', 3 => 'kept', 4 => 'lost' )[ (int) $r['what'] ] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * The first backup of some rows in this run: how they were before it. A text that a rule repaired
	 * first and the AI after it has two.
	 *
	 * @param array  $s       State.
	 * @param string $lang    Language.
	 * @param int[]  $row_ids Rows.
	 * @return array<int,int> row id => id of the backup
	 */
	private static function first_backups( array $s, $lang, array $row_ids ) {
		global $wpdb;
		$of  = self::of_run( $s );
		$ids = array_filter( array_map( 'intval', $row_ids ) );
		if ( $of === '' || ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT row_id, MIN(id) AS first FROM ' . AITP_Schema::table( 'repair' ) . " WHERE lang = %s AND row_id IN (" . implode( ',', $ids ) . ") AND $of AND restored = '' GROUP BY row_id", (string) $lang ), ARRAY_A );
		return array_map( 'intval', wp_list_pluck( $rows, 'first', 'row_id' ) );
	}

	/**
	 * Some of the texts of this run before and after, spread over the languages.
	 *
	 * @param int $n How many.
	 * @return array[] lang, original, before (null: none), now.
	 */
	public static function samples( $n = 10 ) {
		global $wpdb;
		$s   = self::state();
		$ids = self::ai_batches( $s );
		if ( ! $ids ) {
			return array();
		}
		$repair = AITP_Schema::table( 'repair' );
		$in     = implode( ',', $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$langs = (array) $wpdb->get_col( "SELECT DISTINCT lang FROM $repair WHERE batch IN ($in) AND restored = '' ORDER BY lang" );
		$by    = array();
		foreach ( $langs as $l ) {
			// Sentences say more than single words.
			$by[ $l ] = (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_id, original, translated FROM $repair WHERE batch IN ($in) AND restored = '' AND lang = %s ORDER BY CHAR_LENGTH(original) BETWEEN 30 AND 400 DESC, id LIMIT %d", $l, 4 * $n ), ARRAY_A );
		}
		// phpcs:enable
		$out = array();
		foreach ( AITP_Agent_Logic::examples( $by, $n ) as $x ) {
			list( $l, $r ) = $x;
			$t     = AITP_Audit::table_for( 'dictionary', $l );
			$cur   = $t ? AITP_Audit::rows( $t, array( (int) $r['row_id'] ) ) : array();
			$cur   = reset( $cur );
			$first = self::first_backups( $s, $l, array( $r['row_id'] ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$old   = $first ? $wpdb->get_var( $wpdb->prepare( "SELECT translated FROM $repair WHERE id = %d", reset( $first ) ) ) : $r['translated'];
			$out[] = array( 'lang' => $l, 'original' => (string) $r['original'], 'before' => $old, 'now' => $cur ? (string) $cur['translated'] : '' );
		}
		return $out;
	}

	/** @return array<int,array> Texts left for a person after several tries: lang, row, last answer, codes. */
	public static function given_up( $limit = 5000 ) {
		return array_values( array_filter( AITP_Tasks::first( self::JOB_NO, $limit, true ), function ( $c ) { return is_array( $c ) && ! empty( $c['tried'] ); } ) );
	}

	/** Send all changes of this run as a spreadsheet (CSV), and stop. */
	public static function send_csv() {
		global $wpdb;
		$s = self::state();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ai-translator-own-ai-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		AITP_Admin::csv_row( $out, array( __( 'Language', 'ai-translator-for-translatepress' ), 'ID', __( 'Original', 'ai-translator-for-translatepress' ), __( 'Before', 'ai-translator-for-translatepress' ), __( 'Now', 'ai-translator-for-translatepress' ), __( 'Result', 'ai-translator-for-translatepress' ) ) );
		$name  = array();
		$label = function ( $l ) use ( &$name ) {
			if ( ! isset( $name[ $l ] ) ) {
				$name[ $l ] = AITP_Admin_Home::language_names( array( $l ) )[0];
			}
			return $name[ $l ];
		};
		foreach ( array_map( 'intval', $s['batches'] ) as $b ) {
			$at = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, lang, row_id, original, translated FROM ' . AITP_Schema::table( 'repair' ) . " WHERE batch = %d AND restored = '' AND id > %d ORDER BY id LIMIT 500", $b, $at ), ARRAY_A );
				$ids  = array();
				foreach ( $rows as $r ) {
					$ids[ $r['lang'] ][] = (int) $r['row_id'];
				}
				$cur   = array();
				$first = array();
				foreach ( $ids as $l => $list ) {
					$t           = AITP_Audit::table_for( 'dictionary', $l );
					$cur[ $l ]   = $t ? AITP_Audit::rows( $t, $list ) : array();
					$first[ $l ] = self::first_backups( $s, $l, $list );
				}
				foreach ( $rows as $r ) {
					$at = (int) $r['id'];
					if ( isset( $first[ $r['lang'] ][ (int) $r['row_id'] ] ) && $first[ $r['lang'] ][ (int) $r['row_id'] ] !== $at ) {
						continue; // Changed twice: listed once, with the text before the run.
					}
					AITP_Admin::csv_row( $out, array( $label( $r['lang'] ), $r['row_id'], $r['original'], (string) $r['translated'], isset( $cur[ $r['lang'] ][ (int) $r['row_id'] ] ) ? (string) $cur[ $r['lang'] ][ (int) $r['row_id'] ]['translated'] : '', $r['translated'] === null || $r['translated'] === '' ? __( 'translated', 'ai-translator-for-translatepress' ) : __( 'replaced', 'ai-translator-for-translatepress' ) ) );
				}
			} while ( count( $rows ) === 500 );
		}
		foreach ( self::given_up() as $c ) {
			$t = AITP_Audit::table_for( 'dictionary', $c['l'] );
			$r = $t ? AITP_Audit::rows( $t, array( (int) $c['r'] ) ) : array();
			$r = reset( $r );
			if ( $r ) {
				AITP_Admin::csv_row( $out, array( $label( $c['l'] ), $c['r'], $r['original'], (string) $r['translated'], '', __( 'kept as it is:', 'ai-translator-for-translatepress' ) . ' ' . implode( '; ', array_map( array( 'AITP_Admin', 'code_label' ), array_filter( explode( ',', (string) $c['c'] ) ) ) ) . ( isset( $c['x'] ) && (string) $c['x'] !== '' ? ' | ' . __( 'last answer of the AI:', 'ai-translator-for-translatepress' ) . ' ' . $c['x'] : '' ) ) );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}

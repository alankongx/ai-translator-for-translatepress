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
	const TODO   = 'aitp_agent_todo';  // Count of texts without a translation.
	const BADKEY = 'aitp_agent_badkey'; // Transient: when a tool last came with a wrong key.
	const LOCK   = 'aitp_agent_lock';
	const COUNT  = 'aitp_agent_count'; // Lock of the counting.
	const CRON   = 'aitp_agent_purge';

	const JOB    = 'agent';    // Texts handed out, or waiting to be handed out again.
	const JOB_NO = 'agent_no'; // Texts left for a person.

	const CLAIM         = 1800;  // Seconds until a text that was not handed in is free again.
	const LOST          = 4;     // Times a text may be left behind by sessions that ended before it is left for a person.
	const BATCH_SECONDS = 21600; // A backup batch is closed after this time, so that a part can be undone.
	const PURGE_EVERY   = 1800;  // While the AI works, the page cache is cleared at most this often.
	const SEARCH        = 8;     // Seconds one call may look for texts.

	/** Register the background step (clears the page cache when an AI just stopped coming). */
	public static function boot() {
		add_action( self::CRON, array( __CLASS__, 'purge_tick' ) );
	}

	/** @return bool Whether the owner allows it at all (settings page). */
	public static function enabled() {
		return ! empty( AITP_Settings::get()['own_ai'] );
	}

	/** @return bool Whether tools may call: allowed, and at least one is connected. */
	public static function on() {
		return self::enabled() && self::keys();
	}

	/* -------------------------------------------------------------------------------------
	 * State.
	 * ----------------------------------------------------------------------------------- */

	/** @return array */
	public static function state() {
		wp_cache_delete( self::OPTION, 'options' ); // Another request may have written since.
		$s = get_option( self::OPTION, array() );
		return array_merge( self::fresh(), is_array( $s ) ? $s : array() );
	}

	/** @return array */
	private static function fresh() {
		return array(
			'phase'      => '',      // '' | trial | look | rest | paused | limit | stopped | done | undoing | undone.
			'trusted'    => 0,       // The owner looked at the first texts and went on.
			'run'        => 0,       // When the run began (Unix time).
			'ended'      => 0,
			'limit'      => 0,       // Texts per go (0 = no limit), and those of this go.
			'leg'        => 0,
			'fixed'      => 0,       // Wrong translations replaced.
			'added'      => 0,       // Texts translated that had no translation.
			'rule'       => 0,       // Repaired by rule, without the AI.
			'back'       => 0,       // Times a translation was sent back.
			'gave_up'    => 0,       // Texts left for a person.
			'bad'        => 0,       // Packs in a row with too many refused texts.
			'poor'       => 0,       // Refused texts in packs too small to tell (AITP_Agent_Logic::tally()).
			'day'        => array( 'd' => '', 'n' => 0 ),
			'batch'      => 0,       // Backup batch being filled, its rows; all batches of the run.
			'batch_n'    => 0,
			'rule_batch' => 0,
			'batches'    => array(),
			'lang'       => '',      // Language of the last pack.
			'cur'        => array(), // Language => [at: go on below this row id (0 = from the top), hit: texts found in this pass].
			'fin'        => array(), // Language => when a whole pass found nothing.
			'off'        => array(), // Language => texts taken off the list of those without a translation, ever.
			'last'       => 0,       // When a tool last asked for or handed in texts, and which.
			'tool'       => '',
			'by'         => 0,       // Who connected a tool last.
			'went'       => 0,       // The owner said go on, and no tool has come since.
			'want'       => array(), // Key id => [language, work] the user of that tool asked for.
			'feed'       => array(), // Finished batches the sitemap records do not know yet.
			'recent'     => array(), // Packs handed in: id => [n: saved, next: pack given with the answer].
			'dirty'      => 0,       // Translations saved since the page cache was cleared.
			'purged'     => 0,
			'undo'       => null,    // left (batches), restored, kept.
		);
	}

	/** @param array $s State. */
	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Run something alone.
	 *
	 * @param callable $fn   What to do.
	 * @param int      $wait Seconds to wait for another request.
	 * @return mixed Its result; null when another request was still at work.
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
			return call_user_func( $fn );
		} finally {
			AITP_Lock::release( self::LOCK );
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
		$keep = array_intersect_key( $s, array_flip( array( 'trusted', 'limit', 'off', 'last', 'tool', 'by', 'want', 'feed', 'dirty', 'purged' ) ) );
		$n    = array_merge( self::fresh(), $keep );
		$n['phase'] = $n['trusted'] ? 'rest' : 'trial';
		$n['run']   = time();
		return $n;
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
		return AITP_Agent_Logic::stage( array( 'keys' => count( self::keys() ), 'phase' => $s['phase'], 'last' => (int) $s['last'], 'went' => ! empty( $s['went'] ), 'now' => time(), 'done' => self::changed( $s ) ) );
	}

	/** @return bool Whether an AI is at work now: the site's own repair does not start then. */
	public static function busy() {
		return self::enabled() && in_array( self::stage(), array( 'working', 'undoing' ), true );
	}

	/* -------------------------------------------------------------------------------------
	 * Keys.
	 * ----------------------------------------------------------------------------------- */

	/** @return array[] Connected tools: id, hash, tool, client, made, used, by. Expired ones are left out. */
	public static function keys() {
		wp_cache_delete( self::KEYS, 'options' );
		$all = get_option( self::KEYS, array() );
		$now = time();
		return array_values(
			array_filter(
				is_array( $all ) ? $all : array(),
				function ( $k ) use ( $now ) {
					return is_array( $k ) && isset( $k['id'], $k['hash'], $k['made'], $k['used'] ) && ! AITP_Agent_Logic::key_expired( $k, $now );
				}
			)
		);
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
				$keys = array_values( array_filter( self::keys(), function ( $k ) use ( $tool ) { return $tool === 'other' || $k['tool'] !== $tool; } ) );
				if ( count( $keys ) >= AITP_Agent_Logic::KEYS ) {
					return array( 'error' => 'too_many' );
				}
				$key    = AITP_Agent_Logic::new_key();
				$keys[] = array( 'id' => bin2hex( random_bytes( 4 ) ), 'hash' => AITP_Agent_Logic::key_hash( $key ), 'tool' => $tool, 'client' => '', 'made' => time(), 'used' => 0, 'by' => (int) $user );
				update_option( self::KEYS, $keys, false );
				delete_transient( self::BADKEY );
				$s = self::state();
				if ( in_array( $s['phase'], array( '', 'undone' ), true ) ) {
					$s = self::new_run( $s );
				}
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
				update_option( self::KEYS, array_values( array_filter( self::keys(), function ( $k ) use ( $id ) { return $id !== '' && $k['id'] !== $id; } ) ), false );
				$free = array();
				foreach ( self::claims() as $task => $c ) {
					if ( $id === '' || $c['k'] === $id ) {
						$free[] = $task;
					}
				}
				AITP_Tasks::remove( $free );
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
		if ( $key !== '' && ! get_transient( self::BADKEY ) ) { // Not for anybody who just calls the address.
			set_transient( self::BADKEY, time(), HOUR_IN_SECONDS ); // The card says that a tool came with a wrong key.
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
				update_option( self::KEYS, $keys, false );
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
		$k = $key !== '' && strpos( $client, 'aitp-selftest' ) !== 0 ? self::auth( $key ) : null; // Not the test the home page makes.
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
		$k = self::auth( $key );
		if ( ! $k ) {
			return self::named( array( 'error' => true, 'stop' => true, 'say' => 'The key of this connection is not valid (any more). Tell the user: open the page "{page}" in the admin area of the website, connect this tool again there, and put the new settings in the place of the old ones.' ), (int) self::state()['by'] );
		}
		if ( $tool === 'status' ) {
			self::count_step( 6 ); // Not in the lock: other calls need not wait for it.
		}
		$out = self::locked(
			function () use ( $tool, $args, $k ) {
				$s = self::state();
				self::seen( $k['id'] );
				if ( $tool === 'status' ) {
					return self::status( $s );
				}
				$s['last'] = time();
				$s['went'] = 0;
				$s['tool'] = $k['tool'];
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
						$out                   = self::hand( $s, $k );
					}
				}
				self::save( $s );
				return $out;
			}
		);
		if ( ! is_array( $out ) ) {
			return array( 'wait' => true, 'say' => 'The website is busy with another request. Make the same call again in half a minute.' );
		}
		self::purge_if_due();
		return self::named( $out, (int) $k['by'] );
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
			return 'too_many';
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
		foreach ( AITP_Tasks::first( self::JOB, 5000, true ) as $id => $c ) {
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
		}
		foreach ( $langs as $l ) {
			$list = isset( $by[ $l ] ) ? self::reread( $l, $by[ $l ] ) : array();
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
		foreach ( $list as $c ) {
			if ( ! (int) $c['f'] ) {
				$s['off'][ $c['l'] ] = ( isset( $s['off'][ $c['l'] ] ) ? (int) $s['off'][ $c['l'] ] : 0 ) + 1;
			}
		}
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
	 * Unique key of a text in the task list (the same expression as in take_fix()).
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
		// Tags a stored translation may not have (forms, drawings): no translation of it could pass.
		$tags = function ( $s ) {
			return preg_match_all( '~<[a-z/]~i', $s );
		};
		return strpos( $text, '<' ) !== false && $tags( self::clean( $text ) ) !== $tags( $text ) ? 'tags' : '';
	}

	/* -------------------------------------------------------------------------------------
	 * Handing out.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * The next pack, or why there is none.
	 *
	 * @param array $s State.
	 * @param array $k Key entry. What its user asked for: want[id] = [language ('' = all in turn),
	 *                 fix | new | '' (wrong translations first, then what has none)].
	 * @return array
	 */
	private static function hand( array &$s, array $k ) {
		list( $only, $work ) = isset( $s['want'][ $k['id'] ] ) ? $s['want'][ $k['id'] ] : array( '', '' );
		if ( $s['phase'] === 'done' || $s['phase'] === '' ) {
			if ( self::is_over( $s ) ) {
				$s = self::new_run( $s );
			} else {
				$s['phase'] = $s['trusted'] ? 'rest' : 'trial';
			}
			$s['cur'] = array();
			$s['fin'] = array();
		}
		$why = self::gate( $s );
		if ( $why !== '' ) {
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( $why ) );
		}
		$end  = microtime( true ) + self::SEARCH;
		$room = AITP_Agent_Logic::PACK_ITEMS;
		if ( $s['phase'] === 'trial' ) {
			$room = max( 1, min( AITP_Agent_Logic::TRIAL_ITEMS, self::trial_left( $s ) ) );
		} else {
			self::by_rule( $s );
		}
		if ( $s['limit'] ) {
			$room = max( 1, min( $room, (int) $s['limit'] - (int) $s['leg'] ) );
		}

		$t      = $only !== '' ? AITP_Audit::table_for( 'dictionary', $only ) : null; // Null: a language removed since.
		$langs  = $t ? array( $t['lang'] ) : self::turn( AITP_Queue::tp_languages(), $s['lang'] );
		$late   = false;
		// What was sent back or left behind goes first, filled up with more of the same language.
		list( $lang, $found ) = self::waiting( $s, $langs, $work, $room, false );
		foreach ( $work === '' ? array( 'fix', 'new' ) : array( $work ) as $kind ) {
			foreach ( $found ? array( $lang ) : $langs as $l ) {
				if ( $found && $l !== $lang ) {
					continue;
				}
				$bytes = AITP_Agent_Logic::PACK_BYTES - array_sum( array_map( function ( $i ) { return strlen( $i['text'] ); }, $found ) );
				if ( count( $found ) >= $room || ( $found && $bytes < 200 ) ) {
					break 2;
				}
				$new = $kind === 'fix' ? self::take_fix( $s, $l, $room - count( $found ), $bytes, (bool) $found ) : self::take_new( $s, $l, $room - count( $found ), $bytes, (bool) $found, $end, $late );
				if ( $new ) {
					$lang  = $l;
					$found = array_merge( array_values( $found ), $new );
				}
			}
		}
		if ( ! $found && ! $late ) {
			list( $lang, $found ) = self::waiting( $s, $langs, $work, $room, true );
		}
		if ( ! $found ) {
			return self::nothing( $s, $k, $only !== '' || $work !== '', $late );
		}
		$pack = bin2hex( random_bytes( 4 ) );
		$new  = array();
		foreach ( $found as $i ) {
			$i['c'] = array_merge( $i['c'], array( 'p' => $pack, 'k' => $k['id'], 'u' => time() + self::CLAIM ) );
			if ( ! empty( $i['task'] ) ) {
				AITP_Tasks::update( $i['task'], $i['c'] );
			} else {
				$new[] = $i['c'];
			}
		}
		AITP_Tasks::add( self::JOB, $new, array( __CLASS__, 'task_key' ) );
		$s['lang'] = $lang;
		return self::render( $s, $pack, $lang, $found );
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
	 * @param array $s    State.
	 * @param array $k    Key entry.
	 * @param bool  $part Only a part was asked for.
	 * @param bool  $late The time was up before everything was looked at.
	 * @return array
	 */
	private static function nothing( array &$s, array $k, $part, $late ) {
		if ( $late ) {
			return array( 'wait' => true, 'say' => 'The website is still looking for texts to translate. Call next again now.' );
		}
		if ( $part ) {
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'part' ) );
		}
		$packs = array();
		foreach ( self::claims() as $id => $c ) {
			if ( self::is_out( $c ) ) {
				$packs[ $c['k'] === $k['id'] ? 'mine' : 'other' ][ $c['p'] ][ $id ] = $c;
			}
		}
		if ( ! empty( $packs['mine'] ) ) {
			// This tool still has a pack (a session that ended in the middle): it gets it again.
			$pack = (string) key( $packs['mine'] );
			$list = $packs['mine'][ $pack ];
			$lang = reset( $list )['l'];
			$list = self::reread( $lang, $list );
			if ( $list ) {
				foreach ( $list as $i ) {
					AITP_Tasks::update( $i['task'], array_merge( $i['c'], array( 'u' => time() + self::CLAIM ) ) );
				}
				return self::render( $s, $pack, $lang, $list );
			}
			return array( 'wait' => true, 'say' => 'Call next again now.' ); // Somebody else translated them meanwhile.
		}
		if ( ! empty( $packs['other'] ) ) {
			return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'others' ) );
		}
		$s['phase'] = 'done';
		$s['ended'] = time();
		self::close_batch( $s );
		( new AITP_WP_Log() )->log( 'notice', 'agent_done', array( 'fixed' => $s['fixed'], 'added' => $s['added'], 'left' => $s['gave_up'] ) );
		return array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'done' ), 'saved_in_all' => self::changed( $s ) );
	}

	/**
	 * Read the rows of claimed texts again. Texts somebody else changed meanwhile are let go.
	 *
	 * @param string $lang Language.
	 * @param array  $list Task id => data.
	 * @return array[] Items by row id: c (data), task, row, text.
	 */
	private static function reread( $lang, array $list ) {
		$t    = AITP_Audit::table_for( 'dictionary', $lang );
		$ids  = wp_list_pluck( $list, 'r' );
		$rows = $t ? AITP_Audit::rows( $t, $ids ) : array();
		$acc  = $t ? AITP_Audit::accepted( 'dictionary', $lang, $ids ) : array();
		$out  = array();
		$gone = array();
		foreach ( $list as $task => $c ) {
			$id = (int) $c['r'];
			if ( isset( $rows[ $id ] ) && self::same_row( $c, $rows[ $id ] ) && ! AITP_Audit_Logic::is_accepted( $rows[ $id ], isset( $acc[ $id ] ) ? $acc[ $id ] : array() ) ) {
				$out[ $id ] = array( 'c' => $c, 'task' => (int) $task, 'row' => $rows[ $id ], 'text' => html_entity_decode( (string) $rows[ $id ]['original'] ) );
			} else {
				$gone[] = (int) $task;
			}
		}
		AITP_Tasks::remove( $gone );
		return $out;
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
	 * @return array[] Items: c, row, text.
	 */
	private static function take_fix( array &$s, $lang, $room, $bytes, $begun ) {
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
		$at    = PHP_INT_MAX;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$list = (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM $audit a WHERE " . self::fix_sql() . ' AND a.lang = %s AND a.row_id < %d ORDER BY a.row_id DESC LIMIT 60', $lang, $at ), ARRAY_A );
			$ids  = wp_list_pluck( $list, 'row_id' );
			$rows = AITP_Audit::rows( $t, $ids );
			$acc  = AITP_Audit::accepted( 'dictionary', $lang, $ids );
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
					// A product code, a date format: its translation is known, no AI needed. After the trial.
					if ( $s['phase'] !== 'trial' ) {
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
				$s['rule'] += $w ? count( $w['done'] ) : 0;
			}
		} while ( count( $list ) === 60 );
		if ( ! empty( $no ) ) {
			AITP_Tasks::add( self::JOB_NO, $no, array( __CLASS__, 'task_key' ) );
		}
		return $out;
	}

	/** @return string SQL: findings (alias a) for the AI, not handed out and not given up on. */
	private static function fix_sql() {
		return "a.state = 'open' AND a.tier = 'a' AND a.kind = 'dictionary' AND NOT " . AITP_Audit_Logic::quick_only_sql( 'a.codes' ) . ' AND NOT EXISTS (SELECT 1 FROM ' . AITP_Schema::table( 'tasks' ) . " k WHERE k.job IN ('" . self::JOB . "','" . self::JOB_NO . "') AND k.ukey = SHA1(CONCAT(a.lang, '|', a.row_id)))";
	}

	/** SQL: rows without a translation. Type 2: parts of a translation block that was taken apart, shown nowhere. */
	const NEW_SQL = "status = 0 AND (translated IS NULL OR translated = '') AND (block_type IS NULL OR block_type <> 2)";

	/**
	 * Texts without a translation, newest first. Goes on where the last call stopped; a language is
	 * finished when a whole pass from the top finds nothing.
	 *
	 * @param array  $s     State.
	 * @param string $lang  Language.
	 * @param int    $room  Texts at most.
	 * @param int    $bytes Bytes at most.
	 * @param bool   $begun The pack has texts already.
	 * @param float  $end   When the time is up.
	 * @param bool   $late  Set when it was.
	 * @return array[] Items: c, row, text.
	 */
	private static function take_new( array &$s, $lang, $room, $bytes, $begun, $end, &$late ) {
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
		while ( true ) {
			if ( microtime( true ) > $end ) {
				$late = true;
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( "SELECT id, original, translated, status, original_id FROM `{$t['table']}` WHERE " . self::NEW_SQL . ( $c['at'] ? ' AND id < ' . (int) $c['at'] : '' ) . ' ORDER BY id DESC LIMIT 200', ARRAY_A );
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
			foreach ( $rows as $r ) {
				$id = (int) $r['id'];
				if ( isset( $known[ $id ] ) ) {
					$c['at']  = $id;
					$c['hit'] = $c['hit'] || $known[ $id ] === self::JOB ? 1 : 0;
					continue;
				}
				$text = html_entity_decode( (string) $r['original'] );
				if ( trim( $text ) === '' || self::unfit( (string) $r['original'], $text, $ti ) !== '' ) {
					$c['at'] = $id;
					continue;
				}
				$size = strlen( $text );
				if ( ( $out || $begun ) && $sum + $size > $bytes ) {
					break 2;
				}
				$out[]    = array( 'c' => self::claim( $lang, $r, 0 ), 'row' => $r, 'text' => $text );
				$sum     += $size;
				$c['at']  = $id;
				$c['hit'] = 1;
				if ( count( $out ) >= $room ) {
					break 2;
				}
			}
		}
		$s['cur'][ $lang ] = $c;
		return $out;
	}

	/**
	 * @param string $lang Language.
	 * @param int[]  $ids  Rows.
	 * @return array<int,string> Those handed out or given up on: row id => job.
	 */
	private static function known( $lang, array $ids ) {
		global $wpdb;
		$key = array();
		foreach ( $ids as $id ) {
			$key[ sha1( self::task_key( array( 'l' => $lang, 'r' => $id ) ) ) ] = (int) $id;
		}
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $wpdb->get_results( 'SELECT job, ukey FROM ' . AITP_Schema::table( 'tasks' ) . " WHERE job IN ('" . self::JOB . "','" . self::JOB_NO . "') AND ukey IN ('" . implode( "','", array_keys( $key ) ) . "')", ARRAY_A ) as $r ) {
			$out[ $key[ $r['ukey'] ] ] = $r['job'];
		}
		return $out;
	}

	/**
	 * What a rule repairs, without the AI (AITP_Audit::quick_fix()): a step with every pack, part
	 * of the same run.
	 *
	 * @param array $s State.
	 */
	private static function by_rule( array &$s ) {
		if ( ! AITP_Audit::quick_count() ) {
			return;
		}
		$q = AITP_Audit::quick_fix( 300, array( 'batch' => (int) $s['rule_batch'], 'site_purge_later' => true ) );
		if ( ! empty( $q['fixed'] ) ) {
			$s['rule_batch'] = (int) $q['batch'];
			$s['rule']      += (int) $q['clean']; // The others go to the AI and count when it is done with them.
			$s['dirty']      = 1;
			$s['batches']    = array_values( array_unique( array_merge( $s['batches'], array( (int) $q['batch'] ) ) ) );
			self::save( $s );
		}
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
		$items = self::reread( $lang, $list );
		$taken = count( $list ) - count( $items );
		$new   = 0; // Texts without a translation that leave the list.
		foreach ( $list as $c ) {
			$new += ! isset( $items[ (int) $c['r'] ] ) && ! (int) $c['f'] ? 1 : 0;
		}
		$ask = array();
		foreach ( $items as $id => $i ) {
			$ask[ (string) $id ] = array( 'text' => $i['text'], 'original' => (string) $i['row']['original'], 'tried' => (int) $i['c']['n'], 'asked' => (string) $i['c']['a'] );
		}
		$ti = AITP_Languages::info( $lang );
		$j  = AITP_Agent_Logic::judge( AITP_Audit::rules_validator(), $ask, $e['given'], AITP_Audit::source_info( 'dictionary' ), $ti, array( __CLASS__, 'clean' ) );
		$ok = array();
		$hold = array();
		foreach ( $items as $id => $i ) {
			$r = $j['rows'][ (string) $id ];
			if ( $r['state'] === 'ok' && (int) $i['c']['f'] && $r['text'] === (string) $i['row']['translated'] ) {
				// The AI finds the old translation right (only the check by an AI had called it wrong): a person decides.
				$j['rows'][ (string) $id ] = array( 'state' => 'no', 'codes' => array( 'kept_old' ) ) + $r;
			} elseif ( $r['state'] === 'ok' && $r['flags'] && AITP_Settings::get()['soft_policy'] === 'strict' ) {
				// The owner wants to see these before they are saved: on the review list, not on the site.
				$hold[ (int) $id ] = array( 'source_locale' => AITP_Audit::default_language(), 'target_locale' => $lang, 'original' => $i['text'], 'translation' => $r['text'], 'flags' => $r['flags'], 'saved' => 0 );
			} elseif ( $r['state'] === 'ok' ) {
				$ok[ $id ] = array( 'new' => $r['text'], 'flags' => $r['flags'] ) + $i;
			}
		}
		$w = $ok ? self::write( $s, $lang, $ok ) : array( 'done' => array(), 'taken' => 0, 'failed' => array() );
		if ( $w === null ) {
			return array( 'saved' => 0, 'wait' => true, 'say' => 'The website is changing translations itself at the moment. Submit the same pack again in a minute.' );
		}
		$free = array();
		$no   = array();
		$sent = 0;
		$left = 0;
		$drop = function ( array $i, array $r, array $codes ) use ( &$no, &$left ) {
			$no[ $i['task'] ] = array( 'x' => AITP_Translator::excerpt( $r['text'], 500 ), 'c' => implode( ',', $codes ), 'tried' => 1 ) + $i['c'];
			$left++;
		};
		foreach ( $items as $id => $i ) {
			$r   = $j['rows'][ (string) $id ];
			$fix = (int) $i['c']['f'] > 0;
			if ( isset( $hold[ (int) $id ] ) ) {
				( new AITP_WP_Review() )->add( $hold[ (int) $id ] );
				$drop( $i, $r, $r['flags'] );
				continue;
			}
			if ( $r['state'] === 'no' || in_array( (int) $id, $w['failed'], true ) ) {
				$drop( $i, $r, $r['state'] === 'no' ? $r['codes'] : array( 'not_saved' ) );
				continue;
			}
			if ( $r['state'] === 'ok' ) {
				$free[] = $i['task'];
				if ( in_array( (int) $id, $w['done'], true ) ) {
					$s[ $fix ? 'fixed' : 'added' ]++;
				}
				$new += $fix ? 0 : 1;
				continue;
			}
			$c      = $i['c'];
			$c['p'] = '';
			$c['u'] = time() + self::CLAIM;
			$c['w'] = $r['why'];
			$c['z'] = 0;
			// Not its fault: the others of the pack were wrong, or the answer was cut off.
			$c['n'] = (int) $c['n'] + ( $r['codes'] === array( 'shifted' ) || ( $r['state'] === 'missing' && $j['partly'] ) ? 0 : 1 );
			$c['a'] = $r['state'] === 'ask' ? sha1( (string) $e['given'][ (string) $id ] ) : '';
			if ( $c['n'] >= AITP_Agent_Logic::TRIES ) {
				$drop( array( 'c' => $c ) + $i, $r, $r['codes'] );
				continue;
			}
			AITP_Tasks::update( $i['task'], $c );
			$sent++;
		}
		AITP_Tasks::remove( $free );
		self::give_up( $s, $no );
		$n                 = count( $w['done'] );
		$s['leg']         += $n;
		$s['back']        += $sent;
		$s['off'][ $lang ] = ( isset( $s['off'][ $lang ] ) ? (int) $s['off'][ $lang ] : 0 ) + $new;
		$today             = wp_date( 'Y-m-d' );
		$s['day']          = array( 'd' => $today, 'n' => $n + ( $s['day']['d'] === $today ? (int) $s['day']['n'] : 0 ) );
		self::tally( $s, $j );
		if ( in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
			if ( $s['phase'] === 'trial' && self::trial_left( $s ) <= 0 ) {
				$s['phase'] = 'look';
			} elseif ( $s['limit'] && $s['leg'] >= $s['limit'] ) {
				$s['phase'] = 'limit';
			}
		}
		if ( ! in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
			self::close_batch( $s ); // Also for a pack handed in after "Pause".
		}
		( new AITP_WP_Log() )->log( 'info', 'agent_pack', array( 'target' => $lang, 'tool' => $k['tool'], 'texts' => count( $list ), 'saved' => $n, 'sent_back' => $sent, 'left' => $left, 'others' => $taken + $w['taken'], 'codes' => array_count_values( array_merge( array(), ...array_values( wp_list_pluck( $j['rows'], 'codes' ) ) ) ) ) );

		$out = array( 'saved' => $n );
		if ( $sent ) {
			$out['sent_back'] = $sent;
		}
		if ( $left ) {
			$out['left_for_a_person'] = $left;
		}
		$odd = array_diff( array_map( 'strval', array_keys( $e['given'] ) ), array_map( 'strval', wp_list_pluck( $list, 'r' ) ) );
		if ( $odd || $e['twice'] || $e['bad'] ) {
			$out['not_used'] = array_filter( array( 'ids_not_in_the_pack' => array_slice( array_values( $odd ), 0, 10 ), 'ids_given_twice' => array_slice( $e['twice'], 0, 10 ), 'entries_without_id_or_text' => $e['bad'] ) );
		}
		$next              = $last ? array( 'stop' => true, 'say' => AITP_Agent_Logic::say( 'last' ) ) : self::again( $s, $k, '' );
		$s['recent'][ $pack ] = array( 'n' => $n, 'next' => isset( $next['next']['pack'] ) ? $next['next']['pack'] : '' );
		$s['recent']       = array_slice( $s['recent'], -8, null, true );
		return $out + $next;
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
			$list = $list ? self::reread( $lang, $list ) : array();
			if ( $list ) {
				return array( 'next' => self::render( $s, $pack, $lang, $list ) );
			}
		}
		$n = self::hand( $s, $k );
		return isset( $n['pack'] ) ? array( 'next' => $n ) : $n;
	}

	/**
	 * Save translations: backup first, only rows that are still what they were, all under the
	 * write lock of the repairs.
	 *
	 * @param array   $s    State.
	 * @param string  $lang Language.
	 * @param array[] $list Items: c, row, new, flags.
	 * @return array{done:int[],taken:int,failed:int[]}|null Rows saved; number of rows somebody else changed; rows the
	 *         database refused. Null: another change is running.
	 */
	private static function write( array &$s, $lang, array $list ) {
		global $wpdb;
		$out = array( 'done' => array(), 'taken' => 0, 'failed' => array() );
		$t   = AITP_Audit::table_for( 'dictionary', $lang );
		if ( ! $list || ! $t ) {
			return $out;
		}
		$end = time() + 10;
		while ( ! AITP_Audit::write_lock( 'agent' ) ) {
			if ( time() >= $end ) {
				return null;
			}
			usleep( 300000 );
		}
		try {
			$repair = AITP_Schema::table( 'repair' );
			$review = new AITP_WP_Review();
			$info   = $s['batch'] ? AITP_Batches::get( (int) $s['batch'] ) : null;
			if ( ! $info || ! empty( $info['rolled_back'] ) || $s['batch_n'] >= AITP_Audit::QUICK_BATCH || time() - (int) $info['time'] > self::BATCH_SECONDS ) {
				self::close_batch( $s );
				$s['batch']     = max( (int) round( microtime( true ) * 1000 ), $s['batches'] ? (int) max( $s['batches'] ) + 1 : 0 );
				$s['batch_n']   = 0;
				$s['batches'][] = (int) $s['batch'];
				$info           = array( 'time' => time(), 'user' => 0, 'state' => 'running', 'auto' => 0, 'agent' => 1, 'tool' => (string) $s['tool'], 'lang' => '', 'reset' => 0, 'skipped' => array(), 'pages' => 0, 'urls' => array(), 'all_pages' => array(), 'only' => array(), 'journal' => AITP_Journal::max_id(), 'wide' => true );
				// Both recorded before the first row changes: a request that dies here can still be undone.
				AITP_Batches::save( (int) $s['batch'], $info );
				self::save( $s );
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			foreach ( $list as $i ) {
				$r = $i['row'];
				$f = (int) $i['c']['f'];
				$wpdb->insert(
					$repair,
					array(
						'batch'      => (int) $s['batch'],
						'kind'       => 'dictionary',
						'lang'       => $lang,
						'row_id'     => (int) $r['id'],
						'finding_id' => $f,
						'original'   => (string) $r['original'],
						'translated' => $r['translated'], // NULL stays NULL.
						'status'     => (int) $r['status'],
						'exact'      => 1,
						'created_at' => current_time( 'mysql', true ),
					) + ( $r['original_id'] !== null && $r['original_id'] !== '' ? array( 'original_id' => (int) $r['original_id'] ) : array() )
				);
				$backup = (int) $wpdb->insert_id;
				if ( ! $backup ) {
					break; // Nothing is changed without its backup.
				}
				$was = $r['translated'] === null ? 'translated IS NULL' : $wpdb->prepare( 'BINARY translated = BINARY %s', (string) $r['translated'] );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$n = $wpdb->query( $wpdb->prepare( "UPDATE `{$t['table']}` SET translated = %s, status = 1 WHERE id = %d AND status = %d", $i['new'], (int) $r['id'], (int) $r['status'] ) . " AND $was" );
				if ( $n !== 1 ) {
					$wpdb->delete( $repair, array( 'id' => $backup ) );
					if ( $n === false ) {
						$out['failed'][] = (int) $r['id']; // Characters the table cannot hold, or a broken table.
					} else {
						$out['taken']++; // Another engine or a person was faster.
					}
					continue;
				}
				if ( $f ) {
					$wpdb->update( AITP_Schema::table( 'audit' ), array( 'state' => 'fixed', 'batch' => (int) $s['batch'] ), array( 'id' => $f ) );
				}
				if ( $i['flags'] ) {
					$review->add( array( 'source_locale' => AITP_Audit::default_language(), 'target_locale' => $lang, 'original' => $i['text'], 'translation' => $i['new'], 'flags' => $i['flags'], 'saved' => 1 ) );
				}
				$out['done'][] = (int) $r['id'];
				$s['batch_n']++;
			}
			// phpcs:enable
			AITP_Batches::save( (int) $s['batch'], array_merge( $info, array( 'state' => 'done', 'reset' => (int) $s['batch_n'] ) ) );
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
		if ( $s['batch'] && ! $s['batch_n'] ) {
			AITP_Batches::delete( (int) $s['batch'] ); // Nothing was changed after all.
			$s['batches'] = array_values( array_diff( $s['batches'], array( (int) $s['batch'] ) ) );
		} elseif ( $s['batch'] && AITP_Sitemap_Feed::on() ) {
			$s['feed'][] = (int) $s['batch'];
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_single_event( time() + 60, self::CRON );
			}
		}
		$s['batch']   = 0;
		$s['batch_n'] = 0;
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
		} elseif ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + self::PURGE_EVERY, self::CRON );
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

	/** WP-Cron: the AI stopped coming; its last translations are shown too. Finished batches go to the sitemap records. */
	public static function purge_tick() {
		$s = self::state();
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
	}

	/* -------------------------------------------------------------------------------------
	 * What the owner does on the home page.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * Go on: after the trial, a pause, the limit or a stop; after an undo or the end it is a new run.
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
						AITP_Tasks::clear( self::JOB_NO ); // A stronger model may manage them, and gets all its tries.
						AITP_Tasks::clear( self::JOB );
						delete_option( self::TODO );
						$s['gave_up'] = 0;
						$s['bad']     = 0;
						$s['cur']     = array();
						$s['fin']     = array();
						break;
					case 'paused':
					case 'limit':
						break;
					case 'undone':
					case 'done':
					case '':
						$s         = self::new_run( $s );
						$s['went'] = time();
						self::save( $s );
						return true;
					default:
						return true; // At work already.
				}
				$s['phase'] = $s['trusted'] ? 'rest' : 'trial';
				$s['leg']   = 0;
				$s['went']  = time();
				self::save( $s );
				( new AITP_WP_Log() )->log( 'notice', 'agent_go_on', array() );
				return true;
			}
		);
	}

	/** @return bool Pause: what is out is not taken any more after this, nothing new is handed out. */
	public static function pause() {
		$ok = true === self::locked(
			function () {
				$s = self::state();
				if ( in_array( $s['phase'], array( 'trial', 'rest' ), true ) ) {
					$s['phase'] = 'paused';
					self::close_batch( $s );
					self::save( $s );
					( new AITP_WP_Log() )->log( 'notice', 'agent_pause', array() );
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
				self::save( $s );
				return true;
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
				self::close_batch( $s );
				AITP_Tasks::clear( self::JOB );
				$s['feed'] = array();
				$left = array_map( 'intval', $s['batches'] );
				rsort( $left );
				$s['phase'] = 'undoing';
				$s['undo']  = array( 'left' => $left, 'restored' => 0, 'kept' => 0 );
				self::save( $s );
				( new AITP_WP_Log() )->log( 'notice', 'agent_undo', array( 'batches' => $left ) );
				return true;
			}
		);
	}

	/**
	 * Put the next batches back.
	 *
	 * @param int $seconds Time budget (a batch that was begun is finished).
	 * @return bool Whether everything is back.
	 */
	public static function undo_step( $seconds = 15 ) {
		$end = time() + $seconds;
		$s   = self::state();
		if ( $s['phase'] !== 'undoing' ) {
			return true;
		}
		$left = (array) $s['undo']['left'];
		while ( $left ) {
			$id = (int) reset( $left );
			$r  = AITP_Audit::rollback( $id, array( 'site_purge_later' => true ) );
			if ( ! empty( $r['busy'] ) ) {
				return false;
			}
			$left = self::locked(
				function () use ( $id, $r ) {
					$s = self::state();
					if ( $s['phase'] !== 'undoing' ) {
						return array(); // Another request finished it.
					}
					if ( in_array( $id, $s['undo']['left'], true ) ) {
						$rest = array_values( array_diff( $s['undo']['left'], array( $id ) ) );
						if ( AITP_Audit::comes_again( $r, $rest ) ) {
							$rest[] = $id;
						}
						$s['undo']['left'] = $rest;
					}
					$s['undo']['restored'] += (int) $r['restored'];
					$s['undo']['kept']     += array_sum( (array) $r['skipped'] );
					self::save( $s );
					return $s['undo']['left'];
				}
			);
			if ( ! is_array( $left ) || ( $left && time() >= $end ) ) {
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
				$undo             = $s['undo'];
				$undo['restored'] = self::put_back( $s ); // Texts, not changes.
				foreach ( $s['off'] as $l => $n ) {
					$s['off'][ $l ] = 0;
				}
				delete_option( self::TODO ); // Counted anew.
				$s['trusted'] = 0;
				$n            = self::new_run( $s );
				$n['phase']   = 'undone';
				$n['undo']    = $undo;
				$n['dirty']   = 1;
				self::save( $n );
				return true;
			}
		);
		if ( $done ) {
			self::purge();
		}
		return (bool) $done;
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
		$out = array( 'fix' => array(), 'new' => array(), 'counting' => true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $wpdb->get_results( 'SELECT a.lang, COUNT(*) AS n FROM ' . AITP_Schema::table( 'audit' ) . " a WHERE a.state = 'open' AND a.tier = 'a' AND a.kind = 'dictionary' AND NOT EXISTS (SELECT 1 FROM " . AITP_Schema::table( 'tasks' ) . " k WHERE k.job = '" . self::JOB_NO . "' AND k.ukey = SHA1(CONCAT(a.lang, '|', a.row_id))) GROUP BY a.lang", ARRAY_A ) as $r ) {
			$out['fix'][ (string) $r['lang'] ] = (int) $r['n'];
		}
		$c = get_option( self::TODO );
		if ( is_array( $c ) && isset( $c['n'], $c['base'] ) ) {
			$out['counting'] = empty( $c['done'] );
			foreach ( $c['n'] as $l => $n ) {
				$out['new'][ $l ] = max( 0, (int) $n - ( ( isset( $s['off'][ $l ] ) ? (int) $s['off'][ $l ] : 0 ) - ( isset( $c['base'][ $l ] ) ? (int) $c['base'][ $l ] : 0 ) ) );
			}
		}
		return $out;
	}

	/**
	 * Count the texts without a translation that need one, a few seconds at a time; anew once a day.
	 *
	 * @param float $seconds Time budget.
	 * @return bool Whether the count is complete.
	 */
	public static function count_step( $seconds = 1.5 ) {
		global $wpdb;
		$c = get_option( self::TODO );
		if ( is_array( $c ) && ! empty( $c['done'] ) && time() - (int) $c['done'] < DAY_IN_SECONDS ) {
			return true;
		}
		if ( ! AITP_Lock::acquire( self::COUNT, 60, 'count' ) ) {
			return false;
		}
		try {
			wp_cache_delete( self::TODO, 'options' );
			$c = get_option( self::TODO );
			if ( ! is_array( $c ) || ! empty( $c['done'] ) ) {
				$c = array( 'ti' => 0, 'last' => 0, 'n' => array(), 'base' => self::state()['off'], 'done' => 0 );
			}
			$end    = microtime( true ) + $seconds;
			$tables = array_values( array_filter( AITP_Audit::tables(), function ( $t ) { return $t['kind'] === 'dictionary'; } ) );
			while ( $c['ti'] < count( $tables ) && microtime( true ) < $end ) {
				$t  = $tables[ $c['ti'] ];
				$ti = AITP_Languages::info( $t['lang'] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$rows = (array) $wpdb->get_results( "SELECT id, original FROM `{$t['table']}` WHERE " . self::NEW_SQL . ' AND id > ' . (int) $c['last'] . ' ORDER BY id LIMIT 300', ARRAY_A );
				$known = $rows ? self::known( $t['lang'], wp_list_pluck( $rows, 'id' ) ) : array();
				$c['n'] += array( $t['lang'] => 0 );
				foreach ( $rows as $r ) {
					$text = html_entity_decode( (string) $r['original'] );
					$gone = isset( $known[ (int) $r['id'] ] ) && $known[ (int) $r['id'] ] === self::JOB_NO; // Left for a person.
					$c['n'][ $t['lang'] ] += ! $gone && trim( $text ) !== '' && self::unfit( (string) $r['original'], $text, $ti ) === '' ? 1 : 0;
					$c['last']             = (int) $r['id'];
				}
				if ( count( $rows ) < 300 ) {
					$c['ti']++;
					$c['last'] = 0;
				}
			}
			$c['done'] = $c['ti'] >= count( $tables ) ? time() : 0;
			update_option( self::TODO, $c, false );
			return (bool) $c['done'];
		} finally {
			AITP_Lock::release( self::COUNT );
		}
	}

	/** Batches of this run the AI filled (not those repaired by rule). */
	private static function ai_batches( array $s ) {
		return array_values( array_diff( array_map( 'intval', $s['batches'] ), array( (int) $s['rule_batch'], 0 ) ) );
	}

	/** @return string Condition for the backups of this run ('' when it has none). */
	private static function of_run( array $s ) {
		$ids = array_filter( array_map( 'intval', $s['batches'] ) );
		return $ids ? 'batch IN (' . implode( ',', $ids ) . ')' : '';
	}

	/** @return int Texts of this run that are as they were before. */
	private static function put_back( array $s ) {
		global $wpdb;
		$of = self::of_run( $s );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $of === '' ? 0 : (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT lang, row_id) FROM ' . AITP_Schema::table( 'repair' ) . " WHERE $of AND restored = 'yes'" );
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
				AITP_Admin::csv_row( $out, array( $label( $c['l'] ), $c['r'], $r['original'], (string) $r['translated'], '', __( 'left for you:', 'ai-translator-for-translatepress' ) . ' ' . implode( '; ', array_map( array( 'AITP_Admin', 'code_label' ), array_filter( explode( ',', (string) $c['c'] ) ) ) ) . ( isset( $c['x'] ) && (string) $c['x'] !== '' ? ' | ' . __( 'last answer of the AI:', 'ai-translator-for-translatepress' ) . ' ' . $c['x'] : '' ) ) );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}

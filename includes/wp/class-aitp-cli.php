<?php
/**
 * WP-CLI: wp aitp <status|test|doctor|switch|switch-back>
 *         wp aitp queue <sync|start|pause|status|run|retry|clear|target|check|selftest>
 *         wp aitp audit <scan|status|list|repair|quick-fix|rollback|import|ai-check|dismiss>
 *         wp aitp autofix <status|settings|start|stop|run>
 *         wp aitp agent <status|connect|disconnect|go-on|pause|limit|undo>
 *         wp aitp map <start|run|stop|status|list|export|clear>
 *         wp aitp journal <start|stop|status|undo|new-rows>
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI Translator for TranslatePress commands.
 */
final class AITP_CLI {

	/**
	 * Everything at a glance: engine, service, limits, costs, queue, checks. Changes nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp status
	 */
	public function status() {
		$s    = AITP_Settings::get();
		$b    = AITP_Plugin::breaker()->state();
		$usd  = AITP_Spend::month_shown(); // null: the price of the model is not known.
		$q    = AITP_Queue::state();
		$a    = AITP_Autofix::state();
		$trp  = get_option( 'trp_settings', array() );
		$out  = array(
			'version'               => AITP_VERSION,
			'engine_selected'       => AITP_Plugin::engine_selected(),
			'automatic_translation' => AITP_Plugin::automatic_translation_on(),
			'configured'            => AITP_Settings::is_configured(),
			'service'               => $s['provider'] === 'gemini' ? 'gemini' : (string) wp_parse_url( AITP_Settings::effective_base_url(), PHP_URL_HOST ),
			'model'                 => (string) $s['model'],
			'test'                  => array_intersect_key( AITP_Connection_Test::state(), array_flip( array( 'passed', 'failed', 'untested' ) ) ),
			'state'                 => array( 'status' => $b['status'], 'reason' => $b['reason'], 'until' => (int) $b['until'] ),
			'default_language'      => is_array( $trp ) && isset( $trp['default-language'] ) ? $trp['default-language'] : '',
			'languages'             => AITP_Queue::tp_languages(),
			'today'                 => array( 'used' => AITP_TP_Quota::used_today(), 'limit' => AITP_TP_Quota::limit() ),
			'month_usd'             => array( 'spent' => $usd === null ? null : round( $usd, 4 ), 'limit' => AITP_Spend::cap() ? AITP_Spend::cap() : null, 'reached' => AITP_Spend::reached() ),
			'queue'                 => array( 'status' => $q['status'], 'wait_reason' => $q['wait_reason'], 'progress' => AITP_Queue::progress() ),
			'audit'                 => array( 'status' => AITP_Audit::state()['status'], 'open' => AITP_Audit::counts()['open'] ),
			'fix_all'               => AITP_Fixall::stage(),
			'autofix'               => array( 'status' => $a['status'], 'reason' => $a['reason'], 'wait_reason' => $a['wait_reason'] ),
			'sitemap'               => AITP_Sitemap::state(),
			'can_switch_back'       => AITP_Switch::latest() ? AITP_Switch::backup_label() : '',
		);
		WP_CLI::log( wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Translate one test sentence into every language (or one). Sends requests to the AI service;
	 * nothing is saved to TranslatePress.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<lang>]
	 * : One language only.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp test
	 *     wp aitp test --lang=fr_FR
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function test( $args, $assoc ) {
		$langs = AITP_Queue::tp_languages();
		if ( isset( $assoc['lang'] ) ) {
			if ( ! in_array( (string) $assoc['lang'], $langs, true ) ) {
				WP_CLI::error( 'Not a language of this site: ' . $assoc['lang'] . '. Languages: ' . implode( ', ', $langs ) );
			}
			$langs = array( (string) $assoc['lang'] );
		}
		if ( ! $langs ) {
			WP_CLI::error( 'TranslatePress has no language to translate into.' );
		}
		$bad = 0;
		foreach ( $langs as $i => $l ) {
			$r = AITP_Connection_Test::run( $l, $i === 0 );
			if ( $r['ok'] ) {
				WP_CLI::log( sprintf( 'ok    %s  %s  (%d ms, %s)', $l, $r['text'], $r['ms'], $r['model'] ) );
			} else {
				++$bad;
				WP_CLI::log( sprintf( 'FAIL  %s  %s', $l, AITP_Connection_Test::problem_text( $r['problem'] ) ) );
			}
		}
		if ( $bad ) {
			WP_CLI::error( $bad . ' of ' . count( $langs ) . ' languages failed.' );
		}
		WP_CLI::success( count( $langs ) . ' languages work.' );
	}

	/**
	 * The pre-launch check of the home page: red = must be fixed first, warn = worth a look.
	 * Changes nothing. Ends with an error when something is red.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp doctor
	 */
	public function doctor() {
		$first = true;
		$n     = array( 'ok' => 0, 'warn' => 0, 'red' => 0 );
		foreach ( AITP_Selfcheck::items() as $id ) {
			$r     = AITP_Selfcheck::run( $id, $first );
			$first = false;
			++$n[ $r['level'] ];
			WP_CLI::log( sprintf( '%-5s %-10s %s%s', $r['level'], $id, $r['text'], $r['href'] !== '' && $r['level'] !== 'ok' ? ' → ' . $r['href'] : '' ) );
		}
		$sum = sprintf( '%d ok, %d to look at, %d to fix first.', $n['ok'], $n['warn'], $n['red'] );
		if ( $n['red'] ) {
			WP_CLI::error( $sum );
		}
		WP_CLI::success( $sum );
	}

	/**
	 * Start translating with this plugin, like "Start using it" on the home page: the check runs
	 * first, and TranslatePress' settings are saved so they can be restored.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask (needed in scripts).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp switch --yes
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function switch( $args, $assoc ) {
		if ( AITP_Plugin::engine_selected() && AITP_Plugin::automatic_translation_on() ) {
			WP_CLI::success( 'The site already translates with AI Translator.' );
			return;
		}
		self::confirm( 'Let AI Translator do the automatic translation of this site from now on?', $assoc );
		self::say( AITP_Admin_Home::start() );
	}

	/**
	 * Restore TranslatePress' settings from before the switch. Translations made stay as they are.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask (needed in scripts).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp switch-back --yes
	 *
	 * @subcommand switch-back
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function switch_back( $args, $assoc ) {
		if ( ! AITP_Switch::latest() ) {
			WP_CLI::error( 'There is no record of the settings before a switch.' );
		}
		self::confirm( 'Switch back to ' . AITP_Switch::backup_label() . '?', $assoc );
		self::say( AITP_Admin_Home::switch_back() );
	}

	/** @param array{0:string,1:string} $r Message type and text of an action. */
	private static function say( array $r ) {
		if ( $r[0] === 'error' ) {
			WP_CLI::error( $r[1] );
		} elseif ( $r[0] === 'warning' ) {
			WP_CLI::warning( $r[1] );
		} else {
			WP_CLI::success( $r[1] );
		}
	}

	/**
	 * Ask before changing data. Without a terminal (scripts, cron) nobody can answer, and
	 * WP_CLI::confirm() would end quietly with success: that is an error here.
	 *
	 * @param string $question Question.
	 * @param array  $assoc    Named arguments (yes).
	 */
	private static function confirm( $question, array $assoc ) {
		if ( ! empty( $assoc['yes'] ) ) {
			return;
		}
		if ( ! defined( 'STDIN' ) || ! function_exists( 'stream_isatty' ) || ! stream_isatty( STDIN ) ) {
			WP_CLI::error( $question . ' Nothing was changed; add --yes to do it.' );
		}
		WP_CLI::confirm( $question, $assoc );
	}

	/** @param array $holder What was in the way (who): see AITP_Audit::rollback(). */
	private static function busy( array $holder ) {
		if ( $holder['who'] === 'no_tp' ) {
			WP_CLI::warning( 'Nothing was changed: TranslatePress is not active.' );
		} elseif ( $holder['who'] === 'database' || $holder['who'] === '' ) {
			WP_CLI::warning( 'Nothing was changed: the database did not answer. Run the same command again later.' );
		} else {
			WP_CLI::warning( 'Another repair, rollback or undo is running (' . $holder['who'] . '): run the same command again later.' );
		}
	}

	/**
	 * @param string $action What was typed.
	 * @param string $known  Actions there are.
	 */
	private static function unknown( $action, $known ) {
		WP_CLI::error( 'Unknown action "' . $action . '". There are: ' . $known . '.' );
	}

	/**
	 * Manage the backfill queue.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : sync | start | pause | status | run | retry | clear | target | check | selftest
	 *
	 * [--urls=<urls>]
	 * : For "target": default-language addresses, comma-separated. For "check": one address.
	 *
	 * [--lang=<lang>]
	 * : For "target" / "check": one language (default: all published).
	 *
	 * [--minutes=<minutes>]
	 * : For "run": how long to work (default 5).
	 *
	 * [--pages=<pages>]
	 * : For "run": stop after this many page visits.
	 *
	 * [--ignore-rate]
	 * : For "run": do not wait between pages (testing).
	 *
	 * [--yes]
	 * : For "clear": do not ask (needed in scripts).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp queue sync
	 *     wp aitp queue start
	 *     wp aitp queue run --minutes=30
	 *     wp aitp queue status
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function queue( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		switch ( $action ) {
			case 'sync':
				$r = AITP_Queue::sync();
				WP_CLI::success( sprintf( '%d source pages, %d queue rows, %d removed.', $r['pages'], $r['rows'], $r['removed'] ) );
				break;
			case 'start':
				AITP_Queue::start();
				WP_CLI::success( 'Queue running.' );
				break;
			case 'pause':
				AITP_Queue::pause();
				WP_CLI::success( 'Queue paused.' );
				break;
			case 'retry':
				WP_CLI::success( AITP_Queue::requeue( 'failed' ) . ' pages queued again.' );
				break;
			case 'clear':
				self::confirm( 'Empty the backfill queue?', $assoc );
				AITP_Queue::clear();
				WP_CLI::success( 'Queue emptied.' );
				break;
			case 'run':
				$minutes = isset( $assoc['minutes'] ) ? max( 1, (int) $assoc['minutes'] ) : 5;
				$pages   = isset( $assoc['pages'] ) ? max( 1, (int) $assoc['pages'] ) : 0;
				if ( ! empty( $assoc['ignore-rate'] ) ) {
					add_filter( 'option_' . AITP_Queue::SETTINGS, array( __CLASS__, 'no_rate' ) );
					add_filter( 'default_option_' . AITP_Queue::SETTINGS, array( __CLASS__, 'no_rate' ) );
				}
				$end     = time() + $minutes * 60;
				$visited = 0;
				do {
					$r        = AITP_Queue::run( max( 30, $end - time() ), $pages ? $pages - $visited : 0, true );
					$visited += $r['visited'];
					if ( $r['result'] === 'idle' && $r['wait'] > 0 && time() + $r['wait'] < $end ) {
						sleep( (int) $r['wait'] ); // Pages come back after TranslatePress' 50 s lock.
						continue;
					}
					if ( in_array( $r['result'], array( 'stopped', 'waiting', 'idle', 'busy', 'pages' ), true ) ) {
						break;
					}
				} while ( time() < $end );
				WP_CLI::log( wp_json_encode( array( 'result' => $r['result'], 'visited' => $visited, 'wait' => $r['wait'] ) ) );
				break;
			case 'target':
				$urls = isset( $assoc['urls'] ) ? array_map( 'trim', explode( ',', (string) $assoc['urls'] ) ) : array();
				$r    = AITP_Queue::start_target( $urls, isset( $assoc['lang'] ) ? array( (string) $assoc['lang'] ) : array() );
				WP_CLI::success( sprintf( '%d page/language combinations queued; %d addresses not usable.', $r['queued'], count( $r['bad'] ) ) );
				break;
			case 'check':
				$p = AITP_Pagemap::plan( array( isset( $assoc['urls'] ) ? (string) $assoc['urls'] : '' ), isset( $assoc['lang'] ) ? array( (string) $assoc['lang'] ) : array() );
				$o = array();
				foreach ( $p['items'] as $it ) {
					$o[] = array( 'url' => $it['url'], 'lang' => $it['lang'] ) + AITP_Pagemap::check( $it, 20 );
				}
				WP_CLI::log( wp_json_encode( array( 'pages' => $o, 'bad' => $p['bad'] ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
				break;
			case 'selftest':
				WP_CLI::log( wp_json_encode( AITP_Queue::loopback_test() ) );
				break;
			case 'status':
				WP_CLI::log( wp_json_encode( array( 'state' => AITP_Queue::state(), 'progress' => AITP_Queue::progress(), 'sync' => AITP_Queue::sync_state(), 'estimate' => AITP_Queue::estimate() ), JSON_PRETTY_PRINT ) );
				break;
			default:
				self::unknown( $action, 'sync, start, pause, status, run, retry, clear, target, check, selftest' );
		}
	}

	/**
	 * Audit and repair stored translations.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : scan | status | list | repair | quick-fix | rollback | import | ai-check | dismiss | protect | unprotect | protected
	 *
	 * "quick-fix" repairs by rule, without the AI and at no cost: a number cut off at the start
	 * of a translation is put back, a full stop added after its own goes. Backed up first, and
	 * rolled back like any repair ("rollback --since=<time> --all"). Without --yes it only counts.
	 *
	 * [<arg>]
	 * : For "rollback": batch id. For "import" and "protect": file path.
	 *
	 * [--label=<label>]
	 * : For "protect" / "unprotect": name of the accepted list.
	 *
	 * [--ids=<ids>]
	 * : Finding ids, comma separated (repair, ai-check, dismiss).
	 *
	 * [--lang=<lang>]
	 * : Filter (list, or repair/ai-check without --ids).
	 *
	 * [--severity=<severity>]
	 * : Filter: error | suspect | review.
	 *
	 * [--code=<code>]
	 * : Filter by problem code.
	 *
	 * [--source=<source>]
	 * : Filter: scan | import.
	 *
	 * [--state=<state>]
	 * : Filter: open (default) | fixed | dismissed | changed | accepted | all.
	 *
	 * [--limit=<n>]
	 * : For "list": rows to show (default 50).
	 *
	 * [--minutes=<minutes>]
	 * : For "scan": how long to work (default 10).
	 *
	 * [--yes]
	 * : Do not ask before "rollback" (needed in scripts); needed for "repair" without --ids
	 * (applies to every match of the filters, at most 1000).
	 *
	 * [--include-unlinked]
	 * : For "repair": also reset rows on no known page (not linked by TranslatePress, not
	 * found by page mapping); every page of their language is then queued again.
	 *
	 * [--pages=<list>]
	 * : For "repair": only queue these pages (comma-separated addresses, or a file with one
	 * per line; default-language or translated). Rows shown on none of them are skipped.
	 *
	 * [--only-bad]
	 * : For "rollback <batch>": only restore the rows that did not come out well (still
	 * untranslated, or new translations failing the checks); the rest of the batch stays and
	 * can still be rolled back later.
	 *
	 * [--since=<time>]
	 * : For "rollback": roll back every batch of the auto repair made since this time (site
	 * time zone, e.g. "2026-11-15 09:00"), newest first. With --minutes as the time budget
	 * (default 10).
	 *
	 * [--all]
	 * : For "rollback --since": also batches people started by hand.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp audit scan
	 *     wp aitp audit list --lang=fr_FR --severity=error
	 *     wp aitp audit repair --ids=12,13
	 *     wp aitp audit quick-fix
	 *     wp aitp audit quick-fix --lang=ja --yes
	 *     wp aitp audit rollback 1762700000000 --yes
	 *     wp aitp audit rollback 1762700000000 --only-bad --yes
	 *     wp aitp audit rollback --since="2026-11-15 09:00" --yes
	 *     wp aitp audit protect reviewed.json --label="Reviewed 2026-11"
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function audit( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		$f      = array();
		foreach ( array( 'lang', 'severity', 'code', 'source', 'state' ) as $k ) {
			$f[ $k ] = isset( $assoc[ $k ] ) ? (string) $assoc[ $k ] : '';
		}
		$ids = isset( $assoc['ids'] ) ? array_map( 'intval', explode( ',', (string) $assoc['ids'] ) ) : array();
		switch ( $action ) {
			case 'scan':
				AITP_Audit::start_scan();
				$end  = time() + 60 * ( isset( $assoc['minutes'] ) ? max( 1, (int) $assoc['minutes'] ) : 10 );
				$busy = 0;
				do {
					$r    = AITP_Audit::step( max( 5, min( 60, $end - time() ) ) );
					$busy = $r['result'] === 'busy' ? $busy + 1 : 0;
					if ( $busy ) {
						sleep( 5 ); // Another request is at it, or the database did not answer: up to two minutes.
					}
				} while ( ( $r['result'] === 'running' || ( $busy && $busy < 24 ) ) && time() < $end );
				WP_CLI::log( wp_json_encode( array( 'result' => $r['result'] ) + ( $busy ? array( 'why' => $r['why'] ) : array() ) + array( 'scanned' => $r['state']['scanned'], 'left_out' => $r['state']['left'], 'counts' => AITP_Audit::counts() ) ) );
				break;
			case 'list':
				$res = AITP_Audit::find( $f, 1, isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 50 );
				WP_CLI::log( wp_json_encode( $res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
				break;
			case 'repair':
				if ( ! $ids ) {
					if ( empty( $assoc['yes'] ) ) {
						WP_CLI::error( 'Give --ids, or --yes to reset every match of the filters (at most 1000).' );
					}
					$ids = AITP_Audit::ids_for( $f );
				}
				$only = array();
				if ( isset( $assoc['pages'] ) ) {
					$u    = (string) $assoc['pages'];
					$only = array_values( array_filter( array_map( 'trim', is_readable( $u ) ? preg_split( '~\R~', (string) file_get_contents( $u ) ) : explode( ',', $u ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				}
				WP_CLI::log( wp_json_encode( AITP_Audit::repair( $ids, array( 'unlinked' => ! empty( $assoc['include-unlinked'] ), 'pages' => $only ) ) ) );
				break;
			case 'quick-fix':
				$n = AITP_Audit::quick_count( false, $f['lang'] );
				if ( empty( $assoc['yes'] ) || ! $n ) {
					WP_CLI::log( wp_json_encode( array( 'repairable_by_rule' => $n, 'of_them_nothing_else_wrong' => AITP_Audit::quick_count( true, $f['lang'] ), 'changed' => 0 ) + ( $n ? array( 'note' => 'Nothing was changed. Add --yes to repair them (all languages, or --lang).' ) : array() ) ) );
					break;
				}
				$end   = time() + 60 * ( isset( $assoc['minutes'] ) ? max( 1, (int) $assoc['minutes'] ) : 10 );
				$sum   = array( 'changed' => 0, 'nothing_wrong_left' => 0, 'skipped' => array(), 'batches' => array(), 'started' => wp_date( 'Y-m-d H:i:s' ) );
				$batch = 0;
				do {
					$r     = AITP_Audit::quick_fix( 500, array( 'batch' => $batch, 'langs' => $f['lang'] !== '' ? array( $f['lang'] ) : array(), 'site_purge_later' => true ) );
					$batch = (int) $r['batch'];
					$sum['changed']            += (int) $r['fixed'];
					$sum['nothing_wrong_left'] += (int) $r['clean'];
					if ( $r['fixed'] ) {
						$sum['batches'][ $batch ] = true;
					}
					foreach ( $r['skipped'] as $k => $c ) {
						$sum['skipped'][ $k ] = ( isset( $sum['skipped'][ $k ] ) ? $sum['skipped'][ $k ] : 0 ) + (int) $c;
					}
				} while ( $r['more'] && empty( $r['busy'] ) && ! isset( $r['skipped']['backup_failed'] ) && ( $r['fixed'] || $r['skipped'] ) && time() < $end );
				$sum['batches'] = array_keys( $sum['batches'] );
				$sum['more']    = (bool) $r['more'];
				if ( $sum['changed'] ) {
					AITP_Cache_Purge::site( 'repair' ); // The rows may show on any page: the whole page cache, once.
				}
				WP_CLI::log( wp_json_encode( $sum ) );
				if ( ! empty( $r['busy'] ) ) {
					self::busy( $r['busy'] );
				} elseif ( $sum['more'] ) {
					WP_CLI::warning( 'Some are left: run the same command again.' );
				}
				break;
			case 'rollback':
				if ( ! isset( $assoc['since'] ) && empty( $args[1] ) ) {
					WP_CLI::error( 'Give the batch id, or --since=<time>.' );
				}
				self::confirm( isset( $assoc['since'] ) ? 'Put the old translations of every batch since ' . $assoc['since'] . ' back?' : 'Put the old translations of batch ' . $args[1] . ' back?', $assoc );
				if ( isset( $assoc['since'] ) ) {
					try {
						$since = ( new DateTimeImmutable( (string) $assoc['since'], wp_timezone() ) )->getTimestamp();
					} catch ( Exception $e ) {
						WP_CLI::error( 'Unreadable --since (example: "2026-11-15 09:00").' );
					}
					$end = time() + 60 * ( isset( $assoc['minutes'] ) ? max( 1, (int) $assoc['minutes'] ) : 10 );
					do {
						$r = AITP_Audit::rollback_since( $since, empty( $assoc['all'] ), max( 10, min( 120, $end - time() ) ) );
						WP_CLI::log( wp_json_encode( $r ) );
					} while ( $r['left'] && empty( $r['busy'] ) && ( $r['restored'] || ! $r['failed'] ) && time() < $end );
				} else {
					$r = AITP_Audit::rollback( (int) $args[1], array( 'only_bad' => ! empty( $assoc['only-bad'] ) ) );
					WP_CLI::log( wp_json_encode( $r ) );
				}
				if ( ! empty( $r['busy'] ) ) {
					self::busy( $r['busy'] );
				} elseif ( $r['failed'] ) {
					WP_CLI::warning( 'The database did not take ' . $r['failed'] . ' of them: run the same command again.' );
				} elseif ( ! empty( $r['left'] ) ) {
					WP_CLI::warning( count( $r['left'] ) . ' batches left: run the same command again.' );
				}
				if ( AITP_Agent::is_paused() ) {
					WP_CLI::warning( "The owner's own AI is paused, so that it does not change them again at once. To let it work again: wp aitp agent go-on" );
				}
				break;
			case 'import':
				if ( empty( $args[1] ) || ! is_readable( $args[1] ) ) {
					WP_CLI::error( 'File not readable.' );
				}
				WP_CLI::log( wp_json_encode( AITP_Audit::import( (string) file_get_contents( $args[1] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				break;
			case 'protect':
				if ( empty( $args[1] ) || ! is_readable( $args[1] ) ) {
					WP_CLI::error( 'File not readable.' );
				}
				WP_CLI::log( wp_json_encode( AITP_Audit::protect( (string) file_get_contents( $args[1] ), isset( $assoc['label'] ) ? (string) $assoc['label'] : '' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				break;
			case 'unprotect':
				if ( empty( $assoc['label'] ) ) {
					WP_CLI::error( '--label is required.' );
				}
				WP_CLI::success( AITP_Audit::unprotect( (string) $assoc['label'] ) . ' rows removed from the accepted list.' );
				break;
			case 'protected':
				WP_CLI::log( wp_json_encode( AITP_Audit::protected_lists(), JSON_PRETTY_PRINT ) );
				break;
			case 'ai-check':
				WP_CLI::log( wp_json_encode( AITP_Audit::ai_check( $ids ? $ids : AITP_Audit::ids_for( $f ), 300 ) ) );
				break;
			case 'dismiss':
				WP_CLI::success( AITP_Audit::set_finding_state( $ids, 'dismissed' ) . ' findings dismissed.' );
				break;
			case 'status':
				WP_CLI::log( wp_json_encode( array( 'state' => AITP_Audit::state(), 'counts' => AITP_Audit::counts(), 'batches' => AITP_Audit::batches( 0, 30 ) ), JSON_PRETTY_PRINT ) );
				break;
			default:
				self::unknown( $action, 'scan, status, list, repair, quick-fix, rollback, import, ai-check, dismiss, protect, unprotect, protected' );
		}
	}

	/**
	 * Batch auto repair.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | settings | start | stop | run
	 *
	 * [--enabled=<0|1>]
	 * : For "settings": allow the auto repair.
	 *
	 * [--languages=<langs>]
	 * : For "settings": comma separated (empty = all).
	 *
	 * [--batch=<n>]
	 * : For "settings": rows per batch (20-500).
	 *
	 * [--cap=<n>]
	 * : For "settings": characters per day.
	 *
	 * [--max-batches=<n>]
	 * : For "settings": batches per start (default 1; 0 = no limit).
	 *
	 * [--minutes=<minutes>]
	 * : For "run": how long to work (default 10).
	 *
	 * [--ignore-rate]
	 * : For "run": ignore the pages-per-minute limit (testing).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp autofix settings --enabled=1 --languages=de_DE --batch=100
	 *     wp aitp autofix start
	 *     wp aitp autofix run --minutes=30
	 *     wp aitp autofix stop
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function autofix( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		switch ( $action ) {
			case 'settings':
				$in = AITP_Autofix::settings();
				if ( isset( $assoc['enabled'] ) ) {
					$in['enabled'] = (bool) (int) $assoc['enabled'];
				}
				if ( isset( $assoc['languages'] ) ) {
					$in['languages'] = array_filter( explode( ',', (string) $assoc['languages'] ) );
				}
				foreach ( array( 'batch' => 'batch', 'cap' => 'cap', 'max-batches' => 'max_batches' ) as $opt => $k ) {
					if ( isset( $assoc[ $opt ] ) ) {
						$in[ $k ] = (int) $assoc[ $opt ];
					}
				}
				WP_CLI::log( wp_json_encode( AITP_Autofix::save_settings( $in ) ) );
				break;
			case 'start':
				$why = AITP_Autofix::start();
				if ( $why !== '' ) {
					WP_CLI::error( 'Cannot start: ' . $why );
				}
				WP_CLI::success( 'Auto repair started.' );
				break;
			case 'stop':
				AITP_Autofix::stop( 'manual' );
				WP_CLI::success( 'Auto repair stopped.' );
				break;
			case 'run':
				if ( ! empty( $assoc['ignore-rate'] ) ) {
					add_filter( 'option_' . AITP_Queue::SETTINGS, array( __CLASS__, 'no_rate' ) );
					add_filter( 'default_option_' . AITP_Queue::SETTINGS, array( __CLASS__, 'no_rate' ) );
				}
				$end = time() + 60 * ( isset( $assoc['minutes'] ) ? max( 1, (int) $assoc['minutes'] ) : 10 );
				do {
					$r = AITP_Autofix::step( max( 20, min( 120, $end - time() ) ) );
					if ( in_array( $r['result'], array( 'rate', 'busy' ), true ) && time() < $end ) {
						sleep( max( 1, min( (int) $r['wait'], $end - time() ) ) );
					}
				} while ( in_array( $r['result'], array( 'running', 'time', 'rate', 'busy' ), true ) && time() < $end );
				$s = $r['state'];
				unset( $s['batch']['urls'], $s['batch']['again'] );
				WP_CLI::log( wp_json_encode( array( 'result' => $r['result'], 'state' => $s ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
				break;
			case 'status':
				WP_CLI::log( wp_json_encode( array( 'settings' => AITP_Autofix::settings(), 'state' => AITP_Autofix::state() ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
				break;
			default:
				self::unknown( $action, 'status, settings, start, stop, run' );
		}
	}

	/**
	 * The owner's own AI tool (Codex, Claude Code …) translates: connect it, stop it, undo it.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | connect | disconnect | go-on | pause | limit | undo
	 *
	 * [<value>]
	 * : For "limit": texts per go (0 = no limit). For "disconnect": id of one tool (else all).
	 *
	 * [--tool=<tool>]
	 * : For "connect": codex | claude | other (default codex). Needs --user=<an administrator>;
	 * the settings for the tool are shown once.
	 *
	 * [--yes]
	 * : For "undo": do not ask (needed in scripts).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp agent connect --tool=claude --user=admin
	 *     wp aitp agent status
	 *     wp aitp agent undo --yes
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function agent( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		$value  = isset( $args[1] ) ? (string) $args[1] : '';
		$ok     = true;
		$done   = '';
		switch ( $action ) {
			case 'connect':
				if ( ! current_user_can( 'manage_options' ) ) {
					WP_CLI::error( 'Add --user=<an administrator>: the key works as long as this person may manage the site.' );
				}
				$tool = isset( $assoc['tool'] ) ? (string) $assoc['tool'] : 'codex';
				if ( ! in_array( $tool, array( 'codex', 'claude', 'other' ), true ) ) {
					self::unknown( $tool, 'codex, claude, other' );
				}
				$c = AITP_Agent::connect( $tool, get_current_user_id() );
				if ( isset( $c['error'] ) ) {
					WP_CLI::error( 'Not connected: ' . $c['error'] );
				}
				WP_CLI::log( $c['configs'][ $tool ] );
				return;
			case 'disconnect':
				$ok   = AITP_Agent::disconnect( sanitize_key( $value ) );
				$done = 'Disconnected.';
				break;
			case 'go-on':
				$ok   = AITP_Agent::go_on();
				$done = 'The AI may go on.';
				break;
			case 'pause':
				$ok   = AITP_Agent::pause();
				$done = 'Paused.';
				break;
			case 'limit':
				$ok   = AITP_Agent::set_limit( (int) $value );
				$done = (int) $value > 0 ? 'Stops after ' . (int) $value . ' texts each time.' : 'No limit.';
				break;
			case 'undo':
				if ( ! AITP_Agent::state()['batches'] ) {
					WP_CLI::success( 'There is nothing to undo.' );
					return;
				}
				self::confirm( 'Put every text the AI changed in this run back as it was?', $assoc );
				$why = AITP_Audit::out_of_reach();
				if ( $why !== '' ) {
					WP_CLI::error( $why === 'no_tp' ? 'Nothing was changed: TranslatePress is not active.' : 'Nothing was changed: the database did not answer. Run the same command again later.' );
				}
				$ok  = AITP_Agent::undo_start();
				$end = time() + HOUR_IN_SECONDS;
				while ( $ok && ! AITP_Agent::undo_step( 30 ) && time() < $end ) {
					sleep( empty( AITP_Agent::state()['undo']['stuck'] ) ? 1 : 10 );
				}
				$u    = AITP_Agent::state();
				$ok   = $ok && $u['phase'] === 'undone';
				$done = $ok ? vsprintf( 'Undone: %d put back, %d left as they are (changed or approved since), %d no longer there, %d not put back (they stay in the backup: "wp aitp audit status", then "wp aitp audit rollback <batch>").', array_merge( array( 'restored' => 0, 'kept' => 0, 'gone' => 0, 'lost' => 0 ), array_intersect_key( $u['undo'], array( 'restored' => 1, 'kept' => 1, 'gone' => 1, 'lost' => 1 ) ) ) ) : '';
				break;
			case 'status':
				$end = time() + 10 * MINUTE_IN_SECONDS;
				while ( ! AITP_Agent::count_step( 10 ) && time() < $end ) {
					usleep( 200000 );
				}
				$s   = AITP_Agent::state();
				$out = array_intersect_key( $s, array_flip( array( 'phase', 'halt', 'trusted', 'limit', 'leg', 'fixed', 'added', 'copied', 'rule', 'back', 'gave_up', 'bad', 'batches', 'lang', 'last', 'undo' ) ) );
				$out = array( 'allowed' => AITP_Agent::enabled(), 'stage' => AITP_Agent::stage() ) + $out + array(
					'todo'  => AITP_Agent::todo( $s ),
					'tools' => array_map( function ( $k ) { return array_intersect_key( $k, array_flip( array( 'id', 'tool', 'client', 'made', 'used', 'by' ) ) ); }, AITP_Agent::keys() ),
				);
				WP_CLI::log( wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
				return;
			default:
				self::unknown( $action, 'status, connect, disconnect, go-on, pause, limit, undo' );
		}
		if ( ! $ok ) {
			WP_CLI::error( 'Another request is at work; try again in a moment.' );
		}
		WP_CLI::success( $done );
	}

	/**
	 * Page mapping: which page-text rows each translated page shows (read-only visits:
	 * nothing is translated or saved).
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : start | run | stop | status | list | export | clear
	 *
	 * [--urls=<urls>]
	 * : For "start": default-language addresses, comma separated, or a file with one per line.
	 * Without it every page of the backfill queue's page list is mapped.
	 *
	 * [--languages=<languages>]
	 * : For "start" and "list": languages, comma separated (default all).
	 *
	 * [--sample]
	 * : For "start": only a sample of one language (--languages): the home page and two
	 * pages of each kind, at most 24, leaving out pages read in the last 7 days.
	 *
	 * [--minutes=<minutes>]
	 * : For "run": how long to work (default 10).
	 *
	 * [--ignore-rate]
	 * : For "run": no pause between pages (testing).
	 *
	 * [--pages=<ids>]
	 * : For "export": mapped page ids, comma separated (default all).
	 *
	 * [--file=<file>]
	 * : For "export": write the candidate list to this file instead of the screen.
	 *
	 * [--yes]
	 * : For "clear": do not ask (needed in scripts).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp map start --urls=https://example.com/,https://example.com/shop/
	 *     wp aitp map start --sample --languages=fr_FR
	 *     wp aitp map run --minutes=15
	 *     wp aitp map list
	 *     wp aitp map export --pages=1,2,3 --file=candidates.json
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function map( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		$langs  = isset( $assoc['languages'] ) ? array_filter( explode( ',', (string) $assoc['languages'] ) ) : array();
		switch ( $action ) {
			case 'start':
				$urls  = array();
				$items = null;
				if ( ! empty( $assoc['sample'] ) ) {
					if ( count( $langs ) !== 1 ) {
						WP_CLI::error( '--sample needs one language: --languages=fr_FR' );
					}
					$items = AITP_Pagemap::sample_plan( reset( $langs ) );
				} elseif ( isset( $assoc['urls'] ) ) {
					$u    = (string) $assoc['urls'];
					$urls = is_readable( $u ) ? preg_split( '~\R~', (string) file_get_contents( $u ) ) : explode( ',', $u ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				}
				$r = AITP_Pagemap::start( $urls, $langs, $items );
				if ( $r['error'] !== '' ) {
					WP_CLI::error( 'Cannot start: ' . $r['error'] . ( $r['bad'] ? ' (not usable: ' . implode( ', ', $r['bad'] ) . ')' : '' ) );
				}
				WP_CLI::success( sprintf( '%d pages to map.', $r['pages'] ) . ( $r['bad'] ? ' Not usable: ' . implode( ', ', $r['bad'] ) : '' ) );
				break;
			case 'run':
				if ( ! empty( $assoc['ignore-rate'] ) ) {
					AITP_Pagemap::$gap = 0;
				}
				$end = time() + 60 * ( isset( $assoc['minutes'] ) ? max( 1, (int) $assoc['minutes'] ) : 10 );
				do {
					$r = AITP_Pagemap::step( max( 20, min( 120, $end - time() ) ) );
					if ( in_array( $r['result'], array( 'running', 'busy' ), true ) && $r['wait'] && time() < $end ) {
						sleep( max( 1, min( (int) $r['wait'], $end - time() ) ) );
					}
				} while ( in_array( $r['result'], array( 'running', 'busy' ), true ) && time() < $end );
				$s = $r['state'];
				WP_CLI::log( wp_json_encode( array( 'result' => $r['result'], 'status' => $s['status'], 'done' => $s['i'], 'pages' => (int) $s['total'], 'ok' => $s['ok'], 'failed' => $s['failed'] ) ) );
				break;
			case 'stop':
				AITP_Pagemap::stop();
				WP_CLI::success( 'Page mapping stopped.' );
				break;
			case 'list':
				$res = AITP_Pagemap::pages( array( 'lang' => $langs ? reset( $langs ) : '', 'per_page' => 1000 ) );
				foreach ( $res['rows'] as &$r ) {
					unset( $r['ukey'] );
				}
				unset( $r );
				WP_CLI::log( wp_json_encode( $res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				break;
			case 'export':
				$ids  = isset( $assoc['pages'] ) ? array_map( 'intval', explode( ',', (string) $assoc['pages'] ) ) : array();
				$json = wp_json_encode( AITP_Pagemap::export( $ids ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( ! empty( $assoc['file'] ) ) {
					file_put_contents( (string) $assoc['file'], $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					WP_CLI::success( 'Written to ' . $assoc['file'] );
				} else {
					WP_CLI::log( $json );
				}
				break;
			case 'clear':
				self::confirm( 'Forget the page map?', $assoc );
				AITP_Pagemap::clear();
				WP_CLI::success( 'Page map cleared (TranslatePress data untouched).' );
				break;
			case 'status':
				$s = AITP_Pagemap::state();
				WP_CLI::log( wp_json_encode( array( 'status' => $s['status'], 'reason' => $s['reason'], 'done' => $s['i'], 'pages' => (int) $s['total'], 'ok' => $s['ok'], 'failed' => $s['failed'] ) ) );
				break;
			default:
				self::unknown( $action, 'start, run, stop, status, list, export, clear' );
		}
	}

	/**
	 * Test journal: record what this engine translates, undo it after a test.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : start | stop | status | undo | new-rows
	 *
	 * [--label=<label>]
	 * : For "start": name of the test.
	 *
	 * [--file=<file>]
	 * : For "new-rows": write the rows to this file instead of the screen.
	 *
	 * [--yes]
	 * : For "undo": do not ask (needed in scripts).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp journal start --label="staging test"
	 *     wp aitp journal stop
	 *     wp aitp journal undo --yes
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function journal( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		switch ( $action ) {
			case 'start':
				$why = AITP_Journal::start( isset( $assoc['label'] ) ? (string) $assoc['label'] : '' );
				if ( $why !== '' ) {
					WP_CLI::error( 'Cannot start: ' . $why );
				}
				WP_CLI::success( 'Test journal on.' );
				break;
			case 'stop':
				AITP_Journal::stop();
				WP_CLI::success( 'Test journal off.' );
				break;
			case 'undo':
				self::confirm( 'Put back every translation recorded in the test journal?', $assoc );
				WP_CLI::log( wp_json_encode( AITP_Journal::undo() ) );
				break;
			case 'new-rows':
				$json = wp_json_encode( array( 'rows' => AITP_Journal::new_rows() ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
				if ( ! empty( $assoc['file'] ) ) {
					file_put_contents( (string) $assoc['file'], $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					WP_CLI::success( 'Written to ' . $assoc['file'] );
				} else {
					WP_CLI::log( $json );
				}
				break;
			case 'status':
				$s = AITP_Journal::state();
				unset( $s['max'] );
				WP_CLI::log( wp_json_encode( array( 'state' => $s ) + AITP_Journal::summary() ) );
				break;
			default:
				self::unknown( $action, 'start, stop, status, undo, new-rows' );
		}
	}

	/**
	 * Multilingual sitemap sync.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | read | import | undo | mode | feed
	 *
	 * [<value>]
	 * : For "import": a CSV file on this server. For "undo": a batch id. For "mode": observe | sync. For "feed": a repair batch number.
	 *
	 * [--apply]
	 * : For "import": record after checking the whole file (default: only check).
	 *
	 * [--yes]
	 * : For "undo" and "mode sync": do not ask.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aitp sitemap status
	 *     wp aitp sitemap read
	 *     wp aitp sitemap import /tmp/records.csv
	 *     wp aitp sitemap import /tmp/records.csv --apply
	 *     wp aitp sitemap undo 0b8f6c1e-3b0a-4c59-9d43-6c2b2a8f0e11 --yes
	 *     wp aitp sitemap mode observe
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function sitemap( $args, $assoc ) {
		self::sitemap_run( isset( $args[0] ) ? (string) $args[0] : 'status', isset( $args[1] ) ? (string) $args[1] : '', (array) $assoc );
	}

	/**
	 * @param string $action Action.
	 * @param string $value  File, batch or mode.
	 * @param array  $assoc  Named arguments.
	 */
	public static function sitemap_run( $action, $value, array $assoc ) {
		$state = AITP_Sitemap::ensure();
		if ( $action === 'status' ) {
			$out = array( 'state' => $state, 'missing' => $state === 'missing' ? AITP_Sitemap::missing() : array() );
			if ( $state === 'ready' ) {
				$store = AITP_Sitemap::store();
				$out  += array(
					'mode'     => $store->active() ? 'sync' : 'observe',
					'shards'   => count( $store->maps() ),
					'routes'   => $store->stats(),
					'verified' => count( $store->dates() ),
					'auto'     => AITP_Sitemap::settings()['auto'],
					'pending'  => AITP_Sitemap_Feed::pending_count(),
				);
			}
			WP_CLI::log( wp_json_encode( $out ) );
			return;
		}
		if ( $state !== 'ready' ) {
			WP_CLI::error( 'Sitemap sync is not running here: ' . $state . ( $state === 'missing' ? ' (' . implode( ', ', AITP_Sitemap::missing() ) . ')' : '' ) );
		}
		switch ( $action ) {
			case 'read':
				$s = AITP_Sitemap_Scan::run();
				unset( $s['list'] );
				WP_CLI::log( wp_json_encode( $s + array( 'shards' => count( AITP_Sitemap::store()->maps() ) ) ) );
				break;
			case 'import':
				$path = realpath( $value );
				if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > AITP_Admin_Sitemap::MAX_CSV ) {
					WP_CLI::error( 'Give a readable CSV file on this server, at most 2 MB.' );
				}
				$fp = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				try {
					$rows = AITP_Sitemap_Logic::csv( $fp );
				} catch ( AITP_Sitemap_Error $e ) {
					WP_CLI::error( AITP_Sitemap::explain( $e->reason, $e->row_line, $e->detail ) );
				} finally {
					if ( is_resource( $fp ) ) {
						fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}
				}
				$plan = AITP_Sitemap::record( $rows, 'cli', true );
				if ( is_wp_error( $plan ) ) {
					WP_CLI::error( $plan->get_error_message() );
				}
				$stats = array(
					'mode'      => AITP_Sitemap::store()->active() ? 'sync' : 'observe',
					'rows'      => count( $rows ),
					'add'       => count( $plan['add'] ),
					'day_only'  => array_sum( array_column( $plan['add'], 'day_only' ) ),
					'effective' => $plan['effective'],
					'repeat'    => $plan['repeat'],
					'older'     => $plan['older'],
				);
				if ( isset( $assoc['apply'] ) ) {
					$done = AITP_Sitemap::record( $rows, 'cli', false, $plan['token'] );
					if ( is_wp_error( $done ) ) {
						WP_CLI::error( $done->get_error_message() );
					}
					$stats += $done;
				} else {
					$stats['preview'] = true;
				}
				WP_CLI::log( wp_json_encode( $stats ) );
				break;
			case 'undo':
				self::confirm( 'Take the records of this batch back?', $assoc );
				$n = AITP_Sitemap::undo( $value );
				if ( is_wp_error( $n ) ) {
					WP_CLI::error( $n->get_error_message() );
				}
				WP_CLI::success( $n . ' records taken back.' );
				break;
			case 'mode':
				if ( ! in_array( $value, array( 'observe', 'sync' ), true ) ) {
					WP_CLI::error( 'Give "observe" or "sync".' );
				}
				if ( $value === 'sync' ) {
					self::confirm( 'Let the dates in the sitemap follow the records?', $assoc );
				}
				$r = AITP_Sitemap::set_mode( $value === 'sync' );
				if ( is_wp_error( $r ) ) {
					WP_CLI::error( $r->get_error_message() );
				}
				WP_CLI::success( 'Mode: ' . $value );
				break;
			case 'feed':
				WP_CLI::log( wp_json_encode( AITP_Sitemap_Feed::feed( (int) $value ) ) );
				break;
			default:
				self::unknown( $action, 'status, read, import, undo, mode, feed' );
		}
	}

	/**
	 * @param mixed $v Settings.
	 * @return mixed
	 */
	public static function no_rate( $v ) {
		if ( is_array( $v ) ) {
			$v['per_minute'] = 6000;
		}
		return $v;
	}
}

/**
 * "wp amss …": the commands of the stand-alone plugin "Alan Multilingual Sitemap Sync", for
 * scripts written for it. Registered only while that plugin's files are not on the site.
 */
final class AITP_CLI_Amss {

	/**
	 * Check a CSV of records and optionally record them.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Readable CSV file on this server.
	 *
	 * [--apply]
	 * : Record after checking the whole file.
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function import( $args, $assoc ) {
		AITP_CLI::sitemap_run( 'import', isset( $args[0] ) ? (string) $args[0] : '', (array) $assoc );
	}

	/** Show counts. */
	public function status() {
		AITP_CLI::sitemap_run( 'status', '', array() );
	}

	/**
	 * Take one batch of records back.
	 *
	 * ## OPTIONS
	 *
	 * <batch>
	 * : Batch id.
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public function undo( $args, $assoc ) {
		AITP_CLI::sitemap_run( 'undo', isset( $args[0] ) ? (string) $args[0] : '', (array) $assoc );
	}
}

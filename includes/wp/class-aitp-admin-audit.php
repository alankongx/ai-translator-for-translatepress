<?php
/**
 * "Audit & repair" tab: scan stored translations, review findings, reset selected rows
 * (with backup), roll back a repair, import a candidate list, optional AI check.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Admin_Audit {

	/** Hooks. */
	public static function boot() {
		add_action( 'admin_post_aitp_audit', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_aitp_audit_backup', array( __CLASS__, 'download_backup' ) );
		add_action( 'wp_ajax_aitp_audit_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_aitp_autofix_step', array( __CLASS__, 'ajax_autofix_step' ) );
	}

	/**
	 * @param array $args Query args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return AITP_Admin::url( 'audit', $args );
	}

	/** @return array Filters from the request. */
	private static function filters() {
		$f = array();
		foreach ( array( 'lang', 'severity', 'tier', 'code', 'state', 'ai', 'source', 'kind' ) as $k ) {
			// phpcs:ignore WordPress.Security.NonceVerification
			$v       = isset( $_REQUEST[ 'f_' . $k ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ 'f_' . $k ] ) ) : '';
			$f[ $k ] = preg_match( '~^[A-Za-z0-9_:\-]{0,40}$~', $v ) ? $v : '';
		}
		return $f;
	}

	/**
	 * Filters as the queries take them: open findings show only "certainly wrong" unless
	 * another level is chosen; "all" means every level.
	 *
	 * @param array $f Filters from the request.
	 * @return array
	 */
	private static function effective( array $f ) {
		$open = ! isset( $f['state'] ) || $f['state'] === '' || $f['state'] === 'open';
		if ( ! isset( $f['tier'] ) || $f['tier'] === '' ) {
			$f['tier'] = $open ? AITP_Audit_Logic::TIER_A : '';
		} elseif ( $f['tier'] === 'all' ) {
			$f['tier'] = '';
		}
		return $f;
	}

	/**
	 * @param string $t Tier.
	 * @return string
	 */
	public static function tier_label( $t ) {
		$map = array(
			AITP_Audit_Logic::TIER_A   => __( 'Certainly wrong', 'ai-translator-for-translatepress' ),
			AITP_Audit_Logic::TIER_B   => __( 'A person should look', 'ai-translator-for-translatepress' ),
			AITP_Audit_Logic::TIER_REF => __( 'For reference', 'ai-translator-for-translatepress' ),
			'all'                      => __( 'All levels', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $t ] ) ? $map[ $t ] : $t;
	}

	/**
	 * @param array $f Filters.
	 * @return array Query args.
	 */
	private static function filter_args( array $f ) {
		$a = array();
		foreach ( $f as $k => $v ) {
			if ( $v !== '' ) {
				$a[ 'f_' . $k ] = $v;
			}
		}
		return $a;
	}

	/**
	 * @param string $s Severity.
	 * @return string
	 */
	public static function severity_label( $s ) {
		$map = array(
			'error'   => __( 'Wrong', 'ai-translator-for-translatepress' ),
			'suspect' => __( 'Probably misplaced', 'ai-translator-for-translatepress' ),
			'review'  => __( 'Check meaning', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $s ] ) ? $map[ $s ] : $s;
	}

	/**
	 * @param string $s Finding state.
	 * @return string
	 */
	public static function state_label( $s ) {
		$map = array(
			'open'      => __( 'Open', 'ai-translator-for-translatepress' ),
			'fixed'     => __( 'Reset, waiting for new translation', 'ai-translator-for-translatepress' ),
			'dismissed' => __( 'Dismissed', 'ai-translator-for-translatepress' ),
			'changed'   => __( 'Changed since the scan', 'ai-translator-for-translatepress' ),
			'accepted'  => __( 'Accepted (reviewed, never repaired)', 'ai-translator-for-translatepress' ),
			'all'       => __( 'All', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $s ] ) ? $map[ $s ] : $s;
	}

	/**
	 * @param string $s AI verdict.
	 * @return string
	 */
	public static function ai_label( $s ) {
		$map = array(
			''         => '',
			'match'    => __( 'AI: matches', 'ai-translator-for-translatepress' ),
			'mismatch' => __( 'AI: does not match', 'ai-translator-for-translatepress' ),
			'unsure'   => __( 'AI: unsure', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $s ] ) ? $map[ $s ] : $s;
	}

	/**
	 * @param string $why Skip reason.
	 * @return string
	 */
	private static function skip_label( $why ) {
		$map = array(
			'changed'       => __( 'changed since the scan', 'ai-translator-for-translatepress' ),
			'manual'        => __( 'translated manually', 'ai-translator-for-translatepress' ),
			'missing'       => __( 'row no longer exists (TranslatePress "Optimize database" may have removed it)', 'ai-translator-for-translatepress' ),
			'not_here'      => __( 'not in the translation table of this language now (deleted, or the site has another main language); the old text is kept in the backup', 'ai-translator-for-translatepress' ),
			'not_saved'     => __( 'the database did not take it', 'ai-translator-for-translatepress' ),
			'untranslated'  => __( 'already untranslated', 'ai-translator-for-translatepress' ),
			'not_open'      => __( 'not open', 'ai-translator-for-translatepress' ),
			'accepted'      => __( 'on the accepted list', 'ai-translator-for-translatepress' ),
			'engine_not_selected' => __( 'nothing reset: TranslatePress is not using the AI Translator engine, so another engine would translate these rows again', 'ai-translator-for-translatepress' ),
			'backup_failed' => __( 'backup failed', 'ai-translator-for-translatepress' ),
			'no_page'       => __( 'on no known page (not reset)', 'ai-translator-for-translatepress' ),
			'outside_pages' => __( 'not on any page of the given list (not reset)', 'ai-translator-for-translatepress' ),
			'newer_batch'   => __( 'also reset by a newer repair that is not rolled back yet (roll that one back first, then this one again)', 'ai-translator-for-translatepress' ),
			'automatic_off'   => __( 'nothing reset: automatic translation is off in TranslatePress, so the rows would stay untranslated', 'ai-translator-for-translatepress' ),
			'not_configured'  => __( 'nothing reset: API key or model missing', 'ai-translator-for-translatepress' ),
			'month_cap'       => __( 'nothing reset: there is no room for this many under this month\'s spending limit; raise the limit on the home page, or choose fewer', 'ai-translator-for-translatepress' ),
			'provider_paused' => __( 'nothing reset: the AI provider is failing and translation is paused; try again when it is back', 'ai-translator-for-translatepress' ),
			'language_paused' => __( 'not reset: translation of this language is paused after provider errors', 'ai-translator-for-translatepress' ),
			'tp_keeps'        => __( 'not reset: TranslatePress keeps such text untranslated (addresses, numbers), so it would come back the same', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $why ] ) ? $map[ $why ] : $why;
	}

	/**
	 * @param array $skipped reason => count.
	 * @return string
	 */
	private static function skipped_text( array $skipped ) {
		$parts = array();
		foreach ( $skipped as $why => $n ) {
			$parts[] = self::skip_label( $why ) . ': ' . number_format_i18n( $n );
		}
		return implode( ', ', $parts );
	}

	/** Render the tab. */
	public static function render() {
		$s      = AITP_Audit::state();
		$set    = AITP_Audit::settings();
		$counts = AITP_Audit::counts();

		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'Checks translations TranslatePress already stored (machine translations only) with the same rules used before saving new ones. Nothing is changed by a check. Rows you choose can be set back to "not translated" – they are backed up first and translated again through the backfill queue. Manual translations are never touched.', 'ai-translator-for-translatepress' ) . '</p>';
		self::render_last_action();

		// Overview.
		$labels = array(
			'idle'    => __( 'not run yet', 'ai-translator-for-translatepress' ),
			'running' => __( 'running', 'ai-translator-for-translatepress' ),
			'stopped' => __( 'stopped', 'ai-translator-for-translatepress' ),
			'done'    => __( 'finished', 'ai-translator-for-translatepress' ),
		);
		echo '<h2>' . esc_html__( 'Check', 'ai-translator-for-translatepress' ) . '</h2><table class="widefat striped aitp-kv"><tbody>';
		$state = isset( $labels[ $s['status'] ] ) ? $labels[ $s['status'] ] : $s['status'];
		if ( $s['status'] === 'running' && $s['tables'] ) {
			/* translators: 1: table number, 2: number of tables */
			$state .= ' — ' . sprintf( __( 'table %1$s of %2$s', 'ai-translator-for-translatepress' ), number_format_i18n( min( count( $s['tables'] ), $s['ti'] + 1 ) ), number_format_i18n( count( $s['tables'] ) ) );
		}
		self::kv( __( 'State', 'ai-translator-for-translatepress' ), $state );
		self::kv( __( 'Machine translations checked', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['scanned'] ) );
		self::kv( __( 'Started', 'ai-translator-for-translatepress' ), $s['started'] ? wp_date( 'Y-m-d H:i', (int) $s['started'] ) : '—' );
		self::kv( __( 'Finished', 'ai-translator-for-translatepress' ), $s['finished'] ? wp_date( 'Y-m-d H:i', (int) $s['finished'] ) : '—' );
		if ( $s['left'] ) {
			self::kv( __( 'Left out, because the database kept not answering (what was found there before is still listed)', 'ai-translator-for-translatepress' ), implode( ', ', array_map( array( __CLASS__, 'left_label' ), $s['left'] ) ) );
		}
		/* translators: %s: findings for reference only */
		self::kv( __( 'Open findings', 'ai-translator-for-translatepress' ), number_format_i18n( $counts['open'] ) . ( $counts['ref'] ? ' ' . sprintf( __( '(plus %s for reference only)', 'ai-translator-for-translatepress' ), number_format_i18n( $counts['ref'] ) ) : '' ) );
		if ( $counts['accepted'] ) {
			echo '<tr><td>' . esc_html__( 'Findings on the accepted list (never repaired)', 'ai-translator-for-translatepress' ) . '</td><td><a href="' . esc_url( self::url( array( 'f_state' => 'accepted' ) ) ) . '">' . esc_html( number_format_i18n( $counts['accepted'] ) ) . '</a></td></tr>';
		}
		echo '</tbody></table>';

		echo '<p>';
		if ( $s['status'] === 'running' ) {
			self::button( 'stop', __( 'Stop check', 'ai-translator-for-translatepress' ), 'secondary' );
			echo '</p><p><button type="button" class="button" id="aitp-audit-live" data-label-stop="' . esc_attr__( 'Stop advancing from this page', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Advance the check from this page now', 'ai-translator-for-translatepress' ) . '</button> <span id="aitp-audit-live-status" class="description"></span>';
		} else {
			self::button( 'scan', $s['status'] === 'idle' ? __( 'Start check', 'ai-translator-for-translatepress' ) : __( 'Check again', 'ai-translator-for-translatepress' ), 'primary' );
		}
		echo '</p>';

		if ( $counts['tiers'] ) {
			// Certainly wrong: repaired by "reset all" and the auto repair; a person should look:
			// only when selected; for reference: folded away, not counted as open.
			$cell = function ( $lang, $tier, $n ) {
				return $n ? '<a href="' . esc_url( self::url( array( 'f_lang' => $lang, 'f_tier' => $tier ) ) ) . '">' . esc_html( number_format_i18n( $n ) ) . '</a>' : '0';
			};
			ksort( $counts['tiers'] );
			echo '<div class="aitp-scroll"><table class="widefat striped" style="max-width:820px;"><thead><tr><th>' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html( self::tier_label( AITP_Audit_Logic::TIER_A ) ) . '</th><th>' . esc_html( self::tier_label( AITP_Audit_Logic::TIER_B ) ) . '</th></tr></thead><tbody>';
			foreach ( $counts['tiers'] as $lang => $by ) {
				echo '<tr><td>' . esc_html( AITP_Admin::language_label( $lang ) ) . '</td>';
				foreach ( array( AITP_Audit_Logic::TIER_A, AITP_Audit_Logic::TIER_B ) as $k ) {
					echo '<td>' . $cell( $lang, $k, isset( $by[ $k ] ) ? (int) $by[ $k ] : 0 ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cell.
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
			echo '<p class="description" style="max-width:820px;">' . esc_html__( '"Certainly wrong": empty, English stored, cut short, sentences or links missing and the like; only these are reset by "Reset all" and by the auto repair. "A person should look": sizes, model numbers, number formats, possible misplacements, meaning checks and structured data; they are reset only when you select them.', 'ai-translator-for-translatepress' ) . '</p>';
			if ( $counts['ref'] ) {
				/* translators: %s: findings */
				echo '<details style="max-width:820px;margin:0 0 12px;"><summary>' . esc_html( sprintf( __( 'For reference only: %s (not counted as open)', 'ai-translator-for-translatepress' ), number_format_i18n( $counts['ref'] ) ) ) . '</summary><p>';
				$parts = array();
				foreach ( $counts['tiers'] as $lang => $by ) {
					if ( ! empty( $by[ AITP_Audit_Logic::TIER_REF ] ) ) {
						$parts[] = esc_html( AITP_Admin::language_label( $lang ) ) . ': ' . $cell( $lang, AITP_Audit_Logic::TIER_REF, (int) $by[ AITP_Audit_Logic::TIER_REF ] );
					}
				}
				echo implode( ' · ', $parts ) . '</p><p class="description">' . esc_html__( 'Rows near a run of wrong rows that look fine on their own. Look at them only when a page still shows misplaced text.', 'ai-translator-for-translatepress' ) . '</p></details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			}
		}

		self::render_autofix();
		self::render_list( $set );
		self::render_purge();
		self::render_batches();
		self::render_import();
		self::render_settings( $set );
	}

	/**
	 * @param string $key What a check left out: kind:lang, or kind:lang:shared (see AITP_Audit::stuck()).
	 * @return string
	 */
	private static function left_label( $key ) {
		list( $kind, $lang, $part ) = array_pad( explode( ':', (string) $key ), 3, '' );
		$out                        = AITP_Admin::language_label( $lang ) . ( $kind === 'gettext' ? ' · ' . __( 'interface', 'ai-translator-for-translatepress' ) : '' );
		return $part === '' ? $out : $out . ' (' . __( 'only the search for one translation used for unlike originals', 'ai-translator-for-translatepress' ) . ')';
	}

	/**
	 * @param string $r Stop or wait reason of the auto repair.
	 * @return string
	 */
	public static function autofix_reason( $r ) {
		$map = array(
			''                    => '',
			'manual'              => __( 'stopped by a person', 'ai-translator-for-translatepress' ),
			'disabled'            => __( 'the switch is off', 'ai-translator-for-translatepress' ),
			'engine_not_selected' => __( 'TranslatePress is not using the AI Translator engine', 'ai-translator-for-translatepress' ),
			'automatic_off'       => __( 'automatic translation is off in TranslatePress', 'ai-translator-for-translatepress' ),
			'not_configured'      => __( 'API key or model missing', 'ai-translator-for-translatepress' ),
			'no_scan'             => __( 'run a full check first', 'ai-translator-for-translatepress' ),
			'scan_running'        => __( 'a check is running; wait until it has finished', 'ai-translator-for-translatepress' ),
			'agent_busy'          => __( 'your own AI is translating; pause it on the home page first', 'ai-translator-for-translatepress' ),
			'too_many_failures'   => __( 'more than 5% of the last batch is still wrong or untranslated', 'ai-translator-for-translatepress' ),
			'english_saved'       => __( 'English was stored as a translation in the last batch', 'ai-translator-for-translatepress' ),
			'visit_failed'        => __( 'pages of the batch could not be loaded (loopback, cache or server error)', 'ai-translator-for-translatepress' ),
			'visit_signature'     => __( 'internal visit signature not accepted (nothing was translated or saved)', 'ai-translator-for-translatepress' ),
			'rolled_back'         => __( 'the current batch was rolled back', 'ai-translator-for-translatepress' ),
			'no_pages'            => __( 'no page address found for the batch', 'ai-translator-for-translatepress' ),
			'backup_failed'       => __( 'backup failed', 'ai-translator-for-translatepress' ),
			'not_saved'           => __( 'the database did not take it', 'ai-translator-for-translatepress' ),
			'provider_breaker'    => __( 'the AI provider is failing (engine paused)', 'ai-translator-for-translatepress' ),
			'cap'                 => __( 'daily character cap of the auto repair reached; continues tomorrow', 'ai-translator-for-translatepress' ),
			'month_cap'           => __( 'monthly spending limit reached (rows not translated yet were put back); goes on next month, or when the limit is raised', 'ai-translator-for-translatepress' ),
			'tp_limit'            => __( 'TranslatePress daily limit (minus the share kept for visitors) reached; continues tomorrow', 'ai-translator-for-translatepress' ),
			'quota'               => __( 'TranslatePress daily limit reached; continues tomorrow', 'ai-translator-for-translatepress' ),
			'max_batches'         => __( 'the number of batches set for one start is done', 'ai-translator-for-translatepress' ),
			'visit_check'         => __( 'a test load of a page before the next batch failed (nothing was reset)', 'ai-translator-for-translatepress' ),
			'busy'                => __( 'a repair, rollback or undo is running', 'ai-translator-for-translatepress' ),
			'provider_paused'     => __( 'the AI provider is failing (engine paused)', 'ai-translator-for-translatepress' ),
			'many_left'           => __( 'more than half of the last batch was not translated, and the engine refused none of it: the pages visited probably do not show these rows', 'ai-translator-for-translatepress' ),
			'no_page'             => __( 'the rows left are on no known page', 'ai-translator-for-translatepress' ),
			'search_cut'          => __( 'the server ended the search for the pages of the rows left; start again to go on', 'ai-translator-for-translatepress' ),
			'language_paused'     => __( 'translation of the language of the next batch is paused after provider errors', 'ai-translator-for-translatepress' ),
		);
		if ( isset( $map[ $r ] ) ) {
			return $map[ $r ];
		}
		if ( strpos( $r, 'provider_' ) === 0 ) {
			/* translators: %s: provider error */
			return sprintf( __( 'AI provider error: %s', 'ai-translator-for-translatepress' ), AITP_Admin::code_label( substr( $r, 9 ) ) );
		}
		return $r;
	}

	/** Batch auto repair. */
	private static function render_autofix() {
		$set   = AITP_Autofix::settings();
		$s     = AITP_Autofix::state();
		$langs = AITP_Queue::tp_languages();
		echo '<h2>' . esc_html__( 'Batch auto repair', 'ai-translator-for-translatepress' ) . '</h2>';
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'Off by default. Works through "certainly wrong" findings of page text one batch at a time: backs up and resets one batch, visits only the pages that show those strings until they are translated again, checks the new translations, and starts the next batch only when the batch came out clean. It stops by itself when more than 5% of a batch is still wrong or untranslated, when English is stored as a translation, on provider errors or failed page loads, when TranslatePress no longer uses this engine, or when a batch is rolled back. "A person should look" and "for reference" findings, the accepted list, manual translations, structured data and interface text are never touched. Every batch can be rolled back under "Repairs". Try a few batches by hand first.', 'ai-translator-for-translatepress' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="autofix_settings">';
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th>' . esc_html__( 'Switch', 'ai-translator-for-translatepress' ) . '</th><td><label><input type="checkbox" name="x[enabled]" value="1"' . checked( $set['enabled'], true, false ) . '> ' . esc_html__( 'Allow the batch auto repair', 'ai-translator-for-translatepress' ) . '</label></td></tr>';
		echo '<tr><th>' . esc_html__( 'Languages', 'ai-translator-for-translatepress' ) . '</th><td>';
		foreach ( $langs as $l ) {
			echo '<label style="margin-right:12px;"><input type="checkbox" name="x[languages][]" value="' . esc_attr( $l ) . '"' . checked( in_array( $l, $set['languages'], true ), true, false ) . '> ' . esc_html( AITP_Admin::language_label( $l ) ) . '</label>';
		}
		echo '<br><span class="description">' . esc_html__( 'None ticked = all languages, one language after another.', 'ai-translator-for-translatepress' ) . '</span></td></tr>';
		/* translators: 1: smallest, 2: largest batch */
		echo '<tr><th>' . esc_html__( 'Rows per batch', 'ai-translator-for-translatepress' ) . '</th><td><input type="number" name="x[batch]" aria-label="' . esc_attr__( 'Rows per batch', 'ai-translator-for-translatepress' ) . '" min="' . (int) AITP_Autofix_Logic::MIN_BATCH . '" max="' . (int) AITP_Autofix_Logic::MAX_BATCH . '" value="' . (int) $set['batch'] . '" class="small-text"> <span class="description">' . esc_html( sprintf( __( '%1$s–%2$s; smaller batches stop sooner when something goes wrong.', 'ai-translator-for-translatepress' ), number_format_i18n( AITP_Autofix_Logic::MIN_BATCH ), number_format_i18n( AITP_Autofix_Logic::MAX_BATCH ) ) ) . '</span></td></tr>';
		echo '<tr><th>' . esc_html__( 'Batches per start', 'ai-translator-for-translatepress' ) . '</th><td><input type="number" name="x[max_batches]" aria-label="' . esc_attr__( 'Batches per start', 'ai-translator-for-translatepress' ) . '" min="0" max="1000" value="' . (int) $set['max_batches'] . '" class="small-text"> <span class="description">' . esc_html__( 'Stops by itself after this many batches; 0 = no limit. Use 1 while trying it out.', 'ai-translator-for-translatepress' ) . '</span></td></tr>';
		echo '<tr><th>' . esc_html__( 'Characters per day', 'ai-translator-for-translatepress' ) . '</th><td><input type="number" name="x[cap]" aria-label="' . esc_attr__( 'Characters per day', 'ai-translator-for-translatepress' ) . '" min="1" value="' . (int) $set['cap'] . '" class="regular-text" style="width:140px;"> <span class="description">' . esc_html__( 'Own cap of the auto repair (default: half the TranslatePress daily limit). The TranslatePress limit and the share kept for visitors apply as well.', 'ai-translator-for-translatepress' ) . '</span></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save', 'ai-translator-for-translatepress' ), 'secondary', 'submit', true, array( 'id' => 'aitp-save-autofix' ) );
		echo '</form>';

		if ( ! $set['enabled'] && $s['status'] === 'idle' ) {
			return;
		}
		$labels = array(
			'idle'    => __( 'not started', 'ai-translator-for-translatepress' ),
			'running' => __( 'running', 'ai-translator-for-translatepress' ),
			'stopped' => __( 'stopped', 'ai-translator-for-translatepress' ),
			'done'    => __( 'finished — nothing left it may repair', 'ai-translator-for-translatepress' ),
		);
		echo '<table class="widefat striped aitp-kv"><tbody>';
		$state = isset( $labels[ $s['status'] ] ) ? $labels[ $s['status'] ] : $s['status'];
		if ( $s['status'] === 'stopped' && $s['reason'] === 'no_page' ) {
			/* translators: %s: rows */
			$state .= ' — ' . sprintf( __( '%s rows that are certainly wrong are on no known page: map the pages that show them (tab "Page map & test journal"), or select and reset them by hand', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['left']['no_page'] ) );
		} elseif ( $s['status'] === 'stopped' && $s['reason'] !== '' ) {
			$state .= ' — ' . self::autofix_reason( $s['reason'] );
		}
		if ( $s['status'] === 'running' && time() < (int) $s['wait_until'] ) {
			/* translators: 1: reason, 2: time */
			$state .= ' — ' . sprintf( __( 'waiting: %1$s (until %2$s)', 'ai-translator-for-translatepress' ), self::autofix_reason( $s['wait_reason'] ), wp_date( 'Y-m-d H:i', (int) $s['wait_until'] ) );
		}
		if ( $s['status'] === 'running' ) {
			$state .= AITP_Admin::cron_late( wp_next_scheduled( AITP_Autofix::CRON ) );
		}
		self::kv( __( 'State', 'ai-translator-for-translatepress' ), $state );
		$h0 = $s['history'] ? $s['history'][0] : null;
		if ( $h0 && in_array( $s['status'], array( 'stopped', 'done' ), true ) && (int) $h0['time'] >= (int) $s['started'] ) {
			// What the last batch left, in numbers (shown when the run ended).
			/* translators: 1: rows passing, 2: still wrong, 3: refused by the engine, 4: not reached, 5: showing the original now */
			self::kv( __( 'Last batch', 'ai-translator-for-translatepress' ), sprintf( __( '%1$s translated and passing the checks, %2$s still wrong, %3$s refused by the engine, %4$s not reached by the page visits; %5$s show the original text on the site now', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $h0['ok'] ), number_format_i18n( (int) $h0['wrong'] ), number_format_i18n( isset( $h0['refused'] ) ? (int) $h0['refused'] : (int) $h0['untranslated'] ), number_format_i18n( isset( $h0['left'] ) ? (int) $h0['left'] : 0 ), number_format_i18n( (int) $h0['untranslated'] ) ) );
		}
		if ( ! empty( $s['mapping'] ) ) {
			/* translators: 1: language, 2: page, 3: pages */
			self::kv( __( 'Finding pages first', 'ai-translator-for-translatepress' ), sprintf( __( '%1$s: reading page %2$s of %3$s (read only: nothing is translated or changed)', 'ai-translator-for-translatepress' ), AITP_Admin::language_label( $s['mapping']['lang'] ), number_format_i18n( min( (int) $s['mapping']['i'] + 1, count( $s['mapping']['items'] ) ) ), number_format_i18n( count( $s['mapping']['items'] ) ) ) );
		}
		if ( $s['batch'] ) {
			$b = $s['batch'];
			/* translators: 1: language, 2: rows, 3: pages visited, 4: pages, 5: round, 6: max rounds */
			self::kv( __( 'Current batch', 'ai-translator-for-translatepress' ), sprintf( __( '%1$s, %2$s rows — page %3$s of %4$s, round %5$s of %6$s', 'ai-translator-for-translatepress' ), AITP_Admin::language_label( $b['lang'] ), number_format_i18n( (int) $b['reset'] ), number_format_i18n( min( (int) $b['ui'], count( AITP_Autofix::round_urls( $b ) ) ) ), number_format_i18n( count( AITP_Autofix::round_urls( $b ) ) ), number_format_i18n( (int) $b['pass'] ), number_format_i18n( AITP_Autofix_Logic::MAX_PASSES ) ) );
		}
		/* translators: 1: used, 2: cap */
		self::kv( __( 'Characters today', 'ai-translator-for-translatepress' ), sprintf( __( '%1$s of %2$s', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['day_chars'] ), number_format_i18n( (int) $set['cap'] ) ) );
		/* translators: 1: batches, 2: rows */
		self::kv( __( 'Done so far', 'ai-translator-for-translatepress' ), sprintf( __( '%1$s batches, %2$s rows translated again and passing the checks', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['batches'] ), number_format_i18n( (int) $s['rows_ok'] ) ) );
		if ( $s['left']['structured'] || $s['left']['no_page'] ) {
			/* translators: 1: structured data rows, 2: rows without a known page */
			self::kv( __( 'Left for a person', 'ai-translator-for-translatepress' ), sprintf( __( '%1$s structured data, %2$s on no known page (map the pages that show them first)', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['left']['structured'] ), number_format_i18n( (int) $s['left']['no_page'] ) ) );
		}
		echo '</tbody></table><p>';
		if ( $s['status'] === 'running' ) {
			self::button( 'autofix_stop', __( 'Stop auto repair', 'ai-translator-for-translatepress' ), 'secondary' );
			echo '</p><p><button type="button" class="button" id="aitp-autofix-live" data-label-stop="' . esc_attr__( 'Stop advancing from this page', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Advance the auto repair from this page now', 'ai-translator-for-translatepress' ) . '</button> <span id="aitp-autofix-live-status" class="description"></span>';
		} elseif ( $set['enabled'] ) {
			$avail = 0;
			foreach ( AITP_Audit::lang_counts( array( 'state' => 'open', 'tier' => AITP_Audit_Logic::TIER_A, 'kind' => 'dictionary' ) ) as $l => $c ) {
				if ( ! $set['languages'] || in_array( $l, $set['languages'], true ) ) {
					$avail += $c;
				}
			}
			/* translators: 1: languages, 2: open findings, 3: rows per batch, 4: batches per start, 5: characters per day */
			$scope = sprintf( __( 'Languages: %1$s. Page text certainly wrong: %2$s. Rows per batch: %3$s; batches per start: %4$s; characters per day at most: %5$s.', 'ai-translator-for-translatepress' ), $set['languages'] ? AITP_Admin::lang_label( $set['languages'] ) : __( 'all', 'ai-translator-for-translatepress' ), number_format_i18n( $avail ), number_format_i18n( (int) $set['batch'] ), $set['max_batches'] ? number_format_i18n( (int) $set['max_batches'] ) : __( 'no limit', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $set['cap'] ) );
			$q     = ( $s['batch'] ? __( 'Resume the auto repair with the current batch?', 'ai-translator-for-translatepress' ) : __( 'Start the batch auto repair? Each batch is backed up first and can be rolled back.', 'ai-translator-for-translatepress' ) ) . "\n\n" . $scope;
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;" onsubmit="return confirm(this.dataset.q)" data-q="' . esc_attr( $q ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="autofix_start">';
			self::once_field();
			AITP_Admin::nonce_field( 'aitp_audit' );
			echo '<button class="button button-primary">' . esc_html( $s['batch'] ? __( 'Resume auto repair', 'ai-translator-for-translatepress' ) : __( 'Start auto repair', 'ai-translator-for-translatepress' ) ) . '</button></form>';
		}
		echo '</p>';

		if ( $s['history'] ) {
			echo '<table class="widefat striped" style="max-width:1100px;"><thead><tr><th>' . esc_html__( 'Time', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Reset', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Pass the checks', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Still wrong', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Still untranslated', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Changed by a person', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Pages', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Characters', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Result', 'ai-translator-for-translatepress' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $s['history'], 0, 20 ) as $h ) {
				$res = $h['result'] === 'ok' ? __( 'OK', 'ai-translator-for-translatepress' ) : self::autofix_reason( $h['result'] );
				echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $h['time'] ) ) . '</td><td>' . esc_html( AITP_Admin::language_label( $h['lang'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['reset'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['ok'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['wrong'] ) . ( $h['english'] ? ' (' . __( 'English', 'ai-translator-for-translatepress' ) . ': ' . number_format_i18n( (int) $h['english'] ) . ')' : '' ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['untranslated'] ) . ( isset( $h['refused'] ) && $h['untranslated'] ? ' (' . sprintf( /* translators: 1: refused, 2: not reached */ __( 'refused %1$s, not reached %2$s', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $h['refused'] ), number_format_i18n( (int) $h['left'] ) ) . ')' : '' ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['manual'] + (int) $h['gone'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['pages'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $h['chars'] ) ) . '</td><td>' . ( $h['result'] === 'ok' ? '' : '<strong>' ) . esc_html( $res ) . ( $h['result'] === 'ok' ? '' : '</strong>' ) . '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'Rows still wrong after a batch are listed under Findings with the note "still wrong after the auto repair" and are not picked again. To undo a batch, use "Roll back" under Repairs (batches of the auto repair are marked there).', 'ai-translator-for-translatepress' ) . '</p>';
		}
	}

	/** @param array $set Settings. */
	private static function render_list( array $set ) {
		$f     = self::filters();
		$eff   = self::effective( $f );
		$paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$res   = AITP_Audit::find( $eff, $paged, 50 );

		echo '<h2>' . esc_html__( 'Findings', 'ai-translator-for-translatepress' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '" class="aitp-filters"><input type="hidden" name="page" value="' . esc_attr( AITP_Admin::PAGE ) . '"><input type="hidden" name="tab" value="audit">';
		$opts = array(
			'state'    => array( 'open' => self::state_label( 'open' ), 'fixed' => self::state_label( 'fixed' ), 'dismissed' => self::state_label( 'dismissed' ), 'changed' => self::state_label( 'changed' ), 'accepted' => self::state_label( 'accepted' ), 'all' => self::state_label( 'all' ) ),
			'tier'     => array( AITP_Audit_Logic::TIER_A => self::tier_label( AITP_Audit_Logic::TIER_A ), AITP_Audit_Logic::TIER_B => self::tier_label( AITP_Audit_Logic::TIER_B ), AITP_Audit_Logic::TIER_REF => self::tier_label( AITP_Audit_Logic::TIER_REF ), 'all' => self::tier_label( 'all' ) ),
			'lang'     => array( '' => __( 'All languages', 'ai-translator-for-translatepress' ) ) + AITP_Admin::language_labels( AITP_Queue::tp_languages() ),
			'severity' => array( '' => __( 'All problems', 'ai-translator-for-translatepress' ), 'error' => self::severity_label( 'error' ), 'suspect' => self::severity_label( 'suspect' ), 'review' => self::severity_label( 'review' ) ),
			'kind'     => array( '' => __( 'Page text and interface text', 'ai-translator-for-translatepress' ), 'dictionary' => __( 'Page text', 'ai-translator-for-translatepress' ), 'gettext' => __( 'Interface text (gettext)', 'ai-translator-for-translatepress' ) ),
			'ai'       => array( '' => __( 'Any AI result', 'ai-translator-for-translatepress' ), 'mismatch' => self::ai_label( 'mismatch' ), 'match' => self::ai_label( 'match' ), 'unsure' => self::ai_label( 'unsure' ) ),
			'source'   => array( '' => __( 'Found by check or import', 'ai-translator-for-translatepress' ), 'scan' => __( 'Found by check', 'ai-translator-for-translatepress' ), 'import' => __( 'Imported', 'ai-translator-for-translatepress' ) ),
		);
		$named = array(
			'state'    => __( 'State', 'ai-translator-for-translatepress' ),
			'tier'     => __( 'How sure', 'ai-translator-for-translatepress' ),
			'lang'     => __( 'Language', 'ai-translator-for-translatepress' ),
			'severity' => __( 'Problem', 'ai-translator-for-translatepress' ),
			'kind'     => __( 'Kind of text', 'ai-translator-for-translatepress' ),
			'ai'       => __( 'AI check', 'ai-translator-for-translatepress' ),
			'source'   => __( 'Found by', 'ai-translator-for-translatepress' ),
		);
		foreach ( $opts as $k => $choices ) {
			echo '<select name="f_' . esc_attr( $k ) . '" aria-label="' . esc_attr( $named[ $k ] ) . '">';
			foreach ( $choices as $v => $l ) {
				$cur = $f[ $k ];
				if ( $cur === '' && $k === 'state' ) {
					$cur = 'open';
				} elseif ( $cur === '' && $k === 'tier' ) {
					$cur = $eff['tier'] !== '' ? $eff['tier'] : 'all';
				}
				echo '<option value="' . esc_attr( $v ) . '"' . selected( $cur, $v, false ) . '>' . esc_html( $l ) . '</option>';
			}
			echo '</select> ';
		}
		echo '<input type="text" name="f_code" value="' . esc_attr( $f['code'] ) . '" placeholder="' . esc_attr__( 'problem code', 'ai-translator-for-translatepress' ) . '" aria-label="' . esc_attr__( 'problem code', 'ai-translator-for-translatepress' ) . '" style="width:150px;"> ';
		echo '<button class="button">' . esc_html__( 'Filter', 'ai-translator-for-translatepress' ) . '</button></form>';

		/* translators: %s: number of findings */
		echo '<p>' . esc_html( sprintf( __( '%s findings match.', 'ai-translator-for-translatepress' ), number_format_i18n( $res['total'] ) ) ) . '</p>';
		if ( ! $res['rows'] ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aitp_audit">';
		self::once_field();
		foreach ( self::filter_args( $f ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<table class="widefat striped aitp-review aitp-audit"><thead><tr><td class="check-column"><input type="checkbox" aria-label="' . esc_attr__( 'Select all', 'ai-translator-for-translatepress' ) . '" onclick="document.querySelectorAll(\'.aitp-audit input[name=\\\'ids[]\\\']\').forEach(function(c){c.checked=this.checked;}.bind(this))"></td><th>' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Original', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Stored translation', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Problem', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'State', 'ai-translator-for-translatepress' ) . '</th></tr></thead><tbody>';
		foreach ( $res['rows'] as $r ) {
			$codes = array_map( array( 'AITP_Admin', 'code_label' ), array_filter( explode( ',', $r['codes'] ) ) );
			$where = $r['kind'] === 'gettext' ? ' · ' . __( 'interface', 'ai-translator-for-translatepress' ) : '';
			$state = self::state_label( $r['state'] );
			if ( $r['state'] === 'open' && $r['changed'] ) {
				$state .= ' · ' . __( 'changed since the scan', 'ai-translator-for-translatepress' );
			}
			echo '<tr><th class="check-column"><input type="checkbox" name="ids[]" aria-label="' . esc_attr( AITP_Translator::excerpt( $r['original'], 60 ) ) . '" value="' . (int) $r['id'] . '"></th><td>' . esc_html( AITP_Admin::language_label( $r['lang'] ) . $where ) . '<br><span class="description">#' . (int) $r['row_id'] . '</span></td><td>' . esc_html( AITP_Translator::excerpt( $r['original'], 400 ) ) . '</td><td>' . esc_html( AITP_Translator::excerpt( $r['translated'], 400 ) ) . '</td><td><strong>' . esc_html( self::severity_label( $r['severity'] ) ) . '</strong><br>' . esc_html( implode( ', ', $codes ) ) . ( $r['ai'] !== '' ? '<br>' . esc_html( self::ai_label( $r['ai'] ) ) : '' ) . '</td><td>' . esc_html( $state ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$max = number_format_i18n( AITP_Audit_Logic::MAX_ACTION_ROWS );
		echo '<p class="aitp-audit-actions">';
		echo '<button class="button button-primary" name="do" value="repair" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Set the selected translations back to "not translated"? They are backed up first and can be rolled back.', 'ai-translator-for-translatepress' ) ) ) . ');">' . esc_html__( 'Reset selected (backup first)', 'ai-translator-for-translatepress' ) . '</button> ';
		// "Reset all": only open findings that are certainly wrong, whatever the level filter says.
		$all_f = array_merge( $eff, array( 'tier' => AITP_Audit_Logic::TIER_A ) );
		$by    = ( $all_f['state'] === '' || $all_f['state'] === 'open' ) ? AITP_Audit::lang_counts( $all_f ) : array();
		if ( $by ) {
			$n     = min( array_sum( $by ), AITP_Audit_Logic::MAX_ACTION_ROWS );
			$parts = array();
			foreach ( $by as $l => $c ) {
				$parts[] = AITP_Admin::language_label( $l ) . ' ' . number_format_i18n( $c );
			}
			/* translators: 1: rows reset now, 2: rows per language, 3: maximum per click */
			$all_q = sprintf( __( 'Reset %1$s findings that are certainly wrong (%2$s; at most %3$s per click)? "A person should look" findings are not touched. They are backed up first and can be rolled back.', 'ai-translator-for-translatepress' ), number_format_i18n( $n ), implode( ', ', $parts ), $max );
			/* translators: %s: rows */
			echo '<button class="button" name="do" value="repair_filter" onclick="return confirm(' . esc_attr( wp_json_encode( $all_q ) ) . ');">' . esc_html( sprintf( __( 'Reset all certainly wrong matching (%s)', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) ) ) . '</button> ';
		}
		echo '<button class="button" name="do" value="dismiss">' . esc_html__( 'Not a problem', 'ai-translator-for-translatepress' ) . '</button> ';
		echo '<br><label><input type="checkbox" name="unlinked" value="1" onchange="if(this.checked&&!confirm(this.dataset.q)){this.checked=false;}" data-q="' . esc_attr__( 'Also reset rows that are on no known page? Their pages are unknown, so every page of their language is queued again (and visited when the backfill queue runs). Usually it is better to map the pages that show them first.', 'ai-translator-for-translatepress' ) . '"> ' . esc_html__( 'Also reset rows on no known page (queues every page of their language again)', 'ai-translator-for-translatepress' ) . '</label><br>';
		echo '<details style="margin:4px 0;"><summary>' . esc_html__( 'Only use these pages (optional)', 'ai-translator-for-translatepress' ) . '</summary><textarea name="only_pages" aria-label="' . esc_attr__( 'Only use these pages (optional)', 'ai-translator-for-translatepress' ) . '" rows="4" cols="90" style="max-width:100%;box-sizing:border-box;" placeholder="https://example.com/page/">' . '</textarea><br><span class="description">' . esc_html__( 'One address per line (default language or translated). Rows are queued only on pages of this list; rows not shown on any of them are skipped and stay open. Rows on no known page are never reset with a list.', 'ai-translator-for-translatepress' ) . '</span></details>';
		echo '<button class="button" name="do" value="reopen">' . esc_html__( 'Reopen', 'ai-translator-for-translatepress' ) . '</button> ';
		if ( $set['ai_check'] ) {
			echo '<button class="button" name="do" value="ai">' . esc_html__( 'AI check selected', 'ai-translator-for-translatepress' ) . '</button> ';
			/* translators: %s: maximum number of rows */
			echo '<button class="button" name="do" value="ai_filter">' . esc_html( sprintf( __( 'AI check all matching (at most %s)', 'ai-translator-for-translatepress' ), $max ) ) . '</button>';
		}
		echo '</p></form>';
		echo '<p class="description">' . esc_html__( 'Only rows on a known page are reset: a page TranslatePress links the string to, or a mapped page that shows it. After a reset, "Translate just these pages" (shown at the top) visits only the pages of that batch; the rest of the backfill queue waits. Clear CDN or server caches outside WordPress yourself.', 'ai-translator-for-translatepress' ) . '</p>';

		$pages = (int) ceil( $res['total'] / 50 );
		if ( $pages > 1 ) {
			echo '<p>';
			for ( $i = 1; $i <= min( $pages, 200 ); $i++ ) {
				echo $i === $paged ? '<strong>' . (int) $i . '</strong> ' : '<a href="' . esc_url( self::url( self::filter_args( $f ) + array( 'paged' => $i ) ) ) . '">' . (int) $i . '</a> ';
			}
			echo '</p>';
		}
	}

	/** Page cache addresses still to clear after a repair or rollback. */
	private static function render_purge() {
		if ( AITP_Cache_Purge::status()['waiting'] ) {
			AITP_Cache_Purge::tick( 3 ); // Viewing this page also moves the list on.
		}
		$st = AITP_Cache_Purge::status();
		if ( ! $st['waiting'] ) {
			return;
		}
		/* translators: 1: addresses waiting, 2: addresses per step */
		echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( 'Page caches: %1$s addresses whose translations changed are still to be cleared (in the background, %2$s at a time).', 'ai-translator-for-translatepress' ), number_format_i18n( $st['waiting'] ), number_format_i18n( AITP_Cache_Purge::STEP ) ) );
		if ( $st['waiting'] > 1000 || $st['dropped'] ) {
			echo ' ' . esc_html__( 'With this many pages, clearing the whole cache in your cache plugin is quicker; then stop the list here.', 'ai-translator-for-translatepress' );
		}
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="purge_clear">';
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<p><button class="button">' . esc_html__( 'I cleared the whole cache: stop the list', 'ai-translator-for-translatepress' ) . '</button></p></form></div>';
	}

	/** Repair batches. */
	private static function render_batches() {
		// The newest ones (records are no longer capped); older ones 100 at a time, on request.
		$show = isset( $_GET['batches'] ) ? max( 30, min( 1000, (int) $_GET['batches'] ) ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$b    = AITP_Audit::batches( 0, $show );
		if ( ! $b ) {
			return;
		}
		$sm = AITP_Sitemap::owner(); // The column shows only where the sitemap sync runs.
		echo '<h2 id="aitp-repairs">' . esc_html__( 'Repairs', 'ai-translator-for-translatepress' ) . '</h2><p class="description" style="max-width:860px;">' . esc_html__( 'A rollback puts back only the rows its repair reset. Other text that was translated while the pages were visited is not in the backup and stays.', 'ai-translator-for-translatepress' ) . '</p><div class="aitp-scroll"><table class="widefat striped" style="max-width:1100px;"><thead><tr><th>' . esc_html__( 'Time', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Reset', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Skipped', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Pages queued', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Rolled back', 'ai-translator-for-translatepress' ) . '</th>' . ( $sm ? '<th>' . esc_html__( 'Sitemap', 'ai-translator-for-translatepress' ) . '</th>' : '' ) . '<th></th></tr></thead><tbody>';
		$auto_now = AITP_Autofix::state()['batch'];
		foreach ( array_slice( $b, 0, $show, true ) as $id => $info ) {
			$rolled = '';
			if ( ! empty( $info['rolled_back'] ) ) {
				$rolled = wp_date( 'Y-m-d H:i', (int) $info['rolled_back'] ) . ' — ' . number_format_i18n( (int) $info['restored'] ) . ( ! empty( $info['restore_skipped'] ) ? ' (' . self::skipped_text( $info['restore_skipped'] ) . ')' : '' );
			}
			if ( ! empty( $info['no_record'] ) ) {
				$inc = __( 'record expired (its backup rows are still there): shown from them, can be downloaded and rolled back', 'ai-translator-for-translatepress' );
			} elseif ( ! empty( $info['incomplete'] ) ) {
				$inc = __( 'batch record incomplete (the repair was cut off); shown from its backup rows, can be downloaded and rolled back', 'ai-translator-for-translatepress' );
			} else {
				$inc = '';
			}
			$inc .= $inc !== '' && ! empty( $info['langs'] ) ? ' — ' . AITP_Admin::lang_label( $info['langs'] ) : '';
			if ( empty( $info['rolled_back'] ) && ! empty( $info['partial_rollback'] ) ) {
				/* translators: 1: time, 2: rows */
				$rolled = sprintf( __( 'rows that did not come out well: %1$s — %2$s', 'ai-translator-for-translatepress' ), wp_date( 'Y-m-d H:i', (int) $info['partial_rollback'] ), number_format_i18n( (int) $info['restored'] ) );
			}
			$auto = ! empty( $info['auto'] ) ? ' · ' . __( 'auto repair', 'ai-translator-for-translatepress' ) . ( isset( $info['auto_result'] ) && $info['auto_result'] !== 'ok' ? ' (' . self::autofix_reason( $info['auto_result'] ) . ')' : '' ) : '';
			$auto .= ! empty( $info['quick'] ) ? ' · ' . __( 'repaired by rule, no AI', 'ai-translator-for-translatepress' ) : '';
			$auto .= ! empty( $info['agent'] ) ? ' · ' . __( 'your own AI', 'ai-translator-for-translatepress' ) : '';
			echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i:s', (int) $info['time'] ) . $auto ) . ( $inc !== '' ? '<br><strong>' . esc_html( $inc ) . '</strong>' : '' ) . '<br><span class="description">#' . esc_html( (string) $id ) . '</span></td><td>' . esc_html( number_format_i18n( (int) $info['reset'] ) ) . '</td><td>' . esc_html( self::skipped_text( (array) $info['skipped'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $info['pages'] ) ) . '</td><td>' . esc_html( $rolled ) . '</td>' . ( $sm ? '<td>' . AITP_Admin_Sitemap::batch_cell( (int) $id, $info ) . '</td>' : '' ) . '<td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- batch_cell() returns escaped HTML.
			echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aitp_audit_backup&batch=' . rawurlencode( (string) $id ) ), 'aitp_audit_backup' ) ) . '">' . esc_html__( 'Download backup', 'ai-translator-for-translatepress' ) . '</a> ';
			if ( empty( $info['rolled_back'] ) || ! empty( $info['todo'] ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Put the old translations of this repair back? Rows translated manually since then, and rows on the accepted list, are kept. Only the rows this repair reset are put back: other text translated while its pages were visited is not in the backup.', 'ai-translator-for-translatepress' ) ) ) . ');"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="rollback"><input type="hidden" name="batch" value="' . esc_attr( (string) $id ) . '">';
				self::once_field();
				AITP_Admin::nonce_field( 'aitp_audit' );
				echo '<button class="button">' . esc_html__( 'Roll back', 'ai-translator-for-translatepress' ) . '</button></form>';
				if ( empty( $info['rolled_back'] ) && empty( $info['quick'] ) && ! ( $auto_now && (int) $auto_now['id'] === (int) $id ) ) {
					// C12: the same as "wp aitp audit rollback <batch> --only-bad". Not for the batch the
					// auto repair is working on: its pages are still being visited, so every row would
					// count as "not come out well", and the auto repair would then judge what was put back.
					echo ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Put back only the rows of this repair that did not come out well (still not translated, or the new translation fails the checks)? The good new translations stay, and the batch can still be rolled back as a whole later.', 'ai-translator-for-translatepress' ) ) ) . ');"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="rollback"><input type="hidden" name="only_bad" value="1"><input type="hidden" name="batch" value="' . esc_attr( (string) $id ) . '">';
					self::once_field();
					AITP_Admin::nonce_field( 'aitp_audit' );
					echo '<button class="button-link">' . esc_html__( 'Only what did not come out well', 'ai-translator-for-translatepress' ) . '</button></form>';
				}
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		$older = count( $b ) >= $show ? AITP_Audit::batches_before( (int) min( array_keys( $b ) ) ) : array( 'count' => 0 );
		if ( $older['count'] > 0 ) {
			/* translators: 1: batches not listed, 2: of them not rolled back */
			echo '<p class="description">' . esc_html( sprintf( __( '%1$s older batches are not listed; %2$s of them are not (fully) rolled back. Their backups stay in the database.', 'ai-translator-for-translatepress' ), number_format_i18n( $older['count'] ), number_format_i18n( $older['open'] ) ) );
			if ( $show < 1000 ) {
				echo ' <a href="' . esc_url( add_query_arg( 'batches', min( 1000, $show + 100 ) ) . '#aitp-repairs' ) . '">' . esc_html__( 'Show 100 more', 'ai-translator-for-translatepress' ) . '</a>';
			}
			echo '</p>';
		}
	}

	/**
	 * @param array $holder What holds the write lock (who, since), or what else is in the way.
	 * @return string
	 */
	public static function busy_message( array $holder ) {
		if ( $holder['who'] === 'no_tp' ) {
			return __( 'Nothing was changed: TranslatePress is not active. Activate it again first; the old texts stay in the backup until then.', 'ai-translator-for-translatepress' );
		}
		if ( $holder['who'] === 'database' || $holder['who'] === '' ) { // Nobody holds the lock, and still it could not be taken.
			return __( 'Nothing was changed: the database of the website did not answer. Try again in a minute; nothing is lost.', 'ai-translator-for-translatepress' );
		}
		$map = array(
			'repair'   => __( 'a repair', 'ai-translator-for-translatepress' ),
			'rollback' => __( 'a rollback', 'ai-translator-for-translatepress' ),
			'undo'     => __( 'an undo of the test journal', 'ai-translator-for-translatepress' ),
			'agent'    => __( 'your own AI saving translations', 'ai-translator-for-translatepress' ),
		);
		$who = isset( $map[ $holder['who'] ] ) ? $map[ $holder['who'] ] : __( 'another change', 'ai-translator-for-translatepress' );
		/* translators: 1: what is running, 2: time it started */
		return sprintf( __( 'Nothing was changed: %1$s is running (since %2$s). Wait until it has finished, then open this page again and check the result before sending anything.', 'ai-translator-for-translatepress' ), $who, $holder['since'] ? wp_date( 'H:i:s', (int) $holder['since'] ) : '-' );
	}

	/** Import form. */
	private static function render_import() {
		echo '<h2>' . esc_html__( 'Import a candidate list', 'ai-translator-for-translatepress' ) . '</h2>';
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'JSON or CSV with the columns language, id, original and old (the stored translation); optional table = gettext. A row is added only when id, original and old translation all match the current TranslatePress row and it is still machine translated. Nothing is changed by an import.', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="import">';
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<input type="file" name="list" aria-label="' . esc_attr__( 'List file (JSON or CSV)', 'ai-translator-for-translatepress' ) . '" accept=".json,.csv,application/json,text/csv"> <button class="button">' . esc_html__( 'Import', 'ai-translator-for-translatepress' ) . '</button></form>';

		echo '<h2 id="aitp-accepted">' . esc_html__( 'Accepted list', 'ai-translator-for-translatepress' ) . '</h2>';
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'Translations people have already reviewed (for example rows corrected by hand or by an earlier repair). The check still lists them, but they never count as open and can never be repaired. JSON or CSV with the columns language, id, original and translated (or new); optional table = gettext. An entry is kept only when it matches the current row exactly; when the row changes later, the protection no longer applies.', 'ai-translator-for-translatepress' ) . '</p>';
		$lists = AITP_Audit::protected_lists();
		if ( $lists ) {
			echo '<table class="widefat striped" style="max-width:820px;"><thead><tr><th>' . esc_html__( 'List', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Rows', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Added', 'ai-translator-for-translatepress' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $lists as $l ) {
				echo '<tr><td>' . esc_html( $l['label'] ) . '</td><td>' . esc_html( number_format_i18n( (int) $l['n'] ) ) . '</td><td>' . esc_html( get_date_from_gmt( $l['created'], 'Y-m-d H:i' ) ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(this.dataset.q)" data-q="' . esc_attr__( 'Remove this accepted list? Its rows can then be repaired again.', 'ai-translator-for-translatepress' ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="unprotect"><input type="hidden" name="label" value="' . esc_attr( $l['label'] ) . '">';
				AITP_Admin::nonce_field( 'aitp_audit' );
				echo '<button class="button button-link-delete">' . esc_html__( 'Remove', 'ai-translator-for-translatepress' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px;"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="protect">';
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<input type="text" name="label" aria-label="' . esc_attr__( 'Name of the list', 'ai-translator-for-translatepress' ) . '" maxlength="64" placeholder="' . esc_attr__( 'Name of the list', 'ai-translator-for-translatepress' ) . '"> <input type="file" name="list" aria-label="' . esc_attr__( 'List file (JSON or CSV)', 'ai-translator-for-translatepress' ) . '" accept=".json,.csv,application/json,text/csv"> <button class="button">' . esc_html__( 'Add to the accepted list', 'ai-translator-for-translatepress' ) . '</button></form>';
	}

	/**
	 * Read an uploaded list (max. 10 MB).
	 *
	 * @return string|null
	 */
	private static function uploaded() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.NonceVerification.Missing
		$file = isset( $_FILES['list'] ) && is_array( $_FILES['list'] ) ? $_FILES['list'] : null;
		if ( ! $file || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) || (int) $file['size'] > 10 * MB_IN_BYTES ) {
			return null;
		}
		return (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/** @param array $set Settings. */
	private static function render_settings( array $set ) {
		echo '<h2>' . esc_html__( 'Check settings', 'ai-translator-for-translatepress' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="settings">';
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<p><label><input type="checkbox" name="a[gettext]" value="1"' . checked( $set['gettext'], true, false ) . '> ' . esc_html__( 'Also check interface text (gettext)', 'ai-translator-for-translatepress' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="a[ai_check]" value="1"' . checked( $set['ai_check'], true, false ) . '> ' . esc_html__( 'Allow the AI check', 'ai-translator-for-translatepress' ) . '</label><br><span class="description">' . esc_html__( 'Asks the configured model whether each selected translation belongs to its original. Rules cannot catch every short misplaced label; the AI can, but each check costs characters (counted against the TranslatePress daily limit) and the AI can be wrong too. Only runs on rows you select.', 'ai-translator-for-translatepress' ) . '</span></p>';
		submit_button( __( 'Save', 'ai-translator-for-translatepress' ), 'primary', 'submit', true, array( 'id' => 'aitp-save-audit' ) );
		echo '</form>';
	}

	/**
	 * @param string $do    Action.
	 * @param string $label Text.
	 * @param string $class primary|secondary.
	 */
	private static function button( $do, $label, $class ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:6px;"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		AITP_Admin::nonce_field( 'aitp_audit' );
		echo '<button type="submit" class="button' . ( $class === 'primary' ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * @param string $k Label.
	 * @param string $v Value.
	 */
	private static function kv( $k, $v ) {
		echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
	}

	/** A one-time id: a repair or rollback form is carried out once, however often it is sent. */
	public static function once_field() {
		echo '<input type="hidden" name="aitp_form" value="' . esc_attr( str_replace( '-', '', wp_generate_uuid4() ) ) . '">';
	}

	/**
	 * @param string $form Form id.
	 * @return array|null The earlier use of this form.
	 */
	public static function form_used( $form ) {
		if ( $form === '' ) {
			return null;
		}
		$l = get_option( 'aitp_audit_actions', array() );
		return is_array( $l ) && isset( $l[ $form ] ) ? $l[ $form ] : null;
	}

	/**
	 * Record a repair or rollback sent from a form (before it runs, and again when done), so a page
	 * that fails to load afterwards can still tell what happened.
	 *
	 * @param string $form Form id ('' for forms of older pages).
	 * @param array  $info do, time, state (running|done), batch, n.
	 */
	public static function action_record( $form, array $info ) {
		$l    = get_option( 'aitp_audit_actions', array() );
		$l    = is_array( $l ) ? $l : array();
		$key  = $form !== '' ? $form : 'f' . get_current_user_id();
		$l[ $key ] = array_merge( isset( $l[ $key ] ) ? $l[ $key ] : array(), $info, array( 'user' => get_current_user_id() ) );
		if ( count( $l ) > 50 ) {
			uasort( $l, function ( $a, $b ) { return (int) $a['time'] - (int) $b['time']; } );
			$l = array_slice( $l, -50, null, true );
		}
		update_option( 'aitp_audit_actions', $l, false );
	}

	/**
	 * @param string $do Action of a one-time form.
	 * @return string
	 */
	private static function action_label( $do ) {
		$map = array(
			'repair'        => __( 'reset', 'ai-translator-for-translatepress' ),
			'repair_filter' => __( 'reset', 'ai-translator-for-translatepress' ),
			'rollback'      => __( 'roll back', 'ai-translator-for-translatepress' ),
			'autofix_start' => __( 'start the auto repair', 'ai-translator-for-translatepress' ),
			'map_start'     => __( 'start mapping', 'ai-translator-for-translatepress' ),
			'journal_start' => __( 'switch the test journal on', 'ai-translator-for-translatepress' ),
			'journal_undo'  => __( 'undo translations of the test', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $do ] ) ? $map[ $do ] : $do;
	}

	/**
	 * A one-time form sent again: the warning shown instead of running it.
	 *
	 * @param array $used The earlier use.
	 * @return string
	 */
	public static function used_message( array $used ) {
		/* translators: 1: action, 2: time, 3: batch id or "-" */
		return sprintf( __( 'This form (%1$s) was already sent at %2$s (batch %3$s); it was not run again. Check the result on the page, then use the form on a freshly opened page if more is needed.', 'ai-translator-for-translatepress' ), self::action_label( isset( $used['do'] ) ? (string) $used['do'] : '' ), wp_date( 'H:i:s', (int) $used['time'] ), ! empty( $used['batch'] ) ? '#' . $used['batch'] : '-' );
	}

	/** The last action sent from a one-time form (shown for a day). */
	public static function render_last_action() {
		$l = get_option( 'aitp_audit_actions', array() );
		if ( ! is_array( $l ) || ! $l ) {
			return;
		}
		$last = null;
		foreach ( $l as $a ) {
			if ( ! $last || (int) $a['time'] >= (int) $last['time'] ) {
				$last = $a;
			}
		}
		if ( ! $last || time() - (int) $last['time'] > DAY_IN_SECONDS ) {
			return;
		}
		$what = self::action_label( (string) $last['do'] );
		if ( $last['state'] === 'done' && $last['do'] === 'autofix_start' ) {
			// No batch and no row count here: the batches run in the background.
			$text = ! empty( $last['why'] )
				/* translators: 1: action, 2: time, 3: reason */
				? sprintf( __( 'Last action: %1$s at %2$s – not started: %3$s.', 'ai-translator-for-translatepress' ), $what, wp_date( 'Y-m-d H:i:s', (int) $last['time'] ), self::autofix_reason( (string) $last['why'] ) )
				/* translators: 1: action, 2: time */
				: sprintf( __( 'Last action: %1$s at %2$s – started; the batches go on in the background (see "Batch auto repair" for their state).', 'ai-translator-for-translatepress' ), $what, wp_date( 'Y-m-d H:i:s', (int) $last['time'] ) );
		} elseif ( $last['state'] === 'done' ) {
			/* translators: 1: action, 2: time, 3: batch, 4: rows */
			$text = sprintf( __( 'Last action: %1$s at %2$s (batch %3$s) – finished, %4$s rows.', 'ai-translator-for-translatepress' ), $what, wp_date( 'Y-m-d H:i:s', (int) $last['time'] ), $last['batch'] ? '#' . $last['batch'] : '-', number_format_i18n( (int) $last['n'] ) );
		} else {
			/* translators: 1: action, 2: time */
			$text = sprintf( __( 'Last action: %1$s at %2$s – no result recorded yet. It may still be running, or the page failed after it ran: check the repairs list or the test journal before sending anything again.', 'ai-translator-for-translatepress' ), $what, wp_date( 'Y-m-d H:i:s', (int) $last['time'] ) );
		}
		echo '<div class="notice notice-' . ( $last['state'] === 'done' ? 'info' : 'warning' ) . ' inline" data-aitp-last="' . esc_attr( $last['do'] . ':' . $last['state'] ) . '"><p>' . esc_html( $text ) . '</p>';
		// After a reset: translate the pages of that batch now, not the whole queue.
		$info = $last['state'] === 'done' && in_array( $last['do'], array( 'repair', 'repair_filter' ), true ) && ! empty( $last['batch'] ) ? AITP_Batches::get( (int) $last['batch'] ) : null;
		if ( is_array( $info ) && empty( $info['rolled_back'] ) && ( ! empty( $info['visit'] ) || ! empty( $info['urls'] ) ) ) {
			$n = ! empty( $info['visit'] ) ? count( (array) $info['visit'] ) : count( (array) $info['urls'] );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aitp_audit"><input type="hidden" name="do" value="visit_batch"><input type="hidden" name="batch" value="' . esc_attr( (string) (int) $last['batch'] ) . '">';
			AITP_Admin::nonce_field( 'aitp_audit' );
			/* translators: %s: pages */
			echo '<p><button class="button button-primary">' . esc_html( sprintf( __( 'Translate just these pages (%s)', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) ) ) . '</button> <span class="description">' . esc_html__( 'Only the pages that show the rows of this batch are visited now; the rest of the backfill queue waits, then goes on as it was.', 'ai-translator-for-translatepress' ) . '</span></p></form>';
		}
		echo '</div>';
	}

	/** Form actions. */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ), 403 );
		}
		check_admin_referer( 'aitp_audit' );
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$ids  = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'intval', wp_unslash( $_POST['ids'] ) ) : array();
		$f    = self::filters();
		$msg  = '';
		$type = 'success';
		$form = isset( $_POST['aitp_form'] ) ? sanitize_key( wp_unslash( $_POST['aitp_form'] ) ) : '';
		if ( in_array( $do, array( 'repair', 'repair_filter', 'rollback', 'autofix_start' ), true ) ) {
			$used = self::form_used( $form );
			if ( $used ) {
				// The same form again (page reloaded after an error, back button, double click): never a second batch.
				$msg  = self::used_message( $used );
				$type = 'warning';
				$do   = '';
			} else {
				self::action_record( $form, array( 'do' => $do, 'time' => time(), 'state' => 'running', 'batch' => $do === 'rollback' && isset( $_POST['batch'] ) ? (int) $_POST['batch'] : 0, 'n' => 0 ) );
			}
		}
		switch ( $do ) {
			case 'scan':
				AITP_Audit::start_scan();
				AITP_Audit::step( 15 );
				$msg = __( 'Check started. It continues in the background; you can also advance it from this page.', 'ai-translator-for-translatepress' );
				break;
			case 'stop':
				AITP_Audit::stop_scan();
				$msg = __( 'Check stopped. Findings so far are kept.', 'ai-translator-for-translatepress' );
				break;
			case 'repair':
			case 'repair_filter':
				$sel = $do === 'repair' ? $ids : AITP_Audit::ids_for( array_merge( self::effective( $f ), array( 'state' => 'open', 'tier' => AITP_Audit_Logic::TIER_A ) ) );
				if ( ! $sel ) {
					self::action_record( $form, array( 'state' => 'done', 'n' => 0 ) );
					$msg  = __( 'Nothing selected.', 'ai-translator-for-translatepress' );
					$type = 'warning';
					break;
				}
				$only = isset( $_POST['only_pages'] ) ? AITP_Admin::url_lines( wp_unslash( $_POST['only_pages'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each address goes through esc_url_raw().
				$r    = AITP_Audit::repair( $sel, array( 'unlinked' => ! empty( $_POST['unlinked'] ), 'pages' => $only ) );
				self::action_record( $form, array( 'state' => 'done', 'batch' => $r['reset'] ? (int) $r['batch'] : 0, 'n' => (int) $r['reset'] ) );
				if ( ! empty( $r['busy'] ) ) {
					$msg  = self::busy_message( $r['busy'] );
					$type = 'warning';
					break;
				}
				if ( ! empty( $r['blocked'] ) ) {
					$msg  = self::skip_label( $r['blocked'] ) . '.';
					$type = 'warning';
					break;
				}
				/* translators: 1: rows reset, 2: pages queued */
				$msg = sprintf( __( '%1$s translations backed up and reset; %2$s pages queued again.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['reset'] ), number_format_i18n( $r['pages'] ) );
				if ( $r['skipped'] ) {
					/* translators: %s: reasons and counts */
					$msg .= ' ' . sprintf( __( 'Skipped: %s.', 'ai-translator-for-translatepress' ), self::skipped_text( $r['skipped'] ) );
				}
				if ( $r['no_page'] ) {
					$msg .= ' ' . __( 'Rows on no known page stay as they are: map the pages that show them (tab "Page map & test journal"), or tick "also reset rows on no known page".', 'ai-translator-for-translatepress' );
				}
				if ( $r['all_pages'] ) {
					/* translators: %s: languages */
					$msg .= ' ' . sprintf( __( 'Rows on no known page were reset as requested: every page of %s was queued again.', 'ai-translator-for-translatepress' ), AITP_Admin::lang_label( $r['all_pages'] ) );
				}
				if ( $r['reset'] && $r['urls'] ) {
					$msg .= ' ' . __( 'Use "Translate just these pages" at the top to have them translated now (only these pages; the rest of the queue waits).', 'ai-translator-for-translatepress' );
				}
				break;
			case 'visit_batch':
				$batch = isset( $_POST['batch'] ) ? (int) $_POST['batch'] : 0;
				$r     = AITP_Audit::visit_batch( $batch );
				if ( ! $r['queued'] ) {
					$msg  = __( 'No page of this batch is known: nothing was started.', 'ai-translator-for-translatepress' );
					$type = 'warning';
					break;
				}
				/* translators: %s: pages */
				$msg = sprintf( __( '%s pages are being translated now. The rest of the backfill queue waits until they are done, then goes on as it was.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['queued'] ) );
				if ( $r['all_pages'] ) {
					/* translators: %s: languages */
					$msg .= ' ' . sprintf( __( 'Rows of %s on no known page come back with the whole queue.', 'ai-translator-for-translatepress' ), AITP_Admin::lang_label( $r['all_pages'] ) );
				}
				break;
			case 'purge_clear':
				AITP_Cache_Purge::clear();
				$msg = __( 'The list of page caches to clear was emptied.', 'ai-translator-for-translatepress' );
				break;
			case 'rollback':
				$batch    = isset( $_POST['batch'] ) ? (int) $_POST['batch'] : 0;
				$auto_now = AITP_Autofix::state()['batch'];
				if ( ! empty( $_POST['only_bad'] ) && $auto_now && (int) $auto_now['id'] === $batch ) {
					self::action_record( $form, array( 'state' => 'done', 'batch' => $batch, 'n' => 0 ) );
					$msg  = __( 'The auto repair has not finished this batch yet. Let it finish (go on with the repair if it is paused), or roll the whole batch back.', 'ai-translator-for-translatepress' );
					$type = 'warning';
					break;
				}
				$r        = AITP_Audit::rollback( $batch, array( 'only_bad' => ! empty( $_POST['only_bad'] ) ) );
				self::action_record( $form, array( 'state' => 'done', 'batch' => $batch, 'n' => (int) $r['restored'] ) );
				if ( ! empty( $r['busy'] ) ) {
					$msg  = self::busy_message( $r['busy'] );
					$type = 'warning';
					break;
				}
				/* translators: %s: rows restored */
				$msg = sprintf( __( '%s translations restored.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['restored'] ) );
				if ( $r['failed'] ) {
					/* translators: %s: number of translations */
					$msg .= ' ' . sprintf( __( 'The database did not take %s more: roll this batch back once more.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['failed'] ) );
					$type = 'warning';
				}
				if ( isset( $r['total'] ) && $r['total'] !== $r['restored'] ) {
					/* translators: %s: rows of the batch restored by all rollbacks */
					$msg .= ' ' . sprintf( __( 'This batch: %s restored in all.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['total'] ) );
				}
				if ( $r['skipped'] ) {
					/* translators: %s: reasons and counts */
					$msg .= ' ' . sprintf( __( 'Kept as they are: %s.', 'ai-translator-for-translatepress' ), self::skipped_text( $r['skipped'] ) );
				}
				if ( ! empty( $r['newer'] ) ) {
					/* translators: %s: batch ids */
					$msg .= ' ' . sprintf( __( 'Roll back these newer batches first, then roll back this one again: %s.', 'ai-translator-for-translatepress' ), '#' . implode( ', #', $r['newer'] ) );
					$type = 'warning';
				}
				if ( $r['restored'] && AITP_Agent::is_paused() ) {
					/* translators: 1: button, 2: page */
					$msg .= ' ' . sprintf( __( 'Your own AI is paused, so that it does not change them again at once. To let it work again, press "%1$s" on the page "%2$s".', 'ai-translator-for-translatepress' ), __( 'Go on', 'ai-translator-for-translatepress' ), __( 'AI Translator', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'dismiss':
			case 'reopen':
				$n = AITP_Audit::set_finding_state( $ids, $do === 'dismiss' ? 'dismissed' : 'open' );
				/* translators: %s: number of rows */
				$msg = sprintf( __( '%s findings updated.', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) );
				break;
			case 'ai':
			case 'ai_filter':
				$sel = $do === 'ai' ? $ids : AITP_Audit::ids_for( self::effective( $f ) );
				$r   = AITP_Audit::ai_check( $sel, 40 );
				if ( $r['stop'] === 'disabled' || $r['stop'] === 'not_configured' ) {
					$msg  = $r['stop'] === 'disabled' ? __( 'The AI check is turned off in the check settings below.', 'ai-translator-for-translatepress' ) : __( 'Enter the API key and model first.', 'ai-translator-for-translatepress' );
					$type = 'warning';
					break;
				}
				/* translators: 1: checked, 2: mismatches, 3: matches, 4: unsure */
				$msg = sprintf( __( 'AI check: %1$s checked — %2$s do not match, %3$s match, %4$s unsure.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['checked'] ), number_format_i18n( $r['mismatch'] ), number_format_i18n( $r['match'] ), number_format_i18n( $r['unsure'] ) );
				if ( $r['left'] ) {
					/* translators: %s: number of rows */
					$msg .= ' ' . sprintf( __( '%s not checked yet (time or provider limit); run it again.', 'ai-translator-for-translatepress' ), number_format_i18n( count( $r['left'] ) ) );
				}
				if ( $r['stop'] !== '' ) {
					$msg .= ' ' . AITP_Admin::code_label( $r['stop'] );
				}
				break;
			case 'import':
				$content = self::uploaded();
				if ( $content === null ) {
					$msg  = __( 'No file, or the file is larger than 10 MB.', 'ai-translator-for-translatepress' );
					$type = 'warning';
					break;
				}
				$r = AITP_Audit::import( $content );
				/* translators: 1: rows read, 2: rows added, 3: changed, 4: manual, 5: missing or unreadable, 6: on the accepted list */
				/* translators: 1: rows read, 2: rows added, 3: changed, 4: not translated now, 5: manual, 6: row missing, 7: unreadable, 8: on the accepted list */
				$msg = sprintf( __( 'Import: %1$s rows read, %2$s added. Not added — text changed since: %3$s, not translated now: %4$s, translated manually: %5$s, row no longer exists: %6$s, unreadable line: %7$s, on the accepted list: %8$s.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['read'] ), number_format_i18n( $r['added'] ), number_format_i18n( $r['changed'] ), number_format_i18n( $r['untranslated'] ), number_format_i18n( $r['manual'] ), number_format_i18n( $r['missing'] ), number_format_i18n( $r['bad'] ), number_format_i18n( $r['accepted'] ) );
				$f   = array( 'source' => 'import' ) + $f;
				break;
			case 'protect':
				$content = self::uploaded();
				if ( $content === null ) {
					$msg  = __( 'No file, or the file is larger than 10 MB.', 'ai-translator-for-translatepress' );
					$type = 'warning';
					break;
				}
				$r = AITP_Audit::protect( $content, isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '' );
				/* translators: 1: rows read, 2: added, 3: of them found by original text, 4: already on the list, 5: changed, 6: manual, 7: missing or unreadable, 8: original found more than once */
				/* translators: 1: rows read, 2: added, 3: of them found by original text, 4: already on the list, 5: changed, 6: not translated now, 7: manual, 8: row missing, 9: unreadable, 10: original found more than once */
				$msg = sprintf( __( 'Accepted list: %1$s rows read, %2$s added (%3$s of them found by their original text because the ID differs), %4$s already on the list. Not added — text differs from the site: %5$s, not translated now: %6$s, translated manually (protected anyway): %7$s, row no longer exists: %8$s, unreadable line: %9$s, original found more than once: %10$s.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['read'] ), number_format_i18n( $r['added'] ), number_format_i18n( $r['by_original'] ), number_format_i18n( $r['already'] ), number_format_i18n( $r['changed'] ), number_format_i18n( $r['untranslated'] ), number_format_i18n( $r['manual'] ), number_format_i18n( $r['missing'] ), number_format_i18n( $r['bad'] ), number_format_i18n( $r['duplicate'] ) );
				break;
			case 'unprotect':
				$n = AITP_Audit::unprotect( isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '' );
				/* translators: %s: number of rows */
				$msg = sprintf( __( '%s rows removed from the accepted list.', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) );
				break;
			case 'autofix_settings':
				$in  = isset( $_POST['x'] ) && is_array( $_POST['x'] ) ? map_deep( wp_unslash( $_POST['x'] ), 'sanitize_text_field' ) : array();
				$out = AITP_Autofix::save_settings( $in );
				$msg = $out['enabled'] ? __( 'Saved. The auto repair is allowed; start it below.', 'ai-translator-for-translatepress' ) : __( 'Saved. The auto repair is off.', 'ai-translator-for-translatepress' );
				break;
			case 'autofix_start':
				self::action_record( $form, array( 'do' => 'autofix_start', 'time' => time(), 'state' => 'running', 'batch' => 0, 'n' => 0 ) );
				$why = AITP_Autofix::start();
				self::action_record( $form, array( 'state' => 'done', 'why' => $why ) );
				if ( $why !== '' ) {
					/* translators: %s: reason */
					$msg  = sprintf( __( 'The auto repair cannot start: %s.', 'ai-translator-for-translatepress' ), self::autofix_reason( $why ) );
					$type = 'warning';
					break;
				}
				// Nothing is reset in this request: the first batch is left to the background
				// (a slow host would end this request before the batch is set up).
				if ( function_exists( 'spawn_cron' ) ) {
					spawn_cron();
				}
				$msg = __( 'Auto repair started. It continues in the background (WP-Cron); you can also advance it from this page.', 'ai-translator-for-translatepress' );
				break;
			case 'autofix_stop':
				AITP_Autofix::stop( 'manual' );
				$msg = __( 'Auto repair stopped. The current batch stays as it is: roll it back under Repairs, or resume later.', 'ai-translator-for-translatepress' );
				break;
			case 'settings':
				$in = isset( $_POST['a'] ) && is_array( $_POST['a'] ) ? wp_unslash( $_POST['a'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only checked for presence.
				AITP_Audit::save_settings( $in );
				$msg = __( 'Saved.', 'ai-translator-for-translatepress' );
				break;
		}
		if ( $msg !== '' ) {
			set_transient( 'aitp_flash_' . get_current_user_id(), array( 'type' => $type, 'message' => $msg ), 120 );
		}
		wp_safe_redirect( self::url( self::filter_args( $f ) ) );
		exit;
	}

	/** Download the backup of one repair (JSON). */
	public static function download_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ), 403 );
		}
		check_admin_referer( 'aitp_audit_backup' );
		$batch = isset( $_GET['batch'] ) ? (int) $_GET['batch'] : 0;
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="aitp-repair-' . $batch . '.json"' );
		echo wp_json_encode( AITP_Audit::backup_export( $batch ), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		exit;
	}

	/** One auto repair step from the open admin page (AJAX). */
	public static function ajax_autofix_step() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'aitp_autofix_step' );
		AITP_Admin::owner_language();
		$r = AITP_Autofix::step( 25 );
		$s = $r['state'];
		/* translators: 1: batches, 2: rows */
		$text = sprintf( __( '%1$s batches done, %2$s rows passing', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['batches'] ), number_format_i18n( (int) $s['rows_ok'] ) );
		if ( $s['batch'] ) {
			/* translators: 1: pages visited, 2: pages, 3: round */
			$text .= ' — ' . sprintf( __( 'current batch: page %1$s of %2$s, round %3$s', 'ai-translator-for-translatepress' ), number_format_i18n( min( (int) $s['batch']['ui'], count( AITP_Autofix::round_urls( $s['batch'] ) ) ) ), number_format_i18n( count( AITP_Autofix::round_urls( $s['batch'] ) ) ), number_format_i18n( (int) $s['batch']['pass'] ) );
		}
		if ( $s['status'] === 'stopped' ) {
			$text .= ' — ' . __( 'stopped', 'ai-translator-for-translatepress' ) . ': ' . self::autofix_reason( $s['reason'] );
		} elseif ( $s['status'] === 'done' ) {
			$text .= ' — ' . __( 'finished', 'ai-translator-for-translatepress' );
		} elseif ( $r['result'] === 'waiting' ) {
			$text .= ' — ' . self::autofix_reason( $s['wait_reason'] );
		} elseif ( $r['result'] === 'busy' ) {
			$text .= ' — ' . __( 'another run is in progress', 'ai-translator-for-translatepress' );
		}
		wp_send_json_success(
			array(
				'result' => $r['result'],
				'wait'   => min( 60, max( 2, (int) $r['wait'] ) ),
				'text'   => $text,
				'stop'   => in_array( $s['status'], array( 'stopped', 'done', 'idle' ), true ),
			)
		);
	}

	/** One scan step from the open admin page (AJAX). */
	public static function ajax_step() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'aitp_audit_step' );
		AITP_Admin::owner_language();
		$r = AITP_Audit::step( 20 );
		$s = $r['state'];
		/* translators: 1: rows checked, 2: open findings */
		$text = sprintf( __( '%1$s checked, %2$s findings', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['scanned'] ), number_format_i18n( AITP_Audit::counts()['open'] ) );
		if ( $r['result'] === 'busy' ) {
			$why   = array(
				'no_tp'    => __( 'TranslatePress is not active', 'ai-translator-for-translatepress' ),
				'database' => __( 'the database did not answer; it is tried again', 'ai-translator-for-translatepress' ),
			);
			$text .= ' — ' . ( isset( $why[ $r['why'] ] ) ? $why[ $r['why'] ] : __( 'another run is in progress', 'ai-translator-for-translatepress' ) );
		}
		wp_send_json_success(
			array(
				'result' => $r['result'],
				'wait'   => $r['result'] === 'busy' ? 10 : 0,
				'text'   => $text,
				'stop'   => in_array( $r['result'], array( 'done', 'idle' ), true ),
			)
		);
	}
}

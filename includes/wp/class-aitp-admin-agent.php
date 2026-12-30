<?php
/**
 * Home page: the card "Let my own AI do it" (0.8.0) with everything the owner needs: connect a
 * tool, look at the first texts, go on, pause, see the changes, undo, disconnect. The work
 * itself is in AITP_Agent.
 *
 * The card is redrawn while the page is open (AJAX agent_step). The key is shown once, in the
 * panel next to the card, which is not redrawn.
 *
 * Wording rule of the home page: no technical terms (AITP_Home_Logic::jargon(), tested).
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Admin_Agent {

	/** @return string Address of the card. */
	public static function url() {
		return AITP_Admin_Home::url() . '#aitp-agent';
	}

	/** Card and connect panel, where the owner allows it and there is a language to translate into. */
	public static function render() {
		if ( ! AITP_Agent::enabled() || ! AITP_Queue::tp_languages() ) {
			return;
		}
		echo '<p id="aitp-agent-say" class="screen-reader-text" aria-live="polite"></p>';
		self::card();
		echo '<div id="aitp-agent-connect" class="aitp-card aitp-agent-connect" hidden tabindex="-1" aria-labelledby="aitp-agent-connect-h">';
		self::panel();
		echo '</div>';
	}

	/**
	 * @param array $k Connected tool.
	 * @return string Its name.
	 */
	private static function tool_name( $k ) {
		$t = is_array( $k ) ? $k['tool'] : (string) $k;
		if ( $t === 'codex' ) {
			return 'Codex';
		}
		if ( $t === 'claude' ) {
			return 'Claude Code';
		}
		$c = is_array( $k ) ? (string) $k['client'] : '';
		// Connected with the text to paste (0.8.4): the tool named itself.
		if ( stripos( $c, 'codex' ) !== false ) {
			return 'Codex';
		}
		if ( stripos( $c, 'claude' ) !== false ) {
			return 'Claude Code';
		}
		return $c !== '' ? $c : __( 'Your AI', 'ai-translator-for-translatepress' );
	}

	/** @return string What the owner tells the tool. */
	private static function sentence() {
		/* translators: %s: name of the connection, e.g. translate-example-com. The owner says this to the AI tool. */
		return sprintf( __( 'Use the tool "%s" to translate my website, one pack after another, until it says stop. Use only this tool, and do not change any files on my computer.', 'ai-translator-for-translatepress' ), AITP_Agent::server_name() );
	}

	/**
	 * A text to copy.
	 *
	 * @param string $text  Text.
	 * @param string $label What it is, for screen readers.
	 * @param string $copy  Button text.
	 * @param int    $rows  Rows of the field.
	 * @param bool   $main  The one thing to do here: the button stands out, the field does not grow.
	 */
	private static function copy_box( $text, $label, $copy, $rows = 2, $main = false ) {
		echo '<div class="aitp-copy-box' . ( $main ? ' aitp-copy-main' : '' ) . '"><textarea class="large-text' . ( $rows > 2 ? ' code' : '' ) . '" rows="' . (int) $rows . '" readonly aria-label="' . esc_attr( $label ) . '"' . ( $rows > 2 ? ' dir="ltr" spellcheck="false"' : '' ) . '>' . esc_textarea( $text ) . '</textarea><p><button type="button" class="button' . ( $main ? ' button-primary' : '' ) . ' aitp-copy" data-done="' . esc_attr__( 'Copied.', 'ai-translator-for-translatepress' ) . '">' . esc_html( $copy ) . '</button></p></div>';
	}

	/**
	 * Numbers of things to do, in words.
	 *
	 * @param array $todo AITP_Agent::todo().
	 * @return string ('' = nothing, or nothing found yet.)
	 */
	private static function todo_text( array $todo ) {
		$fix = array_sum( $todo['fix'] );
		$new = array_sum( $todo['new'] );
		$p   = array();
		if ( $fix ) {
			/* translators: %s: number of texts */
			$p[] = sprintf( __( '%s wrong translations', 'ai-translator-for-translatepress' ), number_format_i18n( $fix ) );
			$rule = isset( $todo['rule'] ) ? min( $fix, (int) $todo['rule'] ) : 0;
			if ( $rule ) {
				/* translators: %s: number of texts. Follows "N wrong translations". */
				$p[ count( $p ) - 1 ] .= sprintf( __( ' (%s of them only lost a number or a mark: repaired by rule, without the AI)', 'ai-translator-for-translatepress' ), number_format_i18n( $rule ) );
			}
		}
		if ( $new ) {
			/* translators: %s: number of texts */
			$p[] = sprintf( __( '%s texts without a translation', 'ai-translator-for-translatepress' ), number_format_i18n( $new ) );
		}
		if ( ! empty( $todo['review'] ) && ! empty( $todo['unsure'] ) ) {
			/* translators: %s: number of texts */
			$p[] = sprintf( __( '%s translations to look at', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $todo['unsure'] ) );
		}
		if ( ! empty( $todo['short_on'] ) && (int) $todo['short'] > 1 ) {
			/* translators: %s: number of texts */
			$p[] = sprintf( __( 'about %s short texts to go through', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $todo['short'] ) );
		}
		$t = implode( AITP_Admin_Home::list_separator(), $p );
		/* translators: %s: numbers found so far */
		return $t !== '' && $todo['counting'] ? sprintf( __( '%s (still counting…)', 'ai-translator-for-translatepress' ), $t ) : $t;
	}

	/** The card in its present state. */
	public static function card() {
		$s     = AITP_Agent::state();
		$keys  = AITP_Agent::keys();
		$stage = AITP_Agent::stage();
		$shown = $stage;
		$todo  = AITP_Agent::todo( $s );
		$audit = AITP_Audit::state();
		$last  = null;
		foreach ( $keys as $k ) {
			// Waiting: for the one connected last. Else: the one at work.
			$last = $last === null || $stage === 'waiting' || $k['tool'] === $s['tool'] ? $k : $last;
		}
		$who  = self::tool_name( $last ? $last : ( $s['tool'] !== '' ? $s['tool'] : 'other' ) );
		$done = (int) $s['fixed'] + (int) $s['added'];
		$live = $todo['counting'] ? 1000 : 0;
		$say  = '';
		$b    = array(); // Buttons, in order.
		ob_start();
		switch ( $stage ) {
			case 'none':
				echo '<p>' . esc_html__( 'Do you pay for ChatGPT or Claude and do not use up what your plan includes? Let it repair and complete the translations of this site. When your allowance runs out it stops; what is done stays.', 'ai-translator-for-translatepress' ) . '</p>';
				$b = array( 'connect' => true, 'scan' => self::todo_line( $todo, $audit ) );
				break;
			case 'waiting':
				if ( $last && $last['used'] ) {
					$shown = 'connected'; // A stage of its own for the page: read out, and seen by the script.
					/* translators: %s: name of the AI tool */
					$say = sprintf( __( '%s is connected. Now tell it to start:', 'ai-translator-for-translatepress' ), $who );
					echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
					self::copy_box( self::sentence(), __( 'What to tell your AI', 'ai-translator-for-translatepress' ), __( 'Copy the sentence', 'ai-translator-for-translatepress' ) );
				} else {
					/* translators: %s: name of the AI tool */
					$say = sprintf( __( 'Waiting for %s to connect…', 'ai-translator-for-translatepress' ), $who );
					echo '<p class="aitp-big">' . esc_html( $say ) . '</p><p class="aitp-muted">' . esc_html__( 'This changes by itself as soon as it is connected. The settings were shown once; if you no longer have them, connect again.', 'ai-translator-for-translatepress' ) . '</p>';
				}
				$scan = false;
				if ( $done ) {
					self::tiles( $s, $todo );
				} else {
					$scan = self::todo_line( $todo, $audit );
				}
				$b    = array( 'scan' => $scan, 'reconnect' => true, 'off' => $last ? $last['id'] : '', 'csv' => true, 'undo' => true );
				$live = $live ? $live : 4000;
				break;
			case 'resume':
				/* translators: %s: name of the AI tool */
				$say = sprintf( __( 'Now say "go on" to %s, too.', 'ai-translator-for-translatepress' ), $who );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p><p>' . esc_html__( 'It stopped and does not notice by itself that it may go on. If that conversation is closed, open a new one and say:', 'ai-translator-for-translatepress' ) . '</p>';
				self::copy_box( self::sentence(), __( 'What to tell your AI', 'ai-translator-for-translatepress' ), __( 'Copy the sentence', 'ai-translator-for-translatepress' ) );
				if ( $done ) {
					self::tiles( $s, $todo );
				}
				$b    = array( 'csv' => true, 'undo' => true );
				$live = $live ? $live : 4000;
				break;
			case 'working':
				/* translators: %s: name of the AI tool */
				$say = sprintf( __( '%s is translating.', 'ai-translator-for-translatepress' ), $who );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				self::tiles( $s, $todo );
				$name = $s['lang'] !== '' ? AITP_Admin_Home::language_names( array( $s['lang'] ) )[0] : '';
				/* translators: %s: how long ago ("2 mins") */
				echo '<p>' . esc_html( sprintf( __( 'It last came for texts %s ago.', 'ai-translator-for-translatepress' ), human_time_diff( (int) $s['last'] ) ) ) . ( $name !== '' ? ' ' . esc_html( /* translators: %s: language */ sprintf( __( 'Now translating: %s.', 'ai-translator-for-translatepress' ), $name ) ) : '' ) . '</p>';
				if ( $s['phase'] === 'trial' ) {
					/* translators: %s: number of texts */
					echo '<p>' . esc_html( sprintf( __( 'After the first %s texts it stops so that you can look at them. That happens only once.', 'ai-translator-for-translatepress' ), number_format_i18n( AITP_Agent_Logic::TRIAL ) ) ) . '</p>';
				}
				$b    = array( 'pause' => true, 'csv' => true, 'undo' => true );
				$live = 5000;
				break;
			case 'idle':
				/* translators: 1: name of the AI tool, 2: a length of time ("40 mins") */
				$say = sprintf( __( 'Stopped: %1$s has not come for texts for %2$s.', 'ai-translator-for-translatepress' ), $who, human_time_diff( (int) $s['last'] ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				echo '<p>' . esc_html__( 'Most likely your allowance is used up for now, or the conversation was closed. Nothing is lost: what is done is on the site already.', 'ai-translator-for-translatepress' ) . '</p>';
				self::tiles( $s, $todo );
				/* translators: %s: name of the AI tool */
				echo '<p>' . esc_html( sprintf( __( 'To go on, open a new conversation in %s when your allowance is back, and say:', 'ai-translator-for-translatepress' ), $who ) ) . '</p>';
				self::copy_box( self::sentence(), __( 'What to tell your AI', 'ai-translator-for-translatepress' ), __( 'Copy the sentence', 'ai-translator-for-translatepress' ) );
				$b    = array( 'csv' => true, 'undo' => true );
				$live = $live ? $live : 15000;
				break;
			case 'look':
				/* translators: 1: name of the AI tool, 2: number of texts */
				$say = sprintf( __( '%1$s translated the first %2$s texts and stopped, so that you can look at them.', 'ai-translator-for-translatepress' ), $who, number_format_i18n( $done ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p><p>' . esc_html__( 'All of them passed the automatic checks, and they are on the site already. If they look right, go on; it does not stop for this again.', 'ai-translator-for-translatepress' ) . '</p>';
				self::samples();
				$b = array( 'go' => __( 'Go on', 'ai-translator-for-translatepress' ), 'csv' => true, 'undo' => true );
				break;
			case 'paused':
				/* translators: %s: number of texts */
				$say = sprintf( __( 'Paused after %s texts.', 'ai-translator-for-translatepress' ), number_format_i18n( $done ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				self::tiles( $s, $todo );
				$b = array( 'go' => __( 'Go on', 'ai-translator-for-translatepress' ), 'csv' => true, 'undo' => true );
				break;
			case 'limit':
				/* translators: %s: number of texts */
				$say = sprintf( __( 'Stopped: the %s texts you allowed for this time are done.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['limit'] ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				self::tiles( $s, $todo );
				$b = array( 'go' => __( 'Go on', 'ai-translator-for-translatepress' ), 'csv' => true, 'undo' => true );
				break;
			case 'stopped':
				if ( $s['halt'] !== '' ) {
					$say = __( 'Stopped: your site cannot save anything at the moment.', 'ai-translator-for-translatepress' );
					echo '<p class="aitp-big">' . esc_html( $say ) . '</p><p>' . esc_html__( 'Its database takes no new entries: it may be full or damaged. Please ask the company that hosts your site. Nothing that was done is lost. When it works again, just tell your AI to go on.', 'ai-translator-for-translatepress' ) . '</p>';
					self::tiles( $s, $todo );
					$b = array( 'connect' => ! $keys, 'csv' => true, 'undo' => true );
					break;
				}
				$say = __( 'Stopped: too many translations did not pass the checks.', 'ai-translator-for-translatepress' );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				/* translators: %s: number of packs */
				echo '<p>' . esc_html( sprintf( __( 'It happened %s times in a row, so it stopped to be safe. None of the refused translations was put on the site. Choose a stronger model in your AI tool, or let it think longer, then go on.', 'ai-translator-for-translatepress' ), number_format_i18n( AITP_Agent_Logic::BAD_PACKS ) ) ) . '</p>';
				self::tiles( $s, $todo );
				$b = array( 'go' => __( 'Go on', 'ai-translator-for-translatepress' ), 'csv' => true, 'undo' => true );
				break;
			case 'done':
				/* translators: %s: number of texts */
				$say = $s['phase'] === 'done' ? sprintf( __( 'Finished: %s texts are done, and there is nothing left to translate.', 'ai-translator-for-translatepress' ), number_format_i18n( $done ) )
					/* translators: %s: number of texts */
					: sprintf( __( 'No AI is connected now. %s texts were done.', 'ai-translator-for-translatepress' ), number_format_i18n( $done ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				if ( ! $s['trusted'] && $done ) {
					self::samples();
				}
				if ( $keys && $s['phase'] === 'done' && ! empty( $todo['review'] ) && ( ! empty( $todo['unsure'] ) || ! empty( $todo['short'] ) ) ) {
					// 0.8.4: switched on after the end. Nothing happens until the tool is told.
					echo '<p><strong>' . esc_html__( 'Now tell your AI to start once more: it will look at the translations named below.', 'ai-translator-for-translatepress' ) . '</strong></p>';
				} elseif ( $keys && $s['phase'] === 'done' && array_sum( $todo['fix'] ) > (int) $todo['rule'] ) {
					// 0.8.5: the owner let it try again what it had tried in vain.
					echo '<p><strong>' . esc_html__( 'Now tell your AI to start once more: there are translations for it to repair.', 'ai-translator-for-translatepress' ) . '</strong></p>';
				} elseif ( $keys && $s['phase'] === 'done' ) {
					echo '<p>' . esc_html__( 'When new articles need translating, just tell your AI to start again.', 'ai-translator-for-translatepress' ) . '</p>';
				}
				$b    = array( 'connect' => ! $keys, 'scan' => ! $keys && self::todo_line( $todo, $audit ), 'csv' => true, 'undo' => true );
				$live = ! $live && $keys ? 15000 : $live; // It may be told to start again while the page is open.
				break;
			case 'undoing':
				$n   = count( (array) $s['undo']['left'] );
				$say = __( 'Putting the old translations back…', 'ai-translator-for-translatepress' );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p><p>' . esc_html(
					/* translators: 1: texts put back, 2: parts left */
					sprintf( __( '%1$s texts are back so far; parts left: %2$s. It is fastest while this page is open. If you close it, it goes on by itself, only more slowly.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['undo']['restored'] ), number_format_i18n( $n ) )
				) . '</p>';
				$live = 500;
				$off  = AITP_Audit::out_of_reach() === 'no_tp';
				if ( $off || ! empty( $s['undo']['stuck'] ) ) {
					echo '<p>' . esc_html( $off ? __( 'TranslatePress is switched off at the moment. The rest is put back as soon as it is active again.', 'ai-translator-for-translatepress' ) : __( 'The database of your site does not take the next texts at the moment. It is tried again by itself; you need not do anything.', 'ai-translator-for-translatepress' ) ) . '</p>';
					$live = 15000;
				}
				break;
			case 'undone':
				/* translators: %s: number of texts */
				$say = sprintf( __( 'Undone: %s texts are as they were before.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) ( isset( $s['undo']['restored'] ) ? $s['undo']['restored'] : 0 ) ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				if ( ! empty( $s['undo']['kept'] ) ) {
					/* translators: %s: number of texts */
					echo '<p>' . esc_html( sprintf( __( '%s were left as they are, because somebody changed or approved them since.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['undo']['kept'] ) ) ) . '</p>';
				}
				if ( ! empty( $s['undo']['gone'] ) ) {
					/* translators: %s: number of texts */
					echo '<p>' . esc_html( sprintf( __( '%s are not there any more: TranslatePress has removed them since.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['undo']['gone'] ) ) ) . '</p>';
				}
				if ( ! empty( $s['undo']['lost'] ) ) {
					/* translators: %s: number of texts */
					echo '<p class="aitp-field-error">' . esc_html( sprintf( __( '%s could not be put back: they are not in the translation table now, or the database did not take them. Their old translations are kept, and you can try again.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['undo']['lost'] ) ) ) . ' <a href="' . esc_url( AITP_Admin::url( 'audit' ) . '#aitp-repairs' ) . '">' . esc_html__( 'Open the list of repairs', 'ai-translator-for-translatepress' ) . '</a></p>';
				}
				$b         = $keys ? array( 'go' => __( 'Start again', 'ai-translator-for-translatepress' ) ) : array( 'connect' => true );
				$b['scan'] = self::todo_line( $todo, $audit );
				break;
		}
		self::notes( $s, $keys, $stage );
		self::unsure( $s, $keys, $stage, $todo );
		self::buttons( $b, $keys, $who, $s );
		if ( $keys && ! in_array( $stage, array( 'undoing', 'waiting' ), true ) ) {
			self::more( $s, $keys, $stage );
		}
		if ( in_array( $stage, array( 'none', 'waiting' ), true ) ) {
			self::who_translates_new_pages();
		}
		if ( $audit['status'] === 'running' ) {
			$live = 1000;
		}
		$body = (string) ob_get_clean();
		// Whether the AI the text was made for is here: no key of that kind is unused (a new text gives up the unused ones).
		$came = ! array_filter( $keys, function ( $k ) { return $k['tool'] === 'other' && ! (int) $k['used']; } );
		echo '<div class="aitp-card aitp-agent" id="aitp-agent" data-stage="' . esc_attr( $shown ) . '" data-came="' . ( $came ? '1' : '0' ) . '" data-live="' . esc_attr( $live ? (string) $live : '' ) . '" data-say="' . esc_attr( $say ) . '"><h2>' . esc_html__( 'Let my own AI translate', 'ai-translator-for-translatepress' ) . ' <span class="aitp-tag aitp-tag-ok">' . esc_html__( 'uses your plan\'s allowance', 'ai-translator-for-translatepress' ) . '</span></h2>' . $body . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
	}

	/**
	 * 0.8.4: the translations the check is not sure about. The owner says whether the AI looks at
	 * them as well; what it found right is told, with the place where that can be taken back.
	 *
	 * @param array  $s     State.
	 * @param array  $keys  Connected tools.
	 * @param string $stage Stage shown.
	 * @param array  $todo  Numbers.
	 */
	private static function unsure( array $s, array $keys, $stage, array $todo ) {
		if ( in_array( $stage, array( 'undoing', 'undone' ), true ) ) {
			return;
		}
		if ( (int) $s['seen'] ) {
			/* translators: %s: number of texts */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( 'Your AI also looked at %s translations the check was not sure about and found them right. Nothing was changed there.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['seen'] ) ) ) . ' <a href="' . esc_url( AITP_Admin::url( 'audit' ) . '#aitp-accepted' ) . '">' . esc_html__( 'They are on the accepted list, where you can take that back.', 'ai-translator-for-translatepress' ) . '</a></p>';
		}
		if ( ! $keys || $stage === 'waiting' ) {
			return;
		}
		$n = (int) $todo['unsure'];
		if ( ! empty( $s['review'] ) ) {
			echo '<div class="aitp-agent-unsure"><p>' . esc_html(
				$n
					/* translators: %s: number of texts */
					? sprintf( __( 'Your AI also looks at the translations the check is not sure about (%s left): what is right stays as it is, only what is wrong is translated again.', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) )
					: __( 'Your AI also looks at the translations the check is not sure about (none at the moment): what is right stays as it is, only what is wrong is translated again.', 'ai-translator-for-translatepress' )
			) . '</p>';
			AITP_Admin_Home::action_button( 'agent_review', __( 'Do not look at these any more', 'ai-translator-for-translatepress' ), 'button-link', array( 'on' => '0' ) );
			echo '</div>';
		} elseif ( $n ) {
			/* translators: %s: number of texts */
			echo '<div class="aitp-agent-unsure"><p>' . esc_html( sprintf( __( 'The check is not sure about %s more translations ("not sure" and "for reference"). Your AI can look at them one by one as well: what is right stays as it is, only what is wrong is translated again.', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) ) ) . '</p>';
			AITP_Admin_Home::action_button( 'agent_review', __( 'Let my AI look at these too', 'ai-translator-for-translatepress' ), 'button', array( 'on' => '1' ) );
			echo '</div>';
		}
		// 0.8.5: every short text once, also those no check doubts.
		if ( ! empty( $todo['short_on'] ) ) {
			$left = (int) $todo['short'];
			echo '<div class="aitp-agent-unsure"><p>' . esc_html(
				$left > 1
					/* translators: %s: number of texts */
					? sprintf( __( 'Your AI is also going through every short text (headings, buttons, labels), about %s still to go: what is right stays as it is, only what is wrong is translated again.', 'ai-translator-for-translatepress' ), number_format_i18n( $left ) )
					: __( 'Your AI is also going through every short text (headings, buttons, labels): what is right stays as it is, only what is wrong is translated again.', 'ai-translator-for-translatepress' )
			) . '</p>';
			AITP_Admin_Home::action_button( 'agent_short', __( 'Stop going through short texts', 'ai-translator-for-translatepress' ), 'button-link', array( 'on' => '0' ) );
			echo '</div>';
		} else {
			echo '<div class="aitp-agent-unsure">';
			if ( (int) $s['short_end'] ) {
				/* translators: %s: date */
				echo '<p class="aitp-muted">' . esc_html( sprintf( __( 'Your AI went through every short text on %s.', 'ai-translator-for-translatepress' ), wp_date( 'Y-m-d', (int) $s['short_end'] ) ) ) . '</p>';
			}
			echo '<p>' . esc_html__( 'When a short text (a heading, a button, a label) has the translation of another text, no check can tell: the lengths fit. Your AI can go through all of them once: what is right stays as it is, only what is wrong is translated again. On a large site this takes hours and a good part of your allowance.', 'ai-translator-for-translatepress' ) . '</p>';
			AITP_Admin_Home::action_button( 'agent_short', (int) $s['short_end'] ? __( 'Let my AI go through all short texts again', 'ai-translator-for-translatepress' ) : __( 'Let my AI go through all short texts', 'ai-translator-for-translatepress' ), 'button', array( 'on' => '1' ) );
			echo '</div>';
		}
	}

	/**
	 * What there is to do, and the check of old translations when it was never run.
	 *
	 * @param array $todo  Numbers.
	 * @param array $audit State of the check.
	 * @return bool Whether to offer the check.
	 */
	private static function todo_line( array $todo, array $audit ) {
		$t = self::todo_text( $todo );
		if ( $t !== '' ) {
			/* translators: %s: numbers ("12 wrong translations, 300 texts without a translation") */
			echo '<p><strong>' . esc_html( sprintf( __( 'It can do now: %s.', 'ai-translator-for-translatepress' ), rtrim( $t, '.' ) ) ) . '</strong></p>';
		} elseif ( $todo['counting'] ) {
			echo '<p>' . esc_html__( 'Counting what there is to do…', 'ai-translator-for-translatepress' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'There is nothing to translate or repair at the moment.', 'ai-translator-for-translatepress' ) . '</p>';
		}
		if ( $audit['status'] === 'running' ) {
			/* translators: %s: rows checked */
			echo '<p>' . esc_html( sprintf( __( 'Checking the old translations for mistakes: %s looked at.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $audit['scanned'] ) ) ) . '</p>';
		} elseif ( $audit['status'] !== 'done' ) {
			echo '<p>' . esc_html__( 'The translations the site already has were not checked for mistakes yet. The check only looks and changes nothing; it costs nothing.', 'ai-translator-for-translatepress' ) . '</p>';
			return true;
		}
		return false;
	}

	/**
	 * Three figures.
	 *
	 * @param array $s    State.
	 * @param array $todo Numbers.
	 */
	private static function tiles( array $s, array $todo ) {
		$tile = function ( $label, $number, $note ) {
			echo '<div class="aitp-tile"><p class="aitp-tile-label">' . esc_html( $label ) . '</p><p class="aitp-tile-number">' . esc_html( $number ) . '</p><p class="aitp-muted">' . esc_html( $note ) . '</p></div>';
		};
		$today = $s['day']['d'] === wp_date( 'Y-m-d' ) ? (int) $s['day']['n'] : 0;
		echo '<div class="aitp-tiles">';
		/* translators: 1: wrong translations replaced, 2: missing ones added */
		$tile( __( 'Done', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['fixed'] + (int) $s['added'] ), sprintf( __( '%1$s repaired, %2$s new', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['fixed'] ), number_format_i18n( (int) $s['added'] ) ) );
		$tile( __( 'Today', 'ai-translator-for-translatepress' ), number_format_i18n( $today ), __( 'pieces of text', 'ai-translator-for-translatepress' ) );
		$left = array_sum( $todo['fix'] ) + array_sum( $todo['new'] ) + ( ! empty( $todo['review'] ) ? (int) $todo['unsure'] + (int) $todo['short'] : 0 );
		$tile( __( 'Left', 'ai-translator-for-translatepress' ), ( $left || ! $todo['counting'] ? number_format_i18n( $left ) : '' ) . ( $todo['counting'] ? '…' : '' ), $todo['counting'] ? __( 'still counting…', 'ai-translator-for-translatepress' ) : __( 'pieces of text', 'ai-translator-for-translatepress' ) );
		echo '</div>';
		if ( (int) $s['back'] ) {
			/* translators: %s: number of texts */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( '%s times a translation did not pass the checks and was sent back to be done again.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['back'] ) ) ) . '</p>';
		}
	}

	/** Ten of the texts, before and after. */
	private static function samples() {
		$list = AITP_Agent::samples( 10 );
		if ( ! $list ) {
			return;
		}
		$show = function ( $html ) {
			$t = trim( AITP_Markup::text_only( html_entity_decode( (string) $html, ENT_QUOTES ) ) );
			return AITP_Translator::excerpt( $t !== '' ? $t : (string) $html, 220 );
		};
		$head  = array( __( 'Language', 'ai-translator-for-translatepress' ), __( 'Original', 'ai-translator-for-translatepress' ), __( 'Before', 'ai-translator-for-translatepress' ), __( 'Now', 'ai-translator-for-translatepress' ) );
		$codes = array_values( array_unique( wp_list_pluck( $list, 'lang' ) ) );
		$names = array_combine( $codes, AITP_Admin_Home::language_names( $codes ) );
		echo '<table class="widefat striped aitp-agent-samples"><thead><tr>';
		foreach ( $head as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $list as $r ) {
			$old = trim( (string) $r['before'] ) === '' ? '<span class="aitp-muted">' . esc_html__( '(none)', 'ai-translator-for-translatepress' ) . '</span>' : '<bdi>' . esc_html( $show( $r['before'] ) ) . '</bdi>';
			echo '<tr><td data-label="' . esc_attr( $head[0] ) . '">' . esc_html( $names[ $r['lang'] ] ) . '</td><td data-label="' . esc_attr( $head[1] ) . '"><bdi>' . esc_html( $show( $r['original'] ) ) . '</bdi></td><td data-label="' . esc_attr( $head[2] ) . '">' . $old . '</td><td data-label="' . esc_attr( $head[3] ) . '"><bdi>' . esc_html( $show( $r['now'] ) ) . '</bdi></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $old is escaped above.
		}
		echo '</tbody></table>';
	}

	/**
	 * What the owner should know besides.
	 *
	 * @param array   $s     State.
	 * @param array[] $keys  Connected tools.
	 * @param string  $stage Stage.
	 */
	private static function notes( array $s, array $keys, $stage ) {
		$bad = (int) get_transient( AITP_Agent::BADKEY );
		$new = $keys ? max( array_map( 'intval', wp_list_pluck( $keys, 'made' ) ) ) : 0;
		if ( $bad && $bad >= $new ) {
			/* translators: %s: how long ago ("2 mins") */
			echo '<p class="aitp-field-error">' . esc_html( sprintf( __( 'An AI tool tried to connect %s ago with a key this site does not know (any more). Connect again and replace the old settings in the tool with the new ones.', 'ai-translator-for-translatepress' ), human_time_diff( $bad ) ) ) . '</p>';
		}
		if ( $keys && AITP_Autofix::state()['status'] === 'running' ) {
			echo '<p>' . esc_html__( 'The site is repairing translations itself at the moment; your AI has to wait until that is finished.', 'ai-translator-for-translatepress' ) . '</p>';
		}
		// 0.8.5: nothing is "left for you": the owner need not read the language. The AI may try again; the rest stays as it is.
		$never = in_array( $stage, array( 'undone', 'undoing', 'none' ), true ) ? 0 : AITP_Agent::not_for_ai( $s );
		if ( (int) $s['gave_up'] && $stage !== 'undone' ) {
			/* translators: %s: number of texts */
			echo '<div class="aitp-agent-unsure"><p>' . esc_html( sprintf( __( '%s texts stay as they are for now: after several tries your AI had no translation for them that passed the checks. Nothing was changed there; they are at the end of the list of changes.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['gave_up'] ) ) ) . '</p>';
			if ( $keys && $stage !== 'undoing' ) {
				AITP_Admin_Home::action_button( 'agent_retry', __( 'Let my AI try these again', 'ai-translator-for-translatepress' ), 'button' );
			}
			echo '</div>';
		}
		if ( $never ) {
			/* translators: %s: number of texts */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( '%s more are not given to an AI and stay as they are: very long texts, data meant for programs, or code this site cannot store.', 'ai-translator-for-translatepress' ), number_format_i18n( $never ) ) ) . '</p>';
		}
		$twin = min( (int) $s['twin'], (int) $s['fixed'] );
		if ( $twin && ! in_array( $stage, array( 'undone', 'undoing' ), true ) ) {
			/* translators: %s: number of texts */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( '%s of the repaired ones are further copies of a text this site stored more than once: they took the same translation, without any AI.', 'ai-translator-for-translatepress' ), number_format_i18n( $twin ) ) ) . '</p>';
		}
		$copied = min( (int) $s['copied'], (int) $s['added'] );
		if ( $copied && ! in_array( $stage, array( 'undone', 'undoing' ), true ) ) {
			/* translators: %s: number of texts */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( '%s of the new ones took the translation this site already had for the same text, without any AI.', 'ai-translator-for-translatepress' ), number_format_i18n( $copied ) ) ) . '</p>';
		}
		if ( (int) $s['rule'] && ! in_array( $stage, array( 'undone', 'undoing' ), true ) ) {
			/* translators: %s: number of texts */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( '%s more were repaired by a simple rule, without any AI.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $s['rule'] ) ) ) . '</p>';
		}
	}

	/**
	 * @param array   $b    Which buttons: go (label), connect, scan, reconnect, pause, csv and undo (where there is something), off (key id).
	 * @param array[] $keys Connected tools.
	 * @param string  $who  Name of the tool at work.
	 * @param array   $s    State.
	 */
	private static function buttons( array $b, array $keys, $who, array $s ) {
		$changed = (bool) array_filter( (array) $s['batches'] );
		echo '<div class="aitp-agent-buttons">'; // Not a paragraph: browsers close that before a form.
		if ( ! empty( $b['connect'] ) ) {
			echo '<button type="button" class="button button-primary aitp-agent-open" aria-expanded="false" aria-controls="aitp-agent-connect">' . esc_html__( 'Connect my AI', 'ai-translator-for-translatepress' ) . '</button> <noscript>' . esc_html__( 'This needs JavaScript in your browser.', 'ai-translator-for-translatepress' ) . '</noscript>';
		}
		if ( ! empty( $b['go'] ) ) {
			AITP_Admin_Home::action_button( 'agent_go', $b['go'], 'button button-primary' );
			echo ' ';
		}
		if ( ! empty( $b['scan'] ) ) {
			AITP_Admin_Home::action_button( 'scan', __( 'Check old translations', 'ai-translator-for-translatepress' ), 'button' );
			echo ' ';
		}
		if ( ! empty( $b['pause'] ) ) {
			AITP_Admin_Home::action_button( 'agent_pause', __( 'Pause', 'ai-translator-for-translatepress' ), 'button' );
			echo ' ';
		}
		if ( ! empty( $b['csv'] ) && ( $changed || (int) $s['gave_up'] ) ) {
			AITP_Admin_Home::action_button( 'agent_csv', __( 'Download all changes', 'ai-translator-for-translatepress' ), 'button' );
			echo ' ';
		}
		if ( ! empty( $b['undo'] ) && $changed ) {
			AITP_Admin_Home::action_button( 'agent_undo', __( 'Undo all of it', 'ai-translator-for-translatepress' ), 'button', array(), __( 'Put every text your AI changed back as it was before? What somebody changed or approved since then is kept.', 'ai-translator-for-translatepress' ) );
			echo ' ';
		}
		if ( ! empty( $b['reconnect'] ) ) {
			echo '<button type="button" class="button aitp-agent-open" aria-expanded="false" aria-controls="aitp-agent-connect">' . esc_html__( 'Connect again', 'ai-translator-for-translatepress' ) . '</button> ';
		}
		if ( ! empty( $b['off'] ) ) {
			AITP_Admin_Home::action_button( 'agent_off', __( 'Cancel', 'ai-translator-for-translatepress' ), 'button-link', array( 'id' => $b['off'] ) ); // Only the one that is waited for.
		}
		echo '</div>';
		if ( ! empty( $b['go'] ) && $keys ) {
			/* translators: 1: button, 2: name of the AI tool */
			echo '<p class="aitp-muted">' . esc_html( sprintf( __( 'After pressing "%1$s", also tell %2$s to go on.', 'ai-translator-for-translatepress' ), $b['go'], $who ) ) . '</p>';
		}
	}

	/**
	 * Settings seldom needed: the limit, the connected tools.
	 *
	 * @param array   $s     State.
	 * @param array[] $keys  Connected tools.
	 * @param string  $stage Stage.
	 */
	private static function more( array $s, array $keys, $stage ) {
		echo '<details class="aitp-agent-more"><summary>' . esc_html__( 'Connection and limit', 'ai-translator-for-translatepress' ) . '</summary><ul>';
		foreach ( $keys as $k ) {
			echo '<li>' . esc_html( self::tool_name( $k ) ) . ' — ' . esc_html(
				$k['used']
					/* translators: %s: how long ago ("2 mins") */
					? sprintf( __( 'last seen %s ago', 'ai-translator-for-translatepress' ), human_time_diff( (int) $k['used'] ) )
					: __( 'not connected yet', 'ai-translator-for-translatepress' )
			) . ' ';
			AITP_Admin_Home::action_button( 'agent_off', __( 'Disconnect', 'ai-translator-for-translatepress' ), 'button-link', array( 'id' => $k['id'] ), __( 'Disconnect this tool? What it translated stays. It can be connected again at any time.', 'ai-translator-for-translatepress' ) );
			echo '</li>';
		}
		echo '</ul><p><button type="button" class="button aitp-agent-open" aria-expanded="false" aria-controls="aitp-agent-connect">' . esc_html__( 'Connect another AI, or connect again', 'ai-translator-for-translatepress' ) . '</button></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aitp-inline-form"><input type="hidden" name="action" value="' . esc_attr( AITP_Admin_Home::ACTION ) . '"><input type="hidden" name="do" value="agent_limit">';
		AITP_Admin_Home::nonce_field();
		echo '<p><label for="aitp-agent-limit">' . esc_html__( 'Stop after this many texts (empty: no limit)', 'ai-translator-for-translatepress' ) . '</label><br><input type="number" min="1" step="1" class="small-text" id="aitp-agent-limit" name="limit" value="' . esc_attr( $s['limit'] ? (string) $s['limit'] : '' ) . '"> <button type="submit" class="button" data-busy="' . esc_attr__( 'Working…', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Save', 'ai-translator-for-translatepress' ) . '</button></p></form></details>';
	}

	/** Who translates new pages: this card does not. */
	private static function who_translates_new_pages() {
		if ( AITP_Plugin::automatic_translation_on() ) {
			echo '<p class="aitp-muted">' . esc_html__( 'New pages that visitors open are still translated at once by the service your site uses now; that does not change.', 'ai-translator-for-translatepress' ) . '</p>';
		} else {
			echo '<p class="aitp-muted">' . esc_html__( 'Without an AI service set up above, new pages are not translated at once: they wait until your AI comes the next time.', 'ai-translator-for-translatepress' ) . '</p>';
		}
	}

	/* -------------------------------------------------------------------------------------
	 * Connecting.
	 * ----------------------------------------------------------------------------------- */

	/** The panel, step 1: which tool. */
	private static function panel() {
		echo '<h2 id="aitp-agent-connect-h">' . esc_html__( 'Connect my AI', 'ai-translator-for-translatepress' ) . '</h2>';
		echo '<form class="aitp-agent-form"><input type="hidden" name="tool" value="ai">';
		echo '<p>' . esc_html__( 'You get a text to copy. Send it to your AI, as it is: an AI helper that works on your computer, such as Codex (in the ChatGPT app) or Claude Code. It connects by itself and starts translating. There is nothing to set up.', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Good to know first', 'ai-translator-for-translatepress' ) . '</strong></p><ul class="ul-disc">';
		echo '<li>' . esc_html__( 'The texts of your pages are sent to the company of the AI you choose.', 'ai-translator-for-translatepress' ) . '</li>';
		echo '<li>' . esc_html__( 'If you bought extra credits there, they may be used once your plan\'s allowance is gone. You can switch that off in your account.', 'ai-translator-for-translatepress' ) . '</li>';
		echo '<li>' . esc_html__( 'The connection can only take texts and hand in translations. It cannot log in to your site or change anything else.', 'ai-translator-for-translatepress' ) . '</li>';
		if ( ! is_ssl() && ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
			echo '<li class="aitp-field-error">' . esc_html__( 'This site has no secure address (https). Set that up first: the key could be read on the way.', 'ai-translator-for-translatepress' ) . '</li>';
		}
		echo '</ul><p><button type="submit" class="button button-primary">' . esc_html__( 'Make my text', 'ai-translator-for-translatepress' ) . '</button> <button type="button" class="button-link aitp-agent-close">' . esc_html__( 'Not now', 'ai-translator-for-translatepress' ) . '</button></p><p class="aitp-agent-error aitp-field-error" role="alert"></p></form>';
		// For those who know their tool: the settings to enter by hand, as before 0.8.4.
		echo '<details class="aitp-agent-byhand"><summary>' . esc_html__( 'I would rather enter the settings myself', 'ai-translator-for-translatepress' ) . '</summary>';
		echo '<form class="aitp-agent-form"><fieldset><legend><strong>' . esc_html__( '1. Which tool do you use?', 'ai-translator-for-translatepress' ) . '</strong></legend>';
		foreach ( array(
			'codex'  => __( 'Codex (in the ChatGPT desktop app, or on its own)', 'ai-translator-for-translatepress' ),
			'claude' => __( 'Claude Code', 'ai-translator-for-translatepress' ),
			'other'  => __( 'Another AI tool that can connect to websites (MCP)', 'ai-translator-for-translatepress' ),
		) as $k => $l ) {
			echo '<p><label><input type="radio" name="tool" value="' . esc_attr( $k ) . '"' . checked( $k, 'codex', false ) . '> ' . esc_html( $l ) . '</label></p>';
		}
		echo '</fieldset><p><button type="submit" class="button">' . esc_html__( 'Show me the settings', 'ai-translator-for-translatepress' ) . '</button></p><p class="aitp-agent-error aitp-field-error" role="alert"></p></form></details>';
	}

	/**
	 * The panel, steps 2 and 3: what to paste, what to say.
	 *
	 * @param string $tool codex | claude | other.
	 * @param array  $c    AITP_Agent::connect().
	 */
	private static function steps( $tool, array $c ) {
		echo '<h2 id="aitp-agent-connect-h">' . esc_html__( 'Connect my AI', 'ai-translator-for-translatepress' ) . '</h2>';
		if ( $tool === 'ai' ) {
			echo '<p><strong>' . esc_html__( 'Copy this text and send it to your AI', 'ai-translator-for-translatepress' ) . '</strong></p>';
			self::copy_box( AITP_Agent::paste_text( $c ), __( 'The text for your AI', 'ai-translator-for-translatepress' ), __( 'Copy the text', 'ai-translator-for-translatepress' ), 9, true );
			echo '<ul class="ul-disc"><li>' . esc_html__( 'Start a new conversation with your AI, paste the text and send it. That is all.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'Best choose the model there before you send it: the newest GPT-Sol in ChatGPT or Codex, the newest Sonnet in Claude, and thinking depth "high" in both. That translates well and uses less of your allowance than the largest models.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'It may ask whether it may reach the internet or run a command: allow it.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'The text holds the key of this site and is shown only now. Do not pass it on to anybody else.', 'ai-translator-for-translatepress' ) . '</li></ul>';
			echo '<p class="aitp-agent-test" role="status"></p>';
			echo '<p class="aitp-agent-came aitp-agent-wait aitp-muted">' . esc_html__( 'Waiting for your AI… This line changes by itself once it is here.', 'ai-translator-for-translatepress' ) . '</p>';
			echo '<p class="aitp-agent-came aitp-agent-here aitp-ok">' . esc_html__( 'Your AI is connected and has started. You can close this now; the card above shows how it goes.', 'ai-translator-for-translatepress' ) . '</p>';
			echo '<p><button type="button" class="button aitp-agent-close">' . esc_html__( 'Done, close this', 'ai-translator-for-translatepress' ) . '</button></p>';
			return;
		}
		if ( $tool === 'codex' ) {
			echo '<p><strong>' . esc_html__( '2. Paste this at the end of the settings file of Codex, and save', 'ai-translator-for-translatepress' ) . '</strong></p>';
			self::copy_box( $c['configs']['codex'], __( 'Settings for Codex', 'ai-translator-for-translatepress' ), __( 'Copy', 'ai-translator-for-translatepress' ), 6 );
			echo '<ul class="ul-disc"><li>' . esc_html__( 'Mac: in the Finder choose Go → Go to Folder, enter ~/.codex and open the file config.toml with TextEdit.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'Windows: enter %USERPROFILE%\\.codex in the address bar of a folder window and open the file config.toml with Notepad.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'If you connected this site before, delete the old lines with the same name first.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'Cannot find the file? Send these lines to Codex in a conversation and ask it to add them to its settings file.', 'ai-translator-for-translatepress' ) . '</li></ul>';
			echo '<p><strong>' . esc_html__( '3. Quit Codex (ChatGPT), open it again, start a new conversation and say', 'ai-translator-for-translatepress' ) . '</strong></p>';
		} elseif ( $tool === 'claude' ) {
			echo '<p><strong>' . esc_html__( '2. Paste this line into the Terminal and press Enter', 'ai-translator-for-translatepress' ) . '</strong></p>';
			self::copy_box( $c['configs']['claude'], __( 'Settings for Claude Code', 'ai-translator-for-translatepress' ), __( 'Copy', 'ai-translator-for-translatepress' ), 3 );
			/* translators: %s: a command */
			echo '<ul class="ul-disc"><li>' . esc_html__( 'Mac: the Terminal is in the folder Applications → Utilities. Windows: open PowerShell from the Start menu.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html__( 'It does not know the command "claude"? Then only the desktop app is installed: send this line to Claude Code in a conversation and ask it to add the connection for you.', 'ai-translator-for-translatepress' ) . '</li><li>' . esc_html( sprintf( __( 'If you connected this site before, enter this first: %s', 'ai-translator-for-translatepress' ), 'claude mcp remove --scope user ' . $c['name'] ) ) . '</li><li>' . esc_html__( 'When Claude Code asks whether it may use the tool, choose "Yes, and don\'t ask again".', 'ai-translator-for-translatepress' ) . '</li></ul>';
			echo '<p><strong>' . esc_html__( '3. Start a new conversation in Claude Code and say', 'ai-translator-for-translatepress' ) . '</strong></p>';
		} else {
			echo '<p><strong>' . esc_html__( '2. Add this to the settings of your tool (as an MCP server over HTTP)', 'ai-translator-for-translatepress' ) . '</strong></p>';
			self::copy_box( $c['configs']['other'], __( 'Settings for your tool', 'ai-translator-for-translatepress' ), __( 'Copy', 'ai-translator-for-translatepress' ), 11 );
			echo '<p><strong>' . esc_html__( '3. Start a new conversation in your tool and say', 'ai-translator-for-translatepress' ) . '</strong></p>';
		}
		self::copy_box( self::sentence(), __( 'What to tell your AI', 'ai-translator-for-translatepress' ), __( 'Copy the sentence', 'ai-translator-for-translatepress' ) );
		echo '<p class="aitp-muted">' . esc_html__( 'It says that it cannot find the tool? Wait a few seconds and say it again: right after the start the connection needs a moment.', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<p class="aitp-muted">' . esc_html__( 'The key in these settings is shown only now. Do not pass it on.', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<p class="aitp-agent-test" role="status"></p><p><button type="button" class="button aitp-agent-close">' . esc_html__( 'Done, close this', 'ai-translator-for-translatepress' ) . '</button></p>';
	}

	/* -------------------------------------------------------------------------------------
	 * Actions.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * A form of the card (AITP_Admin_Home::handle() checked who sent it).
	 *
	 * @param string $do Action.
	 */
	public static function handle( $do ) {
		$ok = true;
		switch ( $do ) {
			case 'agent_go':
				$ok = AITP_Agent::go_on();
				if ( $ok ) {
					AITP_Admin_Home::set_flash( 'success', __( 'It may go on. Tell your AI to go on, too.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_pause':
				$ok = AITP_Agent::pause();
				if ( $ok ) {
					AITP_Admin_Home::set_flash( 'success', __( 'Paused: your AI gets no more texts. What it has in hand can still be handed in.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_limit':
				$n  = isset( $_POST['limit'] ) ? absint( wp_unslash( $_POST['limit'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in AITP_Admin_Home::handle().
				$ok = AITP_Agent::set_limit( $n );
				if ( $ok ) {
					/* translators: %s: number of texts */
					AITP_Admin_Home::set_flash( 'success', $n ? sprintf( __( 'Saved: it stops after %s texts each time.', 'ai-translator-for-translatepress' ), number_format_i18n( $n ) ) : __( 'Saved: no limit.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_review':
				$on = ! empty( $_POST['on'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in AITP_Admin_Home::handle().
				$ok = AITP_Agent::set_review( $on );
				if ( $ok ) {
					AITP_Admin_Home::set_flash( 'success', $on ? __( 'Saved. Now tell your AI to start (or to go on): it will look at these as well.', 'ai-translator-for-translatepress' ) : __( 'Saved: your AI only does what is wrong for sure, and what has no translation.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_short':
				$on = ! empty( $_POST['on'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in AITP_Admin_Home::handle().
				$ok = AITP_Agent::set_short( $on );
				if ( $ok ) {
					AITP_Admin_Home::set_flash( 'success', $on ? __( 'Saved. Now tell your AI to start (or to go on): it will go through the short texts as well.', 'ai-translator-for-translatepress' ) : __( 'Saved: your AI does not go through the short texts any more.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_retry':
				$ok = AITP_Agent::retry();
				if ( $ok ) {
					AITP_Admin_Home::set_flash( 'success', __( 'Saved. Now tell your AI to start (or to go on): it will try these again.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_off':
				$ok = AITP_Agent::disconnect( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in AITP_Admin_Home::handle().
				if ( $ok ) {
					AITP_Admin_Home::set_flash( 'success', __( 'Disconnected. What was translated stays. You can also delete the settings in the AI tool now.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'agent_undo':
				$ok = AITP_Agent::undo_start();
				break;
			case 'agent_csv':
				AITP_Agent::send_csv();
				break;
		}
		if ( ! $ok ) {
			AITP_Admin_Home::set_flash( 'error', __( 'Your AI was just handing something in. Try again in a moment.', 'ai-translator-for-translatepress' ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * AJAX of the card (AITP_Admin_Home::ajax() checked who asks).
	 *
	 * @param string $do agent_step | agent_connect.
	 */
	public static function ajax( $do ) {
		if ( $do === 'agent_connect' ) {
			$tool = isset( $_POST['tool'] ) ? sanitize_key( wp_unslash( $_POST['tool'] ) ) : 'ai'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in AITP_Admin_Home::ajax().
			$tool = in_array( $tool, array( 'codex', 'claude', 'other' ), true ) ? $tool : 'ai'; // ai: the text to paste; the key is kept as "other".
			$c    = AITP_Agent::connect( $tool, get_current_user_id() );
			if ( isset( $c['error'] ) ) {
				wp_send_json_error( array( 'message' => $c['error'] === 'too_many' ? __( 'Too many tools are connected. Disconnect one first.', 'ai-translator-for-translatepress' ) : __( 'That did not work. Load the page again and try once more.', 'ai-translator-for-translatepress' ) ) );
			}
			nocache_headers(); // The answer holds the key.
			ob_start();
			self::steps( $tool, $c );
			wp_send_json_success( array( 'html' => (string) ob_get_clean(), 'url' => $c['url'], 'key' => $c['key'] ) );
		}
		if ( ! AITP_Agent::readable() ) {
			wp_send_json_error(); // The card stays as it is; the page asks again in a moment.
		}
		// Move on what waits for this page, then draw the card again.
		if ( AITP_Audit::state()['status'] === 'running' ) {
			AITP_Audit::step( 10 );
		} elseif ( AITP_Agent::state()['phase'] === 'undoing' ) {
			AITP_Agent::undo_step( 8 );
		} else {
			AITP_Agent::count_step();
		}
		ob_start();
		self::card();
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}
}

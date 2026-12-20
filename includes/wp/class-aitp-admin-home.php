<?php
/**
 * The plain home page (0.7.0): Settings → AI Translator opens here. Three steps on a new site,
 * a short overview once it translates, one banner when something needs the owner. Everything
 * technical stays in "Pro tools" (the seven tabs of 0.6), one link away.
 *
 * Wording rule: no technical terms on this page (see AITP_Home_Logic::jargon(), tested).
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

final class AITP_Admin_Home {

	const ACTION = 'aitp_home';

	/** Hooks. */
	public static function boot() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => AITP_Admin::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	/** @return string TranslatePress' automatic translation screen. */
	public static function tp_mt_url() {
		return admin_url( 'admin.php?page=trp_machine_translation' );
	}

	/** @return string TranslatePress' general settings (languages). */
	public static function tp_url() {
		return admin_url( 'options-general.php?page=translate-press' );
	}

	/* -------------------------------------------------------------------------------------
	 * Facts.
	 * ----------------------------------------------------------------------------------- */

	/** @return array Facts for AITP_Home_Logic. */
	public static function facts() {
		$f                    = AITP_Home_Logic::blank_facts();
		$f['tp_active']       = class_exists( 'TRP_Translate_Press' );
		$f['tp_supported']    = AITP_Plugin::tp_supported();
		$f['languages']       = count( AITP_Queue::tp_languages() );
		$f['configured']      = AITP_Settings::is_configured();
		$f['key_unreadable']  = AITP_Settings::key_unreadable();
		$f['engine_selected'] = AITP_Plugin::engine_selected();
		$f['mt_on']           = AITP_Plugin::automatic_translation_on();
		$b                    = AITP_Plugin::breaker()->state();
		$f['breaker']         = (string) $b['status'];
		$f['breaker_reason']  = (string) $b['reason'];
		$lb                   = get_transient( 'aitp_loopback' );
		$f['loopback_ok']     = is_array( $lb ) ? ! empty( $lb['ok'] ) : null;
		$limit                = AITP_TP_Quota::limit();
		$f['quota_full']      = $limit > 0 && (int) get_option( 'trp_machine_translation_counter', 0 ) >= $limit;
		$f['onboarding']      = (string) get_option( 'aitp_onboarding', '' );
		return $f;
	}

	/* -------------------------------------------------------------------------------------
	 * Page.
	 * ----------------------------------------------------------------------------------- */

	/** Render the home page. */
	public static function render() {
		$f    = self::facts();
		$view = AITP_Home_Logic::view( $f );
		echo '<div class="wrap aitp-wrap aitp-home"><h1>' . esc_html__( 'AI Translator', 'ai-translator-for-translatepress' ) . '</h1>';
		self::flash();
		if ( $view === 'no_tp' || $view === 'old_tp' ) {
			self::render_tp_missing( $view );
			echo '</div>';
			return;
		}
		self::render_banners( AITP_Home_Logic::banners( $f ) );
		if ( $view === 'setup' ) {
			self::render_steps( $f );
		} else {
			self::render_overview( $f );
		}
		self::render_footer( $f );
		echo '</div>';
	}

	/** One-time message after a form on this page. */
	private static function flash() {
		$key   = 'aitp_home_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-' . esc_attr( $flash['type'] ) . ' inline aitp-home-flash" role="status"><p>' . esc_html( $flash['message'] ) . '</p></div>';
	}

	/**
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message.
	 */
	private static function set_flash( $type, $message ) {
		set_transient( 'aitp_home_flash_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 120 );
	}

	/** @param string $view no_tp | old_tp. */
	private static function render_tp_missing( $view ) {
		echo '<div class="aitp-card aitp-card-alone">';
		if ( $view === 'no_tp' ) {
			echo '<p class="aitp-big">' . esc_html__( 'Install TranslatePress first.', 'ai-translator-for-translatepress' ) . '</p>';
			echo '<p>' . esc_html__( 'AI Translator does the translating for the free TranslatePress plugin, which shows your site in other languages.', 'ai-translator-for-translatepress' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'plugin-install.php?s=translatepress&tab=search&type=term' ) ) . '">' . esc_html__( 'Install TranslatePress', 'ai-translator-for-translatepress' ) . '</a></p>';
		} else {
			/* translators: 1: required version, 2: installed version */
			echo '<p class="aitp-big">' . esc_html( sprintf( __( 'Update TranslatePress to version %1$s or newer first (this site has %2$s).', 'ai-translator-for-translatepress' ), AITP_Plugin::MIN_TP, defined( 'TRP_PLUGIN_VERSION' ) ? (string) TRP_PLUGIN_VERSION : '?' ) ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Update TranslatePress', 'ai-translator-for-translatepress' ) . '</a></p>';
		}
		echo '</div>';
	}

	/* -------------------------------------------------------------------------------------
	 * Banners.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param string $code Banner code.
	 * @return array{level:string,text:string,button:string,href:string,do:string}
	 */
	private static function banner( $code ) {
		$edit = self::url( array( 'edit' => 'service' ) ) . '#aitp-service';
		switch ( $code ) {
			case 'no_lang':
				return array( 'level' => 'red', 'text' => __( 'No language to translate into has been added yet.', 'ai-translator-for-translatepress' ), 'button' => __( 'Add languages', 'ai-translator-for-translatepress' ), 'href' => self::tp_url(), 'do' => '' );
			case 'key_unreadable':
				return array( 'level' => 'red', 'text' => __( 'The saved key can no longer be read (the site\'s security keys were changed). New content is not translated until the key is entered again.', 'ai-translator-for-translatepress' ), 'button' => __( 'Enter the key again', 'ai-translator-for-translatepress' ), 'href' => $edit, 'do' => '' );
			case 'key_rejected':
				return array( 'level' => 'red', 'text' => __( 'The AI service refused the requests: the key may have expired, or the account has no balance left. New content is not translated for now; translations already made are still shown.', 'ai-translator-for-translatepress' ), 'button' => __( 'Change the key', 'ai-translator-for-translatepress' ), 'href' => $edit, 'do' => '' );
			case 'service_refused':
				return array( 'level' => 'red', 'text' => __( 'The AI service refused the requests (it may not offer the chosen model). New content is not translated for now; translations already made are still shown.', 'ai-translator-for-translatepress' ), 'button' => __( 'Change the settings', 'ai-translator-for-translatepress' ), 'href' => $edit, 'do' => '' );
			case 'quota_full':
				return array( 'level' => 'yellow', 'text' => __( 'Today\'s translation allowance is used up (TranslatePress\' daily limit). Translation continues by itself tomorrow.', 'ai-translator-for-translatepress' ), 'button' => __( 'Raise the limit', 'ai-translator-for-translatepress' ), 'href' => self::tp_mt_url(), 'do' => '' );
			case 'not_used':
				return array( 'level' => 'red', 'text' => __( 'The site is not translating with AI Translator now: the translation service was changed in TranslatePress.', 'ai-translator-for-translatepress' ), 'button' => __( 'Start using it again', 'ai-translator-for-translatepress' ), 'href' => self::url() . '#aitp-step-2', 'do' => '' );
			case 'mt_off':
				return array( 'level' => 'red', 'text' => __( 'The site\'s automatic translation is switched off, so new content is not translated.', 'ai-translator-for-translatepress' ), 'button' => __( 'Switch on automatic translation', 'ai-translator-for-translatepress' ), 'href' => '', 'do' => 'mt_on' );
			case 'unstable':
				return array( 'level' => 'yellow', 'text' => __( 'The AI service is unstable at the moment, so translating is paused. It tries again by itself in a few minutes.', 'ai-translator-for-translatepress' ), 'button' => __( 'Try now', 'ai-translator-for-translatepress' ), 'href' => '', 'do' => 'resume' );
			case 'no_check':
				return array( 'level' => 'yellow', 'text' => __( 'The pre-launch check has not been run on this site yet.', 'ai-translator-for-translatepress' ), 'button' => __( 'Check now', 'ai-translator-for-translatepress' ), 'href' => self::url( array( 'check' => 1 ) ), 'do' => '' );
			case 'loopback':
				return array( 'level' => 'yellow', 'text' => __( '"Translate the whole site now" cannot be used: the site cannot open its own pages. Pages are still translated when visitors open them.', 'ai-translator-for-translatepress' ), 'button' => __( 'See how to fix it', 'ai-translator-for-translatepress' ), 'href' => AITP_Admin::url( 'queue' ), 'do' => '' );
		}
		return array( 'level' => 'yellow', 'text' => '', 'button' => '', 'href' => '', 'do' => '' );
	}

	/** @param string[] $codes Banner codes, most important first. */
	private static function render_banners( array $codes ) {
		if ( ! $codes ) {
			return;
		}
		$first = array_shift( $codes );
		self::render_banner( $first );
		if ( $codes ) {
			/* translators: %s: number of further problems */
			echo '<details class="aitp-more-banners"><summary>' . esc_html( sprintf( __( 'More to look at: %s', 'ai-translator-for-translatepress' ), number_format_i18n( count( $codes ) ) ) ) . '</summary>';
			foreach ( $codes as $c ) {
				self::render_banner( $c );
			}
			echo '</details>';
		}
	}

	/** @param string $code Banner code. */
	private static function render_banner( $code ) {
		$b = self::banner( $code );
		if ( $b['text'] === '' ) {
			return;
		}
		$label = $b['level'] === 'red' ? __( 'Needs you:', 'ai-translator-for-translatepress' ) : __( 'Note:', 'ai-translator-for-translatepress' );
		echo '<div class="aitp-banner aitp-banner-' . esc_attr( $b['level'] ) . '" data-banner="' . esc_attr( $code ) . '"><p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( $b['text'] ) . '</p>';
		if ( $b['do'] !== '' ) {
			self::action_button( $b['do'], $b['button'], 'button' );
		} elseif ( $b['href'] !== '' ) {
			echo '<p><a class="button" href="' . esc_url( $b['href'] ) . '">' . esc_html( $b['button'] ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * A one-button form that posts an action of this page.
	 *
	 * @param string $do      Action.
	 * @param string $label   Button text.
	 * @param string $class   Button class.
	 * @param array  $fields  Extra hidden fields.
	 * @param string $confirm Confirmation text ('' = none).
	 */
	public static function action_button( $do, $label, $class = 'button', array $fields = array(), $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aitp-inline-form"' . ( $confirm !== '' ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		foreach ( $fields as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		wp_nonce_field( self::ACTION );
		echo '<button type="submit" class="' . esc_attr( $class ) . '" data-busy="' . esc_attr__( 'Working…', 'ai-translator-for-translatepress' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/* -------------------------------------------------------------------------------------
	 * Setup: three steps.
	 * ----------------------------------------------------------------------------------- */

	/** @param array $f Facts. */
	private static function render_steps( array $f ) {
		$steps  = AITP_Home_Logic::steps( $f );
		$titles = array(
			1 => __( 'Connect an AI service', 'ai-translator-for-translatepress' ),
			2 => __( 'Start using it', 'ai-translator-for-translatepress' ),
			3 => __( 'Done', 'ai-translator-for-translatepress' ),
		);
		echo '<ol class="aitp-steps">';
		foreach ( $steps as $n => $state ) {
			echo '<li class="aitp-step is-' . esc_attr( $state ) . '" id="aitp-step-' . (int) $n . '">';
			/* translators: 1: step number, 2: step title */
			echo '<h2><span class="aitp-step-no">' . esc_html( sprintf( __( 'Step %d', 'ai-translator-for-translatepress' ), $n ) ) . '</span> ' . esc_html( $titles[ $n ] ) . ' <span class="aitp-step-state">' . esc_html( self::step_state_text( $state ) ) . '</span></h2>';
			if ( $state === 'locked' ) {
				/* translators: %d: step number */
				echo '<p class="aitp-muted">' . esc_html( sprintf( __( 'Finish step %d first.', 'ai-translator-for-translatepress' ), $n - 1 ) ) . '</p>';
			} elseif ( $n === 1 ) {
				self::render_step_service( $f, $state );
			} elseif ( $n === 2 ) {
				self::render_step_start( $f, $state );
			} else {
				self::render_step_done( $f );
			}
			echo '</li>';
		}
		echo '</ol>';
	}

	/**
	 * @param string $state done | current | locked.
	 * @return string
	 */
	private static function step_state_text( $state ) {
		if ( $state === 'done' ) {
			return __( '(done)', 'ai-translator-for-translatepress' );
		}
		if ( $state === 'current' ) {
			return __( '(do this now)', 'ai-translator-for-translatepress' );
		}
		return __( '(not yet)', 'ai-translator-for-translatepress' );
	}

	/**
	 * Step 1. Filled in by the next commit: for now the full settings.
	 *
	 * @param array  $f     Facts.
	 * @param string $state Step state.
	 */
	private static function render_step_service( array $f, $state ) {
		if ( $state === 'done' ) {
			/* translators: %s: service name */
			echo '<p class="aitp-ok">' . esc_html( sprintf( __( 'Connected to %s.', 'ai-translator-for-translatepress' ), self::service_label() ) ) . '</p>';
			return;
		}
		echo '<p><a class="button button-primary" href="' . esc_url( AITP_Admin::url( 'settings' ) ) . '">' . esc_html__( 'Open all settings', 'ai-translator-for-translatepress' ) . '</a></p>';
	}

	/**
	 * Step 2. Filled in by a later commit.
	 *
	 * @param array  $f     Facts.
	 * @param string $state Step state.
	 */
	private static function render_step_start( array $f, $state ) {
		if ( $state === 'done' ) {
			echo '<p class="aitp-ok">' . esc_html__( 'The site translates with AI Translator.', 'ai-translator-for-translatepress' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'In TranslatePress → Automatic Translation, switch automatic translation on and choose "AI Translator".', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::tp_mt_url() ) . '">' . esc_html__( 'Open TranslatePress', 'ai-translator-for-translatepress' ) . '</a></p>';
	}

	/** @param array $f Facts. */
	private static function render_step_done( array $f ) {
		echo '<p class="aitp-big">' . esc_html__( 'All set. When visitors open a page in another language, it is translated automatically.', 'ai-translator-for-translatepress' ) . '</p>';
		self::action_button( 'onboarding_done', __( 'Go to the home page', 'ai-translator-for-translatepress' ), 'button button-primary' );
	}

	/* -------------------------------------------------------------------------------------
	 * Normal view.
	 * ----------------------------------------------------------------------------------- */

	/** @param array $f Facts. */
	private static function render_overview( array $f ) {
		$ok = $f['mt_on'] && $f['breaker'] === 'closed';
		echo '<div class="aitp-card aitp-status ' . ( $ok ? 'is-ok' : 'is-warn' ) . '"><p class="aitp-big">' . esc_html( $ok ? __( 'Translation is working.', 'ai-translator-for-translatepress' ) : __( 'Translation needs a look (see above).', 'ai-translator-for-translatepress' ) ) . '</p></div>';
	}

	/* -------------------------------------------------------------------------------------
	 * Footer.
	 * ----------------------------------------------------------------------------------- */

	/** @return string Name of the AI service in use. */
	public static function service_label() {
		$s = AITP_Settings::get();
		if ( $s['provider'] !== 'openai' ) {
			return 'Google Gemini';
		}
		$p = AITP_Provider_OpenAI::presets();
		if ( $s['preset'] === 'custom' || ! isset( $p[ $s['preset'] ] ) ) {
			$host = (string) wp_parse_url( AITP_Settings::effective_base_url(), PHP_URL_HOST );
			return $host !== '' ? $host : __( 'another service', 'ai-translator-for-translatepress' );
		}
		return (string) $p[ $s['preset'] ]['label'];
	}

	/** @param array $f Facts. */
	private static function render_footer( array $f ) {
		$parts = array();
		if ( $f['configured'] ) {
			/* translators: %s: service name */
			$parts[] = esc_html( sprintf( __( 'AI service: %s', 'ai-translator-for-translatepress' ), self::service_label() ) ) . ' <a href="' . esc_url( self::url( array( 'edit' => 'service' ) ) . '#aitp-service' ) . '">' . esc_html__( 'Change', 'ai-translator-for-translatepress' ) . '</a>';
		}
		$parts[] = '<a href="' . esc_url( AITP_Admin::url( 'settings' ) ) . '">' . esc_html__( 'Pro tools', 'ai-translator-for-translatepress' ) . '</a>';
		echo '<p class="aitp-home-footer">' . implode( ' <span aria-hidden="true">·</span> ', $parts ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}

	/* -------------------------------------------------------------------------------------
	 * Actions.
	 * ----------------------------------------------------------------------------------- */

	/** Form actions of the home page. */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		switch ( $do ) {
			case 'resume':
				AITP_Plugin::breaker()->reset();
				self::set_flash( 'success', __( 'Translating again.', 'ai-translator-for-translatepress' ) );
				break;
			case 'mt_on':
				if ( AITP_Plugin::engine_selected() ) {
					self::set_tp_setting( 'machine-translation', 'yes' );
					self::set_flash( 'success', __( 'Automatic translation is on.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'onboarding_done':
				delete_option( 'aitp_onboarding' );
				break;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Change one key of TranslatePress' automatic-translation option, as TranslatePress stored it.
	 * Its own form sanitizer reads the request of its settings page; it is not run here.
	 *
	 * @param string $key   Key.
	 * @param string $value Value.
	 */
	public static function set_tp_setting( $key, $value ) {
		$mt = get_option( 'trp_machine_translation_settings', array() );
		$mt = is_array( $mt ) ? $mt : array();
		$mt[ $key ] = $value;
		self::write_tp_settings( $mt );
	}

	/**
	 * Write TranslatePress' automatic-translation option without its settings-page sanitizer.
	 *
	 * @param array $mt Whole option value.
	 * @return bool
	 */
	public static function write_tp_settings( array $mt ) {
		global $wp_filter;
		$hook  = 'sanitize_option_trp_machine_translation_settings';
		$saved = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ] : null;
		unset( $wp_filter[ $hook ] );
		$ok = update_option( 'trp_machine_translation_settings', $mt );
		if ( $saved !== null ) {
			$wp_filter[ $hook ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		return $ok;
	}
}

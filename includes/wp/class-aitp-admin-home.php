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
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax' ) );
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
		$t                    = AITP_Connection_Test::state();
		$f['tested']          = $t['tested'];
		$f['tested_ok']       = $t['ok'];
		$f['key_unreadable']  = AITP_Settings::key_unreadable();
		$f['engine_selected'] = AITP_Plugin::engine_selected();
		$f['mt_on']           = AITP_Plugin::automatic_translation_on();
		$b                    = AITP_Plugin::breaker()->state();
		$f['breaker']         = (string) $b['status'];
		$f['breaker_reason']  = (string) $b['reason'];
		$lb                   = get_transient( 'aitp_loopback' );
		$f['loopback_ok']     = is_array( $lb ) ? ! empty( $lb['ok'] ) : null;
		$limit                = AITP_TP_Quota::limit();
		$f['quota_full']      = $limit > 0 && AITP_TP_Quota::used_today() >= $limit;
		$f['month_cap']       = AITP_Spend::reached();
		$f['cap_unpriced']    = AITP_Spend::cap() > 0 && ! AITP_Spend::price();
		$f['onboarding']      = (string) get_option( 'aitp_onboarding', '' );
		$f['checked_at']      = (int) AITP_Selfcheck::result()['at'];
		$f['switched']        = (bool) get_option( AITP_Switch::SWITCHED );
		return $f;
	}

	/* -------------------------------------------------------------------------------------
	 * Page.
	 * ----------------------------------------------------------------------------------- */

	/** Render the home page. */
	public static function render() {
		AITP_Audit::recheck_due();
		$f    = self::facts();
		$view = AITP_Home_Logic::view( $f );
		// Where the monthly limit form is on this page: the tile of the normal view, or the step in progress.
		self::$cap_here = self::cap_on_home( $f );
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
			AITP_Admin_Agent::render(); // Also for a site that uses another service, or none.
		} else {
			self::render_overview( $f );
		}
		self::render_footer( $f );
		echo '</div>';
	}

	/** @var string A message about the monthly limit, shown next to its field: on a phone the top of the page is out of sight. */
	private static $cap_error = '';

	/** @var string What was typed there, so that the message is about what the field shows. */
	private static $cap_typed = '';

	/** @var bool Whether this page shows the monthly limit form (else it is in Pro tools → All settings). */
	private static $cap_here = false;

	/**
	 * @param array $f Facts.
	 * @return bool Whether the home page shows the monthly limit form: the tile of the normal view, or the step in progress.
	 */
	private static function cap_on_home( array $f ) {
		$view = AITP_Home_Logic::view( $f );
		if ( $view !== 'setup' ) {
			return $view === 'normal';
		}
		$steps = AITP_Home_Logic::steps( $f );
		return $steps[2] === 'current' || $steps[3] === 'current';
	}

	/** @return string Where the monthly limit can be changed now (for notices on other pages). */
	public static function cap_url() {
		return self::cap_on_home( self::facts() ) ? self::url( array( 'edit' => 'cap' ) ) . '#aitp-cap' : AITP_Admin::url( 'settings' ) . '#aitp_month_cap';
	}

	/** One-time message after a form on this page. */
	private static function flash() {
		$key   = 'aitp_home_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		if ( ! empty( $flash['at'] ) && $flash['at'] === 'cap' && self::$cap_here ) {
			self::$cap_error = (string) $flash['message'];
			self::$cap_typed = isset( $flash['typed'] ) ? (string) $flash['typed'] : '';
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $flash['type'] ) . ' inline aitp-home-flash" role="status"><p>' . esc_html( $flash['message'] ) . '</p></div>';
	}

	/**
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message.
	 * @param string $at      '' = top of the page, 'cap' = in the monthly limit form.
	 * @param string $typed   With 'cap': what was typed into the field.
	 */
	public static function set_flash( $type, $message, $at = '', $typed = '' ) {
		set_transient( 'aitp_home_flash_' . get_current_user_id(), array( 'type' => $type, 'message' => $message, 'at' => $at, 'typed' => $typed ), 120 );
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
			case 'month_cap':
				/* translators: %s: amount in US dollars */
				return array( 'level' => 'yellow', 'text' => sprintf( __( 'This month\'s spending limit (US$ %s) is reached. New content is not translated until next month; translations already made are still shown.', 'ai-translator-for-translatepress' ), AITP_Settings::get()['month_cap'] ), 'button' => __( 'Raise the monthly limit', 'ai-translator-for-translatepress' ), 'href' => self::$cap_here ? self::url( array( 'edit' => 'cap' ) ) . '#aitp-cap' : AITP_Admin::url( 'settings' ) . '#aitp_month_cap', 'do' => '' );
			case 'cap_unpriced':
				return array( 'level' => 'yellow', 'text' => __( 'The price of the model in use is not known. For the monthly limit it is counted at the highest price in the list, so the limit may be reached early.', 'ai-translator-for-translatepress' ), 'button' => __( 'Enter the price', 'ai-translator-for-translatepress' ), 'href' => AITP_Admin::url( 'settings' ) . '#aitp-prices-heading', 'do' => '' );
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
		self::nonce_field();
		echo '<button type="submit" class="' . esc_attr( $class ) . '" data-busy="' . esc_attr__( 'Working…', 'ai-translator-for-translatepress' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** Nonce and referer fields without an id: a page has several of these small forms. */
	public static function nonce_field() {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '">';
		wp_referer_field();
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
			3 => __( 'Finish', 'ai-translator-for-translatepress' ),
		);
		echo '<ol class="aitp-steps">';
		foreach ( $steps as $n => $state ) {
			echo '<li class="aitp-step is-' . esc_attr( $state ) . '" id="aitp-step-' . (int) $n . '">';
			/* translators: 1: step number, 2: step title */
			echo '<h2><span class="aitp-step-no">' . esc_html( sprintf( __( 'Step %d', 'ai-translator-for-translatepress' ), $n ) ) . '</span> ' . esc_html( $titles[ $n ] ) . ( $n === 3 && $state === 'current' ? '' : ' <span class="aitp-step-state">' . esc_html( self::step_state_text( $state ) ) . '</span>' ) . '</h2>'; // Step 3 "Done" needs no "(do this now)".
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
	 * Step 1: connect an AI service.
	 *
	 * @param array  $f     Facts.
	 * @param string $state Step state.
	 */
	private static function render_step_service( array $f, $state ) {
		if ( $state === 'done' && ! self::editing() ) {
			self::render_connected();
			return;
		}
		self::render_service_form();
	}

	/** @return bool Whether the page was opened to change the AI service. */
	private static function editing() {
		return isset( $_GET['edit'] ) && $_GET['edit'] === 'service'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** One line: connected, and which languages were tried. */
	private static function render_connected() {
		$st    = AITP_Connection_Test::state();
		$names = self::language_names( $st['passed'] );
		/* translators: 1: service name, 2: list of languages */
		/* translators: 1: AI service, 2: model, 3: languages */
		echo '<p class="aitp-ok">' . esc_html( sprintf( __( 'Connected to %1$s, model %2$s. Tried in: %3$s.', 'ai-translator-for-translatepress' ), self::service_label(), (string) AITP_Settings::get()['model'], implode( __( ', ', 'ai-translator-for-translatepress' ), $names ) ) ) . ' <a href="' . esc_url( self::url( array( 'edit' => 'service' ) ) . '#aitp-service' ) . '">' . esc_html__( 'Change', 'ai-translator-for-translatepress' ) . '</a></p>';
	}

	/**
	 * Services offered in the drop-down: key => [label, note, site name, key page].
	 *
	 * @return array<string,array{label:string,site:string,url:string,note:string}>
	 */
	public static function services() {
		$out = array(
			'gemini'     => array( 'label' => __( 'Google Gemini (recommended: low cost, fast)', 'ai-translator-for-translatepress' ), 'site' => 'Google AI Studio', 'url' => 'https://aistudio.google.com/apikey', 'note' => __( 'There is a free allowance; to translate a whole site, switch on paid use there.', 'ai-translator-for-translatepress' ) ),
			'openai'     => array( 'label' => 'ChatGPT (OpenAI)', 'site' => 'OpenAI Platform', 'url' => 'https://platform.openai.com/api-keys', 'note' => __( 'Add credit under Billing first, or the key does not work.', 'ai-translator-for-translatepress' ) ),
			'deepseek'   => array( 'label' => 'DeepSeek', 'site' => 'DeepSeek Platform', 'url' => 'https://platform.deepseek.com/api_keys', 'note' => __( 'Top up first; the key works once there is a balance.', 'ai-translator-for-translatepress' ) ),
			'zhipu'      => array( 'label' => __( 'Zhipu GLM', 'ai-translator-for-translatepress' ), 'site' => 'bigmodel.cn', 'url' => 'https://bigmodel.cn/usercenter/proj-mgmt/apikeys', 'note' => __( 'You may be asked to verify your identity first.', 'ai-translator-for-translatepress' ) ),
			'openrouter' => array( 'label' => 'OpenRouter', 'site' => 'OpenRouter', 'url' => 'https://openrouter.ai/settings/keys', 'note' => __( 'Add credit first.', 'ai-translator-for-translatepress' ) ),
			'hunyuan'    => array( 'label' => __( 'Tencent Hunyuan (not tested by us yet)', 'ai-translator-for-translatepress' ), 'site' => __( 'Tencent Cloud console', 'ai-translator-for-translatepress' ), 'url' => 'https://console.cloud.tencent.com/hunyuan/api-key', 'note' => __( 'Not tested by us yet. New accounts may be sent to Tencent\'s TokenHub instead.', 'ai-translator-for-translatepress' ) ),
			'custom'     => array( 'label' => __( 'Other service (enter its address)', 'ai-translator-for-translatepress' ), 'site' => '', 'url' => '', 'note' => __( 'Enter the address and model name your provider gives you; the address usually ends in /v1.', 'ai-translator-for-translatepress' ) ),
		);
		$cur = AITP_Home_Logic::service_of( AITP_Settings::get() );
		$p   = AITP_Provider_OpenAI::presets();
		if ( ! isset( $out[ $cur ] ) && isset( $p[ $cur ] ) ) {
			// A service chosen in all settings that the drop-down does not list (Groq): keep it selectable.
			$out[ $cur ] = array( 'label' => (string) $p[ $cur ]['label'], 'site' => '', 'url' => '', 'note' => '' );
		}
		return $out;
	}

	/** The form of step 1 (also "Change" on the normal home page). */
	private static function render_service_form() {
		$s        = AITP_Settings::get();
		$cur      = AITP_Home_Logic::service_of( $s );
		$services = self::services();
		$hint     = AITP_Settings::key_hint();
		echo '<form id="aitp-service" class="aitp-service-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="save">';
		self::nonce_field();
		echo '<div class="aitp-field"><label for="aitp-h-service">' . esc_html__( 'AI service', 'ai-translator-for-translatepress' ) . '</label><select id="aitp-h-service" name="service">';
		foreach ( $services as $k => $sv ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $cur, $k, false ) . '>' . esc_html( $sv['label'] ) . '</option>';
		}
		echo '</select></div>';
		self::render_model_fields( $services, $cur, $s );
		$custom = $cur === 'custom';
		echo '<div class="aitp-field aitp-custom-only"' . ( $custom ? '' : ' hidden' ) . '><label for="aitp-h-base">' . esc_html__( 'Service address', 'ai-translator-for-translatepress' ) . '</label><input type="url" id="aitp-h-base" name="base_url" value="' . esc_attr( $custom ? (string) $s['base_url'] : '' ) . '" placeholder="https://…/v1">';
		if ( $custom && AITP_Settings::is_private_host( (string) wp_parse_url( (string) $s['base_url'], PHP_URL_HOST ) ) ) {
			echo '<p class="aitp-muted">' . esc_html__( 'This address is inside your own network. That is right for a model on your own server; if a stranger told you to enter it, remove it.', 'ai-translator-for-translatepress' ) . '</p>';
		}
		echo '</div>';
		echo '<div class="aitp-field aitp-custom-only"' . ( $custom ? '' : ' hidden' ) . '><label for="aitp-h-model">' . esc_html__( 'Model name', 'ai-translator-for-translatepress' ) . '</label><input type="text" id="aitp-h-model" name="model" value="' . esc_attr( $custom ? (string) $s['model'] : '' ) . '"></div>';
		echo '<div class="aitp-field"><label for="aitp-h-key">' . esc_html__( 'Key', 'ai-translator-for-translatepress' ) . '</label>';
		if ( AITP_Settings::key_from_constant() ) {
			echo '<p class="aitp-muted">' . esc_html__( 'The key is set in the site\'s configuration file (wp-config.php).', 'ai-translator-for-translatepress' ) . '</p>';
		} else {
			/* translators: %s: last 4 characters of the saved key */
			$ph = $hint !== '' ? sprintf( __( 'Saved (ends in %s). Paste a new one to replace it.', 'ai-translator-for-translatepress' ), $hint ) : __( 'Paste the key here', 'ai-translator-for-translatepress' );
			echo '<input type="password" id="aitp-h-key" name="key" value="" autocomplete="new-password" spellcheck="false" placeholder="' . esc_attr( $ph ) . '">';
			echo '<p class="description">' . esc_html( AITP_Settings::can_encrypt() ? __( 'Kept encrypted on your site and only sent to the AI service.', 'ai-translator-for-translatepress' ) : AITP_Admin::plain_key_text() ) . '</p>';
		}
		echo '</div>';
		echo '<details class="aitp-help"><summary>' . esc_html__( 'Where do I get a key?', 'ai-translator-for-translatepress' ) . '</summary>';
		foreach ( $services as $k => $sv ) {
			echo '<div class="aitp-help-one" data-service="' . esc_attr( $k ) . '"' . ( $k === $cur ? '' : ' hidden' ) . '><ol>';
			if ( $sv['url'] !== '' ) {
				/* translators: %s: website name */
				echo '<li>' . sprintf( esc_html__( 'Sign in at %s.', 'ai-translator-for-translatepress' ), '<a href="' . esc_url( $sv['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $sv['site'] ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new window)', 'ai-translator-for-translatepress' ) . '</span></a>' ) . '</li>';
				echo '<li>' . esc_html__( 'Create a key there.', 'ai-translator-for-translatepress' ) . '</li>';
				echo '<li>' . esc_html__( 'Copy it, paste it into the Key box above, then press "Save and test".', 'ai-translator-for-translatepress' ) . '</li>';
			}
			echo '</ol>' . ( $sv['note'] !== '' ? '<p>' . esc_html( $sv['note'] ) . '</p>' : '' ) . '</div>';
		}
		echo '</details>';
		echo '<p><button type="submit" class="button button-primary aitp-save-test">' . esc_html__( 'Save and test', 'ai-translator-for-translatepress' ) . '</button>';
		if ( self::editing() ) {
			echo ' <a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'ai-translator-for-translatepress' ) . '</a>';
		}
		echo '</p><p class="aitp-muted">' . esc_html__( 'It translates one sentence into each language as a test; that costs less than US$ 0.01.', 'ai-translator-for-translatepress' ) . '</p><div class="aitp-test-out" aria-live="polite">';
		self::render_test_rows();
		echo '</div></form>';
	}

	/**
	 * One "Model" drop-down per service, only the chosen service's shown and sent: the
	 * recommended model first, then cheaper or more accurate ones, last "Another model" with a
	 * box to type its name. The prices are compared in a line below: a closed drop-down cuts
	 * long options off on a phone.
	 *
	 * @param array  $services services().
	 * @param string $cur      Service in use.
	 * @param array  $s        Settings.
	 */
	private static function render_model_fields( array $services, $cur, array $s ) {
		$choices = AITP_Home_Logic::model_choices();
		$presets = AITP_Provider_OpenAI::presets();
		$prices  = AITP_Home_Logic::parse_prices( (string) $s['prices'] )['prices'];
		foreach ( $services as $k => $sv ) {
			if ( $k === 'custom' ) {
				continue;
			}
			$list = isset( $choices[ $k ] ) ? $choices[ $k ] : array();
			if ( ! $list && isset( $presets[ $k ] ) && $presets[ $k ]['model'] !== '' ) {
				$list = array( (string) $presets[ $k ]['model'] => 'recommended' );
			}
			$on    = $k === $cur;
			$model = $on ? trim( (string) $s['model'] ) : '';
			$own   = $model !== '' && ! isset( $list[ $model ] );
			$rec   = AITP_Home_Logic::price_for( (string) key( $list ), $prices );
			$id    = 'aitp-h-pick-' . $k;
			echo '<div class="aitp-field aitp-model-one" data-service="' . esc_attr( $k ) . '"' . ( $on ? '' : ' hidden' ) . '><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Model', 'ai-translator-for-translatepress' ) . '</label>';
			$hint = array();
			echo '<select id="' . esc_attr( $id ) . '" name="model_pick" aria-describedby="aitp-h-hint-' . esc_attr( $k ) . '"' . ( $on ? '' : ' disabled' ) . '>';
			$first = true;
			foreach ( $list as $m => $tag ) {
				$sel = $on && ! $own ? ( $model === $m || ( $model === '' && $first ) ) : ( ! $on && $first );
				$name   = AITP_Home_Logic::model_short( $m );
				$hint[] = self::model_hint( $name, AITP_Home_Logic::model_tag( $tag, AITP_Home_Logic::price_for( $m, $prices ), $rec ) );
				echo '<option value="' . esc_attr( $m ) . '"' . selected( $sel, true, false ) . '>' . esc_html( self::model_option_label( $name, $tag ) ) . '</option>';
				$first = false;
			}
			echo '<option value="own"' . selected( $own, true, false ) . '>' . esc_html__( 'Another model (type its name)', 'ai-translator-for-translatepress' ) . '</option></select>';
			echo '<input type="text" class="aitp-model-own" id="aitp-h-own-' . esc_attr( $k ) . '" name="model_own" value="' . esc_attr( $own ? $model : '' ) . '" aria-label="' . esc_attr__( 'Model name', 'ai-translator-for-translatepress' ) . '" placeholder="' . esc_attr__( 'Model name exactly as the AI service writes it', 'ai-translator-for-translatepress' ) . '" spellcheck="false"' . ( $own ? '' : ' hidden' ) . ( $on ? '' : ' disabled' ) . '>';
			echo '<p class="aitp-muted" id="aitp-h-hint-' . esc_attr( $k ) . '">' . esc_html( implode( ' ', array_filter( $hint ) ) ) . '</p></div>';
		}
	}

	/**
	 * @param string $name Model name as shown.
	 * @param string $tag  recommended | cheapest | accurate.
	 * @return string Short: must fit a closed drop-down on a phone.
	 */
	private static function model_option_label( $name, $tag ) {
		if ( $tag === 'recommended' ) {
			/* translators: %s: model name */
			return sprintf( __( '%s (recommended)', 'ai-translator-for-translatepress' ), $name );
		}
		if ( $tag === 'cheapest' ) {
			/* translators: %s: model name */
			return sprintf( __( '%s (lowest cost)', 'ai-translator-for-translatepress' ), $name );
		}
		/* translators: %s: model name */
		return sprintf( __( '%s (more accurate)', 'ai-translator-for-translatepress' ), $name );
	}

	/**
	 * One sentence about a model's price for the line below the drop-down.
	 *
	 * @param string $name Model name as shown.
	 * @param array  $tag  AITP_Home_Logic::model_tag().
	 * @return string
	 */
	private static function model_hint( $name, array $tag ) {
		list( $kind, $n ) = $tag;
		if ( $kind === 'recommended' ) {
			return __( 'The recommended one is fast and low in cost.', 'ai-translator-for-translatepress' );
		}
		if ( $kind === 'cheapest' ) {
			/* translators: 1: model name, 2: n in "1/n of the price" */
			return $n ? sprintf( __( '%1$s costs about 1/%2$s as much.', 'ai-translator-for-translatepress' ), $name, number_format_i18n( $n ) ) : '';
		}
		/* translators: 1: model name, 2: how many times the price */
		return $n ? sprintf( __( '%1$s costs about %2$s times as much.', 'ai-translator-for-translatepress' ), $name, number_format_i18n( $n ) ) : sprintf( __( '%s costs more.', 'ai-translator-for-translatepress' ), $name );
	}

	/** Results of the stored test of the current settings, one line per language. */
	private static function render_test_rows() {
		$rec = AITP_Connection_Test::record();
		if ( ! $rec['results'] ) {
			return;
		}
		$langs = AITP_Queue::tp_languages();
		$names = array_combine( $langs, self::language_names( $langs ) );
		echo '<ul class="aitp-checklist">';
		foreach ( $langs as $l ) {
			if ( ! isset( $rec['results'][ $l ] ) ) {
				continue;
			}
			$r = $rec['results'][ $l ];
			echo '<li>' . self::tag( ! empty( $r['ok'] ) ? 'ok' : 'red' ) . '<strong>' . esc_html( $names[ $l ] ) . '</strong>: <bdi>' . esc_html( ! empty( $r['ok'] ) ? (string) $r['text'] : AITP_Connection_Test::problem_text( (string) $r['problem'] ) ) . '</bdi></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tag() escapes.
		}
		echo '</ul>';
	}

	/**
	 * Coloured label that also says it in words.
	 *
	 * @param string $kind ok | warn | red | wait.
	 * @return string HTML.
	 */
	public static function tag( $kind ) {
		$text = array(
			'ok'   => __( 'Passed', 'ai-translator-for-translatepress' ),
			'warn' => __( 'Take note', 'ai-translator-for-translatepress' ),
			'red'  => __( 'Fix first', 'ai-translator-for-translatepress' ),
			'wait' => __( 'Waiting', 'ai-translator-for-translatepress' ),
		);
		return '<span class="aitp-tag aitp-tag-' . esc_attr( $kind ) . '">' . esc_html( isset( $text[ $kind ] ) ? $text[ $kind ] : '' ) . '</span>';
	}

	/**
	 * The language this page is shown in: the one switch_to_locale() chose (WP-CLI, AJAX), else the
	 * admin's own. Not get_locale(): TranslatePress filters it to the site language (found on the
	 * hosted test site, 2026-12-20).
	 *
	 * @return string
	 */
	public static function page_locale() {
		if ( function_exists( 'is_locale_switched' ) && is_locale_switched() && isset( $GLOBALS['wp_locale_switcher'] ) && method_exists( $GLOBALS['wp_locale_switcher'], 'get_switched_locale' ) ) {
			$l = $GLOBALS['wp_locale_switcher']->get_switched_locale();
			if ( is_string( $l ) && $l !== '' ) {
				return $l;
			}
		}
		return function_exists( 'determine_locale' ) ? determine_locale() : get_user_locale();
	}

	/**
	 * A date and time written the way the reader's language writes it ("2026年12月21日 03:25").
	 *
	 * @param int  $ts        Timestamp.
	 * @param bool $with_time Add the time.
	 * @return string
	 */
	public static function when( $ts, $with_time = true ) {
		/* translators: PHP date format of a date with time, see https://www.php.net/manual/datetime.format.php */
		$f = $with_time ? __( 'M j, Y H:i', 'ai-translator-for-translatepress' ) : __( 'M j, Y', 'ai-translator-for-translatepress' );
		return wp_date( $f, (int) $ts );
	}

	/**
	 * Language names in the admin's language ("French", "法语"), never codes.
	 *
	 * @param string[] $codes TranslatePress language codes.
	 * @return string[] Same order.
	 */
	public static function language_names( array $codes ) {
		$ui   = self::page_locale();
		$tp   = array();
		$out  = array();
		$base = array();
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$c  = TRP_Translate_Press::get_trp_instance()->get_component( 'languages' );
			$tp = $c && method_exists( $c, 'get_language_names' ) ? (array) $c->get_language_names( $codes, 'english_name' ) : array();
		}
		foreach ( $codes as $c ) {
			$base[ $c ] = strtolower( (string) strtok( (string) $c, '_-' ) );
		}
		$counts = array_count_values( $base );
		foreach ( $codes as $c ) {
			$name = '';
			if ( class_exists( 'Locale' ) ) {
				$name = $counts[ $base[ $c ] ] > 1 ? Locale::getDisplayName( $c, $ui ) : Locale::getDisplayLanguage( $c, $ui );
				if ( ! is_string( $name ) || strtolower( $name ) === strtolower( $c ) || strtolower( $name ) === $base[ $c ] ) {
					$name = '';
				}
			}
			if ( $name === '' && isset( $tp[ $c ] ) && $tp[ $c ] !== '' ) {
				$name = (string) $tp[ $c ];
			}
			$out[] = $name !== '' ? $name : __( 'a language', 'ai-translator-for-translatepress' );
		}
		return $out;
	}

	/**
	 * Save the AI service from the home page form (keys as in the form).
	 *
	 * @param array $in Unslashed request values.
	 * @return string[] Error messages ('' none).
	 */
	public static function save_service( array $in ) {
		$service = isset( $in['service'] ) ? sanitize_key( $in['service'] ) : '';
		$old     = AITP_Settings::get();
		$model   = isset( $in['model'] ) ? (string) $in['model'] : '';
		if ( $service !== 'custom' && isset( $in['model_pick'] ) ) {
			$model = AITP_Home_Logic::picked_model( $service, (string) $in['model_pick'], isset( $in['model_own'] ) ? (string) $in['model_own'] : '' );
			if ( $model === null ) {
				return array( __( 'Type the model name exactly as the AI service writes it (letters, digits, dots and dashes).', 'ai-translator-for-translatepress' ) );
			}
		}
		$set = AITP_Home_Logic::service_settings( $service, $old, array( 'base_url' => isset( $in['base_url'] ) ? (string) $in['base_url'] : '', 'model' => $model ), AITP_Provider_OpenAI::presets(), AITP_Settings::GEMINI_MODEL );
		if ( $set === null ) {
			return array( __( 'Choose an AI service.', 'ai-translator-for-translatepress' ) );
		}
		if ( $service === 'custom' && ( $set['base_url'] === '' || $set['model'] === '' ) ) {
			return array( __( 'Enter the service address and the model name.', 'ai-translator-for-translatepress' ) );
		}
		$form = array_merge( array( '_form' => 1 ), $set );
		$key  = isset( $in['key'] ) ? trim( (string) $in['key'] ) : '';
		if ( $key !== '' ) {
			$form['api_key_new'] = $key;
		}
		update_option( AITP_Settings::OPTION, wp_slash( $form ) );
		AITP_Settings::flush();
		$errors = array();
		foreach ( get_settings_errors( AITP_Settings::OPTION ) as $e ) {
			$errors[] = wp_strip_all_tags( (string) $e['message'] );
		}
		if ( ! $errors && ! AITP_Settings::is_configured() ) {
			$errors[] = __( 'Paste the key first.', 'ai-translator-for-translatepress' );
		}
		return $errors;
	}

	/**
	 * Step 2: pre-launch check, then the switch.
	 *
	 * @param array  $f     Facts.
	 * @param string $state Step state.
	 */
	private static function render_step_start( array $f, $state ) {
		if ( $state === 'done' ) {
			echo '<p class="aitp-ok">' . esc_html__( 'The site translates with AI Translator.', 'ai-translator-for-translatepress' ) . '</p>';
			self::render_check_list( true );
			return;
		}
		echo '<p>' . esc_html__( 'After this, the site\'s automatic translation uses AI Translator. Your current TranslatePress settings are saved first, so you can switch back with one click.', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<p class="aitp-muted">' . esc_html__( 'A pre-launch check runs first. It only looks and changes nothing; it takes about a minute.', 'ai-translator-for-translatepress' ) . '</p>';
		self::render_cap_in_setup();
		self::render_check_runner( 'start', __( 'Start using it', 'ai-translator-for-translatepress' ) );
	}

	/** @return array id => plain name of each check item. */
	private static function check_names() {
		return array(
			'tp'         => __( 'TranslatePress version', 'ai-translator-for-translatepress' ),
			'service'    => __( 'AI service', 'ai-translator-for-translatepress' ),
			'env'        => __( 'Server', 'ai-translator-for-translatepress' ),
			'loopback'   => __( 'Can the site open its own pages', 'ai-translator-for-translatepress' ),
			'cron'       => __( 'Background tasks', 'ai-translator-for-translatepress' ),
			'rtl'        => __( 'Right-to-left languages', 'ai-translator-for-translatepress' ),
			'langpack'   => __( 'WordPress language files', 'ai-translator-for-translatepress' ),
			'old_engine' => __( 'What the old translation plugin still does', 'ai-translator-for-translatepress' ),
			'limits'     => __( 'Daily limit', 'ai-translator-for-translatepress' ),
		);
	}

	/**
	 * Button that runs the check item by item in the browser, then posts $do.
	 *
	 * @param string $do    start (check, then switch) | check (check only).
	 * @param string $label Button text.
	 */
	private static function render_check_runner( $do, $label ) {
		$names = self::check_names();
		$items = array();
		foreach ( AITP_Selfcheck::items() as $id ) {
			$items[] = array( 'id' => $id, 'name' => isset( $names[ $id ] ) ? $names[ $id ] : $id );
		}
		// The list stays outside the form: its rows carry buttons (forms) of their own.
		echo '<div class="aitp-check"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aitp-check-form" data-items="' . esc_attr( wp_json_encode( $items ) ) . '" data-then="' . esc_attr( $do ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		self::nonce_field();
		echo '<p><button type="submit" class="button button-primary aitp-check-go">' . esc_html( $label ) . '</button></p></form><div class="aitp-check-out" aria-live="polite">';
		self::render_check_list( false );
		echo '</div></div>';
	}

	/**
	 * The last check, one line per item.
	 *
	 * @param bool $notes_only Only what needs attention (and nothing when all is fine).
	 */
	public static function render_check_list( $notes_only ) {
		$r = AITP_Selfcheck::result();
		if ( ! $r['items'] ) {
			return;
		}
		$names = self::check_names();
		$rows  = '';
		foreach ( $r['items'] as $id => $it ) {
			if ( $notes_only && $it['level'] === 'ok' ) {
				continue;
			}
			$rows .= self::check_row( $id, $it, isset( $names[ $id ] ) ? $names[ $id ] : $id );
		}
		if ( $rows === '' ) {
			return;
		}
		if ( $notes_only ) {
			echo '<p><strong>' . esc_html__( 'Things to know:', 'ai-translator-for-translatepress' ) . '</strong></p>';
		}
		echo '<ul class="aitp-checklist">' . $rows . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- check_row() escapes.
	}

	/**
	 * @param string $id   Item.
	 * @param array  $it   Result.
	 * @param string $name Plain name.
	 * @return string HTML.
	 */
	public static function check_row( $id, array $it, $name ) {
		$kind = $it['level'] === 'ok' ? 'ok' : ( $it['level'] === 'red' ? 'red' : 'warn' );
		$html = '<li data-item="' . esc_attr( $id ) . '">' . self::tag( $kind ) . '<strong>' . esc_html( $name ) . '</strong>: ' . esc_html( (string) $it['text'] );
		if ( ! empty( $it['fix'] ) ) {
			ob_start();
			self::action_button( (string) $it['fix'], (string) $it['fix_label'], 'button button-small' );
			$html .= ' ' . ob_get_clean();
		} elseif ( ! empty( $it['href'] ) && $it['level'] !== 'ok' ) {
			$html .= ' <a href="' . esc_url( (string) $it['href'] ) . '">' . esc_html( (string) $it['fix_label'] ) . '</a>';
		}
		return $html . '</li>';
	}

	/** @param array $f Facts. */
	private static function render_step_done( array $f ) {
		echo '<p class="aitp-big">' . esc_html__( 'All set. When visitors open a page in another language, it is translated automatically.', 'ai-translator-for-translatepress' ) . '</p>';
		$n = self::numbers();
		echo '<div class="aitp-optional"><p><strong>' . esc_html__( 'Optional: translate the whole site now', 'ai-translator-for-translatepress' ) . '</strong></p><p>' . esc_html( self::fill_summary( $n ) ) . ' ' . esc_html__( 'You can also skip this: pages are translated when visitors open them.', 'ai-translator-for-translatepress' ) . '</p>';
		self::render_cap_in_setup();
		if ( $f['loopback_ok'] !== false ) {
			self::action_button( 'fill', __( 'Translate the whole site now', 'ai-translator-for-translatepress' ), 'button' );
		}
		echo '</div>';
		self::action_button( 'onboarding_done', __( 'Go to the home page', 'ai-translator-for-translatepress' ), 'button button-primary' );
	}

	/**
	 * Figures of the normal home page, read from what already exists (no table of its own).
	 *
	 * @return array
	 */
	public static function numbers() {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', ( new DateTime( 'today', wp_timezone() ) )->getTimestamp() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT data FROM ' . AITP_Schema::table( 'log' ) . " WHERE event = 'call' AND created_at >= %s ORDER BY id DESC LIMIT 20000", $since ) );
		$today = 0;
		foreach ( $rows as $json ) {
			$d      = json_decode( (string) $json, true );
			$today += is_array( $d ) && isset( $d['translated'] ) ? (int) $d['translated'] : 0;
		}
		$price = AITP_Spend::price();
		$est   = AITP_Queue::estimate();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$open  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'review' ) . " WHERE status = 'open'" );
		return array(
			'today'   => $today,
			'price'   => $price,
			'month'   => AITP_Spend::month_shown(),
			'listed'  => (bool) AITP_Queue::progress(),
			'listing' => AITP_Queue::sync_state() !== null,
			'left'    => (int) $est['left'],
			'hours'   => (float) $est['hours'],
			'cost'    => $price && $est['avg'] > 0 ? AITP_Home_Logic::estimate_cost( (int) $est['left'] * (int) $est['avg'], $price ) : null,
			'queue'   => AITP_Queue::state(),
			'review'  => $open,
		);
	}

	/**
	 * @param float $hours Hours.
	 * @return string "about 3 h".
	 */
	private static function duration_text( $hours ) {
		list( $n, $unit ) = AITP_Home_Logic::duration( $hours );
		$n = number_format_i18n( $n );
		if ( $unit === 'minutes' ) {
			/* translators: %s: number of minutes */
			return sprintf( __( 'about %s min', 'ai-translator-for-translatepress' ), $n );
		}
		if ( $unit === 'hours' ) {
			/* translators: %s: number of hours */
			return sprintf( __( 'about %s h', 'ai-translator-for-translatepress' ), $n );
		}
		/* translators: %s: number of days */
		return sprintf( __( 'about %s days', 'ai-translator-for-translatepress' ), $n );
	}

	/**
	 * @param float[] $range [low, high] USD.
	 * @return string "US$ 0.20 – 0.60".
	 */
	private static function usd_range( array $range ) {
		$lo = AITP_Home_Logic::usd( $range[0] );
		$hi = AITP_Home_Logic::usd( $range[1] );
		if ( (float) $range[0] < 0.01 ) {
			return (float) $range[1] < 0.01 ? __( 'less than US$ 0.01', 'ai-translator-for-translatepress' )
				/* translators: %s: amount (US dollars) */
				: sprintf( __( 'up to about US$ %s', 'ai-translator-for-translatepress' ), $hi );
		}
		/* translators: 1: low amount, 2: high amount (US dollars) */
		return $lo === $hi ? sprintf( __( 'about US$ %s', 'ai-translator-for-translatepress' ), $lo ) : sprintf( __( 'about US$ %1$s – %2$s', 'ai-translator-for-translatepress' ), $lo, $hi );
	}

	/** @return string Between items of a list ("French 7, Japanese 6"). */
	public static function list_separator() {
		/* translators: separator between the items of a list */
		return __( ', ', 'ai-translator-for-translatepress' );
	}

	/**
	 * One sentence: how much is left and what finishing it takes.
	 *
	 * @param array $n numbers().
	 * @return string
	 */
	private static function fill_summary( array $n ) {
		if ( $n['listing'] ) {
			return __( 'The pages of the site are being counted; the time and cost show here when that is done.', 'ai-translator-for-translatepress' );
		}
		if ( ! $n['listed'] ) {
			return __( 'The pages of the site have not been counted yet; that happens first.', 'ai-translator-for-translatepress' );
		}
		if ( ! $n['left'] ) {
			return __( 'Every page has been translated.', 'ai-translator-for-translatepress' );
		}
		if ( $n['cost'] ) {
			/* translators: 1: number of pages, 2: time, 3: amount */
			return trim( sprintf( __( '%1$s pages in other languages are not finished; translating them takes %2$s and costs %3$s.', 'ai-translator-for-translatepress' ), number_format_i18n( $n['left'] ), self::duration_text( $n['hours'] ), self::usd_range( $n['cost'] ) ) . ' ' . self::over_cap( $n['cost'] ) );
		}
		/* translators: 1: number of pages, 2: time */
		return sprintf( __( '%1$s pages in other languages are not finished; translating them takes %2$s. The cost can be estimated once a few pages are done.', 'ai-translator-for-translatepress' ), number_format_i18n( $n['left'] ), self::duration_text( $n['hours'] ) );
	}

	/**
	 * @param float[]|null $cost [low, high] USD of what is about to be started.
	 * @return string A warning when the monthly limit does not cover it, or ''.
	 */
	private static function over_cap( $cost ) {
		$left = AITP_Spend::left();
		if ( $left === null || ! $cost || $cost[1] <= $left ) {
			return '';
		}
		/* translators: %s: amount in US dollars */
		return sprintf( __( 'Only US$ %s is left under this month\'s limit: when it is reached, translating pauses and goes on next month.', 'ai-translator-for-translatepress' ), AITP_Home_Logic::usd( $left ) );
	}

	/** The monthly limit under "Spent this month": what it is, and a small form behind a click. */
	private static function render_cap() {
		$cap  = (string) AITP_Settings::get()['month_cap'];
		$err  = self::$cap_error;
		$open = $err !== '' || ( isset( $_GET['edit'] ) && $_GET['edit'] === 'cap' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<details class="aitp-cap" id="aitp-cap"' . ( $open ? ' open' : '' ) . '><summary>';
		if ( $cap !== '' ) {
			/* translators: %s: amount in US dollars */
			echo esc_html( sprintf( __( 'Limit: US$ %s a month (change)', 'ai-translator-for-translatepress' ), $cap ) );
		} else {
			echo esc_html__( 'No monthly limit (set one)', 'ai-translator-for-translatepress' );
		}
		echo '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="cap">';
		self::nonce_field();
		echo '<p><label for="aitp-cap-usd">' . esc_html__( 'Spend at most this much a month (US dollars)', 'ai-translator-for-translatepress' ) . '</label><br><input type="text" inputmode="decimal" id="aitp-cap-usd" name="month_cap" value="' . esc_attr( $err !== '' ? self::$cap_typed : $cap ) . '" size="8" aria-describedby="' . ( $err !== '' ? 'aitp-cap-error ' : '' ) . 'aitp-cap-help"' . ( $err !== '' ? ' aria-invalid="true"' : '' ) . ' data-saved="' . esc_attr( $cap ) . '"> <button type="submit" class="button" data-busy="' . esc_attr__( 'Working…', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Save', 'ai-translator-for-translatepress' ) . '</button></p>';
		if ( $err !== '' ) {
			echo '<p class="aitp-field-error" id="aitp-cap-error" role="alert">' . esc_html( $err ) . '</p>';
		}
		echo '<p class="aitp-muted" id="aitp-cap-help">' . esc_html__( 'Empty means no limit. When the limit is reached, new content is not translated; translations already made are still shown, and it goes on by itself on the 1st of next month. The amount is estimated from the service\'s prices and may end up slightly over.', 'ai-translator-for-translatepress' ) . '</p></form></details>';
	}

	/**
	 * The same form in the setup steps: money is spent from step 2 on, and a site that still uses its
	 * old translation service sees only the steps. Steps 2 and 3 are never both open, so the id is unique.
	 */
	private static function render_cap_in_setup() {
		if ( (string) AITP_Settings::get()['month_cap'] === '' ) {
			echo '<p class="aitp-muted">' . esc_html__( 'To keep the cost in check, you can set a monthly limit first.', 'ai-translator-for-translatepress' ) . '</p>';
		}
		self::render_cap();
	}

	/* -------------------------------------------------------------------------------------
	 * Normal view.
	 * ----------------------------------------------------------------------------------- */

	/** @param array $f Facts. */
	private static function render_overview( array $f ) {
		if ( self::editing() ) {
			echo '<div class="aitp-card"><h2>' . esc_html__( 'Change the AI service', 'ai-translator-for-translatepress' ) . '</h2>';
			self::render_service_form();
			echo '</div>';
		}
		$ok = $f['mt_on'] && $f['breaker'] === 'closed';
		echo '<div class="aitp-card aitp-status ' . ( $ok ? 'is-ok' : 'is-warn' ) . '"><p class="aitp-big">' . esc_html( $ok ? __( 'Translation is working.', 'ai-translator-for-translatepress' ) : __( 'Translation needs a look (see above).', 'ai-translator-for-translatepress' ) ) . '</p>';
		$n = self::numbers();
		self::render_numbers( $f, $n );
		if ( $n['review'] > 0 ) {
			/* translators: %s: number of translations */
			echo '<p>' . esc_html( sprintf( __( '%s translations the AI was not sure about.', 'ai-translator-for-translatepress' ), number_format_i18n( $n['review'] ) ) ) . ' <a href="' . esc_url( AITP_Admin::url( 'review' ) ) . '">' . esc_html__( 'Have a look', 'ai-translator-for-translatepress' ) . '</a></p>';
		}
		echo '</div>';
		if ( self::fix_card_wanted() ) {
			echo '<p id="aitp-fix-say" class="screen-reader-text" aria-live="polite"></p>';
			self::render_fix_card();
		}
		AITP_Admin_Agent::render();
		self::render_sitemap_card();
		self::render_check_card( $f );
	}

	/**
	 * Three figures, each with a way to go further.
	 *
	 * @param array $f Facts.
	 * @param array $n numbers().
	 */
	private static function render_numbers( array $f, array $n ) {
		echo '<div class="aitp-tiles">';
		// Today.
		echo '<div class="aitp-tile"><p class="aitp-tile-label">' . esc_html__( 'Translated today', 'ai-translator-for-translatepress' ) . '</p><p class="aitp-tile-number">' . esc_html( number_format_i18n( $n['today'] ) ) . '</p><p class="aitp-muted">' . esc_html__( 'pieces of text', 'ai-translator-for-translatepress' ) . ' · <a href="' . esc_url( AITP_Admin::url( 'status' ) ) . '">' . esc_html__( 'Details', 'ai-translator-for-translatepress' ) . '</a></p></div>';
		// This month.
		echo '<div class="aitp-tile"><p class="aitp-tile-label">' . esc_html__( 'Spent this month', 'ai-translator-for-translatepress' ) . '</p>';
		if ( $n['month'] !== null ) {
			/* translators: %s: amount in US dollars */
			echo '<p class="aitp-tile-number">' . esc_html( sprintf( __( 'about US$ %s', 'ai-translator-for-translatepress' ), AITP_Home_Logic::usd( $n['month'] ) ) ) . '</p><p class="aitp-muted">' . esc_html__( 'estimated from the service\'s prices', 'ai-translator-for-translatepress' ) . ' · <a href="' . esc_url( AITP_Admin::url( 'status' ) ) . '">' . esc_html__( 'Details', 'ai-translator-for-translatepress' ) . '</a></p>';
		} else {
			echo '<p class="aitp-tile-number">—</p><p class="aitp-muted">' . esc_html__( 'The price of this model is not known.', 'ai-translator-for-translatepress' ) . ' <a href="' . esc_url( AITP_Admin::url( 'settings' ) . '#aitp-prices-heading' ) . '">' . esc_html__( 'Enter it', 'ai-translator-for-translatepress' ) . '</a></p>';
		}
		self::render_cap();
		echo '</div>';
		// Not finished.
		echo '<div class="aitp-tile"><p class="aitp-tile-label">' . esc_html__( 'Pages in other languages not finished', 'ai-translator-for-translatepress' ) . '</p>';
		$q = $n['queue'];
		if ( $n['listing'] ) {
			echo '<p class="aitp-tile-number">…</p><p class="aitp-muted">' . esc_html__( 'Counting the pages of the site…', 'ai-translator-for-translatepress' ) . '</p>';
		} elseif ( ! $n['listed'] ) {
			echo '<p class="aitp-tile-number">?</p><p class="aitp-muted">' . esc_html__( 'Not counted yet.', 'ai-translator-for-translatepress' ) . '</p>';
			self::action_button( 'count', __( 'Count them', 'ai-translator-for-translatepress' ), 'button button-small' );
		} elseif ( ! $n['left'] ) {
			echo '<p class="aitp-tile-number">0</p><p class="aitp-muted">' . esc_html__( 'Every page has been translated.', 'ai-translator-for-translatepress' ) . '</p>';
			self::action_button( 'count', __( 'Count again', 'ai-translator-for-translatepress' ), 'button button-small' );
		} else {
			echo '<p class="aitp-tile-number">' . esc_html( number_format_i18n( $n['left'] ) ) . '</p>';
			if ( $q['status'] === 'running' && $q['wait_reason'] === 'month_cap' ) {
				echo '<p class="aitp-muted">' . esc_html__( 'This month\'s limit is reached; translating goes on next month, or as soon as you raise the limit.', 'ai-translator-for-translatepress' ) . '</p>';
				self::action_button( 'pause_fill', __( 'Pause', 'ai-translator-for-translatepress' ), 'button button-small' );
			} elseif ( $q['status'] === 'running' && in_array( $q['wait_reason'], array( 'tp_limit', 'queue_cap' ), true ) ) {
				echo '<p class="aitp-muted">' . esc_html__( 'Today\'s allowance is used up; translating goes on tomorrow.', 'ai-translator-for-translatepress' ) . '</p>';
				self::action_button( 'pause_fill', __( 'Pause', 'ai-translator-for-translatepress' ), 'button button-small' );
			} elseif ( $q['status'] === 'running' ) {
				/* translators: %s: time */
				echo '<p class="aitp-muted">' . esc_html( sprintf( __( 'Being translated in the background; done in %s.', 'ai-translator-for-translatepress' ), self::duration_text( $n['hours'] ) ) ) . '</p>';
				self::action_button( 'pause_fill', __( 'Pause', 'ai-translator-for-translatepress' ), 'button button-small' );
			} else {
				echo '<p class="aitp-muted">' . esc_html( self::fill_summary( $n ) ) . '</p>';
				if ( $f['loopback_ok'] !== false ) {
					self::action_button( 'fill', __( 'Finish them now', 'ai-translator-for-translatepress' ), 'button button-small' );
				}
			}
		}
		echo '</div></div>';
	}

	/**
	 * Normal view: the pre-launch check on request (banner or link), else one line about the last one.
	 *
	 * @param array $f Facts.
	 */
	private static function render_check_card( array $f ) {
		$open = isset( $_GET['check'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$r    = AITP_Selfcheck::result();
		if ( $open ) {
			echo '<div class="aitp-card" id="aitp-check"><h2>' . esc_html__( 'Pre-launch check', 'ai-translator-for-translatepress' ) . '</h2><p class="aitp-muted">' . esc_html__( 'It only looks and changes nothing; it takes about a minute.', 'ai-translator-for-translatepress' ) . '</p>';
			self::render_check_runner( 'check', $r['at'] ? __( 'Run the check again', 'ai-translator-for-translatepress' ) : __( 'Check now', 'ai-translator-for-translatepress' ) );
			echo '</div>';
			return;
		}
		if ( ! $r['at'] ) {
			return;
		}
		$c = AITP_Home_Logic::check_counts( $r['items'] );
		if ( $c['red'] + $c['warn'] ) {
			/* translators: 1: date, 2: number of items */
			echo '<p>' . esc_html( sprintf( __( 'Pre-launch check of %1$s: %2$s things to know.', 'ai-translator-for-translatepress' ), self::when( (int) $r['at'], false ), number_format_i18n( $c['red'] + $c['warn'] ) ) ) . ' <a href="' . esc_url( self::url( array( 'check' => 1 ) ) . '#aitp-check' ) . '">' . esc_html__( 'Look', 'ai-translator-for-translatepress' ) . '</a></p>';
		}
	}

	/* -------------------------------------------------------------------------------------
	 * Cards shown only where they help: fixing old translations, the sitemap.
	 * ----------------------------------------------------------------------------------- */

	/** @return bool Whether this site may have old machine translations worth checking. */
	private static function fix_card_wanted() {
		if ( AITP_Fixall::get() || AITP_Audit::state()['scan'] ) {
			return true;
		}
		$b = AITP_Switch::latest();
		if ( $b && isset( $b['settings']['translation-engine'] ) && ! in_array( (string) $b['settings']['translation-engine'], array( '', 'aitp' ), true ) && isset( $b['settings']['machine-translation'] ) && $b['settings']['machine-translation'] === 'yes' ) {
			return true; // The site was translated by another service before.
		}
		return defined( 'HHGFOTR_PLUGIN_DIR' ) || class_exists( 'HHGFOTR_TranslatePress', false ) || class_exists( 'HHGFOTR_Plugin', false );
	}

	/**
	 * The repair card in one of its states: not checked, checking, result, fixing, fixed.
	 * Redrawn by the page while the check or the repair runs (AJAX fix_step).
	 */
	private static function render_fix_card() {
		$a     = AITP_Audit::state();
		$stage = AITP_Fixall::stage();
		$fx    = AITP_Fixall::shown();
		$live  = '';
		$say   = '';
		ob_start();
		if ( $a['status'] === 'running' ) {
			$total   = (int) get_transient( 'aitp_scan_total_' . (int) $a['scan'] );
			$scanned = (int) $a['scanned'];
			if ( $total > 0 ) {
				/* translators: 1: rows checked, 2: rows in all */
				$say = sprintf( __( 'Checking: %1$s of %2$s translations looked at.', 'ai-translator-for-translatepress' ), number_format_i18n( min( $scanned, $total ) ), number_format_i18n( $total ) );
				echo '<progress max="' . esc_attr( (string) $total ) . '" value="' . esc_attr( (string) min( $scanned, $total ) ) . '"></progress>';
			} else {
				/* translators: %s: rows checked */
				$say = sprintf( __( 'Checking: %s translations looked at.', 'ai-translator-for-translatepress' ), number_format_i18n( $scanned ) );
				echo '<progress max="' . esc_attr( (string) max( 1, count( $a['tables'] ) ) ) . '" value="' . esc_attr( (string) (int) $a['ti'] ) . '"></progress>';
			}
			echo '<p>' . esc_html( $say ) . ' ' . esc_html__( 'You can close this page; the check goes on in the background.', 'ai-translator-for-translatepress' ) . '</p>';
			$live = '1';
		} elseif ( $stage === 'trial' || $stage === 'rest' ) {
			$af   = AITP_Autofix::state();
			$wait = (int) $af['wait_until'] > time() && in_array( $af['wait_reason'], array( 'cap', 'tp_limit', 'quota', 'month_cap' ), true );
			/* translators: 1: rows fixed, 2: rows to fix */
			$say = sprintf( __( 'Fixed %1$s of %2$s.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $fx['fixed'] ), number_format_i18n( (int) $fx['wrong'] ) );
			echo '<progress max="' . esc_attr( (string) max( 1, (int) $fx['wrong'] ) ) . '" value="' . esc_attr( (string) min( (int) $fx['fixed'], (int) $fx['wrong'] ) ) . '"></progress>';
			echo '<p>' . esc_html( $say ) . ' ';
			if ( $wait && $af['wait_reason'] === 'month_cap' ) {
				echo esc_html__( 'This month\'s limit does not leave enough for the next ones; fixing goes on next month, or as soon as you raise the limit.', 'ai-translator-for-translatepress' );
			} elseif ( $wait ) {
				echo esc_html__( 'Today\'s allowance is used up; fixing goes on tomorrow.', 'ai-translator-for-translatepress' );
			} elseif ( empty( $af['quick']['done'] ) && ! $af['batch'] ) {
				echo esc_html__( 'First the ones a simple rule repairs (a number cut off at the start, a doubled full stop): no AI is used, and this costs nothing.', 'ai-translator-for-translatepress' );
			} elseif ( ! empty( $af['mapping']['items'] ) ) {
				/* translators: 1: page, 2: pages */
				echo esc_html( sprintf( __( 'Now it looks for the pages that show the next ones: page %1$s of %2$s (this costs nothing).', 'ai-translator-for-translatepress' ), number_format_i18n( min( (int) $af['mapping']['i'] + 1, count( $af['mapping']['items'] ) ) ), number_format_i18n( count( $af['mapping']['items'] ) ) ) );
			} elseif ( $stage === 'trial' ) {
				echo esc_html__( 'First a few are fixed as a trial…', 'ai-translator-for-translatepress' );
			} else {
				echo esc_html__( 'The trial went well; fixing the rest.', 'ai-translator-for-translatepress' );
			}
			echo ' ' . esc_html__( 'You can close this page; fixing goes on in the background.', 'ai-translator-for-translatepress' ) . '</p>';
			self::action_button( 'fix_pause', __( 'Pause', 'ai-translator-for-translatepress' ), 'button' );
			$live = $wait ? '' : '1';
		} elseif ( in_array( $stage, array( 'paused', 'stopped', 'done' ), true ) ) {
			if ( $stage === 'done' ) {
				/* translators: %s: number of rows */
				$say = sprintf( __( 'Fixed %s translations.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $fx['fixed'] ) );
			} elseif ( $stage === 'paused' ) {
				/* translators: 1: rows fixed, 2: rows to fix */
				$say = sprintf( __( 'Paused after fixing %1$s of %2$s.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $fx['fixed'] ), number_format_i18n( (int) $fx['wrong'] ) );
			} else {
				/* translators: 1: rows fixed, 2: why it stopped */
				$say = sprintf( __( 'Stopped after fixing %1$s: %2$s', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $fx['fixed'] ), self::fix_reason( (string) AITP_Autofix::state()['reason'] ) );
			}
			echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
			if ( ! empty( $fx['quick'] ) ) {
				/* translators: %s: number of rows */
				echo '<p>' . esc_html( sprintf( __( '%s of them were repaired by a simple rule, without the AI and at no cost.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $fx['quick'] ) ) ) . '</p>';
			}
			if ( (int) $fx['still'] > 0 ) {
				/* translators: %s: number of rows */
				echo '<p>' . esc_html( sprintf( __( '%s the AI could not get right either; they are left for a person.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $fx['still'] ) ) ) . ' ';
				self::action_button( 'fix_list', __( 'Download the list', 'ai-translator-for-translatepress' ), 'button-link' );
				echo '</p>';
			}
			$left = array_sum( array_map( 'intval', (array) AITP_Autofix::state()['left'] ) );
			if ( $stage === 'done' && $left > 0 ) {
				/* translators: %s: number of rows */
				echo '<p>' . esc_html( sprintf( __( '%s more were left as they are: no page was found that shows them, or visitors never see them (data for Google).', 'ai-translator-for-translatepress' ), number_format_i18n( $left ) ) ) . ' <a href="' . esc_url( AITP_Admin::url( 'audit' ) ) . '">' . esc_html__( 'Look', 'ai-translator-for-translatepress' ) . '</a></p>';
			}
			if ( $stage === 'done' && ! empty( $fx['cdn'] ) ) {
				$urls = AITP_Fixall::urls();
				if ( ! empty( $fx['quick'] ) ) {
					/* translators: %s: name of the CDN */
					echo '<p>' . esc_html( sprintf( __( 'This site is behind %s, which may still show the old pages. The repairs by rule may show on any page: clear its whole cache there. The pages the AI translated again:', 'ai-translator-for-translatepress' ), (string) $fx['cdn'] ) ) . '</p>';
				} else {
					/* translators: %s: name of the CDN */
					echo '<p>' . esc_html( sprintf( __( 'This site is behind %s, which may still show the old pages. Clear its cache for these addresses there:', 'ai-translator-for-translatepress' ), (string) $fx['cdn'] ) ) . '</p>';
				}
				echo '<textarea class="large-text code aitp-fix-urls" rows="4" readonly aria-label="' . esc_attr__( 'Addresses of the pages that changed', 'ai-translator-for-translatepress' ) . '">' . esc_textarea( implode( "\n", $urls ) ) . '</textarea>';
				echo '<p><button type="button" class="button aitp-copy" data-done="' . esc_attr__( 'Copied.', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Copy these addresses', 'ai-translator-for-translatepress' ) . '</button></p>';
			}
			// Stopped because too many came out wrong: the owner looks at the list, then may go on.
			$may_go_on = $stage === 'stopped' && in_array( (string) AITP_Autofix::state()['reason'], array( 'too_many_failures', 'many_left' ), true );
			// Stopped by the site, not by the results: nothing to look at first, just try again.
			$closed    = $stage === 'stopped' && in_array( (string) AITP_Autofix::state()['reason'], array( 'visit_failed', 'visit_signature', 'visit_check' ), true );
			$retry     = $closed || ( $stage === 'stopped' && AITP_Autofix::state()['reason'] === 'search_cut' );
			if ( $closed ) {
				echo '<p><a href="' . esc_url( AITP_Admin::url( 'queue' ) ) . '">' . esc_html__( 'See how to fix it', 'ai-translator-for-translatepress' ) . '</a></p>';
			}
			if ( $may_go_on ) {
				echo '<p>' . esc_html__( 'It stopped so you can look at these first. If they are acceptable, go on; it stops again if the next ones are no better.', 'ai-translator-for-translatepress' ) . '</p>';
			}
			echo '<p>';
			if ( $stage === 'paused' || $may_go_on || $retry ) {
				self::action_button( 'fix_resume', __( 'Go on fixing', 'ai-translator-for-translatepress' ), 'button button-primary' );
				echo ' ';
			}
			self::action_button( 'fix_undo', __( 'Undo this repair', 'ai-translator-for-translatepress' ), 'button', array(), __( 'Put every translation this repair changed back as it was?', 'ai-translator-for-translatepress' ) );
			if ( $stage !== 'paused' ) {
				echo ' ';
				self::action_button( 'scan', __( 'Run the check again', 'ai-translator-for-translatepress' ), 'button' );
			}
			echo '</p>';
		} elseif ( $a['status'] === 'done' ) {
			if ( $stage === 'undone' ) {
				echo '<p>' . esc_html__( 'The last repair was undone.', 'ai-translator-for-translatepress' ) . '</p>';
			}
			$wrong  = AITP_Fixall::wrong_by_lang();
			$sum    = array_sum( $wrong );
			$unsure = max( 0, (int) AITP_Audit::counts()['open'] - $sum );
			if ( $sum ) {
				$names = self::language_names( array_keys( $wrong ) );
				$parts = array();
				foreach ( array_values( $wrong ) as $i => $n ) {
					/* translators: 1: language, 2: number */
					$parts[] = sprintf( __( '%1$s %2$s', 'ai-translator-for-translatepress' ), $names[ $i ], number_format_i18n( $n ) );
				}
				$free = min( $sum, AITP_Audit::quick_count( true ) ); // Repaired by rule: no AI, nothing to pay.
				$cost = $free < $sum ? AITP_Fixall::cost( $wrong ) : null;
				$say  = $cost
					/* translators: 1: number of rows, 2: per language, 3: amount */
					? sprintf( __( '%1$s translations are wrong for sure (%2$s); fixing them costs %3$s.', 'ai-translator-for-translatepress' ), number_format_i18n( $sum ), implode( self::list_separator(), $parts ), self::usd_range( $cost ) )
					/* translators: 1: number of rows, 2: per language */
					: sprintf( __( '%1$s translations are wrong for sure (%2$s).', 'ai-translator-for-translatepress' ), number_format_i18n( $sum ), implode( self::list_separator(), $parts ) );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
				if ( $free >= $sum ) {
					echo '<p>' . esc_html__( 'All of them are repaired by a simple rule (a number cut off at the start is put back, a doubled full stop goes): no AI is used, and it costs nothing.', 'ai-translator-for-translatepress' ) . '</p>';
				} elseif ( $free ) {
					/* translators: %s: number of rows */
					echo '<p>' . esc_html( sprintf( __( '%s of them are repaired by a simple rule (a number cut off at the start is put back, a doubled full stop goes): no AI is used, and they cost nothing. They are all repaired first; the price and the trial are for the others.', 'ai-translator-for-translatepress' ), number_format_i18n( $free ) ) ) . '</p>';
				}
				if ( self::over_cap( $cost ) !== '' ) {
					echo '<p>' . esc_html( self::over_cap( $cost ) ) . '</p>';
				}
			} else {
				$say = __( 'No translation was found that is wrong for sure.', 'ai-translator-for-translatepress' );
				echo '<p class="aitp-big">' . esc_html( $say ) . '</p>';
			}
			if ( $unsure ) {
				/* translators: %s: number of rows */
				echo '<p>' . esc_html( sprintf( __( 'Another %s the check is not sure about; someone who knows the language should look at them.', 'ai-translator-for-translatepress' ), number_format_i18n( $unsure ) ) ) . ' <a href="' . esc_url( AITP_Admin::url( 'audit' ) ) . '">' . esc_html__( 'Look', 'ai-translator-for-translatepress' ) . '</a></p>';
			}
			$own = $sum && AITP_Agent::busy();
			if ( $own ) {
				echo '<p><strong>' . esc_html__( 'Your own AI is at work on them now; see the card below.', 'ai-translator-for-translatepress' ) . '</strong></p>';
			}
			echo '<p>';
			if ( $sum && ! $own ) {
				self::action_button( 'fixall', __( 'Fix them all', 'ai-translator-for-translatepress' ), 'button button-primary' );
				echo ' ';
			}
			self::action_button( 'scan', __( 'Run the check again', 'ai-translator-for-translatepress' ), 'button' );
			echo '</p>';
			if ( $own ) {
				$sum = 0; // The rest is about the button that is not there.
			}
			if ( $sum && isset( $free ) && $free >= $sum ) {
				echo '<p class="aitp-muted">' . esc_html__( 'A backup is made first; translations a person changed or accepted are not touched; you can undo it.', 'ai-translator-for-translatepress' ) . '</p>';
			} elseif ( $sum ) {
				/* translators: %s: number of rows */
				echo '<p class="aitp-muted">' . esc_html( sprintf( __( 'First up to %s are fixed as a trial; if that goes well, the rest follow. It stops by itself when more than 5%% of what it fixed is still wrong. A backup is made first; translations a person changed or accepted are not touched; you can undo it.', 'ai-translator-for-translatepress' ), number_format_i18n( AITP_Fixall::TRIAL ) ) ) . '</p>';
			}
		} else {
			echo '<p>' . esc_html__( 'Translations left by the translation plugin used before may contain mistakes. A check only looks and changes nothing; it costs nothing.', 'ai-translator-for-translatepress' ) . '</p>';
			echo '<p>';
			self::action_button( 'scan', __( 'Check them', 'ai-translator-for-translatepress' ), 'button button-primary' );
			echo '</p>';
		}
		$body = (string) ob_get_clean();
		echo '<div class="aitp-card aitp-fix" id="aitp-fix" data-live="' . esc_attr( $live ) . '" data-say="' . esc_attr( $say ) . '"><h2>' . esc_html__( 'Fix old translations', 'ai-translator-for-translatepress' ) . '</h2>' . $body . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
	}

	/**
	 * Why a repair stopped, in plain words.
	 *
	 * @param string $r Reason of the auto repair.
	 * @return string
	 */
	private static function fix_reason( $r ) {
		if ( $r === 'month_cap' ) {
			return __( 'this month\'s spending limit is reached. Raise it under "Spent this month", or wait for next month.', 'ai-translator-for-translatepress' );
		}
		if ( $r === 'agent_busy' ) {
			return __( 'your own AI is translating at the moment. Pause it first (below).', 'ai-translator-for-translatepress' );
		}
		if ( $r === 'too_many_failures' ) {
			return __( 'more than 5% of what it fixed was still wrong, so it stopped to be safe.', 'ai-translator-for-translatepress' );
		}
		if ( $r === 'english_saved' ) {
			return __( 'a translation came back in English, so it stopped to be safe.', 'ai-translator-for-translatepress' );
		}
		if ( $r === 'search_cut' ) {
			return __( 'the server broke off the search for the pages that show the rest. Go on to look again.', 'ai-translator-for-translatepress' );
		}
		if ( $r === 'many_left' ) {
			return __( 'more than half of the last ones did not come back translated: the pages it opened probably do not show them.', 'ai-translator-for-translatepress' );
		}
		if ( in_array( $r, array( 'visit_failed', 'visit_signature', 'visit_check', 'no_pages', 'no_page' ), true ) ) {
			return __( 'the site could not open its own pages to translate them again.', 'ai-translator-for-translatepress' );
		}
		if ( in_array( $r, array( 'provider_breaker', 'provider_paused', 'language_paused' ), true ) || strpos( $r, 'provider_' ) === 0 ) {
			return __( 'the AI service returned errors.', 'ai-translator-for-translatepress' );
		}
		if ( in_array( $r, array( 'engine_not_selected', 'automatic_off', 'not_configured', 'disabled' ), true ) ) {
			return __( 'automatic translation is off, or the AI service is not set up.', 'ai-translator-for-translatepress' );
		}
		return AITP_Admin_Audit::autofix_reason( $r );
	}

	/** The sitemap card: only with Yoast SEO and the SEO Pack of TranslatePress; one switch. */
	private static function render_sitemap_card() {
		if ( AITP_Sitemap::standalone_active() ) {
			return;
		}
		$m = AITP_Sitemap::missing();
		if ( array_intersect( array( 'yoast', 'seopack', 'translatepress' ), $m ) ) {
			return;
		}
		echo '<div class="aitp-card aitp-sitemap-card"><h2>' . esc_html__( 'Sitemap', 'ai-translator-for-translatepress' ) . '</h2>';
		if ( AITP_Sitemap::owner() ) {
			$on = AITP_Sitemap::store()->active();
			echo '<p><span class="aitp-tag aitp-tag-' . ( $on ? 'ok' : 'warn' ) . '">' . esc_html( $on ? __( 'On', 'ai-translator-for-translatepress' ) : __( 'Off', 'ai-translator-for-translatepress' ) ) . '</span> ' . esc_html( $on ? __( 'In the sitemap, pages in other languages carry the date their translation was last updated.', 'ai-translator-for-translatepress' ) : __( 'In the sitemap, pages in other languages keep the dates Yoast SEO gives them, so Google and others may notice new translations later.', 'ai-translator-for-translatepress' ) ) . '</p><p>';
			self::action_button( $on ? 'sitemap_off' : 'sitemap_on', $on ? __( 'Switch off', 'ai-translator-for-translatepress' ) : __( 'Switch on', 'ai-translator-for-translatepress' ), $on ? 'button' : 'button button-primary' );
		} else {
			echo '<p>' . esc_html__( 'The sitemap needs a look first.', 'ai-translator-for-translatepress' ) . '</p><p>';
		}
		echo ' <a href="' . esc_url( AITP_Admin::url( 'sitemap' ) ) . '">' . esc_html__( 'Details', 'ai-translator-for-translatepress' ) . '</a></p></div>';
	}

	/** @return int Machine translations a check looks at (for its progress bar). */
	private static function scan_total() {
		global $wpdb;
		$n  = 0;
		$gt = ! empty( AITP_Audit::settings()['gettext'] );
		foreach ( AITP_Audit::tables() as $t ) {
			if ( $t['kind'] === 'gettext' && ! $gt ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$n += (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $t['table'] . ' WHERE status = 1' );
		}
		return $n;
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
			/* translators: 1: service name, 2: model */
			$parts[] = esc_html( sprintf( __( 'AI service: %1$s, model %2$s', 'ai-translator-for-translatepress' ), self::service_label(), (string) AITP_Settings::get()['model'] ) ) . ' <a href="' . esc_url( self::url( array( 'edit' => 'service' ) ) . '#aitp-service' ) . '">' . esc_html__( 'Change', 'ai-translator-for-translatepress' ) . '</a>';
		}
		if ( $f['engine_selected'] ) {
			$parts[] = self::switch_back_link();
		}
		$parts[] = '<a href="' . esc_url( AITP_Admin::url( 'settings' ) ) . '">' . esc_html__( 'Pro tools', 'ai-translator-for-translatepress' ) . '</a>';
		echo '<div class="aitp-home-footer">' . implode( ' <span aria-hidden="true">·</span> ', $parts ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}

	/** @return string HTML: switch back (with a question first), or what to do instead. */
	private static function switch_back_link() {
		if ( ! AITP_Switch::latest() ) {
			return '<a href="' . esc_url( self::tp_mt_url() ) . '">' . esc_html__( 'Change the translation service in TranslatePress', 'ai-translator-for-translatepress' ) . '</a>';
		}
		$label = AITP_Switch::backup_label();
		if ( ! AITP_Switch::backup_available() ) {
			$name = AITP_Switch::backup_plugin() !== '' ? AITP_Switch::backup_plugin() : $label;
			/* translators: %s: plugin name */
			return '<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html( sprintf( __( 'To switch back, activate "%s" first', 'ai-translator-for-translatepress' ), $name ) ) . '</a>';
		}
		$ask = AITP_Switch::backup_translates()
			/* translators: %s: service name */
			? sprintf( __( 'After switching back to %s, new content is translated by it; translations already made stay as they are.', 'ai-translator-for-translatepress' ), $label )
			: __( 'After switching back, new content is no longer translated automatically; translations already made stay as they are.', 'ai-translator-for-translatepress' );
		ob_start();
		self::action_button( 'switch_back', __( 'Switch back to the old translation service', 'ai-translator-for-translatepress' ), 'button-link', array(), $ask );
		return (string) ob_get_clean();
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
		if ( strpos( $do, 'agent_' ) === 0 ) {
			AITP_Admin_Agent::handle( $do );
		}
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
			case 'rtl_on':
			case 'rtl_off':
				$s                 = AITP_Settings::get();
				$s['rtl_fallback'] = $do === 'rtl_on' ? 1 : 0;
				update_option( AITP_Settings::OPTION, $s );
				AITP_Settings::flush();
				if ( isset( AITP_Selfcheck::result()['items']['rtl'] ) ) {
					AITP_Selfcheck::run( 'rtl' ); // The check list shows the new state, not the old warning.
				}
				self::set_flash( 'success', $do === 'rtl_on' ? __( 'The right-to-left fix is on: right-to-left languages are always shown right to left.', 'ai-translator-for-translatepress' ) : __( 'The right-to-left fix is off.', 'ai-translator-for-translatepress' ) );
				break;
			case 'check':
				break; // Without JavaScript nothing is run; the page shows the button again.
			case 'start':
				self::cap_along();
				self::set_flash( ...self::start() );
				break;
			case 'fill':
				self::cap_along();
				self::fill();
				break;
			case 'pause_fill':
				AITP_Queue::pause();
				self::set_flash( 'success', __( 'Paused. Pages are still translated when visitors open them.', 'ai-translator-for-translatepress' ) );
				break;
			case 'count':
				if ( ! AITP_Queue::sync_state() ) {
					AITP_Queue::sync_start();
				}
				$r = AITP_Queue::sync_step( 20 );
				/* translators: 1: pages, 2: pages in other languages */
				self::set_flash( 'success', $r['done'] ? sprintf( __( 'Counted: %1$s pages, %2$s pages in other languages.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['pages'] ), number_format_i18n( $r['rows'] ) ) : __( 'Counting goes on in the background; the figure shows when it is done.', 'ai-translator-for-translatepress' ) );
				break;
			case 'scan':
				if ( in_array( AITP_Fixall::stage(), array( 'trial', 'rest' ), true ) ) {
					self::set_flash( 'error', __( 'A repair is running; pause it first.', 'ai-translator-for-translatepress' ) );
					break;
				}
				if ( in_array( AITP_Fixall::stage(), array( 'done', 'stopped', 'undone' ), true ) ) {
					delete_option( AITP_Fixall::OPTION ); // A new check starts a new round; older repairs stay in the pro tools.
				}
				$s = AITP_Audit::start_scan();
				set_transient( 'aitp_scan_total_' . (int) $s['scan'], self::scan_total(), DAY_IN_SECONDS );
				AITP_Audit::step( 10 );
				break;
			case 'fixall':
				$why = AITP_Fixall::start();
				if ( $why === '' ) {
					self::set_flash( 'success', __( 'Started: first a few are fixed as a trial.', 'ai-translator-for-translatepress' ) );
				} else {
					/* translators: %s: reason */
					self::set_flash( 'error', sprintf( __( 'Not started: %s', 'ai-translator-for-translatepress' ), $why === 'nothing' ? __( 'nothing to fix.', 'ai-translator-for-translatepress' ) : self::fix_reason( $why ) ) );
				}
				break;
			case 'fix_pause':
				AITP_Autofix::stop( 'manual' );
				self::set_flash( 'success', __( 'Paused. What was fixed stays fixed.', 'ai-translator-for-translatepress' ) );
				break;
			case 'fix_resume':
				// A batch in progress may always go on: at the limit its rows are put back.
				$why = ! AITP_Autofix::state()['batch'] && AITP_Autofix::month_cap() && ! AITP_Audit::quick_count() ? 'month_cap' : AITP_Autofix::start(); // What a rule repairs costs nothing: the limit does not hold it back.
				/* translators: %s: reason */
				self::set_flash( $why === '' ? 'success' : 'error', $why === '' ? __( 'Fixing again.', 'ai-translator-for-translatepress' ) : sprintf( __( 'Not started: %s', 'ai-translator-for-translatepress' ), self::fix_reason( $why ) ) );
				break;
			case 'fix_undo':
				$r = AITP_Fixall::undo();
				if ( $r === null ) {
					break;
				}
				if ( ! empty( $r['busy'] ) ) {
					self::set_flash( 'error', in_array( $r['busy']['who'], array( 'no_tp', 'database', '' ), true ) ? AITP_Admin_Audit::busy_message( $r['busy'] ) : __( 'Another repair or undo is running; try again in a minute.', 'ai-translator-for-translatepress' ) );
				} elseif ( $r['left'] ) {
					/* translators: %s: number of translations */
					self::set_flash( 'warning', sprintf( __( 'Partly undone (%s translations put back so far). Press "Undo this repair" again for the rest.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $r['restored'] ) ) );
				} else {
					/* translators: %s: number of translations */
					self::set_flash( 'success', sprintf( __( 'Undone: %s translations are back as they were before the repair.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $r['restored'] ) ) );
				}
				break;
			case 'fix_list':
				AITP_Fixall::send_list();
				break;
			case 'cap':
				$cap = self::save_cap();
				/* translators: %s: amount in US dollars */
				self::set_flash( 'success', $cap === '' ? __( 'There is no monthly limit now.', 'ai-translator-for-translatepress' ) : sprintf( __( 'Saved: at most US$ %s a month.', 'ai-translator-for-translatepress' ), $cap ) );
				wp_safe_redirect( self::url() );
				exit;
			case 'sitemap_on':
			case 'sitemap_off':
				$r = AITP_Sitemap::set_mode( $do === 'sitemap_on' );
				if ( is_wp_error( $r ) ) {
					self::set_flash( 'error', $r->get_error_message() );
				} else {
					self::set_flash( 'success', $do === 'sitemap_on' ? __( 'Sitemap dates follow the translations now.', 'ai-translator-for-translatepress' ) : __( 'Sitemap dates are as Yoast SEO gives them again.', 'ai-translator-for-translatepress' ) );
				}
				break;
			case 'switch_back':
				self::set_flash( ...self::switch_back() );
				break;
			case 'save':
				// Without JavaScript: save, then the page asks to test (the test runs per language in the browser).
				$errors = self::save_service( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in save_service() and AITP_Settings::sanitize().
				self::set_flash( $errors ? 'error' : 'success', $errors ? implode( ' ', $errors ) : __( 'Saved.', 'ai-translator-for-translatepress' ) );
				break;
		}
		$back = (string) wp_get_referer();
		wp_safe_redirect( strpos( $back, 'check=1' ) !== false ? self::url( array( 'check' => 1 ) ) . '#aitp-check' : self::url() );
		exit;
	}

	/**
	 * Saves the monthly limit that came with the form. Not a number: says so next to the field,
	 * goes back to it and does nothing else.
	 *
	 * @return string The limit now ('' = none).
	 */
	private static function save_cap() {
		$typed = isset( $_POST['month_cap'] ) ? sanitize_text_field( wp_unslash( $_POST['month_cap'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle().
		$cap   = AITP_Spend_Logic::clean_cap( $typed );
		if ( $cap === null ) {
			self::set_flash( 'error', __( 'Enter the monthly limit as a number of US dollars, for example 20. It was not changed.', 'ai-translator-for-translatepress' ), 'cap', substr( $typed, 0, 40 ) );
			wp_safe_redirect( self::url( array( 'edit' => 'cap' ) ) . '#aitp-cap' );
			exit;
		}
		$s = AITP_Settings::get();
		if ( (string) $s['month_cap'] !== $cap ) {
			$s['month_cap'] = $cap;
			update_option( AITP_Settings::OPTION, $s );
			AITP_Settings::flush();
		}
		return $cap;
	}

	/**
	 * A limit typed into the field but not saved comes along with "Start using it" and "Translate the
	 * whole site now" (the script adds it): it is saved first, so that nothing starts without it.
	 */
	private static function cap_along() {
		if ( isset( $_POST['month_cap'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle().
			self::save_cap();
		}
	}

	/**
	 * Step 2: pre-launch check (run here when the browser did not), then the switch.
	 *
	 * @return array{0:string,1:string} Message type (error, success) and text.
	 */
	public static function start() {
		if ( ! AITP_Settings::is_configured() || ! AITP_Connection_Test::state()['passed'] ) {
			return array( 'error', __( 'Connect the AI service first (step 1). Nothing was changed.', 'ai-translator-for-translatepress' ) );
		}
		$r = AITP_Selfcheck::result();
		if ( ! $r['at'] || $r['at'] < time() - 10 * MINUTE_IN_SECONDS ) {
			$first = true;
			foreach ( AITP_Selfcheck::items() as $id ) {
				AITP_Selfcheck::run( $id, $first );
				$first = false;
			}
		}
		if ( AITP_Selfcheck::has_red() ) {
			return array( 'error', __( 'Something must be fixed first (marked in the pre-launch check). Nothing was changed.', 'ai-translator-for-translatepress' ) );
		}
		if ( ! AITP_Switch::switch_to() ) {
			return array( 'error', __( 'TranslatePress did not keep the change. Open TranslatePress → Automatic Translation and choose "AI Translator" there.', 'ai-translator-for-translatepress' ) );
		}
		update_option( 'aitp_onboarding', 'done', false );
		if ( ! AITP_Queue::progress() && ! AITP_Queue::sync_state() ) {
			// Count the pages now, so step 3 can say what translating the whole site would take.
			AITP_Queue::sync_start();
			AITP_Queue::sync_step( 5 );
		}
		return array( 'success', __( 'Started: the site now translates with AI Translator.', 'ai-translator-for-translatepress' ) );
	}

	/** "Translate the whole site now": the backfill queue, for the whole site. */
	private static function fill() {
		if ( ! AITP_Plugin::engine_selected() || ! AITP_Settings::provider() ) {
			self::set_flash( 'error', __( 'Start using AI Translator first (step 2).', 'ai-translator-for-translatepress' ) );
			return;
		}
		if ( AITP_Spend::reached() ) {
			/* translators: %s: reason */
			self::set_flash( 'error', sprintf( __( 'Not started: %s', 'ai-translator-for-translatepress' ), self::fix_reason( 'month_cap' ) ) );
			return;
		}
		$t = AITP_Queue::loopback_test();
		if ( ! $t['ok'] ) {
			self::set_flash( 'error', __( 'Not started: the site cannot open its own pages. Pages are still translated when visitors open them. Pro tools → Backfill queue shows how to fix it.', 'ai-translator-for-translatepress' ) );
			return;
		}
		if ( ! AITP_Queue::progress() && ! AITP_Queue::sync_state() ) {
			AITP_Queue::sync_start();
			AITP_Queue::sync_step( 20 );
		}
		AITP_Queue::start();
		delete_option( 'aitp_onboarding' );
		self::set_flash( 'success', __( 'Translating the whole site in the background, page by page. You can close this page; the figures here show how far it is.', 'ai-translator-for-translatepress' ) );
	}

	/**
	 * Back to the settings before the switch.
	 *
	 * @return array{0:string,1:string} Message type (error, warning, success) and text.
	 */
	public static function switch_back() {
		$label = AITP_Switch::backup_label();
		$r     = AITP_Switch::switch_back();
		if ( $r['reason'] === 'no_backup' ) {
			return array( 'error', __( 'There is no record of the settings before the switch. Choose the translation service in TranslatePress → Automatic Translation.', 'ai-translator-for-translatepress' ) );
		}
		if ( $r['reason'] === 'plugin_off' ) {
			/* translators: %s: plugin or service name */
			return array( 'error', sprintf( __( 'Activate "%s" on the Plugins page first, then switch back. Nothing was changed.', 'ai-translator-for-translatepress' ), AITP_Switch::backup_plugin() !== '' ? AITP_Switch::backup_plugin() : $label ) );
		}
		delete_option( 'aitp_onboarding' );
		if ( $r['ok'] ) {
			/* translators: %s: service name */
			return array( 'success', sprintf( __( 'Switched back to %s. To use AI Translator again, click "Start using it".', 'ai-translator-for-translatepress' ), $label ) );
		}
		/* translators: 1: service name, 2: list of TranslatePress setting names */
		return array( 'warning', sprintf( __( 'Switched back to %1$s, but these TranslatePress settings did not come back as they were: %2$s. Look at them in TranslatePress → Automatic Translation.', 'ai-translator-for-translatepress' ), $label, implode( ', ', $r['mismatch'] ) ) );
	}

	/** AJAX of the home page: save the service, test one language. */
	public static function ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ) ), 403 );
		}
		check_ajax_referer( self::ACTION );
		AITP_Admin::owner_language();
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( $do === 'agent_step' || $do === 'agent_connect' ) {
			AITP_Admin_Agent::ajax( $do );
		}
		if ( $do === 'fix_step' ) {
			// Move the check or the repair on while the page is open, then redraw the card.
			if ( AITP_Audit::state()['status'] === 'running' ) {
				AITP_Audit::step( 15 );
			} elseif ( in_array( AITP_Fixall::stage(), array( 'trial', 'rest' ), true ) ) {
				AITP_Autofix::step( 15 );
			}
			ob_start();
			self::render_fix_card();
			wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
		}
		if ( $do === 'save' ) {
			$errors = self::save_service( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in save_service() and AITP_Settings::sanitize().
			if ( $errors ) {
				wp_send_json_error( array( 'message' => implode( ' ', $errors ) ) );
			}
			$langs = AITP_Queue::tp_languages();
			if ( ! $langs ) {
				wp_send_json_error( array( 'message' => __( 'Saved. Add a language to translate into in TranslatePress first, then test.', 'ai-translator-for-translatepress' ) ) );
			}
			$out = array();
			foreach ( array_combine( $langs, self::language_names( $langs ) ) as $code => $name ) {
				$out[] = array( 'code' => $code, 'name' => $name );
			}
			wp_send_json_success( array( 'languages' => $out ) );
		}
		if ( $do === 'test' ) {
			$lang = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : '';
			if ( ! in_array( $lang, AITP_Queue::tp_languages(), true ) ) {
				wp_send_json_error( array( 'message' => __( 'Unknown language.', 'ai-translator-for-translatepress' ) ) );
			}
			$r = AITP_Connection_Test::run( $lang, ! empty( $_POST['first'] ) );
			wp_send_json_success(
				array(
					'ok'   => $r['ok'],
					'text' => $r['ok'] ? $r['text'] : AITP_Connection_Test::problem_text( $r['problem'] ),
				)
			);
		}
		if ( $do === 'check' ) {
			$item = isset( $_POST['item'] ) ? sanitize_key( wp_unslash( $_POST['item'] ) ) : '';
			if ( ! in_array( $item, AITP_Selfcheck::items(), true ) ) {
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'ai-translator-for-translatepress' ) ) );
			}
			$r     = AITP_Selfcheck::run( $item, ! empty( $_POST['first'] ) );
			$names = self::check_names();
			wp_send_json_success( array( 'level' => $r['level'], 'html' => self::check_row( $item, $r, $names[ $item ] ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'Unknown action.', 'ai-translator-for-translatepress' ) ) );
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

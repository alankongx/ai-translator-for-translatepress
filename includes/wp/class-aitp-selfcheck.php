<?php
/**
 * Pre-launch check (0.7.0, D01) and the right-to-left fallback (E07).
 *
 * The check runs item by item (one AJAX request each, so the page never hangs) and keeps the
 * result in the option aitp_selfcheck. Red means "switching would break the site"; yellow means
 * "you may switch, but know this". It changes nothing on the site.
 *
 * What the old translation plugin still does on the pages, and whether right-to-left languages
 * keep their direction without it, is read on the site's own pages: a signed, read-only internal
 * visit (AITP_Queue::visit() with a probe), the same mechanism as the page map.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Selfcheck {

	const OPTION = 'aitp_selfcheck';

	/** Hooks. */
	public static function boot() {
		if ( is_admin() ) {
			return;
		}
		add_action( 'after_setup_theme', array( __CLASS__, 'rtl_locale' ), 1 );
		add_filter( 'trp_translated_html', array( __CLASS__, 'rtl_html' ), PHP_INT_MAX - 10, 2 );
	}

	/* -------------------------------------------------------------------------------------
	 * Right-to-left fallback (setting rtl_fallback, off by default).
	 * ----------------------------------------------------------------------------------- */

	/** @return string Language of this page view ('' unknown). */
	private static function page_language() {
		global $TRP_LANGUAGE; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		return is_string( $TRP_LANGUAGE ) ? $TRP_LANGUAGE : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	}

	/** @return bool */
	private static function fallback_on() {
		$s = AITP_Settings::get();
		return ! empty( $s['rtl_fallback'] );
	}

	/**
	 * Without the WordPress language pack, WordPress thinks every language runs left to right:
	 * tell it this one runs right to left, so a theme that follows the rules writes dir="rtl"
	 * and loads its right-to-left styles.
	 */
	public static function rtl_locale() {
		global $wp_locale, $wp_styles;
		if ( ! self::fallback_on() || ! AITP_Home_Logic::is_rtl( self::page_language() ) ) {
			return;
		}
		if ( is_object( $wp_locale ) && isset( $wp_locale->text_direction ) && $wp_locale->text_direction !== 'rtl' ) {
			$wp_locale->text_direction = 'rtl';
		}
		if ( is_object( $wp_styles ) ) {
			$wp_styles->text_direction = 'rtl';
		}
	}

	/**
	 * For themes that write the <html> tag themselves: the translated page always says dir="rtl".
	 *
	 * @param string $html Translated page.
	 * @param string $lang Language.
	 * @return string
	 */
	public static function rtl_html( $html, $lang = '' ) {
		$lang = is_string( $lang ) && $lang !== '' ? $lang : self::page_language();
		if ( ! is_string( $html ) || ! self::fallback_on() || ! AITP_Home_Logic::is_rtl( $lang ) ) {
			return $html;
		}
		return AITP_Home_Logic::html_dir( $html ) === 'rtl' ? $html : AITP_Home_Logic::force_rtl( $html );
	}

	/* -------------------------------------------------------------------------------------
	 * The old engine's plugin.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * The engine TranslatePress used before this plugin: the current one, or after the switch
	 * the one in the saved settings.
	 *
	 * @return string Engine id ('' none or this plugin's).
	 */
	public static function old_engine() {
		$mt  = get_option( 'trp_machine_translation_settings', array() );
		$eng = is_array( $mt ) && isset( $mt['translation-engine'] ) ? (string) $mt['translation-engine'] : '';
		if ( $eng === AITP_TP_ENGINE && class_exists( 'AITP_Switch' ) ) {
			$eng = AITP_Switch::backup_engine();
		}
		return $eng === AITP_TP_ENGINE ? '' : $eng;
	}

	/**
	 * Folder of the plugin that provides an engine, when it is not TranslatePress itself.
	 *
	 * @param string $engine Engine id.
	 * @return string Normalised folder with a trailing slash, or ''.
	 */
	public static function engine_dir( $engine ) {
		if ( $engine === '' || ! defined( 'WP_PLUGIN_DIR' ) ) {
			return '';
		}
		$classes = apply_filters( 'trp_automatic_translation_engines_classes', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress hook.
		$cls     = is_array( $classes ) && isset( $classes[ $engine ] ) ? (string) $classes[ $engine ] : '';
		if ( $cls === '' || ! class_exists( $cls ) ) {
			return '';
		}
		$file    = wp_normalize_path( (string) ( new ReflectionClass( $cls ) )->getFileName() );
		$plugins = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		if ( strpos( $file, $plugins ) !== 0 ) {
			return '';
		}
		if ( ( defined( 'TRP_PLUGIN_DIR' ) && strpos( $file, wp_normalize_path( TRP_PLUGIN_DIR ) ) === 0 ) || strpos( $file, wp_normalize_path( AITP_DIR ) ) === 0 ) {
			return '';
		}
		$slug = (string) strtok( substr( $file, strlen( $plugins ) ), '/' );
		return $slug !== '' && strpos( substr( $file, strlen( $plugins ) ), '/' ) !== false ? $plugins . $slug . '/' : '';
	}

	/**
	 * @param string $engine Engine id.
	 * @return string Plugin name, or ''.
	 */
	public static function engine_plugin_name( $engine ) {
		$dir = self::engine_dir( $engine );
		if ( $dir === '' ) {
			return '';
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$slug = basename( untrailingslashit( $dir ) );
		foreach ( get_plugins() as $file => $data ) {
			if ( strpos( $file, $slug . '/' ) === 0 ) {
				return (string) $data['Name'];
			}
		}
		return $slug;
	}

	/**
	 * Page hooks the old engine's plugin uses on this page (called in a signed probe visit, once
	 * every plugin has added its own). Actions that already ran (init, wp_loaded …) are left out:
	 * they set things up and are not something the page loses.
	 *
	 * @param string $engine Engine id.
	 * @param bool   $remove Also remove them (mode 2: the page as it would be without that plugin).
	 * @return array<string,int> hook => callbacks.
	 */
	public static function page_hooks( $engine, $remove ) {
		global $wp_filter;
		$dir = self::engine_dir( $engine );
		$out = array();
		if ( $dir === '' || ! is_array( $wp_filter ) ) {
			return $out;
		}
		foreach ( $wp_filter as $hook => $obj ) {
			if ( ! ( $obj instanceof WP_Hook ) || in_array( $hook, array( 'trp_machine_translation_engines', 'trp_automatic_translation_engines_classes' ), true ) || did_action( $hook ) ) {
				continue;
			}
			foreach ( $obj->callbacks as $prio => $cbs ) {
				foreach ( $cbs as $cb ) {
					$file = self::callback_file( $cb['function'] );
					if ( $file === '' || strpos( $file, $dir ) !== 0 ) {
						continue;
					}
					$out[ (string) $hook ] = ( isset( $out[ $hook ] ) ? $out[ $hook ] : 0 ) + 1;
					if ( $remove ) {
						remove_filter( $hook, $cb['function'], $prio );
					}
				}
			}
		}
		return $out;
	}

	/**
	 * @param mixed $fn Callback.
	 * @return string Normalised file it is defined in, or ''.
	 */
	private static function callback_file( $fn ) {
		try {
			if ( is_array( $fn ) && count( $fn ) === 2 ) {
				$r = new ReflectionMethod( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0], (string) $fn[1] );
			} elseif ( is_string( $fn ) && strpos( $fn, '::' ) !== false ) {
				$r = new ReflectionMethod( $fn );
			} elseif ( $fn instanceof Closure || ( is_string( $fn ) && function_exists( $fn ) ) ) {
				$r = new ReflectionFunction( $fn );
			} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
				$r = new ReflectionMethod( $fn, '__invoke' );
			} else {
				return '';
			}
			$f = $r->getFileName();
			return is_string( $f ) ? wp_normalize_path( $f ) : '';
		} catch ( ReflectionException $e ) {
			return '';
		}
	}

	/* -------------------------------------------------------------------------------------
	 * Items.
	 * ----------------------------------------------------------------------------------- */

	/** @return string[] Items to run on this site, in order. */
	public static function items() {
		$ids = array( 'tp', 'service', 'env', 'loopback', 'cron' );
		foreach ( AITP_Queue::tp_languages() as $l ) {
			if ( AITP_Home_Logic::is_rtl( $l ) ) {
				$ids[] = 'rtl';
				break;
			}
		}
		$ids[] = 'langpack';
		if ( self::engine_dir( self::old_engine() ) !== '' ) {
			$ids[] = 'old_engine';
		}
		$ids[] = 'limits';
		return $ids;
	}

	/** @return array{at:int,items:array} Last check. */
	public static function result() {
		$r = get_option( self::OPTION, array() );
		return is_array( $r ) && isset( $r['items'] ) && is_array( $r['items'] ) ? $r + array( 'at' => 0 ) : array( 'at' => 0, 'items' => array() );
	}

	/** @return bool The last check found something that must be fixed first. */
	public static function has_red() {
		return AITP_Home_Logic::check_counts( self::result()['items'] )['red'] > 0;
	}

	/**
	 * Run one item and keep its result. The first item of a run starts a fresh result.
	 *
	 * @param string $id    Item.
	 * @param bool   $first First item of this run.
	 * @return array{level:string,text:string,fix:string,fix_label:string,href:string}
	 */
	public static function run( $id, $first = false ) {
		$res = self::check( $id );
		$all = $first ? array( 'at' => time(), 'items' => array() ) : self::result();
		$all['at']          = time();
		$all['items'][ $id ] = $res;
		update_option( self::OPTION, $all, false );
		return $res;
	}

	/**
	 * @param string $level ok | warn | red.
	 * @param string $text  One sentence: what it means and what to do.
	 * @param string $fix   Home page action that solves it ('' none).
	 * @param string $label Its button.
	 * @param string $href  Or a link.
	 * @return array
	 */
	private static function item( $level, $text, $fix = '', $label = '', $href = '' ) {
		return array( 'level' => $level, 'text' => $text, 'fix' => $fix, 'fix_label' => $label, 'href' => $href );
	}

	/**
	 * @param string $id Item.
	 * @return array
	 */
	private static function check( $id ) {
		switch ( $id ) {
			case 'tp':
				if ( ! AITP_Plugin::tp_supported() ) {
					/* translators: %s: version */
					return self::item( 'red', sprintf( __( 'TranslatePress is too old: update it to %s or newer first.', 'ai-translator-for-translatepress' ), AITP_Plugin::MIN_TP ), '', __( 'Update TranslatePress', 'ai-translator-for-translatepress' ), admin_url( 'plugins.php' ) );
				}
				return self::item( 'ok', __( 'TranslatePress is new enough.', 'ai-translator-for-translatepress' ) );
			case 'service':
				return self::check_service();
			case 'env':
				if ( ! function_exists( 'mb_strlen' ) ) {
					return self::item( 'red', __( 'The server is missing the PHP "mbstring" extension, without which texts in other languages cannot be checked. Ask your web host to switch it on.', 'ai-translator-for-translatepress' ) );
				}
				if ( ! function_exists( 'curl_init' ) ) {
					return self::item( 'warn', __( 'The server has no PHP "curl" extension, so requests go out one at a time and translating is slower. Your web host can switch it on.', 'ai-translator-for-translatepress' ) );
				}
				return self::item( 'ok', __( 'The server has what is needed.', 'ai-translator-for-translatepress' ) );
			case 'loopback':
				$t = AITP_Queue::loopback_test();
				if ( ! $t['ok'] ) {
					return self::item( 'warn', __( 'The site cannot open its own pages, so "Translate the whole site now" will not work. Pages are still translated when visitors open them.', 'ai-translator-for-translatepress' ), '', __( 'See how to fix it', 'ai-translator-for-translatepress' ), AITP_Admin::url( 'queue' ) );
				}
				return self::item( 'ok', __( 'The site can open its own pages.', 'ai-translator-for-translatepress' ) );
			case 'cron':
				if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
					return self::item( 'warn', __( 'WordPress\' own scheduler is switched off on this site. Unless the server runs it instead, translating the whole site and fixing old translations will not move on by themselves.', 'ai-translator-for-translatepress' ) );
				}
				$next = wp_next_scheduled( 'aitp_daily' );
				if ( $next && $next < time() - HOUR_IN_SECONDS ) {
					return self::item( 'warn', __( 'Background tasks are running late: the site has few visitors or its scheduler is blocked. Translating the whole site may move on slowly.', 'ai-translator-for-translatepress' ) );
				}
				if ( ! $next ) {
					return self::item( 'warn', __( 'Background tasks are not scheduled yet. Open this page again in a minute; if this stays, the site\'s scheduler is blocked.', 'ai-translator-for-translatepress' ) );
				}
				/* translators: %s: date and time */
				return self::item( 'ok', sprintf( __( 'Background tasks are scheduled; the next one is at %s.', 'ai-translator-for-translatepress' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next ) ) );
			case 'rtl':
				return self::check_rtl();
			case 'langpack':
				return self::check_langpack();
			case 'old_engine':
				return self::check_old_engine();
			case 'limits':
				$limit = AITP_TP_Quota::limit();
				if ( $limit > 0 ) {
					/* translators: %s: number of characters */
					return self::item( 'ok', sprintf( __( 'TranslatePress translates up to about %s characters a day; past that it stops for the day and goes on the next day.', 'ai-translator-for-translatepress' ), number_format_i18n( $limit ) ), '', __( 'Change the daily limit', 'ai-translator-for-translatepress' ), AITP_Admin_Home::tp_mt_url() );
				}
				return self::item( 'ok', __( 'TranslatePress has no daily limit set.', 'ai-translator-for-translatepress' ) );
		}
		return self::item( 'ok', '' );
	}

	/** @return array */
	private static function check_service() {
		$st    = AITP_Connection_Test::state();
		$again = AITP_Admin_Home::url( array( 'edit' => 'service' ) ) . '#aitp-service';
		if ( ! $st['passed'] ) {
			return self::item( 'red', __( 'The AI service has not passed the test yet. Do step 1 first.', 'ai-translator-for-translatepress' ), '', __( 'Test again', 'ai-translator-for-translatepress' ), $again );
		}
		if ( $st['failed'] ) {
			/* translators: %s: languages */
			return self::item( 'warn', sprintf( __( 'These languages did not translate in the test: %s. The others work.', 'ai-translator-for-translatepress' ), implode( __( ', ', 'ai-translator-for-translatepress' ), AITP_Admin_Home::language_names( $st['failed'] ) ) ), '', __( 'Test again', 'ai-translator-for-translatepress' ), $again );
		}
		if ( $st['untested'] ) {
			/* translators: %s: languages */
			return self::item( 'warn', sprintf( __( 'These languages were added after the test and were not tried yet: %s.', 'ai-translator-for-translatepress' ), implode( __( ', ', 'ai-translator-for-translatepress' ), AITP_Admin_Home::language_names( $st['untested'] ) ) ), '', __( 'Test again', 'ai-translator-for-translatepress' ), $again );
		}
		return self::item( 'ok', __( 'The AI service works for every language.', 'ai-translator-for-translatepress' ) );
	}

	/** @return array */
	private static function check_rtl() {
		$old   = self::old_engine();
		$has   = self::engine_dir( $old ) !== '';
		$bad   = array( 'ltr_now' => array(), 'ltr_after' => array(), 'unknown' => array() );
		foreach ( AITP_Queue::published_languages() as $l ) {
			if ( ! AITP_Home_Logic::is_rtl( $l ) ) {
				continue;
			}
			$url     = AITP_Queue::translated_url( home_url( '/' ), $l );
			$now     = AITP_Queue::visit( $url, $l, 10, array( 'mode' => 1, 'old' => $old ) );
			$without = $has ? AITP_Queue::visit( $url, $l, 10, array( 'mode' => 2, 'old' => $old ) ) : null;
			$v       = AITP_Home_Logic::rtl_verdict( AITP_Home_Logic::html_dir( $now['html'] ), $without ? AITP_Home_Logic::html_dir( $without['html'] ) : '' );
			if ( $v !== 'ok' ) {
				$bad[ $v ][] = $l;
			}
		}
		$sep = __( ', ', 'ai-translator-for-translatepress' );
		$fix = self::fallback_on() ? '' : 'rtl_on';
		$btn = __( 'Switch on the right-to-left fix', 'ai-translator-for-translatepress' );
		if ( $bad['ltr_now'] ) {
			/* translators: %s: languages */
			return self::item( 'warn', sprintf( __( 'Pages in %s are shown left to right now, which is wrong for this language. The fix makes them right to left.', 'ai-translator-for-translatepress' ), implode( $sep, AITP_Admin_Home::language_names( $bad['ltr_now'] ) ) ), $fix, $btn );
		}
		if ( $bad['ltr_after'] ) {
			/* translators: 1: languages, 2: plugin name */
			return self::item( 'warn', sprintf( __( 'Pages in %1$s are right to left now only because of "%2$s". If you deactivate that plugin they turn left to right, unless the fix is on.', 'ai-translator-for-translatepress' ), implode( $sep, AITP_Admin_Home::language_names( $bad['ltr_after'] ) ), self::engine_plugin_name( $old ) ), $fix, $btn );
		}
		if ( $bad['unknown'] ) {
			return self::item( 'warn', __( 'The direction of right-to-left pages could not be checked, because the site cannot open its own pages.', 'ai-translator-for-translatepress' ) );
		}
		return self::item( 'ok', __( 'Right-to-left languages are shown right to left.', 'ai-translator-for-translatepress' ) );
	}

	/** @return array */
	private static function check_langpack() {
		$have    = function_exists( 'get_available_languages' ) ? get_available_languages() : array();
		$missing = array();
		foreach ( AITP_Queue::tp_languages() as $l ) {
			$base = (string) strtok( $l, '_' );
			if ( $l === 'en_US' || in_array( $l, $have, true ) || ( $base !== $l && in_array( $base, $have, true ) ) || ( $base === $l && preg_grep( '~^' . preg_quote( $l, '~' ) . '(_|$)~', $have ) ) ) {
				continue;
			}
			$missing[] = $l;
		}
		if ( $missing ) {
			/* translators: %s: languages */
			return self::item( 'warn', sprintf( __( 'WordPress\' own words (dates, some buttons) are not translated for: %s, because its language files are not installed. Pick the language once under Settings → General → Site Language and save (WordPress downloads it), then set your language back.', 'ai-translator-for-translatepress' ), implode( __( ', ', 'ai-translator-for-translatepress' ), AITP_Admin_Home::language_names( $missing ) ) ), '', __( 'Open Settings → General', 'ai-translator-for-translatepress' ), admin_url( 'options-general.php' ) );
		}
		return self::item( 'ok', __( 'WordPress\' language files are installed for every language.', 'ai-translator-for-translatepress' ) );
	}

	/** @return array */
	private static function check_old_engine() {
		$old  = self::old_engine();
		$name = self::engine_plugin_name( $old );
		$url  = AITP_Queue::translated_url( home_url( '/' ), (string) current( AITP_Queue::published_languages() ) );
		$v    = AITP_Queue::published_languages() ? AITP_Queue::visit( $url, (string) current( AITP_Queue::published_languages() ), 10, array( 'mode' => 1, 'old' => $old ) ) : array( 'report' => false, 'hooks' => array() );
		$kind = array();
		foreach ( (array) $v['hooks'] as $hook => $n ) {
			$k          = AITP_Home_Logic::hook_kind( $hook );
			$kind[ $k ] = ( isset( $kind[ $k ] ) ? $kind[ $k ] : 0 ) + (int) $n;
		}
		$labels = array(
			'page_code'       => __( 'adds code to the pages (styles or scripts)', 'ai-translator-for-translatepress' ),
			'translated_page' => __( 'changes translated pages (perhaps the text direction or language marks)', 'ai-translator-for-translatepress' ),
			'content'         => __( 'changes how texts are shown', 'ai-translator-for-translatepress' ),
			'mail'            => __( 'catches or changes e-mails the site sends', 'ai-translator-for-translatepress' ),
			'other'           => __( 'does other things', 'ai-translator-for-translatepress' ),
		);
		$does = array();
		foreach ( $labels as $k => $l ) {
			if ( ! empty( $kind[ $k ] ) ) {
				$does[] = $l;
			}
		}
		if ( ! $v['report'] ) {
			/* translators: %s: plugin name */
			return self::item( 'warn', sprintf( __( 'Could not check what "%s" still does on your pages, because the site cannot open its own pages. Look before deactivating it.', 'ai-translator-for-translatepress' ), $name ) );
		}
		if ( ! $does ) {
			/* translators: %s: plugin name */
			return self::item( 'ok', sprintf( __( '"%s" does nothing else on your pages; it can be deactivated after the switch.', 'ai-translator-for-translatepress' ), $name ) );
		}
		/* translators: 1: plugin name, 2: list of what it does */
		return self::item( 'warn', sprintf( __( 'Besides translating, "%1$s" still %2$s. That stops when you deactivate it; this plugin does not deactivate it for you.', 'ai-translator-for-translatepress' ), $name, implode( __( '; ', 'ai-translator-for-translatepress' ), $does ) ) );
	}
}

<?php
/**
 * Multilingual sitemap sync: the switch. Decides whether this plugin handles the sitemap
 * on this site, and is the one way in for recording accepted changes.
 *
 * Exactly one of these holds per request (AITP_Sitemap_Logic::decide()):
 *   off        switched off (constant AITP_SITEMAP_OFF, or on the Sitemap sync screen)
 *   standalone the stand-alone plugin "Alan Multilingual Sitemap Sync" is active: it handles
 *              the sitemap, nothing here hooks in or writes
 *   missing    Yoast SEO, TranslatePress, its add-on SEO Pack, the DOM extension or 64-bit
 *              PHP is missing: nothing is created or hooked
 *   newer      the tables were written by a newer version of the stand-alone plugin
 *   upgrade    tables of the stand-alone plugin 1.0.x: one column to add, on request
 *   failed     the tables could not be created
 *   install    no tables yet (created by ensure(), then "ready")
 *   ready      this plugin handles the sitemap: observe or sync, as the tables say
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Sitemap {

	const OPTION  = 'aitp_sitemap';
	const SOURCES = 'aitp_sitemap_sources';

	/** Main file of the stand-alone plugin. */
	const STANDALONE_FILE = 'alan-multilingual-sitemap-sync.php';

	/** @var string|null State of this request (see the file comment). */
	private static $state = null;

	/** @var AITP_Sitemap_Store|null */
	private static $store = null;

	/** Register hooks. */
	public static function boot() {
		// After every plugin is loaded (the stand-alone plugin registers at 30).
		add_action( 'plugins_loaded', array( __CLASS__, 'hook' ), 31 );
		add_action( 'admin_init', array( __CLASS__, 'ensure' ) );
		add_action( 'aitp_daily', array( __CLASS__, 'ensure' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'plugins_loaded', array( __CLASS__, 'ensure' ), 32 );
		}
	}

	/** @return array Settings with defaults. */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'off'           => ! empty( $s['off'] ),
			'auto'          => ! isset( $s['auto'] ) || ! empty( $s['auto'] ),  // Record repaired pages by itself.
			'install_error' => isset( $s['install_error'] ) ? (string) $s['install_error'] : '',
			'purge'         => ! empty( $s['purge'] ),                           // Drop the tables on uninstall.
			'origin'        => isset( $s['origin'] ) ? (string) $s['origin'] : '', // own | standalone ('' = not handled yet).
			'taken'         => isset( $s['taken'] ) ? (int) $s['taken'] : 0,     // When the stand-alone plugin's data was taken over.
		);
	}

	/** @param array $change Settings to change. */
	public static function save_settings( array $change ) {
		update_option( self::OPTION, array_merge( self::settings(), $change ), true );
		self::$state = null;
	}

	/** @return bool Whether the stand-alone plugin is running in this request. */
	public static function standalone_active() {
		return class_exists( 'Alan\\MLSync\\Bridge', false ) || class_exists( 'Alan\\MLSync\\Store', false );
	}

	/**
	 * @param bool $thorough Also look for a copy in a folder with another name.
	 * @return bool Whether the stand-alone plugin's files are on this site.
	 */
	public static function standalone_installed( $thorough = false ) {
		if ( self::standalone_active() ) {
			return true;
		}
		$dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '';
		if ( $dir === '' ) {
			return false;
		}
		if ( file_exists( $dir . '/alan-multilingual-sitemap-sync/' . self::STANDALONE_FILE ) ) {
			return true;
		}
		return $thorough && (bool) glob( $dir . '/*/' . self::STANDALONE_FILE );
	}

	/** @return string[] What is missing: yoast, translatepress, seopack, dom, php64. */
	public static function missing() {
		$m = array();
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			$m[] = 'yoast';
		}
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			$m[] = 'translatepress';
		}
		if ( ! self::seo_pack() ) {
			$m[] = 'seopack';
		}
		if ( ! class_exists( 'DOMDocument' ) ) {
			$m[] = 'dom';
		}
		if ( PHP_INT_SIZE < 8 ) {
			$m[] = 'php64';
		}
		return $m;
	}

	/**
	 * Whether the TranslatePress add-on SEO Pack is on. It is part of the paid TranslatePress
	 * versions, is loaded only when switched on in TranslatePress (Addons), and is what puts
	 * the translated addresses into the Yoast sitemap. Its loader runs on plugins_loaded at
	 * priority 0, before hook() (31).
	 *
	 * @return bool
	 */
	public static function seo_pack() {
		return class_exists( 'TRP_IN_Seo_Pack', false ) || function_exists( 'trp_in_sp_run' );
	}

	/** @return string off | standalone | missing | newer | upgrade | failed | install | ready */
	public static function state() {
		if ( self::$state === null ) {
			$s    = self::settings();
			$off  = $s['off'] || ( defined( 'AITP_SITEMAP_OFF' ) && AITP_SITEMAP_OFF );
			$deps = $off || self::standalone_active() ? array() : self::missing();
			// The option is read only when everything else allows the sync (it is not autoloaded).
			$schema      = $off || self::standalone_active() || $deps ? '' : (string) get_option( 'amss_schema', '' );
			self::$state = AITP_Sitemap_Logic::decide(
				array(
					'off'           => $off,
					'standalone'    => self::standalone_active(),
					'missing'       => $deps,
					'schema'        => $schema,
					'install_error' => $s['install_error'],
				)
			);
		}
		return self::$state;
	}

	/** @return bool Whether this plugin handles the sitemap on this site now. */
	public static function owner() {
		return self::state() === 'ready';
	}

	/** @return AITP_Sitemap_Store */
	public static function store() {
		if ( self::$store === null ) {
			self::$store = new AITP_Sitemap_Store();
		}
		return self::$store;
	}

	/**
	 * Hook into the sitemap when nothing rules it out. Cheap: the tables are looked at only
	 * when a sitemap is built (the bridge asks owner() then).
	 */
	public static function hook() {
		$s = self::settings();
		if ( $s['off'] || ( defined( 'AITP_SITEMAP_OFF' ) && AITP_SITEMAP_OFF ) || self::standalone_active() || self::missing() ) {
			return;
		}
		( new AITP_Sitemap_Bridge( self::store() ) )->register();
		// The function other code calls to record accepted changes: the stand-alone plugin
		// declares it too, so it is left alone while that plugin's files are on the site
		// (activating it later must not fail on a duplicate function).
		if ( ! function_exists( 'amss_record_verified_changes' ) && ! self::standalone_installed( is_admin() ) ) {
			require_once AITP_DIR . 'includes/wp/aitp-sitemap-compat.php';
		}
		// The old command "wp amss" declares nothing of the stand-alone plugin, so it stays
		// while that plugin is installed but not active (active, it is returned above).
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) && class_exists( 'AITP_CLI_Amss' ) ) {
			WP_CLI::add_command( 'amss', 'AITP_CLI_Amss' );
		}
	}

	/**
	 * Create the tables where they are missing, and note a take-over. Runs in the admin,
	 * in WP-Cron and in WP-CLI, never in a visitor's request.
	 *
	 * @param bool $retry Try again after a failure.
	 * @return string State afterwards.
	 */
	public static function ensure( $retry = false ) {
		$state = self::state();
		if ( $state === 'failed' && $retry === true ) {
			self::save_settings( array( 'install_error' => '' ) );
			$state = self::state();
		}
		if ( $state === 'install' ) {
			try {
				self::store()->install();
				self::save_settings( array( 'install_error' => '', 'origin' => 'own' ) );
				self::log( 'notice', 'sitemap_install', array() );
			} catch ( Throwable $e ) {
				self::save_settings( array( 'install_error' => $e instanceof AITP_Sitemap_Failure ? $e->reason : 'db_write' ) );
				self::log( 'error', 'sitemap_install', array( 'error' => $e->getMessage() ) );
			}
			$state = self::state();
		}
		if ( $state === 'ready' && self::settings()['origin'] === '' ) {
			// Tables that were there before this plugin created any: the stand-alone plugin's.
			self::save_settings( array( 'origin' => 'standalone', 'taken' => time() ) );
			self::log( 'notice', 'sitemap_takeover', array() );
		}
		return self::state();
	}

	/**
	 * Add the column the tables of the stand-alone plugin 1.0.x lack (after a copy of the table).
	 *
	 * @return true|WP_Error
	 */
	public static function upgrade() {
		if ( self::state() !== 'upgrade' ) {
			return new WP_Error( 'aitp_sitemap_inactive', self::explain( 'inactive' ) );
		}
		try {
			self::store()->upgrade( true );
		} catch ( Throwable $e ) {
			self::log( 'error', 'sitemap_upgrade', array( 'error' => $e->getMessage() ) );
			return new WP_Error( 'aitp_sitemap_failed', self::explain( 'upgrade_failed' ) );
		}
		self::$state = null;
		self::ensure();
		return true;
	}

	/**
	 * Record accepted changes (or only check them).
	 *
	 * @param array       $rows    Rows keyed by the template columns, or with before_text / after_text.
	 * @param string      $source  Where they come from: manual, csv, cli, api, auto:<repair batch>.
	 * @param bool        $dry_run Only check.
	 * @param string|null $token   Token of the confirmed preview.
	 * @return array|WP_Error record(): batch, saved, repeat, older, effective; dry run: add, repeat, older, effective, token.
	 */
	public static function record( array $rows, $source = 'api', $dry_run = false, $token = null ) {
		if ( ! self::owner() ) {
			return new WP_Error( 'aitp_sitemap_inactive', self::explain( 'inactive' ) );
		}
		try {
			foreach ( $rows as $i => $row ) {
				if ( is_array( $row ) && ( isset( $row['before_text'] ) || isset( $row['after_text'] ) ) ) {
					$rows[ $i ] = AITP_Sitemap_Logic::from_text( $row );
				}
			}
			if ( $dry_run ) {
				return self::store()->review( $rows );
			}
			$out = self::store()->record( $rows, $token );
			if ( $out['batch'] !== '' ) {
				self::remember_source( $out['batch'], $source );
			}
			self::log( 'notice', 'sitemap_record', array( 'source' => (string) $source ) + $out );
			return $out;
		} catch ( AITP_Sitemap_Error $e ) {
			return new WP_Error( 'aitp_sitemap_invalid', self::explain( $e->reason, $e->row_line, $e->detail ), array( 'reason' => $e->reason, 'line' => $e->row_line ) );
		} catch ( AITP_Sitemap_Failure $e ) {
			self::log( 'error', 'sitemap_record', array( 'error' => $e->reason ) );
			return new WP_Error( 'aitp_sitemap_failed', self::explain( $e->reason ), array( 'reason' => $e->reason ) );
		} catch ( Throwable $e ) {
			self::log( 'error', 'sitemap_record', array( 'error' => get_class( $e ) ) );
			return new WP_Error( 'aitp_sitemap_failed', self::explain( 'db_write' ), array( 'reason' => 'db_write' ) );
		}
	}

	/**
	 * Take back one batch of records.
	 *
	 * @param string $batch Batch id.
	 * @return int|WP_Error Records taken back.
	 */
	public static function undo( $batch ) {
		if ( ! self::owner() ) {
			return new WP_Error( 'aitp_sitemap_inactive', self::explain( 'inactive' ) );
		}
		try {
			$n = self::store()->undo( (string) $batch );
			self::log( 'notice', 'sitemap_undo', array( 'batch' => (string) $batch, 'n' => $n ) );
			return $n;
		} catch ( AITP_Sitemap_Error $e ) {
			return new WP_Error( 'aitp_sitemap_invalid', self::explain( $e->reason ), array( 'reason' => $e->reason ) );
		} catch ( Throwable $e ) {
			self::log( 'error', 'sitemap_undo', array( 'error' => $e->getMessage() ) );
			return new WP_Error( 'aitp_sitemap_failed', self::explain( 'db_write' ), array( 'reason' => 'db_write' ) );
		}
	}

	/**
	 * Switch between observing and syncing dates.
	 *
	 * @param bool $on Sync.
	 * @return true|WP_Error
	 */
	public static function set_mode( $on ) {
		if ( ! self::owner() ) {
			return new WP_Error( 'aitp_sitemap_inactive', self::explain( 'inactive' ) );
		}
		try {
			self::store()->mode( (bool) $on );
			self::log( 'notice', 'sitemap_mode', array( 'sync' => $on ? 1 : 0 ) );
			return true;
		} catch ( Throwable $e ) {
			self::log( 'error', 'sitemap_mode', array( 'error' => $e->getMessage() ) );
			return new WP_Error( 'aitp_sitemap_failed', self::explain( 'db_write' ) );
		}
	}

	/**
	 * @param string $batch  Batch id.
	 * @param string $source Source.
	 */
	private static function remember_source( $batch, $source ) {
		$all = get_option( self::SOURCES, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) $batch ] = substr( (string) $source, 0, 40 );
		if ( count( $all ) > 500 ) {
			$all = array_slice( $all, -500, null, true );
		}
		update_option( self::SOURCES, $all, false );
	}

	/** @return array<string,string> Batch id => source, for the batches recorded through this plugin. */
	public static function sources() {
		$all = get_option( self::SOURCES, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Write to the plugin's log. Problems while a sitemap is built are logged at most once
	 * in ten minutes (crawlers ask for sitemaps often).
	 *
	 * @param string $level Level.
	 * @param string $event Event.
	 * @param array  $data  Data.
	 */
	public static function log( $level, $event, array $data ) {
		try {
			if ( $event === 'sitemap_bridge' ) {
				if ( get_transient( 'aitp_sm_err' ) ) {
					return;
				}
				set_transient( 'aitp_sm_err', 1, 600 );
			}
			( new AITP_WP_Log() )->log( $level, $event, $data );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- logging must never break a request.
		}
	}

	/**
	 * A reason code in words.
	 *
	 * @param string $reason Reason code.
	 * @param int    $line   Line of the import.
	 * @param string $detail Detail.
	 * @return string
	 */
	public static function explain( $reason, $line = 0, $detail = '' ) {
		$line = (int) $line;
		switch ( $reason ) {
			case 'csv_unreadable':
				return __( 'The CSV file could not be read.', 'ai-translator-for-translatepress' );
			case 'csv_empty':
				return __( 'The file is empty. Choose a CSV file with the header of the template.', 'ai-translator-for-translatepress' );
			case 'csv_header':
				return __( 'The header of the CSV does not match the template.', 'ai-translator-for-translatepress' );
			case 'csv_columns':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: wrong number of columns.', 'ai-translator-for-translatepress' ), $line );
			case 'csv_too_many':
				return __( 'At most 1,000 rows per import. Split the file.', 'ai-translator-for-translatepress' );
			case 'batch_size':
				return __( 'A batch needs 1 to 1,000 records.', 'ai-translator-for-translatepress' );
			case 'row_format':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: this is not a record.', 'ai-translator-for-translatepress' ), $line );
			case 'row_field':
				/* translators: 1: line number, 2: column name */
				return sprintf( __( 'Line %1$d: the column "%2$s" is missing.', 'ai-translator-for-translatepress' ), $line, $detail );
			case 'row_url':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: the address or the language is not valid.', 'ai-translator-for-translatepress' ), $line );
			case 'row_evidence':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: a review reference and the confirmation YES are needed.', 'ai-translator-for-translatepress' ), $line );
			case 'row_hash':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: a text fingerprint is not valid.', 'ai-translator-for-translatepress' ), $line );
			case 'row_same':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: the text before and after is the same once punctuation and spaces are left out. There is nothing to record.', 'ai-translator-for-translatepress' ), $line );
			case 'row_time':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: give a UTC day (YYYY-MM-DD) or a full time with a time zone, not later than now.', 'ai-translator-for-translatepress' ), $line );
			case 'row_duplicate':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: this address is in the batch twice. Keep its latest accepted change.', 'ai-translator-for-translatepress' ), $line );
			case 'no_route':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: this address in this language is not among the translated addresses found in the sitemaps. Read the sitemaps again, or check the address and the language.', 'ai-translator-for-translatepress' ), $line );
			case 'same_day':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: another text is already recorded for this address on the same UTC day, and at least one of the two is known to the day only, so their order cannot be told. Check which came last.', 'ai-translator-for-translatepress' ), $line );
			case 'same_time':
				/* translators: %d: line number */
				return sprintf( __( 'Line %d: a record with the same time but another text already exists.', 'ai-translator-for-translatepress' ), $line );
			case 'bad_batch':
				return __( 'This is not a batch id.', 'ai-translator-for-translatepress' );
			case 'nothing_to_undo':
				return __( 'Nothing to take back: the batch does not exist, or was taken back already.', 'ai-translator-for-translatepress' );
			case 'plan_changed':
				return __( 'The data changed after the preview. Preview again.', 'ai-translator-for-translatepress' );
			case 'need_innodb':
				return __( 'The sitemap tables need the InnoDB storage engine and the right to create tables.', 'ai-translator-for-translatepress' );
			case 'upgrade_failed':
				return __( 'The sitemap table could not be upgraded. Check the database permissions.', 'ai-translator-for-translatepress' );
			case 'no_control':
				return __( 'The settings row of the sitemap tables is missing.', 'ai-translator-for-translatepress' );
			case 'db_read':
				return __( 'The sitemap tables could not be read. Check the database.', 'ai-translator-for-translatepress' );
			case 'inactive':
				return __( 'Sitemap sync is not running on this site.', 'ai-translator-for-translatepress' );
			default:
				return __( 'The sitemap records could not be saved. Check the database.', 'ai-translator-for-translatepress' );
		}
	}
}

/**
 * Record accepted translation changes for the multilingual sitemap. For trusted code on the
 * server only: call it after the new translation is saved and checked as a visitor sees it.
 *
 * Each row: url (translated address as in the sitemap), language, effective_at (UTC day
 * "YYYY-MM-DD" or a full time with a time zone), evidence (a reference), verified "YES",
 * and either before_sha256 + after_sha256 or before_text + after_text (visible text; only
 * its fingerprint is kept).
 *
 * @param array $rows    Rows.
 * @param bool  $dry_run Only check.
 * @return array|WP_Error
 */
function aitp_sitemap_record( array $rows, $dry_run = false ) {
	return AITP_Sitemap::record( $rows, 'api', (bool) $dry_run );
}

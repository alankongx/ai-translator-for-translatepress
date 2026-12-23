<?php
/**
 * Admin tab "Sitemap sync".
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Admin_Sitemap {

	/** Largest CSV accepted (bytes). */
	const MAX_CSV = 2097152;

	/** Seconds a preview waits for its confirmation. */
	const PLAN_TTL = 900;

	/** Hooks. */
	public static function boot() {
		add_action( 'admin_post_aitp_sitemap', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_aitp_sitemap_download', array( __CLASS__, 'download' ) );
		add_action( 'wp_ajax_aitp_sitemap_read', array( __CLASS__, 'ajax_read' ) );
		add_action( 'admin_page_access_denied', array( __CLASS__, 'old_address' ) );
		add_action( 'wp_admin_page_not_found', array( __CLASS__, 'old_address' ) ); // WordPress 7.2: a page that does not exist gets here instead.
	}

	/**
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return AITP_Admin::url( 'sitemap', $args );
	}

	/**
	 * The screen of the stand-alone plugin (Tools → …) leads here once that plugin is off.
	 */
	public static function old_address() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect only.
		if ( isset( $_GET['page'] ) && $_GET['page'] === 'alan-ml-sync' && current_user_can( 'manage_options' ) && ! AITP_Sitemap::standalone_active() ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/**
	 * @param int $ts Unix time.
	 * @return string "2026-12-19 08:30 UTC (16:30 site time)", or a dash.
	 */
	private static function when( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return '—';
		}
		/* translators: 1: date and time in UTC, 2: the same moment in the site's time zone */
		return sprintf( __( '%1$s UTC (%2$s site time)', 'ai-translator-for-translatepress' ), gmdate( 'Y-m-d H:i', $ts ), wp_date( 'Y-m-d H:i', $ts ) );
	}

	/**
	 * @param string $do    Operation.
	 * @param array  $extra Hidden fields.
	 * @param string $attr  More attributes of the form (fixed strings only).
	 */
	private static function form_open( $do, array $extra = array(), $attr = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attr . '><input type="hidden" name="action" value="aitp_sitemap"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings from this class.
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		AITP_Admin::nonce_field( 'aitp_sitemap' );
	}

	/**
	 * @param string $source Stored source of a batch.
	 * @param string $evidence One reference of the batch.
	 * @return string HTML.
	 */
	private static function source_label( $source, $evidence ) {
		$repair = strpos( $source, 'auto:' ) === 0 ? (int) substr( $source, 5 ) : AITP_Sitemap_Feed_Logic::batch_of( $evidence );
		if ( $repair ) {
			/* translators: %s: number of the repair batch */
			return '<a href="' . esc_url( AITP_Admin::url( 'audit' ) . '#aitp-repairs' ) . '">' . esc_html( sprintf( __( 'automatic · repair #%s', 'ai-translator-for-translatepress' ), $repair ) ) . '</a>';
		}
		$map = array(
			'manual' => __( 'entered by hand', 'ai-translator-for-translatepress' ),
			'csv'    => __( 'CSV import', 'ai-translator-for-translatepress' ),
			'cli'    => __( 'command line', 'ai-translator-for-translatepress' ),
			'api'    => __( 'other code (function call)', 'ai-translator-for-translatepress' ),
		);
		return esc_html( isset( $map[ $source ] ) ? $map[ $source ] : __( 'recorded earlier or elsewhere', 'ai-translator-for-translatepress' ) );
	}

	/* -------------------------------------------------------------------------------------
	 * Render.
	 * ----------------------------------------------------------------------------------- */

	/** Render the tab. */
	public static function render() {
		$state = AITP_Sitemap::state();
		echo '<div class="aitp-sm">';
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'Search engines read the date of each address in the XML sitemap. When a translation is corrected, the page itself has not been edited, so that date stays old. Sitemap sync sets the date of a translated address to the moment its corrected translation was checked – only for addresses with such a record, and only when you switch it on. The addresses themselves (translated slugs) stay TranslatePress\' job.', 'ai-translator-for-translatepress' ) . '</p>';
		if ( $state === 'ready' ) {
			self::render_ready();
		} elseif ( $state === 'standalone' ) {
			self::render_standalone();
		} else {
			self::render_inactive( $state );
		}
		echo '</div>';
	}

	/**
	 * @param string $color ok | watch | off | warn.
	 * @param string $title Status in words.
	 * @param string $text  One line below.
	 */
	private static function status_card_open( $color, $title, $text ) {
		echo '<div class="aitp-sm-card aitp-sm-' . esc_attr( $color ) . '"><p class="aitp-sm-status"><span class="aitp-sm-dot" aria-hidden="true"></span> ' . esc_html( $title ) . '</p>';
		if ( $text !== '' ) {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
	}

	/** @param string $state State other than ready / standalone. */
	private static function render_inactive( $state ) {
		if ( $state === 'off' ) {
			self::status_card_open( 'off', __( 'Switched off', 'ai-translator-for-translatepress' ), __( 'Sitemap sync does nothing on this site: the sitemap is not looked at and not changed. The records are kept. Translation is not affected.', 'ai-translator-for-translatepress' ) );
			if ( defined( 'AITP_SITEMAP_OFF' ) && AITP_SITEMAP_OFF ) {
				echo '<p>' . esc_html__( 'It is switched off in wp-config.php (AITP_SITEMAP_OFF). Remove that line to use it.', 'ai-translator-for-translatepress' ) . '</p>';
			} else {
				self::form_open( 'enable' );
				echo '<p><button class="button button-primary">' . esc_html__( 'Switch on again (observe mode)', 'ai-translator-for-translatepress' ) . '</button></p></form>';
			}
			echo '</div>';
			return;
		}
		if ( $state === 'missing' ) {
			$missing = AITP_Sitemap::missing();
			self::status_card_open( 'off', __( 'Not in use: something it needs is missing', 'ai-translator-for-translatepress' ), __( 'Nothing to do if you do not need it. Translation is not affected. Once everything below is there, this screen works by itself.', 'ai-translator-for-translatepress' ) );
			$need = array(
				'yoast'          => __( 'Yoast SEO, active (it writes the XML sitemap)', 'ai-translator-for-translatepress' ),
				'translatepress' => __( 'TranslatePress, active', 'ai-translator-for-translatepress' ),
				'seopack'        => __( 'The TranslatePress add-on "SEO Pack", on (TranslatePress settings, Addons; it adds the translated addresses to the sitemap)', 'ai-translator-for-translatepress' ),
				'dom'            => __( 'The PHP extension "dom" (ask the host)', 'ai-translator-for-translatepress' ),
				'php64'          => __( '64-bit PHP (ask the host)', 'ai-translator-for-translatepress' ),
			);
			echo '<ul class="aitp-sm-need">';
			foreach ( $need as $k => $label ) {
				$gone = in_array( $k, $missing, true );
				echo '<li>' . ( $gone ? '<strong>' : '' ) . esc_html( ( $gone ? __( 'Missing', 'ai-translator-for-translatepress' ) : __( 'OK', 'ai-translator-for-translatepress' ) ) . ' — ' . $label ) . ( $gone ? '</strong>' : '' ) . '</li>';
			}
			echo '</ul></div>';
			return;
		}
		if ( $state === 'upgrade' ) {
			self::status_card_open( 'warn', __( 'Waiting: data from an older version of the stand-alone plugin', 'ai-translator-for-translatepress' ), __( 'The records on this site were written by "Alan Multilingual Sitemap Sync" 1.0. One column has to be added to one table before they can be used here. The table is copied first (amss_events_bak1); nothing is removed. Until then sitemap sync does nothing.', 'ai-translator-for-translatepress' ) );
			self::form_open( 'upgrade' );
			echo '<p><button class="button button-primary">' . esc_html__( 'Back up and upgrade', 'ai-translator-for-translatepress' ) . '</button></p></form></div>';
			return;
		}
		if ( $state === 'newer' ) {
			self::status_card_open( 'warn', __( 'Not in use: the sitemap records were written by a newer version', 'ai-translator-for-translatepress' ), __( 'This version does not know their format and leaves them alone. Update this plugin, or keep using the stand-alone sitemap plugin.', 'ai-translator-for-translatepress' ) );
			echo '</div>';
			return;
		}
		$s = AITP_Sitemap::settings();
		self::status_card_open( 'warn', __( 'Not in use: its tables could not be created', 'ai-translator-for-translatepress' ), AITP_Sitemap::explain( $s['install_error'] !== '' ? $s['install_error'] : 'need_innodb' ) . ' ' . __( 'Translation is not affected.', 'ai-translator-for-translatepress' ) );
		self::form_open( 'retry_install' );
		echo '<p><button class="button">' . esc_html__( 'Try again', 'ai-translator-for-translatepress' ) . '</button></p></form></div>';
	}

	/** The stand-alone plugin is active: read only. */
	private static function render_standalone() {
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'The stand-alone plugin "Alan Multilingual Sitemap Sync" is active and handles the sitemap. This screen is read-only.', 'ai-translator-for-translatepress' ) . '</strong> ' . esc_html__( 'Both use the same records. To manage them here, deactivate the stand-alone plugin (nothing is lost: this plugin takes its data over as it is, in the same mode), then open this screen again.', 'ai-translator-for-translatepress' ) . ' <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Open the plugins screen', 'ai-translator-for-translatepress' ) . '</a></p></div>';
		if ( (string) get_option( 'amss_schema', '' ) !== AITP_Sitemap_Store::SCHEMA ) {
			return;
		}
		try {
			$store = AITP_Sitemap::store();
			self::status_card_open( $store->active() ? 'ok' : 'watch', $store->active() ? __( 'Dates are synced (by the stand-alone plugin)', 'ai-translator-for-translatepress' ) : __( 'Observing (by the stand-alone plugin)', 'ai-translator-for-translatepress' ), '' );
			self::numbers( $store );
			echo '</div>';
		} catch ( Throwable $e ) {
			echo '<p>' . esc_html( AITP_Sitemap::explain( 'db_read' ) ) . '</p>';
		}
	}

	/**
	 * The line of numbers.
	 *
	 * @param AITP_Sitemap_Store $store Storage.
	 * @return array{maps:int,routes:int,records:int}
	 */
	private static function numbers( AITP_Sitemap_Store $store ) {
		$maps    = count( $store->maps() );
		$stats   = $store->stats();
		$routes  = 0;
		$langs   = array();
		foreach ( $stats as $row ) {
			$routes += (int) $row['n'];
			$langs[] = AITP_Admin::lang_label( $row['lang'] ) . ' ' . number_format_i18n( (int) $row['n'] );
		}
		$records = count( $store->dates() );
		echo '<table class="widefat striped aitp-kv" style="max-width:860px;"><tbody>';
		echo '<tr><th>' . esc_html__( 'Sitemap files read', 'ai-translator-for-translatepress' ) . '</th><td>' . esc_html( number_format_i18n( $maps ) ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Translated addresses found', 'ai-translator-for-translatepress' ) . '</th><td>' . esc_html( number_format_i18n( $routes ) . ( $langs ? ' — ' . implode( ', ', $langs ) : '' ) ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Addresses with a record', 'ai-translator-for-translatepress' ) . '</th><td>' . esc_html( number_format_i18n( $records ) ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Works with', 'ai-translator-for-translatepress' ) . '</th><td>' . esc_html( 'Yoast SEO ' . ( defined( 'WPSEO_VERSION' ) ? WPSEO_VERSION : '—' ) . ' · TranslatePress ' . ( defined( 'TRP_PLUGIN_VERSION' ) ? TRP_PLUGIN_VERSION : '—' ) . ' · ' . ( $routes ? __( 'the sitemap lists translated addresses', 'ai-translator-for-translatepress' ) : __( 'no translated address seen in the sitemap yet', 'ai-translator-for-translatepress' ) ) ) . '</td></tr>';
		echo '</tbody></table>';
		return array( 'maps' => $maps, 'routes' => $routes, 'records' => $records );
	}

	/** This plugin handles the sitemap. */
	private static function render_ready() {
		try {
			$store = AITP_Sitemap::store();
			$sync  = $store->active();
			$s     = AITP_Sitemap::settings();
			self::render_plan();

			if ( $s['origin'] === 'standalone' && ( AITP_Sitemap::standalone_installed( true ) || $s['taken'] > time() - WEEK_IN_SECONDS ) ) {
				echo '<div class="notice notice-success inline"><p><strong>' . esc_html__( 'Taken over from the stand-alone sitemap plugin: its records and settings are used as they are.', 'ai-translator-for-translatepress' ) . '</strong> ' . esc_html( $sync ? __( 'Dates are synced, as before.', 'ai-translator-for-translatepress' ) : __( 'Observe mode, as before.', 'ai-translator-for-translatepress' ) ) . ( AITP_Sitemap::standalone_installed( true ) ? ' ' . esc_html__( 'You can delete the stand-alone plugin now; do not activate both.', 'ai-translator-for-translatepress' ) : '' ) . '</p></div>';
			}

			if ( $sync ) {
				self::status_card_open( 'ok', __( 'Dates are synced', 'ai-translator-for-translatepress' ), __( 'Translated addresses with a record show the date of that record in the sitemap. Everything else is as Yoast SEO and TranslatePress write it.', 'ai-translator-for-translatepress' ) );
			} else {
				self::status_card_open( 'watch', __( 'Observing · the sitemap is left as it is', 'ai-translator-for-translatepress' ), __( 'The translated addresses of the sitemap are noted and records are collected, but no date is changed.', 'ai-translator-for-translatepress' ) );
			}
			$n = self::numbers( $store );
			if ( $sync ) {
				self::form_open( 'off' );
				echo '<p><button class="button">' . esc_html__( 'Back to observe mode', 'ai-translator-for-translatepress' ) . '</button> <span class="description">' . esc_html__( 'The sitemap goes back to what Yoast SEO writes at once; the records are kept.', 'ai-translator-for-translatepress' ) . '</span></p></form>';
			}
			echo '</div>';

			self::render_step_read( $n );
			self::render_step_record( $n, $s );
			self::render_step_sync( $n, $sync );
			self::render_pending();
			self::render_history( $store );
			self::render_more( $s );
		} catch ( Throwable $e ) {
			AITP_Sitemap::log( 'error', 'sitemap_screen', array( 'error' => $e instanceof AITP_Sitemap_Failure ? $e->reason : get_class( $e ) ) );
			echo '<div class="notice notice-error inline"><p>' . esc_html( AITP_Sitemap::explain( 'db_read' ) ) . '</p></div>';
		}
	}

	/** A preview waiting for its confirmation. */
	private static function render_plan() {
		$plan = get_transient( 'aitp_sm_plan_' . get_current_user_id() );
		if ( ! is_array( $plan ) || empty( $plan['rows'] ) ) {
			return;
		}
		$sum = $plan['summary'];
		echo '<div class="aitp-sm-card aitp-sm-plan" id="aitp-sm-plan"><h2>' . esc_html__( 'Check before recording', 'ai-translator-for-translatepress' ) . '</h2><p>';
		/* translators: 1: rows in the file, 2: new records, 3: of them newer than the sitemap date, 4: already recorded, 5: older than the current record */
		echo esc_html( sprintf( __( '%1$s rows checked: %2$s new records (%3$s of them later than the date now in the sitemap), %4$s already recorded, %5$s older than the record there is.', 'ai-translator-for-translatepress' ), number_format_i18n( count( $plan['rows'] ) ), number_format_i18n( (int) $sum['add'] ), number_format_i18n( (int) $sum['effective'] ), number_format_i18n( (int) $sum['repeat'] ), number_format_i18n( (int) $sum['older'] ) ) );
		echo '</p>';
		if ( ! empty( $sum['sample'] ) ) {
			echo '<div class="aitp-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Translated address', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Date of the record', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Reference', 'ai-translator-for-translatepress' ) . '</th></tr></thead><tbody>';
			foreach ( $sum['sample'] as $r ) {
				echo '<tr><td>' . esc_html( $r['url'] ) . '</td><td>' . esc_html( AITP_Admin::lang_label( $r['language'] ) ) . '</td><td>' . esc_html( $r['date'] ) . '</td><td>' . esc_html( $r['evidence'] ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			if ( (int) $sum['add'] > count( $sum['sample'] ) ) {
				/* translators: %s: number of rows */
				echo '<p class="description">' . esc_html( sprintf( __( 'The first %s are shown.', 'ai-translator-for-translatepress' ), number_format_i18n( count( $sum['sample'] ) ) ) ) . '</p>';
			}
		}
		echo '<div class="aitp-sm-row">';
		if ( (int) $sum['add'] > 0 ) {
			self::form_open( 'commit' );
			echo '<button class="button button-primary">' . esc_html__( 'Record them', 'ai-translator-for-translatepress' ) . '</button></form>';
		}
		self::form_open( 'cancel' );
		echo '<button class="button">' . esc_html__( 'Cancel', 'ai-translator-for-translatepress' ) . '</button></form></div>';
		echo '<p class="description">' . esc_html__( 'The preview is kept for 15 minutes. Recording changes no translation; in observe mode it changes nothing in the sitemap either.', 'ai-translator-for-translatepress' ) . '</p></div>';
	}

	/** @param array $n Numbers. */
	private static function render_step_read( array $n ) {
		$scan = AITP_Sitemap_Scan::state();
		echo '<div class="aitp-sm-step" id="aitp-sm-read"><h2>' . esc_html__( 'Step 1 – Read the sitemap', 'ai-translator-for-translatepress' ) . '</h2>';
		if ( $n['routes'] && $scan['status'] !== 'running' ) {
			/* translators: 1: sitemap files, 2: translated addresses */
			echo '<p class="aitp-sm-done">' . esc_html( sprintf( __( 'Done: %1$s sitemap files read, %2$s translated addresses found.', 'ai-translator-for-translatepress' ), number_format_i18n( $n['maps'] ), number_format_i18n( $n['routes'] ) ) ) . '</p>';
		}
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'A record can only be made for an address this screen has seen in the sitemap. Files are noted whenever someone opens them; this button opens the sitemap index and every file in it from the server, once. Nothing is changed by reading. Read again after adding languages or many pages.', 'ai-translator-for-translatepress' ) . '</p>';
		if ( $scan['status'] === 'running' ) {
			echo '<p><button type="button" class="button" id="aitp-sm-live" data-auto="1" data-label-stop="' . esc_attr__( 'Pause reading', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Keep reading', 'ai-translator-for-translatepress' ) . '</button> <span id="aitp-sm-live-status" class="description" role="status" aria-live="polite">' . esc_html( AITP_Sitemap_Scan::text( $scan ) ) . '</span></p>';
			echo '<noscript>';
			self::form_open( 'read_more' );
			echo '<button class="button">' . esc_html__( 'Keep reading', 'ai-translator-for-translatepress' ) . '</button></form></noscript>';
		} else {
			self::form_open( 'read' );
			echo '<p><button class="button' . ( $n['routes'] ? '' : ' button-primary' ) . '">' . esc_html( $n['maps'] ? __( 'Read all sitemap files again', 'ai-translator-for-translatepress' ) : __( 'Read all sitemap files', 'ai-translator-for-translatepress' ) ) . '</button> <span class="description" role="status">' . esc_html( AITP_Sitemap_Scan::text( $scan ) . ( $scan['finished'] ? ' · ' . self::when( $scan['finished'] ) : '' ) ) . '</span></p></form>';
		}
		if ( ! $n['routes'] && $scan['status'] === 'done' ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The sitemap was read, but it lists no translated address. That is the job of the TranslatePress add-on "SEO Pack": check that it is active and that its option to add languages to the XML sitemap is on. Until then there is nothing to date.', 'ai-translator-for-translatepress' ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * @param array $n Numbers.
	 * @param array $s Settings.
	 */
	private static function render_step_record( array $n, array $s ) {
		echo '<div class="aitp-sm-step" id="aitp-sm-record"><h2>' . esc_html__( 'Step 2 – Record checked changes', 'ai-translator-for-translatepress' ) . '</h2>';
		if ( ! $n['routes'] ) {
			echo '<p class="description">' . esc_html__( 'Read the sitemap first (step 1).', 'ai-translator-for-translatepress' ) . '</p></div>';
			return;
		}
		if ( $n['records'] ) {
			/* translators: %s: number of addresses */
			echo '<p class="aitp-sm-done">' . esc_html( sprintf( __( '%s addresses have a record.', 'ai-translator-for-translatepress' ), number_format_i18n( $n['records'] ) ) ) . '</p>';
		}
		echo '<h3>' . esc_html__( 'By itself, after a repair', 'ai-translator-for-translatepress' ) . '</h3>';
		self::form_open( 'auto' );
		echo '<p><label><input type="checkbox" name="auto" value="1"' . checked( $s['auto'], true, false ) . '> ' . esc_html__( 'Record the pages whose translation was repaired and passed the checks', 'ai-translator-for-translatepress' ) . '</label></p>';
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'After a repair on the "Audit & repair" tab, when the new translations have been checked: a page gets a record when text inside its own content was repaired, the new translation passed the checks, and the text is not the same as before. Text shown on many pages (menus, headers, footers) and interface strings are left out, so a small fix does not date the whole site. Rolling a repair back takes its records back.', 'ai-translator-for-translatepress' ) . '</p>';
		echo '<p><button class="button">' . esc_html__( 'Save', 'ai-translator-for-translatepress' ) . '</button></p></form>';

		$langs = AITP_Queue::tp_languages();
		// After a refused entry the form opens again with what was typed (the two texts are never kept).
		$kept = get_transient( 'aitp_sm_form_' . get_current_user_id() );
		$kept = is_array( $kept ) ? $kept : array();
		if ( $kept ) {
			delete_transient( 'aitp_sm_form_' . get_current_user_id() );
		}
		$was = function ( $k, $default = '' ) use ( $kept ) {
			return isset( $kept[ $k ] ) && is_string( $kept[ $k ] ) && $kept[ $k ] !== '' ? $kept[ $k ] : $default;
		};
		echo '<details class="aitp-sm-fold" id="aitp-sm-manual"' . ( $kept ? ' open' : '' ) . '><summary>' . esc_html__( 'Record one address by hand', 'ai-translator-for-translatepress' ) . '</summary>';
		self::form_open( 'manual' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="aitp-sm-url">' . esc_html__( 'Translated address', 'ai-translator-for-translatepress' ) . '</label></th><td><input type="url" class="regular-text" id="aitp-sm-url" name="url" required value="' . esc_attr( $was( 'url' ) ) . '" placeholder="' . esc_attr( home_url( '/fr/…/' ) ) . '"><p class="description">' . esc_html__( 'Exactly as it is in the sitemap.', 'ai-translator-for-translatepress' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="aitp-sm-lang">' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</label></th><td><select id="aitp-sm-lang" name="language" required>';
		$names = self::lang_names( $langs );
		foreach ( $langs as $code ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $was( 'language' ), $code, false ) . '>' . esc_html( ! empty( $names[ $code ] ) ? $names[ $code ] . ' (' . $code . ')' : $code ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="aitp-sm-date">' . esc_html__( 'When the new text was checked', 'ai-translator-for-translatepress' ) . '</label></th><td><input type="text" class="regular-text" id="aitp-sm-date" name="effective_at" required value="' . esc_attr( $was( 'effective_at', gmdate( 'Y-m-d' ) ) ) . '"><p class="description">' . esc_html__( 'A UTC day (2026-12-19), or a full time with its zone (2026-12-19T08:30:00Z). Not in the future.', 'ai-translator-for-translatepress' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="aitp-sm-before">' . esc_html__( 'Text before', 'ai-translator-for-translatepress' ) . '</label></th><td><textarea class="large-text" rows="3" id="aitp-sm-before" name="before_text" required></textarea></td></tr>';
		echo '<tr><th scope="row"><label for="aitp-sm-after">' . esc_html__( 'Text now', 'ai-translator-for-translatepress' ) . '</label></th><td><textarea class="large-text" rows="3" id="aitp-sm-after" name="after_text" required></textarea><p class="description">' . esc_html__( 'The visible text of the page (or of the part that changed) in that language. Only a fingerprint of each is kept, to tell that the text really changed.', 'ai-translator-for-translatepress' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="aitp-sm-ev">' . esc_html__( 'Reference', 'ai-translator-for-translatepress' ) . '</label></th><td><input type="text" class="regular-text" id="aitp-sm-ev" name="evidence" required maxlength="128" value="' . esc_attr( $was( 'evidence' ) ) . '" placeholder="review-2026-12-19"><p class="description">' . esc_html__( 'Where the check is written down: a ticket, a file name, a date. Letters, digits, spaces and _ . / : # -', 'ai-translator-for-translatepress' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Confirmation', 'ai-translator-for-translatepress' ) . '</th><td><label><input type="checkbox" name="verified" value="YES" required> ' . esc_html__( 'I looked at the page as a visitor sees it, and the new text is there', 'ai-translator-for-translatepress' ) . '</label></td></tr>';
		echo '</tbody></table><p><button class="button">' . esc_html__( 'Preview', 'ai-translator-for-translatepress' ) . '</button></p></form></details>';

		echo '<details class="aitp-sm-fold"><summary>' . esc_html__( 'Import a CSV file', 'ai-translator-for-translatepress' ) . '</summary>';
		echo '<p class="description" style="max-width:860px;">' . esc_html( sprintf( /* translators: %s: column names */ __( 'One row per translated address, with the columns: %s. Start from the list of addresses under "More" below. At most 1,000 rows and 2 MB; the file is checked as a whole and nothing is recorded before you confirm.', 'ai-translator-for-translatepress' ), implode( ', ', AITP_Sitemap_Logic::COLUMNS ) ) ) . '</p>';
		self::form_open( 'preview', array(), 'enctype="multipart/form-data"' );
		echo '<p><label for="aitp-sm-file" class="screen-reader-text">' . esc_html__( 'CSV file', 'ai-translator-for-translatepress' ) . '</label><input type="file" id="aitp-sm-file" name="csv" accept=".csv,text/csv" required> <button class="button">' . esc_html__( 'Preview', 'ai-translator-for-translatepress' ) . '</button></p></form></details>';
		echo '</div>';
	}

	/**
	 * @param array $n    Numbers.
	 * @param bool  $sync Dates are synced.
	 */
	private static function render_step_sync( array $n, $sync ) {
		echo '<div class="aitp-sm-step" id="aitp-sm-sync"><h2>' . esc_html__( 'Step 3 – Sync the dates', 'ai-translator-for-translatepress' ) . '</h2>';
		if ( $sync ) {
			echo '<p class="aitp-sm-done">' . esc_html__( 'On. New records show in the sitemap at once.', 'ai-translator-for-translatepress' ) . '</p></div>';
			return;
		}
		if ( ! $n['routes'] ) {
			echo '<p class="description">' . esc_html__( 'Read the sitemap first (step 1).', 'ai-translator-for-translatepress' ) . '</p></div>';
			return;
		}
		echo '<p class="description" style="max-width:860px;">' . esc_html__( 'When on, the sitemap shows the date of the record for each translated address that has one, and the sitemap index dates the files that changed. Addresses without a record, the original language and everything else stay as they are. You can go back to observe mode at any time: the sitemap is then as before at once.', 'ai-translator-for-translatepress' ) . '</p>';
		self::form_open( 'on' );
		echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'I checked the records below; the dates in the sitemap may change', 'ai-translator-for-translatepress' ) . '</label></p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Switch date sync on', 'ai-translator-for-translatepress' ) . '</button></p></form></div>';
	}

	/** Pages of repairs that could not be recorded. */
	private static function render_pending() {
		$total = AITP_Sitemap_Feed::pending_count();
		if ( ! $total ) {
			return;
		}
		echo '<div class="aitp-sm-step" id="aitp-sm-pending"><h2>' . esc_html__( 'Not recorded', 'ai-translator-for-translatepress' ) . '</h2>';
		/* translators: %s: number of pages */
		echo '<p>' . esc_html( sprintf( __( '%s repaired pages could not be recorded by themselves. Nothing is wrong with their translation; only the sitemap date of these addresses stays as it is.', 'ai-translator-for-translatepress' ), number_format_i18n( $total ) ) ) . '</p>';
		echo '<div class="aitp-scroll"><table class="widefat striped aitp-sm-hist"><thead><tr><th>' . esc_html__( 'Translated address', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Repair', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Why, and what to do', 'ai-translator-for-translatepress' ) . '</th></tr></thead><tbody>';
		foreach ( AITP_Sitemap_Feed::pending( 50 ) as $e ) {
			echo '<tr><td>' . esc_html( $e['url'] ) . '</td><td data-label="' . esc_attr__( 'Language', 'ai-translator-for-translatepress' ) . '">' . esc_html( AITP_Admin::lang_label( $e['lang'] ) ) . '</td><td data-label="' . esc_attr__( 'Repair', 'ai-translator-for-translatepress' ) . '">#' . esc_html( (string) (int) $e['batch'] ) . '</td><td data-label="' . esc_attr__( 'Why, and what to do', 'ai-translator-for-translatepress' ) . '">' . esc_html( AITP_Sitemap_Feed::reason_text( (string) $e['reason'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( $total > 50 ) {
			/* translators: %s: number of rows */
			echo '<p class="description">' . esc_html( sprintf( __( 'The first %s are shown.', 'ai-translator-for-translatepress' ), number_format_i18n( 50 ) ) ) . '</p>';
		}
		echo '<div class="aitp-sm-row">';
		self::form_open( 'retry_pending' );
		echo '<button class="button">' . esc_html__( 'Try again', 'ai-translator-for-translatepress' ) . '</button></form>';
		self::form_open( 'clear_pending' );
		echo '<button class="button">' . esc_html__( 'Clear this list', 'ai-translator-for-translatepress' ) . '</button></form></div></div>';
	}

	/** @param AITP_Sitemap_Store $store Storage. */
	private static function render_history( AITP_Sitemap_Store $store ) {
		$rows = $store->history( 20 );
		echo '<div class="aitp-sm-step" id="aitp-sm-history"><h2>' . esc_html__( 'Latest batches of records', 'ai-translator-for-translatepress' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'No record yet. They appear here after a repair, an import, or an entry by hand.', 'ai-translator-for-translatepress' ) . '</p></div>';
			return;
		}
		$sources = AITP_Sitemap::sources();
		echo '<div class="aitp-scroll"><table class="widefat striped aitp-sm-hist"><thead><tr><th>' . esc_html__( 'Recorded', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'From', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'Addresses', 'ai-translator-for-translatepress' ) . '</th><th>' . esc_html__( 'State', 'ai-translator-for-translatepress' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$undone = (int) $r['undone'] > 0;
			echo '<tr><td>' . esc_html( self::when( (int) $r['created'] ) ) . '<br><span class="description">' . esc_html( substr( (string) $r['batch'], 0, 8 ) ) . '</span></td><td data-label="' . esc_attr__( 'From', 'ai-translator-for-translatepress' ) . '">' . self::source_label( isset( $sources[ $r['batch'] ] ) ? (string) $sources[ $r['batch'] ] : '', (string) $r['evidence'] ) . '</td><td data-label="' . esc_attr__( 'Addresses', 'ai-translator-for-translatepress' ) . '">' . esc_html( number_format_i18n( (int) $r['n'] ) ) . '</td><td data-label="' . esc_attr__( 'State', 'ai-translator-for-translatepress' ) . '">' . esc_html( $undone ? __( 'taken back', 'ai-translator-for-translatepress' ) . ' · ' . self::when( (int) $r['undone'] ) : __( 'in use', 'ai-translator-for-translatepress' ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- source_label() returns escaped HTML.
			if ( ! $undone ) {
				self::form_open( 'undo', array( 'batch' => (string) $r['batch'] ) );
				echo '<label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'take back', 'ai-translator-for-translatepress' ) . '</label> <button class="button">' . esc_html__( 'Take back', 'ai-translator-for-translatepress' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div><p class="description">' . esc_html__( 'Taking a batch back removes its dates from the sitemap; the translations are not touched. A record can be made again later.', 'ai-translator-for-translatepress' ) . '</p></div>';
	}

	/** @param array $s Settings. */
	private static function render_more( array $s ) {
		echo '<details class="aitp-sm-fold aitp-sm-more"><summary>' . esc_html__( 'More', 'ai-translator-for-translatepress' ) . '</summary>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aitp_sitemap_download&what=catalog' ), 'aitp_sitemap_download' ) ) . '">' . esc_html__( 'Download the list of translated addresses (CSV to fill in)', 'ai-translator-for-translatepress' ) . '</a> <a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aitp_sitemap_download&what=records' ), 'aitp_sitemap_download' ) ) . '">' . esc_html__( 'Download the records in use (CSV)', 'ai-translator-for-translatepress' ) . '</a></p>';
		self::form_open( 'purge' );
		echo '<p><label><input type="checkbox" name="purge" value="1"' . checked( $s['purge'], true, false ) . '> ' . esc_html__( 'When this plugin is deleted, also delete the sitemap records and their tables', 'ai-translator-for-translatepress' ) . '</label> <button class="button">' . esc_html__( 'Save', 'ai-translator-for-translatepress' ) . '</button></p><p class="description">' . esc_html__( 'Off by default: the records are an audit trail, and the stand-alone sitemap plugin can use the same tables.', 'ai-translator-for-translatepress' ) . '</p></form>';
		self::form_open( 'disable' );
		echo '<p><button class="button">' . esc_html__( 'Switch sitemap sync off', 'ai-translator-for-translatepress' ) . '</button> <span class="description">' . esc_html__( 'The sitemap is then neither read nor changed. The records are kept.', 'ai-translator-for-translatepress' ) . '</span></p></form>';
		echo '<p class="description">' . esc_html__( 'Command line: wp aitp sitemap status | read | import <file> [--apply] | undo <batch> | mode <observe|sync>. For other code on the server: aitp_sitemap_record( $rows, $dry_run ).', 'ai-translator-for-translatepress' ) . '</p></details>';
	}

	/**
	 * The "Sitemap" cell of a repair batch on the Audit & repair tab.
	 *
	 * @param int   $id   Batch id.
	 * @param array $info Batch info.
	 * @return string HTML (escaped).
	 */
	public static function batch_cell( $id, array $info ) {
		$sm = isset( $info['sitemap'] ) && is_array( $info['sitemap'] ) ? $info['sitemap'] : null;
		if ( $sm ) {
			$link = ' <a href="' . esc_url( self::url() . '#aitp-sm-pending' ) . '">' . esc_html__( 'see why', 'ai-translator-for-translatepress' ) . '</a>';
			switch ( isset( $sm['state'] ) ? $sm['state'] : '' ) {
				case 'undone':
					return esc_html__( 'records taken back', 'ai-translator-for-translatepress' );
				case 'recorded':
					/* translators: %s: number of pages */
					$t = esc_html( sprintf( __( '%s pages recorded', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $sm['saved'] + (int) $sm['repeat'] + (int) $sm['older'] ) ) );
					/* translators: %s: number of pages */
					return $t . ( ! empty( $sm['failed'] ) ? '<br>' . esc_html( sprintf( __( '%s not recorded', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $sm['failed'] ) ) ) . $link : '' );
				case 'failed':
					/* translators: %s: number of pages */
					return esc_html( sprintf( __( '%s not recorded', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $sm['failed'] ) ) ) . $link;
				case 'nothing':
					return '<span title="' . esc_attr__( 'No page whose own text was repaired and changed: nothing to date.', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'nothing to record', 'ai-translator-for-translatepress' ) . '</span>';
			}
		}
		if ( ! empty( $info['rolled_back'] ) ) {
			return '—';
		}
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;"><input type="hidden" name="action" value="aitp_sitemap"><input type="hidden" name="do" value="feed"><input type="hidden" name="batch" value="' . esc_attr( (string) (int) $id ) . '">' . wp_nonce_field( 'aitp_sitemap', '_wpnonce', true, false ) . '<button class="button" title="' . esc_attr__( 'Checks the new translations of this repair now and records the pages that came out well. Changes no translation.', 'ai-translator-for-translatepress' ) . '">' . esc_html__( 'Check and record', 'ai-translator-for-translatepress' ) . '</button></form>';
	}

	/* -------------------------------------------------------------------------------------
	 * Actions.
	 * ----------------------------------------------------------------------------------- */

	/**
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message.
	 */
	/**
	 * @param string[] $codes TranslatePress language codes.
	 * @return array<string,string> Code => name, for the codes TranslatePress knows.
	 */
	private static function lang_names( array $codes ) {
		try {
			$trp = class_exists( 'TRP_Translate_Press' ) ? TRP_Translate_Press::get_trp_instance() : null;
			$l   = $trp ? $trp->get_component( 'languages' ) : null;
			$n   = $l && method_exists( $l, 'get_language_names' ) ? $l->get_language_names( $codes, 'english_name' ) : array();
			return is_array( $n ) ? array_map( 'strval', $n ) : array();
		} catch ( Throwable $e ) {
			return array();
		}
	}

	private static function flash( $type, $message ) {
		set_transient( 'aitp_flash_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 120 );
	}

	/**
	 * Keep a checked batch until it is confirmed.
	 *
	 * @param array  $rows   Rows keyed by the template columns.
	 * @param string $source manual | csv.
	 * @return true|WP_Error
	 */
	private static function plan( array $rows, $source ) {
		$plan = AITP_Sitemap::record( $rows, $source, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$sample = array();
		foreach ( array_slice( $plan['add'], 0, 10 ) as $r ) {
			$sample[] = array( 'url' => $r['url'], 'language' => $r['language'], 'date' => AITP_Sitemap_Logic::format_stamp( $r['stamp'], $r['day_only'] ), 'evidence' => $r['evidence'] );
		}
		set_transient(
			'aitp_sm_plan_' . get_current_user_id(),
			array(
				'rows'    => $rows,
				'source'  => $source,
				'token'   => $plan['token'],
				'summary' => array( 'add' => count( $plan['add'] ), 'repeat' => $plan['repeat'], 'older' => $plan['older'], 'effective' => $plan['effective'], 'sample' => $sample ),
			),
			self::PLAN_TTL
		);
		return true;
	}

	/** Form handler. */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ), 403 );
		}
		check_admin_referer( 'aitp_sitemap' );
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$back = self::url();
		$uid  = get_current_user_id();
		$ok   = function ( $r, $message ) {
			if ( is_wp_error( $r ) ) {
				self::flash( 'error', $r->get_error_message() );
				return false;
			}
			self::flash( 'success', $message );
			return true;
		};
		$owner_only = array( 'on', 'off', 'auto', 'read', 'read_more', 'manual', 'preview', 'commit', 'cancel', 'undo', 'retry_pending', 'clear_pending', 'feed', 'purge' );
		if ( in_array( $do, $owner_only, true ) && ! AITP_Sitemap::owner() ) {
			self::flash( 'error', AITP_Sitemap::explain( 'inactive' ) );
			wp_safe_redirect( $back );
			exit;
		}
		switch ( $do ) {
			case 'enable':
				AITP_Sitemap::save_settings( array( 'off' => false ) );
				AITP_Sitemap::ensure();
				self::flash( 'success', __( 'Sitemap sync is switched on again.', 'ai-translator-for-translatepress' ) );
				break;
			case 'disable':
				AITP_Sitemap::save_settings( array( 'off' => true ) );
				AITP_Sitemap::log( 'notice', 'sitemap_off', array() );
				self::flash( 'success', __( 'Sitemap sync is switched off. The sitemap is as Yoast SEO and TranslatePress write it.', 'ai-translator-for-translatepress' ) );
				break;
			case 'retry_install':
				$state = AITP_Sitemap::ensure( true );
				self::flash( $state === 'ready' ? 'success' : 'error', $state === 'ready' ? __( 'The sitemap tables were created. Sitemap sync observes now.', 'ai-translator-for-translatepress' ) : AITP_Sitemap::explain( AITP_Sitemap::settings()['install_error'] ) );
				break;
			case 'upgrade':
				$ok( AITP_Sitemap::upgrade(), __( 'The table was copied and upgraded. The records are used as they are.', 'ai-translator-for-translatepress' ) );
				break;
			case 'on':
				if ( empty( $_POST['confirm'] ) ) {
					self::flash( 'warning', __( 'Tick the confirmation first.', 'ai-translator-for-translatepress' ) );
					break;
				}
				$ok( AITP_Sitemap::set_mode( true ), __( 'Date sync is on. Translated addresses with a record now show its date in the sitemap.', 'ai-translator-for-translatepress' ) );
				break;
			case 'off':
				$ok( AITP_Sitemap::set_mode( false ), __( 'Back to observe mode. The sitemap is as Yoast SEO and TranslatePress write it; the records are kept.', 'ai-translator-for-translatepress' ) );
				break;
			case 'auto':
				AITP_Sitemap::save_settings( array( 'auto' => ! empty( $_POST['auto'] ) ) );
				self::flash( 'success', __( 'Saved.', 'ai-translator-for-translatepress' ) );
				$back .= '#aitp-sm-record';
				break;
			case 'purge':
				AITP_Sitemap::save_settings( array( 'purge' => ! empty( $_POST['purge'] ) ) );
				self::flash( 'success', __( 'Saved.', 'ai-translator-for-translatepress' ) );
				break;
			case 'read':
			case 'read_more':
				$s = $do === 'read' ? AITP_Sitemap_Scan::start() : AITP_Sitemap_Scan::state();
				$s = $s['status'] === 'running' ? AITP_Sitemap_Scan::step( $do === 'read' ? 3 : 20 ) : $s;
				if ( $s['status'] === 'failed' ) {
					self::flash( 'error', AITP_Sitemap_Scan::text( $s ) );
				}
				$back .= '#aitp-sm-read';
				break;
			case 'manual':
				$row = array();
				foreach ( array( 'url', 'language', 'effective_at', 'evidence', 'verified' ) as $k ) {
					$row[ $k ] = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
				}
				// The texts are only hashed (AITP_Sitemap_Logic::fingerprint()), never stored or shown.
				$row['before_text'] = isset( $_POST['before_text'] ) ? (string) wp_unslash( $_POST['before_text'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$row['after_text']  = isset( $_POST['after_text'] ) ? (string) wp_unslash( $_POST['after_text'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$r                  = self::plan( array( AITP_Sitemap_Logic::from_text( $row ) ), 'manual' );
				if ( is_wp_error( $r ) ) {
					// One row: "Line 2" would only confuse.
					self::flash( 'error', preg_replace( '/^[^:：]{1,20}[:：]\s*/u', '', $r->get_error_message() ) );
					set_transient( 'aitp_sm_form_' . $uid, array_map( 'strval', array_intersect_key( $row, array_flip( array( 'url', 'language', 'effective_at', 'evidence' ) ) ) ), 600 );
					$back .= '#aitp-sm-manual';
				}
				break;
			case 'preview':
				$file = isset( $_FILES['csv'] ) && is_array( $_FILES['csv'] ) ? $_FILES['csv'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only tmp_name, size and error are used, checked below.
				$tmp  = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
				if ( ! $tmp || ! empty( $file['error'] ) || ! is_uploaded_file( $tmp ) || (int) $file['size'] <= 0 || (int) $file['size'] > self::MAX_CSV ) {
					self::flash( 'error', __( 'Choose a CSV file of at most 2 MB.', 'ai-translator-for-translatepress' ) );
					break;
				}
				$fp = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the uploaded temporary file.
				try {
					$rows = AITP_Sitemap_Logic::csv( $fp );
					$r    = self::plan( $rows, 'csv' );
					if ( is_wp_error( $r ) ) {
						self::flash( 'error', $r->get_error_message() );
					}
				} catch ( AITP_Sitemap_Error $e ) {
					self::flash( 'error', AITP_Sitemap::explain( $e->reason, $e->row_line, $e->detail ) );
				} finally {
					if ( is_resource( $fp ) ) {
						fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}
				}
				break;
			case 'commit':
				$plan = get_transient( 'aitp_sm_plan_' . $uid );
				if ( ! is_array( $plan ) || empty( $plan['rows'] ) ) {
					self::flash( 'warning', __( 'The preview is no longer there (it is kept for 15 minutes). Preview again.', 'ai-translator-for-translatepress' ) );
					break;
				}
				delete_transient( 'aitp_sm_plan_' . $uid );
				$r = AITP_Sitemap::record( $plan['rows'], (string) $plan['source'], false, (string) $plan['token'] );
				if ( ! is_wp_error( $r ) ) {
					/* translators: %s: number of records */
					$r = sprintf( __( '%s records saved.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $r['saved'] ) ) . ' ' . ( AITP_Sitemap::store()->active() ? __( 'They show in the sitemap now.', 'ai-translator-for-translatepress' ) : __( 'Observe mode: the sitemap is unchanged until date sync is switched on.', 'ai-translator-for-translatepress' ) );
					self::flash( 'success', $r );
					$back .= '#aitp-sm-history';
				} else {
					self::flash( 'error', $r->get_error_message() );
				}
				break;
			case 'cancel':
				delete_transient( 'aitp_sm_plan_' . $uid );
				break;
			case 'undo':
				if ( empty( $_POST['confirm'] ) ) {
					self::flash( 'warning', __( 'Tick the confirmation first.', 'ai-translator-for-translatepress' ) );
					break;
				}
				$n = AITP_Sitemap::undo( isset( $_POST['batch'] ) ? sanitize_text_field( wp_unslash( $_POST['batch'] ) ) : '' );
				/* translators: %s: number of records */
				$ok( $n, is_wp_error( $n ) ? '' : sprintf( __( '%s records taken back. The translations are not touched.', 'ai-translator-for-translatepress' ), number_format_i18n( (int) $n ) ) );
				$back .= '#aitp-sm-history';
				break;
			case 'retry_pending':
				$r = AITP_Sitemap_Feed::retry();
				/* translators: 1: pages recorded, 2: pages still not recorded */
				self::flash( $r['left'] ? 'warning' : 'success', sprintf( __( 'Tried again: %1$s pages recorded, %2$s still not recorded.', 'ai-translator-for-translatepress' ), number_format_i18n( $r['saved'] ), number_format_i18n( $r['left'] ) ) );
				break;
			case 'clear_pending':
				AITP_Tasks::clear( AITP_Sitemap_Feed::JOB );
				self::flash( 'success', __( 'List cleared.', 'ai-translator-for-translatepress' ) );
				break;
			case 'feed':
				$batch = isset( $_POST['batch'] ) ? absint( wp_unslash( $_POST['batch'] ) ) : 0;
				$r     = AITP_Sitemap_Feed::feed( $batch );
				$back  = AITP_Admin::url( 'audit' ) . '#aitp-repairs';
				if ( $r['state'] === 'recorded' ) {
					/* translators: 1: repair batch, 2: pages recorded, 3: pages not recorded */
					self::flash( $r['failed'] ? 'warning' : 'success', sprintf( __( 'Repair #%1$s checked: %2$s pages recorded for the sitemap, %3$s not recorded.', 'ai-translator-for-translatepress' ), $batch, number_format_i18n( $r['saved'] + $r['repeat'] + $r['older'] ), number_format_i18n( $r['failed'] ) ) );
				} elseif ( $r['state'] === 'nothing' ) {
					/* translators: %s: repair batch */
					self::flash( 'info', sprintf( __( 'Repair #%s checked: no page whose own text was repaired and changed, so nothing to record for the sitemap.', 'ai-translator-for-translatepress' ), $batch ) );
				} else {
					/* translators: 1: repair batch, 2: pages */
					self::flash( 'warning', sprintf( __( 'Repair #%1$s checked: %2$s pages could not be recorded. The reasons are on the "Sitemap sync" tab.', 'ai-translator-for-translatepress' ), $batch, number_format_i18n( $r['failed'] ) ) );
				}
				break;
		}
		wp_safe_redirect( $back );
		exit;
	}

	/** One step of reading the sitemap files (from the open page). */
	public static function ajax_read() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'aitp_sitemap_read' );
		AITP_Admin::owner_language();
		$s = AITP_Sitemap::owner() ? AITP_Sitemap_Scan::step( 8 ) : AITP_Sitemap_Scan::state();
		wp_send_json_success(
			array(
				'result' => $s['status'] === 'running' ? 'running' : 'done',
				'wait'   => 2,
				'text'   => AITP_Sitemap_Scan::text( $s ),
				'stop'   => $s['status'] !== 'running',
				'reload' => $s['status'] !== 'running',
			)
		);
	}

	/** CSV downloads. */
	public static function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ), 403 );
		}
		check_admin_referer( 'aitp_sitemap_download' );
		if ( ! AITP_Sitemap::owner() ) {
			wp_die( esc_html( AITP_Sitemap::explain( 'inactive' ) ), 409 );
		}
		$catalog = isset( $_GET['what'] ) && $_GET['what'] === 'catalog';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( $catalog ? 'sitemap-translated-addresses' : 'sitemap-records' ) . '-' . gmdate( 'Ymd-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, AITP_Sitemap_Logic::COLUMNS, ',', '"', '' );
		try {
			foreach ( AITP_Sitemap::store()->export( $catalog ) as $row ) {
				// A cell starting with = + - @ would run as a formula in a spreadsheet.
				foreach ( $row as $i => $cell ) {
					if ( is_string( $cell ) && $cell !== '' && strpbrk( $cell[0], "=+-@\t\r" ) !== false ) {
						$row[ $i ] = "'" . $cell;
					}
				}
				fputcsv( $out, $row, ',', '"', '' );
			}
		} catch ( Throwable $e ) {
			AITP_Sitemap::log( 'error', 'sitemap_export', array( 'error' => get_class( $e ) ) );
		}
		exit;
	}
}

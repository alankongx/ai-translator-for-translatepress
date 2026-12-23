<?php
/**
 * The log on the "Status & log" tab: filter, pages, and a CSV download without keys or signatures.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Admin_Log {

	const PER_PAGE = 60;
	const MAX_ROWS = 50000; // Rows in one download.
	const CHUNK    = 2000;

	public static function boot() {
		add_action( 'admin_post_aitp_export_log', array( __CLASS__, 'handle_export' ) );
	}

	/** @return array<string,string> What a line is about: key => label. */
	private static function topics() {
		return array(
			'translate' => __( 'Translating', 'ai-translator-for-translatepress' ),
			'repair'    => __( 'Check and repair', 'ai-translator-for-translatepress' ),
			'pages'     => __( 'Backfill and page map', 'ai-translator-for-translatepress' ),
			'cache'     => __( 'Page cache', 'ai-translator-for-translatepress' ),
			'sitemap'   => __( 'Sitemap', 'ai-translator-for-translatepress' ),
		);
	}

	/**
	 * @param array $in Request values (unslashed).
	 * @return array{topic:string,level:string,lang:string} Only known values; '' = all.
	 */
	private static function filters( array $in ) {
		$pick = function ( $k, array $allowed ) use ( $in ) {
			$v = isset( $in[ $k ] ) && is_string( $in[ $k ] ) ? $in[ $k ] : '';
			return in_array( $v, $allowed, true ) ? $v : '';
		};
		return array(
			'topic' => $pick( 'log_topic', array_keys( self::topics() ) ),
			'level' => $pick( 'log_level', array( 'problems', 'error' ) ),
			'lang'  => $pick( 'log_lang', AITP_Queue::tp_languages() ),
		);
	}

	/**
	 * @param array $f Filters.
	 * @return string SQL condition.
	 */
	private static function where( array $f ) {
		global $wpdb;
		$w = array( '1=1' );
		if ( $f['topic'] !== '' ) {
			$or = array();
			foreach ( AITP_Log_Logic::EVENTS[ $f['topic'] ] as $e ) {
				$or[] = $wpdb->prepare( 'event LIKE %s', substr( $e, -1 ) === '*' ? $wpdb->esc_like( substr( $e, 0, -1 ) ) . '%' : $wpdb->esc_like( $e ) );
			}
			$w[] = '(' . implode( ' OR ', $or ) . ')';
		}
		if ( $f['level'] !== '' ) {
			$w[] = $f['level'] === 'error' ? "level = 'error'" : "level IN ('error','warning')";
		}
		if ( $f['lang'] !== '' ) {
			$w[] = $wpdb->prepare( 'target_locale = %s', $f['lang'] );
		}
		return implode( ' AND ', $w );
	}

	/**
	 * @param string $level Level as stored.
	 * @return string
	 */
	private static function level_label( $level ) {
		$map = array(
			'error'   => __( 'Error', 'ai-translator-for-translatepress' ),
			'warning' => __( 'Warning', 'ai-translator-for-translatepress' ),
			'notice'  => __( 'Note', 'ai-translator-for-translatepress' ),
			'info'    => __( 'Info', 'ai-translator-for-translatepress' ),
		);
		return isset( $map[ $level ] ) ? $map[ $level ] : (string) $level;
	}

	/** The section on the status tab. */
	public static function render() {
		global $wpdb;
		$get   = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter, checked against known values.
		$f     = self::filters( $get );
		$page  = isset( $get['log_page'] ) && is_string( $get['log_page'] ) ? max( 1, min( 100000, (int) $get['log_page'] ) ) : 1;
		$names = AITP_Admin::language_labels( AITP_Queue::tp_languages() );
		$t     = AITP_Schema::table( 'log' );
		// One row more than shown tells whether there is an older page.
		$rows  = (array) $wpdb->get_results( "SELECT created_at, level, event, target_locale, data FROM $t WHERE " . self::where( $f ) . $wpdb->prepare( ' ORDER BY id DESC LIMIT %d OFFSET %d', self::PER_PAGE + 1, ( $page - 1 ) * self::PER_PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$more  = count( $rows ) > self::PER_PAGE;
		$rows  = array_slice( $rows, 0, self::PER_PAGE );
		$keep  = array_filter( array( 'log_topic' => $f['topic'], 'log_level' => $f['level'], 'log_lang' => $f['lang'] ) );

		echo '<h2 id="aitp-log">' . esc_html__( 'Log', 'ai-translator-for-translatepress' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '#aitp-log" class="aitp-log-filter"><input type="hidden" name="page" value="' . esc_attr( AITP_Admin::PAGE ) . '"><input type="hidden" name="tab" value="status">';
		self::select( 'log_topic', __( 'About', 'ai-translator-for-translatepress' ), array( '' => __( 'Everything', 'ai-translator-for-translatepress' ) ) + self::topics(), $f['topic'] );
		self::select(
			'log_level',
			__( 'Show', 'ai-translator-for-translatepress' ),
			array(
				''         => __( 'All lines', 'ai-translator-for-translatepress' ),
				'problems' => __( 'Warnings and errors', 'ai-translator-for-translatepress' ),
				'error'    => __( 'Errors only', 'ai-translator-for-translatepress' ),
			),
			$f['level']
		);
		self::select( 'log_lang', __( 'Language', 'ai-translator-for-translatepress' ), array( '' => __( 'All languages', 'ai-translator-for-translatepress' ) ) + $names, $f['lang'] );
		echo '<button class="button">' . esc_html__( 'Filter', 'ai-translator-for-translatepress' ) . '</button></form>';

		if ( ! $rows ) {
			echo '<p>' . esc_html( $keep || $page > 1 ? __( 'No line matches.', 'ai-translator-for-translatepress' ) : __( 'Nothing logged yet.', 'ai-translator-for-translatepress' ) ) . '</p>';
			return;
		}
		/* translators: %s: maximum number of rows */
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'aitp_export_log' ) + $keep, admin_url( 'admin-post.php' ) ), 'aitp_export_log' ) ) . '">' . esc_html__( 'Download as CSV', 'ai-translator-for-translatepress' ) . '</a> <span class="description">' . esc_html( sprintf( __( 'What the filter shows, newest first, at most %s lines. Keys and signatures are left out.', 'ai-translator-for-translatepress' ), number_format_i18n( self::MAX_ROWS ) ) ) . '</span></p>';

		$topics = self::topics();
		/* translators: %s: time zone, e.g. Europe/Paris */
		echo '<table class="widefat striped aitp-log"><thead><tr><th scope="col">' . esc_html( sprintf( __( 'Time (%s)', 'ai-translator-for-translatepress' ), wp_timezone_string() ) ) . '</th><th scope="col">' . esc_html__( 'About', 'ai-translator-for-translatepress' ) . '</th><th scope="col">' . esc_html__( 'Language', 'ai-translator-for-translatepress' ) . '</th><th scope="col">' . esc_html__( 'Details', 'ai-translator-for-translatepress' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $l ) {
			$topic = AITP_Log_Logic::topic( $l['event'] );
			echo '<tr class="aitp-level-' . esc_attr( $l['level'] ) . '"><td>' . esc_html( get_date_from_gmt( $l['created_at'], 'Y-m-d H:i:s' ) ) . '</td><td>' . esc_html( ( isset( $topics[ $topic ] ) ? $topics[ $topic ] . ' · ' : '' ) . self::level_label( $l['level'] ) ) . '<br><code>' . esc_html( $l['event'] ) . '</code></td><td>' . esc_html( isset( $names[ $l['target_locale'] ] ) ? $names[ $l['target_locale'] ] : $l['target_locale'] ) . '</td><td><code>' . esc_html( AITP_Log_Logic::summary( (string) $l['data'], 400 ) ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
		if ( $page > 1 || $more ) {
			echo '<p>';
			if ( $page > 1 ) {
				echo '<a class="button" href="' . esc_url( AITP_Admin::url( 'status', $keep + array( 'log_page' => $page - 1 ) ) . '#aitp-log' ) . '">' . esc_html__( 'Newer', 'ai-translator-for-translatepress' ) . '</a> ';
			}
			if ( $more ) {
				echo '<a class="button" href="' . esc_url( AITP_Admin::url( 'status', $keep + array( 'log_page' => $page + 1 ) ) . '#aitp-log' ) . '">' . esc_html__( 'Older', 'ai-translator-for-translatepress' ) . '</a>';
			}
			echo '</p>';
		}
	}

	/**
	 * @param string $name    Field.
	 * @param string $label   Label.
	 * @param array  $options Value => text.
	 * @param string $current Chosen value.
	 */
	private static function select( $name, $label, array $options, $current ) {
		echo '<label>' . esc_html( $label ) . ' <select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( $current, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label> ';
	}

	/** The download. */
	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ai-translator-for-translatepress' ), 403 );
		}
		check_admin_referer( 'aitp_export_log' );
		$f = self::filters( wp_unslash( $_GET ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=aitp-log-' . wp_date( 'Ymd-Hi' ) . '.csv' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		self::write( $out, $f );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * @param resource $out Where to.
	 * @param array    $f   Filters.
	 */
	private static function write( $out, array $f ) {
		global $wpdb;
		$t     = AITP_Schema::table( 'log' );
		$where = self::where( $f );
		$key   = AITP_Settings::api_key();
		AITP_Admin::csv_row( $out, array( 'time (' . wp_timezone_string() . ')', 'level', 'event', 'language', 'details' ) );
		$before = PHP_INT_MAX;
		for ( $n = 0; $n < self::MAX_ROWS; $n += self::CHUNK ) {
			$rows = (array) $wpdb->get_results( "SELECT id, created_at, level, event, target_locale, data FROM $t WHERE $where" . $wpdb->prepare( ' AND id < %d ORDER BY id DESC LIMIT %d', $before, self::CHUNK ), ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( $rows as $r ) {
				$before = (int) $r['id'];
				AITP_Admin::csv_row( $out, array( get_date_from_gmt( $r['created_at'], 'Y-m-d H:i:s' ), $r['level'], $r['event'], $r['target_locale'], AITP_Provider::without_secrets( AITP_Log_Logic::summary( (string) $r['data'] ), $key ) ) );
			}
			if ( count( $rows ) < self::CHUNK ) {
				break;
			}
		}
	}
}

<?php
/**
 * Start using this plugin in TranslatePress, and switch back (0.7.0, D02); automatic translation
 * paused while this plugin is deactivated (B15).
 *
 * Switching first keeps TranslatePress' whole automatic-translation option in aitp_switch_backup
 * (the last three, not autoloaded, never shown), then changes two keys only. A snapshot is taken
 * only when the current engine is not this plugin's, so a second switch never overwrites "the
 * engine before" with this one. Switching back writes the latest snapshot as it was and reads it
 * again key by key. Both directions write the option without TranslatePress' settings-page
 * sanitizer (AITP_Admin_Home::write_tp_settings()); nothing else of TranslatePress is touched.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Switch {

	const BACKUP   = 'aitp_switch_backup';
	const SWITCHED = 'aitp_switched'; // Set by a switch from here, removed by switching back: a change made elsewhere shows a banner.
	const PAUSED   = 'aitp_mt_paused';
	const KEEP     = 3;

	/** @return array TranslatePress' automatic-translation option. */
	private static function tp() {
		$mt = get_option( 'trp_machine_translation_settings', array() );
		return is_array( $mt ) ? $mt : array();
	}

	/** @return array[] Snapshots, oldest first: {at, settings, label, plugin}. */
	public static function backups() {
		$b = get_option( self::BACKUP, array() );
		return is_array( $b ) ? array_values( array_filter( $b, 'is_array' ) ) : array();
	}

	/** @return array|null Latest snapshot. */
	public static function latest() {
		$b = self::backups();
		return $b ? end( $b ) : null;
	}

	/** @return string Engine of the latest snapshot ('' none). */
	public static function backup_engine() {
		$l = self::latest();
		return $l && isset( $l['settings']['translation-engine'] ) ? (string) $l['settings']['translation-engine'] : '';
	}

	/** @return array<string,string> Engines TranslatePress offers now: id => name. */
	private static function engines() {
		$out = array();
		foreach ( (array) apply_filters( 'trp_machine_translation_engines', array() ) as $e ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress hook.
			if ( is_array( $e ) && isset( $e['value'] ) ) {
				$out[ (string) $e['value'] ] = isset( $e['label'] ) ? wp_strip_all_tags( (string) $e['label'] ) : (string) $e['value'];
			}
		}
		return $out;
	}

	/**
	 * What switching back returns to, in words.
	 *
	 * @param array|null $snap Snapshot (default: latest).
	 * @return string
	 */
	public static function backup_label( $snap = null ) {
		$snap = $snap === null ? self::latest() : $snap;
		if ( ! $snap ) {
			return '';
		}
		$eng = isset( $snap['settings']['translation-engine'] ) ? (string) $snap['settings']['translation-engine'] : '';
		$on  = isset( $snap['settings']['machine-translation'] ) && $snap['settings']['machine-translation'] === 'yes';
		if ( ! $on || $eng === '' ) {
			return __( 'the old settings (no automatic translation)', 'ai-translator-for-translatepress' );
		}
		$all = self::engines();
		if ( isset( $all[ $eng ] ) ) {
			return $all[ $eng ];
		}
		return ! empty( $snap['label'] ) ? (string) $snap['label'] : $eng;
	}

	/** @return bool The latest snapshot had automatic translation on. */
	public static function backup_translates() {
		$l = self::latest();
		return $l && isset( $l['settings']['machine-translation'] ) && $l['settings']['machine-translation'] === 'yes' && ! empty( $l['settings']['translation-engine'] );
	}

	/**
	 * The old engine can be selected again: TranslatePress offers it (its plugin is active).
	 *
	 * @return bool
	 */
	public static function backup_available() {
		$eng = self::backup_engine();
		return $eng === '' || ! self::backup_translates() || isset( self::engines()[ $eng ] );
	}

	/** @return string Name of the old engine's plugin, as kept with the snapshot ('' unknown). */
	public static function backup_plugin() {
		$l = self::latest();
		return $l && ! empty( $l['plugin'] ) ? (string) $l['plugin'] : '';
	}

	/**
	 * Start using this plugin: snapshot (when another engine is selected), then engine and
	 * automatic translation on, in one write.
	 *
	 * @return bool Written as asked.
	 */
	public static function switch_to() {
		$mt  = self::tp();
		$eng = isset( $mt['translation-engine'] ) ? (string) $mt['translation-engine'] : '';
		if ( $eng !== AITP_TP_ENGINE ) {
			$all = self::engines();
			$b   = self::backups();
			$b[] = array(
				'at'       => time(),
				'settings' => $mt,
				'label'    => isset( $all[ $eng ] ) ? $all[ $eng ] : $eng,
				'plugin'   => AITP_Selfcheck::engine_plugin_name( $eng ),
			);
			update_option( self::BACKUP, array_slice( $b, -self::KEEP ), false );
		}
		$mt['translation-engine']  = AITP_TP_ENGINE;
		$mt['machine-translation'] = 'yes';
		AITP_Admin_Home::write_tp_settings( $mt );
		update_option( self::SWITCHED, 1, false );
		delete_option( self::PAUSED );
		$now = self::tp();
		return isset( $now['translation-engine'], $now['machine-translation'] ) && $now['translation-engine'] === AITP_TP_ENGINE && $now['machine-translation'] === 'yes';
	}

	/**
	 * Write the latest snapshot back and read it again.
	 *
	 * @return array{ok:bool,reason:string,mismatch:string[]} reason: no_backup | plugin_off | ''.
	 */
	public static function switch_back() {
		$snap = self::latest();
		if ( ! $snap ) {
			return array( 'ok' => false, 'reason' => 'no_backup', 'mismatch' => array() );
		}
		if ( ! self::backup_available() ) {
			return array( 'ok' => false, 'reason' => 'plugin_off', 'mismatch' => array() );
		}
		$want = is_array( $snap['settings'] ) ? $snap['settings'] : array();
		AITP_Admin_Home::write_tp_settings( $want );
		$mismatch = AITP_Home_Logic::changed_keys( $want, self::tp() );
		delete_option( self::SWITCHED );
		delete_option( self::PAUSED );
		return array( 'ok' => ! $mismatch, 'reason' => '', 'mismatch' => $mismatch );
	}

	/**
	 * B15. Deactivated while TranslatePress still uses this engine: TranslatePress would fall back
	 * to its own paid AI (sites with a licence lose credit quietly). Switch its automatic
	 * translation off and remember that. The old engine is not selected again: deactivating for
	 * a moment while troubleshooting is common, and that would make the old engine translate and
	 * write without anyone knowing.
	 */
	public static function on_deactivate() {
		$mt = self::tp();
		if ( isset( $mt['translation-engine'], $mt['machine-translation'] ) && $mt['translation-engine'] === AITP_TP_ENGINE && $mt['machine-translation'] === 'yes' ) {
			$mt['machine-translation'] = 'no';
			AITP_Admin_Home::write_tp_settings( $mt );
			update_option( self::PAUSED, time(), false );
		}
	}

	/** Activated again: automatic translation back on if TranslatePress still has this engine. */
	public static function on_activate() {
		if ( ! get_option( self::PAUSED ) ) {
			return;
		}
		delete_option( self::PAUSED );
		$mt = self::tp();
		if ( isset( $mt['translation-engine'] ) && $mt['translation-engine'] === AITP_TP_ENGINE && ( ! isset( $mt['machine-translation'] ) || $mt['machine-translation'] !== 'yes' ) ) {
			$mt['machine-translation'] = 'yes';
			AITP_Admin_Home::write_tp_settings( $mt );
		}
	}
}

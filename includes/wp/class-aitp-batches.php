<?php
/**
 * Records of repair batches (what a batch reset, which pages it queued, how it ended), one
 * row per batch.
 *
 * Until 0.7.0 they lived in one option that kept the newest 200 only: older batches then
 * looked "cut off", and the test-journal boundary of each batch was lost. The backup rows
 * (table aitp_repair) stay the source for counts and rollbacks; these records add what the
 * rows cannot tell.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Batches {

	/**
	 * Records, newest first.
	 *
	 * @param int $since Only records made since this Unix time (0: all).
	 * @param int $limit Only the newest ones (0: all).
	 * @param int $id    Only this batch (0: all).
	 * @param bool $sure Throw AITP_Db_Error when the database does not answer (else: no records).
	 * @return array<int,array> batch id => info
	 */
	public static function all( $since = 0, $limit = 0, $id = 0, $sure = false ) {
		global $wpdb;
		$out = array();
		$w   = array( '1=1' );
		if ( $id ) {
			$w[] = $wpdb->prepare( 'id = %d', (int) $id );
		}
		if ( $since ) {
			$w[] = $wpdb->prepare( 'created_at >= %s', gmdate( 'Y-m-d H:i:s', (int) $since ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( 'SELECT id, info FROM ' . AITP_Schema::table( 'batches' ) . ' WHERE ' . implode( ' AND ', $w ) . ' ORDER BY id DESC' . ( $limit ? ' LIMIT ' . (int) $limit : '' ), ARRAY_A );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		foreach ( $rows as $r ) {
			$info = json_decode( (string) $r['info'], true );
			if ( is_array( $info ) ) {
				$out[ (int) $r['id'] ] = $info;
			}
		}
		return $out;
	}

	/**
	 * @param int  $id   Batch id.
	 * @param bool $sure Throw AITP_Db_Error when the database does not answer (else: null, as without a record).
	 * @return array|null
	 */
	public static function get( $id, $sure = false ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT info FROM ' . AITP_Schema::table( 'batches' ) . ' WHERE id = %d', (int) $id ) );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		$info = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $info ) ? $info : null;
	}

	/**
	 * Write a record (whole).
	 *
	 * @param int   $id   Batch id.
	 * @param array $info Info.
	 */
	public static function save( $id, array $info ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . AITP_Schema::table( 'batches' ) . ' (id, state, auto, info, created_at, updated_at) VALUES (%d, %s, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE state = VALUES(state), auto = VALUES(auto), info = VALUES(info), updated_at = VALUES(updated_at)',
				(int) $id,
				isset( $info['state'] ) ? (string) $info['state'] : 'done',
				empty( $info['auto'] ) ? 0 : 1,
				(string) wp_json_encode( $info ),
				self::created( $id, $info ),
				$now
			)
		);
	}

	/**
	 * Add a record unless there is one (upgrade from the option).
	 *
	 * @param int   $id   Batch id.
	 * @param array $info Info.
	 */
	public static function insert_missing( $id, array $info ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . AITP_Schema::table( 'batches' ) . ' (id, state, auto, info, created_at, updated_at) VALUES (%d, %s, %d, %s, %s, %s)',
				(int) $id,
				isset( $info['state'] ) ? (string) $info['state'] : 'done',
				empty( $info['auto'] ) ? 0 : 1,
				(string) wp_json_encode( $info ),
				self::created( $id, $info ),
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * Batches of the auto repair that were reset but never judged (the request that reset
	 * them ended before the auto repair took them on), oldest first.
	 *
	 * @param int $except Batch the auto repair is working on.
	 * @return array<int,array> batch id => info
	 */
	public static function auto_unjudged( $except = 0 ) {
		global $wpdb;
		$out = array();
		$old = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Only batches with backup rows: a record whose request ended before the first row was backed
		// up changed nothing (there is nothing to judge or roll back).
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT b.id, b.state, b.info, b.updated_at FROM ' . AITP_Schema::table( 'batches' ) . " b WHERE b.auto = 1 AND b.id <> %d AND (b.state = 'done' OR (b.state = 'running' AND b.updated_at < %s)) AND EXISTS (SELECT 1 FROM " . AITP_Schema::table( 'repair' ) . ' r WHERE r.batch = b.id) ORDER BY b.id DESC LIMIT 20', (int) $except, $old ), ARRAY_A );
		foreach ( array_reverse( $rows ) as $r ) {
			$info = json_decode( (string) $r['info'], true );
			if ( is_array( $info ) && empty( $info['auto_result'] ) && empty( $info['rolled_back'] ) ) {
				$out[ (int) $r['id'] ] = $info;
			}
		}
		return $out;
	}

	/**
	 * Batches made since a time and not rolled back, newest first.
	 *
	 * @param int  $since     Unix time.
	 * @param bool $auto_only Only batches of the auto repair.
	 * @param bool $waiting   Also those rolled back but for rows a later batch had changed again.
	 * @param bool $sure      Throw AITP_Db_Error when the database does not answer (else: no batches).
	 * @return int[]
	 */
	public static function since( $since, $auto_only = false, $waiting = false, $sure = false ) {
		global $wpdb;
		$out  = array();
		$back = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, info FROM ' . AITP_Schema::table( 'batches' ) . ' WHERE created_at >= %s' . ( $auto_only ? ' AND auto = 1' : '' ) . ' ORDER BY id DESC', gmdate( 'Y-m-d H:i:s', (int) $since ) ), ARRAY_A );
		if ( $sure ) {
			AITP_Db_Error::check();
		}
		foreach ( $rows as $r ) {
			$info = json_decode( (string) $r['info'], true );
			if ( ! is_array( $info ) || empty( $info['rolled_back'] ) ) {
				$out[] = (int) $r['id'];
			} else {
				$back[] = (int) $r['id'];
			}
		}
		foreach ( $waiting ? array_chunk( $back, 500 ) : array() as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$out = array_merge( $out, array_map( 'intval', (array) $wpdb->get_col( 'SELECT DISTINCT batch FROM ' . AITP_Schema::table( 'repair' ) . " WHERE restored = '' AND batch IN (" . implode( ',', $chunk ) . ')' ) ) );
			if ( $sure ) {
				AITP_Db_Error::check();
			}
		}
		rsort( $out );
		return $out;
	}

	/** @param int $id Batch id. */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( AITP_Schema::table( 'batches' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * @param int   $id   Batch id (milliseconds since 1970).
	 * @param array $info Info.
	 * @return string
	 */
	private static function created( $id, array $info ) {
		$t = ! empty( $info['time'] ) ? (int) $info['time'] : (int) floor( (int) $id / 1000 );
		return gmdate( 'Y-m-d H:i:s', $t > 0 ? $t : time() );
	}
}

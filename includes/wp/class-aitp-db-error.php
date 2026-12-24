<?php
/**
 * The database did not answer. That is not the same as "there is nothing": code that would act on
 * the difference (count a backup as used up, forget a run, hand texts out twice) calls check()
 * right after a read. WordPress itself gives back an empty list in both cases.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Db_Error extends RuntimeException {

	/**
	 * Go on only when the last query was answered. Call it at once: the next query clears the error.
	 *
	 * @throws AITP_Db_Error When it was not.
	 */
	public static function check() {
		global $wpdb;
		if ( (string) $wpdb->last_error !== '' ) {
			throw new self( (string) $wpdb->last_error );
		}
	}

	/**
	 * The same after a change.
	 *
	 * @param int|bool $result What query(), insert() or update() gave back: false = not saved.
	 * @throws AITP_Db_Error When it was not saved.
	 */
	public static function saved( $result ) {
		global $wpdb;
		if ( $result === false ) {
			throw new self( (string) $wpdb->last_error !== '' ? (string) $wpdb->last_error : 'not saved' );
		}
	}
}

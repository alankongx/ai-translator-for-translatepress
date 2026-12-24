<?php
/**
 * WordPress implementations of the core storage interfaces.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

final class AITP_WP_Cache implements AITP_Cache_Store {
	/** @var array<string,string|null> Read ahead by prime(); each is used once. */
	private $ahead = array();

	/**
	 * Read many entries with few queries; the next get() of each answers from here.
	 *
	 * @param string[] $keys Keys.
	 */
	public function prime( array $keys ) {
		global $wpdb;
		$this->ahead = array();
		foreach ( array_chunk( array_values( array_unique( $keys ) ), 200 ) as $part ) {
			$this->ahead += array_fill_keys( $part, null );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ckey, translation FROM ' . AITP_Schema::table( 'cache' ) . ' WHERE ckey IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$this->ahead[ $r['ckey'] ] = (string) $r['translation'];
			}
		}
	}
	public function get( $key ) {
		global $wpdb;
		if ( array_key_exists( $key, $this->ahead ) ) {
			$v = $this->ahead[ $key ];
			unset( $this->ahead[ $key ] );
			return $v;
		}
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT translation FROM ' . AITP_Schema::table( 'cache' ) . ' WHERE ckey = %s', $key ) );
		return is_string( $v ) ? $v : null;
	}
	public function set( $key, $target_locale, $text ) {
		global $wpdb;
		unset( $this->ahead[ $key ] );
		$wpdb->replace(
			AITP_Schema::table( 'cache' ),
			array(
				'ckey'          => $key,
				'target_locale' => (string) $target_locale,
				'translation'   => (string) $text,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
	}
	public function delete( $key ) {
		global $wpdb;
		unset( $this->ahead[ $key ] );
		$wpdb->delete( AITP_Schema::table( 'cache' ), array( 'ckey' => $key ), array( '%s' ) );
	}
}

final class AITP_WP_Failures implements AITP_Failure_Store {
	/** @var array<string,int> Next try per key, read ahead by prime(); each is used once. */
	private $ahead = array();

	/**
	 * "Out of time" holds a text back only while a visitor waits: a background visit has the
	 * time to ask twice.
	 *
	 * @return string SQL condition.
	 */
	private static function binding() {
		return AITP_Plugin::visitor_waits() ? '1 = 1' : "reason <> 'deferred'";
	}

	/**
	 * Read many entries with few queries; the next held() of each answers from here.
	 *
	 * @param string[] $keys Keys.
	 */
	public function prime( array $keys ) {
		global $wpdb;
		$this->ahead = array();
		foreach ( array_chunk( array_values( array_unique( $keys ) ), 200 ) as $part ) {
			$this->ahead += array_fill_keys( $part, 0 );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT fkey, next_retry_at FROM ' . AITP_Schema::table( 'failures' ) . ' WHERE ' . self::binding() . ' AND fkey IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$this->ahead[ $r['fkey'] ] = (int) $r['next_retry_at'];
			}
		}
	}
	public function held( $fkey ) {
		global $wpdb;
		if ( array_key_exists( $fkey, $this->ahead ) ) {
			$next = $this->ahead[ $fkey ];
			unset( $this->ahead[ $fkey ] );
			return $next > time();
		}
		$next = $wpdb->get_var( $wpdb->prepare( 'SELECT next_retry_at FROM ' . AITP_Schema::table( 'failures' ) . ' WHERE ' . self::binding() . ' AND fkey = %s', $fkey ) );
		return $next !== null && (int) $next > time();
	}
	public function failed( $fkey, array $info ) {
		global $wpdb;
		$t        = AITP_Schema::table( 'failures' );
		$attempts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT attempts FROM $t WHERE fkey = %s", $fkey ) ) + 1;
		$wpdb->replace(
			$t,
			array(
				'fkey'          => $fkey,
				'source_locale' => isset( $info['source_locale'] ) ? (string) $info['source_locale'] : '',
				'target_locale' => isset( $info['target_locale'] ) ? (string) $info['target_locale'] : '',
				'reason'        => isset( $info['reason'] ) ? substr( (string) $info['reason'], 0, 64 ) : '',
				'excerpt'       => isset( $info['excerpt'] ) ? (string) $info['excerpt'] : '',
				'attempts'      => $attempts,
				'next_retry_at' => time() + AITP_Translator::backoff_seconds( $attempts ),
				'updated_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
		);
	}
	public function clear( $fkey ) {
		global $wpdb;
		$wpdb->delete( AITP_Schema::table( 'failures' ), array( 'fkey' => $fkey ), array( '%s' ) );
	}
}

final class AITP_WP_Review implements AITP_Review_Store {
	public function add( array $row ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . AITP_Schema::table( 'review' ) . ' (source_locale, target_locale, original, original_hash, translation, translation_hash, flags, saved, status, created_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
				(string) $row['source_locale'],
				(string) $row['target_locale'],
				(string) $row['original'],
				sha1( (string) $row['original'] ),
				(string) $row['translation'],
				sha1( (string) $row['translation'] ),
				substr( implode( ',', (array) $row['flags'] ), 0, 255 ),
				! empty( $row['saved'] ) ? 1 : 0,
				'open',
				current_time( 'mysql', true )
			)
		);
	}
}

final class AITP_WP_Log implements AITP_Log {
	public function log( $level, $event, array $data ) {
		global $wpdb;
		if ( $event === 'call' && isset( $data['stop_reason'] ) && $data['stop_reason'] === 'month_cap' && empty( $data['requests'] ) && empty( $data['translated'] ) ) {
			// The monthly limit can last for weeks and every page view with new text comes here: one line an hour per language.
			$k = 'aitp_mc_' . md5( isset( $data['target'] ) ? (string) $data['target'] : '' );
			if ( get_transient( $k ) ) {
				return;
			}
			set_transient( $k, 1, HOUR_IN_SECONDS );
		}
		$wpdb->insert(
			AITP_Schema::table( 'log' ),
			array(
				'created_at'    => current_time( 'mysql', true ),
				'level'         => (string) $level,
				'event'         => (string) $event,
				'target_locale' => isset( $data['target'] ) ? (string) $data['target'] : '',
				'data'          => (string) wp_json_encode( $data ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
	}
}

final class AITP_WP_Option_State implements AITP_State_Store {
	/** @var string */
	private $name;
	public function __construct( $name ) {
		$this->name = $name;
	}
	public function get() {
		wp_cache_delete( $this->name, 'options' );
		$v = get_option( $this->name, array() );
		return is_array( $v ) ? $v : array();
	}
	public function set( array $state ) {
		update_option( $this->name, $state, false );
	}
}

final class AITP_WP_Caps implements AITP_Caps_Store {
	public function get( $fingerprint ) {
		$all = get_option( 'aitp_caps', array() );
		return is_array( $all ) && isset( $all[ $fingerprint ] ) && is_array( $all[ $fingerprint ] ) ? $all[ $fingerprint ] : null;
	}
	public function set( $fingerprint, array $caps ) {
		$all = get_option( 'aitp_caps', array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $fingerprint ] = $caps;
		update_option( 'aitp_caps', $all, false );
	}

	/** Forget what was learned about every endpoint (settings saved, connection test). */
	public static function clear() {
		delete_option( 'aitp_caps' );
	}
}

/**
 * Tokens used per day and target language (option aitp_usage, not autoloaded). Shown on the
 * status tab so the owner can compare with the provider's bill, and counted against the monthly
 * limit (AITP_Spend). An estimate: the provider's console is authoritative.
 */
final class AITP_WP_Usage implements AITP_Usage_Store {

	const OPTION = 'aitp_usage';
	const DAYS   = 62;

	public function add( $target_locale, array $usage ) {
		global $wpdb;
		$loc   = substr( preg_replace( '~[^A-Za-z0-9_@-]~', '', (string) $target_locale ), 0, 32 );
		$price = AITP_Spend::price();
		// Page views end their calls at the same time: one after the other reads and writes the
		// record, so none is lost (the monthly limit counts on it). Without the lock (some hosts
		// do not offer it) it is written all the same.
		$lock = 'aitp_usage_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . $wpdb->prefix );
		$got  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) === '1'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( self::OPTION, 'options' ); // This request may have read it before another one wrote.
		wp_cache_delete( 'notoptions', 'options' );
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$day = gmdate( 'Y-m-d' );
		$row = isset( $all[ $day ][ $loc ] ) && is_array( $all[ $day ][ $loc ] ) ? $all[ $day ][ $loc ] : array();

		$all[ $day ][ $loc ] = AITP_Spend_Logic::add( $row, $usage, $price );
		ksort( $all );
		while ( count( $all ) > self::DAYS ) {
			array_shift( $all );
		}
		if ( get_option( self::OPTION, null ) === null ) {
			add_option( self::OPTION, $all, '', false );
		} else {
			update_option( self::OPTION, $all, false );
		}
		if ( $got ) {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Totals per day for the last $days days (UTC), newest first.
	 *
	 * @param int $days Days.
	 * @return array<string,array{input:int,output:int,thinking:int,requests:int}>
	 */
	public static function recent( $days = 7 ) {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$out = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$day = gmdate( 'Y-m-d', time() - $i * 86400 );
			$sum = array( 'input' => 0, 'output' => 0, 'thinking' => 0, 'requests' => 0 );
			if ( isset( $all[ $day ] ) && is_array( $all[ $day ] ) ) {
				foreach ( $all[ $day ] as $row ) {
					foreach ( $sum as $k => $_ ) {
						$sum[ $k ] += isset( $row[ $k ] ) ? (int) $row[ $k ] : 0;
					}
				}
			}
			$out[ $day ] = $sum;
		}
		return $out;
	}
}

/**
 * Daily character quota shared with TranslatePress ("Limit machine translation / characters
 * per day" in TranslatePress settings).
 *
 * Bytes are reserved atomically (TranslatePress' own counter, updated with SELECT … FOR
 * UPDATE) before a request is sent, so parallel page views cannot overshoot the limit.
 * Bytes of requests that were never processed are given back.
 */
final class AITP_TP_Quota implements AITP_Quota {

	/** @var object TRP_Machine_Translator_Logger */
	private $logger;

	/** @param object $logger TranslatePress machine translator logger. */
	public function __construct( $logger ) {
		$this->logger = $logger;
	}

	/** @return int */
	public static function limit() {
		$mt = get_option( 'trp_machine_translation_settings', array() );
		return isset( $mt['machine_translation_limit'] ) && $mt['machine_translation_limit'] !== '' ? (int) $mt['machine_translation_limit'] : 1000000;
	}

	/** @return int Used today; TranslatePress sets the stored number back to 0 only at the first translation of a new day. */
	public static function used_today() {
		$mt = get_option( 'trp_machine_translation_settings', array() );
		$on = isset( $mt['machine_translation_counter_date'] ) ? (string) $mt['machine_translation_counter_date'] : '';
		return $on !== '' && $on !== gmdate( 'Y-m-d' ) ? 0 : AITP_Queue::tp_counter(); // From the database: get_option() may know an old number.
	}

	/**
	 * TranslatePress counts in the database, past the object cache, and sets the number back to 0 with
	 * update_option() on a new day. A persistent object cache (LiteSpeed, Redis) still holds the 0 of
	 * the day before, so WordPress finds nothing to change and writes nothing: the number only grows,
	 * and after some days automatic translation stops for good. Written here in that case.
	 *
	 * @param mixed $value New value.
	 * @param mixed $old   Value as far as the cache knows.
	 * @return mixed
	 */
	public static function write_counter( $value, $old ) {
		global $wpdb;
		if ( $value === $old ) {
			$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => 'trp_machine_translation_counter' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $value;
	}

	public function reserve( $bytes ) {
		$bytes = (int) $bytes;
		if ( $bytes <= 0 ) {
			return true;
		}
		$new = (int) $this->logger->increase_counter_with_value( $bytes );
		if ( $new > self::limit() ) {
			$this->logger->increase_counter_with_value( -$bytes );
			return false;
		}
		return true;
	}

	public function commit( $bytes ) {
		if ( method_exists( $this->logger, 'count_machine_translated_characters' ) ) {
			$this->logger->count_machine_translated_characters( (int) $bytes );
		}
	}

	public function release( $bytes ) {
		$bytes   = (int) $bytes;
		$current = (int) $this->logger->get_current_counter();
		$give    = min( $bytes, max( 0, $current ) ); // The counter may have been reset at midnight.
		if ( $give > 0 ) {
			$this->logger->increase_counter_with_value( -$give );
		}
	}
}

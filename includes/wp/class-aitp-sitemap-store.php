<?php
/**
 * Storage of the multilingual sitemap sync.
 *
 * The three tables and the option are those of the stand-alone plugin "Alan Multilingual
 * Sitemap Sync" 1.1.0, names and columns unchanged (amss_maps, amss_routes, amss_events,
 * option amss_schema = 2): a site that used it keeps its records, and can go back to it.
 * InnoDB only: one "control" row of amss_maps is locked by every writer, and its
 * `signature` column holds the mode ('1' = dates are synced, anything else = observe).
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Sitemap_Store {

	/** Value of the option amss_schema this code reads and writes. */
	const SCHEMA = '2';

	/** @var wpdb */
	private $db;

	/** @var string */
	private $maps;

	/** @var string */
	private $routes;

	/** @var string */
	private $events;

	public function __construct() {
		global $wpdb;
		$this->db     = $wpdb;
		$prefix       = $wpdb->prefix . 'amss_';
		$this->maps   = $prefix . 'maps';
		$this->routes = $prefix . 'routes';
		$this->events = $prefix . 'events';
	}

	/** @return string[] Table names: maps, routes, events. */
	public function tables() {
		return array( 'maps' => $this->maps, 'routes' => $this->routes, 'events' => $this->events );
	}

	/**
	 * Create the tables (a site that never had the stand-alone plugin). The mode of an
	 * existing control row is kept.
	 *
	 * @throws AITP_Sitemap_Failure need_innodb, db_write, upgrade_failed.
	 */
	public function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collation = $this->db->get_charset_collate();
		$schemas   = array(
			$this->maps   => 'map_id char(64) NOT NULL,
                address text NOT NULL,
                catalog char(64) NOT NULL,
                signature char(64) NOT NULL,
                touched bigint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (map_id)',
			$this->routes => 'map_id char(64) NOT NULL,
                route_id char(64) NOT NULL,
                url_hash char(64) NOT NULL,
                url text NOT NULL,
                lang varchar(40) NOT NULL,
                original_url text NOT NULL,
                base_time bigint unsigned NOT NULL,
                PRIMARY KEY  (map_id,route_id),
                KEY url_hash (url_hash),
                KEY route_id (route_id)',
			$this->events => 'event_id bigint unsigned NOT NULL AUTO_INCREMENT,
                batch char(36) NOT NULL,
                route_id char(64) NOT NULL,
                url text NOT NULL,
                lang varchar(40) NOT NULL,
                original_url text NOT NULL,
                stamp bigint unsigned NOT NULL,
                day_only tinyint unsigned NOT NULL DEFAULT 0,
                prior_hash char(64) NOT NULL,
                body_hash char(64) NOT NULL,
                evidence varchar(128) NOT NULL,
                actor bigint unsigned NOT NULL,
                recorded bigint unsigned NOT NULL,
                revoked bigint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (event_id),
                KEY batch (batch),
                KEY current_route (route_id,revoked,stamp)',
		);
		foreach ( $schemas as $table => $schema ) {
			dbDelta( "CREATE TABLE $table (\n$schema\n) ENGINE=InnoDB $collation;" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$engine = $this->db->get_var( $this->db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
			if ( $engine !== 'InnoDB' ) {
				throw new AITP_Sitemap_Failure( 'need_innodb' );
			}
		}
		$this->run( "INSERT IGNORE INTO $this->maps (map_id,address,catalog,signature) VALUES ('control','','','0')" );
		$this->upgrade();
	}

	/**
	 * Tables written by the stand-alone plugin 1.0.x get the column that says a record is
	 * known to the day only. Nothing is removed; 1.0.x still reads and writes the table.
	 * The events table is copied first when $backup is set.
	 *
	 * @param bool $backup Copy amss_events to amss_events_bak1 before the change.
	 * @throws AITP_Sitemap_Failure upgrade_failed.
	 */
	public function upgrade( $backup = false ) {
		$sql = "SHOW COLUMNS FROM $this->events LIKE 'day\\_only'";
		if ( ! $this->read( $sql ) ) {
			if ( $backup ) {
				$copy = $this->events . '_bak1';
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
				if ( ! $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $copy ) ) ) ) {
					if ( $this->db->query( "CREATE TABLE $copy LIKE $this->events" ) === false || $this->db->query( "INSERT INTO $copy SELECT * FROM $this->events" ) === false ) {
						throw new AITP_Sitemap_Failure( 'upgrade_failed' );
					}
				}
				// phpcs:enable
			}
			// A second request doing the same is harmless when the column is there on the recheck.
			$this->db->query( "ALTER TABLE $this->events ADD COLUMN day_only tinyint unsigned NOT NULL DEFAULT 0 AFTER stamp" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			if ( ! $this->read( $sql ) ) {
				throw new AITP_Sitemap_Failure( 'upgrade_failed' );
			}
		}
		update_option( 'amss_schema', self::SCHEMA, false );
		if ( get_option( 'amss_schema' ) !== self::SCHEMA ) {
			throw new AITP_Sitemap_Failure( 'upgrade_failed' );
		}
	}

	/**
	 * @param string $sql Statement.
	 * @return int Rows affected.
	 * @throws AITP_Sitemap_Failure db_write.
	 */
	private function run( $sql ) {
		$result = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the callers.
		if ( $result === false ) {
			throw new AITP_Sitemap_Failure( 'db_write' );
		}
		return (int) $result;
	}

	/**
	 * @param string $sql Query.
	 * @return array<int,array<string,string>>
	 * @throws AITP_Sitemap_Failure db_read.
	 */
	private function read( $sql ) {
		$result = $this->db->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the callers.
		if ( $this->db->last_error || ! is_array( $result ) ) {
			throw new AITP_Sitemap_Failure( 'db_read' );
		}
		return $result;
	}

	/**
	 * Run $fn as the only writer.
	 *
	 * @param callable $fn Work.
	 * @return mixed What $fn returns.
	 * @throws Throwable Whatever $fn throws, after the rollback.
	 */
	private function transaction( $fn ) {
		$this->run( 'START TRANSACTION' );
		try {
			if ( ! $this->read( "SELECT map_id FROM $this->maps WHERE map_id='control' FOR UPDATE" ) ) {
				throw new AITP_Sitemap_Failure( 'no_control' );
			}
			$result = $fn();
			$this->run( 'COMMIT' );
			return $result;
		} catch ( Throwable $e ) {
			$this->db->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}
	}

	/** @return bool Whether dates are synced (false = observe: the sitemap is left as it is). */
	public function active() {
		$row = $this->read( "SELECT signature FROM $this->maps WHERE map_id='control'" );
		return ( isset( $row[0]['signature'] ) ? $row[0]['signature'] : '0' ) === '1';
	}

	/** @param bool $on Sync dates (true) or observe (false). */
	public function mode( $on ) {
		$this->transaction(
			function () use ( $on ) {
				$this->run( "UPDATE $this->maps SET signature='" . ( $on ? '1' : '0' ) . "' WHERE map_id='control'" );
				if ( $on ) {
					$this->refresh();
				} else {
					$this->run( "UPDATE $this->maps SET signature='', touched=0 WHERE map_id<>'control'" );
				}
			}
		);
	}

	/** @return array<string,int|string> Route id => accepted date (int: to the second; "YYYY-MM-DD": to the day). */
	public function dates() {
		$dates = array();
		foreach ( $this->read( 'SELECT e.route_id,e.stamp,e.day_only ' . $this->latest() ) as $row ) {
			$dates[ $row['route_id'] ] = $row['day_only'] ? AITP_Sitemap_Logic::format_stamp( $row['stamp'], true ) : (int) $row['stamp'];
		}
		return $dates;
	}

	/**
	 * The current record of every route. review() only appends newer evidence or the exact
	 * time of a day already recorded, so the highest event id is the current one (it also
	 * tells an exact 00:00:00Z from a day).
	 *
	 * @return string SQL from "FROM".
	 */
	private function latest() {
		return "FROM $this->events e JOIN
            (SELECT MAX(event_id) AS last_id FROM $this->events WHERE revoked=0 GROUP BY route_id) current_rows
            ON e.event_id=current_rows.last_id";
	}

	/** @return array<int,array<string,string>> Sitemap files seen: map_id, address, catalog, signature, touched. */
	public function maps() {
		return $this->read( "SELECT * FROM $this->maps WHERE map_id<>'control' ORDER BY address" );
	}

	/** @return array<int,array{lang:string,n:string}> Translated addresses per language. */
	public function stats() {
		return $this->read( "SELECT lang,COUNT(DISTINCT route_id) AS n FROM $this->routes GROUP BY lang ORDER BY lang" );
	}

	/**
	 * @param int $limit Batches.
	 * @return array<int,array<string,string>> Latest first: batch, created, n, undone, actor, evidence (one of the batch).
	 */
	public function history( $limit = 20 ) {
		return $this->read(
			"SELECT batch,MAX(recorded) AS created,COUNT(*) AS n,MAX(revoked) AS undone,MAX(actor) AS actor,MIN(evidence) AS evidence
            FROM $this->events GROUP BY batch ORDER BY MAX(event_id) DESC LIMIT " . (int) $limit
		);
	}

	/**
	 * Rows for a download, in the columns of the import template.
	 *
	 * @param bool $catalog True: every translated address seen (to fill in); false: the current records.
	 * @return Generator<int,string[]>
	 */
	public function export( $catalog = false ) {
		$offset = 0;
		do {
			$rows = $this->read(
				$catalog
				? "SELECT url,lang FROM $this->routes ORDER BY map_id,route_id LIMIT 500 OFFSET $offset"
				: 'SELECT e.* ' . $this->latest() . " ORDER BY e.event_id LIMIT 500 OFFSET $offset"
			);
			foreach ( $rows as $r ) {
				yield $catalog
					? array( $r['url'], $r['lang'], '', '', '', '', '' )
					: array( $r['url'], $r['lang'], AITP_Sitemap_Logic::format_stamp( $r['stamp'], $r['day_only'] ), $r['prior_hash'], $r['body_hash'], $r['evidence'], 'YES' );
			}
			$offset += 500;
		} while ( count( $rows ) === 500 );
	}

	/**
	 * Remember the translated addresses of one sitemap file. Nothing is written when the
	 * file lists the same addresses as last time: a request alone never updates a file.
	 *
	 * @param string $address Address of the sitemap file.
	 * @param array  $routes  Route id => url, lang, source, base.
	 */
	public function observe( $address, $routes ) {
		if ( ! $routes || ! $address ) {
			return;
		}
		ksort( $routes );
		$id     = hash( 'sha256', $address );
		$digest = hash( 'sha256', serialize( $routes ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- same value as the stand-alone plugin stored.
		$select = $this->db->prepare( "SELECT catalog FROM $this->maps WHERE map_id=%s", $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$same   = function () use ( $select, $digest ) {
			$row = $this->read( $select );
			return ( isset( $row[0]['catalog'] ) ? $row[0]['catalog'] : null ) === $digest;
		};
		if ( $same() ) {
			return;
		}
		$this->transaction(
			function () use ( $same, $id, $address, $digest, $routes ) {
				if ( $same() ) {
					return;
				}
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->run(
					$this->db->prepare(
						"INSERT INTO $this->maps (map_id,address,catalog,signature) VALUES (%s,%s,%s,'')
                ON DUPLICATE KEY UPDATE catalog=VALUES(catalog)",
						$id,
						$address,
						$digest
					)
				);
				$this->run( $this->db->prepare( "DELETE FROM $this->routes WHERE map_id=%s", $id ) );
				// phpcs:enable
				foreach ( array_chunk( $routes, 100, true ) as $group ) {
					$values = array();
					foreach ( $group as $key => $row ) {
						$values[] = $this->db->prepare( '(%s,%s,%s,%s,%s,%s,%d)', $id, $key, hash( 'sha256', $row['url'] ), $row['url'], $row['lang'], $row['source'], $row['base'] );
					}
					$this->run( "INSERT INTO $this->routes (map_id,route_id,url_hash,url,lang,original_url,base_time) VALUES " . implode( ',', $values ) );
				}
				if ( $this->active() ) {
					$this->refresh( array( $id ) );
				}
			}
		);
	}

	/**
	 * Note which files' output changes through the records (only this plugin's own effect:
	 * every other change of a file is Yoast's to date).
	 *
	 * @param string[]|null $only Map ids to look at (null = all).
	 */
	private function refresh( $only = null ) {
		$now    = time();
		$events = $this->dates();
		foreach ( $this->maps() as $map ) {
			$id = $map['map_id'];
			if ( $only !== null && ! in_array( $id, $only, true ) ) {
				continue;
			}
			$routes = $this->read( $this->db->prepare( "SELECT route_id,base_time AS base FROM $this->routes WHERE map_id=%s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sig    = AITP_Sitemap_Logic::signature( array_column( $routes, null, 'route_id' ), $events, $now );
			if ( $sig !== $map['signature'] ) {
				$this->run( $this->db->prepare( "UPDATE $this->maps SET signature=%s,touched=%d WHERE map_id=%s", $sig, $now, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}

	/**
	 * Take back one batch of records. The translations are not touched.
	 *
	 * @param string $batch Batch id (UUID).
	 * @return int Records taken back.
	 * @throws AITP_Sitemap_Error bad_batch, nothing_to_undo.
	 */
	public function undo( $batch ) {
		if ( ! is_string( $batch ) || ! wp_is_uuid( $batch, 4 ) ) {
			throw new AITP_Sitemap_Error( 'bad_batch' );
		}
		return $this->transaction(
			function () use ( $batch ) {
				$n = $this->run( $this->db->prepare( "UPDATE $this->events SET revoked=%d WHERE batch=%s AND revoked=0", time(), $batch ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! $n ) {
					throw new AITP_Sitemap_Error( 'nothing_to_undo' );
				}
				if ( $this->active() ) {
					$this->refresh();
				}
				return $n;
			}
		);
	}

	/**
	 * The routes that list some addresses.
	 *
	 * @param string[] $hashes sha256 of normalised addresses.
	 * @return array<string,array<int,array<string,string>>> url hash => routes (route_id, lang, original_url, base_time, map_id)
	 */
	public function routes_of( array $hashes ) {
		$lookup = array();
		foreach ( array_chunk( array_values( $hashes ), 200 ) as $chunk ) {
			$keys = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( $this->read( $this->db->prepare( "SELECT url_hash,route_id,lang,original_url,base_time,map_id FROM $this->routes WHERE url_hash IN ($keys)", $chunk ) ) as $r ) {
				$lookup[ $r['url_hash'] ][] = $r;
			}
		}
		return $lookup;
	}

	/**
	 * Check a batch without writing: every row must be one translated address this site's
	 * sitemaps list, in the language given. All or nothing.
	 *
	 * @param array $input Rows keyed by the template columns.
	 * @return array{add:array,repeat:int,older:int,effective:int,token:string} add: rows to
	 *         record; repeat: same text already recorded; older: older than the current
	 *         record; effective: rows newer than the date in the sitemap.
	 * @throws AITP_Sitemap_Error The first row that cannot be recorded.
	 */
	public function review( array $input ) {
		$rows    = AITP_Sitemap_Logic::rows( $input, time() );
		$lookup  = $this->routes_of( array_keys( $rows ) );
		$current = array();
		$ids     = array();
		foreach ( $lookup as $found ) {
			foreach ( $found as $r ) {
				$ids[] = $r['route_id'];
			}
		}
		foreach ( array_chunk( array_values( array_unique( $ids ) ), 200 ) as $chunk ) {
			$keys = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( $this->read( $this->db->prepare( "SELECT route_id,stamp,day_only,body_hash FROM $this->events WHERE revoked=0 AND route_id IN ($keys) ORDER BY event_id ASC", $chunk ) ) as $record ) {
				$current[ $record['route_id'] ] = $record;
			}
		}
		$result = array( 'add' => array(), 'repeat' => 0, 'older' => 0, 'effective' => 0 );
		foreach ( $rows as $hash => $row ) {
			$matches = isset( $lookup[ $hash ] ) ? $lookup[ $hash ] : array();
			if ( count( $matches ) !== 1 || $matches[0]['lang'] !== $row['language'] ) {
				throw new AITP_Sitemap_Error( 'no_route', $row['line'] );
			}
			$route = $matches[0];
			$id    = $route['route_id'];
			$next  = AITP_Sitemap_Logic::follow( isset( $current[ $id ] ) ? $current[ $id ] : null, $row );
			if ( $next !== 'add' ) {
				$result[ $next ]++;
				continue;
			}
			$row['id']     = $id;
			$row['source'] = $route['original_url'];
			$row['map']    = $route['map_id'];
			$row['base']   = (int) $route['base_time'];
			if ( $row['stamp'] > $row['base'] ) {
				$result['effective']++;
			}
			$result['add'][] = $row;
		}
		$result['token'] = hash( 'sha256', serialize( $result ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		return $result;
	}

	/**
	 * Record a batch (checked again inside the transaction).
	 *
	 * @param array       $input Rows keyed by the template columns.
	 * @param string|null $token Token of the preview the user confirmed: refused when the outcome would differ now.
	 * @return array{batch:string,saved:int,repeat:int,older:int,effective:int} batch: '' when nothing was new.
	 * @throws AITP_Sitemap_Error   A row that cannot be recorded.
	 * @throws AITP_Sitemap_Failure plan_changed, db_write, db_read.
	 */
	public function record( array $input, $token = null ) {
		return $this->transaction(
			function () use ( $input, $token ) {
				$plan = $this->review( $input );
				if ( $token !== null && ! hash_equals( $plan['token'], (string) $token ) ) {
					throw new AITP_Sitemap_Failure( 'plan_changed' );
				}
				$batch = wp_generate_uuid4();
				$now   = time();
				$actor = get_current_user_id();
				foreach ( array_chunk( $plan['add'], 100 ) as $rows ) {
					$values = array();
					foreach ( $rows as $r ) {
						$values[] = $this->db->prepare( '(%s,%s,%s,%s,%s,%d,%d,%s,%s,%s,%d,%d)', $batch, $r['id'], $r['url'], $r['language'], $r['source'], $r['stamp'], $r['day_only'], $r['before_sha256'], $r['after_sha256'], $r['evidence'], $actor, $now );
					}
					$this->run( "INSERT INTO $this->events (batch,route_id,url,lang,original_url,stamp,day_only,prior_hash,body_hash,evidence,actor,recorded) VALUES " . implode( ',', $values ) );
				}
				if ( $plan['add'] && $this->active() ) {
					$this->refresh( array_values( array_unique( array_column( $plan['add'], 'map' ) ) ) );
				}
				return array(
					'batch'     => $plan['add'] ? $batch : '',
					'saved'     => count( $plan['add'] ),
					'repeat'    => $plan['repeat'],
					'older'     => $plan['older'],
					'effective' => $plan['effective'],
				);
			}
		);
	}

	/**
	 * @param string $batch Batch id.
	 * @return array{n:int,undone:int} Records of the batch, and how many were taken back.
	 */
	public function batch_counts( $batch ) {
		$row = $this->read( $this->db->prepare( "SELECT COUNT(*) AS n, SUM(revoked<>0) AS undone FROM $this->events WHERE batch=%s", (string) $batch ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array( 'n' => (int) $row[0]['n'], 'undone' => (int) $row[0]['undone'] );
	}

	/**
	 * Batches that still count and hold records with this evidence only.
	 *
	 * @param string $evidence Evidence id.
	 * @return string[] Batch ids.
	 */
	public function batches_for( $evidence ) {
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $this->read( $this->db->prepare( "SELECT batch FROM $this->events WHERE revoked=0 GROUP BY batch HAVING SUM(evidence<>%s)=0", (string) $evidence ) ) as $row ) {
			$out[] = (string) $row['batch'];
		}
		return $out;
	}

	/** Drop the tables and the option (only on request: see AITP_Sitemap::purge()). */
	public function drop() {
		foreach ( array( $this->maps, $this->routes, $this->events, $this->events . '_bak1' ) as $t ) {
			$this->db->query( "DROP TABLE IF EXISTS $t" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		delete_option( 'amss_schema' );
	}
}
